<?php

namespace App\Http\Resources;

use App\Services\TicketService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TicketResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $ticketService = app(TicketService::class);
        $appointment = $this->whenLoaded('appointment');

        return [
            'id' => $this->id,
            'appointment_id' => $this->appointment_id,
            'booking_code' => $this->booking_code,
            'token' => $this->token,
            'checked_in_at' => $this->checked_in_at?->toIso8601String(),
            'validated_by' => $this->validated_by,
            'validator' => $this->whenLoaded('validator', function () {
                return $this->validator ? [
                    'id' => $this->validator->id,
                    'name' => $this->validator->name,
                ] : null;
            }),
            'public_url' => $ticketService->buildPublicTicketUrl($this->resource),
            'pdf_url' => $ticketService->buildPublicPdfUrl($this->resource),
            'whatsapp_url' => $this->relationLoaded('appointment') && $this->appointment
                ? $ticketService->buildWhatsAppUrl($this->resource)
                : null,
            'appointment' => $this->when(
                $this->relationLoaded('appointment') && $appointment,
                fn () => new AppointmentResource($this->appointment)
            ),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
