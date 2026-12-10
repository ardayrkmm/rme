<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\RoleEnum;
use App\Http\Controllers\Controller;
use App\Services\ClinicScheduleService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ClinicScheduleController extends Controller
{
    public function __construct(
        protected ClinicScheduleService $clinicScheduleService
    ) {
    }

    public function index(): JsonResponse
    {
        $this->authorize('viewAny', \App\Models\Appointment::class);

        return $this->successResponse(
            $this->clinicScheduleService->getAllSettings(),
            'Pengaturan jadwal klinik berhasil diambil'
        );
    }

    public function slots(Request $request): JsonResponse
    {
        $this->authorize('viewAny', \App\Models\Appointment::class);

        $validated = $request->validate([
            'date' => 'nullable|date',
        ]);

        $date = $validated['date'] ?? Carbon::now('Asia/Jakarta')->toDateString();

        return $this->successResponse(
            $this->clinicScheduleService->getSlotsForDate($date),
            'Slot waktu tersedia berhasil diambil'
        );
    }

    public function update(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!in_array($user->role, [RoleEnum::ADMIN, RoleEnum::OWNER], true)) {
            return $this->errorResponse('Akses ditolak: hanya Admin atau Owner yang dapat mengubah jam layanan', 403);
        }

        $validated = $request->validate([
            'days' => 'required|array|min:1|max:7',
            'days.*.day_of_week' => 'required|integer|between:0,6',
            'days.*.is_open' => 'required|boolean',
            'days.*.open_time' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'days.*.close_time' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'days.*.slot_duration_minutes' => 'required|integer|min:15|max:240',
            'days.*.excluded_slots' => 'nullable|array',
            'days.*.excluded_slots.*' => ['string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'days.*.custom_slots' => 'nullable|array',
            'days.*.custom_slots.*' => ['string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
        ]);

        foreach ($validated['days'] as $day) {
            $hasCustom = is_array($day['custom_slots'] ?? null) && count($day['custom_slots']) > 0;
            if (!empty($day['is_open']) && !$hasCustom && $day['open_time'] > $day['close_time']) {
                return $this->errorResponse(
                    'Jam buka tidak boleh lebih besar dari jam tutup.',
                    422
                );
            }
        }

        $updated = $this->clinicScheduleService->updateSettings($validated['days']);

        return $this->successResponse(
            $updated,
            'Pengaturan jadwal klinik berhasil disimpan'
        );
    }
}
