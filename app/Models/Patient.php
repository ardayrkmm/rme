<?php

namespace App\Models;

use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Laravel\Sanctum\HasApiTokens;

class Patient extends Model
{
    use HasApiTokens, HasUuids, HasFactory, SoftDeletes, \App\Traits\LogsActivity;

    protected static function booted(): void
    {
        static::updated(function (Patient $patient) {
            $originalBirthDate = $patient->getOriginal('birth_date');
            $oldDate = $originalBirthDate instanceof DateTimeInterface
                ? $originalBirthDate->format('Y-m-d')
                : ($originalBirthDate ? Carbon::parse($originalBirthDate)->format('Y-m-d') : null);
            $newDate = $patient->birth_date?->format('Y-m-d');

            if ($oldDate !== $newDate || $patient->wasChanged('medical_record_number')) {
                $patient->deviceTokens()->delete();
                $patient->tokens()->delete();
            }
        });
    }

    protected $fillable = [
        'medical_record_number',
        'nik',
        'name',
        'birth_date',
        'patient_category_id',
        'gender_id',
        'blood_type',
        'address',
        'phone',
        'email',
        'occupation',
        'marital_status',
        'emergency_contact_name',
        'emergency_contact_phone',
        'medical_history',
        'allergies',
    ];

    protected $casts = [
        'birth_date' => 'date',
    ];

    public function appointments()
    {
        return $this->hasMany(Appointment::class);
    }

    public function medicalRecords()
    {
        return $this->hasMany(MedicalRecord::class);
    }

    public function category()
    {
        return $this->belongsTo(PatientCategory::class, 'patient_category_id');
    }

    public function gender()
    {
        return $this->belongsTo(Gender::class, 'gender_id');
    }

    public function deviceTokens()
    {
        return $this->hasMany(PatientDeviceToken::class);
    }
}
