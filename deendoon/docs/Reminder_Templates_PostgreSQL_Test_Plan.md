# Reminder templates — PostgreSQL 18 test plan

**Status: RUN on PostgreSQL 18.7 on 2026-12-15; all scenarios PASSED (see "Results" at the end).** Earlier test runs (the
template tests, the registration tests and the full backend suite) used SQLite, which has no row locks, no `FOR UPDATE`,
different transaction-abort semantics and a different collation. The results below are the first on PostgreSQL 18; they
do not cover other PostgreSQL versions, production-sized data or a production database (nothing was run against
production).
## What is being tested

The three provisioning paths of `MessageTemplateService` (new tenant, the seeder-safe path, the
`message-templates:provision-new-reminders` command), the tenant-row lock they share, the failure rollback, the API
ordering, and the seeder protection. Counts to expect per tenant: 14 original rows, 22 new rows, 36 in total.

## Why a disposable server is mandatory

The Laravel test suite uses `RefreshDatabase`, which runs `migrate:fresh` and **drops every table in the target
database**. It must therefore only ever point at a database that exists for this purpose. Do **not** use:

- the PostgreSQL 17 service installed on the developer machine (wrong major version, unknown contents);
- the project's local or any Railway database;
- any database whose name does not contain `scratch` or `test`.

The run used a Docker container of the official `postgres:18` image created for it alone (with its own volume and network),
removed afterwards. Starting Docker Desktop, using the image and creating the container needed the owner's approval.

## Setup (as it was actually done)

```powershell
# 1. A throw-away password, generated here and never written to a file or pasted anywhere.
$bytes = New-Object byte[] 24; [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)
$env:TPL_PG_PASSWORD = [Convert]::ToBase64String($bytes) -replace '[+/=]', ''

# 2. One container, reachable only from this machine, on a port that is not 5432 (the PostgreSQL 17 service uses that).
# (the password is kept in a restricted file outside the repository and handed over with --env-file, never typed on a command line)
docker network create tpl-pg18-net
docker volume create tpl-pg18-data
docker run -d --name tpl-pg18 --network tpl-pg18-net --env-file <restricted file with POSTGRES_PASSWORD and POSTGRES_DB=tpl_scratch_test> `
  -v tpl-pg18-data:/var/lib/postgresql -p 127.0.0.1:54318:5432 postgres:18
# the entrypoint runs a temporary server first: wait until the identity query in step 3 succeeds, not just pg_isready

# 3. Prove it is the right server BEFORE anything else (expect: 18 | tpl_scratch_test).
docker exec tpl-pg18 psql -U postgres -d tpl_scratch_test -tAc "select current_setting('server_version_num')::int / 10000, current_database()"

# 4. Point the test run at it with environment variables in THIS shell only (phpunit.xml's own <env> does not override
#    variables that are already set). Nothing in the repository is edited.
$env:DB_CONNECTION='pgsql'; $env:DB_HOST='127.0.0.1'; $env:DB_PORT='54318'; $env:DB_DATABASE='tpl_scratch_test'
$env:DB_USERNAME='postgres'; $env:DB_PASSWORD=$env:TPL_PG_PASSWORD; $env:DB_URL=''; $env:CACHE_STORE='array'
# (and a throw-away APP_KEY, as for any local test run)

# 5. Guard: this MUST print  pgsql | tpl_scratch_test | 18.x  . If it prints anything else, stop.
cd <worktree>\deendoon
php artisan tinker --execute="echo config('database.default').' | '.DB::connection()->getDatabaseName().' | '.DB::selectOne('show server_version')->server_version;"
```

## A. Automated run

```powershell
php vendor/bin/phpunit tests/Feature/ReminderTemplates tests/Feature/Auth tests/Feature/ProductionReadinessTest.php tests/Feature/ReminderTest.php --display-errors --display-warnings
```

Two tests create a database trigger to simulate a failure (`test_a_failed_tenant_is_rolled_back_alone_...` and
`test_a_row_that_appears_after_the_plan_is_still_not_duplicated`). `CREATE TRIGGER ... RAISE(ABORT, ...)` is SQLite syntax,
so those tests now pick the SQLite or the PostgreSQL (plpgsql function + trigger) variant from the connection's driver;
both variants were run (SQLite in the normal suite, PostgreSQL 18.7 here).

## B. Scenarios (run against the scratch database after `php artisan migrate --force`)

Create the starting state once (tinker, scratch database only): three tenants each holding the original seven templates
in both channels (14 rows), plus note the original bodies' hashes.

| # | Scenario | Steps | Pass criteria |
|---|---|---|---|
| 1 | New tenant: 36 rows | Create a tenant; `app(MessageTemplateService::class)->provisionDefaults($t)` (and once through `POST /api/v1/register`). | 36 rows, 18 distinct names, 18 per channel, no `(channel, name)` pair twice. |
| 2 | Dry run writes nothing | Record `select n_tup_ins, n_tup_upd, n_tup_del from pg_stat_user_tables where relname='message_templates'`; run the command without `--apply`; record again. | Counters identical; report says `would insert: 66` for 3 tenants. |
| 3 | `--apply`: exactly 22 new rows | Run with `--apply`. | Each tenant 36 rows; `n_tup_ins` grew by 66; **`n_tup_upd` unchanged** (no original row updated); `n_tup_del` unchanged. |
| 4 | Second apply adds nothing | Run `--apply` again. | `inserted: 0` for every tenant; counters unchanged. |
| 5 | Missing original is reported only | Delete one original row of one tenant (`psql`), run `--apply`. | Output names it as missing ("NOT recreated"); the row stays absent; the tenant ends with 35 rows. |
| 6 | Failed tenant rolls back alone | Create a PostgreSQL trigger that raises for one tenant's `Tenth Reminder` (SQL below); run `--apply` on 3 fresh tenants. | The failing tenant is back to 14 rows (its earlier inserts rolled back), the others have 36, exit code 1, output has the tenant id and no SQL or message text. Drop the trigger afterwards. |
| 7 | Two concurrent `--apply` for one tenant | Session A: `BEGIN; SELECT id FROM tenants WHERE id='<t>' FOR UPDATE;` and hold it (`select pg_sleep(20)`). Start two `artisan ... --apply --tenant=<t>` processes. While they wait, run the lock queries below. Then let A commit. | Both processes are seen waiting (`wait_event_type = 'Lock'`); afterwards exactly 22 new rows for `<t>` (one run inserts 22, the other reports 0 / "22/22 present"), and the duplicate query below returns no rows. |
| 8a | `provisionDefaults()` vs the command, same tenant | Same technique as 7, but one process is `php artisan tinker --execute="app(App\Services\MessageTemplateService::class)->provisionDefaults(App\Models\Tenant::find('<t>'));"` and the other is the command, on a tenant that has no new reminders yet. | Both wait; final state 36 rows, no duplicates. |
| 8b | A writer that does NOT take the lock (the known residual risk) | Optional, to document it rather than hide it: run the command while a raw `INSERT` of one planned row is committed from `psql` between the plan and the inserts (or simply observe that nothing stops two raw inserts of the same row). | Expected: a duplicate is *possible*. This is why a unique index on `(tenant_id, channel, name)` remains the robust safeguard. |
| 9 | API order and custom names | Run `tests/Feature/ReminderTemplates/MessageTemplateOrderingTest.php` (part of A), plus add custom templates named `Aaa Custom`, `zzz custom`, `Éclair` for one tenant and call `GET /api/v1/message-templates?channel=whatsapp`. | The 18 in the approved order first, then the custom ones in plain byte order of the name, whatever PostgreSQL's collation is; `sort_order` is `null` for them. |
| 10 | Lock behaviour evidence | During scenario 7, run the lock queries below; optionally `CREATE EXTENSION pgrowlocks;` (scratch database only) and `SELECT * FROM pgrowlocks('tenants');`. | The waiting backends show a lock request on the `tenants` row that is not granted; after A commits the sequence is serial. Only the one tenant is affected: a command run for another tenant meanwhile is not blocked. |
| 11 | Seeder protection | With `APP_ENV=production`: `php artisan db:seed --force` (and `--class=MessageTemplateSeeder`). With `APP_ENV=local`: the same. | Production: "MessageTemplateSeeder skipped", templates unchanged, exit 0. Local: tenants that have templates unchanged (no new reminders, no recreated originals); only a tenant with **zero** templates receives 36 rows. |
| 12 | Original seven bodies unchanged | `select name, left(encode(sha256(convert_to(body,'UTF8')),'hex'),16) from message_templates where name in (<the 7>) group by 1,2;` before the run and after scenarios 3–11. | Exactly these seven prefixes, every row: `3fb8cf62665b090c`, `2a5e2b703d45df37`, `523c30cd54561145`, `c6e6534d29597af4`, `cd98bd834b479066`, `62277d77f0a34e40`, `ada553296ff4c1ec`. |

### SQL used above

```sql
-- Scenario 6: make one tenant's Tenth Reminder fail (scratch database only)
CREATE FUNCTION tpl_fail() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'simulated failure half-way through this tenant'; END $$;
CREATE TRIGGER tpl_fail_tenth BEFORE INSERT ON message_templates
  FOR EACH ROW WHEN (NEW.tenant_id = '<tenant id>' AND NEW.name = 'Tenth Reminder') EXECUTE FUNCTION tpl_fail();
-- afterwards:  DROP TRIGGER tpl_fail_tenth ON message_templates; DROP FUNCTION tpl_fail();

-- Scenario 8b / duplicate check
SELECT tenant_id, channel, name, count(*) FROM message_templates GROUP BY 1,2,3 HAVING count(*) > 1;

-- Scenarios 7, 8a, 10: who waits for what
SELECT a.pid, a.state, a.wait_event_type, a.wait_event, left(a.query, 60) AS query
FROM pg_stat_activity a WHERE a.datname = 'tpl_scratch_test' AND a.pid <> pg_backend_pid();
SELECT l.pid, l.locktype, l.mode, l.granted, c.relname
FROM pg_locks l LEFT JOIN pg_class c ON c.oid = l.relation WHERE c.relname IN ('tenants', 'message_templates') OR l.locktype = 'tuple';
```

## Cleanup (after the run)

```powershell
docker rm -f tpl-pg18; docker volume rm tpl-pg18-data; docker network rm tpl-pg18-net   # the postgres:18 image is kept
Remove-Item Env:DB_CONNECTION, Env:DB_HOST, Env:DB_PORT, Env:DB_DATABASE, Env:DB_USERNAME, Env:DB_PASSWORD, Env:TPL_PG_PASSWORD
```

## Results (PostgreSQL 18.7, 2026-12-15)

Server: `18.7 (Debian 18.7-1.pgdg13+5)`, database `tpl_scratch_test`, container `tpl-pg18` on `127.0.0.1:54318` only. Before every
run the helper checked that Laravel's connection really was this database (driver, name, major version 18, port); the
run aborts otherwise. A scratch-only `ALTER DATABASE` turned on `log_statement = mod`, `log_lock_waits` and a 500 ms
`deadlock_timeout`; `pgrowlocks` was installed in the scratch database only.

| # | Scenario | Result | Evidence |
|---|---|---|---|
| A | Automated tests | **PASS** | `tests/Feature/ReminderTemplates` (41 tests), `Auth` (all), `ProductionReadinessTest`, `ReminderTest`: **166 tests, 950 assertions, exit 0**. The two SQLite-trigger tests were made driver-aware and ran with PostgreSQL triggers. A first run (49 tests, before the seeder fix below) also passed. |
| 1 | New tenant: 36 rows | **PASS** | 36 rows, 18 names, 18 per channel, 0 duplicates; a second `provisionDefaults()` added none. |
| 2 | Dry run writes nothing | **PASS** | `pg_stat_user_tables` counters unchanged; server log: 0 INSERT/UPDATE/DELETE; original rows' `xmin` fingerprint unchanged. |
| 3 | `--apply` adds exactly 22 per tenant | **PASS** | 3 tenants 14 → 36; `n_tup_ins` +66, `n_tup_upd` and `n_tup_del` unchanged; server log: 66 INSERT, 0 UPDATE, 0 DELETE; original rows' ids, row versions and bodies identical. |
| 4 | Second apply | **PASS** | `inserted: 0`; counters and log unchanged. |
| 5 | Missing original | **PASS** | Reported ("2 original row(s) missing (reported, NOT recreated)"); 0 rows recreated; 0 INSERTs in the log. |
| 6 | Failed tenant rolls back alone | **PASS** | PostgreSQL trigger raising on `Tenth Reminder`: failing tenant back to 14 rows, the others 36, exit code 1, output free of SQL and message text; after dropping the trigger a retry completed it (36). Repeated in the end-to-end sweep. |
| 7 | Two concurrent `--apply`, same tenant | **PASS** | With a row lock held, both processes waited (`Lock/transactionid`, `Lock/tuple`); one inserted 22, the other found 22 present and inserted 0; 36 rows, 0 duplicates; server log showed "still waiting for ShareLock … AccessExclusiveLock on tuple". |
| 8a | `provisionDefaults()` vs the command | **PASS** | Both waited; `provisionDefaults()` won, the command inserted 0; 36 rows, 0 duplicates. Repeated in the sweep with two tenants at once (4 waiting backends, all exits 0, 36/36). |
| 8b | A writer that takes no lock | **RISK CONFIRMED (expected)** | Raw `INSERT` waited 7.5 s behind the command's transaction (foreign-key lock vs `FOR UPDATE`), then inserted a **duplicate** `Fifth Reminder`/whatsapp (37 rows); the dry run then reported "1 duplicate(s)". Only a unique index prevents this. |
| 9 | API order, custom names | **PASS** | PostgreSQL's own `ORDER BY name` (en_US.utf8) gives `Aaa Custom < a lower < éa < Éclair < Mmm custom < Zulu < zzz custom`; the API returns the 18 in sequence, then byte order (`Aaa Custom < Mmm custom < Zulu < a lower < zzz custom < Éclair < éa`), so it does not depend on the collation. |
| 10 | Lock evidence | **PASS** | `pg_stat_activity` waits, `pg_locks` (granted and ungranted), `pgrowlocks('tenants')` = `For Update` held by the holder's pid, lock-wait lines in the server log. An unrelated tenant finished in 2.6 s while another tenant was locked (not blocked). |
| 11 | Seeder protection | **PASS** | `APP_ENV=production`: `db:seed --force` and `--class=MessageTemplateSeeder --force` both exit 0 with "MessageTemplateSeeder skipped"; rows unchanged, unprovisioned tenant stays at 0. `APP_ENV=local`: existing tenants unchanged; the unprovisioned tenant gets 36, **including when it comes after tenants that already have templates** (see below). |
| 12 | Original seven unchanged | **PASS** | End-to-end sweep over 7 tenants: fingerprint of the 84 original rows (ids + row versions + body hashes) identical before and after rollback, concurrency and seeding; `n_tup_upd`/`n_tup_del` unchanged; exactly one hash per name = the seven expected prefixes; 252 rows (7 × 36), 0 duplicates. |

### Defect found by this run, and fixed

The first seeder run in a local environment left the unprovisioned tenant with 0 rows. Eloquent's `each()` stops iterating
as soon as its callback returns `false`, and the seeder's callback returned the "tenant already has templates" result, so
every tenant after the first such tenant was skipped. It could only make a development seed do less, never touch an
existing tenant, but it was wrong. Fixed in `MessageTemplateSeeder` (the callback no longer returns a value) and covered by
`test_the_seeder_keeps_going_past_tenants_that_already_have_templates`, which fails against the old code.

### Notes

- An early scenario run was repeated because my own helper had a bug (a reserved PowerShell variable stopped the background
  commands from starting): nothing was tested in that attempt and the tenants were untouched.
- The automated tests use `RefreshDatabase`, which wipes the scratch database; the scenario data of that moment was lost,
  which is why scenario 12 was redone as one continuous sweep with no PHPUnit in between.
- Not claimed: other PostgreSQL versions; production-sized data; behaviour under load; anything on a production database.

## What a pass would and would not prove

A full pass of A and B would show that insert-only provisioning, the per-tenant transaction, the failure rollback, the
ordering and the seeder protection behave on PostgreSQL 18, and that the tenant lock serializes the three provisioning
paths. It would **not** show that a writer outside those paths is held back (scenario 8b), and it does not replace the
unique index discussed in `Message_Templates.md`.
