<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ClinicScheduleSetting extends Model
{
    use HasUuids, HasFactory;

    protected $fillable = [
        'day_of_week',
        'is_open',
        'open_time',
        'close_time',
        'slot_duration_minutes',
        'excluded_slots',
        'custom_slots',
    ];

    protected $casts = [
        'day_of_week' => 'integer',
        'is_open' => 'boolean',
        'slot_duration_minutes' => 'integer',
        'excluded_slots' => 'array',
        'custom_slots' => 'array',
    ];
}
