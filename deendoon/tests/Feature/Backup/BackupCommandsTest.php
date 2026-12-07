<?php

namespace Tests\Feature\Backup;

use App\Models\BackupRun;
use App\Models\Customer;
use App\Models\CustomerAttachment;
use App\Models\DeletedAttachment;
use App\Models\Tenant;
use App\Services\AttachmentTrashService;
use App\Services\Backup\BackupEncryption;
use App\Services\Backup\EncryptedDatabaseBackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\UsesBackupDisks;
use Tests\TestCase;

/**
 * The operator commands end to end: exit codes (so the scheduler and health
 * checks can rely on them), output, and the safety defaults. The offline
 * recovery key is supplied the way an operator would: from a key file.
 */
class BackupCommandsTest extends TestCase
{
    use RefreshDatabase, UsesBackupDisks;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBackupDisks();
    }

    protected function tearDown(): void
    {
        $this->tearDownBackupDisks();
        parent::tearDown();
    }

    private function attachment(Tenant $tenant, string $name, string $contents): CustomerAttachment
    {
        $customer = Customer::factory()->for($tenant, 'tenant')->create();
        $path = "documents/{$tenant->id}/customer_attachments/{$name}";
        $attachment = new CustomerAttachment([
            'customer_id' => $customer->id, 'file_path' => $path, 'original_filename' => $name,
            'mime_type' => 'text/plain', 'file_size' => strlen($contents),
        ]);
        $attachment->tenant_id = $tenant->id;
        $attachment->save();
        $this->putPrimary($path, $contents, 1_700_000_000);

        return $attachment;
    }

    /** An offline key file on the "operator's machine" (a directory outside every disk). */
    private function keyFile(string $which = 'primary'): string
    {
        File::ensureDirectoryExists($this->backupTestRoot.'/operator');
        $file = $this->backupTestRoot.'/operator/'.$which.'.key';
        file_put_contents($file, ($which === 'secondary' ? $this->secondaryKeys : $this->primaryKeys)['secret']);

        return $file;
    }

    // --- backup:files / prune ---

    public function test_backup_files_succeeds_and_reports_what_it_did(): void
    {
        $this->attachment(Tenant::factory()->create(), 'a.txt', 'a');

        $this->artisan('backup:files')->expectsOutputToContain('File backup OK: 1 copied')->assertExitCode(0);
    }

    public function test_backup_files_fails_with_a_non_zero_exit_code_when_the_backup_is_not_set_up(): void
    {
        config(['backup.disk' => 't_primary']);

        $this->artisan('backup:files')->expectsOutputToContain('File backup FAILED')->assertExitCode(1);
        $this->assertDatabaseHas('backup_runs', ['type' => 'files', 'status' => 'failed']);
    }

    public function test_backup_files_dry_run_writes_nothing(): void
    {
        $this->attachment(Tenant::factory()->create(), 'a.txt', 'a');

        $this->artisan('backup:files', ['--dry-run' => true])->expectsOutputToContain('Would copy: 1')->assertExitCode(0);

        $this->assertSame([], $this->backupDisk()->allFiles());
        $this->assertDatabaseCount('backup_runs', 0);
    }

    public function test_backup_prune_runs_and_reports(): void
    {
        $this->artisan('backup:prune')->expectsOutputToContain('Retention applied')->assertExitCode(0);
    }

    // --- the mass-deletion guard from the command line ---

    private function backUpSixAndLoseThem(): void
    {
        $tenant = Tenant::factory()->create();
        for ($i = 1; $i <= 6; $i++) {
            $this->attachment($tenant, "f{$i}.txt", "file {$i}");
        }
        $this->artisan('backup:files')->assertExitCode(0);
        $this->primary()->deleteDirectory('documents');
        $this->putPrimary("documents/{$tenant->id}/customer_attachments/new.txt", 'a new file', 1_700_000_999);
    }

    public function test_when_the_guard_trips_the_command_still_backs_up_new_files_warns_and_exits_non_zero(): void
    {
        $this->backUpSixAndLoseThem();

        $this->artisan('backup:files')
            ->expectsOutputToContain('File backup OK: 1 copied')
            ->expectsOutputToContain('DELETION GUARD')
            ->assertExitCode(1);

        $this->assertDatabaseCount('backup_runs', 2);
        $this->assertSame([], $this->backupDisk()->allFiles('tombstones'));
    }

    public function test_the_dry_run_warns_about_a_tripping_guard_and_accepting_deletions_clears_it(): void
    {
        $this->backUpSixAndLoseThem();

        $this->artisan('backup:files', ['--dry-run' => true])->expectsOutputToContain('DELETION GUARD')->assertExitCode(0);
        $this->artisan('backup:files', ['--accept-deletions' => true])->expectsOutputToContain('6 marked deleted')->assertExitCode(0);
        $this->artisan('backup:files')->assertExitCode(0);
    }

    public function test_a_tripped_guard_is_exposed_by_backup_status_until_accepted(): void
    {
        $this->backUpSixAndLoseThem();
        BackupRun::begin('database')->succeed();
        $this->artisan('backup:files');

        $this->artisan('backup:status')->expectsOutputToContain('WARNING')->assertExitCode(1);

        $this->artisan('backup:files', ['--accept-deletions' => true])->assertExitCode(0);
        $this->artisan('backup:status')->expectsOutputToContain('Backups are healthy')->assertExitCode(0);
    }

    // --- the hourly catch-up ---

    public function test_the_catch_up_does_nothing_when_a_backup_succeeded_recently(): void
    {
        BackupRun::begin('files')->succeed();
        BackupRun::begin('database')->succeed();

        $this->artisan('backup:files', ['--if-overdue' => true])->expectsOutputToContain('nothing to catch up')->assertExitCode(0);
        $this->artisan('backup:database', ['--if-overdue' => true])->expectsOutputToContain('nothing to catch up')->assertExitCode(0);

        $this->assertDatabaseCount('backup_runs', 2);
    }

    public function test_the_catch_up_runs_a_missed_backup(): void
    {
        $this->attachment(Tenant::factory()->create(), 'a.txt', 'a');
        $old = BackupRun::begin('files');
        $old->succeed();
        $old->forceFill(['started_at' => now()->subHours(30)])->save();

        $this->artisan('backup:files', ['--if-overdue' => true])->expectsOutputToContain('File backup OK: 1 copied')->assertExitCode(0);
    }

    public function test_the_catch_up_does_not_start_a_second_run_while_one_is_in_progress(): void
    {
        BackupRun::begin('files'); // still running

        $this->artisan('backup:files', ['--if-overdue' => true])->expectsOutputToContain('nothing to catch up')->assertExitCode(0);

        $this->assertDatabaseCount('backup_runs', 1);
    }

    public function test_the_catch_up_retries_after_a_failed_run_but_not_after_a_recent_success(): void
    {
        config(['backup.disk' => 't_primary']);
        $failed = BackupRun::begin('files');
        $failed->fail('earlier failure');

        $this->artisan('backup:files', ['--if-overdue' => true])->expectsOutputToContain('File backup FAILED')->assertExitCode(1);
    }

    // --- alerts: logs and the external heartbeat ---

    public function test_a_successful_backup_pings_the_heartbeat_url_and_a_failure_pings_fail(): void
    {
        config(['backup.heartbeat.files' => 'https://hc.example/ping/secret-slug']);
        Http::fake();
        $this->attachment(Tenant::factory()->create(), 'a.txt', 'a');

        $this->artisan('backup:files')->assertExitCode(0);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://hc.example/ping/secret-slug');

        config(['backup.disk' => 't_primary']);
        Http::fake();
        $this->artisan('backup:files')->assertExitCode(1);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://hc.example/ping/secret-slug/fail');
    }

    public function test_a_guard_warning_pings_fail_so_a_person_looks_at_it(): void
    {
        config(['backup.heartbeat.files' => 'https://hc.example/ping/secret-slug']);
        $this->backUpSixAndLoseThem();
        Http::fake();

        $this->artisan('backup:files')->assertExitCode(1);

        Http::assertSent(fn (Request $request) => $request->url() === 'https://hc.example/ping/secret-slug/fail');
    }

    public function test_an_unreachable_heartbeat_never_breaks_the_backup_and_its_url_is_never_logged(): void
    {
        config(['backup.heartbeat.files' => 'https://hc.example/ping/secret-slug']);
        Http::fake(fn () => throw new \RuntimeException('connection refused to https://hc.example/ping/secret-slug'));
        Log::spy();
        $this->attachment(Tenant::factory()->create(), 'a.txt', 'a');

        $this->artisan('backup:files')->assertExitCode(0);

        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context = []) {
            return str_contains($message, 'heartbeat') && ! str_contains(json_encode($context), 'secret-slug');
        })->once();
    }

    public function test_no_heartbeat_is_sent_when_none_is_configured(): void
    {
        Http::fake();
        $this->attachment(Tenant::factory()->create(), 'a.txt', 'a');

        $this->artisan('backup:files')->assertExitCode(0);

        Http::assertNothingSent();
    }

    // --- backup:database ---

    private function bindFakePostgres(): void
    {
        $this->app->bind(EncryptedDatabaseBackupService::class, fn () => new class extends EncryptedDatabaseBackupService
        {
            protected function primaryConnection(): array
            {
                return ['driver' => 'pgsql', 'host' => 'h', 'port' => '5432', 'database' => 'd', 'username' => 'u', 'password' => 'p'];
            }
        });
        Process::fake(function (PendingProcess $process) {
            if (in_array('--version', (array) $process->command, true)) {
                return Process::result(output: 'pg_dump (PostgreSQL) 18.7
');
            }

            foreach ((array) $process->command as $argument) {
                if (str_starts_with((string) $argument, '--file=')) {
                    file_put_contents(substr($argument, 7), 'PGDMP-test');
                }
            }

            return Process::result();
        });
    }

    public function test_backup_database_reports_success_with_a_working_dump(): void
    {
        $this->bindFakePostgres();

        $this->artisan('backup:database')->expectsOutputToContain('Database backup OK')->assertExitCode(0);
    }

    public function test_backup_database_without_keys_exits_non_zero_and_never_writes_a_backup(): void
    {
        config(['backup.encryption_public_key' => null, 'backup.encryption_public_key_secondary' => null]);

        $this->artisan('backup:database')->expectsOutputToContain('Database backup FAILED')->assertExitCode(1);
        $this->assertSame([], $this->backupDisk()->allFiles());
    }

    public function test_verify_database_checks_integrity_and_signature_without_a_key_and_decryption_with_one(): void
    {
        $this->bindFakePostgres();
        $this->artisan('backup:database')->assertExitCode(0);

        $this->artisan('backup:verify-database')
            ->expectsOutputToContain('Signature verifies: yes')
            ->expectsOutputToContain('The backup is intact')
            ->assertExitCode(0);

        $this->artisan('backup:verify-database', ['--deep' => true, '--secret-key-file' => $this->keyFile('secondary')])
            ->expectsOutputToContain('Decrypts with the recovery key: yes')
            ->assertExitCode(0);
    }

    public function test_verify_database_fails_for_a_damaged_backup(): void
    {
        $this->bindFakePostgres();
        $this->artisan('backup:database')->assertExitCode(0);
        $stored = collect($this->backupDisk()->allFiles('db'))->first(fn ($p) => str_ends_with($p, '.dump.enc'));
        $this->backupDisk()->put($stored, substr((string) $this->backupDisk()->get($stored), 0, 150));

        $this->artisan('backup:verify-database')->expectsOutputToContain('DAMAGED')->assertExitCode(1);
    }

    // --- backup:status (health check) ---

    public function test_status_fails_when_the_critical_backups_have_never_run(): void
    {
        $this->artisan('backup:status')->expectsOutputToContain('NEVER RAN')->assertExitCode(1);
    }

    public function test_status_passes_when_files_and_database_backups_are_fresh(): void
    {
        foreach (['files', 'database'] as $type) {
            BackupRun::begin($type)->succeed();
        }

        $this->artisan('backup:status')->expectsOutputToContain('Backups are healthy')->assertExitCode(0);
    }

    public function test_status_fails_when_the_latest_backup_failed(): void
    {
        BackupRun::begin('files')->succeed();
        BackupRun::begin('database')->succeed();
        BackupRun::begin('files')->fail('boom');

        $this->artisan('backup:status')->expectsOutputToContain('FAILED')->assertExitCode(1);
    }

    public function test_status_fails_when_the_last_success_is_stale(): void
    {
        $old = BackupRun::begin('files');
        $old->succeed();
        $old->forceFill(['started_at' => now()->subHours(48)])->save();
        BackupRun::begin('database')->succeed();

        $this->artisan('backup:status')->expectsOutputToContain('STALE')->assertExitCode(1);
    }

    public function test_status_explains_when_the_migration_has_not_been_run_yet(): void
    {
        Schema::drop('backup_runs');

        $this->artisan('backup:status')->expectsOutputToContain('migrate --force')->assertExitCode(1);
    }

    // --- restore commands (need the offline key) ---

    public function test_restore_file_defaults_to_the_isolated_disk_and_leaves_production_alone(): void
    {
        $attachment = $this->attachment(Tenant::factory()->create(), 'a.txt', 'precious');
        $this->artisan('backup:files')->assertExitCode(0);
        $this->primary()->delete($attachment->file_path);

        $this->artisan('backup:restore-file', ['key' => $attachment->file_path, '--secret-key-file' => $this->keyFile()])
            ->expectsOutputToContain('RESTORED')->assertExitCode(0);

        $this->assertSame('precious', $this->restoreDisk()->get($attachment->file_path));
        $this->assertFalse($this->primary()->exists($attachment->file_path), 'production untouched by a default restore');
    }

    public function test_restore_works_with_the_secondary_key_and_an_explicit_signing_public_key(): void
    {
        $attachment = $this->attachment(Tenant::factory()->create(), 'a.txt', 'precious');
        $this->artisan('backup:files')->assertExitCode(0);
        // The operator's machine has no server configuration: only their key file and the public signing key.
        config(['backup.signing_secret_key' => null, 'backup.signing_public_key' => null]);

        $this->artisan('backup:restore-file', ['key' => $attachment->file_path, '--secret-key-file' => $this->keyFile('secondary'), '--signing-public-key' => $this->signingKeys['public']])
            ->expectsOutputToContain('RESTORED')->assertExitCode(0);
    }

    public function test_restore_without_any_signing_public_key_is_refused_before_asking_for_the_secret(): void
    {
        $attachment = $this->attachment(Tenant::factory()->create(), 'a.txt', 'precious');
        $this->artisan('backup:files')->assertExitCode(0);
        config(['backup.signing_secret_key' => null, 'backup.signing_public_key' => null]);

        // No --secret-key-file: if it prompted for the secret, this test would fail on the unexpected question.
        $this->artisan('backup:restore-file', ['key' => $attachment->file_path])
            ->expectsOutputToContain('signing PUBLIC key is needed')->assertExitCode(1);
    }

    public function test_restore_with_a_signing_key_that_did_not_sign_the_backup_is_refused(): void
    {
        $attachment = $this->attachment(Tenant::factory()->create(), 'a.txt', 'precious');
        $this->artisan('backup:files')->assertExitCode(0);
        $other = BackupEncryption::generateSigningKeyPair();

        $this->artisan('backup:restore-file', ['key' => $attachment->file_path, '--secret-key-file' => $this->keyFile(), '--signing-public-key' => $other['public']])
            ->expectsOutputToContain('signature of this backup does not verify')->assertExitCode(1);
        $this->assertFalse($this->restoreDisk()->exists($attachment->file_path));
    }

    public function test_a_production_restore_requires_an_explicit_confirmation(): void
    {
        $attachment = $this->attachment(Tenant::factory()->create(), 'a.txt', 'precious');
        $this->artisan('backup:files')->assertExitCode(0);
        $this->primary()->delete($attachment->file_path);

        $this->artisan('backup:restore-file', ['key' => $attachment->file_path, '--production' => true, '--secret-key-file' => $this->keyFile()])
            ->expectsOutputToContain('needs --yes')->assertExitCode(1);
        $this->assertFalse($this->primary()->exists($attachment->file_path));

        $this->artisan('backup:restore-file', ['key' => $attachment->file_path, '--production' => true, '--yes' => true, '--secret-key-file' => $this->keyFile()])->assertExitCode(0);
        $this->assertSame('precious', $this->primary()->get($attachment->file_path));
    }

    public function test_production_yes_overwrite_alone_is_not_enough_to_replace_a_live_file(): void
    {
        $attachment = $this->attachment(Tenant::factory()->create(), 'a.txt', 'precious');
        $this->artisan('backup:files')->assertExitCode(0);
        $this->primary()->put($attachment->file_path, 'live and different');
        $base = ['key' => $attachment->file_path, '--production' => true, '--yes' => true, '--overwrite' => true, '--secret-key-file' => $this->keyFile()];

        $this->artisan('backup:restore-file', $base)->expectsOutputToContain('explicit confirmation')->assertExitCode(1);
        $this->artisan('backup:restore-file', $base + ['--confirm-overwrite' => 'something else'])->assertExitCode(1);
        $this->assertSame('live and different', $this->primary()->get($attachment->file_path));

        $this->artisan('backup:restore-file', $base + ['--confirm-overwrite' => $attachment->file_path])->assertExitCode(0);
        $this->assertSame('precious', $this->primary()->get($attachment->file_path));
    }

    public function test_pointing_a_default_restore_at_production_by_name_is_refused(): void
    {
        $attachment = $this->attachment(Tenant::factory()->create(), 'a.txt', 'x');
        $this->artisan('backup:files')->assertExitCode(0);

        $this->artisan('backup:restore-file', ['key' => $attachment->file_path, '--to' => 't_primary', '--secret-key-file' => $this->keyFile()])
            ->expectsOutputToContain('PRODUCTION files location')->assertExitCode(1);
    }

    public function test_restoring_an_unknown_key_exits_non_zero(): void
    {
        $this->artisan('backup:restore-file', ['key' => 'documents/01ARZ3NDEKTSV4RRFFQ69G5FAV/x.pdf', '--secret-key-file' => $this->keyFile()])
            ->expectsOutputToContain('NOT_FOUND')->assertExitCode(1);
    }

    public function test_restore_business_restores_all_of_its_files_for_verification(): void
    {
        $tenant = Tenant::factory()->create();
        $this->attachment($tenant, 'a.txt', 'a');
        $this->attachment($tenant, 'b.txt', 'b');
        $this->artisan('backup:files')->assertExitCode(0);

        $this->artisan('backup:restore-business', ['tenant' => $tenant->id, '--secret-key-file' => $this->keyFile()])
            ->expectsOutputToContain('2 restored')->assertExitCode(0);
        $this->artisan('backup:verify', ['--disk' => 't_restore', '--tenant' => $tenant->id])
            ->expectsOutputToContain('Database references and files agree')->assertExitCode(0);
    }

    public function test_restore_business_rejects_a_malformed_business_id_before_asking_for_any_key(): void
    {
        // No --secret-key-file: it must fail on the id first, never prompting.
        $this->artisan('backup:restore-business', ['tenant' => 'not-a-ulid'])
            ->expectsOutputToContain('not a valid business id')->assertExitCode(1);
        $this->artisan('backup:restore-business', ['tenant' => '*'])
            ->expectsOutputToContain('not a valid business id')->assertExitCode(1);
    }

    public function test_a_production_business_restore_for_a_business_that_does_not_exist_is_refused(): void
    {
        $this->artisan('backup:restore-business', ['tenant' => '01ARZ3NDEKTSV4RRFFQ69G5FAV', '--production' => true, '--yes' => true, '--secret-key-file' => $this->keyFile()])
            ->expectsOutputToContain('No business')->assertExitCode(1);
    }

    public function test_verify_fails_when_a_referenced_file_is_missing(): void
    {
        $tenant = Tenant::factory()->create();
        $attachment = $this->attachment($tenant, 'a.txt', 'a');
        $this->primary()->delete($attachment->file_path);

        $this->artisan('backup:verify', ['--tenant' => $tenant->id])->expectsOutputToContain('MISSING')->assertExitCode(1);
    }

    public function test_verify_against_the_backup_flags_files_that_are_not_backed_up_yet(): void
    {
        $tenant = Tenant::factory()->create();
        $this->attachment($tenant, 'a.txt', 'a');

        $this->artisan('backup:verify', ['--backup' => true, '--tenant' => $tenant->id])->assertExitCode(1);
        $this->artisan('backup:files')->assertExitCode(0);
        $this->artisan('backup:verify', ['--backup' => true, '--tenant' => $tenant->id])->assertExitCode(0);
    }

    // --- keys ---

    public function test_keygen_makes_two_recovery_keys_and_a_signing_pair_and_never_overwrites(): void
    {
        File::ensureDirectoryExists($this->backupTestRoot);
        $one = $this->backupTestRoot.'/primary.key';
        $two = $this->backupTestRoot.'/secondary.key';

        $this->artisan('backup:keygen', ['--primary-secret-file' => $one, '--secondary-secret-file' => $two])
            ->expectsOutputToContain('BACKUP_ENCRYPTION_PUBLIC_KEY=')
            ->expectsOutputToContain('BACKUP_ENCRYPTION_PUBLIC_KEY_SECONDARY=')
            ->expectsOutputToContain('BACKUP_SIGNING_SECRET_KEY=')
            ->expectsOutputToContain('BACKUP_SIGNING_PUBLIC_KEY=')
            ->assertExitCode(0);

        foreach ([$one, $two] as $file) {
            $this->assertFileExists($file);
            $this->assertSame(SODIUM_CRYPTO_BOX_KEYPAIRBYTES, strlen((string) base64_decode(trim((string) file_get_contents($file)))));
        }
        $this->assertNotSame(file_get_contents($one), file_get_contents($two), 'two different recovery keys');

        $before = file_get_contents($one);
        $this->artisan('backup:keygen', ['--primary-secret-file' => $one, '--secondary-secret-file' => $this->backupTestRoot.'/third.key'])
            ->expectsOutputToContain('refusing to overwrite')->assertExitCode(1);
        $this->assertSame($before, file_get_contents($one));
        $this->assertFileDoesNotExist($this->backupTestRoot.'/third.key');
    }

    public function test_keygen_does_not_print_the_recovery_private_keys(): void
    {
        File::ensureDirectoryExists($this->backupTestRoot);
        $one = $this->backupTestRoot.'/primary.key';
        $two = $this->backupTestRoot.'/secondary.key';

        $this->artisan('backup:keygen', ['--primary-secret-file' => $one, '--secondary-secret-file' => $two])->assertExitCode(0);

        $output = Artisan::output();
        $this->assertStringNotContainsString(trim((string) file_get_contents($one)), $output);
        $this->assertStringNotContainsString(trim((string) file_get_contents($two)), $output);
    }

    public function test_keygen_needs_two_separate_files_and_supports_a_single_rotation_key(): void
    {
        File::ensureDirectoryExists($this->backupTestRoot);
        $file = $this->backupTestRoot.'/same.key';

        $this->artisan('backup:keygen')->expectsOutputToContain('two separate files')->assertExitCode(1);
        $this->artisan('backup:keygen', ['--primary-secret-file' => $file, '--secondary-secret-file' => $file])->expectsOutputToContain('two different files')->assertExitCode(1);
        $this->assertFileDoesNotExist($file);

        $this->artisan('backup:keygen', ['--recipient-only' => true])->expectsOutputToContain('needs --secret-file')->assertExitCode(1);
        $this->artisan('backup:keygen', ['--recipient-only' => true, '--secret-file' => $file])->expectsOutputToContain('New recovery key pair generated')->assertExitCode(0);
        $this->assertFileExists($file);
    }

    public function test_decrypt_recovers_a_downloaded_database_backup_and_refuses_to_overwrite(): void
    {
        File::ensureDirectoryExists($this->backupTestRoot);
        $plain = $this->backupTestRoot.'/dump.dump';
        $enc = $this->backupTestRoot.'/dump.dump.enc';
        file_put_contents($plain, 'PGDMP restore me');
        BackupEncryption::encryptFile($plain, $enc, [$this->primaryKeys['public'], $this->secondaryKeys['public']], $this->signingKeys['secret'], 'database');
        unlink($plain);

        $this->artisan('backup:decrypt', ['input' => $enc, '--secret-key-file' => $this->keyFile('secondary')])->assertExitCode(0);
        $this->assertSame('PGDMP restore me', file_get_contents($plain));

        $this->artisan('backup:decrypt', ['input' => $enc, '--secret-key-file' => $this->keyFile()])
            ->expectsOutputToContain('refusing to overwrite')->assertExitCode(1);
    }

    public function test_decrypt_of_a_customer_file_needs_its_original_key_as_context(): void
    {
        File::ensureDirectoryExists($this->backupTestRoot);
        $key = 'documents/01ARZ3NDEKTSV4RRFFQ69G5FAV/receipts/RCT-1.pdf';
        $plain = $this->backupTestRoot.'/blob';
        $enc = $this->backupTestRoot.'/blob.enc';
        file_put_contents($plain, 'a receipt');
        BackupEncryption::encryptFile($plain, $enc, [$this->primaryKeys['public'], $this->secondaryKeys['public']], $this->signingKeys['secret'], $key);
        unlink($plain);

        $this->artisan('backup:decrypt', ['input' => $enc, '--secret-key-file' => $this->keyFile()])
            ->expectsOutputToContain('needs --context')->assertExitCode(1);

        $this->artisan('backup:decrypt', ['input' => $enc, '--context' => 'documents/other/key.pdf', '--secret-key-file' => $this->keyFile()])->assertExitCode(1);
        $this->assertFileDoesNotExist($plain);

        $this->artisan('backup:decrypt', ['input' => $enc, '--context' => $key, '--secret-key-file' => $this->keyFile()])->assertExitCode(0);
        $this->assertSame('a receipt', file_get_contents($plain));
    }

    public function test_decrypt_with_a_stranger_key_fails_cleanly_and_leaves_no_output_file(): void
    {
        File::ensureDirectoryExists($this->backupTestRoot);
        $plain = $this->backupTestRoot.'/dump.dump';
        $enc = $this->backupTestRoot.'/dump.dump.enc';
        $wrong = $this->backupTestRoot.'/wrong.key';
        file_put_contents($plain, 'data');
        file_put_contents($wrong, BackupEncryption::generateKeyPair()['secret']);
        BackupEncryption::encryptFile($plain, $enc, [$this->primaryKeys['public'], $this->secondaryKeys['public']], $this->signingKeys['secret'], 'database');
        unlink($plain);

        $this->artisan('backup:decrypt', ['input' => $enc, '--secret-key-file' => $wrong])->expectsOutputToContain('not a recipient')->assertExitCode(1);
        $this->assertFileDoesNotExist($plain);
    }

    public function test_decrypt_can_skip_the_signature_check_only_when_asked_explicitly(): void
    {
        File::ensureDirectoryExists($this->backupTestRoot);
        $attacker = BackupEncryption::generateSigningKeyPair();
        $plain = $this->backupTestRoot.'/dump.dump';
        $enc = $this->backupTestRoot.'/dump.dump.enc';
        file_put_contents($plain, 'signed by another key');
        BackupEncryption::encryptFile($plain, $enc, [$this->primaryKeys['public'], $this->secondaryKeys['public']], $attacker['secret'], 'database');
        unlink($plain);

        $this->artisan('backup:decrypt', ['input' => $enc, '--secret-key-file' => $this->keyFile()])->expectsOutputToContain('signature')->assertExitCode(1);
        $this->assertFileDoesNotExist($plain);

        $this->artisan('backup:decrypt', ['input' => $enc, '--secret-key-file' => $this->keyFile(), '--skip-signature-check' => true])->assertExitCode(0);
        $this->assertSame('signed by another key', file_get_contents($plain));
    }

    // --- backup:preflight ---

    private function configureScratch(): void
    {
        config(['database.connections.backup_scratch' => [
            'driver' => 'pgsql', 'host' => 'scratch.internal', 'port' => '5432',
            'database' => 'deendoon_scratch_test', 'username' => 'scratch', 'password' => '',
        ]]);
    }

    public function test_preflight_passes_when_everything_is_ready_and_leaves_no_canary_behind(): void
    {
        $this->configureScratch();

        $this->artisan('backup:preflight')->expectsOutputToContain('All required checks passed')->assertExitCode(0);

        $this->assertSame([], $this->backupDisk()->allFiles(), 'the canary object was removed again');
    }

    public function test_preflight_fails_and_says_what_is_missing(): void
    {
        $this->configureScratch();
        config(['backup.signing_secret_key' => null, 'backup.encryption_public_key_secondary' => null]);

        $this->artisan('backup:preflight')->expectsOutputToContain('Do not enable backups yet')->assertExitCode(1);
    }

    public function test_preflight_fails_before_the_migrations_are_applied(): void
    {
        $this->configureScratch();
        Schema::drop('deleted_attachments');

        $this->artisan('backup:preflight')->expectsOutputToContain('Do not enable backups yet')->assertExitCode(1);
    }

    public function test_preflight_refuses_a_backup_that_shares_the_primary_bucket(): void
    {
        $this->configureScratch();
        config(['backup.disk' => 't_primary']);

        $this->artisan('backup:preflight', ['--skip-write' => true])->expectsOutputToContain('Do not enable backups yet')->assertExitCode(1);
    }

    // --- recycle bin commands ---

    public function test_the_recycle_bin_commands_list_restore_and_purge(): void
    {
        $tenant = Tenant::factory()->create();
        $attachment = $this->attachment($tenant, 'doomed.txt', 'bye');
        app(AttachmentTrashService::class)->trash(
            CustomerAttachment::withoutGlobalScopes()->find($attachment->id),
            'customer_attachment',
        );
        $item = DeletedAttachment::firstOrFail();

        $this->artisan('attachments:list-deleted', ['--tenant' => $tenant->id])->expectsOutputToContain('doomed.txt')->assertExitCode(0);

        $this->artisan('attachments:restore-deleted', ['id' => $item->id])->expectsOutputToContain('Restored doomed.txt')->assertExitCode(0);
        $this->assertDatabaseHas('customer_attachments', ['id' => $attachment->id]);

        $this->artisan('attachments:restore-deleted', ['id' => $item->id])->expectsOutputToContain('already been restored')->assertExitCode(1);
        $this->artisan('attachments:restore-deleted', ['id' => 'no-such-id'])->assertExitCode(1);
        $this->artisan('attachments:purge-trash')->expectsOutputToContain('removed 0')->assertExitCode(0);
    }
}
