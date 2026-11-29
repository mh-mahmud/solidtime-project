# ANSWERS.md

### 1. Why should a recalculation job read the current rates from the database instead of carrying the new rate in its payload? Give one concrete sequence where the second approach leaves wrong data.

Because a job that carries a rate value is a *snapshot*, and snapshots go stale. The final state must reflect the *current* hierarchy, not the hierarchy at dispatch time.

Concrete sequence:
1. Organization rate is 1000. Job A is dispatched carrying `{rate: 2000}`.
2. Before Job A runs, the rate changes again to 3000; Job B is dispatched carrying `{rate: 3000}`.
3. The queue processes Job B first (out-of-order), writing 3000. Then Job A runs and writes 2000.

Final DB rate is 2000 — wrong. With the DB-read design, both jobs read 3000 when they run, so the last one to execute still writes 3000. Ordering no longer matters.

### 2. What does the database guarantee protect against that the cache lock does not, and the other way round?

**The partial unique index protects against:**
- Concurrent requests on **different app servers** that don't share the cache backend.
- Direct DB writes (imports, scripts, migrations) that never touch application code.
- Cache-lock failures — expired locks during a slow request, misconfigured cache driver, Redis eviction.
- The read-then-write window itself: even with a lock, two processes can theoretically both pass the `exists()` check if the lock was not held for the whole transaction. The index is checked at commit time, atomically.

**The cache lock protects against:**
- Unnecessary database round-trips. Most concurrent starts are rejected cheaply before hitting the DB, which keeps `QueryException` logging quiet and latency low.
- A worse error message. `TimeEntryStillRunningApiException` from the lock path reads cleanly; every constraint violation logged in Postgres is noise.
- Thundering-herd behaviour on the same user (a client retry loop).

Neither replaces the other: the lock is a fast-path optimization, the index is the guarantee. Both are kept.

### 3. `time_entries` holds 20 million rows in production. How would you deploy the Task 3 migration without locking the table or causing downtime? What does that mean for how the migration is written in Laravel?

Deploy in two phases, and make the DDL concurrent:

1. **Phase 1 — resolve duplicates (safe, batched).** The duplicate-resolution `UPDATE` runs before the index. On 20M rows it must be batched (e.g. 1000 rows at a time, `WHERE id IN (SELECT id … LIMIT 1000)`), each batch committed, with a short sleep between batches to avoid hammering the DB. In practice duplicate running entries are rare, so this phase is small — but the code must not assume that.
2. **Phase 2 — create the index concurrently.** `CREATE UNIQUE INDEX CONCURRENTLY` builds the index while reads and writes continue. It takes longer and can fail on a unique violation, so it must be retried — but it never takes a table-level write lock.

What this means for the Laravel migration:
- **The migration cannot run inside a transaction** — Postgres forbids `CONCURRENTLY` in a transaction. Laravel wraps migrations in a transaction by default; the migration must either override `$withinTransaction` (untyped in the parent — a typed override is a fatal) or `DB::commit()` before the DDL and `DB::beginTransaction()` after.
- **The batched duplicate resolution should be its own step**, ideally a separate migration or an artisan command run before the index migration, so a slow batch loop does not sit inside a concurrent-DDL migration.
- **A failure mid-`CONCURRENTLY` leaves an invalid index** (`indisvalid = false`). The migration must `DROP INDEX CONCURRENTLY IF EXISTS` on retry, or a follow-up artisan command must do it. A migration that just re-runs blindly will fail on the orphan.
- **On 20M rows, prefer a two-step deploy:** ship the duplicate-resolution command, run it manually, verify `COUNT(*) > 1` per user is 0, then run the index migration. This avoids holding a long transaction while a multi-minute index build is in flight.

### 4. Your Task 2 design runs on 3 app servers and 10 queue workers. What changes, and what would you monitor and alert on?

**What changes:**
- **Cache driver must be shared** (Redis) across the 3 app servers, otherwise `ShouldBeUnique` and the `WithoutOverlapping` lock are per-server and the merge guarantee breaks. Confirm in `.env` that `CACHE_STORE=redis` (or a shared DB cache) in every environment.
- **`uniqueFor` semantics:** `ShouldBeUnique`'s uniqueness window is per cache store, not per worker. With 10 workers, the lock must outlive a typical job run — 3600s is safe; a short value would let a second job start while the first is still running, which is fine because `WithoutOverlapping` blocks the second until the first finishes, but it means the queue can accumulate duplicates. Monitor queue depth to catch that.
- **Dedicated queue:** the `rates` queue should have a bounded worker pool (say, 4 of the 10) so a large organization's job cannot starve the `default` queue. The other 6 workers stay on `default` for the existing `RecalculateSpentTimeForProject` / `ForTask` jobs.
- **Job timeout and memory:** at 5M entries, a single job can run for many minutes. Set `--timeout` above the expected run (e.g. 1800s) and `--memory` to a bound; `chunkById(1000)` keeps memory flat, so the risk is time, not RAM.
- **Deploy ordering:** if the job class changes shape (payload, behaviour), deploy the new worker *before* the controllers start dispatching it, or drain the `rates` queue between deploys.

**What to monitor and alert on:**
- **Queue depth** for `rates` — page if it grows past N for more than X minutes (something is slow or stuck).
- **Job failure rate** — page on any repeated failure; the job is idempotent, so a failure is a bug, not a transient.
- **`retry_exhausted` / `failed_jobs` entries** — page; these mean a rate recalc will never happen and the DB is silently wrong.
- **Job run duration p95/p99** — alert if it grows; it signals a chunk query regression or an index that stopped being used.
- **DB-level:** long-running transactions and lock waits involving `time_entries` — alert if a chunk transaction exceeds a threshold.
- **End-to-end lag** — time between "rate change committed" and "all affected entries at the new rate". A metric derived from `time_entries.updated_at` after the rate change is a good proxy; alert if the p99 lag exceeds a business SLO (e.g. 10 minutes).
- **A periodic consistency check** — a scheduled job that re-derives a sample of entries and compares to the stored `billable_rate`; alert on mismatch. This is the only way to catch "the job ran but wrote the wrong thing".

### 5. A teammate opens an AI-generated pull request for this same task that touches 40 files. You have 30 minutes to review it. What do you look at, in what order?

I review in **blast-radius order**, not file order. AI PRs tend to be locally plausible and globally wrong, so I start where a mistake is expensive and hard to detect.

1. **Tests first (5 min).** What do they actually assert, and can they fail? Skim for tests that only assert "no exception" or that mirror the implementation. Cross-check against the brief's list: out-of-order jobs, duplicate job, merging, DB refusal, API response, migration over duplicates. If a required test is missing, the rest of the review is secondary — that's a request-changes.
2. **Migrations and DDL (5 min).** Read the SQL, not the PHP. Is `CREATE UNIQUE INDEX CONCURRENTLY` used? Is the column quoted (`"end"`)? Is the transaction handling correct? What happens on existing duplicate data — are rows deleted? Does the down migration undo the up? A migration mistake is the hardest to reverse in production.
3. **The write path and the API contract (5 min).** Read `store()` and the exception mapping. Confirm the DB violation → `TimeEntryStillRunningApiException` path returns the same 400 as today. Read the rate-change controllers: every old `updateTimeEntriesBillableRateFor*` call must be gone. Grep for the old method names — AI PRs often add the new path *and forget to remove the old one*, leaving two sources of truth.
4. **The job (5 min).** Does it carry the rate in the payload, or re-read from the DB? Does it `chunkById` or `chunk` (offset pagination drifts on concurrent writes)? Is `ShouldBeUnique` actually wired with a stable `uniqueId`? Is the job idempotent? Is there a failure mode where it silently does nothing (e.g. returns early on null organization and never retries)?
5. **Call-site completeness (3 min).** Grep the whole `app/` tree for the old synchronous methods and for any new path that bypasses the job. Filament is the usual miss. Also check that no *other* rate mutation path (imports, artisan commands, seeders) writes `billable_rate` directly.
6. **Scope and blast radius (5 min).** What's in the diff that has nothing to do with the task? AI PRs pick up "helpful" renames, formatting churn, and unrelated refactors. Flag anything that isn't on the critical path — it makes the diff harder to review and increases the chance of an unintended behaviour change.
7. **Concurrency and shared state (2 min).** `Cache::lock` keys, `ShouldBeUnique` cache driver assumption, any new shared mutable state. These are the bugs that only show up in production under load.

**What I explicitly do not do in 30 minutes:** try to understand every changed file line by line. I would rather read the 8 files that matter carefully and ask the author to walk me through the rest on a call. If the PR is too large to review in the time available, the correct answer is "split it", not "skim it".

**What I'd say in the review:** name the required tests I want to see, the one or two files I'm not confident about, and the scope creep I want reverted. Approving a 40-file AI PR on a 30-minute read is how a subtle billing bug reaches production.