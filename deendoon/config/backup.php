<?php

/*
|--------------------------------------------------------------------------
| Backup & recovery
|--------------------------------------------------------------------------
|
| Everything here is configuration for the commands in app/Console/Commands/
| Backup* and the services in app/Services/Backup. See docs/Backup_and_Restore.md
| for the design, the required environment variables and the restore runbook.
|
| Nothing in this file is a secret: credentials come from the BACKUP_* env
| variables read by the disks in config/filesystems.php, and the only key
| that ever lives on a server is the PUBLIC encryption key.
*/

return [

    /*
    | Master switch for the SCHEDULED backup jobs (files, database, retention).
    | Leave false until the backup bucket, credentials and encryption key are
    | configured on the scheduler service; then set BACKUP_ENABLED=true.
    | The commands themselves can always be run by hand.
    */
    'enabled' => (bool) env('BACKUP_ENABLED', false),

    /*
    | Disk that holds backup copies (config/filesystems.php: 'backup_r2' by
    | default). It must be a DIFFERENT bucket with DIFFERENT credentials from
    | the primary files disk; BackupStorage refuses to run otherwise.
    */
    'disk' => env('BACKUP_DISK', 'backup_r2'),

    /*
    | Disk the file backup READS from. Unset = the application's own files
    | disk (AppFiles). Set to 'backup_source_r2' to use a read-only token.
    */
    'source_disk' => env('BACKUP_SOURCE_DISK'),

    /*
    | Isolated disk used by the restore-test commands (never production).
    */
    'restore_test_disk' => env('BACKUP_RESTORE_TEST_DISK', 'restore_test'),

    /*
    | Top-level key prefixes of the primary bucket that are backed up.
    | `trash/` (the application's own 30-day recycle bin) is deliberately
    | not part of it.
    */
    'prefixes' => ['documents', 'branding'],

    /*
    | How long superseded / deleted copies, and daily database dumps, are
    | kept. Live files are mirrored for as long as they exist.
    */
    'retention_days' => (int) env('BACKUP_RETENTION_DAYS', 30),

    /*
    | Never let retention remove the newest N database dumps, so a stretch of
    | failed backups can not age the last good ones out of existence.
    */
    'keep_min_database_backups' => (int) env('BACKUP_KEEP_MIN_DATABASE_BACKUPS', 3),

    /*
    | EVERYTHING written to the backup bucket (customer files, manifests,
    | database dumps) is encrypted client-side to these two OFFLINE recovery
    | public keys (base64) and signed. Generate them with `php artisan
    | backup:keygen` on a trusted machine. Only the PUBLIC halves are ever
    | configured: the private recovery keys live offline and are needed solely
    | to restore; no server, environment variable or storage ever holds one.
    |
    | Two recipients are required (losing one key must not lose the backups);
    | BACKUP_ALLOW_SINGLE_RECIPIENT=true accepts a single key deliberately.
    */
    'encryption_public_key' => env('BACKUP_ENCRYPTION_PUBLIC_KEY'),
    'encryption_public_key_secondary' => env('BACKUP_ENCRYPTION_PUBLIC_KEY_SECONDARY'),
    'allow_single_recipient' => (bool) env('BACKUP_ALLOW_SINGLE_RECIPIENT', false),

    /*
    | Signing: the server signs every backup object so a forged, swapped or
    | truncated object is detected at restore. The SECRET signing key must be
    | configured on the backup scheduler service (it is a signing key, not a
    | recovery key: it cannot decrypt anything). The PUBLIC key verifies; a
    | comma-separated list is accepted so objects signed before a signing-key
    | rotation still verify.
    */
    'signing_secret_key' => env('BACKUP_SIGNING_SECRET_KEY'),
    'signing_public_key' => env('BACKUP_SIGNING_PUBLIC_KEY'),

    /*
    | Which jobs THIS scheduler process runs (bootstrap/app.php):
    |   all    - everything (default; one scheduler service)
    |   core   - reminders, expiry, notification and recycle-bin jobs, no backups
    |   backup - only the backup jobs
    | Running `core` and `backup` as two services keeps the backup credentials
    | and the primary-bucket write credentials in different processes.
    */
    'scheduler_role' => env('SCHEDULER_ROLE', 'all'),

    /*
    | Backup-only rollout lock. Set CORE_SCHEDULER_ENABLED=false on EVERY service
    | (web and the backup scheduler) while the customer-facing jobs (reminders,
    | trial/subscription expiry, notification cleanup, recycle-bin purge) have not
    | been approved: they are then registered in no process whatever
    | SCHEDULER_ROLE says, and scheduler:status / the Web Panel expect the BACKUP
    | scheduler's heartbeat instead of the main one. Default true = unchanged.
    */
    'core_scheduler_enabled' => (bool) env('CORE_SCHEDULER_ENABLED', true),

    /*
    | The hourly catch-up (`backup:files --if-overdue`) runs a backup if none
    | has succeeded within this many hours, e.g. because the scheduler was
    | restarting at the daily time.
    */
    'catchup_after_hours' => (int) env('BACKUP_CATCHUP_AFTER_HOURS', 25),

    /*
    | Optional external heartbeat (e.g. a Healthchecks.io check URL per job).
    | A success pings the URL, a failure or a guard warning pings `{url}/fail`,
    | and a job that silently stops is noticed by the monitor itself. The URL
    | is a secret: it is never logged.
    */
    'heartbeat' => [
        'files' => env('BACKUP_HEARTBEAT_URL_FILES'),
        'database' => env('BACKUP_HEARTBEAT_URL_DATABASE'),
    ],

    'pg_dump_binary' => env('PG_DUMP_BINARY', 'pg_dump'),
    'pg_restore_binary' => env('PG_RESTORE_BINARY', 'pg_restore'),
    'dump_timeout_seconds' => (int) env('BACKUP_DUMP_TIMEOUT', 900),

    /*
    | Where dumps are staged while being encrypted/uploaded. Always cleaned up.
    */
    'temp_dir' => env('BACKUP_TEMP_DIR', storage_path('app/backup-tmp')),

    /*
    | Connection used to rehearse a database restore (config/database.php).
    */
    'scratch_connection' => 'backup_scratch',

    /*
    | Deleted-attachment recovery (the application-level recycle bin).
    */
    'trash' => [
        'prefix' => 'trash',
        'retention_days' => (int) env('ATTACHMENT_TRASH_RETENTION_DAYS', 30),
    ],

    /*
    | Daily times (app timezone) the scheduler runs the jobs at.
    */
    'schedule' => [
        'files' => env('BACKUP_SCHEDULE_FILES', '03:00'),
        'database' => env('BACKUP_SCHEDULE_DATABASE', '03:30'),
        'prune' => env('BACKUP_SCHEDULE_PRUNE', '04:00'),
        'trash' => env('BACKUP_SCHEDULE_TRASH', '04:30'),
    ],

    /*
    | A backup is "stale" (backup:status exits non-zero) after this many hours.
    */
    'stale_after_hours' => (int) env('BACKUP_STALE_AFTER_HOURS', 36),
];
