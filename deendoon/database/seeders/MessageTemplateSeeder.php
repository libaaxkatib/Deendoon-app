<?php

namespace Database\Seeders;

use App\Models\Tenant;
use App\Services\MessageTemplateService;
use Illuminate\Database\Seeder;

/**
 * Deendoon V1 Reminder Workflow Update — gives the default WhatsApp/SMS
 * templates (Somali, 18 names) to a tenant that has none. It exists for local
 * and development databases, e.g. the tenant `DatabaseSeeder` creates.
 *
 * Two independent protections keep it from touching tenants that matter:
 *
 *  1. It does NOTHING in the production environment. `db:seed` runs every
 *     seeder, and this repository's Dockerfile names `migrate && db:seed` as
 *     the suggested release hook; a general seed must never provision
 *     templates in production. The guard is here, inside the seeder, so
 *     `db:seed --class=MessageTemplateSeeder` is covered too.
 *  2. Wherever it does run, it only provisions a tenant that has NO template
 *     row at all (`provisionDefaultsIfUnprovisioned()`). A tenant that has
 *     any template, such as every tenant that existed before the 11 new
 *     reminders, is left exactly as it is: it does not receive the new
 *     reminders (that is the job of the dedicated, dry-run-first
 *     `message-templates:provision-new-reminders` command) and a missing
 *     original template is not recreated. Provisioning is insert-only, so an
 *     existing body is never overwritten either.
 *
 * New tenants do not depend on this seeder: registration provisions all 18
 * templates itself (`AuthController`, through
 * `MessageTemplateService::provisionDefaults()`), including in production.
 *
 * Resolves `MessageTemplateService` via the `app()` helper rather than
 * constructor injection: `ProductionReadinessTest` deliberately
 * instantiates `DatabaseSeeder` directly (`new DatabaseSeeder`, bypassing
 * the container) to test its own safety guard in isolation, and Laravel's
 * `Seeder::resolve()` only container-resolves child seeders when a
 * container was explicitly set on the parent — otherwise it falls back to
 * a bare `new $class`, which can't satisfy a constructor dependency.
 */
class MessageTemplateSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            // A warning, not an exception: a release hook running `db:seed` must still finish its other seeders.
            $this->command?->warn('MessageTemplateSeeder skipped: message templates are never seeded in production. Existing tenants get the new reminders through `php artisan message-templates:provision-new-reminders` (dry run by default).');

            return;
        }

        $messageTemplates = app(MessageTemplateService::class);

        // A block, not an arrow function: the callback of each() must not return a value, because each() stops
        // iterating as soon as it returns false, and provisionDefaultsIfUnprovisioned() returns false for every tenant
        // that already has templates (which would skip all the tenants after it).
        Tenant::query()->each(function (Tenant $tenant) use ($messageTemplates) {
            $messageTemplates->provisionDefaultsIfUnprovisioned($tenant);
        });
    }
}
