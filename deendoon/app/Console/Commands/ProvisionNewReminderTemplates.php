<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\MessageTemplateService;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use PDOException;
use Throwable;

/**
 * Gives EXISTING tenants the eleven new reminders (Fourth to Fourteenth
 * Reminder, in both the WhatsApp and SMS channel: 22 rows per tenant).
 *
 * Safe by construction:
 *  - nothing is written unless `--apply` is given: the default (and
 *    `--dry-run`) only reports what would happen, per tenant;
 *  - it only INSERTS: an existing row is never updated, and the original
 *    seven templates are never recreated or repaired (a missing one is only
 *    reported);
 *  - each tenant runs in a transaction of its own: a failure rolls back that
 *    tenant alone, is reported, and the next tenant carries on (the command
 *    then exits non-zero);
 *  - running it twice adds nothing the second time;
 *  - it reports tenant ids and counts only: no business name, customer data or
 *    message text is ever printed. A failed tenant is reported by its id, the
 *    exception class and, for a database error, the SQLSTATE code: never an
 *    exception message, SQL, bound values or row contents.
 *
 * It is not scheduled and no migration or seeder calls it: someone has to run it.
 */
class ProvisionNewReminderTemplates extends Command
{
    protected $signature = 'message-templates:provision-new-reminders
        {--dry-run : Only report what would be inserted (this is the default)}
        {--apply : Insert the missing rows (one transaction per tenant)}
        {--tenant=* : Limit to these tenant ids}';

    protected $description = 'Add the 11 new reminder templates (22 rows) to existing tenants. Insert-only; dry run unless --apply is given.';

    public function handle(MessageTemplateService $templates): int
    {
        if ($this->option('apply') && $this->option('dry-run')) {
            $this->components->error('Choose either --dry-run or --apply, not both.');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $only = array_values(array_filter((array) $this->option('tenant')));

        $tenants = Tenant::query()->orderBy('created_at')->orderBy('id')->get();
        if ($only !== []) {
            $unknown = array_diff($only, $tenants->pluck('id')->all());
            if ($unknown !== []) {
                $this->components->error('Unknown tenant id(s): '.implode(', ', $unknown).'. Nothing was done.');

                return self::FAILURE;
            }
            $tenants = $tenants->whereIn('id', $only)->values();
        }

        $this->components->info($apply
            ? 'APPLYING: inserting missing new reminder templates (one transaction per tenant).'
            : 'DRY RUN: nothing is written. Add --apply to insert.');

        $rows = [];
        $failed = [];
        $totals = ['original' => 0, 'present' => 0, 'insert' => 0, 'inserted' => 0];
        $notes = [];

        foreach ($tenants as $tenant) {
            try {
                $report = $templates->provisionNewReminders($tenant, $apply);
            } catch (Throwable $e) {
                $failed[] = $tenant->id;
                $rows[] = [$tenant->id, '-', '-', '-', '-', 'FAILED (rolled back): '.class_basename($e)];
                $this->components->error("Tenant {$tenant->id} failed and was rolled back: ".$this->describeFailure($e));

                continue;
            }

            $totals['original'] += $report['original_rows'];
            $totals['present'] += $report['new_already_present'];
            $totals['insert'] += $report['to_insert'];
            $totals['inserted'] += $report['inserted'];

            $flags = [];
            if ($report['missing_originals'] !== []) {
                $flags[] = count($report['missing_originals']).' original row(s) missing (reported, NOT recreated)';
                $notes[] = "{$tenant->id} missing originals: ".implode(', ', $report['missing_originals']);
            }
            if ($report['duplicates'] !== []) {
                $flags[] = count($report['duplicates']).' duplicate(s)';
                $notes[] = "{$tenant->id} duplicates: ".implode(', ', $report['duplicates']);
            }
            if ($report['unexpected'] !== []) {
                $flags[] = count($report['unexpected']).' unexpected row(s)';
                $notes[] = "{$tenant->id} unexpected: ".implode(' | ', $report['unexpected']);
            }

            $rows[] = [
                $tenant->id,
                $report['original_rows'].'/14',
                $report['new_already_present'].'/22',
                $report['to_insert'],
                $apply ? $report['inserted'] : '-',
                $flags === [] ? 'ok' : implode('; ', $flags),
            ];
        }

        $this->table(['Tenant', 'Original rows', 'New already present', $apply ? 'Planned inserts' : 'Would insert', 'Inserted', 'State'], $rows);

        foreach ($notes as $note) {
            $this->components->warn($note);
        }

        $this->line(sprintf(
            'Tenants: %d | original rows seen: %d | new rows already present: %d | %s: %d%s',
            $tenants->count(),
            $totals['original'],
            $totals['present'],
            $apply ? 'inserted' : 'would insert',
            $apply ? $totals['inserted'] : $totals['insert'],
            $failed === [] ? '' : ' | FAILED tenants: '.count($failed),
        ));
        $this->line('No existing row was updated, and no original template was recreated.');

        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * What a failed tenant's line may say: the exception class and, for a database error, its SQLSTATE code, and
     * nothing else. The message of a database error carries the SQL, the bound values (template text) and, on
     * PostgreSQL, the failing row; the message of any other exception is not known to be free of data either, so
     * no exception message is ever printed.
     */
    private function describeFailure(Throwable $e): string
    {
        $class = class_basename($e);

        if (! $e instanceof QueryException) {
            return "{$class} (details withheld)";
        }

        $sqlState = $this->sqlState($e);

        return $sqlState === null ? "{$class} (database error)" : "{$class} (SQLSTATE {$sqlState})";
    }

    /** The five-character SQLSTATE of a database error, or null when the driver gave none (or something else). */
    private function sqlState(QueryException $e): ?string
    {
        $previous = $e->getPrevious();
        $state = $e->errorInfo[0] ?? ($previous instanceof PDOException ? ($previous->errorInfo[0] ?? null) : null);

        return is_string($state) && preg_match('/^[0-9A-Z]{5}$/', $state) === 1 ? $state : null;
    }
}
