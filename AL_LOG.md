# AI_LOG.md

## Tools used

- **ChatGPT (GPT-4-class)** — code review, drafting the job/migration skeleton, and wording for `PLAN.md` / `ANSWERS.md`.
- **Claude** — second opinion on the partial-unique-index migration and the `QueryException` mapping.
- **GitHub Copilot inline** — small completion inside `BillableRateService` and the test files.

## Three prompts that helped most

1. > "Laravel 11 + PostgreSQL. I need a queued job that recomputes a derived column for all rows of an organization after a rate change. It must be idempotent under retries, duplicate dispatches, and out-of-order execution, and it must not carry the new rate in the payload. Show the class with `ShouldBeUnique` and `WithoutOverlapping`, and explain what `uniqueFor` does."

2. > "PostgreSQL treats `end` as a reserved word. My raw `DB::statement` fails with `syntax error at or near "end"`. The Laravel query builder quotes it automatically — why doesn't `DB::statement`? Show the corrected statement for a partial unique index on `(user_id) WHERE end IS NULL`."

3. > "I have a migration that must (a) resolve pre-existing duplicate running time entries without deleting rows, (b) create a partial unique index CONCURRENTLY. The anonymous `Migration` class throws `Type of …::$withinTransaction must not be defined` when I declare it with a type. Show a version that does not override the property and commits/opens the transaction manually around the concurrent DDL."

## Where the AI was wrong, incomplete, or risky

**1. Typed `$withinTransaction` property.** The AI's first migration draft declared `public bool $withinTransaction = false;` in an anonymous class extending `Illuminate\Database\Migrations\Migration`. Running `artisan migrate` threw a fatal: *"Type of …::$withinTransaction must not be defined (as in class …\Migration)"* — the parent property is untyped, and PHP forbids changing the type in a subclass. **How I noticed:** the fatal appeared before any SQL ran. **What I did instead:** dropped the property override entirely and manually `DB::commit()` before `CREATE INDEX CONCURRENTLY`, then `DB::beginTransaction()` after — verified with `grep` on the framework's `Migration.php` that the parent property is `public $withinTransaction = true;` (untyped).

**2. Unquoted reserved word `end` in raw SQL.** The AI's migration used `WHERE end IS NULL` inside `DB::statement`. PostgreSQL rejected it with *`syntax error at or near "end"`*. The query builder's `whereNull('end')` works because the builder quotes identifiers; raw `DB::statement` does not. **How I noticed:** the migration output showed the exact `LINE 1:` snippet with the caret under `end`. **What I did instead:** quoted the column (`WHERE "end" IS NULL`) in every raw statement and confirmed by re-running `artisan migrate`.

**3. (Minor) The AI initially suggested `quay.io/minio/*` for the MinIO image fix.** That also failed with `401 UNAUTHORIZED` because quay.io stopped anonymous pulls. **How I noticed:** `docker compose up` failed on the same step after the change. **What I did instead:** switched to the community fork `pgsty/minio`, which ships with `mc` so the existing healthcheck and `create_bucket.sh` kept working.

## Rules for a five-engineer team using AI on a codebase like this

**Always checked by a person:**
- **Migrations and any DDL** — especially `CONCURRENTLY`, transaction boundaries, and reserved words. Read the generated SQL, not just the PHP.
- **Database constraints and their failure modes** — a unique index changes what can fail at runtime; the engineer must confirm the API still returns the documented error, not a 500.
- **Concurrency and idempotency claims** — "the job is idempotent" or "the lock prevents duplicates" must be proven by a test that fails without the protection.
- **Anything touching billing, rates, or money** — a stale rate is a financial bug, not a display bug.
- **Queue semantics across servers** — `ShouldBeUnique`'s guarantees depend on the cache driver being shared and the `uniqueFor` window; a reviewer must confirm that assumption holds in the target environment.
- **Security-sensitive diff surface** — AI PRs that touch auth, permissions, or raw SQL always get a line-by-line read.

**Process:**
- AI-generated code lands in a separate commit so reviewers can diff the human changes from the generated ones.
- Every PR description must list which prompts produced the code and what the author verified manually.
- At least one test per AI-generated behaviour must be shown failing without the change before merge.