<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\PublicTicketResource;
use App\Models\Ticket;
use App\Services\TicketService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class PublicTicketController extends Controller
{
    public function __construct(
        private readonly TicketService $ticketService
    ) {
    }

    /**
     * Ambil data publik e-tiket berdasarkan token acak (tanpa login, data minimum).
     */
    public function show(string $token): JsonResponse
    {
        $ticket = Ticket::with([
            'appointment.patient',
            'appointment.physiotherapist',
            'appointment.serviceMaster',
        ])
            ->whereHas('appointment')
            ->where('token', $token)
            ->first();

        if (! $ticket) {
            return $this->errorResponse('E-tiket tidak ditemukan atau sudah tidak berlaku.', 404);
        }

        return $this->successResponse(
            new PublicTicketResource($ticket),
            'Data e-tiket berhasil diambil'
        );
    }

    /**
     * Unduh e-tiket dalam format PDF A5 portrait berdasarkan token acak.
     */
    public function pdf(string $token): Response|JsonResponse
    {
        $ticket = Ticket::with([
            'appointment.patient',
            'appointment.physiotherapist',
            'appointment.serviceMaster',
        ])
            ->whereHas('appointment')
            ->where('token', $token)
            ->first();

        if (! $ticket) {
            return $this->errorResponse('E-tiket tidak ditemukan atau sudah tidak berlaku.', 404);
        }

        $appointment = $ticket->appointment;
        $qrDataUri = $this->ticketService->buildQrDataUri($ticket, 150);

        $pdf = Pdf::loadView('pdf.ticket', [
            'ticket' => $ticket,
            'qrDataUri' => $qrDataUri,
            'tanggalFormatted' => $this->ticketService->formatIndonesianDate($appointment->appointment_date),
            'timeRange' => $this->ticketService->formatTimeRange($appointment),
            'statusLabel' => $this->ticketService->getStatusLabel($appointment->status ?? 'pending'),
        ])->setPaper('a5', 'portrait');

        return $pdf->download("etiket-{$ticket->booking_code}.pdf");
    }
}
