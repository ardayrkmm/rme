<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\Ticket;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

class TicketService
{
    public const STATUS_LABELS = [
        'pending' => 'Menunggu',
        'confirmed' => 'Terkonfirmasi',
        'rescheduled' => 'Dijadwalkan Ulang',
        'telah_tiba' => 'Telah Tiba',
        'completed' => 'Selesai',
        'cancelled' => 'Dibatalkan',
    ];

    /**
     * Buat e-tiket unik untuk appointment baru (idempoten).
     */
    public function generateForAppointment(Appointment $appointment): Ticket
    {
        $existing = Ticket::where('appointment_id', $appointment->id)->first();
        if ($existing) {
            return $existing;
        }

        return DB::transaction(function () use ($appointment) {
            $lockedExisting = Ticket::where('appointment_id', $appointment->id)->lockForUpdate()->first();
            if ($lockedExisting) {
                return $lockedExisting;
            }

            $dateCode = Carbon::parse($appointment->appointment_date)->format('Ymd');
            $prefix = "FSX-{$dateCode}-";

            $lastCode = Ticket::where('booking_code', 'like', "{$prefix}%")
                ->lockForUpdate()
                ->orderByDesc('booking_code')
                ->value('booking_code');

            $nextNumber = 1;
            if ($lastCode) {
                $suffix = (int) Str::afterLast($lastCode, '-');
                $nextNumber = $suffix + 1;
            }

            $bookingCode = $prefix.str_pad((string) $nextNumber, 3, '0', STR_PAD_LEFT);

            do {
                $token = Str::random(40);
            } while (Ticket::where('token', $token)->exists());

            return Ticket::create([
                'appointment_id' => $appointment->id,
                'booking_code' => $bookingCode,
                'token' => $token,
            ]);
        });
    }

    /**
     * Pastikan appointment memiliki tiket (auto-generate untuk data lama bila belum ada).
     */
    public function ensureForAppointment(Appointment $appointment): Ticket
    {
        $ticket = $appointment->ticket ?: Ticket::where('appointment_id', $appointment->id)->first();
        if (! $ticket) {
            $ticket = $this->generateForAppointment($appointment);
        }

        return $ticket->loadMissing([
            'appointment.patient',
            'appointment.physiotherapist',
            'appointment.serviceMaster',
            'validator',
        ]);
    }

    /**
     * Cari tiket berdasarkan kode booking, token, UUID tiket, atau URL e-tiket publik.
     */
    public function findByCodeOrToken(string $rawInput): ?Ticket
    {
        $query = trim($rawInput);
        if ($query === '') {
            return null;
        }

        if (str_contains($query, '/tiket/')) {
            $path = parse_url($query, PHP_URL_PATH) ?: $query;
            $segments = array_values(array_filter(explode('/', $path)));
            $tiketIndex = array_search('tiket', $segments, true);
            if ($tiketIndex !== false && isset($segments[$tiketIndex + 1])) {
                $query = $segments[$tiketIndex + 1];
            }
        }

        return Ticket::with([
            'appointment.patient',
            'appointment.physiotherapist',
            'appointment.serviceMaster',
            'validator',
        ])
            ->whereHas('appointment')
            ->where(function ($q) use ($query) {
                $q->where('id', $query)
                    ->orWhere('token', $query)
                    ->orWhere('booking_code', strtoupper($query));
            })
            ->first();
    }

    /**
     * Validasi check-in tiket oleh staf/admin/fisioterapis dan ubah status appointment menjadi telah_tiba.
     *
     * @throws ValidationException
     */
    public function validateCheckIn(Ticket $ticket, User $staff): Ticket
    {
        if (! $staff->can('manage', Appointment::class)) {
            throw ValidationException::withMessages([
                'code' => 'Anda tidak memiliki izin untuk memvalidasi e-tiket.',
            ]);
        }

        return DB::transaction(function () use ($ticket, $staff) {
            $lockedTicket = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
            $appointment = Appointment::query()->lockForUpdate()->findOrFail($lockedTicket->appointment_id);

            if ($appointment->status === 'telah_tiba' || $lockedTicket->checked_in_at !== null) {
                $waktu = $lockedTicket->checked_in_at
                    ? $lockedTicket->checked_in_at->copy()->timezone('Asia/Jakarta')->format('d/m/Y H:i')
                    : '-';

                throw ValidationException::withMessages([
                    'code' => "Tiket {$lockedTicket->booking_code} sudah check-in pada {$waktu} WIB.",
                ]);
            }

            if ($appointment->status === 'cancelled') {
                throw ValidationException::withMessages([
                    'code' => "Tiket {$lockedTicket->booking_code} tidak dapat divalidasi karena janji temu telah dibatalkan.",
                ]);
            }

            if ($appointment->status === 'completed') {
                throw ValidationException::withMessages([
                    'code' => "Sesi untuk tiket {$lockedTicket->booking_code} sudah selesai.",
                ]);
            }

            $lockedTicket->update([
                'validated_by' => $staff->id,
                'checked_in_at' => now(),
            ]);

            $appointment->update([
                'status' => 'telah_tiba',
            ]);

            return $lockedTicket->fresh([
                'appointment.patient',
                'appointment.physiotherapist',
                'appointment.serviceMaster',
                'validator',
            ]);
        });
    }

    /**
     * Bangun URL halaman e-tiket publik pada frontend React E-Tiket.
     */
    public function buildPublicTicketUrl(Ticket $ticket): string
    {
        $baseUrl = rtrim((string) config('app.etiket_frontend_url', 'http://localhost:5174'), '/');

        return "{$baseUrl}/tiket/{$ticket->token}";
    }

    /**
     * Bangun URL unduh PDF publik pada backend.
     */
    public function buildPublicPdfUrl(Ticket $ticket): string
    {
        return url("/api/v1/public/tickets/{$ticket->token}/pdf");
    }

    /**
     * Format nomor telepon pasien ke format internasional 62... untuk tautan wa.me.
     */
    public function formatWhatsappNumber(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        if ($digits === '') {
            return null;
        }

        if (str_starts_with($digits, '0')) {
            return '62'.substr($digits, 1);
        }

        if (str_starts_with($digits, '8')) {
            return '62'.$digits;
        }

        return $digits;
    }

    /**
     * Susun tautan wa.me untuk mengirim e-tiket ke pasien (khusus staf).
     */
    public function buildWhatsAppUrl(Ticket $ticket, ?Appointment $appointment = null): ?string
    {
        if (! $appointment) {
            $ticket->loadMissing(['appointment.patient', 'appointment.physiotherapist', 'appointment.serviceMaster']);
            $appointment = $ticket->appointment;
        } else {
            $appointment->loadMissing(['patient', 'physiotherapist', 'serviceMaster']);
        }

        $patient = $appointment?->patient;

        if (! $appointment || ! $patient) {
            return null;
        }

        $waNumber = $this->formatWhatsappNumber($patient->phone);
        if (! $waNumber) {
            return null;
        }

        $clinicName = config('app.name', 'Arummy Fisioterapi');
        $tanggal = $this->formatIndonesianDate($appointment->appointment_date);
        $timeRange = $this->formatTimeRange($appointment);
        $ticketUrl = $this->buildPublicTicketUrl($ticket);
        $serviceName = $appointment->serviceMaster->name ?? '-';
        $therapistName = $appointment->physiotherapist->name ?? '-';

        $message = implode("\n", [
            "Halo {$patient->name},",
            "Berikut adalah e-tiket jadwal fisioterapi Anda di *{$clinicName}*:",
            '',
            "Kode Booking: *{$ticket->booking_code}*",
            "Layanan: {$serviceName}",
            "Terapis: {$therapistName}",
            "Tanggal: {$tanggal}",
            "Jam: {$timeRange}",
            '',
            'Lihat & unduh e-tiket Anda di sini:',
            $ticketUrl,
            '',
            'Mohon tunjukkan e-tiket ini kepada staf klinik saat kedatangan. Terima kasih.',
        ]);

        return "https://wa.me/{$waNumber}?text=".rawurlencode($message);
    }

    /**
     * Hasilkan QR Code SVG base64 data URI untuk tampilan PDF DomPDF.
     */
    public function buildQrDataUri(Ticket $ticket, int $size = 150): string
    {
        $url = $this->buildPublicTicketUrl($ticket);
        $svg = QrCode::format('svg')->size($size)->margin(1)->generate($url);

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    public function getStatusLabel(string $status): string
    {
        return self::STATUS_LABELS[$status] ?? ucfirst(str_replace('_', ' ', $status));
    }

    public function formatIndonesianDate($date): string
    {
        if (! $date) {
            return '-';
        }

        return Carbon::parse($date)->locale('id')->translatedFormat('l, d F Y');
    }

    public function formatTimeRange(Appointment $appointment): string
    {
        $timeStr = substr((string) $appointment->appointment_time, 0, 5);
        if ($timeStr === '') {
            return '-';
        }

        $duration = (int) ($appointment->serviceMaster->duration ?? 60);
        if ($duration <= 0) {
            $duration = 60;
        }

        $start = Carbon::today()->setTimeFromTimeString($timeStr.':00');
        $end = $start->copy()->addMinutes($duration);

        return $start->format('H:i').' - '.$end->format('H:i').' WIB';
    }
}
