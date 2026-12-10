<?php

namespace Tests\Feature\Api\V1;

use App\Enums\RoleEnum;
use App\Models\Gender;
use App\Models\Patient;
use App\Models\PatientCategory;
use App\Models\Payment;
use App\Models\Physiotherapist;
use App\Models\ServiceCategory;
use App\Models\ServiceMaster;
use App\Models\TherapySession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClinicIntegrationFlowTest extends TestCase
{
    use RefreshDatabase;

    protected User $staff;
    protected User $physioUser;
    protected Gender $gender;
    protected PatientCategory $patientCategory;
    protected Patient $patient;
    protected Physiotherapist $physio;
    protected ServiceMaster $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = User::factory()->create(['role' => RoleEnum::STAFF]);
        $this->physioUser = User::factory()->create(['role' => RoleEnum::FISIOTERAPIS]);

        $this->gender = Gender::create(['name' => 'Laki-laki']);
        $this->patientCategory = PatientCategory::create(['name' => 'Umum']);
        $serviceCategory = ServiceCategory::create(['name' => 'Fisioterapi']);

        $this->patient = Patient::create([
            'patient_category_id' => $this->patientCategory->id,
            'medical_record_number' => 'RM-INT-001',
            'name' => 'Andi Wijaya',
            'birth_date' => '1991-04-12',
            'phone' => '081234567891',
        ]);

        $this->physio = Physiotherapist::create([
            'name' => 'Siti Fisio',
            'email' => $this->physioUser->email,
            'phone' => '081299990001',
            'gender' => 'P',
            'status' => 'active',
        ]);

        $this->service = new ServiceMaster([
            'service_category_id' => $serviceCategory->id,
            'category' => 'Fisioterapi',
            'code' => 'SVC-INT-01',
            'name' => 'Terapi Bahu',
            'duration' => 60,
            'is_active' => true,
        ]);
        $this->service->setAttribute('price', 175000);
        $this->service->save();
    }

    public function test_etiket_checkin_then_medical_record_auto_completes_appointment_and_creates_payment(): void
    {
        // 1. Buat jadwal -> otomatis buat e-tiket
        $createApt = $this->actingAs($this->staff, 'sanctum')->postJson('/api/v1/appointments', [
            'patient_id' => $this->patient->id,
            'physiotherapist_id' => $this->physio->id,
            'service_master_id' => $this->service->id,
            'appointment_date' => now()->toDateString(),
            'appointment_time' => '10:00',
            'complaint' => 'Nyeri bahu',
        ]);

        $createApt->assertStatus(201);
        $appointmentId = $createApt->json('data.id');
        $bookingCode = $createApt->json('data.ticket.booking_code');

        // 2. Check-in tiket -> status appointment jadi telah_tiba
        $this->actingAs($this->staff, 'sanctum')
            ->postJson("/api/v1/tickets/{$bookingCode}/checkin")
            ->assertStatus(200)
            ->assertJsonPath('data.appointment.status', 'telah_tiba');

        // 3. Fisioterapis isi Rekam Medis langsung dari appointment tersebut (tanpa menu Sesi Terapi)
        $createMr = $this->actingAs($this->physioUser, 'sanctum')->postJson('/api/v1/medical-records', [
            'patient_id' => $this->patient->id,
            'physiotherapist_id' => $this->physio->id,
            'service_id' => $this->service->id,
            'appointment_id' => $appointmentId,
            'examination_date' => now()->toDateString(),
            'anamnesis' => 'Nyeri bahu kanan sejak 3 hari',
            'diagnosis' => 'Frozen shoulder ringan',
            'therapy' => 'Terapi manual dan TENS',
        ]);

        $createMr->assertStatus(201);

        // Appointment otomatis berubah menjadi completed (Selesai di RME & E-Tiket)
        $this->assertDatabaseHas('appointments', [
            'id' => $appointmentId,
            'status' => 'completed',
        ]);

        // TherapySession otomatis dibuat di belakang layar berstatus completed
        $session = TherapySession::where('appointment_id', $appointmentId)->first();
        $this->assertNotNull($session);
        $this->assertEquals('completed', $session->status);

        // Payment otomatis diterbitkan berstatus Pending
        $payment = Payment::where('appointment_id', $appointmentId)->first();
        $this->assertNotNull($payment);
        $this->assertEquals('Pending', $payment->status);
        $this->assertEquals(175000.0, (float) $payment->total);

        // 4. Riwayat janji terapi mengembalikan appointment completed lengkap dengan ticket & service_master
        $this->actingAs($this->staff, 'sanctum')
            ->getJson("/api/v1/appointments/history?search={$bookingCode}")
            ->assertStatus(200)
            ->assertJsonPath('data.data.0.id', $appointmentId)
            ->assertJsonPath('data.data.0.status', 'completed')
            ->assertJsonPath('data.data.0.ticket.booking_code', $bookingCode)
            ->assertJsonPath('data.data.0.service_master.name', $this->service->name);
    }

    public function test_manual_payment_can_be_created_without_therapy_session_id(): void
    {
        $res = $this->actingAs($this->staff, 'sanctum')->postJson('/api/v1/payments', [
            'patient_id' => $this->patient->id,
            'physiotherapist_id' => $this->physio->id,
            'payment_date' => now()->toIso8601String(),
            'payment_method' => 'Tunai',
            'status' => 'Menunggu',
            'discount' => 0,
            'tax' => 0,
            'details' => [
                [
                    'service_master_id' => $this->service->id,
                    'quantity' => 1,
                    'price' => 175000,
                ],
            ],
        ]);

        $res->assertStatus(201)
            ->assertJsonPath('data.status', 'Pending');

        $this->assertDatabaseHas('payments', [
            'patient_id' => $this->patient->id,
            'therapy_session_id' => null,
            'status' => 'Pending',
        ]);
    }

    public function test_staff_can_register_new_patient_and_create_etiket_appointment(): void
    {
        $patientRes = $this->actingAs($this->staff, 'sanctum')->postJson('/api/v1/patients', [
            'name' => 'Siti Rahmawati',
            'birth_date' => '1995-08-17',
            'gender_id' => $this->gender->id,
            'patient_category_id' => $this->patientCategory->id,
            'phone' => '081299988877',
            'address' => 'Jl. Melati No. 12',
        ]);

        $patientRes->assertStatus(201);
        $newPatientId = $patientRes->json('data.id');
        $this->assertNotEmpty($newPatientId);
        $this->assertNotEmpty($patientRes->json('data.medical_record_number'));

        $aptRes = $this->actingAs($this->staff, 'sanctum')->postJson('/api/v1/appointments', [
            'patient_id' => $newPatientId,
            'physiotherapist_id' => $this->physio->id,
            'service_master_id' => $this->service->id,
            'appointment_date' => now()->addDay()->toDateString(),
            'appointment_time' => '10:00',
            'complaint' => 'Pasien baru nyeri punggung',
        ]);

        $aptRes->assertStatus(201)
            ->assertJsonPath('data.patient.id', $newPatientId)
            ->assertJsonPath('data.patient.name', 'Siti Rahmawati');

        $this->assertNotEmpty($aptRes->json('data.ticket.booking_code'));
    }
}
