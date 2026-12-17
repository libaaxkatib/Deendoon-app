# Deendoon — WhatsApp / SMS message templates (reminders)

The templates a user picks in **Send Reminder** (WhatsApp / SMS preview) and in Document Share. They are rows of
`message_templates` (per tenant, per channel) and are **not** the scheduled-reminder system (`reminders`,
`reminders:fire-due`) or the debt recovery stages: nothing in this document changes either.

## The 18 default templates

Shown in this order everywhere (the API returns them in this order and each carries a `sort_order` of 10, 20 … 180):

| # | Name | | # | Name |
|---|---|---|---|---|
| 1 | First Reminder | | 10 | Tenth Reminder |
| 2 | Second Reminder | | 11 | Eleventh Reminder |
| 3 | Third Reminder | | 12 | Twelfth Reminder |
| 4 | Fourth Reminder | | 13 | Thirteenth Reminder |
| 5 | Fifth Reminder | | 14 | Fourteenth Reminder |
| 6 | Sixth Reminder | | 15 | **Last Reminder** (separate; not replaced by the Fourteenth) |
| 7 | Seventh Reminder | | 16 | Meeting Request |
| 8 | Eighth Reminder | | 17 | Phone Call Follow-up |
| 9 | Ninth Reminder | | 18 | Promise to Pay Confirmation |

Each name exists once per channel (WhatsApp and SMS, identical text): **36 rows per tenant**. The original seven
(1–3 and 15–18) are unchanged; 4–14 are the eleven added reminders.

Every message starts with `Walaal {customer_name},`, uses only `{customer_name}`, `{amount_due}`, `{due_date}` and
`{company_name}`, and ends with `Mahadsanid,` / `{company_name}` (the company name is never hard-coded). The later
reminders (the Tenth to the Fourteenth) include the owner-approved wording about further steps, legal action and
service suspension; they are general defaults for every tenant. The approved text lives in
`MessageTemplateService::newReminderTemplates()`; do not edit it without the owner's approval.

The order is defined in code (`MessageTemplateService::SEQUENCE`), not by a database column. A template outside the
sequence (a future custom one) is listed after the 18, by name, with `sort_order: null`.

## How tenants get them

There are exactly three provisioning paths. All are **insert-only**: for a tenant + channel + name that already exists
nothing is done and the body is never updated, so a customized message can not be overwritten (the earlier code
re-wrote bodies whenever the seeder ran).

| Who | How | What they get |
|---|---|---|
| **A new tenant** (registration, including Google registration), in every environment, production included | `MessageTemplateService::provisionDefaults()`, called by `AuthController` | All 18 templates in both channels: 36 rows. |
| **An existing tenant** | the `message-templates:provision-new-reminders` command (below) | Only the eleven new reminders: 22 rows. Never updates a row, never recreates a missing original (it reports it), adds nothing the second time. |
| **A development database** (a tenant that has no template at all) | `MessageTemplateSeeder` (`db:seed`) | All 18, but **only for a tenant with no template row**. A tenant that has any template is left exactly as it is. |

No migration inserts template rows, and no scheduler runs the command.

### The seeder can not provision existing tenants (and does nothing in production)

`DatabaseSeeder` calls `MessageTemplateSeeder`, and the repository's Dockerfile names `migrate && db:seed` as the
suggested release hook, so a comment was not considered enough protection. Two independent guards live **inside the
seeder**, so they also cover `db:seed --class=MessageTemplateSeeder`:

1. In the production environment it does nothing at all. It prints a warning and returns (it does not fail, so a release
   hook still finishes its other seeders).
2. In any other environment it only provisions a tenant that has no template row at all
   (`provisionDefaultsIfUnprovisioned()`). A tenant that has any template, such as every tenant that existed before the
   11 new reminders, does not receive the new reminders, has no missing original recreated, and has no body changed.

The guard does not affect registration: new tenants are provisioned by `AuthController`, not by the seeder, in
production too (tests cover normal and Google registration in the production environment).
### The command

```
php artisan message-templates:provision-new-reminders              # dry run (the default): reports, writes nothing
php artisan message-templates:provision-new-reminders --dry-run    # the same, explicitly
php artisan message-templates:provision-new-reminders --apply      # inserts the missing rows
php artisan message-templates:provision-new-reminders --apply --tenant=<tenant id> [--tenant=<tenant id> ...]
```

Per tenant it reports: original rows found (of 14), new rows already present (of 22), rows it would insert / did
insert, and any anomaly (a missing original template, a duplicate name, an unexpected channel or extra template name:
reported, never "repaired"). It prints tenant ids and counts only, never a business name, customer data or message
text. With `--apply` each tenant is processed in a transaction of its own under the tenant lock (see Concurrency below):
a failure rolls back that tenant alone, is reported, the remaining tenants still run, and the command exits non-zero.
`--apply` and `--dry-run` together are refused.

Suggested production sequence (each step needs the owner's approval): dry run → read the report → `--apply` → dry run
again (it must report `would insert: 0`) → check that the original seven bodies are unchanged.


### Concurrency: what is serialized and what is not

Every provisioning write (`provisionDefaults()`, `provisionDefaultsIfUnprovisioned()` and the command with `--apply`)
runs in a transaction that first locks **that tenant's row** (`SELECT ... FOR UPDATE`). For one tenant these paths
therefore run one after the other, and the second sees the rows the first committed. Only that tenant is locked, so
other tenants and unrelated work are not blocked; something that needs a lock on the same tenant row (an update of the
tenant's profile, an insert that references it) waits for the few milliseconds the transaction lasts.

What the lock does **not** do:

- It does not serialize every possible writer. Anything that inserts into `message_templates` without taking the lock
  (a raw SQL statement, a manual fix-up, future code) is not held back.
- The dry run takes no lock (it only reads).
- **No unique database index enforces `(tenant_id, channel, name)`.** If a writer that does not take the lock runs at the
  same moment, a duplicate row can still be created.

Each insert also re-checks that its row is absent immediately before inserting, which narrows that window but does not
close it. A duplicate, if one ever appears, is shown by the dry run ("duplicates"). A unique index on
`(tenant_id, channel, name)` is the robust long-term safeguard; it remains a possible **separate migration**, to be added
only after a read-only duplicate audit of production (the audit of 2026-12-15 found none). Until then the protection is
the lock above, and that the lock only works between code paths that use it.

**Verified on PostgreSQL 18.7** (2026-12-15, disposable scratch database; details in
`Reminder_Templates_PostgreSQL_Test_Plan.md`): with a row lock held on a tenant, two `--apply` processes and a
`provisionDefaults()` call for that tenant queued behind it (`pg_stat_activity` showed `Lock/transactionid` and
`Lock/tuple` waits, `pg_locks` showed the ungranted requests and `pgrowlocks` the held `For Update` lock) and then ran
one after the other: one inserted the 22 rows, the others found them and inserted none, with no duplicate. A different,
unlocked tenant was not blocked (it finished in 2.6 s while the first was locked).

**Also observed, and important:** a writer that takes *no* lock is not turned away. An unlocked raw `INSERT` for that
tenant waits while the lock is held (an insert that references the tenant needs a foreign-key lock on the same row), but
once the lock holder commits it proceeds and **did create a duplicate** `(tenant, channel, name)` row. The next dry run
reported it ("1 duplicate(s)"); nothing repairs it. So the lock protects the three code paths from each other, nothing
more, and only a unique index would stop a duplicate from any writer.
## Not done on purpose

- **No unique index** on `(tenant_id, channel, name)` and no migration of any kind. Production has no such index today.
  It would be a separate, separately approved migration after a read-only duplicate audit (see Concurrency above).
- **No screen or API to create or edit templates.**
- **No verification on any other PostgreSQL version or on production-sized data.** The template tests and the scenarios
  were run on PostgreSQL 18.7 (see `Reminder_Templates_PostgreSQL_Test_Plan.md` for the results); nothing was run against
  production.
