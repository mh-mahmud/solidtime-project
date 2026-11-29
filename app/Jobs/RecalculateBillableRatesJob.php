<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\TimeEntry;
use App\Service\BillableRateService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Recalculates billable rates for time entries after a rate change.
 *
 * Design notes:
 * - The job does NOT carry the new rate in its payload. It re-reads the current
 *   rate hierarchy from the database when it runs. This makes it idempotent and
 *   safe under out-of-order dispatch, retries and duplicate dispatches.
 * - ShouldBeUnique (keyed by organization_id) collapses many rapid rate changes
 *   into a single queued job per organization. WithoutOverlapping prevents two
 *   instances from running at the same time.
 * - Entries are processed in chunks via chunkById to bound memory and avoid a
 *   long-running transaction. The chunk query uses the existing
 *   time_entries(organization_id, id) index (organization_id is indexed; id is
 *   the primary key so chunkById walks the PK btree).
 */
class RecalculateBillableRatesJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 300];

    public function __construct(
        public readonly string $organizationId,
    ) {
        $this->onQueue('rates');
    }

    /**
     * Uniqueness key: one pending/running job per organization.
     */
    public function uniqueId(): string
    {
        return 'recalculate-billable-rates:'.$this->organizationId;
    }

    /**
     * How long the uniqueness lock is held (seconds). Long enough to cover a
     * normal run; the lock is released when the job finishes anyway.
     */
    public int $uniqueFor = 3600;

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping($this->uniqueId()))->expireAfter(3600),
        ];
    }

    public function handle(BillableRateService $billableRateService): void
    {
        $organization = Organization::query()->find($this->organizationId);
        if ($organization === null) {
            // Organization was deleted between dispatch and execution.
            return;
        }

        $updated = 0;

        TimeEntry::query()
            ->where('organization_id', $organization->getKey())
            ->where('billable', true)
            ->orderBy('id')
            ->chunkById(1000, function ($timeEntries) use ($billableRateService, &$updated): void {
                foreach ($timeEntries as $timeEntry) {
                    /** @var TimeEntry $timeEntry */
                    $correctRate = $billableRateService->getBillableRateForTimeEntry($timeEntry);
                    if ($timeEntry->billable_rate !== $correctRate) {
                        // Use a direct update to avoid touching updated_at / firing
                        // model events for what is a derived attribute.
                        TimeEntry::query()
                            ->whereKey($timeEntry->getKey())
                            ->update(['billable_rate' => $correctRate]);
                        $updated++;
                    }
                }
            });

        Log::info('RecalculateBillableRatesJob finished', [
            'organization_id' => $this->organizationId,
            'updated' => $updated,
        ]);
    }
}