<?php

namespace App\Services;

use App\Models\FcmDevice;
use App\Models\Notification;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class FirebaseMessagingService
{
    private const OAUTH_TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private ?string $accessToken = null;

    public function isConfigured(): bool
    {
        $credentialsPath = config('services.firebase.credentials');

        return is_string(config('services.firebase.project_id'))
            && config('services.firebase.project_id') !== ''
            && is_string($credentialsPath)
            && $credentialsPath !== ''
            && is_file($credentialsPath)
            && is_readable($credentialsPath);
    }

    public function send(Notification $notification, FcmDevice $device): void
    {
        $projectId = (string) config('services.firebase.project_id');
        $response = Http::acceptJson()
            ->withToken($this->accessToken())
            ->timeout(15)
            ->post("https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send", [
                'message' => [
                    'token' => $device->token,
                    'notification' => [
                        'title' => $notification->title,
                        'body' => $notification->message,
                    ],
                    'data' => array_filter([
                        'notification_id' => (string) $notification->id,
                        'type' => $notification->type,
                        'target_page' => $notification->target_page,
                        'target_id' => $notification->target_id === null
                            ? null
                            : (string) $notification->target_id,
                    ], static fn (?string $value): bool => $value !== null),
                    'android' => [
                        'priority' => 'high',
                        'notification' => [
                            'channel_id' => 'high_importance_channel',
                        ],
                    ],
                ],
            ]);

        if ($this->isUnregisteredToken($response)) {
            $device->delete();

            return;
        }

        if (! $response->successful()) {
            throw new RuntimeException('Firebase rejected the notification request with HTTP '.$response->status().'.');
        }
    }

    private function accessToken(): string
    {
        if ($this->accessToken !== null) {
            return $this->accessToken;
        }

        $credentials = $this->readCredentials();
        $cacheKey = 'firebase.messaging.access_token.'.hash('sha256', $credentials['client_email']);

        $this->accessToken = Cache::remember($cacheKey, now()->addMinutes(50), function () use ($credentials): string {
            $now = time();
            $claims = $this->base64UrlEncode(json_encode([
                'iss' => $credentials['client_email'],
                'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => self::OAUTH_TOKEN_URL,
                'iat' => $now,
                'exp' => $now + 3600,
            ], JSON_THROW_ON_ERROR));
            $unsignedJwt = $this->base64UrlEncode(json_encode([
                'alg' => 'RS256',
                'typ' => 'JWT',
            ], JSON_THROW_ON_ERROR)).'.'.$claims;

            if (! openssl_sign($unsignedJwt, $signature, $credentials['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new RuntimeException('Firebase service-account JWT signing failed.');
            }

            $response = Http::asForm()
                ->acceptJson()
                ->timeout(15)
                ->post(self::OAUTH_TOKEN_URL, [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $unsignedJwt.'.'.$this->base64UrlEncode($signature),
                ]);

            if (! $response->successful() || ! is_string($response->json('access_token'))) {
                throw new RuntimeException('Firebase OAuth token request failed with HTTP '.$response->status().'.');
            }

            return $response->json('access_token');
        });

        return $this->accessToken;
    }

    /**
     * @return array{client_email: string, private_key: string}
     */
    private function readCredentials(): array
    {
        $credentialsPath = config('services.firebase.credentials');
        $contents = is_string($credentialsPath) && is_readable($credentialsPath)
            ? file_get_contents($credentialsPath)
            : false;

        if (! is_string($contents)) {
            throw new RuntimeException('Firebase service-account credentials could not be read.');
        }

        try {
            $credentials = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RuntimeException('Firebase service-account credentials are not valid JSON.');
        }

        if (
            ! is_array($credentials)
            || ! is_string($credentials['client_email'] ?? null)
            || ! is_string($credentials['private_key'] ?? null)
        ) {
            throw new RuntimeException('Firebase service-account credentials are missing required fields.');
        }

        return [
            'client_email' => $credentials['client_email'],
            'private_key' => $credentials['private_key'],
        ];
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function isUnregisteredToken(Response $response): bool
    {
        if ($response->status() !== 404) {
            return false;
        }

        foreach ($response->json('error.details', []) as $detail) {
            if (($detail['errorCode'] ?? null) === 'UNREGISTERED') {
                return true;
            }
        }

        return false;
    }
}
