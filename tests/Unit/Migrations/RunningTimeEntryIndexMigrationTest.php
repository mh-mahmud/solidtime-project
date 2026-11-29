<?php

declare(strict_types=1);

namespace Tests\Unit\Migrations;

use App\Models\Member;
use App\Models\Organization;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RunningTimeEntryIndexMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_resolves_duplicates_without_deleting_rows(): void
    {
        $user = User::factory()->create();
        $org = Organization::factory()->create();
        $member = Member::factory()->for($org)->for($user)->create();

        // Drop the index to simulate pre-migration state.
        DB::statement('DROP INDEX IF EXISTS time_entries_one_running_per_user');

        $a = TimeEntry::factory()->for($org)->for($member)->for($user)->create([
            'end' => null, 'start' => now()->subMinutes(10),
        ]);
        $b = TimeEntry::factory()->for($org)->for($member)->for($user)->create([
            'end' => null, 'start' => now()->subMinutes(5),
        ]);

        // Run the migration logic inline (equivalent to re-running the migration).
        $migration = require database_path('migrations/2026_11_27_000000_add_running_time_entry_unique_index.php');
        $migration->up();

        // No rows deleted:
        $this->assertSame(2, TimeEntry::query()->whereIn('id', [$a->getKey(), $b->getKey()])->count());

        // Only the most recent one is still running:
        $this->assertNotNull($a->fresh()->end); // stopped
        $this->assertNull($b->fresh()->end);    // kept running

        // Index exists:
        $index = DB::select("SELECT indexname FROM pg_indexes WHERE indexname = 'time_entries_one_running_per_user'");
        $this->assertNotEmpty($index);
    }
}