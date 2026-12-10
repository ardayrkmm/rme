<?php

namespace Tests\Feature\Api\V1;

use App\Enums\RoleEnum;
use App\Jobs\SendPatientNotificationJob;
use App\Models\Appointment;
use App\Models\Patient;
use App\Models\PatientCategory;
use App\Models\PatientDeviceToken;
use App\Models\Physiotherapist;
use App\Models\ServiceCategory;
use App\Models\ServiceMaster;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PatientNotificationFeatureTest extends TestCase
{
    use RefreshDatabase;

    protected User $staff;
    protected Patient $patient;
    protected Patient $otherPatient;
    protected Physiotherapist $physio;
    protected ServiceMaster $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = User::factory()->create(['role' => RoleEnum::STAFF]);
        $patientCategory = PatientCategory::create(['name' => 'Umum']);
        $serviceCategory = ServiceCategory::create(['name' => 'Fisioterapi']);

        $this->patient = Patient::create([
            'patient_category_id' => $patientCategory->id,
            'medical_record_number' => 'RM-NTF-001',
            'name' => 'Budi Notif',
            'nik' => '3301010101010091',
            'birth_date' => '1990-02-10',
            'phone' => '081234567091',
        ]);

        $this->otherPatient = Patient::create([
            'patient_category_id' => $patientCategory->id,
            'medical_record_number' => 'RM-NTF-002',
            'name' => 'Siti Notif',
            'nik' => '3301010101010092',
            'birth_date' => '1993-04-20',
            'phone' => '081234567092',
        ]);

        $this->physio = Physiotherapist::create([
            'name' => 'Dr. Rina Fisio',
            'email' => 'rina.notif@klinik.test',
            'phone' => '081299990091',
            'specialization' => 'Ortopedi',
            'gender' => 'P',
            'status' => 'active',
        ]);

        $this->service = new ServiceMaster([
            'service_category_id' => $serviceCategory->id,
            'category' => 'Fisioterapi',
            'code' => 'SVC-NTF-01',
            'name' => 'Terapi Bahu',
            'base_price' => 150000,
            'duration' => 45,
            'is_active' => true,
        ]);
        $this->service->setAttribute('price', 150000);
        unset($this->service->base_price);
        $this->service->save();
    }

    public function test_patient_can_register_list_delete_fcm_token_and_logout_cleans_it_up(): void
    {
        $loginA = $this->postJson('/api/v1/patient-auth/login', [
            'medical_record_number' => 'RM-NTF-001',
            'birth_date' => '1990-02-10',
            'device_name' => 'HP Budi',
        ])->json('data.token');

        $loginB = $this->postJson('/api/v1/patient-auth/login', [
            'medical_record_number' => 'RM-NTF-002',
            'birth_date' => '1993-04-20',
            'device_name' => 'HP Siti',
        ])->json('data.token');

        // Token staf ditolak di endpoint device-tokens pasien
        $this->actingAs($this->staff, 'sanctum')
            ->postJson('/api/v1/my/device-tokens', ['fcm_token' => 'fcm-staff'])
            ->assertStatus(403);

        // Pasien mendaftarkan token FCM
        $storeRes = $this->withToken($loginA)
            ->postJson('/api/v1/my/device-tokens', [
                'fcm_token' => 'fcm-token-budi-123',
            ]);
        $storeRes->assertStatus(201);
        $deviceTokenId = $storeRes->json('data.id');

        // Daftar token milik pasien sendiri
        $this->withToken($loginA)
            ->getJson('/api/v1/my/device-tokens')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        // Pasien lain tidak bisa menghapus token Budi
        $this->withToken($loginB)
            ->deleteJson("/api/v1/my/device-tokens/{$deviceTokenId}")
            ->assertStatus(404);

        // Logout Budi ikut menghapus token FCM perangkat tersebut
        $this->withToken($loginA)
            ->postJson('/api/v1/patient-auth/logout')
            ->assertStatus(200);

        $this->assertDatabaseCount('patient_device_tokens', 0);
    }

    public function test_staff_revoking_patient_access_token_deletes_matching_fcm_token(): void
    {
        $login = $this->postJson('/api/v1/patient-auth/login', [
            'medical_record_number' => 'RM-NTF-001',
            'birth_date' => '1990-02-10',
            'device_name' => 'HP Hilang',
        ])->json('data.token');

        $this->withToken($login)
            ->postJson('/api/v1/my/device-tokens', ['fcm_token' => 'fcm-hilang-1'])
            ->assertStatus(201);

        $tokenId = $this->patient->tokens()->firstOrFail()->id;

        $this->actingAs($this->staff, 'sanctum')
            ->deleteJson("/api/v1/patients/{$this->patient->id}/tokens/{$tokenId}")
            ->assertStatus(200);

        $this->assertDatabaseCount('patient_device_tokens', 0);
    }

    public function test_reminder_command_sends_h1_at_1800_and_2h_before_once_and_skips_cancelled(): void
    {
        Queue::fake();

        PatientDeviceToken::create([
            'patient_id' => $this->patient->id,
            'fcm_token' => 'fcm-budi-reminder',
            'device_name' => 'HP Budi',
        ]);

        // 1. Jadwal H-1 terjadwal -> hanya dikirim mulai pukul 18.00
        $h1 = Appointment::create([
            'patient_id' => $this->patient->id,
            'physiotherapist_id' => $this->physio->id,
            'service_master_id' => $this->service->id,
            'appointment_date' => '2026-12-11',
            'appointment_time' => '10:00:00',
            'status' => 'confirmed',
            'complaint' => 'Nyeri rahasia medis',
        ]);

        // 2. Jadwal 2 jam sebelum sesi hari ini pukul 19.30 -> dikirim pukul 18.00
        $twoHours = Appointment::create([
            'patient_id' => $this->patient->id,
            'physiotherapist_id' => $this->physio->id,
            'service_master_id' => $this->service->id,
            'appointment_date' => '2026-12-10',
            'appointment_time' => '19:30:00',
            'status' => 'pending',
        ]);

        // 3. Jadwal cancelled besok -> tidak boleh dikirim
        Appointment::create([
            'patient_id' => $this->patient->id,
            'physiotherapist_id' => $this->physio->id,
            'service_master_id' => $this->service->id,
            'appointment_date' => '2026-12-11',
            'appointment_time' => '14:00:00',
            'status' => 'cancelled',
        ]);

        // Sebelum pukul 18.00 (17:45) -> H-1 belum boleh terkirim
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 17, 45, 0, 'Asia/Jakarta'));
        $this->artisan('appointments:send-reminders')->assertExitCode(0);
        Queue::assertPushed(SendPatientNotificationJob::class, 1);

        // Pukul 18.00 -> H-1 terkirim sekali, 2h tidak dikirim dua kali
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 18, 0, 0, 'Asia/Jakarta'));
        $this->artisan('appointments:send-reminders')->assertExitCode(0);
        Queue::assertPushed(SendPatientNotificationJob::class, 2);

        Queue::assertPushed(SendPatientNotificationJob::class, function (SendPatientNotificationJob $job) use ($h1) {
            return $job->patientId === $this->patient->id
                && $job->body === 'Pengingat sesi terapi besok pukul 10.00'
                && ! str_contains($job->body, 'Budi')
                && ! str_contains($job->body, 'Nyeri')
                && ($job->data['appointment_id'] ?? null) === $h1->id;
        });

        Queue::assertPushed(SendPatientNotificationJob::class, function (SendPatientNotificationJob $job) use ($twoHours) {
            return $job->patientId === $this->patient->id
                && $job->body === 'Sesi terapi Anda dimulai pukul 19.30'
                && ! str_contains($job->body, 'Budi')
                && ($job->data['appointment_id'] ?? null) === $twoHours->id;
        });

        // Jalankan ulang pukul 18.15 -> tidak boleh terkirim dua kali
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 18, 15, 0, 'Asia/Jakarta'));
        $this->artisan('appointments:send-reminders')->assertExitCode(0);
        Queue::assertPushed(SendPatientNotificationJob::class, 2);

        Carbon::setTestNow();
    }

    public function test_reschedule_and_cancel_queue_minimal_patient_notifications(): void
    {
        Queue::fake();

        $appointment = Appointment::create([
            'patient_id' => $this->patient->id,
            'physiotherapist_id' => $this->physio->id,
            'service_master_id' => $this->service->id,
            'appointment_date' => '2026-12-12',
            'appointment_time' => '10:00:00',
            'status' => 'confirmed',
        ]);

        $this->actingAs($this->staff, 'sanctum')
            ->postJson("/api/v1/appointments/{$appointment->id}/reschedule", [
                'appointment_date' => '2026-12-13',
                'appointment_time' => '11:00',
            ])
            ->assertStatus(200);

        $this->actingAs($this->staff, 'sanctum')
            ->postJson("/api/v1/appointments/{$appointment->id}/cancel", [
                'notes' => 'Alasan medis rahasia',
            ])
            ->assertStatus(200);

        Queue::assertPushed(SendPatientNotificationJob::class, 2);
        Queue::assertPushed(SendPatientNotificationJob::class, function (SendPatientNotificationJob $job) {
            return ($job->data['type'] ?? null) === 'appointment_rescheduled'
                && $job->body === 'Jadwal sesi terapi Anda diperbarui'
                && ! str_contains($job->body, 'Budi');
        });
        Queue::assertPushed(SendPatientNotificationJob::class, function (SendPatientNotificationJob $job) {
            return ($job->data['type'] ?? null) === 'appointment_cancelled'
                && $job->body === 'Jadwal sesi terapi Anda dibatalkan'
                && ! str_contains($job->body, 'Alasan medis rahasia');
        });
    }
}
