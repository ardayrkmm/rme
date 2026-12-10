<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Patient;
use App\Models\PatientDeviceToken;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

class PatientAuthController extends Controller
{
    private const MAX_FAILED_ATTEMPTS = 5;
    private const LOCKOUT_SECONDS = 15 * 60;
    private const TOKEN_TTL_DAYS = 90;
    private const UNIFORM_ERROR_MESSAGE = 'Kode pasien atau tanggal lahir tidak sesuai.';

    /**
     * Masuk pasien sekali dengan kode pasien (medical_record_number) + tanggal lahir.
     * Tanpa rule `exists` agar tidak membocorkan kode pasien yang valid.
     */
    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'medical_record_number' => ['required', 'string', 'max:64'],
            'birth_date' => ['required', 'date'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);

        $mrn = strtoupper(trim($validated['medical_record_number']));
        $lockKey = $this->lockoutKey($mrn);

        if (RateLimiter::tooManyAttempts($lockKey, self::MAX_FAILED_ATTEMPTS)) {
            return $this->errorResponse(
                'Terlalu banyak percobaan masuk. Silakan coba lagi dalam 15 menit.',
                429
            );
        }

        try {
            $inputDate = Carbon::parse($validated['birth_date'])->format('Y-m-d');
        } catch (Throwable) {
            RateLimiter::hit($lockKey, self::LOCKOUT_SECONDS);

            return $this->errorResponse(self::UNIFORM_ERROR_MESSAGE, 401);
        }

        $patient = Patient::where('medical_record_number', $mrn)->first();
        $patientDate = $patient?->birth_date?->format('Y-m-d');

        if (! $patient || $patientDate === null || $patientDate !== $inputDate) {
            RateLimiter::hit($lockKey, self::LOCKOUT_SECONDS);

            return $this->errorResponse(self::UNIFORM_ERROR_MESSAGE, 401);
        }

        RateLimiter::clear($lockKey);

        $deviceName = trim((string) ($validated['device_name'] ?? '')) ?: 'mobile-patient';
        $expiresAt = now()->addDays(self::TOKEN_TTL_DAYS);
        $newToken = $patient->createToken($deviceName, ['patient:read'], $expiresAt);

        return $this->successResponse([
            'patient' => [
                'id' => $patient->id,
                'name' => $patient->name,
                'medical_record_number' => $patient->medical_record_number,
            ],
            'token' => $newToken->plainTextToken,
            'device_name' => $deviceName,
            'expires_at' => $newToken->accessToken->expires_at?->toIso8601String(),
            'abilities' => ['patient:read'],
        ], 'Login pasien berhasil');
    }

    /**
     * Cabut token perangkat pasien yang sedang dipakai beserta token FCM perangkatnya.
     */
    public function logout(Request $request): JsonResponse
    {
        $accessToken = $request->user()?->currentAccessToken();
        if ($accessToken) {
            PatientDeviceToken::where('personal_access_token_id', $accessToken->id)->delete();
            $accessToken->delete();
        }

        return $this->successResponse(null, 'Logout pasien berhasil');
    }

    private function lockoutKey(string $mrn): string
    {
        return 'patient-login:mrn:'.sha1($mrn);
    }
}
