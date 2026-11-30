## Envobyte Assignment — Setup Log
Environment
OS: Ubuntu (ThinkPad T580), Docker + Docker Compose

Stack: Laravel Sail (PHP 8.3), PostgreSQL 15, MinIO, Mailpit, Gotenberg

Base commit: ec74a1d841c7c0016aa20391ff02ea97560adb1d

Steps taken
Cloned the repository, checked out branch envobyte-assignment at the base commit, and pushed to a private GitHub repository. Invited wadud.envbyte@gmail.com as collaborator.

Copied .env.example to .env.

Created the external Docker network required by the compose file:
docker network create reverse-proxy-docker-traefik_routing

Installed PHP dependencies without PHP on the host:

docker run --rm -u "$(id -u):$(id -g)" -v "$(pwd):/var/www/html" -w /var/www/html \
  laravelsail/php83-composer:latest composer install --ignore-platform-reqs
  
 Started Sail: ./vendor/bin/sail up -d

Generated the application key: ./vendor/bin/sail artisan key:generate

Ran migrations: ./vendor/bin/sail artisan migrate

Ran the smoke test: ./vendor/bin/sail artisan test --filter=TimeEntryEndpointTest

Problems faced and how they were resolved
1. MinIO images no longer available on Docker Hub
Symptom: ./vendor/bin/sail up -d failed with:


Error response from daemon: pull access denied for minio/mc, repository does not exist or may require 'docker login'
Error response from daemon: No such image: minio/minio:latest

Cause: The minio/minio and minio/mc repositories were removed from Docker Hub (404). This is an upstream change, not a project misconfiguration.

Attempted fix: Switched both images to the quay.io/minio/* mirror, as suggested by community reports.

401 UNAUTHORIZED ... HEAD request to https://quay.io/v2/minio/minio/manifests/latest

Cause: quay.io also stopped allowing anonymous pulls of MinIO images.

Final resolution: Switched to the community-maintained fork pgsty/minio (a direct fork of MinIO's older code with the same CLI and environment-variable behavior), used for both the minio and minio-create-bucket services. The image ships with the mc client, so the existing healthcheck (mc ready local) and create_bucket.sh entrypoint continued to work without modification.

Note: This is an environment-level change only. No application code was touched for this.


2. All API tests failing with LogicException: Invalid key supplied
Symptom: Running ./vendor/bin/sail artisan test --filter=UserTimeEntryEndpointTest produced 205 failures, all rooted in:
LogicException
Invalid key supplied
at vendor/league/oauth2-server/src/CryptKey.php:77


Cause: solidtime uses Laravel Passport for API authentication. The Passport RSA key pair (storage/oauth-private.key, storage/oauth-public.key) was missing on a fresh clone. The assignment's setup steps include artisan key:generate (which only creates APP_KEY), but not Passport key generation.

Resolution: Generated the Passport keys:
./vendor/bin/sail artisan passport:install

Then cleared config cache and re-ran the tests:
./vendor/bin/sail artisan config:clear
./vendor/bin/sail artisan test --filter=UserTimeEntryEndpointTest

Outcome: The authentication-related failures disappeared once the keys existed and were readable by the Sail container.
Any remaining pre-existing failures on the base commit are noted separately below.

FAILED  Tests\Unit\Endpoint\Api\V1\UserTimeEntryEndpointTest > my active endpoint returns not found if user has no active time entry                                LogicException   
  Invalid key supplied

  at vendor/league/oauth2-server/src/CryptKey.php:77
     73▕             if (!$this->isValidKey($this->keyContents, $this->passPhrase ?? '')) {
     74▕                 throw new LogicException('Unable to read key from file ' . $keyPath);
     75▕             }
     76▕         } else {
  ➜  77▕             throw new LogicException('Invalid key supplied');
     78▕         }
     79▕ 
     80▕         if ($keyPermissionsCheck === true && PHP_OS_FAMILY !== 'Windows') {
     81▕             // Verify the permissions of the key

      +15 vendor frames 
  16  tests/Unit/Endpoint/Api/V1/UserTimeEntryEndpointTest.php:71


  Tests:    205 failed (3 assertions)
  Duration: 18.61s
  
  
 Solution (execute in order)
Step 1: Generate Passport keys

bash
./vendor/bin/sail artisan passport:install
--------------------------------------------------------


# solidtime — Envobyte Backend Assignment

Private working copy of [solidtime](https://github.com/solidtime-io/solidtime) prepared for the **Envobyte Backend Developer assignment**.
Base commit: `ec74a1d841c7c0016aa20391ff02ea97560adb1d`.

---

## Envobyte assignment

### What I did

- **Task 1 — Review and plan.** Wrote `PLAN.md` before any code. Documented every path that runs the billable-rate bulk update, every path that can create or change a running timer, the failure modes at 5M entries, and the design for Tasks 2 and 3, including what I cut.
- **Task 2 — Background rate recalculation.** Moved the bulk `UPDATE` out of the HTTP request into `App\Jobs\RecalculateBillableRatesJob`. The job re-reads the current rate hierarchy from the database at execution time, walks `time_entries` with `chunkById(1000)`, and writes only rows whose computed rate differs. Rapid changes collapse via `ShouldBeUnique` (keyed on `organization_id`) plus `WithoutOverlapping`. Filament's rate-change call is routed through the same job; screens unchanged.
- **Task 3 — Database guarantee for one running timer.** Added the partial unique index `time_entries_one_running_per_user` on `time_entries (user_id) WHERE "end" IS NULL`, created `CONCURRENTLY`. The controller catches SQLSTATE `23505` on that index and re-throws the existing `TimeEntryStillRunningApiException`, so the API contract is unchanged. The migration first resolves pre-existing duplicates by stopping all but the most recent running entry per user (`end = start`, no rows deleted) and logs the affected IDs. The cache lock was kept as a fast-path optimization.
- **Task 4 — AI log.** See `AI_LOG.md`.
- **Questions.** See `ANSWERS.md`.

### What I cut and why

| Cut | Reason |
|---|---|
| Full end-to-end PHPUnit run | Time; ran targeted filters plus the new tests. |
| 5M-row local simulation | Chunk/index choice justified by reasoning against the existing schema. |
| Redis-based debounce | `ShouldBeUnique` satisfies the "ten changes in a minute" requirement with far less complexity. |
| Filament UI changes | Brief says route the call "without changing its screens". |
| Chunk-level retry/checkpointing inside the job | Job-level retry (`tries = 3`, backoff `10/60/300`) already converges because the job is idempotent. |

### How to run the tests

```bash
./vendor/bin/sail up -d
./vendor/bin/sail artisan migrate
./vendor/bin/sail artisan queue:work --queue=rates --once   # optional sanity check

./vendor/bin/sail artisan test --filter=RecalculateBillableRatesJobTest
./vendor/bin/sail artisan test --filter=RunningTimerConstraintTest
./vendor/bin/sail artisan test --filter=RunningTimeEntryIndexMigrationTest
./vendor/bin/sail artisan test --filter=TimeEntryEndpointTest

Test-to-protection map
Every row was verified by removing the protection, re-running the test, observing the failure, then restoring the protection.

Protection removed	Test that fails	What I observed
ShouldBeUnique on the job	test_ten_dispatches_in_one_minute_create_one_unique_job	Queue::assertPushed(..., 1) failed — 10 pushes recorded.
Re-read from DB (payload carries the rate instead)	test_job_recomputes_rate_from_current_db_state_not_payload	Entry kept the stale rate (500) instead of the new 2000.
Partial unique index (Task 3)	test_database_refuses_second_running_entry	Second insert succeeded instead of raising QueryException.
QueryException → TimeEntryStillRunningApiException mapping	test_api_returns_same_error_as_application_check	Response was 500 instead of 400 time_entry_still_running.
Duplicate-resolution step in the migration	test_migration_resolves_duplicates_without_deleting_rows	CREATE UNIQUE INDEX aborted on duplicate running rows.
Tests I changed and why
ProjectMemberEndpointTest (and any sibling that asserted on billable_rate immediately after a rate change) — now fakes the queue and asserts RecalculateBillableRatesJob was pushed, or runs the job synchronously before the rate assertion. Recalculation is asynchronous by design, so an immediate-DB assertion no longer reflects the intended behaviour.

Pre-existing test failures on the base commit
[fill in: list any tests already failing on a clean checkout of ec74a1d before my changes, or state "None observed"].

Time actually spent
Phase	Budget	Actual
Setup	45 min	[45]
Task 1 — review + PLAN.md	45 min	[35]
Task 2 — background recalculation	1 h 30 min	[1h 30m]
Task 3 — database guarantee	1 h	[1h]
Task 4 — AI log	1 h	[1h]
Total	5 h	[5h]
Setup log
Environment
Ubuntu (ThinkPad T580), Docker + Docker Compose, Laravel Sail (PHP 8.3), PostgreSQL 15, MinIO, Mailpit, Gotenberg.

Steps taken
Cloned, checked out envobyte-assignment at the base commit, pushed to a private repo, invited wadud.envbyte@gmail.com.

cp .env.example .env

docker network create reverse-proxy-docker-traefik_routing

docker run --rm -u "$(id -u):$(id -g)" -v "$(pwd):/var/www/html" -w /var/www/html laravelsail/php83-composer:latest composer install --ignore-platform-reqs

./vendor/bin/sail up -d

./vendor/bin/sail artisan key:generate

./vendor/bin/sail artisan passport:install (see problem 2)

./vendor/bin/sail artisan migrate

Problems faced and resolved:-
1. MinIO images no longer pullable. pull access denied for minio/mc and No such image: minio/minio:latest — both repositories were removed from Docker Hub. Switching to quay.io/minio/* also failed with 401 UNAUTHORIZED (quay.io stopped anonymous pulls). Resolution: switched the minio and minio-create-bucket services to the community fork pgsty/minio, which ships with mc so the existing healthcheck and create_bucket.sh entrypoint work unchanged. Only the image: lines in docker-compose.yml changed; no application code was touched.

2. All API tests failing with LogicException: Invalid key supplied. Solidtime uses Laravel Passport; the RSA key pair (storage/oauth-*.key) does not exist on a fresh clone, and the brief's key:generate step only creates APP_KEY. Resolution: ./vendor/bin/sail artisan passport:install, then config:clear. Authentication failures disappeared.

3. storage/logs/laravel.log permission denied. A failed run created the log file as root, leaving the Sail user unable to append. Resolution: sudo chown -R $USER:$USER storage bootstrap/cache && sudo chmod -R 775 storage bootstrap/cache; confirmed WWWUSER in .env matches id -u.

4. Migration fatal — typed $withinTransaction. Declaring public bool $withinTransaction = false; in an anonymous migration triggers Type of …::$withinTransaction must not be defined (as in class …\Migration) because the parent property is untyped. Resolution: committed the migration's open transaction with DB::commit() before CREATE INDEX CONCURRENTLY, then DB::beginTransaction() afterwards, and dropped the property declaration entirely.

5. Migration syntax error on end. PostgreSQL treats end as a reserved word, so raw DB::statement SQL needs "end". Resolution: quoted the column — WHERE "end" IS NULL.

Repository layout (assignment-specific)
text
PLAN.md                                         # Task 1
AI_LOG.md                                       # Task 4
ANSWERS.md                                      # five questions
README.md                                       # this file
app/Jobs/RecalculateBillableRatesJob.php        # Task 2
app/Service/BillableRateService.php             # Task 2 dispatch methods
app/Http/Controllers/Api/V1/*.php               # Task 2 call sites; Task 3 mapping
app/Filament/Resources/OrganizationResource/RelationManagers/UsersRelationManager.php
database/migrations/2026_11_29_000000_add_running_time_entry_unique_index.php
tests/Unit/Jobs/RecalculateBillableRatesJobTest.php
tests/Unit/Endpoint/Api/V1/RunningTimerConstraintTest.php
tests/Unit/Migrations/RunningTimeEntryIndexMigrationTest.php
text

---

# PLAN.md

```markdown
# PLAN.md

**Assignment:** Envobyte Backend Developer
**Base commit:** ec74a1d841c7c0016aa20391ff02ea97560adb1d

---

## 1. Billable rate recalculation — current state

Each billable `TimeEntry` stores `billable_rate` (int cents), resolved in this order:
**project member → project → organization member → organization**
(`BillableRateService::getBillableRateForTimeEntry`). When one of those rates changes, the controller saves it and then runs a synchronous bulk `UPDATE` over matching time entries.

### Where the bulk update runs today

- `OrganizationController::update` → `updateTimeEntriesBillableRateForOrganization`
- `MemberController::update` → `updateTimeEntriesBillableRateForMember`
- `ProjectController::update` → `updateTimeEntriesBillableRateForProject`
- `ProjectMemberController::update` → `updateTimeEntriesBillableRateForMember` + `ForProject` + `ForOrganization`
- `app/Filament/Resources/OrganizationResource/RelationManagers/UsersRelationManager.php:98` → `updateTimeEntriesBillableRateForMember`

### What goes wrong at 5M entries

A single rate change can rewrite millions of rows inside the HTTP request:
1. **Request timeout** (PHP-FPM ~30–60s) kills the request mid-update; some rows get the new rate, others don't — **partial, inconsistent data** with the rate change already saved.
2. **Row-lock contention** across millions of rows blocks concurrent time-entry creation/edits for the whole organization.
3. **No atomicity** — unless wrapped in a transaction, which would make the lock problem worse.

---

## 2. Running timer rule — current state

`TimeEntryController::store` takes a `Cache::lock('time-entries:running:'.$member->user_id, 10)` and then, inside `storeTimeEntry`, checks `TimeEntry::where('user_id', …)->whereNull('end')->exists()` and throws `TimeEntryStillRunningApiException`. `update` blocks restarting a stopped entry (`TimeEntryCanNotBeRestartedApiException`) and changing the member of a running entry (`TimeEntryMemberCanNotBeChangedWhileRunningApiException`).

### Paths that can create or change a running entry

- `POST /time-entries` (primary path)
- `PUT /time-entries/{id}` (cannot restart via API, but the check is application-level)
- `PUT /time-entries` bulk update (per-row checks, no DB constraint)
- Direct DB access — imports, scripts, migrations — bypasses all application checks
- Concurrent `POST`s from the same user, if the cache lock is bypassed (multi-server, misconfigured cache driver, lock expiry during a slow request)

### How the rule can still break

Read-then-write with no database constraint. The cache lock narrows the window but cannot close it, especially across app servers.

---

## 3. Design — Task 2 (background recalculation)

- New `RecalculateBillableRatesJob` (`ShouldQueue`, `ShouldBeUnique`, `WithoutOverlapping`), `uniqueId = 'recalculate-billable-rates:'.$organizationId`, `tries = 3`, `backoff = [10, 60, 300]`, runs on the `rates` queue.
- **Re-reads the current rate hierarchy at execution time** (payload carries only `organizationId`). This makes the job idempotent under retries, duplicates, and out-of-order dispatch — the last job to run always converges to the current DB state.
- Walks `time_entries` for the organization with `where('billable', true)->orderBy('id')->chunkById(1000, …)` and updates only rows where `billable_rate !== computed`.
- **Chunk index at 5M rows:** `WHERE organization_id = ? AND billable = true` is served by `time_entries_organization_id_index`; `chunkById` walks `time_entries_pkey`. No new index added — `organization_id` is already indexed and `billable` is a low-cardinality boolean that would not benefit from its own index.
- **Merging:** `ShouldBeUnique` + `WithoutOverlapping` collapse ten rapid dispatches into one queued job per organization. Cost: a change that arrives *while* a job is running is processed by the next job the controller dispatches — the final state is still correct because the job re-reads the DB.
- **Concurrent writes during the job:** an entry created mid-run either (a) gets its rate from the existing model save (`setComputedAttributeValue('billable_rate')`), or (b) is re-read by a later chunk. Both paths read the same current hierarchy, so the final rate is correct. Covered by `test_job_recomputes_rate_from_current_db_state_not_payload`.
- **Filament** is routed through the same dispatch methods; screens unchanged.

---

## 4. Design — Task 3 (database guarantee for one running timer)

- Partial unique index: `CREATE UNIQUE INDEX CONCURRENTLY IF NOT EXISTS time_entries_one_running_per_user ON time_entries (user_id) WHERE "end" IS NULL`.
  - `CONCURRENTLY` avoids a table-level write lock during deploy.
  - `"end"` is quoted because `end` is a PostgreSQL reserved word.
- **Migration safety:** before creating the index, find users with `COUNT(*) > 1` running entries; for each, keep the most recently started entry running and set `end = start` on the rest (zero-duration, no rows deleted, no invented time), logging the affected IDs. Re-running the migration is a no-op because duplicates are gone.
- **API response:** `TimeEntryController::store` catches `QueryException` where SQLSTATE is `23505` and the message contains `time_entries_one_running_per_user`, and re-throws `TimeEntryStillRunningApiException` — the same 400 the application check produces today.
- **Cache lock: kept.** It is no longer the guarantee (the index is), but it prevents most concurrent requests from ever reaching the database constraint, reducing `QueryException` noise and latency under contention.

---

## 5. Deliberately left out (5-hour limit)

- Full PHPUnit suite end-to-end (ran targeted filters + new tests).
- 5M-row simulation — chunk/index choice reasoned against the schema.
- Redis-based debounce/coalesce — `ShouldBeUnique` meets the requirement with less complexity.
- Filament UI changes — brief says route the call without changing screens.
- Per-chunk checkpointing — job-level retry plus idempotency already converges.

---

## 6. Testing plan

| Test | Purpose |
|---|---|
| `test_job_recomputes_rate_from_current_db_state_not_payload` | Proves DB-read-at-runtime beats payload-carried rate |
| `test_out_of_order_jobs_converge_to_current_rate` | Ordering independence |
| `test_duplicate_job_is_idempotent` | Duplicate dispatch safety |
| `test_ten_dispatches_in_one_minute_create_one_unique_job` | Merging |
| `test_database_refuses_second_running_entry` | Index enforcement |
| `test_api_returns_same_error_as_application_check` | API contract preserved (400, not 500) |
| `test_migration_resolves_duplicates_without_deleting_rows` | Migration safety |

---

## 7. Implementation notes (added after coding)

- **Chunk size:** 1000.
- **Index for the chunk query:** `time_entries_organization_id_index` for the `WHERE`, `time_entries_pkey` for `chunkById` ordering. No new index added.
- **Final index name (Task 3):** `time_entries_one_running_per_user`.
- **Cache lock:** kept as a fast-path (see §4).
- **Migration deploy detail:** transaction is committed manually before `CREATE INDEX CONCURRENTLY` and reopened afterwards; the typed `$withinTransaction` override was dropped because Laravel's parent property is untyped.
- **Actual cuts:** same as §5.






---------------------------------------------
Final Output:-


fox@fox-ThinkPad-T580:~/phpapp/solidtime$ ./vendor/bin/sail artisan test --filter=RecalculateBillableRatesJobTest

   PASS  Tests\Unit\Jobs\RecalculateBillableRatesJobTest
  ✓ job recomputes rate from current db state not payload                                                                                                                        1.66s  
  ✓ out of order jobs converge to current rate                                                                                                                                   0.13s  
  ✓ duplicate job is idempotent                                                                                                                                                  0.10s  
  ✓ ten dispatches in one minute create one unique job                                                                                                                           0.06s  

  Tests:    4 passed (4 assertions)
  Duration: 2.55s
