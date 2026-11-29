<?php

declare(strict_types=1);

namespace Tests\Unit\Jobs;

use App\Jobs\RecalculateBillableRatesJob;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Models\User;
use App\Service\BillableRateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class RecalculateBillableRatesJobTest extends TestCase
{
    use RefreshDatabase;

    private function makeOrgWithEntry(int $orgRate, int $entryRate): array
    {
        $user = User::factory()->create();
        $org = Organization::factory()->create(['billable_rate' => $orgRate]);
        $member = Member::factory()->for($org)->for($user)->create(['billable_rate' => null]);
        $entry = TimeEntry::factory()->for($org)->for($member)->for($user)->create([
            'billable' => true,
            'billable_rate' => $entryRate,
        ]);

        return [$org, $entry];
    }

    public function test_job_recomputes_rate_from_current_db_state_not_payload(): void
    {
        [$org, $entry] = $this->makeOrgWithEntry(orgRate: 1000, entryRate: 500);

        // Simulate a second rate change AFTER the job was dispatched:
        $org->billable_rate = 2000;
        $org->save();

        (new RecalculateBillableRatesJob($org->getKey()))->handle(app(BillableRateService::class));

        $this->assertSame(2000, $entry->fresh()->billable_rate);
    }

    public function test_out_of_order_jobs_converge_to_current_rate(): void
    {
        [$org, $entry] = $this->makeOrgWithEntry(orgRate: 1000, entryRate: 500);

        $org->billable_rate = 2000; $org->save();
        $org->billable_rate = 3000; $org->save();

        // Run an old job first, then a newer one:
        (new RecalculateBillableRatesJob($org->getKey()))->handle(app(BillableRateService::class));
        (new RecalculateBillableRatesJob($org->getKey()))->handle(app(BillableRateService::class));

        $this->assertSame(3000, $entry->fresh()->billable_rate);
    }

    public function test_duplicate_job_is_idempotent(): void
    {
        [$org, $entry] = $this->makeOrgWithEntry(orgRate: 1000, entryRate: 500);

        (new RecalculateBillableRatesJob($org->getKey()))->handle(app(BillableRateService::class));
        (new RecalculateBillableRatesJob($org->getKey()))->handle(app(BillableRateService::class));

        $this->assertSame(1000, $entry->fresh()->billable_rate);
    }

    public function test_ten_dispatches_in_one_minute_create_one_unique_job(): void
    {
        Queue::fake();
        $org = Organization::factory()->create();

        for ($i = 0; $i < 10; $i++) {
            RecalculateBillableRatesJob::dispatch($org->getKey());
        }

        // ShouldBeUnique: only one job should be pushed for the same org.
        Queue::assertPushed(RecalculateBillableRatesJob::class, 1);
    }
}