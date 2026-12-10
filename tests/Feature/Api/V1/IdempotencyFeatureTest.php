<?php

namespace Tests\Feature\Api\V1;

use App\Enums\RoleEnum;
use App\Models\Patient;
use App\Models\PatientCategory;
use App\Models\Physiotherapist;
use App\Models\ServiceCategory;
use App\Models\ServiceMaster;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IdempotencyFeatureTest extends TestCase
{
    use RefreshDatabase;

    protected User $staff;
    protected Patient $patient;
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
            'medical_record_number' => 'RM-IDM-001',
            'name' => 'Siti Aminah',
            'birth_date' => '1993-02-11',
            'phone' => '081234500001',
        ]);

        $this->physio = Physiotherapist::create([
            'name' => 'Fisio Idem',
            'phone' => '081200001111',
            'gender' => 'P',
            'status' => 'active',
        ]);

        $this->service = new ServiceMaster([
            'service_category_id' => $serviceCategory->id,
            'category' => 'Fisioterapi',
            'code' => 'SVC-IDM-01',
            'name' => 'Terapi Lutut',
            'duration' => 60,
            'is_active' => true,
        ]);
        $this->service->setAttribute('price', 120000);
        $this->service->save();
    }

    public function test_duplicate_request_with_same_idempotency_key_replays_response_without_duplicating_data(): void
    {
        $payload = [
            'patient_id' => $this->patient->id,
            'physiotherapist_id' => $this->physio->id,
            'service_master_id' => $this->service->id,
            'appointment_date' => now()->addDays(1)->toDateString(),
            'appointment_time' => '09:00',
        ];

        $key = 'offline-sync-key-12345';

        $first = $this->actingAs($this->staff, 'sanctum')
            ->withHeader('X-Idempotency-Key', $key)
            ->postJson('/api/v1/appointments', $payload);

        $first->assertStatus(201);

        $second = $this->actingAs($this->staff, 'sanctum')
            ->withHeader('X-Idempotency-Key', $key)
            ->postJson('/api/v1/appointments', $payload);

        $second->assertStatus(201)
            ->assertHeader('X-Idempotent-Replay', 'true')
            ->assertJsonPath('data.id', $first->json('data.id'))
            ->assertJsonPath('data.ticket.booking_code', $first->json('data.ticket.booking_code'));

        $this->assertDatabaseCount('appointments', 1);
        $this->assertDatabaseCount('tickets', 1);
    }

    public function test_offline_created_appointment_for_yesterday_is_accepted_with_offline_timestamp_header(): void
    {
        $yesterday = now('Asia/Jakarta')->subDay()->toDateString();

        $res = $this->actingAs($this->staff, 'sanctum')
            ->withHeaders([
                'X-Idempotency-Key' => 'offline-yesterday-1',
                'X-Offline-Created-At' => now('Asia/Jakarta')->subDay()->toIso8601String(),
            ])
            ->postJson('/api/v1/appointments', [
                'patient_id' => $this->patient->id,
                'physiotherapist_id' => $this->physio->id,
                'service_master_id' => $this->service->id,
                'appointment_date' => $yesterday,
                'appointment_time' => '10:00',
            ]);

        $res->assertStatus(201);
        $this->assertDatabaseCount('appointments', 1);
    }
}
