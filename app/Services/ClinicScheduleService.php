<?php

namespace App\Services;

use App\Models\ClinicScheduleSetting;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ClinicScheduleService
{
    private const DAY_NAMES = [
        0 => 'Minggu',
        1 => 'Senin',
        2 => 'Selasa',
        3 => 'Rabu',
        4 => 'Kamis',
        5 => 'Jumat',
        6 => 'Sabtu',
    ];

    // Urutan tampilan Senin (1) .. Sabtu (6) .. Minggu (0)
    private const DISPLAY_ORDER = [1, 2, 3, 4, 5, 6, 0];

    public function ensureDefaults(): void
    {
        $existingDays = ClinicScheduleSetting::pluck('day_of_week')->all();
        $missing = array_diff(array_keys(self::DAY_NAMES), $existingDays);

        foreach ($missing as $day) {
            ClinicScheduleSetting::firstOrCreate(
                ['day_of_week' => $day],
                [
                    'is_open' => true,
                    'open_time' => '08:00',
                    'close_time' => '20:00',
                    'slot_duration_minutes' => 60,
                    'excluded_slots' => [],
                    'custom_slots' => null,
                ]
            );
        }
    }

    public function getAllSettings(): array
    {
        $this->ensureDefaults();

        $byDay = ClinicScheduleSetting::all()->keyBy('day_of_week');
        $result = [];

        foreach (self::DISPLAY_ORDER as $day) {
            $setting = $byDay->get($day);
            if ($setting) {
                $result[] = $this->formatSetting($setting);
            }
        }

        return $result;
    }

    public function getSlotsForDate(string $date): array
    {
        $this->ensureDefaults();

        $parsed = Carbon::parse($date, 'Asia/Jakarta');
        $dayOfWeek = $parsed->dayOfWeek;
        $setting = ClinicScheduleSetting::where('day_of_week', $dayOfWeek)->firstOrFail();

        $formatted = $this->formatSetting($setting);
        $formatted['date'] = $parsed->toDateString();

        return $formatted;
    }

    public function updateSettings(array $days): array
    {
        $this->ensureDefaults();

        DB::transaction(function () use ($days) {
            foreach ($days as $dayInput) {
                $dayOfWeek = (int) $dayInput['day_of_week'];
                $excluded = $this->normalizeSlots($dayInput['excluded_slots'] ?? []);
                $custom = isset($dayInput['custom_slots']) && is_array($dayInput['custom_slots'])
                    ? $this->normalizeSlots($dayInput['custom_slots'])
                    : null;

                if (is_array($custom) && count($custom) === 0) {
                    $custom = null;
                }

                ClinicScheduleSetting::updateOrCreate(
                    ['day_of_week' => $dayOfWeek],
                    [
                        'is_open' => (bool) ($dayInput['is_open'] ?? true),
                        'open_time' => substr((string) ($dayInput['open_time'] ?? '08:00'), 0, 5),
                        'close_time' => substr((string) ($dayInput['close_time'] ?? '20:00'), 0, 5),
                        'slot_duration_minutes' => max(15, min(240, (int) ($dayInput['slot_duration_minutes'] ?? 60))),
                        'excluded_slots' => $excluded,
                        'custom_slots' => $custom,
                    ]
                );
            }
        });

        return $this->getAllSettings();
    }

    public function generateSlotsForSetting(ClinicScheduleSetting $setting): array
    {
        if (!$setting->is_open) {
            return [];
        }

        $excluded = $this->normalizeSlots($setting->excluded_slots ?? []);

        if (is_array($setting->custom_slots) && count($setting->custom_slots) > 0) {
            $custom = $this->normalizeSlots($setting->custom_slots);
            return array_values(array_diff($custom, $excluded));
        }

        $startMinutes = $this->toMinutes($setting->open_time ?: '08:00');
        $endMinutes = $this->toMinutes($setting->close_time ?: '20:00');
        $step = max(15, (int) ($setting->slot_duration_minutes ?: 60));

        if ($startMinutes > $endMinutes) {
            return [];
        }

        $slots = [];
        for ($m = $startMinutes; $m <= $endMinutes; $m += $step) {
            $formatted = sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
            if (!in_array($formatted, $excluded, true)) {
                $slots[] = $formatted;
            }
        }

        return $slots;
    }

    private function formatSetting(ClinicScheduleSetting $setting): array
    {
        return [
            'id' => $setting->id,
            'day_of_week' => $setting->day_of_week,
            'day_name' => self::DAY_NAMES[$setting->day_of_week] ?? '-',
            'is_open' => (bool) $setting->is_open,
            'open_time' => $setting->open_time,
            'close_time' => $setting->close_time,
            'slot_duration_minutes' => (int) $setting->slot_duration_minutes,
            'excluded_slots' => $this->normalizeSlots($setting->excluded_slots ?? []),
            'custom_slots' => is_array($setting->custom_slots)
                ? $this->normalizeSlots($setting->custom_slots)
                : null,
            'slots' => $this->generateSlotsForSetting($setting),
        ];
    }

    private function normalizeSlots(array $slots): array
    {
        $valid = [];
        foreach ($slots as $slot) {
            $trimmed = substr(trim((string) $slot), 0, 5);
            if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $trimmed)) {
                $valid[$trimmed] = $trimmed;
            }
        }
        $list = array_values($valid);
        sort($list);
        return $list;
    }

    private function toMinutes(string $hhmm): int
    {
        $parts = explode(':', substr(trim($hhmm), 0, 5));
        $h = (int) ($parts[0] ?? 8);
        $m = (int) ($parts[1] ?? 0);
        return ($h * 60) + $m;
    }
}
