<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PatientDeviceToken extends Model
{
    use HasUuids, HasFactory;

    protected $fillable = [
        'patient_id',
        'personal_access_token_id',
        'fcm_token',
        'device_name',
    ];

    public function patient()
    {
        return $this->belongsTo(Patient::class);
    }
}
