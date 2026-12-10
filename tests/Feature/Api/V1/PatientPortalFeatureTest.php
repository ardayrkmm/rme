<?php

namespace Tests\Feature\Api\V1;

use App\Enums\RoleEnum;
use App\Models\Appointment;
use App\Models\Patient;
use App\Models\PatientCategory;
use App\Models\Physiotherapist;
use App\Models\ServiceCategory;
use App\Models\ServiceMaster;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PatientPortalFeatureTest extends TestCase
{
    use RefreshDatabase;

    protected User $staff;
    protected User $legacyPatientUser;
    protected Patient $patient;
    protected Patient $otherPatient;
    protected Physiotherapist $physio;
    protected ServiceMaster $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = User::factory()->create(['role' => RoleEnum::STAFF]);
        $this->legacyPatientUser = User::factory()->create([
            'role' => RoleEnum::PASIEN,
            'email' => 'budi.pasien@example.com',
        ]);

        $patientCategory = PatientCategory::create(['name' => 'Umum']);
        $serviceCategory = ServiceCategory::create(['name' => 'Fisioterapi']);

        $this->patient = Patient::create([
            'patient_category_id' => $patientCategory->id,
            'medical_record_number' => 'RM-PAT-001',
            'name' => 'Budi Pasien',
            'nik' => '3301010101010011',
            'birth_date' => '1991-03-15',
            'phone' => '081234567001',
            'email' => 'budi.pasien@example.com',
            'address' => 'Jl. Mawar No. 1',
        ]);

        $this->otherPatient = Patient::create([
            'patient_category_id' => $patientCategory->id,
            'medical_record_number' => 'RM-PAT-002',
            'name' => 'Siti Pasien',
            'nik' => '3301010101010022',
            'birth_date' => '1994-08-20',
            'phone' => '081234567002',
            'email' => 'siti.pasien@example.com',
            'address' => 'Jl. Melati No. 2',
        ]);

        $this->physio = Physiotherapist::create([
            'name' => 'Dr. Rina Fisio',
            'email' => 'rina@klinik.test',
            'phone' => '081299990001',
            'specialization' => 'Muskuloskeletal',
            'gender' => 'P',
            'status' => 'active',
        ]);

        $this->service = new ServiceMaster([
            'service_category_id' => $serviceCategory->id,
            'category' => 'Fisioterapi',
            'code' => 'SVC-PAT-01',
            'name' => 'Terapi Lutut',
            'base_price' => 175000,
            'duration' => 45,
            'is_active' => true,
        ]);
        $this->service->setAttribute('price', 175000);
        unset($this->service->base_price);
        $this->service->save();
    }

    public function test_patient_login_token_isolation_and_idor_protection(): void
    {
        $ownAppointment = Appointment::create([
            'patient_id' => $this->patient->id,
            'physiotherapist_id' => $this->physio->id,
            'service_master_id' => $this->service->id,
            'appointment_date' => now()->addDays(1)->toDateString(),
            'appointment_time' => '09:00:00',
            'status' => 'confirmed',
            'complaint' => 'Keluhan medis rahasia',
            'notes' => 'Catatan klinis rahasia',
        ]);

        $otherAppointment = Appointment::create([
            'patient_id' => $this->otherPatient->id,
            'physiotherapist_id' => $this->physio->id,
            'service_master_id' => $this->service->id,
            'appointment_date' => now()->addDays(2)->toDateString(),
            'appointment_time' => '11:00:00',
            'status' => 'pending',
        ]);

        // 1. Masuk pasien dengan kode pasien + tanggal lahir
        $loginRes = $this->postJson('/api/v1/patient-auth/login', [
            'medical_record_number' => 'rm-pat-001',
            'birth_date' => '1991-03-15',
            'device_name' => 'Pixel 8',
        ]);

        $loginRes->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.patient.id', $this->patient->id)
            ->assertJsonPath('data.abilities.0', 'patient:read');

        $token = $loginRes->json('data.token');
        $this->assertNotEmpty($token);

        // 2. Pasien hanya melihat jadwal & e-tiket miliknya sendiri
        $listRes = $this->withToken($token)->getJson('/api/v1/my/appointments?scope=upcoming');
        $listRes->assertStatus(200)
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $ownAppointment->id)
            ->assertJsonMissingPath('data.data.0.complaint')
            ->assertJsonMissingPath('data.data.0.notes');

        $this->withToken($token)
            ->getJson("/api/v1/my/appointments/{$ownAppointment->id}/ticket")
            ->assertStatus(200)
            ->assertJsonPath('data.patient_name', 'Budi Pasien')
            ->assertJsonMissingPath('data.nik')
            ->assertJsonMissingPath('data.complaint');

        // 3. IDOR: pasien tidak bisa mengakses data pasien lain dengan mengganti ID
        $this->withToken($token)
            ->getJson("/api/v1/my/appointments/{$otherAppointment->id}")
            ->assertStatus(404);

        $this->withToken($token)
            ->getJson("/api/v1/my/appointments/{$otherAppointment->id}/ticket")
            ->assertStatus(404);

        // 4. Token Patient ditolak di rute staf / user
        $this->withToken($token)->getJson('/api/v1/appointments')->assertStatus(403);
        $this->withToken($token)->getJson('/api/v1/tickets/summary')->assertStatus(403);
        $this->withToken($token)->getJson('/api/v1/auth/profile')->assertStatus(403);

        // 5. Token User (termasuk User.email == Patient.email) ditolak di /my/*
        $this->actingAs($this->legacyPatientUser, 'sanctum')
            ->getJson('/api/v1/my/appointments')
            ->assertStatus(403);

        $this->actingAs($this->staff, 'sanctum')
            ->getJson('/api/v1/my/appointments')
            ->assertStatus(403);

        // 6. Logout mencabut token perangkat pasien
        $this->withToken($token)
            ->postJson('/api/v1/patient-auth/logout')
            ->assertStatus(200);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_patient_login_uniform_401_and_lockout_after_5_failures(): void
    {
        // Kode pasien tidak ada maupun tanggal lahir salah mengembalikan 401 seragam
        $unknownRes = $this->postJson('/api/v1/patient-auth/login', [
            'medical_record_number' => 'RM-TIDAK-ADA',
            'birth_date' => '1991-03-15',
        ]);
        $unknownRes->assertStatus(401)
            ->assertJsonPath('message', 'Kode pasien atau tanggal lahir tidak sesuai.');

        for ($i = 0; $i < 5; $i++) {
            $wrongBirthRes = $this->postJson('/api/v1/patient-auth/login', [
                'medical_record_number' => 'RM-PAT-001',
                'birth_date' => '2000-01-01',
            ]);
            $wrongBirthRes->assertStatus(401)
                ->assertJsonPath('message', 'Kode pasien atau tanggal lahir tidak sesuai.');
        }

        // Percobaan ke-6 (walau tanggal lahir benar) terkunci 429 selama 15 menit
        $lockedRes = $this->postJson('/api/v1/patient-auth/login', [
            'medical_record_number' => 'RM-PAT-001',
            'birth_date' => '1991-03-15',
        ]);
        $lockedRes->assertStatus(429);

        // Kode pasien lain tetap bisa masuk (lockout per medical_record_number)
        $otherRes = $this->postJson('/api/v1/patient-auth/login', [
            'medical_record_number' => 'RM-PAT-002',
            'birth_date' => '1994-08-20',
        ]);
        $otherRes->assertStatus(200);

        // Setelah 15 menit berlalu, pasien yang terkunci dapat masuk kembali
        $this->travel(16)->minutes();
        $unlockedRes = $this->postJson('/api/v1/patient-auth/login', [
            'medical_record_number' => 'RM-PAT-001',
            'birth_date' => '1991-03-15',
        ]);
        $unlockedRes->assertStatus(200);
    }

    public function test_patient_token_expires_in_90_days_and_expired_token_is_rejected(): void
    {
        $loginRes = $this->postJson('/api/v1/patient-auth/login', [
            'medical_record_number' => 'RM-PAT-001',
            'birth_date' => '1991-03-15',
            'device_name' => 'Xiaomi Redmi',
        ]);

        $loginRes->assertStatus(200)
            ->assertJsonPath('data.device_name', 'Xiaomi Redmi');
        $this->assertNotEmpty($loginRes->json('data.expires_at'));

        $this->assertDatabaseHas('personal_access_tokens', [
            'tokenable_id' => $this->patient->id,
            'name' => 'Xiaomi Redmi',
        ]);

        $token = $loginRes->json('data.token');

        // Lewati masa berlaku 90 hari
        $this->travel(91)->days();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)
            ->getJson('/api/v1/my/appointments')
            ->assertStatus(401);
    }

    public function test_staff_can_list_and_revoke_patient_tokens_while_patient_cannot(): void
    {
        $loginRes = $this->postJson('/api/v1/patient-auth/login', [
            'medical_record_number' => 'RM-PAT-001',
            'birth_date' => '1991-03-15',
            'device_name' => 'Samsung A54',
        ]);
        $patientToken = $loginRes->json('data.token');

        $otherToken = $this->otherPatient->createToken('HP Siti', ['patient:read'], now()->addDays(90));
        $otherTokenId = $otherToken->accessToken->id;

        // Pasien tidak boleh melihat atau mencabut token pasien lain (atau dirinya sendiri lewat endpoint staf)
        $this->withToken($patientToken)
            ->getJson("/api/v1/patients/{$this->otherPatient->id}/tokens")
            ->assertStatus(403);

        $this->withToken($patientToken)
            ->deleteJson("/api/v1/patients/{$this->otherPatient->id}/tokens/{$otherTokenId}")
            ->assertStatus(403);

        // Staf berhak dapat melihat daftar token dan nama perangkat
        $listRes = $this->actingAs($this->staff, 'sanctum')
            ->getJson("/api/v1/patients/{$this->patient->id}/tokens");

        $listRes->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Samsung A54');

        $patientTokenId = $listRes->json('data.0.id');

        // Staf berhak dapat mencabut token spesifik lewat DELETE /api/v1/patients/{id}/tokens/{tokenId}
        $this->actingAs($this->staff, 'sanctum')
            ->deleteJson("/api/v1/patients/{$this->patient->id}/tokens/{$patientTokenId}")
            ->assertStatus(200)
            ->assertJsonPath('data.revoked_count', 1);

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $patientTokenId]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $otherTokenId]);
    }

    public function test_updating_patient_birth_date_or_mrn_revokes_all_patient_tokens(): void
    {
        $this->postJson('/api/v1/patient-auth/login', [
            'medical_record_number' => 'RM-PAT-001',
            'birth_date' => '1991-03-15',
            'device_name' => 'Device 1',
        ])->assertStatus(200);

        $this->postJson('/api/v1/patient-auth/login', [
            'medical_record_number' => 'RM-PAT-001',
            'birth_date' => '1991-03-15',
            'device_name' => 'Device 2',
        ])->assertStatus(200);

        $this->assertDatabaseCount('personal_access_tokens', 2);

        // Ubah tanggal lahir lewat endpoint staf (PUT /api/v1/patients/{id})
        $this->actingAs($this->staff, 'sanctum')
            ->putJson("/api/v1/patients/{$this->patient->id}", [
                'birth_date' => '1991-03-16',
            ])
            ->assertStatus(200);

        $this->assertDatabaseCount('personal_access_tokens', 0);

        // Terbitkan ulang lalu ubah nomor rekam medis -> seluruh token juga tercabut
        $this->patient->createToken('Device 3', ['patient:read'], now()->addDays(90));
        $this->assertDatabaseCount('personal_access_tokens', 1);

        $this->patient->update(['medical_record_number' => 'RM-PAT-001-NEW']);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }
}
