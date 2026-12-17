<?php

namespace App\Services;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Minimal client for the Firebase Cloud Messaging HTTP v1 API.
 */
class FcmClient
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const TIMEOUT_SECONDS = 10;

    public static function isConfigured(): bool
    {
        return ! empty(config('services.fcm.credentials'));
    }

    /**
     * Send a message to one device.
     *
     * @param  array<string, mixed>  $message
     * @return bool False when the device token is no longer valid and must be forgotten.
     *
     * @throws RequestException
     */
    public function send(array $message): bool
    {
        $credentials = $this->credentials();

        $response = Http::withToken($this->accessToken($credentials))
            ->timeout(self::TIMEOUT_SECONDS)
            ->post(
                "https://fcm.googleapis.com/v1/projects/{$credentials['project_id']}/messages:send",
                ['message' => $message],
            );

        if ($response->failed()) {
            $errorCodes = collect($response->json('error.details') ?? [])->pluck('errorCode');

            if ($errorCodes->intersect(['UNREGISTERED', 'SENDER_ID_MISMATCH'])->isNotEmpty()) {
                return false;
            }
        }

        $response->throw();

        return true;
    }

    /**
     * Exchange a signed service account assertion for a short-lived access token.
     *
     * @param  array{project_id: string, client_email: string, private_key: string}  $credentials
     */
    private function accessToken(array $credentials): string
    {
        $cacheKey = 'fcm.access_token.'.hash('sha256', $credentials['client_email']);

        return Cache::remember($cacheKey, now()->addMinutes(50), function () use ($credentials): string {
            $issuedAt = now()->getTimestamp();
            $unsigned = $this->base64Url((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT']))
                .'.'.$this->base64Url((string) json_encode([
                    'iss' => $credentials['client_email'],
                    'scope' => self::SCOPE,
                    'aud' => self::TOKEN_URL,
                    'iat' => $issuedAt,
                    'exp' => $issuedAt + 3600,
                ]));

            if (! openssl_sign($unsigned, $signature, $credentials['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new RuntimeException('The Firebase service account private key is invalid.');
            }

            return (string) Http::asForm()
                ->timeout(self::TIMEOUT_SECONDS)
                ->post(self::TOKEN_URL, [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $unsigned.'.'.$this->base64Url($signature),
                ])
                ->throw()
                ->json('access_token');
        });
    }

    /**
     * @return array{project_id: string, client_email: string, private_key: string}
     */
    private function credentials(): array
    {
        $path = (string) config('services.fcm.credentials');
        $path = str_starts_with($path, '/') ? $path : base_path($path);
        $credentials = is_readable($path) ? json_decode((string) file_get_contents($path), true) : null;

        if (
            ! is_array($credentials)
            || ! isset($credentials['project_id'], $credentials['client_email'], $credentials['private_key'])
        ) {
            throw new RuntimeException('FIREBASE_CREDENTIALS does not point to a readable service account file.');
        }

        return $credentials;
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
