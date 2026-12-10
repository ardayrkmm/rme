<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Patient;
use App\Models\PatientDeviceToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PatientDeviceTokenController extends Controller
{
    /**
     * Daftar token perangkat FCM milik pasien yang sedang login.
     */
    public function index(Request $request): JsonResponse
    {
        $patient = $request->user();
        if (! $patient instanceof Patient) {
            return $this->errorResponse('Akses hanya untuk pasien terverifikasi.', 403);
        }

        $tokens = $patient->deviceTokens()
            ->orderByDesc('updated_at')
            ->get(['id', 'device_name', 'personal_access_token_id', 'created_at', 'updated_at']);

        return $this->successResponse($tokens, 'Daftar token notifikasi berhasil diambil');
    }

    /**
     * Simpan atau perbarui token FCM perangkat pasien yang sedang login.
     */
    public function store(Request $request): JsonResponse
    {
        $patient = $request->user();
        if (! $patient instanceof Patient) {
            return $this->errorResponse('Akses hanya untuk pasien terverifikasi.', 403);
        }

        $validated = $request->validate([
            'fcm_token' => ['required', 'string', 'max:255'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);

        $fcmToken = trim($validated['fcm_token']);
        if ($fcmToken === '') {
            return $this->errorResponse('Token notifikasi tidak valid.', 422);
        }

        $accessToken = $patient->currentAccessToken();
        $deviceName = trim((string) ($validated['device_name'] ?? ''))
            ?: ($accessToken?->name ?? 'mobile-patient');

        $record = PatientDeviceToken::updateOrCreate(
            ['fcm_token' => $fcmToken],
            [
                'patient_id' => $patient->id,
                'personal_access_token_id' => $accessToken?->id,
                'device_name' => $deviceName,
            ]
        );

        return $this->successResponse([
            'id' => $record->id,
            'device_name' => $record->device_name,
            'updated_at' => $record->updated_at?->toIso8601String(),
        ], 'Token notifikasi berhasil disimpan', 201);
    }

    /**
     * Hapus token FCM milik pasien (berdasarkan ID record, fcm_token, atau token perangkat saat ini).
     */
    public function destroy(Request $request, ?string $id = null): JsonResponse
    {
        $patient = $request->user();
        if (! $patient instanceof Patient) {
            return $this->errorResponse('Akses hanya untuk pasien terverifikasi.', 403);
        }

        $query = PatientDeviceToken::where('patient_id', $patient->id);

        if ($id !== null && $id !== '') {
            $deleted = $query->where('id', $id)->delete();
            if ($deleted === 0) {
                return $this->errorResponse('Token notifikasi tidak ditemukan.', 404);
            }

            return $this->successResponse(null, 'Token notifikasi berhasil dihapus');
        }

        $fcmToken = trim((string) $request->input('fcm_token', ''));
        if ($fcmToken !== '') {
            $deleted = $query->where('fcm_token', $fcmToken)->delete();
            if ($deleted === 0) {
                return $this->errorResponse('Token notifikasi tidak ditemukan.', 404);
            }

            return $this->successResponse(null, 'Token notifikasi berhasil dihapus');
        }

        $accessTokenId = $patient->currentAccessToken()?->id;
        if ($accessTokenId !== null) {
            $query->where('personal_access_token_id', $accessTokenId)->delete();
        }

        return $this->successResponse(null, 'Token notifikasi perangkat berhasil dihapus');
    }
}
