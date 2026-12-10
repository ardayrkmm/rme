<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>E-Tiket {{ $ticket->booking_code }}</title>
    <style>
        @page {
            size: a5 portrait;
            margin: 12mm;
        }
        body {
            margin: 0;
            padding: 0;
            font-family: DejaVu Sans, Arial, sans-serif;
            background-color: #ffffff;
            color: #0f172a;
        }
    </style>
</head>
<body>
    @php
        $appointment = $ticket->appointment;
        $rawClinicName = (string) config('app.name', 'Arummy Fisioterapi');
        $clinicName = ($rawClinicName === '' || strcasecmp($rawClinicName, 'laravel') === 0)
            ? 'Arummy Fisioterapi'
            : $rawClinicName;

        $statusBadgeMap = [
            'pending' => 'background-color: #f1f5f9; color: #1e293b; border: 1px solid #cbd5e1;',
            'confirmed' => 'background-color: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe;',
            'rescheduled' => 'background-color: #fffbeb; color: #92400e; border: 1px solid #fcd34d;',
            'telah_tiba' => 'background-color: #ecfdf5; color: #065f46; border: 1px solid #6ee7b7;',
            'completed' => 'background-color: #1d4ed8; color: #ffffff; border: 1px solid #1d4ed8;',
            'cancelled' => 'background-color: #fff1f2; color: #9f1239; border: 1px solid #fda4af;',
        ];

        $status = $appointment->status ?? 'pending';
        $statusInlineStyle = $statusBadgeMap[$status] ?? $statusBadgeMap['pending'];
    @endphp

    <div style="width: 100%; max-width: 440px; margin: 0 auto; background-color: #ffffff; border: 1px solid #cbd5e1; border-radius: 12px; overflow: hidden;">
        <table width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse: collapse; width: 100%;">
            <tr>
                <td style="background-color: #2563eb; color: #ffffff; padding: 18px 20px; text-align: center;">
                    <div style="font-size: 16px; font-weight: bold; letter-spacing: 0.3px;">{{ $clinicName }}</div>
                    <div style="font-size: 10px; letter-spacing: 1.4px; margin-top: 4px; color: #dbeafe;">E-TIKET RESERVASI FISIOTERAPI</div>
                </td>
            </tr>

            <tr>
                <td style="padding: 18px 20px 14px 20px; text-align: center; border-bottom: 1px dashed #cbd5e1; background-color: #ffffff;">
                    <div style="font-size: 10px; color: #475569; letter-spacing: 1px; text-transform: uppercase; font-weight: bold;">Kode Booking</div>
                    <div style="font-size: 20px; font-weight: bold; color: #1e3a8a; letter-spacing: 1px; margin-top: 4px; font-family: DejaVu Sans Mono, monospace;">
                        {{ $ticket->booking_code }}
                    </div>
                    <div style="margin-top: 12px;">
                        <img src="{{ $qrDataUri }}" alt="QR Code {{ $ticket->booking_code }}" width="150" height="150" style="display: inline-block; width: 150px; height: 150px; border: 1px solid #e2e8f0; padding: 6px; background-color: #ffffff;">
                    </div>
                </td>
            </tr>

            <tr>
                <td style="padding: 14px 20px;">
                    <table width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse: collapse; width: 100%; font-size: 12px;">
                        <tr>
                            <td style="padding: 7px 0; color: #475569; width: 36%; vertical-align: top;">Nama Pasien</td>
                            <td style="padding: 7px 0; color: #0f172a; font-weight: bold; text-align: right;">{{ $appointment->patient->name ?? '-' }}</td>
                        </tr>
                        <tr>
                            <td style="padding: 7px 0; color: #475569; border-top: 1px solid #f1f5f9; vertical-align: top;">Layanan</td>
                            <td style="padding: 7px 0; color: #0f172a; font-weight: bold; text-align: right; border-top: 1px solid #f1f5f9;">{{ $appointment->serviceMaster->name ?? '-' }}</td>
                        </tr>
                        <tr>
                            <td style="padding: 7px 0; color: #475569; border-top: 1px solid #f1f5f9; vertical-align: top;">Terapis</td>
                            <td style="padding: 7px 0; color: #0f172a; font-weight: bold; text-align: right; border-top: 1px solid #f1f5f9;">{{ $appointment->physiotherapist->name ?? '-' }}</td>
                        </tr>
                        <tr>
                            <td style="padding: 7px 0; color: #475569; border-top: 1px solid #f1f5f9; vertical-align: top;">Tanggal</td>
                            <td style="padding: 7px 0; color: #0f172a; font-weight: bold; text-align: right; border-top: 1px solid #f1f5f9;">{{ $tanggalFormatted }}</td>
                        </tr>
                        <tr>
                            <td style="padding: 7px 0; color: #475569; border-top: 1px solid #f1f5f9; vertical-align: top;">Jam Sesi</td>
                            <td style="padding: 7px 0; color: #0f172a; font-weight: bold; text-align: right; border-top: 1px solid #f1f5f9;">{{ $timeRange }}</td>
                        </tr>
                        <tr>
                            <td style="padding: 8px 0 4px 0; color: #475569; border-top: 1px solid #f1f5f9; vertical-align: middle;">Status</td>
                            <td style="padding: 8px 0 4px 0; text-align: right; border-top: 1px solid #f1f5f9; vertical-align: middle;">
                                <span style="display: inline-block; padding: 3px 10px; border-radius: 999px; font-size: 11px; font-weight: bold; {{ $statusInlineStyle }}">
                                    {{ $statusLabel }}
                                </span>
                            </td>
                        </tr>
                    </table>
                </td>
            </tr>

            <tr>
                <td style="background-color: #f8fafc; padding: 12px 20px; border-top: 1px solid #e2e8f0; text-align: center; font-size: 11px; color: #475569; line-height: 1.5;">
                    Harap datang 10 menit sebelum jadwal sesi. Tunjukkan e-tiket ini kepada staf klinik saat kedatangan.
                </td>
            </tr>
        </table>
    </div>
</body>
</html>
