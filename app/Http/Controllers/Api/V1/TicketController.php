<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\AppointmentResource;
use App\Http\Resources\TicketResource;
use App\Models\Appointment;
use App\Services\TicketService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class TicketController extends Controller
{
    public function __construct(
        private readonly TicketService $ticketService
    ) {
    }

    /**
     * Ringkasan jadwal & status e-tiket untuk tanggal tertentu (default: hari ini WIB).
     */
    public function summary(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Appointment::class);

        $date = $request->input('date', Carbon::now('Asia/Jakarta')->toDateString());

        $appointments = Appointment::with(['patient', 'physiotherapist', 'serviceMaster', 'ticket'])
            ->whereDate('appointment_date', $date)
            ->orderBy('appointment_time')
            ->get();

        // Pastikan setiap appointment di ringkasan memiliki tiket (termasuk data lama).
        foreach ($appointments as $appointment) {
            if (! $appointment->ticket) {
                $ticket = $this->ticketService->ensureForAppointment($appointment);
                $appointment->setRelation('ticket', $ticket);
            }
        }

        $statusCounts = $appointments->pluck('status')->countBy();

        $stats = [
            'date' => $date,
            'total_hari_ini' => $appointments->count(),
            'terjadwal' => (int) ($statusCounts->get('pending', 0)
                + $statusCounts->get('confirmed', 0)
                + $statusCounts->get('rescheduled', 0)),
            'telah_tiba' => (int) $statusCounts->get('telah_tiba', 0),
            'selesai' => (int) $statusCounts->get('completed', 0),
            'batal' => (int) $statusCounts->get('cancelled', 0),
        ];

        return $this->successResponse([
            'stats' => $stats,
            'appointments' => AppointmentResource::collection($appointments),
        ], 'Ringkasan e-tiket berhasil diambil');
    }

    /**
     * Ambil (atau auto-generate jika belum ada) e-tiket berdasarkan ID appointment.
     */
    public function showByAppointment(string $appointmentId): JsonResponse
    {
        $this->authorize('view', Appointment::class);

        $appointment = Appointment::with(['patient', 'physiotherapist', 'serviceMaster', 'ticket'])
            ->find($appointmentId);

        if (! $appointment) {
            return $this->errorResponse('Janji temu tidak ditemukan', 404);
        }

        $ticket = $this->ticketService->ensureForAppointment($appointment);

        return $this->successResponse(
            new TicketResource($ticket),
            'Data e-tiket berhasil diambil'
        );
    }

    /**
     * Cari tiket berdasarkan kode booking, token, atau URL e-tiket publik.
     */
    public function lookup(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Appointment::class);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:255'],
        ], [
            'code.required' => 'Masukkan kode booking atau hasil scan QR.',
        ]);

        $ticket = $this->ticketService->findByCodeOrToken($validated['code']);

        if (! $ticket) {
            return $this->errorResponse('E-tiket tidak ditemukan. Periksa kembali kode booking atau QR code.', 404);
        }

        return $this->successResponse(
            new TicketResource($ticket),
            'E-tiket ditemukan'
        );
    }

    /**
     * Validasi check-in tiket oleh staf/admin/fisioterapis dan ubah status appointment menjadi telah_tiba.
     */
    public function checkIn(Request $request, string $codeOrId): JsonResponse
    {
        $this->authorize('manage', Appointment::class);

        $ticket = $this->ticketService->findByCodeOrToken($codeOrId);

        if (! $ticket) {
            return $this->errorResponse('E-tiket tidak ditemukan.', 404);
        }

        try {
            $validatedTicket = $this->ticketService->validateCheckIn($ticket, $request->user());
            $patientName = $validatedTicket->appointment?->patient?->name ?? 'Pasien';

            return $this->successResponse(
                new TicketResource($validatedTicket),
                "Check-in berhasil! Pasien {$patientName} ditandai telah tiba."
            );
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first() ?: $e->getMessage();

            return $this->errorResponse($message, 422, $e->errors());
        }
    }
}
