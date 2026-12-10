<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\PatientAppointmentResource;
use App\Http\Resources\PublicTicketResource;
use App\Models\Appointment;
use App\Models\Patient;
use App\Services\TicketService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PatientPortalController extends Controller
{
    public function __construct(
        private readonly TicketService $ticketService
    ) {
    }

    /**
     * Daftar jadwal terapi milik pasien dari token perangkat pasien.
     */
    public function index(Request $request): JsonResponse
    {
        $patient = $request->user();
        if (! $patient instanceof Patient || ! $patient->tokenCan('patient:read')) {
            return $this->errorResponse('Akses hanya untuk pasien terverifikasi.', 403);
        }

        $perPage = min(100, max(1, (int) $request->input('per_page', 15)));

        $query = Appointment::query()
            ->with(['physiotherapist', 'serviceMaster', 'ticket'])
            ->where('patient_id', $patient->id);

        $scope = strtolower((string) $request->input('scope', 'all'));
        $status = trim((string) $request->input('status', ''));

        if ($status !== '') {
            $query->where('status', $status);
        } elseif ($scope === 'upcoming') {
            $query->whereNotIn('status', ['completed', 'cancelled']);
        } elseif ($scope === 'history') {
            $query->whereIn('status', ['completed', 'cancelled']);
        }

        $direction = $scope === 'upcoming' ? 'asc' : 'desc';
        $appointments = $query
            ->orderBy('appointment_date', $direction)
            ->orderBy('appointment_time', $direction)
            ->paginate($perPage);

        foreach ($appointments as $appointment) {
            if (! $appointment->ticket) {
                $ticket = $this->ticketService->ensureForAppointment($appointment);
                $appointment->setRelation('ticket', $ticket);
            }
        }

        return $this->successResponse(
            PatientAppointmentResource::collection($appointments)->response()->getData(true),
            'Daftar jadwal terapi berhasil diambil'
        );
    }

    /**
     * Detail jadwal terapi milik pasien yang sedang terautentikasi.
     */
    public function show(Request $request, string $id): JsonResponse
    {
        $patient = $request->user();
        if (! $patient instanceof Patient || ! $patient->tokenCan('patient:read')) {
            return $this->errorResponse('Akses hanya untuk pasien terverifikasi.', 403);
        }

        $appointment = Appointment::with(['physiotherapist', 'serviceMaster', 'ticket'])
            ->where('patient_id', $patient->id)
            ->find($id);

        if (! $appointment) {
            return $this->errorResponse('Jadwal terapi tidak ditemukan.', 404);
        }

        if (! $appointment->ticket) {
            $ticket = $this->ticketService->ensureForAppointment($appointment);
            $appointment->setRelation('ticket', $ticket);
        }

        return $this->successResponse(
            new PatientAppointmentResource($appointment),
            'Detail jadwal terapi berhasil diambil'
        );
    }

    /**
     * Data e-tiket milik pasien berdasarkan ID jadwal terapi miliknya.
     */
    public function ticket(Request $request, string $id): JsonResponse
    {
        $patient = $request->user();
        if (! $patient instanceof Patient || ! $patient->tokenCan('patient:read')) {
            return $this->errorResponse('Akses hanya untuk pasien terverifikasi.', 403);
        }

        $appointment = Appointment::with(['patient', 'physiotherapist', 'serviceMaster', 'ticket'])
            ->where('patient_id', $patient->id)
            ->find($id);

        if (! $appointment) {
            return $this->errorResponse('Jadwal terapi tidak ditemukan.', 404);
        }

        $ticket = $this->ticketService->ensureForAppointment($appointment);

        return $this->successResponse(
            new PublicTicketResource($ticket),
            'Data e-tiket berhasil diambil'
        );
    }
}
