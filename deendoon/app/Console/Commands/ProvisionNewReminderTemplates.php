<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\MessageTemplateService;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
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
 *    message text is ever printed.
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
                // Never the SQL: a query exception's message carries the bound values (template text).
                $reason = $e instanceof QueryException ? ($e->getPrevious()?->getMessage() ?? 'database error') : $e->getMessage();
                $this->components->error("Tenant {$tenant->id} failed and was rolled back: ".class_basename($e).': '.mb_substr($reason, 0, 160));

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
}
