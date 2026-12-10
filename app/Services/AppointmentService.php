<?php

namespace App\Services;

use App\Interfaces\AppointmentServiceInterface;
use App\Interfaces\AppointmentRepositoryInterface;
use App\Jobs\SendPatientNotificationJob;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Exception;

class AppointmentService implements AppointmentServiceInterface
{
    protected $appointmentRepository;
    protected $ticketService;

    public function __construct(
        AppointmentRepositoryInterface $appointmentRepository,
        TicketService $ticketService
    ) {
        $this->appointmentRepository = $appointmentRepository;
        $this->ticketService = $ticketService;
    }

    public function getPaginatedAppointments(array $filters = [], int $perPage = 15)
    {
        return $this->appointmentRepository->getPaginated($filters, $perPage);
    }

    public function getHistoryPaginated(array $filters = [], int $perPage = 15)
    {
        return $this->appointmentRepository->getHistoryPaginated($filters, $perPage);
    }

    public function getAppointmentById(string $id)
    {
        $appointment = $this->appointmentRepository->findByIdWithTrashed($id, ['patient', 'physiotherapist', 'serviceMaster', 'ticket']);

        if (!$appointment) {
            throw new Exception('Temu janji tidak ditemukan', 404);
        }

        return $appointment;
    }

    public function createAppointment(array $data)
    {
        // Prevent double booking for the same physiotherapist
        $existing = \App\Models\Appointment::where('physiotherapist_id', $data['physiotherapist_id'])
            ->whereDate('appointment_date', $data['appointment_date'])
            ->whereTime('appointment_time', '>=', substr($data['appointment_time'], 0, 5) . ':00')
            ->whereTime('appointment_time', '<=', substr($data['appointment_time'], 0, 5) . ':59')
            ->whereNotIn('status', ['cancelled'])
            ->first();

        if ($existing) {
            throw new Exception('Fisioterapis sudah memiliki jadwal pada tanggal dan jam tersebut.', 422);
        }

        $data['status'] = 'pending';

        return DB::transaction(function () use ($data) {
            $appointment = $this->appointmentRepository->create($data);
            $this->ticketService->generateForAppointment($appointment);

            return $appointment->load(['patient', 'physiotherapist', 'serviceMaster', 'ticket']);
        });
    }

    public function updateAppointment(string $id, array $data)
    {
        $appointment = $this->appointmentRepository->find($id);

        if (!$appointment) {
            throw new Exception('Temu janji tidak ditemukan', 404);
        }

        if (
            isset($data['physiotherapist_id'], $data['appointment_date'], $data['appointment_time']) &&
            ($data['status'] ?? $appointment->status) !== 'cancelled'
        ) {
            $existing = \App\Models\Appointment::where('physiotherapist_id', $data['physiotherapist_id'])
                ->whereDate('appointment_date', $data['appointment_date'])
                ->whereTime('appointment_time', '>=', substr($data['appointment_time'], 0, 5) . ':00')
                ->whereTime('appointment_time', '<=', substr($data['appointment_time'], 0, 5) . ':59')
                ->where('id', '!=', $id)
                ->whereNotIn('status', ['cancelled'])
                ->first();

            if ($existing) {
                throw new Exception('Fisioterapis sudah memiliki jadwal pada tanggal dan jam tersebut.', 422);
            }
        }

        $oldDate = $appointment->appointment_date?->format('Y-m-d');
        $oldTime = substr((string) $appointment->appointment_time, 0, 5);
        $oldStatus = $appointment->status;

        $newDate = isset($data['appointment_date'])
            ? Carbon::parse($data['appointment_date'])->format('Y-m-d')
            : $oldDate;
        $newTime = isset($data['appointment_time'])
            ? substr((string) $data['appointment_time'], 0, 5)
            : $oldTime;
        $newStatus = $data['status'] ?? $oldStatus;

        $scheduleChanged = ($newDate !== $oldDate || $newTime !== $oldTime);
        if ($scheduleChanged) {
            $data['reminder_h1_sent_at'] = null;
            $data['reminder_2h_sent_at'] = null;
        }

        $updated = $this->appointmentRepository->update($id, $data);

        if ($updated) {
            if ($oldStatus !== 'cancelled' && $newStatus === 'cancelled') {
                $this->dispatchCancelledNotification($updated);
            } elseif ($scheduleChanged && $newStatus !== 'cancelled' && $newStatus !== 'completed') {
                $this->dispatchRescheduledNotification($updated);
            }
        }

        return $updated;
    }

    public function rescheduleAppointment(string $id, array $data)
    {
        $appointment = $this->appointmentRepository->find($id);

        if (!$appointment) {
            throw new Exception('Jadwal temu janji tidak ditemukan', 404);
        }

        if (in_array($appointment->status, ['completed', 'cancelled'])) {
            throw new Exception('Tidak dapat mengubah jadwal yang sudah selesai atau dibatalkan', 400);
        }

        // Prevent double booking on reschedule
        $existing = \App\Models\Appointment::where('physiotherapist_id', $appointment->physiotherapist_id)
            ->whereDate('appointment_date', $data['appointment_date'])
            ->whereTime('appointment_time', '>=', substr($data['appointment_time'], 0, 5) . ':00')
            ->whereTime('appointment_time', '<=', substr($data['appointment_time'], 0, 5) . ':59')
            ->where('id', '!=', $id)
            ->whereNotIn('status', ['cancelled'])
            ->first();

        if ($existing) {
            throw new Exception('Fisioterapis sudah memiliki jadwal pada tanggal dan jam tersebut.', 422);
        }

        $updateData = [
            'appointment_date' => $data['appointment_date'],
            'appointment_time' => $data['appointment_time'],
            'status' => 'rescheduled',
            'reminder_h1_sent_at' => null,
            'reminder_2h_sent_at' => null,
        ];

        $updated = $this->appointmentRepository->update($id, $updateData);
        if ($updated) {
            $this->dispatchRescheduledNotification($updated);
        }

        return $updated;
    }

    public function cancelAppointment(string $id, array $data = [])
    {
        $appointment = $this->appointmentRepository->find($id);

        if (!$appointment) {
            throw new Exception('Jadwal temu janji tidak ditemukan', 404);
        }

        if ($appointment->status === 'completed') {
            throw new Exception('Tidak dapat membatalkan jadwal yang sudah selesai', 400);
        }

        $wasCancelled = $appointment->status === 'cancelled';
        $updateData = ['status' => 'cancelled'];
        
        if (isset($data['notes'])) {
            $updateData['notes'] = $appointment->notes . "\n[Alasan Batal]: " . $data['notes'];
        }

        $updated = $this->appointmentRepository->update($id, $updateData);
        if ($updated && ! $wasCancelled) {
            $this->dispatchCancelledNotification($updated);
        }

        return $updated;
    }

    private function dispatchRescheduledNotification($appointment): void
    {
        if (! $appointment->patient_id) {
            return;
        }

        SendPatientNotificationJob::dispatch(
            $appointment->patient_id,
            'Perubahan Jadwal Terapi',
            'Jadwal sesi terapi Anda diperbarui',
            [
                'type' => 'appointment_rescheduled',
                'appointment_id' => $appointment->id,
            ]
        );
    }

    private function dispatchCancelledNotification($appointment): void
    {
        if (! $appointment->patient_id) {
            return;
        }

        SendPatientNotificationJob::dispatch(
            $appointment->patient_id,
            'Pembatalan Jadwal Terapi',
            'Jadwal sesi terapi Anda dibatalkan',
            [
                'type' => 'appointment_cancelled',
                'appointment_id' => $appointment->id,
            ]
        );
    }

    public function deleteAppointment(string $id)
    {
        return $this->appointmentRepository->delete($id);
    }
}
