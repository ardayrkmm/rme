<?php

namespace App\Http\Requests\Appointment;

use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;

class StoreAppointmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manage', \App\Models\Appointment::class);
    }

    public function rules(): array
    {
        $todayJakarta = Carbon::now('Asia/Jakarta')->startOfDay();
        $minDate = $todayJakarta->toDateString();

        $offlineCreatedAt = $this->header('X-Offline-Created-At');
        if ($offlineCreatedAt) {
            try {
                $offlineDay = Carbon::parse($offlineCreatedAt)->timezone('Asia/Jakarta')->startOfDay();
                $floor = $todayJakarta->copy()->subDays(30);
                if ($offlineDay->greaterThanOrEqualTo($floor) && $offlineDay->lessThan($todayJakarta)) {
                    $minDate = $offlineDay->toDateString();
                }
            } catch (\Throwable) {
                // Abaikan header tidak valid dan pakai tanggal hari ini.
            }
        }

        return [
            'patient_id' => 'required|exists:patients,id',
            'physiotherapist_id' => 'required|exists:physiotherapists,id',
            'service_master_id' => 'required|exists:service_masters,id',
            'appointment_date' => 'required|date|after_or_equal:'.$minDate,
            'appointment_time' => 'required|date_format:H:i',
            'bed_number' => 'nullable|string|max:50',
            'complaint' => 'nullable|string',
            'notes' => 'nullable|string',
        ];
    }
}
