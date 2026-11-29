cat > PLAN.md << 'EOF'
# PLAN.md

**Author:** [Hasan Mahmud]
**Date:** Nov 29, 2026
**Assignment:** Envobyte Backend Developer

---

## 1. Billable Rate Recalculation: Current State and Problems

### Where the bulk update happens

The billable rate is stored on each `TimeEntry` as an integer (cents) and is resolved through a hierarchy: **project member → project → organization member → organization**. The `BillableRateService` is responsible for this logic.

When any of these rates change, the respective controller calls a bulk update over all matching time entries. This occurs in at least:

- **Organization settings** (updating organization billable rate)
- **Member management** (updating organization member billable rate)
- **Project settings** (updating project billable rate)
- **Project member management** (updating project member billable rate)
- **Filament admin panel**

The bulk update is executed **synchronously inside the HTTP request**.

### What goes wrong at 5 million entries

On an organization with 5 million time entries, a single rate change triggers an `UPDATE` affecting potentially millions of rows. This causes:

1. **Request timeout**: PHP-FPM or web server timeouts (typically 30–60 seconds) will kill the request, leaving the update partially applied. The user sees an error, but some rows are already updated and others are not — **data is left in an inconsistent state**.
2. **Database lock contention**: A long-running `UPDATE` holds row locks on millions of rows, blocking concurrent time entry creation and edits. This degrades performance for all users in the organization.
3. **No atomicity guarantee**: If the request dies mid-update, there is no rollback (unless wrapped in a transaction, which would make the lock problem worse). The rate change is saved, but the time entries are only partially updated.

---

## 2. Running Timer Rule: Current Enforcement and Gaps

### How it is enforced today

`TimeEntryController` checks before creating a new running entry: if the request has `end = null` and a running time entry already exists for the member, it throws `TimeEntryStillRunningApiException`. A cache lock is also used to prevent concurrent starts within the same process.

### Other paths that can create or change a running entry

- **API `POST /time-entries`**: The primary creation path.
- **API `PUT /time-entries/{id}`**: Can change `end` from a value to `null` (restarting a stopped timer), though the controller explicitly throws `TimeEntryCanNotBeRestartedApiException` for this case. However, this check is application-level only.
- **Bulk update endpoints**: If any bulk operation allows setting `end = null`, the rule could be bypassed.
- **Direct database access** (imports, scripts, migrations): Bypasses all application checks.
- **Race condition**: Two concurrent `POST` requests from the same user, both passing the `exists()` check before either inserts, can both succeed if the cache lock is not perfectly scoped or if the lock is bypassed (e.g., different app servers without shared cache).

### How the rule can still be broken

The application check is a **read-then-write** pattern with no database-level constraint. Under concurrent requests or direct DB access, two running entries can exist. The cache lock reduces the window but does not eliminate it, especially in multi-server deployments where cache drivers may not be shared or where lock expiry is misconfigured.

---

## 3. Design for Task 2: Background Rate Recalculation

### Job architecture

I will create a queued job (e.g., `RecalculateBillableRatesJob`) that:

1. **Reads the current rate hierarchy from the database** at execution time (not from the payload). This is critical: if a job carries the new rate in its payload, and another rate change occurs before the job runs, the job would apply a stale rate. Reading from DB ensures the final state is always correct.
2. **Identifies affected time entries** using a chunked query (`chunkById` with a suitable index on `organization_id` and `billable` columns). At 5 million rows, the query will use the existing `time_entries_organization_id_index` (or similar) to avoid a full table scan.
3. **Recomputes `billable_rate`** for each entry using the same logic as `BillableRateService`.
4. **Updates only entries whose computed rate differs** from the stored value, minimizing writes.

### Merging and deduplication

To satisfy "ten rate changes within a minute must not cause ten full rewrites":

- I will use **Laravel's `ShouldBeUnique`** on the job, keyed by `organization_id`. If a job for the same organization is already queued or running, additional dispatches will be discarded. This means at most one job per organization is in the queue at any time.
- **Cost**: If a rate change occurs while a job is already running, the new change will be processed by the next job only if explicitly re-dispatched. I will dispatch a new job **after the current one completes** (or use a "pending" flag) to ensure no changes are missed. A simpler approach: dispatch unconditionally, but use `WithoutOverlapping` middleware to ensure only one instance runs at a time; queued duplicates will wait. For the assignment, `ShouldBeUnique` with a short `uniqueFor` (e.g., 60 seconds) is sufficient for the merging requirement.

### Concurrent writes during recalculation

A time entry created or edited while a recalculation is running must also end with the correct rate. This is guaranteed because:

- The job reads rates **at execution time** and recomputes every entry it touches.
- For entries created **after** the job has passed their chunk, the creation logic itself computes the rate using the current hierarchy (existing behavior). If a rate change occurred before creation, the new entry already has the correct rate.
- **Edge case**: An entry is created with rate X, then the job (which started before the creation) passes over it and recomputes using the current (new) rate Y. The final rate is Y, which is correct. If the creation happens **after** the job finishes, it uses the new rate from the hierarchy. In all cases, the final rate matches the current hierarchy.

I will write a test that creates a time entry, dispatches the job, creates another entry mid-job (using a fake queue or mocking), and asserts both end with the correct rate.

### Filament admin panel

The Filament resource that calls the bulk update will be modified to dispatch the same job instead of running the update synchronously. The UI screens remain unchanged; the confirmation dialog and response are preserved.

---

## 4. Design for Task 3: Database Guarantee for One Running Timer

### Database constraint

I will add a **partial unique index** on `time_entries`:

```sql
CREATE UNIQUE INDEX time_entries_one_running_per_member
ON time_entries (member_id)
WHERE end IS NULL;