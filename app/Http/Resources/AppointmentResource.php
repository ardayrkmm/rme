<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AppointmentResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'patient_id' => $this->patient_id,
            'patient' => new PatientResource($this->whenLoaded('patient')),
            'physiotherapist_id' => $this->physiotherapist_id,
            'physiotherapist' => new PhysiotherapistResource($this->whenLoaded('physiotherapist')),
            'service_master_id' => $this->service_master_id,
            'service_master' => $this->whenLoaded('serviceMaster'),
            'ticket' => $this->whenLoaded('ticket', function () {
                if (! $this->ticket) {
                    return null;
                }

                $ticketService = app(\App\Services\TicketService::class);

                return [
                    'id' => $this->ticket->id,
                    'appointment_id' => $this->ticket->appointment_id,
                    'booking_code' => $this->ticket->booking_code,
                    'token' => $this->ticket->token,
                    'checked_in_at' => $this->ticket->checked_in_at?->toIso8601String(),
                    'validated_by' => $this->ticket->validated_by,
                    'public_url' => $ticketService->buildPublicTicketUrl($this->ticket),
                    'pdf_url' => $ticketService->buildPublicPdfUrl($this->ticket),
                    'whatsapp_url' => $ticketService->buildWhatsAppUrl($this->ticket, $this->resource),
                ];
            }),
            'appointment_date' => $this->appointment_date ? $this->appointment_date->format('Y-m-d') : null,
            'appointment_time' => $this->appointment_time,
            'bed_number' => $this->bed_number,
            'complaint' => $this->complaint,
            'status' => $this->status,
            'notes' => $this->notes,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'deleted_at' => $this->when(isset($this->deleted_at), $this->deleted_at),
        ];
    }
}
