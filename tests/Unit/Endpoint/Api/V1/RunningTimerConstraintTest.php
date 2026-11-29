<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1;

use App\Models\Member;
use App\Models\Organization;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RunningTimerConstraintTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_refuses_second_running_entry(): void
    {
        $user = User::factory()->create();
        $org = Organization::factory()->create();
        $member = Member::factory()->for($org)->for($user)->create();

        TimeEntry::factory()->for($org)->for($member)->for($user)->create(['end' => null]);

        $this->expectException(\Illuminate\Database\QueryException::class);

        TimeEntry::factory()->for($org)->for($member)->for($user)->create(['end' => null]);
    }

    public function test_api_returns_same_error_as_application_check(): void
    {
        $user = User::factory()->create();
        $org = Organization::factory()->create();
        $member = Member::factory()->for($org)->for($user)->create();

        TimeEntry::factory()->for($org)->for($member)->for($user)->create(['end' => null]);

        $response = $this->actingAs($user)->postJson(
            "/v1/organizations/{$org->getKey()}/time-entries",
            [
                'member_id' => $member->getKey(),
                'start' => now()->toIso8601String(),
                'end' => null,
                'billable' => false,
            ]
        );

        $response->assertStatus(400);
        $response->assertJsonPath('error.code', 'time_entry_still_running');
    }
}