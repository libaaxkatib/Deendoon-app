<?php

namespace Tests\Feature\ReminderTemplates;

use App\Models\Tenant;
use App\Models\User;
use App\Services\GoogleIdTokenVerifier;
use App\Services\MessageTemplateService;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\MessageTemplateSeeder;
use Database\Seeders\SubscriptionPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use ReflectionMethod;
use Tests\TestCase;

/**
 * A general `db:seed` (a release hook, a developer's `migrate:fresh --seed`)
 * must never add the 11 new reminders to a tenant that already exists, nor
 * recreate or overwrite anything, while a NEW tenant still receives all 18
 * templates (36 rows) through registration, in production too.
 */
class ReminderTemplateSeederSafetyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SubscriptionPlanSeeder::class);
    }

    private function service(): MessageTemplateService
    {
        return app(MessageTemplateService::class);
    }

    /** @return array<string, string> name => body of the original seven (read from the service) */
    private function originalBodies(): array
    {
        $m = new ReflectionMethod(MessageTemplateService::class, 'defaultTemplates');

        return collect($m->invoke($this->service()))->pluck('body', 'name')->all();
    }

    /** An existing production-like tenant: the original seven in both channels, nothing else. */
    private function existingTenant(string $name = 'Acme Co'): Tenant
    {
        $tenant = Tenant::create(['business_name' => $name]);
        foreach ($this->originalBodies() as $templateName => $body) {
            foreach (['whatsapp', 'sms'] as $channel) {
                DB::table('message_templates')->insert([
                    'id' => (string) Str::ulid(), 'tenant_id' => $tenant->id, 'name' => $templateName, 'channel' => $channel,
                    'body' => $body, 'created_at' => '2026-09-23 10:00:00', 'updated_at' => '2026-09-23 10:00:00',
                ]);
            }
        }

        return $tenant;
    }

    private function rows(Tenant $tenant): array
    {
        return DB::table('message_templates')->where('tenant_id', $tenant->id)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    private function asProduction(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        $this->assertTrue($this->app->environment('production'));
    }

    /** @return list<string> the data-changing statements run inside $callback */
    private function writesDuring(callable $callback): array
    {
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace|truncate|alter|drop|create)\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });
        $callback();

        return $writes;
    }

    // --- The seeder never adds the 11 new reminders to an existing tenant ---

    public function test_running_the_seeder_does_not_add_the_new_reminders_to_an_existing_tenant(): void
    {
        $tenant = $this->existingTenant();
        $before = $this->rows($tenant);

        $writes = $this->writesDuring(fn () => $this->seed(MessageTemplateSeeder::class));

        $this->assertSame([], $writes, 'nothing is written for a tenant that already has templates');
        $this->assertSame($before, $this->rows($tenant), 'ids, bodies and timestamps are exactly as before');
        $this->assertCount(14, $before);
        $this->assertSame(0, DB::table('message_templates')->where('tenant_id', $tenant->id)->whereIn('name', MessageTemplateService::NEW_REMINDER_NAMES)->count());
    }

    public function test_the_seeder_does_not_recreate_a_missing_original_template(): void
    {
        $tenant = $this->existingTenant();
        DB::table('message_templates')->where('tenant_id', $tenant->id)->where('name', 'Meeting Request')->delete();
        $before = $this->rows($tenant);

        $this->seed(MessageTemplateSeeder::class);

        $this->assertSame($before, $this->rows($tenant));
        $this->assertCount(12, $before);
    }

    public function test_the_seeder_never_overwrites_a_customized_body(): void
    {
        $tenant = $this->existingTenant();
        DB::table('message_templates')->where('tenant_id', $tenant->id)->where('name', 'Last Reminder')->where('channel', 'sms')
            ->update(['body' => 'My customized last reminder {company_name}', 'updated_at' => '2026-10-01 00:00:00']);
        $before = $this->rows($tenant);

        $this->seed(MessageTemplateSeeder::class);

        $this->assertSame($before, $this->rows($tenant));
    }

    public function test_the_seeder_does_nothing_in_production_for_any_tenant(): void
    {
        $existing = $this->existingTenant('Existing Co');
        $unprovisioned = Tenant::create(['business_name' => 'No Templates Yet Co']);
        $this->asProduction();

        // `db:seed --class=...` exactly as a release hook would run it (Laravel itself demands --force in production).
        $writes = $this->writesDuring(fn () => Artisan::call('db:seed', ['--class' => MessageTemplateSeeder::class, '--force' => true]));

        $this->assertSame([], $writes);
        $this->assertStringContainsString('MessageTemplateSeeder skipped', Artisan::output());
        $this->assertCount(14, $this->rows($existing));
        $this->assertSame([], $this->rows($unprovisioned), 'not even an unprovisioned tenant is seeded in production');
    }

    public function test_a_general_db_seed_in_production_leaves_every_existing_tenants_templates_untouched(): void
    {
        $tenantA = $this->existingTenant('Tenant A');
        $tenantB = $this->existingTenant('Tenant B');
        $before = [$this->rows($tenantA), $this->rows($tenantB)];
        $this->asProduction();

        // The Dockerfile's suggested release hook: the whole DatabaseSeeder, through the real command.
        $code = Artisan::call('db:seed', ['--force' => true]);

        $this->assertSame(0, $code, 'the release hook still succeeds (the template seeder is skipped, not fatal)');
        $this->assertStringContainsString('MessageTemplateSeeder skipped', Artisan::output());
        $this->assertSame($before, [$this->rows($tenantA), $this->rows($tenantB)]);
        $this->assertSame(28, DB::table('message_templates')->count());
    }

    public function test_the_database_seeder_run_directly_in_production_adds_no_templates(): void
    {
        $tenant = $this->existingTenant();
        $before = $this->rows($tenant);
        $this->asProduction();

        (new DatabaseSeeder)->run();

        $this->assertSame($before, $this->rows($tenant));
    }

    public function test_outside_production_the_seeder_still_gives_a_tenant_with_no_templates_all_eighteen(): void
    {
        $tenant = Tenant::create(['business_name' => 'Fresh Dev Tenant']);

        $this->seed(MessageTemplateSeeder::class);

        $rows = $this->rows($tenant);
        $this->assertCount(36, $rows);
        $this->assertSame(
            collect(MessageTemplateService::SEQUENCE)->sort()->values()->all(),
            collect($rows)->pluck('name')->unique()->sort()->values()->all(),
        );

        // Run again: nothing more happens, and an existing body is never changed.
        $again = $this->writesDuring(fn () => $this->seed(MessageTemplateSeeder::class));
        $this->assertSame([], $again);
        $this->assertSame($rows, $this->rows($tenant));
    }

    public function test_the_seeder_keeps_going_past_tenants_that_already_have_templates(): void
    {
        // Regression: Eloquent's each() stops as soon as its callback returns false, so a seeder callback that returned
        // "this tenant already has templates" silently skipped every tenant after the first such tenant.
        $first = $this->existingTenant('Has Templates One');
        $second = $this->existingTenant('Has Templates Two');
        $unprovisioned = Tenant::create(['business_name' => 'Created Last, No Templates']);
        $untouched = [$this->rows($first), $this->rows($second)];

        $this->seed(MessageTemplateSeeder::class);

        $this->assertSame($untouched, [$this->rows($first), $this->rows($second)], 'tenants that have templates are left alone');
        $this->assertCount(36, $this->rows($unprovisioned), 'the tenant after them is still reached and provisioned');
    }

    // --- The dedicated command is the way existing tenants get the 11 ---

    public function test_the_seeder_changes_nothing_and_the_dedicated_command_then_adds_exactly_22_rows_per_existing_tenant(): void
    {
        $tenants = [$this->existingTenant('One'), $this->existingTenant('Two'), $this->existingTenant('Three')];
        $originals = array_map(fn (Tenant $t) => collect($this->rows($t))->keyBy('id')->all(), $tenants);

        $this->seed(MessageTemplateSeeder::class);
        foreach ($tenants as $tenant) {
            $this->assertCount(14, $this->rows($tenant));
        }

        $this->assertSame(0, Artisan::call('message-templates:provision-new-reminders', ['--apply' => true]));

        foreach ($tenants as $i => $tenant) {
            $rows = collect($this->rows($tenant))->keyBy('id');
            $this->assertCount(36, $rows);
            $this->assertCount(22, $rows->whereIn('name', MessageTemplateService::NEW_REMINDER_NAMES));
            foreach ($originals[$i] as $id => $row) {
                $this->assertSame($row, $rows[$id], 'an original row is exactly as it was');
            }
        }
        $this->assertSame(108, DB::table('message_templates')->count(), '3 tenants x 36 rows');

        // A seeder run after provisioning still changes nothing.
        $writes = $this->writesDuring(fn () => $this->seed(MessageTemplateSeeder::class));
        $this->assertSame([], $writes);
    }

    // --- New tenants still get all 36 rows, in production too ---

    public function test_registration_creates_36_rows_even_in_the_production_environment(): void
    {
        $this->asProduction();

        $this->postJson('/api/v1/register', [
            'business_name' => 'Prod Registered Co.', 'name' => 'Owner One', 'phone' => '+252612345679',
            'email' => 'prod-owner@example.com', 'password' => 'Password123!', 'password_confirmation' => 'Password123!',
        ])->assertStatus(201);

        $tenant = Tenant::where('business_name', 'Prod Registered Co.')->firstOrFail();
        $rows = $this->rows($tenant);
        $this->assertCount(36, $rows);
        $this->assertSame(18, collect($rows)->pluck('name')->unique()->count());
        $this->assertSame(0, collect($rows)->groupBy(fn ($r) => $r['channel'].'|'.$r['name'])->filter(fn ($g) => $g->count() > 1)->count(), 'no duplicates');
    }

    public function test_google_registration_creates_36_rows(): void
    {
        $this->mock(GoogleIdTokenVerifier::class, function ($mock) {
            $mock->shouldReceive('verify')->with('valid-token')->andReturn([
                'sub' => 'google-sub-18', 'email' => 'google18@example.com', 'email_verified' => true, 'name' => 'Google Eighteen',
            ]);
        });

        $this->postJson('/api/v1/google-register', ['id_token' => 'valid-token', 'business_name' => 'Google Registered Co.'])->assertStatus(201);

        $tenant = Tenant::where('business_name', 'Google Registered Co.')->firstOrFail();
        $this->assertCount(36, $this->rows($tenant));
        $this->assertSame(
            collect(MessageTemplateService::SEQUENCE)->sort()->values()->all(),
            collect($this->rows($tenant))->pluck('name')->unique()->sort()->values()->all(),
        );
        $this->assertTrue(User::where('email', 'google18@example.com')->exists());
    }

    // --- Every provisioning write takes the tenant lock, inside a transaction ---

    /**
     * SQLite has no row locks, so this proves the STRUCTURE: the tenant row is
     * read (the `SELECT ... FOR UPDATE`) before the first insert, and every
     * insert happens in a transaction opened by the provisioning code itself
     * (deeper than the level the test was already in). That the lock really
     * serializes two sessions can only be shown on PostgreSQL (see the
     * PostgreSQL test plan).
     *
     * @return array{lock_select_before_first_insert: bool, inserts: int, all_inserts_in_own_transaction: bool}
     */
    private function lockShape(callable $callback): array
    {
        $base = DB::transactionLevel();
        $log = [];
        DB::listen(function ($query) use (&$log) {
            $log[] = [$query->sql, DB::transactionLevel()];
        });
        $callback();

        $lockSelect = null;
        $firstInsert = null;
        $inOwnTransaction = true;
        $inserts = 0;
        foreach ($log as $i => [$sql, $level]) {
            if ($lockSelect === null && str_starts_with($sql, 'select * from "tenants" where "tenants"."id" = ?')) {
                $lockSelect = $i;
            }
            if (str_starts_with($sql, 'insert into "message_templates"')) {
                $inserts++;
                $firstInsert ??= $i;
                $inOwnTransaction = $inOwnTransaction && $level > $base;
            }
        }

        return [
            'lock_select_before_first_insert' => $lockSelect !== null && ($firstInsert === null || $lockSelect < $firstInsert),
            'inserts' => $inserts,
            'all_inserts_in_own_transaction' => $inOwnTransaction,
        ];
    }

    public function test_every_provisioning_path_locks_the_tenant_row_inside_a_transaction_before_inserting(): void
    {
        $new = Tenant::create(['business_name' => 'Brand New']);
        $shape = $this->lockShape(fn () => $this->service()->provisionDefaults($new));
        $this->assertSame(['lock_select_before_first_insert' => true, 'inserts' => 36, 'all_inserts_in_own_transaction' => true], $shape, 'provisionDefaults');

        $dev = Tenant::create(['business_name' => 'Unprovisioned Dev']);
        $shape = $this->lockShape(fn () => $this->service()->provisionDefaultsIfUnprovisioned($dev));
        $this->assertSame(['lock_select_before_first_insert' => true, 'inserts' => 36, 'all_inserts_in_own_transaction' => true], $shape, 'provisionDefaultsIfUnprovisioned');

        $existing = $this->existingTenant();
        $shape = $this->lockShape(fn () => $this->service()->provisionNewReminders($existing, apply: true));
        $this->assertSame(['lock_select_before_first_insert' => true, 'inserts' => 22, 'all_inserts_in_own_transaction' => true], $shape, 'provisionNewReminders --apply');
    }

    public function test_the_dry_run_takes_no_lock_and_reads_only(): void
    {
        $existing = $this->existingTenant();
        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = $query->sql;
        });

        $this->service()->provisionNewReminders($existing, apply: false);

        $this->assertNotEmpty($statements);
        foreach ($statements as $sql) {
            $this->assertStringStartsWith('select', $sql);
            $this->assertStringNotContainsString('"tenants"', $sql, 'the dry run does not touch (or lock) the tenant row');
        }
    }

    /**
     * Plays an outside writer that takes no lock: right after the Fourth Reminder (WhatsApp) insert for `$tenantId`
     * it adds the Fifth Reminder (WhatsApp) row. SQLite and PostgreSQL need different trigger syntax.
     */
    private function outsideWriterAddsFifthReminder(string $tenantId): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('CREATE FUNCTION tpl_outside_writer() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN INSERT INTO message_templates (id, tenant_id, name, channel, body, created_at, updated_at) VALUES (substr(md5(random()::text || clock_timestamp()::text), 1, 26), NEW.tenant_id, \'Fifth Reminder\', \'whatsapp\', \'written by someone else\', now(), now()); RETURN NEW; END $$');
            DB::unprepared(sprintf('CREATE TRIGGER outside_writer AFTER INSERT ON message_templates FOR EACH ROW WHEN (NEW.tenant_id = \'%s\' AND NEW.name = \'Fourth Reminder\' AND NEW.channel = \'whatsapp\') EXECUTE FUNCTION tpl_outside_writer()', $tenantId));

            return;
        }

        DB::unprepared(sprintf('CREATE TRIGGER outside_writer AFTER INSERT ON message_templates WHEN NEW.tenant_id = \'%s\' AND NEW.name = \'Fourth Reminder\' AND NEW.channel = \'whatsapp\' BEGIN INSERT INTO message_templates (id, tenant_id, name, channel, body, created_at, updated_at) VALUES (lower(hex(randomblob(13))), NEW.tenant_id, \'Fifth Reminder\', \'whatsapp\', \'written by someone else\', \'2026-12-15 10:00:00\', \'2026-12-15 10:00:00\'); END', $tenantId));
    }

    public function test_a_row_that_appears_after_the_plan_is_still_not_duplicated(): void
    {
        // Narrows the remaining window: every insert re-checks that its row is absent immediately before inserting,
        // so a row committed by an unlocked writer after the plan was made is skipped, not duplicated.
        // The trigger plays that outside writer: right after our Fourth Reminder (WhatsApp) insert it adds the
        // Fifth Reminder (WhatsApp) row we had planned to insert next.
        $existing = $this->existingTenant();
        $this->outsideWriterAddsFifthReminder($existing->id);

        $report = $this->service()->provisionNewReminders($existing, apply: true);

        $this->assertSame(21, $report['inserted'], 'the row the outside writer added was skipped');
        $fifth = DB::table('message_templates')->where('tenant_id', $existing->id)->where('name', 'Fifth Reminder')->where('channel', 'whatsapp');
        $this->assertSame(1, $fifth->count());
        $this->assertSame('written by someone else', $fifth->value('body'));
        $this->assertSame(36, DB::table('message_templates')->where('tenant_id', $existing->id)->count());
    }
}
