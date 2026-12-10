<?php

namespace Tests\Feature\Api\V1;

use App\Enums\RoleEnum;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClinicScheduleFeatureTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_update_clinic_schedule_and_slots_endpoint_reflects_it(): void
    {
        $owner = User::factory()->create(['role' => RoleEnum::OWNER]);
        $staff = User::factory()->create(['role' => RoleEnum::STAFF]);

        // Default get returns 7 days
        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/clinic-schedules')
            ->assertStatus(200)
            ->assertJsonCount(7, 'data');

        // Staff cannot update clinic schedules
        $this->actingAs($staff, 'sanctum')
            ->putJson('/api/v1/clinic-schedules', [
                'days' => [
                    [
                        'day_of_week' => 1,
                        'is_open' => true,
                        'open_time' => '09:00',
                        'close_time' => '17:00',
                        'slot_duration_minutes' => 60,
                        'excluded_slots' => ['12:00'],
                    ],
                ],
            ])
            ->assertStatus(403);

        // Owner updates Monday (day_of_week=1) to 09:00-12:00 every 60 mins, excluding 10:00, and Sunday (0) closed
        $this->actingAs($owner, 'sanctum')
            ->putJson('/api/v1/clinic-schedules', [
                'days' => [
                    [
                        'day_of_week' => 1,
                        'is_open' => true,
                        'open_time' => '09:00',
                        'close_time' => '12:00',
                        'slot_duration_minutes' => 60,
                        'excluded_slots' => ['10:00'],
                    ],
                    [
                        'day_of_week' => 0,
                        'is_open' => false,
                        'open_time' => '08:00',
                        'close_time' => '20:00',
                        'slot_duration_minutes' => 60,
                        'excluded_slots' => [],
                    ],
                ],
            ])
            ->assertStatus(200);

        // 2026-12-07 is Monday
        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/clinic-schedules/slots?date=2026-12-07')
            ->assertStatus(200)
            ->assertJsonPath('data.is_open', true)
            ->assertJsonPath('data.slots', ['09:00', '11:00', '12:00']);

        // 2026-12-06 is Sunday
        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/clinic-schedules/slots?date=2026-12-06')
            ->assertStatus(200)
            ->assertJsonPath('data.is_open', false)
            ->assertJsonPath('data.slots', []);
    }
}
