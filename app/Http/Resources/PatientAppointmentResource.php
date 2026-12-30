<?php

namespace App\Http\Resources;

use App\Services\TicketService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PatientAppointmentResource extends JsonResource
{
    /**
     * Data jadwal minimum untuk portal pasien (tanpa catatan klinis atau data sensitif).
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $ticketService = app(TicketService::class);
        $status = $this->status ?? 'pending';

        return [
            'id' => $this->id,
            'appointment_date' => $this->appointment_date ? $this->appointment_date->format('Y-m-d') : null,
            'appointment_date_formatted' => $this->appointment_date
                ? $ticketService->formatIndonesianDate($this->appointment_date)
                : '-',
            'appointment_time' => $this->appointment_time
                ? substr((string) $this->appointment_time, 0, 5)
                : null,
            'appointment_time_range' => $ticketService->formatTimeRange($this->resource),
            'bed_number' => $this->bed_number,
            'status' => $status,
            'status_label' => $ticketService->getStatusLabel($status),
            'physiotherapist' => $this->whenLoaded('physiotherapist', function () {
                return $this->physiotherapist ? [
                    'id' => $this->physiotherapist->id,
                    'name' => $this->physiotherapist->name,
                    'specialization' => $this->physiotherapist->specialization,
                ] : null;
            }),
            'service' => $this->whenLoaded('serviceMaster', function () {
                return $this->serviceMaster ? [
                    'id' => $this->serviceMaster->id,
                    'name' => $this->serviceMaster->name,
                    'duration' => $this->serviceMaster->duration,
                ] : null;
            }),
            'ticket' => $this->whenLoaded('ticket', function () use ($ticketService) {
                if (! $this->ticket) {
                    return null;
                }

                return [
                    'id' => $this->ticket->id,
                    'booking_code' => $this->ticket->booking_code,
                    'token' => $this->ticket->token,
                    'checked_in_at' => $this->ticket->checked_in_at?->toIso8601String(),
                    'public_url' => $ticketService->buildPublicTicketUrl($this->ticket),
                    'pdf_url' => $ticketService->buildPublicPdfUrl($this->ticket),
                ];
            }),
        ];
    }
}
