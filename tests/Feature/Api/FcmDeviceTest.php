<?php

use App\Models\FcmDevice;
use App\Models\Notification;
use App\Models\User;
use App\Services\FirebaseMessagingService;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

it('requires authentication to register or remove a device token', function () {
    $this->putJson('/api/v1/user/fcm-token', [
        'token' => 'device-token',
        'platform' => 'android',
    ])->assertUnauthorized();

    $this->deleteJson('/api/v1/user/fcm-token', [
        'token' => 'device-token',
    ])->assertUnauthorized();
});

it('registers a device token without exposing it in the response', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $this->putJson('/api/v1/user/fcm-token', [
        'token' => 'private-device-token',
        'platform' => 'android',
    ])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertDontSee('private-device-token');

    $device = FcmDevice::query()->firstOrFail();

    expect($device->user_id)->toBe($user->id)
        ->and($device->token)->toBe('private-device-token')
        ->and($device->platform)->toBe('android')
        ->and($device->last_seen_at)->not->toBeNull();
});

it('updates an existing token registration instead of creating duplicates', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $payload = [
        'token' => 'same-device-token',
        'platform' => 'android',
    ];

    $this->putJson('/api/v1/user/fcm-token', $payload)->assertOk();
    $this->putJson('/api/v1/user/fcm-token', $payload)->assertOk();

    expect(FcmDevice::query()->count())->toBe(1);
});

it('only removes a device token belonging to the authenticated user', function () {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $device = FcmDevice::query()->create([
        'user_id' => $owner->id,
        'token' => 'owner-device-token',
        'token_hash' => hash('sha256', 'owner-device-token'),
        'platform' => 'ios',
    ]);

    Sanctum::actingAs($otherUser);

    $this->deleteJson('/api/v1/user/fcm-token', [
        'token' => 'owner-device-token',
    ])->assertOk();

    expect($device->fresh())->not->toBeNull();

    Sanctum::actingAs($owner);

    $this->deleteJson('/api/v1/user/fcm-token', [
        'token' => 'owner-device-token',
    ])->assertOk();

    expect($device->fresh())->toBeNull();
});

it('validates device tokens and supported platforms', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $this->putJson('/api/v1/user/fcm-token', [
        'token' => '',
        'platform' => 'desktop',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['token', 'platform']);
});

it('sends an FCM push carrying the notification details', function () {
    $key = openssl_pkey_new([
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
        'private_key_bits' => 2048,
    ]);
    expect($key)->not->toBeFalse();

    openssl_pkey_export($key, $privateKey);
    $credentialsPath = tempnam(sys_get_temp_dir(), 'firebase-credentials-');
    if (! is_string($credentialsPath)) {
        throw new RuntimeException('Could not create temporary Firebase test credentials.');
    }

    file_put_contents($credentialsPath, json_encode([
        'client_email' => 'firebase-test@example.iam.gserviceaccount.com',
        'private_key' => $privateKey,
    ], JSON_THROW_ON_ERROR));

    config([
        'services.firebase.project_id' => 'test-project',
        'services.firebase.credentials' => $credentialsPath,
        'cache.default' => 'array',
    ]);
    Cache::forget('firebase.messaging.access_token.'.hash('sha256', 'firebase-test@example.iam.gserviceaccount.com'));

    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'test-access-token',
        ], 200),
        'https://fcm.googleapis.com/*' => Http::response([
            'name' => 'projects/test-project/messages/1',
        ], 200),
    ]);

    $user = User::factory()->create();
    $notification = Notification::withoutEvents(fn () => Notification::query()->create([
        'user_id' => $user->id,
        'title' => 'Slip gaji tersedia',
        'message' => 'Slip gaji Anda sudah bisa dibuka.',
        'type' => 'payroll_slip',
        'target_page' => '/payroll',
        'target_id' => 52,
    ]));
    $device = FcmDevice::query()->create([
        'user_id' => $user->id,
        'token' => 'test-device-token',
        'token_hash' => hash('sha256', 'test-device-token'),
        'platform' => 'android',
    ]);
    app(FirebaseMessagingService::class)->send($notification, $device);
    app(FirebaseMessagingService::class)->send($notification, $device);

    $requests = Http::recorded()->map(fn (array $recorded): ClientRequest => $recorded[0]);
    $oauthRequest = $requests->first(fn (ClientRequest $request): bool => $request->url() === 'https://oauth2.googleapis.com/token');
    $pushRequest = $requests->first(fn (ClientRequest $request): bool => $request->url() === 'https://fcm.googleapis.com/v1/projects/test-project/messages:send');
    $assertion = $oauthRequest?->data()['assertion'] ?? '';

    expect($oauthRequest)->not->toBeNull()
        ->and($oauthRequest->data()['grant_type'])->toBe('urn:ietf:params:oauth:grant-type:jwt-bearer')
        ->and(count(explode('.', $assertion)))->toBe(3)
        ->and($pushRequest)->not->toBeNull();

    $message = $pushRequest->data()['message'];
    expect($message['token'])->toBe('test-device-token')
        ->and($message['notification']['title'])->toBe('Slip gaji tersedia')
        ->and($message['notification']['body'])->toBe('Slip gaji Anda sudah bisa dibuka.')
        ->and($message['data']['type'])->toBe('payroll_slip')
        ->and($message['data']['target_page'])->toBe('/payroll')
        ->and($message['data']['target_id'])->toBe('52')
        ->and($message['android']['notification']['channel_id'])->toBe('high_importance_channel');

    unlink($credentialsPath);
});
