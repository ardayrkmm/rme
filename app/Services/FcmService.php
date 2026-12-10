<?php

namespace App\Services;

use App\Models\PatientDeviceToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class FcmService
{
    private const OAUTH_TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const FCM_SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    public function isConfigured(): bool
    {
        if (! config('fcm.enabled', false)) {
            return false;
        }

        $projectId = trim((string) config('fcm.project_id', ''));
        $credentialsPath = trim((string) config('fcm.credentials_path', ''));

        return $projectId !== '' && $credentialsPath !== '' && is_file($credentialsPath);
    }

    /**
     * Kirim notifikasi minimal ke seluruh perangkat terdaftar milik satu pasien.
     */
    public function sendToPatient(
        string $patientId,
        string $title,
        string $body,
        array $data = []
    ): int {
        $tokens = PatientDeviceToken::where('patient_id', $patientId)->get();
        if ($tokens->isEmpty()) {
            return 0;
        }

        if (! $this->isConfigured()) {
            return 0;
        }

        $accessToken = $this->getAccessToken();
        if ($accessToken === null) {
            return 0;
        }

        $projectId = trim((string) config('fcm.project_id', ''));
        $endpoint = "https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send";
        $stringData = collect($data)
            ->map(fn ($value) => (string) $value)
            ->all();

        $sentCount = 0;

        foreach ($tokens as $deviceToken) {
            try {
                $response = Http::withToken($accessToken)
                    ->timeout(10)
                    ->post($endpoint, [
                        'message' => [
                            'token' => $deviceToken->fcm_token,
                            'notification' => [
                                'title' => $title,
                                'body' => $body,
                            ],
                            'data' => $stringData,
                        ],
                    ]);

                if ($response->successful()) {
                    $sentCount++;
                    continue;
                }

                // Hapus token FCM yang sudah tidak terdaftar/tidak valid.
                if (in_array($response->status(), [404, 410], true) ||
                    str_contains($response->body(), 'UNREGISTERED')) {
                    $deviceToken->delete();
                }
            } catch (Throwable $e) {
                Log::warning('Pengiriman FCM gagal.', [
                    'status' => 'failed',
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $sentCount;
    }

    private function getAccessToken(): ?string
    {
        return Cache::remember('fcm_oauth_access_token', now()->addMinutes(50), function () {
            $path = trim((string) config('fcm.credentials_path', ''));
            $raw = @file_get_contents($path);
            if ($raw === false) {
                return null;
            }

            $credentials = json_decode($raw, true);
            if (! is_array($credentials)) {
                return null;
            }

            $clientEmail = $credentials['client_email'] ?? null;
            $privateKey = $credentials['private_key'] ?? null;
            if (! is_string($clientEmail) || ! is_string($privateKey)) {
                return null;
            }

            $now = time();
            $header = $this->base64UrlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
            $claims = $this->base64UrlEncode(json_encode([
                'iss' => $clientEmail,
                'scope' => self::FCM_SCOPE,
                'aud' => self::OAUTH_TOKEN_URL,
                'iat' => $now,
                'exp' => $now + 3600,
            ]));

            $signature = '';
            $signed = openssl_sign("{$header}.{$claims}", $signature, $privateKey, OPENSSL_ALGO_SHA256);
            if (! $signed) {
                return null;
            }

            $jwt = "{$header}.{$claims}.".$this->base64UrlEncode($signature);

            $response = Http::asForm()
                ->timeout(10)
                ->post(self::OAUTH_TOKEN_URL, [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $jwt,
                ]);

            if (! $response->successful()) {
                return null;
            }

            return $response->json('access_token');
        });
    }

    private function base64UrlEncode(string $input): string
    {
        return rtrim(strtr(base64_encode($input), '+/', '-_'), '=');
    }
}
