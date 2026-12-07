<?php

namespace Tests\Feature\Backup;

use App\Services\AppFiles;
use App\Services\Backup\BackupException;
use App\Services\Backup\BackupStorage;
use Tests\Concerns\UsesBackupDisks;
use Tests\TestCase;

/**
 * "Ordinary application credentials cannot delete backup copies": the backup
 * lives in a different bucket reached with different credentials, and the
 * commands refuse to run if that is not the case. (What a Cloudflare token is
 * actually allowed to do can only be checked in Cloudflare — see
 * docs/Backup_and_Restore.md — but the configuration that would let the web
 * process reach the backup is ruled out here.)
 */
class BackupProtectionTest extends TestCase
{
    use UsesBackupDisks;

    private function s3(string $endpoint, string $bucket, ?string $key, ?string $secret = 'secret'): array
    {
        return ['driver' => 's3', 'endpoint' => $endpoint, 'bucket' => $bucket, 'key' => $key, 'secret' => $secret, 'region' => 'auto'];
    }

    private function configureBuckets(array $primary, array $backup, ?array $source = null): void
    {
        config([
            'filesystems.disks.p_primary' => $primary,
            'filesystems.disks.p_backup' => $backup,
            'filesystems.app_files_disk' => 'p_primary',
            'backup.disk' => 'p_backup',
            'backup.source_disk' => null,
        ]);

        if ($source !== null) {
            config(['filesystems.disks.p_source' => $source, 'backup.source_disk' => 'p_source']);
        }
    }

    public function test_a_properly_separated_backup_bucket_with_its_own_credentials_is_accepted(): void
    {
        $this->configureBuckets(
            $this->s3('https://acct.r2.cloudflarestorage.com', 'deendoon-files-prod', 'APPKEY'),
            $this->s3('https://acct.r2.cloudflarestorage.com', 'deendoon-files-backup', 'BACKUPKEY'),
        );

        BackupStorage::assertIsolated();

        $this->addToAssertionCount(1);
    }

    public function test_the_same_bucket_is_refused_even_with_different_credentials(): void
    {
        $this->configureBuckets(
            $this->s3('https://acct.r2.cloudflarestorage.com', 'one-bucket', 'APPKEY'),
            $this->s3('https://acct.r2.cloudflarestorage.com/', 'one-bucket', 'BACKUPKEY'),
        );

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('same bucket/location');

        BackupStorage::assertIsolated();
    }

    public function test_the_same_access_key_is_refused_even_with_different_buckets(): void
    {
        $this->configureBuckets(
            $this->s3('https://acct.r2.cloudflarestorage.com', 'deendoon-files-prod', 'SHAREDKEY'),
            $this->s3('https://acct.r2.cloudflarestorage.com', 'deendoon-files-backup', 'SHAREDKEY'),
        );

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('same access key');

        BackupStorage::assertIsolated();
    }

    public function test_the_backup_must_also_be_separate_from_a_dedicated_read_only_source(): void
    {
        $this->configureBuckets(
            $this->s3('https://acct.r2.cloudflarestorage.com', 'deendoon-files-prod', 'APPKEY'),
            $this->s3('https://acct.r2.cloudflarestorage.com', 'deendoon-files-backup', 'READONLYKEY'),
            $this->s3('https://acct.r2.cloudflarestorage.com', 'deendoon-files-prod', 'READONLYKEY'),
        );

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('same access key');

        BackupStorage::assertIsolated();
    }

    public function test_an_unconfigured_backup_disk_fails_with_a_message_naming_the_missing_setting(): void
    {
        $this->configureBuckets(
            $this->s3('https://acct.r2.cloudflarestorage.com', 'deendoon-files-prod', 'APPKEY'),
            $this->s3('', '', null, null),
        );

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('BACKUP_R2_ACCESS_KEY_ID');

        BackupStorage::assertIsolated();
    }

    public function test_by_default_the_backup_disk_reads_only_backup_specific_environment_variables(): void
    {
        $config = file_get_contents(config_path('filesystems.php'));
        preg_match("/'backup_r2' => \[(.*?)\n        \],/s", $config, $block);

        $this->assertNotEmpty($block, 'the backup_r2 disk is defined');
        $this->assertStringContainsString('BACKUP_R2_ACCESS_KEY_ID', $block[1]);
        $this->assertStringContainsString('BACKUP_R2_SECRET_ACCESS_KEY', $block[1]);
        $this->assertStringContainsString('BACKUP_R2_BUCKET', $block[1]);
        $this->assertStringNotContainsString('AWS_', $block[1], 'the backup disk never falls back to the application\'s AWS_* credentials');
        $this->assertNotSame(config('backup.disk'), config('filesystems.app_files_disk'));
    }

    public function test_application_file_deletion_only_ever_touches_the_primary_disk(): void
    {
        $this->setUpBackupDisks();

        try {
            $this->primary()->put('documents/T/a.pdf', 'live');
            $this->backupDisk()->put('files/documents/T/a.pdf/20231114T221320Z-4-aaaaaaaaaaaaaaaa', 'live');

            AppFiles::delete('documents/T/a.pdf');
            AppFiles::delete('files/documents/T/a.pdf/20231114T221320Z-4-aaaaaaaaaaaaaaaa');

            $this->assertFalse($this->primary()->exists('documents/T/a.pdf'));
            $this->assertTrue($this->backupDisk()->exists('files/documents/T/a.pdf/20231114T221320Z-4-aaaaaaaaaaaaaaaa'), 'the application cannot remove a backup copy');
        } finally {
            $this->tearDownBackupDisks();
        }
    }

    public function test_no_http_route_exposes_the_backup_bucket_or_its_restore_tools(): void
    {
        $paths = collect(app('router')->getRoutes()->getRoutes())->map(fn ($route) => $route->uri())->all();

        foreach ($paths as $path) {
            $this->assertDoesNotMatchRegularExpression('#backup[-/_]?(files|bucket|restore)|restore[-/_]?(file|business|database|test)#i', $path);
        }
    }

    public function test_a_dedicated_backup_scheduler_must_read_the_primary_bucket_with_a_read_only_token_of_its_own(): void
    {
        $this->configureBuckets(
            $this->s3('https://acct.r2.cloudflarestorage.com', 'deendoon-files-prod', 'APPKEY'),
            $this->s3('https://acct.r2.cloudflarestorage.com', 'deendoon-files-backup', 'BACKUPKEY'),
        );
        config(['backup.scheduler_role' => 'backup']);

        try {
            BackupStorage::assertIsolated();
            $this->fail('The backup role must not read the primary bucket with the application write credentials');
        } catch (BackupException $e) {
            $this->assertStringContainsString('read-only token', $e->getMessage());
        }

        $this->configureBuckets(
            $this->s3('https://acct.r2.cloudflarestorage.com', 'deendoon-files-prod', 'APPKEY'),
            $this->s3('https://acct.r2.cloudflarestorage.com', 'deendoon-files-backup', 'BACKUPKEY'),
            $this->s3('https://acct.r2.cloudflarestorage.com', 'deendoon-files-prod', 'READONLYKEY'),
        );
        config(['backup.scheduler_role' => 'backup']);

        BackupStorage::assertIsolated();
        $this->addToAssertionCount(1);
    }

    public function test_the_other_scheduler_roles_keep_working_with_the_application_credentials(): void
    {
        $this->configureBuckets(
            $this->s3('https://acct.r2.cloudflarestorage.com', 'deendoon-files-prod', 'APPKEY'),
            $this->s3('https://acct.r2.cloudflarestorage.com', 'deendoon-files-backup', 'BACKUPKEY'),
        );

        foreach (['all', 'core'] as $role) {
            config(['backup.scheduler_role' => $role]);
            BackupStorage::assertIsolated();
        }

        $this->addToAssertionCount(1);
    }
}
