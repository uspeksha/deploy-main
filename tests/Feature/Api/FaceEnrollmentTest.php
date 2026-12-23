<?php

use App\Models\FaceEnrollment;
use App\Models\User;
use App\Services\FaceEnrollmentRetentionService;
use App\Services\FaceRecognitionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    config([
        'face_verification.enforcement_enabled' => true,
        'face_verification.consent_version' => '2026-12-15-v1',
    ]);
});

it('requires explicit current consent before registering a face', function () {
    $employee = User::factory()->create();

    $this->actingAs($employee, 'sanctum')
        ->postJson('/api/v1/face/enrollment', [
            'foto' => UploadedFile::fake()->image('selfie.jpg'),
            'consent' => '1',
            'consent_version' => 'outdated',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('consent_version');

    expect(FaceEnrollment::query()->count())->toBe(0);
});

it('stores an encrypted pending enrollment and lets HR approve it', function () {
    $employee = User::factory()->create();
    $hrd = User::factory()->create(['role' => 'hrd']);
    $embedding = array_fill(0, 128, 0.125);
    $this->mock(FaceRecognitionService::class)
        ->shouldReceive('extractEmbedding')
        ->once()
        ->andReturn(['status' => 'ok', 'embedding' => $embedding]);
    $photo = UploadedFile::fake()->image('selfie.jpg');
    $photoContents = $photo->getContent();

    $response = $this->actingAs($employee, 'sanctum')
        ->postJson('/api/v1/face/enrollment', [
            'foto' => $photo,
            'consent' => '1',
            'consent_version' => '2026-12-15-v1',
        ])
        ->assertAccepted()
        ->assertJsonPath('data.status', 'pending');

    $enrollment = FaceEnrollment::query()->where('user_id', $employee->id)->firstOrFail();
    expect($enrollment->template)->toBe($embedding)
        ->and($enrollment->photo_ciphertext)->toBe($photoContents);
    expect(DB::table('face_enrollments')->where('id', $enrollment->id)->value('template'))
        ->not->toBe(json_encode($embedding))
        ->and(DB::table('face_enrollments')->where('id', $enrollment->id)->value('photo_ciphertext'))
        ->not->toBe($photoContents);

    $photoResponse = $this->actingAs($hrd)
        ->get(route('admin.face-enrollments.photo', $enrollment))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/jpeg')
        ->assertHeader('Cache-Control', 'max-age=0, no-store, private');
    expect($photoResponse->getContent())->toBe($photoContents);

    $this->actingAs($hrd)
        ->post(route('admin.face-enrollments.decision', $enrollment), [
            'decision' => 'approved',
        ])
        ->assertRedirect(route('admin.face-enrollments.index'));

    $enrollment->refresh();
    expect($enrollment->status)->toBe('approved')
        ->and($enrollment->template)->toBe($embedding)
        ->and($enrollment->photo_ciphertext)->toBeNull()
        ->and($enrollment->photo_mime)->toBeNull();
});

it('deletes the biometric template when the employee withdraws consent', function () {
    $employee = User::factory()->create();
    $enrollment = FaceEnrollment::query()->create([
        'user_id' => $employee->id,
        'status' => 'approved',
        'consent_version' => '2026-12-15-v1',
        'consented_at' => now(),
        'model_version' => FaceRecognitionService::MODEL_VERSION,
        'template' => array_fill(0, 128, 0.125),
    ]);

    $this->actingAs($employee, 'sanctum')
        ->deleteJson('/api/v1/face/enrollment')
        ->assertOk()
        ->assertJsonPath('data.status', 'withdrawn');

    expect($enrollment->fresh()->template)->toBeNull()
        ->and($enrollment->fresh()->consent_withdrawn_at)->not->toBeNull();
});

it('restricts enrollment photos and review queues to HRD', function () {
    $admin = User::factory()->create(['role' => 'super_admin']);
    $enrollment = FaceEnrollment::query()->create([
        'user_id' => User::factory()->create()->id,
        'status' => 'pending',
        'consent_version' => '2026-12-15-v1',
        'consented_at' => now(),
        'model_version' => FaceRecognitionService::MODEL_VERSION,
        'template' => array_fill(0, 128, 0.125),
        'photo_ciphertext' => 'encrypted test image',
        'photo_mime' => 'image/jpeg',
        'submitted_at' => now(),
    ]);

    $this->actingAs($admin)
        ->get(route('admin.face-enrollments.index'))
        ->assertForbidden();

    $this->actingAs($admin)
        ->get(route('admin.face-enrollments.photo', $enrollment))
        ->assertForbidden();
});

it('expires stale pending enrollments and deletes their temporary biometrics', function () {
    $employee = User::factory()->create();
    $enrollment = FaceEnrollment::query()->create([
        'user_id' => $employee->id,
        'status' => 'pending',
        'consent_version' => '2026-12-15-v1',
        'consented_at' => now()->subDays(8),
        'model_version' => FaceRecognitionService::MODEL_VERSION,
        'template' => array_fill(0, 128, 0.125),
        'photo_ciphertext' => 'temporary face image',
        'photo_mime' => 'image/jpeg',
        'submitted_at' => now()->subDays(8),
    ]);

    expect(app(FaceEnrollmentRetentionService::class)->expireIfStale($enrollment))->toBeTrue();
    expect($enrollment->fresh()->status)->toBe('expired')
        ->and($enrollment->fresh()->template)->toBeNull()
        ->and($enrollment->fresh()->photo_ciphertext)->toBeNull()
        ->and($enrollment->fresh()->photo_mime)->toBeNull();
});
