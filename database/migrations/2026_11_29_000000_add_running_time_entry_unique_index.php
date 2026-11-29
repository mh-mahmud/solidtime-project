<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Enforces "a user has at most one running time entry" at the database level.
 *
 * Steps:
 *  1. Resolve pre-existing duplicates: for every user with more than one entry
 *     where end IS NULL, keep the most recently started entry running and stop
 *     the others by setting end = start (zero-duration) — we do NOT delete rows
 *     and we do NOT invent time. Setting end = start preserves the entry as a
 *     zero-length record the user can edit.
 *  2. Create a partial unique index on (user_id) WHERE end IS NULL.
 *
 * The unique index is partial, so it only constrains running entries; stopped
 * entries are unaffected.
 */
return new class extends Migration
{
    public function up(): void
    {
        // --- Step 1: resolve existing duplicates -------------------------
        // Find users with more than one running entry.
        $duplicateUserIds = DB::table('time_entries')
            ->select('user_id')
            ->whereNull('end')
            ->groupBy('user_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('user_id');

        foreach ($duplicateUserIds as $userId) {
            // Keep the most recently started running entry; stop the rest.
            $runningIds = DB::table('time_entries')
                ->where('user_id', $userId)
                ->whereNull('end')
                ->orderByDesc('start')
                ->orderByDesc('id')
                ->pluck('id');

            $keepId = $runningIds->shift();
            $stopIds = $runningIds->all();

            if ($stopIds === []) {
                continue;
            }

            Log::warning('Resolving duplicate running time entries before creating unique index', [
                'user_id' => $userId,
                'kept_entry_id' => $keepId,
                'stopped_entry_ids' => $stopIds,
            ]);

            // Stop the extras. Use start as the end so the row stays valid and
            // no fictitious time is created. Users can edit these entries later.
            DB::table('time_entries')
                ->whereIn('id', $stopIds)
                ->update(['end' => DB::raw('start')]);
        }

        // --- Step 2: create the partial unique index ---------------------
        // CONCURRENTLY cannot run inside a transaction, so this migration does
        // not use $withinTransaction (Laravel migrations run in a transaction
        // by default only if the driver supports DDL transactions; PostgreSQL
        // does, so we opt out).
        DB::statement('CREATE UNIQUE INDEX CONCURRENTLY IF NOT EXISTS time_entries_one_running_per_user ON time_entries (user_id) WHERE end IS NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS time_entries_one_running_per_user');
    }

    /**
     * CREATE INDEX CONCURRENTLY cannot run inside a transaction.
     */
    public bool $withinTransaction = false;
};