<?php

namespace Tests\Feature\ReminderTemplates;

use App\Models\Tenant;
use App\Services\MessageTemplateService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use PDOException;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/**
 * The 18-template collection (original seven + eleven new reminders, each in
 * WhatsApp and SMS = 36 rows per tenant) and how it reaches tenants:
 * provisioning is INSERT-ONLY; existing tenants get only the 11 new reminders
 * through a dry-run-first command, in one transaction per tenant; the original
 * seven are never changed or recreated.
 */
class ReminderTemplateProvisioningTest extends TestCase
{
    use RefreshDatabase;

    /** SHA-256 of the seven original bodies, taken from commit 14d6b5b (before this work). */
    private const ORIGINAL_HASHES = [
        'First Reminder' => '3fb8cf62665b090c9b62bab55df7bc2f5c7b4b39f3e4c2912c766023a27eab68',
        'Second Reminder' => '2a5e2b703d45df37d464adec1ace422fb09cf80c026496a04e55c5e09341767e',
        'Third Reminder' => '523c30cd54561145b9845e7e5afa645650813fe0b76536ffbb5f0bdbfd955f29',
        'Last Reminder' => 'c6e6534d29597af4f0656bfa45acb3cef0073dbf276a464d2a7f89cdee9b1854',
        'Meeting Request' => 'cd98bd834b479066ee2357424d5d859432007eab8203a1f3cc1f3b579298732e',
        'Phone Call Follow-up' => '62277d77f0a34e4007bb07aa56bd5a3af3a1d72f11c2b36a4491f9737a2146ea',
        'Promise to Pay Confirmation' => 'ada553296ff4c1ec0d572aa637ec259b47dfafc70b0d6ea632a10b4be6a60e84',
    ];

    private const EXPECTED_SEQUENCE = [
        'First Reminder', 'Second Reminder', 'Third Reminder', 'Fourth Reminder', 'Fifth Reminder', 'Sixth Reminder',
        'Seventh Reminder', 'Eighth Reminder', 'Ninth Reminder', 'Tenth Reminder', 'Eleventh Reminder', 'Twelfth Reminder',
        'Thirteenth Reminder', 'Fourteenth Reminder', 'Last Reminder', 'Meeting Request', 'Phone Call Follow-up',
        'Promise to Pay Confirmation',
    ];

    private const NEW_NAMES = [
        'Fourth Reminder', 'Fifth Reminder', 'Sixth Reminder', 'Seventh Reminder', 'Eighth Reminder', 'Ninth Reminder',
        'Tenth Reminder', 'Eleventh Reminder', 'Twelfth Reminder', 'Thirteenth Reminder', 'Fourteenth Reminder',
    ];

    private function service(): MessageTemplateService
    {
        return app(MessageTemplateService::class);
    }

    /** @return array<string, string> name => body, read from the service's private lists */
    private function defaults(string $method): array
    {
        $m = new ReflectionMethod(MessageTemplateService::class, $method);

        return collect($m->invoke($this->service()))->pluck('body', 'name')->all();
    }

    private function tenant(string $name = 'Acme Co'): Tenant
    {
        return Tenant::create(['business_name' => $name]);
    }

    /** What an existing production tenant looks like today: the original seven, in both channels, and nothing else. */
    private function existingTenant(string $name = 'Acme Co'): Tenant
    {
        $tenant = $this->tenant($name);
        $this->insertRows($tenant, $this->defaults('defaultTemplates'));

        return $tenant;
    }

    /** @param array<string, string> $bodies */
    private function insertRows(Tenant $tenant, array $bodies): void
    {
        foreach ($bodies as $name => $body) {
            foreach (['whatsapp', 'sms'] as $channel) {
                DB::table('message_templates')->insert([
                    'id' => (string) Str::ulid(),
                    'tenant_id' => $tenant->id,
                    'name' => $name,
                    'channel' => $channel,
                    'body' => $body,
                    'created_at' => '2026-09-23 10:00:00',
                    'updated_at' => '2026-09-23 10:00:00',
                ]);
            }
        }
    }

    /**
     * Makes every insert of `$name` for `$tenantId` fail inside the database itself (a trigger), so a tenant fails
     * half-way through its inserts. SQLite and PostgreSQL need different syntax; the test body is the same.
     */
    private function failInsertsOf(string $tenantId, string $name): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('CREATE FUNCTION tpl_fail_insert() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION \'simulated failure half-way through this tenant\'; END $$');
            DB::unprepared(sprintf('CREATE TRIGGER fail_insert_for_one_tenant BEFORE INSERT ON message_templates FOR EACH ROW WHEN (NEW.tenant_id = \'%s\' AND NEW.name = \'%s\') EXECUTE FUNCTION tpl_fail_insert()', $tenantId, $name));

            return;
        }

        DB::unprepared(sprintf('CREATE TRIGGER fail_insert_for_one_tenant BEFORE INSERT ON message_templates WHEN NEW.tenant_id = \'%s\' AND NEW.name = \'%s\' BEGIN SELECT RAISE(ABORT, \'simulated failure half-way through this tenant\'); END', $tenantId, $name));
    }

    /** Runs the command and returns [exit code, the real console output]. */
    private function runCommand(array $options = []): array
    {
        $code = Artisan::call('message-templates:provision-new-reminders', $options);

        return [$code, Artisan::output()];
    }

    /** @param array<int, mixed> $names */
    private function sorted(array $names): array
    {
        $names = array_values($names);
        sort($names);

        return $names;
    }

    /** @param array<int, array<string, mixed>> $rows */
    private function keyedById(array $rows): array
    {
        $keyed = [];
        foreach ($rows as $row) {
            $keyed[$row['id']] = $row;
        }
        ksort($keyed);

        return $keyed;
    }

    private function rows(Tenant $tenant)
    {
        return DB::table('message_templates')->where('tenant_id', $tenant->id)->orderBy('id')->get();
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

    // --- The content ---

    public function test_the_seven_original_templates_are_byte_for_byte_unchanged(): void
    {
        $originals = $this->defaults('defaultTemplates');

        $this->assertSame(array_keys(self::ORIGINAL_HASHES), array_keys($originals), 'same seven names, same order');
        foreach (self::ORIGINAL_HASHES as $name => $hash) {
            $this->assertSame($hash, hash('sha256', $originals[$name]), "{$name} must not change");
        }
    }

    public function test_the_eleven_new_templates_use_exactly_the_approved_text(): void
    {
        $approved = require base_path('tests/Fixtures/approved_reminder_templates.php');
        $actual = $this->defaults('newReminderTemplates');

        $this->assertSame(self::NEW_NAMES, array_keys($approved));
        $this->assertSame(self::NEW_NAMES, array_keys($actual));
        foreach ($approved as $name => $body) {
            $this->assertSame($body, $actual[$name], "{$name} differs from the approved wording");
        }
    }

    public function test_every_new_template_follows_the_reminder_format_and_only_supported_placeholders(): void
    {
        foreach ($this->defaults('newReminderTemplates') as $name => $body) {
            $this->assertStringStartsWith("Walaal {customer_name},\n\n", $body, $name);
            $this->assertStringEndsWith("\n\nMahadsanid,\n{company_name}", $body, $name);
            $this->assertStringNotContainsString("\n\n\n", $body, "{$name}: one blank line between paragraphs");
            $this->assertDoesNotMatchRegularExpression('/[ \t]\n|\r/', $body, "{$name}: no trailing spaces or CRs");
            $this->assertStringNotContainsStringIgnoringCase('fayadhowr', $body, "{$name}: no hard-coded brand");

            preg_match_all('/\{[^}]*\}/', $body, $found);
            $this->assertSame([], array_diff(array_unique($found[0]), ['{customer_name}', '{amount_due}', '{due_date}', '{company_name}']), "{$name}: unsupported placeholder");
        }
    }

    public function test_the_legal_and_service_suspension_reminders_are_general_defaults(): void
    {
        $tenant = $this->tenant();
        $this->service()->provisionDefaults($tenant);

        $body = fn (string $name) => DB::table('message_templates')->where('tenant_id', $tenant->id)->where('name', $name)->where('channel', 'whatsapp')->value('body');

        $this->assertStringContainsString("hay'adaha sharciga", $body('Eleventh Reminder'));
        $this->assertStringContainsString('adeegga la hakiyo ama heshiiska la soo afjaro', $body('Thirteenth Reminder'));
        $this->assertStringContainsString('tallaabo sharciyeed', $body('Fourteenth Reminder'));
    }

    public function test_the_sequence_is_the_approved_eighteen_and_last_reminder_stays_separate(): void
    {
        $this->assertSame(self::EXPECTED_SEQUENCE, MessageTemplateService::SEQUENCE);
        $this->assertSame(self::NEW_NAMES, MessageTemplateService::NEW_REMINDER_NAMES);
        $this->assertSame(array_keys(self::ORIGINAL_HASHES), MessageTemplateService::ORIGINAL_NAMES);
        $this->assertCount(18, array_unique(MessageTemplateService::SEQUENCE));
        $this->assertSame(10, MessageTemplateService::sortOrderFor('First Reminder'));
        $this->assertSame(140, MessageTemplateService::sortOrderFor('Fourteenth Reminder'));
        $this->assertSame(150, MessageTemplateService::sortOrderFor('Last Reminder'), 'Last Reminder follows the Fourteenth and is not replaced by it');
        $this->assertSame(180, MessageTemplateService::sortOrderFor('Promise to Pay Confirmation'));
        $this->assertNull(MessageTemplateService::sortOrderFor('Some Custom Template'));
        $this->assertSame(
            array_merge(array_keys(self::ORIGINAL_HASHES), self::NEW_NAMES),
            array_values(array_unique(array_merge(array_keys($this->defaults('defaultTemplates')), array_keys($this->defaults('newReminderTemplates'))))),
        );
    }

    // --- New tenants ---

    public function test_a_new_tenant_receives_all_eighteen_templates_in_both_channels(): void
    {
        $tenant = $this->tenant();

        $this->service()->provisionDefaults($tenant);

        $rows = $this->rows($tenant);
        $this->assertCount(36, $rows);
        $this->assertSame($this->sorted(self::EXPECTED_SEQUENCE), $this->sorted($rows->pluck('name')->unique()->all()));
        foreach (['whatsapp', 'sms'] as $channel) {
            $this->assertCount(18, $rows->where('channel', $channel));
        }

        $approved = require base_path('tests/Fixtures/approved_reminder_templates.php');
        foreach (self::EXPECTED_SEQUENCE as $name) {
            $copies = $rows->where('name', $name);
            $this->assertCount(2, $copies, $name);
            $this->assertSame($copies->first()->body, $copies->last()->body, "{$name}: WhatsApp and SMS copies are identical");
            $expected = self::ORIGINAL_HASHES[$name] ?? null;
            $expected !== null
                ? $this->assertSame($expected, hash('sha256', $copies->first()->body), $name)
                : $this->assertSame($approved[$name], $copies->first()->body, $name);
        }
    }

    public function test_provisioning_defaults_twice_creates_no_duplicates_and_updates_nothing(): void
    {
        $tenant = $this->tenant();
        $this->service()->provisionDefaults($tenant);
        $before = $this->rows($tenant)->map(fn ($r) => (array) $r)->all();

        $writes = $this->writesDuring(fn () => $this->service()->provisionDefaults($tenant));

        $this->assertSame([], $writes, 'a second run writes nothing at all');
        $this->assertSame($before, $this->rows($tenant)->map(fn ($r) => (array) $r)->all());
    }

    public function test_provisioning_defaults_never_overwrites_a_customized_body(): void
    {
        $tenant = $this->existingTenant();
        DB::table('message_templates')->where('tenant_id', $tenant->id)->where('name', 'First Reminder')->where('channel', 'whatsapp')
            ->update(['body' => 'My own wording for {customer_name}']);

        $this->service()->provisionDefaults($tenant);

        $this->assertSame('My own wording for {customer_name}', DB::table('message_templates')->where('tenant_id', $tenant->id)->where('name', 'First Reminder')->where('channel', 'whatsapp')->value('body'));
        $this->assertSame(hash('sha256', $this->defaults('defaultTemplates')['First Reminder']), hash('sha256', DB::table('message_templates')->where('tenant_id', $tenant->id)->where('name', 'First Reminder')->where('channel', 'sms')->value('body')));
        $this->assertCount(36, $this->rows($tenant));
    }

    // --- Existing tenants: the dedicated command ---

    public function test_an_existing_tenant_receives_only_the_22_new_rows_and_the_originals_are_untouched(): void
    {
        $tenant = $this->existingTenant();
        $originalsBefore = $this->rows($tenant)->map(fn ($r) => (array) $r)->all();
        $this->assertCount(14, $originalsBefore);

        $this->artisan('message-templates:provision-new-reminders', ['--apply' => true])->assertExitCode(0);

        $rows = $this->rows($tenant);
        $this->assertCount(36, $rows);
        $this->assertSame(22, $rows->whereIn('name', self::NEW_NAMES)->count());
        $this->assertSame($this->sorted(self::EXPECTED_SEQUENCE), $this->sorted($rows->pluck('name')->unique()->all()));

        $originalsAfter = $rows->whereNotIn('name', self::NEW_NAMES)->map(fn ($r) => (array) $r)->values()->all();
        $this->assertSame($this->keyedById($originalsBefore), $this->keyedById($originalsAfter), 'ids, bodies and timestamps of the original rows are exactly as before');

        $approved = require base_path('tests/Fixtures/approved_reminder_templates.php');
        foreach (self::NEW_NAMES as $name) {
            foreach (['whatsapp', 'sms'] as $channel) {
                $this->assertSame($approved[$name], $rows->where('name', $name)->where('channel', $channel)->first()->body, "{$name} ({$channel})");
            }
        }
    }

    public function test_the_dry_run_reports_per_tenant_and_changes_nothing(): void
    {
        $tenant = $this->existingTenant('Secret Business Name');
        $before = $this->rows($tenant)->map(fn ($r) => (array) $r)->all();

        $result = null;
        $writes = $this->writesDuring(function () use (&$result) {
            $result = $this->runCommand(['--dry-run' => true]);
        });

        [$code, $output] = $result;
        $this->assertSame(0, $code);
        $this->assertSame([], $writes);
        $this->assertStringContainsString('DRY RUN', $output);
        $this->assertStringContainsString($tenant->id, $output);
        $this->assertStringContainsString('14/14', $output);
        $this->assertStringContainsString('Would insert', $output);
        $this->assertStringContainsString('would insert: 22', $output);
        $this->assertStringNotContainsString('Secret Business Name', $output, 'no business name is ever printed');
        $this->assertStringNotContainsString('Walaal', $output, 'no message text is ever printed');
        $this->assertSame($before, $this->rows($tenant)->map(fn ($r) => (array) $r)->all());
    }

    public function test_without_any_flag_the_command_is_a_dry_run(): void
    {
        $tenant = $this->existingTenant();

        $this->artisan('message-templates:provision-new-reminders')->expectsOutputToContain('DRY RUN')->assertExitCode(0);

        $this->assertCount(14, $this->rows($tenant));
    }

    public function test_running_the_command_twice_creates_no_duplicates(): void
    {
        $tenant = $this->existingTenant();

        $this->artisan('message-templates:provision-new-reminders', ['--apply' => true])->assertExitCode(0);
        $afterFirst = $this->rows($tenant)->map(fn ($r) => (array) $r)->all();

        $writes = $this->writesDuring(fn () => $this->artisan('message-templates:provision-new-reminders', ['--apply' => true])->expectsOutputToContain('inserted: 0')->assertExitCode(0));

        $this->assertSame([], $writes);
        $this->assertSame($afterFirst, $this->rows($tenant)->map(fn ($r) => (array) $r)->all());
        $this->assertCount(36, $afterFirst);
    }

    public function test_applying_never_runs_an_update_or_delete(): void
    {
        $this->existingTenant();
        $this->existingTenant('Other Co');

        $writes = $this->writesDuring(fn () => $this->artisan('message-templates:provision-new-reminders', ['--apply' => true])->assertExitCode(0));

        $this->assertNotEmpty($writes);
        foreach ($writes as $sql) {
            $this->assertMatchesRegularExpression('/^\s*insert\b/i', $sql, 'only inserts are allowed: '.$sql);
        }
    }

    public function test_a_customized_existing_body_is_preserved_by_the_command(): void
    {
        $tenant = $this->existingTenant();
        DB::table('message_templates')->where('tenant_id', $tenant->id)->where('name', 'Last Reminder')->where('channel', 'sms')->update(['body' => 'Customized last reminder {company_name}', 'updated_at' => '2026-10-01 00:00:00']);
        // A tenant that already holds one new name (even customized) keeps it untouched.
        $this->insertRows($tenant, ['Fifth Reminder' => 'Tenant version of the fifth']);

        $this->artisan('message-templates:provision-new-reminders', ['--apply' => true])->assertExitCode(0);

        $this->assertSame('Customized last reminder {company_name}', DB::table('message_templates')->where('tenant_id', $tenant->id)->where('name', 'Last Reminder')->where('channel', 'sms')->value('body'));
        $this->assertSame(2, DB::table('message_templates')->where('tenant_id', $tenant->id)->where('name', 'Fifth Reminder')->count());
        $this->assertSame(['Tenant version of the fifth'], DB::table('message_templates')->where('tenant_id', $tenant->id)->where('name', 'Fifth Reminder')->pluck('body')->unique()->values()->all());
        $this->assertCount(14 + 2 + 20, $this->rows($tenant), 'Fifth Reminder already existed in both channels, so only 20 rows were added');
    }

    public function test_a_missing_original_template_is_reported_but_never_recreated(): void
    {
        $tenant = $this->existingTenant();
        DB::table('message_templates')->where('tenant_id', $tenant->id)->where('name', 'Meeting Request')->delete();

        $this->artisan('message-templates:provision-new-reminders', ['--apply' => true])
            ->expectsOutputToContain('NOT recreated')
            ->assertExitCode(0);

        $this->assertSame(0, DB::table('message_templates')->where('tenant_id', $tenant->id)->where('name', 'Meeting Request')->count());
        $this->assertCount(12 + 22, $this->rows($tenant));
    }

    public function test_duplicates_and_unexpected_rows_are_reported_and_not_repaired(): void
    {
        $tenant = $this->existingTenant();
        $this->insertRows($tenant, ['First Reminder' => 'a duplicate of the first', 'My Custom Template' => 'custom']);

        $this->artisan('message-templates:provision-new-reminders', ['--dry-run' => true])
            ->expectsOutputToContain('duplicates')
            ->expectsOutputToContain('unexpected')
            ->assertExitCode(0);

        $this->artisan('message-templates:provision-new-reminders', ['--apply' => true])->assertExitCode(0);

        $this->assertSame(2 * 2, DB::table('message_templates')->where('tenant_id', $tenant->id)->where('name', 'First Reminder')->count(), 'the duplicate is left as found');
        $this->assertSame(2, DB::table('message_templates')->where('tenant_id', $tenant->id)->where('name', 'My Custom Template')->count());
    }

    public function test_a_failed_tenant_is_rolled_back_alone_and_the_others_still_get_their_rows(): void
    {
        $good = $this->existingTenant('Good Co');
        $bad = $this->existingTenant('Bad Co');
        $alsoGood = $this->existingTenant('Third Co');

        // A database-level failure on the bad tenant's Tenth Reminder: by then six of its 22 rows are already inserted.
        $this->failInsertsOf($bad->id, 'Tenth Reminder');

        [$code, $output] = $this->runCommand(['--apply' => true]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString($bad->id, $output);
        $this->assertStringContainsString('rolled back', $output);
        $this->assertMatchesRegularExpression('/QueryException \(SQLSTATE [0-9A-Z]{5}\)/', $output, 'the class and the SQLSTATE code are reported');
        $this->assertStringNotContainsString('simulated failure', $output, 'the database error text is never printed');
        $this->assertStringNotContainsString('Walaal', $output, 'a failure never prints message text or SQL');
        $this->assertStringNotContainsString('insert into', $output);

        $this->assertCount(36, $this->rows($good));
        $this->assertCount(14, $this->rows($bad), 'the failed tenant is exactly as it was: its earlier inserts were rolled back');
        $this->assertCount(36, $this->rows($alsoGood));
    }

    /** What a PostgreSQL error carries in its message, and must therefore never reach the console. */
    private const LEAKY_VALUES = [
        'SECRET-ROW-ID-01JABCDEFGHJKMNPQRSTVWXYZ0',
        'Walaal SECRET BODY',
        'Secret Business Name',
        'insert into "message_templates"',
        'duplicate key value',
        'Failing row contains',
        'DETAIL:',
    ];

    private function leakyQueryException(?array $errorInfo): QueryException
    {
        $pdo = new PDOException('SQLSTATE[23505]: Unique violation: 7 ERROR: duplicate key value violates unique constraint "x" DETAIL: Failing row contains (SECRET-ROW-ID-01JABCDEFGHJKMNPQRSTVWXYZ0, Fourth Reminder, whatsapp, Walaal SECRET BODY, Secret Business Name).');
        $pdo->errorInfo = $errorInfo;

        return new QueryException('testing', 'insert into "message_templates" ("body") values (?)', ['Walaal SECRET BODY'], $pdo);
    }

    /**
     * Makes provisioning throw `$exception` for one tenant (before it writes anything) and behave normally for all the others.
     */
    private function failProvisioningFor(Tenant $tenant, Throwable $exception): void
    {
        $this->partialMock(MessageTemplateService::class, function ($mock) use ($tenant, $exception) {
            $mock->shouldReceive('provisionNewReminders')->withArgs(fn (Tenant $t) => $t->id === $tenant->id)->andThrow($exception);
            $mock->shouldReceive('provisionNewReminders')->passthru();
        });
    }

    private function assertNothingLeaked(string $output): void
    {
        foreach (self::LEAKY_VALUES as $value) {
            $this->assertStringNotContainsString($value, $output, "the console output must not contain [{$value}]");
        }
    }

    public function test_a_database_error_is_reported_by_class_and_sqlstate_only(): void
    {
        $good = $this->existingTenant('Good Co');
        $bad = $this->existingTenant('Secret Business Name');
        $this->failProvisioningFor($bad, $this->leakyQueryException(['23505', 7, 'ERROR: duplicate key value violates unique constraint "x"']));

        [$code, $output] = $this->runCommand(['--apply' => true]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString("Tenant {$bad->id} failed and was rolled back: QueryException (SQLSTATE 23505)", $output);
        $this->assertStringContainsString('FAILED (rolled back): QueryException', $output);
        $this->assertNothingLeaked($output);
        $this->assertCount(36, $this->rows($good), 'the next tenant still carries on');
        $this->assertCount(14, $this->rows($bad));
    }

    public function test_the_sqlstate_is_also_found_on_the_underlying_driver_exception(): void
    {
        $bad = $this->existingTenant('Bad Co');
        $exception = $this->leakyQueryException(null);
        // errorInfo not copied onto the QueryException, only present on the PDOException it wraps.
        $exception->errorInfo = null;
        $exception->getPrevious()->errorInfo = ['40001', 7, 'ERROR: could not serialize access'];
        $this->failProvisioningFor($bad, $exception);

        [, $output] = $this->runCommand(['--apply' => true]);

        $this->assertStringContainsString('QueryException (SQLSTATE 40001)', $output);
        $this->assertNothingLeaked($output);
    }

    public function test_a_database_error_without_a_usable_sqlstate_is_reported_generically(): void
    {
        foreach ([null, [], ['', 7, 'x'], ['Walaal SECRET BODY', 7, 'x'], ['2350', 7, 'x'], ['23505x', 7, 'x'], [23505, 7, 'x']] as $errorInfo) {
            $bad = $this->existingTenant('Bad Co');
            $this->failProvisioningFor($bad, $this->leakyQueryException($errorInfo));

            [$code, $output] = $this->runCommand(['--apply' => true]);

            $this->assertSame(1, $code);
            $this->assertStringContainsString("Tenant {$bad->id} failed and was rolled back: QueryException (database error)", $output, json_encode($errorInfo));
            $this->assertStringNotContainsString('SQLSTATE', $output, 'no SQLSTATE is invented');
            $this->assertNothingLeaked($output);

            DB::table('message_templates')->delete();
            Tenant::query()->delete();
        }
    }

    public function test_other_exceptions_are_reported_by_class_only_and_their_message_is_never_printed(): void
    {
        $leaky = 'failed for Secret Business Name: Walaal SECRET BODY at SECRET-ROW-ID-01JABCDEFGHJKMNPQRSTVWXYZ0';

        foreach ([new RuntimeException($leaky), new LogicException($leaky), new PDOException($leaky)] as $exception) {
            $bad = $this->existingTenant('Bad Co');
            $good = $this->existingTenant('Good Co');
            $this->failProvisioningFor($bad, $exception);

            [$code, $output] = $this->runCommand(['--apply' => true]);

            $this->assertSame(1, $code);
            $this->assertStringContainsString("Tenant {$bad->id} failed and was rolled back: ".class_basename($exception).' (details withheld)', $output);
            $this->assertNothingLeaked($output);
            $this->assertStringNotContainsString('failed for', $output, 'the exception message is not printed');
            $this->assertCount(14, $this->rows($bad));
            $this->assertCount(36, $this->rows($good), 'the next tenant still carries on');

            DB::table('message_templates')->delete();
            Tenant::query()->delete();
        }
    }

    public function test_the_tenant_option_limits_the_run_and_an_unknown_tenant_stops_it(): void
    {
        $one = $this->existingTenant('One');
        $two = $this->existingTenant('Two');

        $this->artisan('message-templates:provision-new-reminders', ['--apply' => true, '--tenant' => [$two->id]])->assertExitCode(0);

        $this->assertCount(14, $this->rows($one));
        $this->assertCount(36, $this->rows($two));

        $this->artisan('message-templates:provision-new-reminders', ['--apply' => true, '--tenant' => ['01UNKNOWNTENANT00000000000']])
            ->expectsOutputToContain('Unknown tenant')
            ->assertExitCode(1);
        $this->assertCount(14, $this->rows($one));
    }

    public function test_apply_and_dry_run_together_are_refused(): void
    {
        $tenant = $this->existingTenant();

        $this->artisan('message-templates:provision-new-reminders', ['--apply' => true, '--dry-run' => true])->assertExitCode(1);

        $this->assertCount(14, $this->rows($tenant));
    }

    // --- Nothing else moves ---

    public function test_provisioning_is_not_scheduled_and_touches_no_reminder_or_recovery_data(): void
    {
        $tenant = $this->existingTenant();
        $tables = ['reminders', 'sent_messages', 'debts', 'customers', 'notifications'];
        $before = array_map(fn ($t) => DB::table($t)->count(), $tables);

        $this->artisan('message-templates:provision-new-reminders', ['--apply' => true])->assertExitCode(0);

        $this->assertSame($before, array_map(fn ($t) => DB::table($t)->count(), $tables));
        $scheduled = collect(app(Schedule::class)->events())->map(fn ($e) => (string) $e->command)->implode(' ');
        $this->assertStringNotContainsString('message-templates', $scheduled, 'the command is never scheduled');
        $this->assertCount(36, $this->rows($tenant));
    }
}
