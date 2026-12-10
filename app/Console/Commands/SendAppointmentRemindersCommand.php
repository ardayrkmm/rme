<?php

namespace App\Console\Commands;

use App\Jobs\SendPatientNotificationJob;
use App\Models\Appointment;
use Carbon\Carbon;
use Illuminate\Console\Command;

class SendAppointmentRemindersCommand extends Command
{
    protected $signature = 'appointments:send-reminders';
    protected $description = 'Kirim pengingat jadwal terapi H-1 pukul 18.00 dan 2 jam sebelum sesi via queue tanpa duplikasi';

    private const SCHEDULED_STATUSES = ['pending', 'confirmed', 'rescheduled'];

    public function handle(): int
    {
        $now = Carbon::now('Asia/Jakarta');
        $tomorrowDate = $now->copy()->addDay()->toDateString();
        $preSessionHours = max(1, (int) config('fcm.pre_session_hours', 2));
        $windowEnd = $now->copy()->addHours($preSessionHours);

        $h1Count = $this->dispatchH1Reminders($now, $tomorrowDate);
        $preSessionCount = $this->dispatchPreSessionReminders($now, $windowEnd);

        $this->info("Pengingat dijadwalkan ke queue: H-1={$h1Count}, Pra-sesi={$preSessionCount}");

        return self::SUCCESS;
    }

    private function dispatchH1Reminders(Carbon $now, string $tomorrowDate): int
    {
        $h1TriggerTime = $now->copy()->setTime(18, 0, 0);
        if ($now->lt($h1TriggerTime)) {
            return 0;
        }

        $count = 0;

        $appointments = Appointment::query()
            ->whereIn('status', self::SCHEDULED_STATUSES)
            ->whereDate('appointment_date', $tomorrowDate)
            ->whereNull('reminder_h1_sent_at')
            ->whereHas('patient.deviceTokens')
            ->get(['id', 'patient_id', 'appointment_date', 'appointment_time']);

        foreach ($appointments as $appointment) {
            $claimed = Appointment::whereKey($appointment->id)
                ->whereNull('reminder_h1_sent_at')
                ->update(['reminder_h1_sent_at' => now()]);

            if ($claimed === 0) {
                continue;
            }

            $timeText = $this->formatClock($appointment->appointment_time);
            SendPatientNotificationJob::dispatch(
                $appointment->patient_id,
                'Pengingat Jadwal Terapi',
                "Pengingat sesi terapi besok pukul {$timeText}",
                [
                    'type' => 'reminder_h1',
                    'appointment_id' => $appointment->id,
                ]
            );
            $count++;
        }

        return $count;
    }

    private function dispatchPreSessionReminders(Carbon $now, Carbon $windowEnd): int
    {
        $count = 0;
        $dates = array_values(array_unique([
            $now->toDateString(),
            $windowEnd->toDateString(),
        ]));

        $appointments = Appointment::query()
            ->whereIn('status', self::SCHEDULED_STATUSES)
            ->whereIn('appointment_date', $dates)
            ->whereNull('reminder_2h_sent_at')
            ->whereHas('patient.deviceTokens')
            ->get(['id', 'patient_id', 'appointment_date', 'appointment_time']);

        foreach ($appointments as $appointment) {
            $sessionStart = $this->parseSessionStart($appointment->appointment_date, $appointment->appointment_time);
            if (! $sessionStart || $sessionStart->lte($now) || $sessionStart->gt($windowEnd)) {
                continue;
            }

            $claimed = Appointment::whereKey($appointment->id)
                ->whereNull('reminder_2h_sent_at')
                ->update(['reminder_2h_sent_at' => now()]);

            if ($claimed === 0) {
                continue;
            }

            $timeText = $this->formatClock($appointment->appointment_time);
            SendPatientNotificationJob::dispatch(
                $appointment->patient_id,
                'Pengingat Jadwal Terapi',
                "Sesi terapi Anda dimulai pukul {$timeText}",
                [
                    'type' => 'reminder_2h',
                    'appointment_id' => $appointment->id,
                ]
            );
            $count++;
        }

        return $count;
    }

    private function parseSessionStart($date, ?string $time): ?Carbon
    {
        if (! $date || ! $time) {
            return null;
        }

        $dateStr = $date instanceof Carbon ? $date->format('Y-m-d') : (string) $date;
        $hhmm = substr(trim($time), 0, 5);
        if ($hhmm === '') {
            return null;
        }

        return Carbon::createFromFormat('Y-m-d H:i', "{$dateStr} {$hhmm}", 'Asia/Jakarta');
    }

    private function formatClock(?string $time): string
    {
        $hhmm = substr(trim((string) $time), 0, 5);

        return $hhmm !== '' ? str_replace(':', '.', $hhmm) : '-';
    }
}
