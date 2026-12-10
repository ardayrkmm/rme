<?php

namespace Tests\Feature\Api\V1;

use App\Enums\RoleEnum;
use App\Models\Appointment;
use App\Models\Patient;
use App\Models\PatientCategory;
use App\Models\Physiotherapist;
use App\Models\ServiceCategory;
use App\Models\ServiceMaster;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TicketFeatureTest extends TestCase
{
    use RefreshDatabase;

    protected User $staff;
    protected User $owner;
    protected User $patientUser;
    protected Patient $patient;
    protected Physiotherapist $physio;
    protected ServiceMaster $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = User::factory()->create(['role' => RoleEnum::STAFF]);
        $this->owner = User::factory()->create(['role' => RoleEnum::OWNER]);
        $this->patientUser = User::factory()->create(['role' => RoleEnum::PASIEN]);

        $patientCategory = PatientCategory::create(['name' => 'Umum']);
        $serviceCategory = ServiceCategory::create(['name' => 'Fisioterapi']);

        $this->patient = Patient::create([
            'patient_category_id' => $patientCategory->id,
            'medical_record_number' => 'RM-TKT-001',
            'name' => 'Budi Santoso',
            'nik' => '3301010101010001',
            'birth_date' => '1992-05-10',
            'phone' => '081234567890',
            'address' => 'Jl. Rahasia Pasien No. 99',
        ]);

        $this->physio = Physiotherapist::create([
            'name' => 'Dr. Andi Fisio',
            'email' => 'andi@klinik.test',
            'phone' => '081299998888',
            'specialization' => 'Ortopedi',
            'gender' => 'L',
            'status' => 'active',
        ]);

        $this->service = new ServiceMaster([
            'service_category_id' => $serviceCategory->id,
            'category' => 'Fisioterapi',
            'code' => 'SVC-TKT-01',
            'name' => 'Terapi Manual',
            'base_price' => 150000,
            'duration' => 45,
            'is_active' => true,
        ]);
        $this->service->setAttribute('price', 150000);
        unset($this->service->base_price);
        $this->service->save();
    }

    public function test_creating_appointment_auto_generates_ticket(): void
    {
        $date = now()->addDays(1)->toDateString();

        $response = $this->actingAs($this->staff, 'sanctum')->postJson('/api/v1/appointments', [
            'patient_id' => $this->patient->id,
            'physiotherapist_id' => $this->physio->id,
            'service_master_id' => $this->service->id,
            'appointment_date' => $date,
            'appointment_time' => '09:00',
            'complaint' => 'Nyeri bahu kanan',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'data' => [
                    'id',
                    'ticket' => ['id', 'booking_code', 'token', 'public_url', 'pdf_url', 'whatsapp_url'],
                ],
            ]);

        $expectedPrefix = 'FSX-'.str_replace('-', '', $date).'-001';
        $this->assertEquals($expectedPrefix, $response->json('data.ticket.booking_code'));
        $this->assertEquals(40, strlen($response->json('data.ticket.token')));
        $this->assertStringContainsString('https://wa.me/6281234567890', $response->json('data.ticket.whatsapp_url'));
    }

    public function test_legacy_appointment_without_ticket_gets_auto_generated_on_request(): void
    {
        $appointment = Appointment::create([
            'patient_id' => $this->patient->id,
            'physiotherapist_id' => $this->physio->id,
            'service_master_id' => $this->service->id,
            'appointment_date' => now()->toDateString(),
            'appointment_time' => '10:00:00',
            'status' => 'pending',
        ]);

        $this->assertDatabaseCount('tickets', 0);

        $response = $this->actingAs($this->owner, 'sanctum')
            ->getJson("/api/v1/appointments/{$appointment->id}/ticket");

        $response->assertStatus(200)
            ->assertJsonPath('data.appointment_id', $appointment->id);

        $this->assertDatabaseCount('tickets', 1);

        // Idempotent on second fetch
        $second = $this->actingAs($this->owner, 'sanctum')
            ->getJson("/api/v1/appointments/{$appointment->id}/ticket");

        $second->assertStatus(200);
        $this->assertEquals($response->json('data.booking_code'), $second->json('data.booking_code'));
        $this->assertDatabaseCount('tickets', 1);
    }

    public function test_staff_can_lookup_by_code_token_or_url_and_checkin_updates_status_to_telah_tiba(): void
    {
        $create = $this->actingAs($this->staff, 'sanctum')->postJson('/api/v1/appointments', [
            'patient_id' => $this->patient->id,
            'physiotherapist_id' => $this->physio->id,
            'service_master_id' => $this->service->id,
            'appointment_date' => now()->toDateString(),
            'appointment_time' => '11:00',
        ]);

        $appointmentId = $create->json('data.id');
        $bookingCode = $create->json('data.ticket.booking_code');
        $token = $create->json('data.ticket.token');

        // Lookup by URL
        $lookup = $this->actingAs($this->staff, 'sanctum')->postJson('/api/v1/tickets/lookup', [
            'code' => "http://localhost:5174/tiket/{$token}",
        ]);
        $lookup->assertStatus(200)
            ->assertJsonPath('data.booking_code', $bookingCode);

        // Check-in by booking code
        $checkIn = $this->actingAs($this->staff, 'sanctum')
            ->postJson("/api/v1/tickets/{$bookingCode}/checkin");

        $checkIn->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.appointment.status', 'telah_tiba');

        $this->assertDatabaseHas('appointments', [
            'id' => $appointmentId,
            'status' => 'telah_tiba',
        ]);

        $ticket = Ticket::where('booking_code', $bookingCode)->firstOrFail();
        $this->assertNotNull($ticket->checked_in_at);
        $this->assertEquals($this->staff->id, $ticket->validated_by);

        // Duplicate check-in is rejected
        $duplicate = $this->actingAs($this->staff, 'sanctum')
            ->postJson("/api/v1/tickets/{$bookingCode}/checkin");
        $duplicate->assertStatus(422);
    }

    public function test_cannot_checkin_cancelled_appointment(): void
    {
        $create = $this->actingAs($this->staff, 'sanctum')->postJson('/api/v1/appointments', [
            'patient_id' => $this->patient->id,
            'physiotherapist_id' => $this->physio->id,
            'service_master_id' => $this->service->id,
            'appointment_date' => now()->addDays(1)->toDateString(),
            'appointment_time' => '13:00',
        ]);

        $appointmentId = $create->json('data.id');
        $bookingCode = $create->json('data.ticket.booking_code');

        $this->actingAs($this->staff, 'sanctum')
            ->postJson("/api/v1/appointments/{$appointmentId}/cancel")
            ->assertStatus(200);

        $this->actingAs($this->staff, 'sanctum')
            ->postJson("/api/v1/tickets/{$bookingCode}/checkin")
            ->assertStatus(422);
    }

    public function test_patient_role_cannot_access_staff_ticket_endpoints(): void
    {
        $this->actingAs($this->patientUser, 'sanctum')
            ->getJson('/api/v1/tickets/summary')
            ->assertStatus(403);

        $this->actingAs($this->patientUser, 'sanctum')
            ->postJson('/api/v1/tickets/lookup', ['code' => 'FSX-20261204-001'])
            ->assertStatus(403);
    }

    public function test_public_ticket_endpoint_exposes_minimum_fields_only_and_generates_pdf(): void
    {
        $create = $this->actingAs($this->staff, 'sanctum')->postJson('/api/v1/appointments', [
            'patient_id' => $this->patient->id,
            'physiotherapist_id' => $this->physio->id,
            'service_master_id' => $this->service->id,
            'appointment_date' => now()->addDays(1)->toDateString(),
            'appointment_time' => '14:00',
            'complaint' => 'Keluhan rahasia medis',
            'notes' => 'Catatan rahasia staf',
        ]);

        $token = $create->json('data.ticket.token');

        $publicRes = $this->getJson("/api/v1/public/tickets/{$token}");
        $publicRes->assertStatus(200)
            ->assertJsonPath('data.patient_name', 'Budi Santoso')
            ->assertJsonPath('data.service_name', 'Terapi Manual')
            ->assertJsonPath('data.physiotherapist_name', 'Dr. Andi Fisio')
            ->assertJsonMissingPath('data.phone')
            ->assertJsonMissingPath('data.nik')
            ->assertJsonMissingPath('data.address')
            ->assertJsonMissingPath('data.medical_record_number')
            ->assertJsonMissingPath('data.complaint')
            ->assertJsonMissingPath('data.notes');

        $pdfRes = $this->get("/api/v1/public/tickets/{$token}/pdf");
        $pdfRes->assertStatus(200);
        $this->assertStringContainsString('application/pdf', (string) $pdfRes->headers->get('content-type'));
    }
}
