<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\UserDeviceToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Pengirim push notification ke Firebase Cloud Messaging HTTP v1 API.
 *
 * Bersifat fail-safe: bila kredensial belum terpasang atau pengiriman gagal,
 * exception ditangkap dan dicatat ke Log::warning tanpa menggagalkan transaksi bisnis.
 */
class FcmNotificationService
{
    private const OAUTH_TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const FCM_SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    private const ANDROID_CHANNEL_ID = 'stelliform_default_channel';

    /**
     * Kirim notifikasi ke seluruh perangkat aktif milik pengguna dengan role tertentu.
     *
     * @param  string|UserRole|array<int, string|UserRole>  $roles
     * @param  array<string, mixed>  $data
     */
    public function sendToRole(string|UserRole|array $roles, string $title, string $body, array $data = []): void
    {
        try {
            $roleList = is_array($roles) ? $roles : [$roles];
            $normalizedRoles = array_values(array_filter(array_map(
                static fn (string|UserRole $role): string => $role instanceof UserRole
                    ? $role->value
                    : strtoupper(trim($role)),
                $roleList,
            )));

            if ($normalizedRoles === []) {
                return;
            }

            $tokens = UserDeviceToken::query()
                ->whereHas('user', static function ($query) use ($normalizedRoles): void {
                    $query->where('is_active', true)
                        ->whereIn('role', $normalizedRoles);
                })
                ->pluck('fcm_token')
                ->unique()
                ->values()
                ->all();

            $this->sendToTokens($tokens, $title, $body, $data);
        } catch (\Throwable $e) {
            Log::warning('FCM sendToRole gagal.', [
                'error' => $e->getMessage(),
                'roles' => $roles,
            ]);
        }
    }

    /**
     * Kirim notifikasi ke seluruh perangkat aktif milik satu user tertentu.
     *
     * @param  array<string, mixed>  $data
     */
    public function sendToUser(int $userId, string $title, string $body, array $data = []): void
    {
        try {
            $tokens = UserDeviceToken::query()
                ->where('user_id', $userId)
                ->whereHas('user', static fn ($query) => $query->where('is_active', true))
                ->pluck('fcm_token')
                ->unique()
                ->values()
                ->all();

            $this->sendToTokens($tokens, $title, $body, $data);
        } catch (\Throwable $e) {
            Log::warning('FCM sendToUser gagal.', [
                'error' => $e->getMessage(),
                'user_id' => $userId,
            ]);
        }
    }

    /**
     * @param  list<string>  $tokens
     * @param  array<string, mixed>  $data
     */
    private function sendToTokens(array $tokens, string $title, string $body, array $data): void
    {
        if ($tokens === []) {
            return;
        }

        $credentials = $this->loadCredentials();
        if ($credentials === null) {
            return;
        }

        $projectId = trim((string) (config('services.firebase.project_id') ?: ($credentials['project_id'] ?? '')));
        if ($projectId === '') {
            Log::warning('FCM dibatalkan: FIREBASE_PROJECT_ID tidak ditemukan.');

            return;
        }

        $accessToken = $this->resolveAccessToken($credentials);
        if ($accessToken === null) {
            return;
        }

        $stringData = [];
        foreach ($data as $key => $value) {
            if ($value !== null) {
                $stringData[(string) $key] = (string) $value;
            }
        }

        $endpoint = "https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send";

        foreach ($tokens as $token) {
            try {
                $response = Http::withToken($accessToken)
                    ->timeout(5)
                    ->post($endpoint, [
                        'message' => [
                            'token' => $token,
                            'notification' => [
                                'title' => $title,
                                'body' => $body,
                            ],
                            'data' => $stringData,
                            'android' => [
                                'priority' => 'high',
                                'notification' => [
                                    'channel_id' => self::ANDROID_CHANNEL_ID,
                                ],
                            ],
                        ],
                    ]);

                if ($response->failed()) {
                    Log::warning('FCM pengiriman ke token gagal.', [
                        'status' => $response->status(),
                        'body' => $response->body(),
                    ]);

                    if ($response->status() === 404) {
                        UserDeviceToken::query()->where('fcm_token', $token)->delete();
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('FCM request exception saat mengirim pesan.', [
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadCredentials(): ?array
    {
        $configured = (string) config('services.firebase.credentials', '');
        if ($configured === '') {
            Log::warning('FCM dilewati: FIREBASE_CREDENTIALS belum dikonfigurasi.');

            return null;
        }

        $path = $this->isAbsolutePath($configured) ? $configured : base_path($configured);
        if (! is_file($path) || ! is_readable($path)) {
            Log::warning('FCM dilewati: file service account tidak ditemukan.', ['path' => $path]);

            return null;
        }

        $decoded = json_decode((string) file_get_contents($path), true);
        if (! is_array($decoded) || empty($decoded['client_email']) || empty($decoded['private_key'])) {
            Log::warning('FCM dilewati: format service account JSON tidak valid.', ['path' => $path]);

            return null;
        }

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    private function resolveAccessToken(array $credentials): ?string
    {
        $cacheKey = 'fcm_oauth_access_token_'.md5((string) $credentials['client_email']);

        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $now = time();
        $header = $this->base64UrlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $claims = $this->base64UrlEncode(json_encode([
            'iss' => $credentials['client_email'],
            'scope' => self::FCM_SCOPE,
            'aud' => self::OAUTH_TOKEN_URL,
            'iat' => $now,
            'exp' => $now + 3600,
        ], JSON_THROW_ON_ERROR));

        $signingInput = "{$header}.{$claims}";
        $signature = '';
        $signed = openssl_sign($signingInput, $signature, (string) $credentials['private_key'], OPENSSL_ALGO_SHA256);

        if (! $signed) {
            Log::warning('FCM gagal menandatangani JWT service account.');

            return null;
        }

        $jwt = "{$signingInput}.".$this->base64UrlEncode($signature);

        $response = Http::asForm()
            ->timeout(5)
            ->post(self::OAUTH_TOKEN_URL, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
            ]);

        if ($response->failed()) {
            Log::warning('FCM gagal menukar JWT ke Google OAuth2 access token.', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return null;
        }

        $token = $response->json('access_token');
        if (! is_string($token) || $token === '') {
            Log::warning('FCM respons OAuth2 tidak mengandung access_token.');

            return null;
        }

        Cache::put($cacheKey, $token, now()->addMinutes(50));

        return $token;
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || (strlen($path) > 2 && ctype_alpha($path[0]) && $path[1] === ':');
    }
}
