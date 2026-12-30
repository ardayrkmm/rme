<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Appointment extends Model
{
    use HasUuids, HasFactory, SoftDeletes, \App\Traits\LogsActivity;

    protected $fillable = [
        'visit_number',
        'patient_id',
        'physiotherapist_id',
        'service_master_id',
        'appointment_date',
        'appointment_time',
        'bed_number',
        'complaint',
        'status',
        'notes',
        'reminder_h1_sent_at',
        'reminder_2h_sent_at',
    ];

    protected $casts = [
        'appointment_date' => 'date',
        'reminder_h1_sent_at' => 'datetime',
        'reminder_2h_sent_at' => 'datetime',
    ];

    public function patient()
    {
        return $this->belongsTo(Patient::class);
    }

    public function physiotherapist()
    {
        return $this->belongsTo(Physiotherapist::class);
    }

    public function serviceMaster()
    {
        return $this->belongsTo(ServiceMaster::class);
    }

    public function ticket()
    {
        return $this->hasOne(Ticket::class);
    }
}
