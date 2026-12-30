<?php

namespace App\Http\Resources;

use App\Services\TicketService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PublicTicketResource extends JsonResource
{
    /**
     * Data minimum publik e-tiket tanpa membocorkan data sensitif pasien (no HP, NIK, alamat, keluhan).
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $ticketService = app(TicketService::class);
        $appointment = $this->appointment;
        $status = $appointment?->status ?? 'pending';

        $rawClinicName = (string) config('app.name', 'Arummy Fisioterapi');
        $clinicName = ($rawClinicName === '' || strcasecmp($rawClinicName, 'laravel') === 0)
            ? 'Arummy Fisioterapi'
            : $rawClinicName;

        return [
            'booking_code' => $this->booking_code,
            'token' => $this->token,
            'checked_in_at' => $this->checked_in_at?->toIso8601String(),
            'clinic_name' => $clinicName,
            'patient_name' => $appointment?->patient?->name ?? '-',
            'service_name' => $appointment?->serviceMaster?->name ?? '-',
            'service_duration' => $appointment?->serviceMaster?->duration,
            'physiotherapist_name' => $appointment?->physiotherapist?->name ?? '-',
            'appointment_date' => $appointment?->appointment_date?->format('Y-m-d'),
            'appointment_date_formatted' => $appointment
                ? $ticketService->formatIndonesianDate($appointment->appointment_date)
                : '-',
            'appointment_time' => $appointment?->appointment_time
                ? substr((string) $appointment->appointment_time, 0, 5)
                : null,
            'appointment_time_range' => $appointment
                ? $ticketService->formatTimeRange($appointment)
                : '-',
            'bed_number' => $appointment?->bed_number,
            'status' => $status,
            'status_label' => $ticketService->getStatusLabel($status),
            'public_url' => $ticketService->buildPublicTicketUrl($this->resource),
            'pdf_url' => $ticketService->buildPublicPdfUrl($this->resource),
        ];
    }
}
