# Deendoon — Backup & Restore

| | |
|---|---|
| **Status** | Implemented and tested **locally**. Nothing in this document has been set up in production (no bucket, token, key, Railway service or migration). Section 11 lists the manual steps, in order. |
| **Revision** | 2026-12-07 (backup-only rollout: backups run on their own scheduler; the customer-facing jobs stay off) |
| **Rollout mode** | **Backup-only.** Only `scheduler-backup` is created. `scheduler-core` (reminders, trial/subscription expiry, notification cleanup, recycle-bin purge) is **not created or started** and needs a **separate owner approval** (section 8). |
| **Scope** | Customer files in Cloudflare R2, the PostgreSQL database, a 30-day recovery period for deleted attachments, and the Laravel scheduler that runs it all. |

## 1. What protects what

| Layer | Protects against | Where it lives | Kept for |
|---|---|---|---|
| **Recycle bin** (in the app) | A user deleting an attachment by mistake | `trash/{tenant}/{id}/…` in the *primary* bucket + a `deleted_attachments` row (the full original record) | 30 days |
| **File backup** | Lost/overwritten/deleted files, a bad bug, a compromised app credential | A **separate** R2 bucket, separate credentials, **everything encrypted** | Live files: as long as they exist. Replaced or deleted copies: 30 days |
| **Database backup** | Database loss or corruption | Same separate bucket, `db/{Y}/{m}/{d}/…`, **encrypted** | 30 days (the newest 3 are always kept) |

The recycle bin and the backup are independent on purpose: a deleted attachment can be recovered from either.

## 2. What was verified about R2 (and what the design therefore avoids)

Checked against Cloudflare's documentation before designing:

- R2 does **not** implement S3 object **versioning**, **replication** or **Object Lock**. Nothing here relies on them.
- R2 **bucket locks** (retention rules) exist but are set by an administrator in Cloudflare, not through the S3 credentials. They are an *optional extra layer* here, not a dependency.
- R2 API tokens are scoped per bucket as **Object Read & Write** or **Object Read only**. There is **no write-only / no-delete token**, so the backup token *can* delete inside the backup bucket. Protection comes from keeping it off the web service, scoping it to one bucket, and the append-only layout.
- Lifecycle rules need an admin-level token; retention is therefore also enforced in code (`backup:prune`).

## 3. Encryption and signing (nothing readable in the backup bucket)

**Everything written to the backup bucket is encrypted client-side before upload and signed**: customer files, manifests (which hold original filenames and customer metadata) and database dumps. The server can *write* backups but can never *read* one back.

| Piece | How |
|---|---|
| Per-object key | A fresh random 256-bit key for **every** object (XChaCha20-Poly1305 in authenticated 1 MiB chunks). |
| Recovery recipients | That key is **sealed** (libsodium `crypto_box_seal`) to **two offline public keys**: a **primary** and a **secondary** recovery key. Either private key alone can open any backup. Key ids (first 8 bytes of SHA-256 of the public key) are stored in each object so you can tell which key opens it. |
| Private recovery keys | Generated **offline**, never configured on any server, in any environment variable, or in application storage. The production server never needs one. |
| Signing | Every object ends with a 100-byte footer: SHA-256 of the whole object plus an **Ed25519 signature** (over the hash and the object's context). The signing **secret** lives on the backup scheduler service; it signs but cannot decrypt anything. Anyone holding only the bucket token and the public recovery keys can produce *encrypted* objects but not *signed* ones, so a forged, truncated, swapped or tampered object is rejected **before** anything is decrypted. |
| Context binding | The original storage key (files), `database`, `database-manifest` or `file-manifest` is signed **and** authenticated inside every encrypted chunk. A valid backup moved under another key fails verification. |
| Identifiers | A version is named `{source mtime}-{plain size}-{recipient-set id}-{first 16 hex of the SHA-256 of the *encrypted* object}`. No plaintext hash is ever visible; plaintext hashes exist only inside the encrypted manifests. |

**Visible without a private key:** the original storage keys (business and record ULIDs plus a generated file name, never a customer-chosen name), sizes, timestamps and key ids. **Not visible:** file contents, original filenames, MIME types, which record a file belongs to, row counts, or anything inside a dump.

### Where each key lives

| Key | Where | Who needs it |
|---|---|---|
| Primary recovery **private** key | Offline: password manager entry **A** | Only whoever performs a restore |
| Secondary recovery **private** key | Offline, **different** place from the primary (e.g. a sealed copy held by a second person) | Only for recovery if the primary is lost |
| Recovery **public** keys | `BACKUP_ENCRYPTION_PUBLIC_KEY`, `BACKUP_ENCRYPTION_PUBLIC_KEY_SECONDARY` on the backup scheduler | The server (to encrypt) |
| Signing **secret** key | `BACKUP_SIGNING_SECRET_KEY` on the backup scheduler **only** | The server (to sign) |
| Signing **public** key | In the offline recovery kit (and optionally `BACKUP_SIGNING_PUBLIC_KEY`) | Whoever restores (to verify) |

### Recovery kit (keep it complete; test it yearly)
1. Primary recovery private key file, location A.
2. Secondary recovery private key file, location B.
3. The **signing public key** (a line of text).
4. This document and the application repository (to run the restore commands).
5. Read access to the backup bucket (a token created at restore time is fine).

### Key rotation (no access to old backups needed)
1. Offline machine: `php artisan backup:keygen --recipient-only --secret-file=NEW.key` gives a new recovery key pair (or generate a whole new set).
2. Replace the retired public key in `BACKUP_ENCRYPTION_PUBLIC_KEY` (or `…_SECONDARY`) on the backup scheduler and redeploy it.
3. The recipient set is part of every version name, so the **next daily run re-encrypts every live file** from the primary bucket to the new key set, and database dumps use it immediately. The superseded copies age out like any replaced version.
4. **Keep the old private key until 30 days after the rotation** (old dumps and deleted-file copies in the recovery window are still sealed to it), then retire it.
5. Run `backup:verify-database --deep` and restore one file with the new key to prove it.

*Signing key rotation:* generate a new signing pair; set the new `BACKUP_SIGNING_SECRET_KEY`; list **both** public keys, comma-separated, in `BACKUP_SIGNING_PUBLIC_KEY` / `--signing-public-key` until the old objects have aged out (30 days).

### Loss and compromise scenarios
| Event | Effect | Action |
|---|---|---|
| One recovery private key lost | None: the other opens everything | Rotate (generate a replacement, redeploy) immediately |
| **Both** recovery private keys lost | Existing encrypted backups are **permanently unreadable** | Generate new keys now so new backups are readable; the application database and live files are unaffected |
| Server / scheduler compromised | Attacker can write and delete backups and sign, but **cannot read any backup** | Rotate the signing key and the backup token; restore from what is intact |
| Backup bucket token leaked | Attacker can delete or add objects but **cannot read** backups and **cannot forge a signed one** | Revoke and replace the token; deletions are limited by the optional bucket lock |
| A recovery private key leaked | That key can open backups (it still cannot forge signatures) | Rotate at once; backups from before the rotation stay readable by the leaked key until they age out |

## 4. How the file backup works

Daily `backup:files` (03:00 UTC):

1. Lists the primary bucket (`documents/` and `branding/`; not `trash/`).
2. For every new or changed file: streams it, **encrypts and signs it**, and writes `files/{original key}/{version}` (the original key is preserved) after verifying the stored size.
3. One unreadable file never stops the others (the run is marked failed and the failure listed).
4. A key that vanished from the source gets a **tombstone**; one that comes back gets an `.alive` marker, so a mistaken tombstone can never age a live file out.
5. Writes an **encrypted, signed manifest** (`manifests/files/{Y}/{m}/{d}/{run}.json.enc`) listing each copy: key, version, sizes, plaintext and stored hashes, business id, recipient key ids, and which database row (table, id, filename, MIME type) used it.

It refuses to run unless the backup disk is a different bucket **and** uses a different access key, and unless two recovery keys and a signing key are configured: **nothing is read or written otherwise**.

### The mass-deletion guard
If one run would mark at least 5 files **and** more than half of everything backed up as deleted, that is treated as a wrong bucket / wrong credentials / failed listing rather than real deletions. Only the **tombstoning** is held back:
- every new and changed file is **still backed up**; existing copies stay untouched;
- a warning is recorded in the run, shown in **System → Scheduler** (Web Panel) and in `backup:status` (verdict `WARNING`), logged at error level, `backup:files` exits non-zero and the external heartbeat is told `/fail`;
- it repeats on every run until you investigate and, if the deletion is real, accept it once: `php artisan backup:files --accept-deletions`. `backup:files --dry-run` shows whether the guard would trip.

### Retention (30 days)
Live files are mirrored for as long as they exist. A replaced version is removed 30 days after it was replaced; a deleted file's copies 30 days after the deletion was **detected** (so a missed or failed backup only ever *extends* the window); manifests and dumps after 30 days (the newest 3 dumps always stay).

## 5. How the database backup works

Daily `backup:database` (03:30 UTC):
1. Checks `pg_dump` is **at least the server's version** (fails with both versions named otherwise).
2. Exports one consistent snapshot, runs `pg_dump --snapshot` (custom format) **and counts every table's rows in that same snapshot**, so the manifest describes the dump exactly even while the application writes.
3. Encrypts to both recovery keys, signs, uploads `db/{Y}/{m}/{d}/deendoon-{time}.dump.enc` and an encrypted `.manifest.enc`, then reads the upload back and confirms its checksum.
4. `pg_dump` error text is kept for diagnosis with the password and any `scheme://user:password@` credentials removed. The password only ever travels in the process environment.

The connection settings are Laravel's **effective** ones, so a `DB_URL` / `DATABASE_URL` configuration works (reading the raw `database.connections.pgsql.host` would have pointed at `127.0.0.1`). The admin panel's on-demand SQL download uses the same resolver.

## 6. Deleted-attachment recovery (30 days)

Deleting a customer, debt, case or support-ticket attachment copies the file to `trash/…`, saves the full row in `deleted_attachments`, then removes the original and the row. For the user nothing changes. If the new table does not exist yet (code deployed before the migration) the delete behaves **exactly as it did before the recycle bin existed**: same authorization, same audit entry, same file removal.

- `php artisan attachments:list-deleted [--tenant=ID]`
- `php artisan attachments:restore-deleted RECYCLE_ID [--replace-file]`: same record (id, business, filename, type, description, uploader, date) and file; refuses to overwrite an existing file unless told to.
- `attachments:purge-trash` (daily 04:30 UTC) removes what is past 30 days; before the migration it reports "nothing to purge" instead of failing.

**In backup-only mode this purge is NOT scheduled** (it belongs to the core scheduler, and it needs the primary bucket's *write* credentials, which the backup service deliberately never holds). Consequences, all by design and all reversible:
- Recovery works exactly the same (`attachments:list-deleted`, `attachments:restore-deleted`); neither needs a scheduler.
- A deleted attachment stays in the recycle bin **past 30 days** until someone purges it. It does not count toward the business's storage quota (its row is gone) and it is not part of the file backup (which covers `documents/` and `branding/` only).
- **Until `scheduler-core` is approved, an operator must run `php artisan attachments:purge-trash` by hand** on the web service (which holds the primary credentials), at least **weekly**. Running it more often is harmless; before the migration it reports "nothing to purge".
- This is an interim operating step, not a design change: the 30-day promise to users is only kept while that purge is run.

**Weekly manual purge (procedure, on the web service):**
1. Look first: `php artisan attachments:list-deleted`. Any row whose **Recoverable until** date is in the past is overdue (its file is still kept).
2. Purge: `php artisan attachments:purge-trash`. Expected output: `Recycle bin: removed N expired attachment(s).` (`N` may be 0). A failure prints `Recycle bin purge FAILED: …` and exits non-zero; the files stay, so it is safe to re-run once the cause is fixed.
3. Verify: `php artisan attachments:list-deleted` again. It must show **no** row with a past **Recoverable until** date (or `No deleted attachments are waiting in the recycle bin.`). `php artisan backup:status` must show the `trash` job as `ok` with a **Last run** from today; a failed purge shows `FAILED` there and in the Web Panel's Backups table.
4. Items still inside their 30 days are untouched and stay restorable (`attachments:restore-deleted`). Purging an expired item is permanent: its file is gone from the recycle bin (an older copy may still exist in the file backup for the retention window).

## 7. Configuration

Set the `BACKUP_*` values **only on the backup scheduler service**.

| Variable | Purpose |
|---|---|
| `SCHEDULER_ROLE` | `all` (default, one service), `core` (reminders, expiry, notification and recycle-bin jobs) or `backup` (only the backup jobs). **Backup-only rollout: `backup` on `scheduler-backup`.** |
| `CORE_SCHEDULER_ENABLED` | Default `true` (unchanged behavior). **Backup-only rollout: set `false` on EVERY service (web and `scheduler-backup`).** The customer-facing jobs are then registered in no process whatever `SCHEDULER_ROLE` says, `scheduler:status` and the Web Panel expect the *backup* heartbeat, and the Web Panel says "Backup-only mode". Set it back to `true` only as part of the separately approved core-scheduler step. |
| `BACKUP_ENABLED` | `true` turns on the scheduled backup jobs (default `false`). Set it only after `backup:preflight` passes and a first manual run was verified. |
| `BACKUP_R2_ACCESS_KEY_ID`, `…_SECRET_ACCESS_KEY`, `…_BUCKET`, `…_ENDPOINT` | The backup bucket and its **own** token (Object Read & Write, scoped to that bucket). |
| `BACKUP_SOURCE_DISK=backup_source_r2`, `BACKUP_SOURCE_R2_ACCESS_KEY_ID`, `…_SECRET_ACCESS_KEY` | A **read-only** token on the primary bucket. **Required** when `SCHEDULER_ROLE=backup`. |
| `BACKUP_ENCRYPTION_PUBLIC_KEY`, `BACKUP_ENCRYPTION_PUBLIC_KEY_SECONDARY` | The two recovery **public** keys (from `backup:keygen`). Both are required; `BACKUP_ALLOW_SINGLE_RECIPIENT=true` accepts a single key deliberately (not recommended). |
| `BACKUP_SIGNING_SECRET_KEY` (+ `BACKUP_SIGNING_PUBLIC_KEY`) | The signing secret (signs, cannot decrypt) and, for verification, its public key (a comma-separated list is accepted). |
| `BACKUP_RETENTION_DAYS` (30), `BACKUP_KEEP_MIN_DATABASE_BACKUPS` (3), `ATTACHMENT_TRASH_RETENTION_DAYS` (30) | Retention. |
| `BACKUP_CATCHUP_AFTER_HOURS` (25) | The hourly catch-up runs a backup if none succeeded within this many hours. |
| `BACKUP_HEARTBEAT_URL_FILES`, `BACKUP_HEARTBEAT_URL_DATABASE` | Optional external monitor URLs (see §9). Treated as secrets; never logged. |
| `PG_DUMP_BINARY`, `PG_RESTORE_BINARY` | Client binaries (the image installs the PostgreSQL **18** client). |
| `BACKUP_SCHEDULE_FILES/DATABASE/PRUNE/TRASH` | Daily times (defaults 03:00, 03:30, 04:00, 04:30 UTC). |
| `BACKUP_SCRATCH_DB_*` | A throw-away **PostgreSQL 18** for restore rehearsals; the database name must contain `scratch`, `restore` or `test`. |

`php artisan backup:keygen --primary-secret-file=A.key --secondary-secret-file=B.key` (offline) prints exactly which lines to set on the server. It never prints a recovery private key.

## 8. The scheduler: what must be true on Railway

Verified earlier in production: the web container runs only `php artisan serve`; **nothing ticks the scheduler**, so the existing jobs (reminders, trial expiry, subscription expiry, notification cleanup) have never run automatically. A scheduler is an always-on process running `php artisan schedule:work`.

### Backup-only rollout (the current plan)

Only **one** scheduler service is created now. The customer-facing jobs stay dormant.

| Service | Start command | Key variables | Holds |
|---|---|---|---|
| `scheduler-backup` | `php artisan schedule:work` | `SCHEDULER_ROLE=backup`, `CORE_SCHEDULER_ENABLED=false`, `BACKUP_ENABLED=false` until step 11 | `DB_*`, `APP_KEY`, `CACHE_STORE`, `APP_FILES_DISK` (bucket *name* only), `BACKUP_*`, and the **read-only** source token. **No `AWS_*` write credentials.** |
| `web` (existing) | unchanged | `CORE_SCHEDULER_ENABLED=false` (so the Web Panel and `scheduler:status` describe this rollout), **no** `BACKUP_*` | unchanged |
| ~~`scheduler-core`~~ | **not created, not started** | | |

What this guarantees, and what tests prove (`BackupOnlyRolloutTest`, `SchedulerRolesTest`):
- `SCHEDULER_ROLE=backup` schedules **only** `backup:files`, `backup:database`, `backup:prune`, the two hourly `--if-overdue` catch-ups and its own heartbeat. It does **not** schedule `reminders:fire-due`, `subscriptions:expire-trials`, `subscriptions:expire`, `notifications:prune-read` or `attachments:purge-trash`.
- A second lock: with `CORE_SCHEDULER_ENABLED=false` **no role** (not even a mistaken `all`) registers those jobs, and on the clock none of them is due at 01:00, 01:05, 02:00 or 04:30.
- The backup system needs nothing from the core scheduler: file and database backups, `backup:prune` retention (30 days, newest 3 database backups kept), the hourly catch-up, `backup:verify`, `attachments:list-deleted` and `attachments:restore-deleted` all work without it. The only job lost is the recycle-bin **purge** (see section 6: run it by hand weekly).
- `backup:preflight` confirms the core jobs are off ("backup-only mode") and, in production, that the backup scheduler's heartbeat is alive; `scheduler:status` and the Web Panel then expect the **backup** heartbeat.

### Turning on the customer-facing jobs later (NOT part of this rollout)

`scheduler-core` must **not** be created, and `CORE_SCHEDULER_ENABLED` must **not** be set back to `true`, without a **separate, explicit owner approval**. The pre-production review found that the first run would (a) send a one-time burst of in-app notifications for every stale incomplete reminder, (b) move every lapsed trial to the Free plan and make all but 2 customers read-only, and (c) mark every paid subscription past its `expires_at` as expired, making **all** that business's customers read-only. Before approving: run the read-only counting queries from the review, decide how each affected business is treated, take a database snapshot, and plan to watch the first run. Then: create `scheduler-core` (`SCHEDULER_ROLE=core`, the web service's variables, **no** `BACKUP_*`), set `CORE_SCHEDULER_ENABLED=true` on every service, and confirm `scheduler:status` shows both heartbeats.

### Optional later layout (two services) and the single-service alternative

| Service | `SCHEDULER_ROLE` | Holds |
|---|---|---|
| `scheduler-core` | `core` | The web service's variables (`DB_*`, `APP_KEY`, `AWS_*`, `APP_FILES_DISK`, `CACHE_STORE`…). **No** `BACKUP_*`. |
| `scheduler-backup` | `backup` | As above. |

This way the credentials that can write customer files and the credentials that can delete backups are **never in the same process**. (One service with `SCHEDULER_ROLE=all` also works and is simpler, at the price of holding both, and it would start the customer-facing jobs.)

Requirements for every scheduler service:
- **Restart policy: Always** (Railway's default retries a failing service a limited number of times, and a stopped scheduler runs nothing). No public domain.
- **`CACHE_STORE=database` (or `redis`) on the web service *and* the schedulers.** `onOneServer()` locks and the heartbeat the Web Panel reads live in the cache; a per-container store (`file`, `array`) silently breaks both. The database store supports locks (the standard `cache_locks` table). `scheduler:status`, `backup:preflight` and the Web Panel warn, and in production fail, when the cache is not shared.
- Every web deploy also redeploys the schedulers (same repository): a daily job whose exact minute falls inside a restart is covered by the **hourly catch-up** (`backup:files --if-overdue` at :30, `backup:database --if-overdue` at :40), which does nothing when a backup succeeded in the last 25 hours.
- Overlap locks expire in 10 to 120 minutes (not the framework's 24 hours), and Laravel releases them on SIGTERM, so a killed run cannot block the next day's job.
- Every run is recorded (`scheduled_task_runs`, `backup_runs`); a heartbeat is stamped every minute (`scheduler:heartbeat`, `scheduler:heartbeat:backup`).

## 9. Seeing failures

| Where | What you see |
|---|---|
| **Web Panel → System → Scheduler** | Heartbeat banner, last run and result per job, a **Backups** table with failures and warnings (e.g. the deletion guard), notices for missing migrations and a non-shared cache. |
| `php artisan backup:status` | Per job: ok / FAILED / **WARNING** / STALE (> 36 h) / NEVER RAN; exits non-zero on any problem. |
| `php artisan scheduler:status` | Heartbeat age (the backup scheduler's in backup-only mode), latest result per task, cache check; exits non-zero. |
| Application log | `error`-level entries for any failed or warned backup run. |
| **External heartbeat** (recommended) | With e.g. a Healthchecks.io check per job: set `BACKUP_HEARTBEAT_URL_FILES` / `_DATABASE`. A success pings the URL, a failure or guard warning pings `…/fail`, and **silence** (a stopped scheduler, a stopped server, a skipped day) is noticed by the monitor itself and emailed/messaged by it. Configure the monitor's period to about 26 hours and its grace to a few hours. |

## 10. Operating it

```
php artisan backup:preflight         # the go-live checklist (see §11); changes nothing but a canary object
php artisan backup:status
php artisan scheduler:status
php artisan backup:files --dry-run   # what the next run would do, and whether the deletion guard would trip
php artisan backup:files --accept-deletions    # only after investigating a deletion-guard warning
php artisan backup:verify --backup   # is every file the database references in the backup? (needs no key)
php artisan backup:verify-database   # integrity + signature of the newest dump (needs no private key)
php artisan attachments:purge-trash  # on the WEB service, weekly, while scheduler-core does not exist (section 6)
```

## 11. Going live, backup-only: the exact order (each step needs your explicit approval; nothing has been done)

The goal: the backup system runs on its own scheduler service while the customer-facing jobs (reminders, trial/subscription expiry, notification cleanup, recycle-bin purge) stay off. **Do not create or start `scheduler-core` in this rollout.**

Because the new code is safe without the new tables (deletes fall back to the old behavior, the Scheduler page explains, the purge reports "nothing to purge"), there is no race, but the sequence below removes even that.

1. **Review and stage only the backup-related changes.** The working tree also holds changes that are not part of this work (documents, and everything under `mobile/`). Stage by explicit path, in the commits proposed in the release plan, and check `git diff --cached --stat` shows no `mobile/` path and nothing outside the backup paths before committing. Run the local tests (`php artisan test`, `vendor/bin/pint --test`).
2. **Verify migration and deployment prerequisites** (read-only checks; nothing changes yet):
   - The three migrations only *create* tables (`backup_runs`, `deleted_attachments`, `scheduled_task_runs`). `php artisan migrate:status` in production must show exactly those three as pending.
   - The web service has a **Pre-Deploy Command** `php artisan migrate --force` (it runs in the new container *before* traffic moves). If it does not, run the migration once as a separate step *before* step 3. Decide deliberately whether the hook also runs `db:seed --force`: it re-applies the plan limits from `SubscriptionPlanSeeder` on every deploy.
   - `CACHE_STORE=database` (or `redis`) on the web service and `CORE_SCHEDULER_ENABLED=false` on the web service.
   - **The Docker image builds and carries the PostgreSQL 18 client.** On a machine with Docker, or in a non-production environment: `docker build -t deendoon-check .`, then `docker run --rm deendoon-check pg_dump --version` and `docker run --rm deendoon-check pg_restore --version` (both must print `PostgreSQL) 18.x`), and `docker run --rm deendoon-check php artisan list backup`. The Dockerfile fails the build if the client is not version 18. (The development machine used for this work has no Docker, so this build has not been run yet.)
3. **Deploy the web application.** Verify: the app starts; deleting an attachment works; Web Panel → System → Scheduler opens and shows **"Backup-only mode"** (its heartbeat banner is red until step 6, which is expected).
4. **Configure the private backup bucket and tokens (Cloudflare, same account).** A private bucket (suggested `deendoon-files-backup`, public access off), a token **Object Read & Write scoped to that bucket only**, and a second token **Object Read only** on the primary bucket. Optional extra layer: a 30-day bucket lock on the backup bucket.
5. **Generate and safely store the two offline recovery keys.** On a trusted machine: `php artisan backup:keygen --primary-secret-file=… --secondary-secret-file=…`. Store the two private files in **two different** secure places and delete the local copies; keep the signing public key with them. No private recovery key is ever put in a Railway variable.
6. **Create `scheduler-backup` with `SCHEDULER_ROLE=backup`.** Same repository and image; start command `php artisan schedule:work`; restart policy **Always**; no public domain; one replica. Variables: `SCHEDULER_ROLE=backup`, `CORE_SCHEDULER_ENABLED=false`, `CACHE_STORE`, `DB_*`, `APP_KEY`, the `BACKUP_*` set (including the two public keys, the signing secret and the read-only source token), **no `AWS_*` write credentials**. Verify: the Web Panel shows "Backup scheduler is running"; `php artisan scheduler:status` exits 0; `php artisan schedule:list` on that service lists **only** backup jobs.
7. **Keep `BACKUP_ENABLED=false` initially.** Nothing backup-related is scheduled while it is false (even though the service is running and stamping its heartbeat). Provide the throw-away PostgreSQL 18 scratch database (`BACKUP_SCRATCH_DB_*`).
8. **Run `php artisan backup:preflight`** on `scheduler-backup`. It must end "All required checks passed" (it also confirms the customer-facing jobs are off and the backup scheduler is alive). Fix and re-run until it does; do not continue on a failure.
9. **Run the initial file and database backups manually:** `php artisan backup:files --dry-run`, then `backup:files`, `backup:database`, then `backup:status`.
10. **Perform an offline-key restore rehearsal** (section 12), from a trusted machine, with each recovery key in turn: restore one file and one business into the isolated disk, `backup:verify`, `backup:verify-database --deep`, `backup:restore-database`. Record the date and result.
11. **Enable `BACKUP_ENABLED=true`** on `scheduler-backup` **only after steps 8 to 10 all passed**. Add the heartbeat URLs (section 9).
12. **Monitor backup status and heartbeat:** the next morning check the Web Panel (Backups table, heartbeat), `backup:status` and the external monitor; daily for the first week; repeat the rehearsal quarterly.

**Operating rule while `scheduler-core` does not exist:** run `php artisan attachments:purge-trash` on the **web** service at least weekly (section 6). This is the only duty the missing scheduler leaves behind.

**Separate owner approval before `scheduler-core`:** see section 8. Creating it, or setting `CORE_SCHEDULER_ENABLED=true`, is outside this rollout.

### Stopping and rolling back

- **Preflight (or the first manual run) fails:** do not enable backups. Nothing runs while `BACKUP_ENABLED=false`. Fix the cause and re-run; `backup:preflight --skip-write` avoids even its canary object. To stop entirely, scale `scheduler-backup` to zero or remove it.
- **Backups misbehave after step 11:** set `BACKUP_ENABLED=false` and restart the service, or stop it. Existing backup objects stay; they are only ever removed by retention (`backup:prune`) or by you.
- **Anything customer-facing ever runs unexpectedly (reminders, expiry):** stop the offending scheduler service immediately (that halts all future ticks), then follow the pre-production review's rollback notes. In this rollout it cannot happen unless `CORE_SCHEDULER_ENABLED` was set to `true` somewhere.
- **A web deploy problem:** redeploy the previous commit. The three tables are additive and harmless to leave in place. Do **not** run `migrate:rollback` after the recycle bin has been used: dropping `deleted_attachments` would remove the index of recoverable attachments and leave their `trash/` objects orphaned.

## 12. Restore runbooks (offline: the operator supplies a private recovery key)

Restores are run from **your trusted machine** (never the production server) with a checkout of the application, read access to the backup bucket, and **one** recovery private key: `--secret-key-file=PATH` or a hidden prompt (never an environment variable, never a command-line value). The signing public key comes from `BACKUP_SIGNING_PUBLIC_KEY` or `--signing-public-key=…`; without it nothing is decrypted (`--skip-signature-check` is an emergency-only escape that still authenticates the content but not who wrote it).

Every restore defaults to an **isolated test location** (`restore_test`) and **never overwrites**. The backup bucket can never be a target. A production target needs `--production --yes`, and:
- the **business id is validated** (a 26-character ULID, checked before any key is asked for); an empty or malformed id restores nothing;
- a production restore requires the **business to exist** in the database, and each file to be **referenced by a database row of that same business** (`--allow-unreferenced` only if the row is being restored separately); a file whose row belongs to another business is refused;
- **overwriting a live production file** additionally needs `--overwrite --confirm-overwrite=<the exact key>` (or the exact business id for a business restore), and the live object is first **set aside** in the restore-test location so the overwrite is reversible.

**A. Someone deleted an attachment**
1. `attachments:list-deleted --tenant=<ID>` then `attachments:restore-deleted <RECYCLE_ID>`. Done (record and file are back).
2. If it is not there: `backup:restore-file documents/<TENANT>/<folder>/<file> --secret-key-file=…`, check the result in the restore disk, then repeat with `--production --yes --allow-unreferenced` only if the database row is restored separately (D).

**B. All files of one business**
`backup:restore-business <TENANT_ID> --secret-key-file=…` (add `--include-deleted` for files deleted in the last 30 days, `--as-of="2026-12-01 12:00"` for an earlier version), then `backup:verify --disk=restore_test --tenant=<TENANT_ID>` must say "agree"; repeat with `--production --yes` only when satisfied.

**C. Do the database and files agree?** `backup:verify` (live bucket), `backup:verify --backup` (backup; needs no key), `backup:verify --disk=restore_test` (a restore). Reports *missing* files, *wrong size* and *unreferenced* objects (never deleted automatically).

**D. Database**
1. Rehearse: `backup:restore-database --secret-key-file=…` restores the newest dump into the **scratch** database (must be PostgreSQL 18 or newer) and compares every table's row count with the manifest.
2. Real recovery or a single record: download the `.dump.enc` from the backup bucket, `php artisan backup:decrypt file.dump.enc --secret-key-file=KEY` on your machine, then `pg_restore --no-owner --dbname=<scratch> file.dump`; copy the rows you need (`pg_restore -t <table>` restores one table).
3. A single downloaded customer file: `backup:decrypt <object> --context=<its original key> --secret-key-file=KEY`.

**Rehearsal checklist (quarterly):** `backup:status` healthy, restore one file and one business into `restore_test` and `backup:verify`, `backup:verify-database --deep`, `backup:restore-database`, then record the date and result.

## 13. What happens when database and files disagree

| Situation | Behaviour |
|---|---|
| Row exists, object missing | The app lists the record; download returns 404 "File not found"; the file still counts toward the quota. `backup:verify` lists it; restore with `backup:restore-file`. Today there are 5 such historical rows (their files were never backed up and are lost). |
| Object exists, row missing (orphan) | Invisible to the app and not counted. `backup:verify` lists it; never deleted automatically. A production restore refuses it unless `--allow-unreferenced`. |
| Attachment deleted by mistake | Recoverable for 30 days (§6), from the backup for 30 days after detection (§4). |

## 14. Estimated cost (assumptions stated; prices not re-checked against live pages during this task)

R2 Standard storage ≈ **$0.015 per GB-month**; Class A (writes/lists) ≈ $4.50 per million; Class B (reads) ≈ $0.36 per million; egress free; the free tier (10 GB-month, 1 M Class A, 10 M Class B) assumed to apply once per Cloudflare account. Encryption adds about 310 bytes per object, negligible. Railway: each small always-on scheduler service (~0.1–0.2 GB RAM, near-zero CPU) is **assumed** to cost roughly **$1–2/month** (about $10 per GB-month of RAM); two services therefore ≈ **$2–4/month**. Confirm in the Railway dashboard.

| Scenario | Files | Backup bucket (mirror + 30 days of changes + 30 DB dumps) | Approx. cost |
|---|---|---|---|
| Today | < 0.01 GB | < 0.05 GB | **$0** storage (free tier) + ~$2–4 for two schedulers |
| Growing | 5 GB | ~6 GB | **$0** storage + ~$2–4 |
| Large | 100 GB (+5 % churn) | ~108 GB | **≈ $1.60** storage + ~$2–4 (operations well under $0.10) |

Optional external monitor: Healthchecks.io has a free tier that covers two checks.

## 15. Limitations and open risks

- **Not live yet.** Everything above needs the steps in §11. Until then there is still no backup in production.
- **Losing both recovery private keys makes existing backups permanently unreadable.** Custody of the two keys (§3) is now the single most important operational duty.
- **The backup token can delete inside the backup bucket** (R2 has no write-only token). It can no longer *read* or *forge* anything, but an attacker with it could delete backups; the optional 30-day bucket lock closes that gap.
- **Same Cloudflare account.** A compromise or billing suspension of the account affects both buckets. A periodic encrypted export to media you control remains the only copy outside it.
- **Recovery window starts at detection.** A file created and deleted between two daily backups was never backed up (the recycle bin still covers attachments), and a file replaced twice between runs keeps only the later version.
- **Daily snapshots:** up to 24 hours of database changes can be lost; there is no point-in-time recovery. Restoring a database **into production** is a manual procedure by design.
- **Scale.** Listing is full-bucket each day (fine to tens of thousands of objects; revisit for millions).
- **The signing key sits on the backup scheduler.** Its compromise lets an attacker sign forged backups (it still cannot read anything). Keep it off every other service and rotate it if exposed.
- **Restoring a file to production** re-counts it toward the storage quota, and a restored attachment whose row was deleted more than 30 days ago needs its row from a database dump.
- **Backup-only mode leaves the recycle-bin purge unscheduled** (section 6): deleted attachments stay recoverable past 30 days until `attachments:purge-trash` is run by hand. The customer-facing jobs stay off until a separate owner approval (section 8).
- The Web Panel's "Database Backup" page still says there is no off-site copy; update its wording once the scheduled backup is live.

### Sources
- R2 S3 API compatibility: https://developers.cloudflare.com/r2/api/s3/api/
- R2 API tokens: https://developers.cloudflare.com/r2/api/tokens/
- R2 bucket locks: https://developers.cloudflare.com/r2/buckets/bucket-locks/
- R2 object lifecycles: https://developers.cloudflare.com/r2/buckets/object-lifecycles/
