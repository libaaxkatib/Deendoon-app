<?php

namespace App\Services;

use App\Enums\MessageChannel;
use App\Models\MessageTemplate;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * docs/Backend_v2.1_UI_Mapping.md §7 (Shared Services) — retrieval; template
 * management (create/edit) is not specified anywhere in the approved
 * documents, so none is built here. The only writes are the default
 * provisioning below.
 *
 * The default collection is 18 templates: the original seven (First, Second,
 * Third and Last Reminder, Meeting Request, Phone Call Follow-up, Promise to
 * Pay Confirmation) and Fourth to Fourteenth Reminder, each stored once per
 * channel, so 36 rows per tenant. They are provisioned by exactly three entry
 * points, all INSERT-ONLY (a row that already exists for a tenant + channel +
 * name is never updated, so a customized body is never overwritten):
 *
 *  - provisionDefaults(): all 18, for a genuinely NEW tenant (registration and
 *    Google registration, AuthController).
 *  - provisionDefaultsIfUnprovisioned(): what MessageTemplateSeeder uses (local
 *    and development databases only). All 18, but ONLY for a tenant that has no
 *    template row at all: a tenant with any template is left exactly as it is,
 *    so a seeder run can neither add the 11 new reminders to an existing tenant
 *    nor recreate a missing original.
 *  - provisionNewReminders(): for EXISTING tenants, only the 11 new reminders
 *    (22 rows), through the dry-run-first `message-templates:provision-new-reminders`
 *    command. Missing originals are reported, never recreated.
 *
 * Concurrency: each of the three writes inside a transaction that first locks
 * the tenant's row (SELECT ... FOR UPDATE), so two of them for the SAME tenant
 * run one after the other and the second sees the first's rows. That is the
 * whole protection: the database has no unique index on (tenant_id, channel,
 * name), so anything that inserts into message_templates WITHOUT this lock (raw
 * SQL, future code, a manual fix-up) could still create a duplicate. The
 * dry run takes no lock (it reads only).
 *
 * Display order is defined here (SEQUENCE), not by the name: the list the API
 * returns is in the approved sequence and each item carries its `sort_order`.
 */
class MessageTemplateService
{
    /**
     * The approved display sequence of the 18 default templates. A template's
     * `sort_order` is its position times ten; a name that is not listed (a
     * future custom template) sorts after these, by name.
     */
    public const SEQUENCE = [
        'First Reminder',
        'Second Reminder',
        'Third Reminder',
        'Fourth Reminder',
        'Fifth Reminder',
        'Sixth Reminder',
        'Seventh Reminder',
        'Eighth Reminder',
        'Ninth Reminder',
        'Tenth Reminder',
        'Eleventh Reminder',
        'Twelfth Reminder',
        'Thirteenth Reminder',
        'Fourteenth Reminder',
        'Last Reminder',
        'Meeting Request',
        'Phone Call Follow-up',
        'Promise to Pay Confirmation',
    ];

    /** The seven templates that existed before the expansion: never changed, never recreated for an existing tenant. */
    public const ORIGINAL_NAMES = [
        'First Reminder',
        'Second Reminder',
        'Third Reminder',
        'Last Reminder',
        'Meeting Request',
        'Phone Call Follow-up',
        'Promise to Pay Confirmation',
    ];

    /** The eleven reminders added by the expansion, in sequence. */
    public const NEW_REMINDER_NAMES = [
        'Fourth Reminder',
        'Fifth Reminder',
        'Sixth Reminder',
        'Seventh Reminder',
        'Eighth Reminder',
        'Ninth Reminder',
        'Tenth Reminder',
        'Eleventh Reminder',
        'Twelfth Reminder',
        'Thirteenth Reminder',
        'Fourteenth Reminder',
    ];

    public static function sortOrderFor(string $name): ?int
    {
        $position = array_search($name, self::SEQUENCE, true);

        return $position === false ? null : ($position + 1) * 10;
    }

    /**
     * In the approved sequence (see SEQUENCE), not alphabetical; names outside
     * it follow, by name. Both channels of a name stay together.
     */
    public function forChannel(?MessageChannel $channel = null): Collection
    {
        $query = MessageTemplate::query();

        if ($channel !== null) {
            $query->where('channel', $channel->value);
        }

        return $query->orderBy('name')->get()
            ->sort(fn (MessageTemplate $a, MessageTemplate $b) => [self::sortOrderFor($a->name) ?? PHP_INT_MAX, $a->name, $a->channel->value]
                <=> [self::sortOrderFor($b->name) ?? PHP_INT_MAX, $b->name, $b->channel->value])
            ->values();
    }

    /**
     * INSERT-ONLY: for every default template (all 18) and both channels, a
     * row is created only when none exists for that tenant + name + channel.
     * An existing row, customized or not, is never updated. Used at
     * registration, where it gives a NEW tenant all 18 templates in both
     * channels (36 rows). It runs under the tenant lock (see the class
     * comment); inside the registration transaction that lock is on the row
     * the same transaction just created, so it can not block anyone.
     *
     * This method adds the 11 new reminders to a tenant that lacks them, so it
     * is for new tenants only. Existing tenants get them through
     * provisionNewReminders(); the seeder uses provisionDefaultsIfUnprovisioned().
     *
     * `tenant_id` is set via direct property assignment rather than
     * mass assignment, because `MessageTemplate` deliberately excludes
     * `tenant_id` from its Fillable list (`BelongsToTenant`'s docblock:
     * "tenant_id must never be settable via mass assignment").
     * `withoutGlobalScope('tenant')` guards the lookup in case this is ever
     * called with an authenticated user of a different tenant than `$tenant`.
     */
    public function provisionDefaults(Tenant $tenant): void
    {
        $this->withTenantLock($tenant, function () use ($tenant) {
            foreach ($this->allDefaultTemplates() as $template) {
                foreach ([MessageChannel::WhatsApp, MessageChannel::Sms] as $channel) {
                    $this->insertIfMissing($tenant, $template['name'], $channel, $template['body']);
                }
            }
        });
    }

    /**
     * What MessageTemplateSeeder uses: provisions all 18 templates ONLY for a
     * tenant that has no template row at all (a freshly created development
     * tenant). A tenant that has even one template is left completely
     * untouched: it does not get the 11 new reminders (that is the dedicated
     * command's job, with a dry run) and a missing original is not recreated.
     * The check and the inserts run under the tenant lock.
     *
     * @return bool whether the tenant was provisioned
     */
    public function provisionDefaultsIfUnprovisioned(Tenant $tenant): bool
    {
        return $this->withTenantLock($tenant, function () use ($tenant) {
            if (DB::table('message_templates')->where('tenant_id', $tenant->id)->exists()) {
                return false;
            }

            foreach ($this->allDefaultTemplates() as $template) {
                foreach ([MessageChannel::WhatsApp, MessageChannel::Sms] as $channel) {
                    $this->insertIfMissing($tenant, $template['name'], $channel, $template['body']);
                }
            }

            return true;
        });
    }

    /**
     * For an EXISTING tenant: adds only the 11 new reminders (both channels,
     * 22 rows when none exist). The original seven are never touched, never
     * recreated if missing (they are reported), and an existing row of a new
     * name is left exactly as it is. Nothing is ever updated.
     *
     * Without `$apply` nothing is written: the report says what would happen.
     * With it, the inserts run in one transaction of their own under the tenant
     * lock (shared with the other provisioning paths, see the class comment), so
     * a failure leaves this tenant exactly as it was; the exception is rethrown
     * for the caller to report.
     *
     * Rows are read with the query builder (no enum cast), so an unexpected
     * channel value is reported instead of failing.
     *
     * @return array{tenant_id: string, original_rows: int, missing_originals: list<string>, new_already_present: int, to_insert: int, inserted: int, duplicates: list<string>, unexpected: list<string>}
     */
    public function provisionNewReminders(Tenant $tenant, bool $apply = false): array
    {
        $plan = fn () => $this->planNewReminders($tenant);

        if (! $apply) {
            return $plan()['report'] + ['inserted' => 0];
        }

        return $this->withTenantLock($tenant, function () use ($tenant, $plan) {
            $planned = $plan();
            $inserted = 0;
            $bodies = collect($this->newReminderTemplates())->pluck('body', 'name');

            foreach ($planned['missing'] as [$channel, $name]) {
                $inserted += (int) $this->insertIfMissing($tenant, $name, MessageChannel::from($channel), $bodies[$name]);
            }

            return $planned['report'] + ['inserted' => $inserted];
        });
    }

    /**
     * @return array{report: array{tenant_id: string, original_rows: int, missing_originals: list<string>, new_already_present: int, to_insert: int, duplicates: list<string>, unexpected: list<string>}, missing: list<array{string, string}>}
     */
    private function planNewReminders(Tenant $tenant): array
    {
        $counts = [];
        $unexpected = [];

        foreach (DB::table('message_templates')->where('tenant_id', $tenant->id)->get(['name', 'channel']) as $row) {
            if (! in_array($row->channel, ['whatsapp', 'sms'], true)) {
                $unexpected[] = "unknown channel [{$row->channel}]: {$row->name}";

                continue;
            }
            $counts[$row->channel][$row->name] = ($counts[$row->channel][$row->name] ?? 0) + 1;
        }

        $duplicates = [];
        $originalRows = 0;
        $alreadyPresent = 0;
        $missing = [];
        $missingOriginals = [];

        foreach (['whatsapp', 'sms'] as $channel) {
            foreach ($counts[$channel] ?? [] as $name => $count) {
                if ($count > 1) {
                    $duplicates[] = "{$channel}:{$name} x{$count}";
                }
                if (! in_array($name, self::SEQUENCE, true)) {
                    $unexpected[] = "extra template name [{$name}] ({$channel})";
                }
            }

            foreach (self::ORIGINAL_NAMES as $name) {
                $count = $counts[$channel][$name] ?? 0;
                $originalRows += $count;
                if ($count === 0) {
                    $missingOriginals[] = "{$channel}:{$name}";
                }
            }

            foreach (self::NEW_REMINDER_NAMES as $name) {
                if (($counts[$channel][$name] ?? 0) > 0) {
                    $alreadyPresent++;
                } else {
                    $missing[] = [$channel, $name];
                }
            }
        }

        return [
            'report' => [
                'tenant_id' => (string) $tenant->id,
                'original_rows' => $originalRows,
                'missing_originals' => $missingOriginals,
                'new_already_present' => $alreadyPresent,
                'to_insert' => count($missing),
                'duplicates' => $duplicates,
                'unexpected' => $unexpected,
            ],
            'missing' => $missing,
        ];
    }

    /**
     * Runs $callback in a transaction that has first locked this tenant's row
     * (`SELECT ... FOR UPDATE`; a no-op on SQLite). Every provisioning write
     * goes through here, so for one tenant they run one after the other, and
     * work done by an earlier one is committed and visible to a later one
     * (PostgreSQL READ COMMITTED). Only this tenant's row is locked, so other
     * tenants and unrelated operations are not blocked; operations that need a
     * lock on this same row (an update of the tenant's profile, an insert that
     * references it) wait for the few milliseconds the transaction lasts.
     *
     * @template T
     *
     * @param  \Closure(): T  $callback
     * @return T
     */
    private function withTenantLock(Tenant $tenant, \Closure $callback): mixed
    {
        return DB::transaction(function () use ($tenant, $callback) {
            Tenant::query()->whereKey($tenant->id)->lockForUpdate()->first();

            return $callback();
        });
    }

    /**
     * The only write path of this class: creates the row when none exists for
     * the tenant + name + channel, and does nothing otherwise. There is no
     * update.
     *
     * @return bool whether a row was created
     */
    private function insertIfMissing(Tenant $tenant, string $name, MessageChannel $channel, string $body): bool
    {
        $exists = MessageTemplate::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('name', $name)
            ->where('channel', $channel)
            ->exists();

        if ($exists) {
            return false;
        }

        $model = new MessageTemplate;
        $model->tenant_id = $tenant->id;
        $model->name = $name;
        $model->channel = $channel;
        $model->body = $body;
        $model->save();

        return true;
    }

    /**
     * The 7 approved default templates (Somali). Each body references all
     * four placeholders `MessageRenderingService::renderForReminder()`
     * substitutes ({customer_name}/{amount_due}/{due_date}/{company_name})
     * so no template ever renders partially. Seeded once per channel
     * (whatsapp + sms) with identical body text, matching the approved
     * doc's requirement that the same 7 templates appear under both
     * channel pickers.
     *
     * @return array<int, array{name: string, body: string}>
     */
    private function defaultTemplates(): array
    {
        return [
            [
                'name' => 'First Reminder',
                'body' => "Walaal {customer_name},\n"
                    ."\n"
                    ."Waxaan rajaynaynaa inaad caafimaad qabto.\n"
                    ."\n"
                    ."Waxaan ku xusuusinaynaa in lagugu leeyahay deyn dhan {amount_due}, taas oo lagaa rabay inaad bixiso ugu dambayn {due_date}.\n"
                    ."\n"
                    ."Waxaan si xushmad leh kaaga codsanaynaa inaad bixiso deyntaada.\n"
                    ."\n"
                    ."Haddii ay jirto cabasho ama warbixin dheeraad ah, fadlan nala wadaag sida ugu dhaqsaha badan.\n"
                    ."\n"
                    ."Mahadsanid,\n"
                    .'{company_name}',
            ],
            [
                'name' => 'Second Reminder',
                'body' => "Walaal {customer_name},\n"
                    ."\n"
                    ."Tani waa xasuusintii 2aad. Waxaa lagugu leeyahay deyn dhan {amount_due}, taas oo lagaa rabay inaad bixiso ugu dambayn {due_date}.\n"
                    ."\n"
                    ."Ilaa hadda ma aanan helin lacagtii deynta. Haddii aad qabto caqabado dhinaca lacagta ah, fadlan nala soo xiriir si aan uga wada hadalno qorshe lacag-bixin oo kugu habboon.\n"
                    ."\n"
                    ."Jawaabtaada degdegga ah waxay naga caawinaysaa inaan arrintan si fudud u dhamayno.\n"
                    ."\n"
                    ."Mahadsanid,\n"
                    .'{company_name}',
            ],
            [
                'name' => 'Third Reminder',
                'body' => "Walaal {customer_name},\n"
                    ."\n"
                    ."Inkasta oo aan hore kuugu dirnay xasuusino hore, waxaa kugu taagan lacag dhan {amount_due}, taas oo lagaa rabay inaad bixiso ugu dambayn {due_date}, welina lama bixin.\n"
                    ."\n"
                    ."Waxaan si xushmad leh kaaga codsanaynaa inaad nala soo xiriirto ama aad bixiso deyntaada 2 maalmood gudahood. Haddii ay jirto sabab kaa hor istaagaysa bixinta, fadlan nala wadaag si aan u helno xal ku habboon.\n"
                    ."\n"
                    ."Waxaan rajaynaynaa jawaabtaada sida ugu dhaqsaha badan.\n"
                    ."\n"
                    ."Mahadsanid,\n"
                    .'{company_name}',
            ],
            [
                'name' => 'Last Reminder',
                'body' => "Walaal {customer_name},\n"
                    ."\n"
                    ."Inkasta oo aan hore kuugu soo dirnay xasuusino hore, tani waa xasuusintii ugu dambeysay ee ku saabsan deyntaada oo dhan {amount_due}, taas oo lagaa rabay inaad bixiso ugu dambayn {due_date}.\n"
                    ."\n"
                    ."Waxaan dhowr jeer isku daynay inaan kula xiriirno fariimo iyo wicitaanno, balse kama aanan helin wax jawaab ah. Fadlan nala soo xiriir ama bixi deyntaada 7 maalmood gudahood.\n"
                    ."\n"
                    ."Haddii aan jawaab kaa helin muddadaas, {company_name} wuxuu go'aansan karaa inuu kiiska u gudbiyo habab kale oo sharci waafaqsan.\n"
                    ."\n"
                    ."Mahadsanid,\n"
                    .'{company_name}',
            ],
            [
                'name' => 'Meeting Request',
                // Original approved text referenced a phone-number
                // placeholder ({phone_number}); dropped because
                // MessageRenderingService only substitutes
                // {customer_name}/{amount_due}/{due_date}/{company_name} —
                // confirmed with the Product Owner before seeding.
                'body' => "Walaal {customer_name},\n"
                    ."\n"
                    ."Waxaan jeclaan lahayn inaan kulan kula yeelanno si aan uga wada hadalno deyntaada oo dhan {amount_due}, taas oo lagaa rabay inaad bixiso ugu dambayn {due_date}, si aan u helno xal ku habboon labada dhinac.\n"
                    ."\n"
                    ."Fadlan noo sheeg waqtiga kugu habboon.\n"
                    ."\n"
                    ."Waxaan rajaynaynaa wada-shaqeyn wanaagsan.\n"
                    ."\n"
                    ."Mahadsanid,\n"
                    .'{company_name}',
            ],
            [
                'name' => 'Phone Call Follow-up',
                'body' => "Walaal {customer_name},\n"
                    ."\n"
                    ."Waxaan isku daynay inaan telefoon kugula xiriirno, waxaana kugu taagan deyn dhan {amount_due}, taas oo lagaa rabay inaad bixiso ugu dambayn {due_date}, laakiin kuma aanan helin.\n"
                    ."\n"
                    ."Fadlan nala soo xiriir marka kuugu horreysa si aan uga wada hadalno arrintan.\n"
                    ."\n"
                    ."Mahadsanid,\n"
                    .'{company_name}',
            ],
            [
                'name' => 'Promise to Pay Confirmation',
                'body' => "Walaal {customer_name},\n"
                    ."\n"
                    ."Waad ku mahadsan tahay xaqiijinta ballantaada.\n"
                    ."\n"
                    ."Sida aan ku heshiinnay, waxaad ballan qaaday inaad bixiso {amount_due} taariikhda {due_date}.\n"
                    ."\n"
                    ."Waxaan rajaynaynaa inaad u fuliso ballantaas waqtigeeda.\n"
                    ."\n"
                    ."Mahadsanid,\n"
                    .'{company_name}',
            ],
        ];
    }

    /**
     * All 18 default templates: the original seven (unchanged) followed by the
     * eleven added by the expansion. Provisioning order is irrelevant to
     * display: SEQUENCE decides that.
     *
     * @return array<int, array{name: string, body: string}>
     */
    private function allDefaultTemplates(): array
    {
        return [...$this->defaultTemplates(), ...$this->newReminderTemplates()];
    }

    /**
     * The 11 reminders added to the original seven: Fourth to Fourteenth
     * Reminder, general Deendoon defaults for every tenant (the later ones
     * include the approved legal-action and service-suspension wording).
     * Same structure as the originals: they start with `Walaal {customer_name},`,
     * use only the four supported placeholders and end with
     * `Mahadsanid,` / `{company_name}`. The company is never hard-coded.
     * The wording is the project owner's approved text and must not be
     * edited without the owner's approval.
     *
     * @return array<int, array{name: string, body: string}>
     */
    private function newReminderTemplates(): array
    {
        return [
            [
                'name' => 'Fourth Reminder',
                'body' => "Walaal {customer_name},\n"
                    ."\n"
                    ."Waxaan rajaynaynaa inaad caafimaad qabto.\n"
                    ."\n"
                    ."Waxaan ku xusuusinaynaa in lagugu leeyahay deyn dhan {amount_due}, taas oo lagaa rabay inaad bixiso ugu dambayn {due_date}.\n"
                    ."\n"
                    ."Waxaan qiimaynaynaa macaamilnimada iyo wada shaqaynta naga dhexeysa, waxaana si xushmad leh kaaga codsanaynaa inaad bixiso deyntaada si xiriirkeenna ganacsi u sii ahaado mid wanaagsan.\n"
                    ."\n"
                    ."Mahadsanid,\n"
                    .'{company_name}',
            ],
            [
                'name' => 'Fifth Reminder',
                'body' => "Walaal {customer_name},\n"
                    ."\n"
                    ."Waxaan ku xusuusinaynaa in la gaaray waqtigii lacag-bixinta deyntaada oo dhan {amount_due}, taas oo ku beegan {due_date}.\n"
                    ."\n"
                    ."Waxaan kaa codsanaynaa inaad bixiso lacagta kugu waajibka ah, ama aad nala soo xiriirto haddii aad u baahan tahay faahfaahin dheeraad ah oo ku saabsan lacagta lagugu leeyahay.\n"
                    ."\n"
                    ."Mahadsanid,\n"
                    .'{company_name}',
            ],
            [
                'name' => 'Sixth Reminder',
                'body' => "Walaal {customer_name},\n"
                    ."\n"
                    ."Waxaa weli kugu taagan deyn dhan {amount_due}, taas oo lagaa rabay inaad bixiso ugu dambayn {due_date}.\n"
                    ."\n"
                    ."Deyntu waa masuuliyad u baahan in laga dhabeeyo. Waxaan kaa codsanaynaa inaadan dib u dhigin bixinteeda, isla markaana aad ilaaliso xuquuqda shirkadda iyo waajibaadka macaamilnimo.\n"
                    ."\n"
                    ."Fadlan qaado tallaabo aad ku bixinayso deyntaada.\n"
                    ."\n"
                    ."Mahadsanid,\n"
                    .'{company_name}',
            ],
            [
                'name' => 'Seventh Reminder',
                'body' => "Walaal {customer_name},\n"
                    ."\n"
                    ."Inkasta oo aan hore kuula soo xiriirnay, haddana weli waxaa kugu taagan deyn dhan {amount_due}, taas oo lagaa rabay inaad bixiso ugu dambayn {due_date}.\n"
                    ."\n"
                    ."Ilaa hadda ma aanan helin jawaab ama qorshe cad oo ku saabsan bixinta deyntan.\n"
                    ."\n"
                    ."Waxaan kaa codsanaynaa inaad arrintan si dhab ah u qaadato. Fadlan nala soo xiriir oo noo caddee goorta aad bixinayso deynta.\n"
                    ."\n"
                    ."Mahadsanid,\n"
                    .'{company_name}',
            ],
            [
                'name' => 'Eighth Reminder',
                'body' => "Walaal {customer_name},\n"
                    ."\n"
                    ."Waxaa kugu taagan deyn dhan {amount_due}, taas oo waqtigii bixinteedu ahaa {due_date}.\n"
                    ."\n"
                    ."Haddii ay jiraan duruufo dhaqaale ama caqabado kaa hor istaagaya bixinta deynta, waxaan diyaar u nahay inaan kula hadalno oo aan xal macquul ah ka gaarno.\n"
                    ."\n"
                    ."Waxaan kaa codsanaynaa inaad nala wadaagto xaaladdaada, si aan uga wada shaqayno xalinta arrintan.\n"
                    ."\n"
                    ."Mahadsanid,\n"
                    .'{company_name}',
            ],
            [
                'name' => 'Ninth Reminder',
                'body' => "Walaal {customer_name},\n"
                    ."\n"
                    ."Waxaa weli lagugu leeyahay deyn dhan {amount_due}, taas oo lagaa rabay inaad bixiso ugu dambayn {due_date}.\n"
                    ."\n"
                    ."Haddii aadan awoodin inaad deynta oo dhan hal mar bixiso, waxaad bilaabi kartaa inaad qayb-qayb u bixiso.\n"
                    ."\n"
                    ."Lacag yar oo joogto ah ayaa ka wanaagsan ballanqaad aan ficil lahayn. Fadlan nala soo wadaag qorshahaaga bixineed si aan heshiis cad uga gaarno.\n"
                    ."\n"
                    ."Mahadsanid,\n"
                    .'{company_name}',
            ],
            [
                'name' => 'Tenth Reminder',
                'body' => "Walaal {customer_name},\n"
                    ."\n"
                    ."Waxaan ku wargelinaynaa in deynta kugu taagan oo dhan {amount_due} ay muddo soo daahday, iyadoo waqtigii bixintu ahaa {due_date}.\n"
                    ."\n"
                    ."Inkastoo aan hore kuu soo xusuusinay, haddana weli xal kama gaarin bixinta deyntan.\n"
                    ."\n"
                    ."Haddii aadan bixin deynta ama nala soo wadaagin qorshe rasmi ah oo bixineed, waxaa dhici karta in shirkaddu qaaddo tallaabooyin dheeraad ah oo lagu soo ceshanayo xuquuqdeeda.\n"
                    ."\n"
                    ."Fadlan arrintan si degdeg ah uga jawaab.\n"
                    ."\n"
                    ."Mahadsanid,\n"
                    .'{company_name}',
            ],
            [
                'name' => 'Eleventh Reminder',
                'body' => "Walaal {customer_name},\n"
                    ."\n"
                    ."Waxaan ku ogeysiinaynaa in deynta kugu taagan oo dhan {amount_due}, oo waqtigii bixinteedu ahaa {due_date}, aan weli la bixin.\n"
                    ."\n"
                    ."Haddii aan deynta lagu bixin muddada laguu qabtay ama aan nala soo gaarin qorshe rasmi ah oo bixineed, shirkaddu waxay tixgelin kartaa inay kiiska u gudbiso hay'adaha sharciga ee awoodda u leh, iyadoo la raacayo habraacyada sharciga.\n"
                    ."\n"
                    ."Waxaan weli ku siinaynaa fursad aad arrintan ku xalliso adigoo si toos ah nala soo xiriiraya.\n"
                    ."\n"
                    ."Mahadsanid,\n"
                    .'{company_name}',
            ],
            [
                'name' => 'Twelfth Reminder',
                'body' => "Walaal {customer_name},\n"
                    ."\n"
                    ."Deynta kugu taagan oo dhan {amount_due} weli lama bixin, inkastoo waqtigii bixinteedu ahaa {due_date}.\n"
                    ."\n"
                    ."Waxaan marar badan isku daynay inaan kula soo xiriirno si aan arrintan xal uga gaarno, balse weli ma helin jawaab cad.\n"
                    ."\n"
                    ."Waxaan kaa codsanaynaa inaad nala soo xiriirto ka hor inta aan la qaadin tallaabooyin kale oo ku saabsan soo celinta deynta.\n"
                    ."\n"
                    ."Mahadsanid,\n"
                    .'{company_name}',
            ],
            [
                'name' => 'Thirteenth Reminder',
                'body' => "Walaal {customer_name},\n"
                    ."\n"
                    ."Waxaan ku xusuusinaynaa in deyn dhan {amount_due} ay weli kugu maqan tahay, taas oo waqtigii bixinteedu ahaa {due_date}.\n"
                    ."\n"
                    ."Bixinta deynta iyo ilaalinta heshiiska macaamilnimo waa waajib. Haddii deynta aan lagu bixin muddada laguu qabtay, shirkaddu waxay dib u qiimeyn kartaa sii wadidda adeegga iyo heshiiska, waxaana dhici karta in adeegga la hakiyo ama heshiiska la soo afjaro, iyadoo la raacayo heshiiska iyo habraacyada khuseeya.\n"
                    ."\n"
                    ."Fadlan nala soo xiriir si arrintan looga gaaro xal ka hor inta aysan heerkaas gaarin.\n"
                    ."\n"
                    ."Mahadsanid,\n"
                    .'{company_name}',
            ],
            [
                'name' => 'Fourteenth Reminder',
                'body' => "Walaal {customer_name},\n"
                    ."\n"
                    ."Tani waa ogeysiiska ugu dambeeya ee ku saabsan deynta kugu maqan oo dhan {amount_due}, taas oo lagaa rabay inaad bixiso ugu dambayn {due_date}.\n"
                    ."\n"
                    ."Inkasta oo shirkaddu ku siisay waqti iyo fursado badan oo aad ku bixin karto, haddana weli ma jirto xal cad.\n"
                    ."\n"
                    ."Haddii aadan deynta ku bixin muddada kama dambaysta ah ee laguu qabtay ama aadan nala soo xiriirin si aad u soo gudbiso qorshe bixineed, shirkaddu waxay bilaabi kartaa habraacyada rasmiga ah ee soo celinta deynta, oo ay ku jiraan tallaabo sharciyeed.\n"
                    ."\n"
                    ."Fadlan arrintan si degdeg ah uga jawaab.\n"
                    ."\n"
                    ."Mahadsanid,\n"
                    .'{company_name}',
            ],
        ];
    }
}
