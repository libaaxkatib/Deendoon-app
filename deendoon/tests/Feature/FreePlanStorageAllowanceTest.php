<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerAttachment;
use App\Models\Debt;
use App\Models\Invoice;
use App\Models\StorageAddon;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Services\DocumentService;
use App\Services\StorageAddonService;
use Database\Seeders\RoleSeeder;
use Database\Seeders\SubscriptionPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Final storage policy: the Free Plan keeps 10 GB (same as Trial), the paid
 * plans keep 25 / 50 / 100 GB. Pins the seeded values and that the allowance
 * the upload gate enforces, the Storage screen and the Documents usage card
 * all report is "base plan + active Storage Add-ons" — and that reaching it
 * only blocks new uploads: existing files stay viewable, deletable, and are
 * never removed automatically.
 */
class FreePlanStorageAllowanceTest extends TestCase
{
    use RefreshDatabase;

    private const GB = 1024 ** 3;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->seed(SubscriptionPlanSeeder::class);
        Storage::fake('local');
    }

    private function plan(string $name): SubscriptionPlan
    {
        return SubscriptionPlan::where('name', $name)->firstOrFail();
    }

    private function tenantOn(string $planName, string $businessName = 'Acme Co'): Tenant
    {
        $tenant = Tenant::create(['business_name' => $businessName]);
        TenantSubscription::factory()->for($tenant, 'tenant')->for($this->plan($planName), 'plan')->active()->create();

        return $tenant;
    }

    private function addon(Tenant $tenant, string $status, int $gb = 10): StorageAddon
    {
        return StorageAddon::factory()->for($tenant, 'tenant')->create([
            'storage_package' => $gb.'gb',
            'storage_size' => $gb,
            'status' => $status,
        ]);
    }

    private function useBytes(Tenant $tenant, int $bytes): void
    {
        $customer = Customer::factory()->for($tenant, 'tenant')->create();
        $debt = Debt::factory()->for($tenant, 'tenant')->for($customer, 'customer')->create();
        Invoice::factory()->for($tenant, 'tenant')->for($debt, 'debt')->create(['file_size' => $bytes]);
    }

    private function actingAsOwner(Tenant $tenant): User
    {
        $user = User::factory()->create();
        $user->tenant()->associate($tenant);
        $user->save();
        $user->assignRole('admin');

        $this->withHeader('Authorization', 'Bearer '.$user->createToken('test')->plainTextToken);

        return $user;
    }

    private function uploadIsRefused(Tenant $tenant): bool
    {
        try {
            app(DocumentService::class)->assertCanUpload($tenant);

            return false;
        } catch (HttpResponseException $e) {
            $this->assertSame(422, $e->getResponse()->getStatusCode());

            return true;
        }
    }

    // --- Seeded configuration ---

    public function test_the_free_plan_is_seeded_with_exactly_10_gb_and_its_other_limits_are_unchanged(): void
    {
        $free = $this->plan('Free');

        $this->assertSame(10, $free->storage_limit);
        $this->assertSame(2, $free->customer_limit);
        $this->assertEquals(0, $free->monthly_price);
        $this->assertFalse($free->analytics_enabled);
        $this->assertTrue($free->active);
    }

    public function test_every_other_plans_storage_allowance_and_pricing_is_unchanged(): void
    {
        $expected = [
            'Trial' => ['storage' => 10, 'price' => 0, 'customers' => null],
            'Small Business' => ['storage' => 25, 'price' => 5, 'customers' => 110],
            'Medium Business' => ['storage' => 50, 'price' => 8, 'customers' => 250],
            'Corporate' => ['storage' => 100, 'price' => 20, 'customers' => null],
        ];

        foreach ($expected as $name => $values) {
            $plan = $this->plan($name);
            $this->assertSame($values['storage'], $plan->storage_limit, "$name storage_limit");
            $this->assertEquals($values['price'], $plan->monthly_price, "$name monthly_price");
            $this->assertSame($values['customers'], $plan->customer_limit, "$name customer_limit");
        }

        $this->assertSame(5, SubscriptionPlan::count());
    }

    public function test_reseeding_restores_the_free_plan_to_10_gb_without_duplicating_it(): void
    {
        SubscriptionPlan::where('name', 'Free')->update(['storage_limit' => 2]);

        $this->seed(SubscriptionPlanSeeder::class);

        $this->assertSame(1, SubscriptionPlan::where('name', 'Free')->count());
        $this->assertSame(10, $this->plan('Free')->storage_limit);
        $this->assertSame(25, $this->plan('Small Business')->storage_limit);
    }

    // --- Allowance = base plan + active add-ons ---

    public function test_a_free_plan_business_has_a_10_gb_allowance(): void
    {
        $tenant = $this->tenantOn('Free');
        $service = app(StorageAddonService::class);

        $this->assertSame(10, $service->totalStorageAllowance($tenant));
        $this->assertSame(['base_gb' => 10, 'addon_gb' => 0, 'total_gb' => 10], $service->allowanceBreakdown($tenant));
    }

    public function test_active_addons_are_added_to_the_base_but_other_statuses_are_not(): void
    {
        $tenant = $this->tenantOn('Free');
        $this->addon($tenant, 'active', 10);
        $this->addon($tenant, 'active', 25);
        foreach (['pending', 'rejected', 'cancelled', 'expired'] as $status) {
            $this->addon($tenant, $status, 100);
        }

        $service = app(StorageAddonService::class);

        $this->assertSame(45, $service->totalStorageAllowance($tenant));
        $this->assertSame(['base_gb' => 10, 'addon_gb' => 35, 'total_gb' => 45], $service->allowanceBreakdown($tenant));
    }

    public function test_paid_plan_allowances_are_unaffected(): void
    {
        $service = app(StorageAddonService::class);

        foreach (['Small Business' => 25, 'Medium Business' => 50, 'Corporate' => 100, 'Trial' => 10] as $name => $gb) {
            $tenant = $this->tenantOn($name, "$name Co");
            $this->assertSame($gb, $service->totalStorageAllowance($tenant), $name);
        }

        $small = $this->tenantOn('Small Business', 'Small With Addon');
        $this->addon($small, 'active', 25);
        $this->assertSame(50, $service->totalStorageAllowance($small));
    }

    public function test_a_business_with_no_subscription_record_resolves_to_the_free_plans_10_gb(): void
    {
        // Existing behaviour (SubscriptionService::currentPlan): no subscription row => the plan named "Free".
        $tenant = Tenant::create(['business_name' => 'No Subscription Co']);

        $this->assertSame(10, app(StorageAddonService::class)->totalStorageAllowance($tenant));
    }

    // --- Upload enforcement ---

    public function test_the_upload_gate_allows_uploads_below_10_gb_and_blocks_at_10_gb(): void
    {
        $tenant = $this->tenantOn('Free');

        $this->useBytes($tenant, 10 * self::GB - 1);
        $this->assertFalse($this->uploadIsRefused($tenant), 'just under 10 GB is still allowed');

        $this->useBytes($tenant, 1);
        $this->assertTrue($this->uploadIsRefused($tenant), 'at 10 GB uploads are refused');
    }

    public function test_an_active_addon_lifts_the_limit_and_pending_ones_do_not(): void
    {
        $tenant = $this->tenantOn('Free');
        $this->useBytes($tenant, 10 * self::GB);
        $this->addon($tenant, 'pending', 100);

        $this->assertTrue($this->uploadIsRefused($tenant), 'a pending request grants nothing');

        $this->addon($tenant, 'active', 10);
        $this->assertFalse($this->uploadIsRefused($tenant), '10 GB used of 10 + 10 GB');

        $this->useBytes($tenant, 10 * self::GB);
        $this->assertTrue($this->uploadIsRefused($tenant), '20 GB used of 20 GB');
    }

    public function test_an_http_upload_path_is_blocked_at_the_limit_with_the_storage_error_the_app_detects(): void
    {
        $tenant = $this->tenantOn('Free');
        $this->useBytes($tenant, 10 * self::GB);
        $debt = Debt::where('tenant_id', $tenant->id)->firstOrFail();
        $this->actingAsOwner($tenant);

        // The Flutter app recognises this exact shape: HTTP 422 with an `errors.storage` entry.
        $this->postJson("/api/v1/debts/{$debt->id}/demand-letters", ['template_type' => 'first_reminder'])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('errors.storage.0', 'Storage limit reached.')
            ->assertJsonPath('message', 'Storage limit reached. Please free up space or purchase additional storage before uploading.');
    }

    // --- Reaching the limit never removes or hides existing files ---

    public function test_existing_attachments_stay_listed_deletable_and_are_never_removed_automatically(): void
    {
        $tenant = $this->tenantOn('Free');
        $customer = Customer::factory()->for($tenant, 'tenant')->create();
        $owner = $this->actingAsOwner($tenant);
        $attachment = new CustomerAttachment([
            'customer_id' => $customer->id,
            'uploaded_by_user_id' => $owner->id,
            'file_path' => "documents/{$tenant->id}/customer_attachments/a.pdf",
            'original_filename' => 'a.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 10 * self::GB,
        ]);
        $attachment->tenant_id = $tenant->id;
        $attachment->save();
        Storage::disk('local')->put($attachment->file_path, 'x');

        $this->assertTrue($this->uploadIsRefused($tenant), 'at the limit');
        $this->postJson("/api/v1/customers/{$customer->id}/attachments", [])->assertStatus(422);

        // A refused upload and a full quota leave existing data alone and readable...
        $this->assertSame(1, CustomerAttachment::where('tenant_id', $tenant->id)->count());
        Storage::disk('local')->assertExists($attachment->file_path);
        $this->getJson("/api/v1/customers/{$customer->id}/attachments")->assertOk()->assertJsonCount(1, 'data');

        // ...and the owner can free space by deleting, which immediately re-enables uploads.
        $this->deleteJson("/api/v1/customers/{$customer->id}/attachments/{$attachment->id}")->assertOk();
        $this->assertFalse($this->uploadIsRefused($tenant), 'space freed');
    }

    // --- Reporting APIs ---

    public function test_the_storage_apis_report_the_free_plans_10_gb(): void
    {
        $tenant = $this->tenantOn('Free');
        $this->useBytes($tenant, self::GB);
        $this->actingAsOwner($tenant);

        $this->getJson('/api/v1/documents/storage-usage')
            ->assertOk()
            ->assertJsonPath('data.used_bytes', self::GB)
            ->assertJsonPath('data.total_bytes', 10 * self::GB)
            ->assertJsonPath('data.used_percentage', 10);

        $this->getJson('/api/v1/subscription/storage')
            ->assertOk()
            ->assertJsonPath('data.storage_usage_bytes', self::GB)
            ->assertJsonPath('data.storage_limit_gb', 10)
            ->assertJsonPath('data.remaining_storage_gb', 9);

        $this->getJson('/api/v1/subscription')
            ->assertOk()
            ->assertJsonPath('data.plan_name', 'Free')
            ->assertJsonPath('data.storage_limit', 10);
    }

    public function test_the_storage_apis_report_base_plus_active_addons_consistently_and_flag_a_full_quota(): void
    {
        $tenant = $this->tenantOn('Free');
        $this->addon($tenant, 'active', 10);
        $this->useBytes($tenant, 20 * self::GB);
        $this->actingAsOwner($tenant);

        $usage = $this->getJson('/api/v1/documents/storage-usage')->assertOk()->json('data');
        $storage = $this->getJson('/api/v1/subscription/storage')->assertOk()->json('data');
        $subscription = $this->getJson('/api/v1/subscription')->assertOk()->json('data');

        $this->assertSame(20, $storage['storage_limit_gb']);
        $this->assertSame(20, $subscription['storage_limit']);
        $this->assertSame(20 * self::GB, $usage['total_bytes']);
        $this->assertSame($usage['used_bytes'], $storage['storage_usage_bytes']);

        // What the app needs to detect "100%": used bytes >= limit GB * 1024^3, with the active add-on listed.
        $this->assertGreaterThanOrEqual($storage['storage_limit_gb'] * self::GB, $storage['storage_usage_bytes']);
        $this->assertCount(1, $storage['purchased_addons']);
        $this->assertEquals(100, $usage['used_percentage']);
    }

    // --- Existing request / approval flow is unaffected ---

    public function test_the_addon_request_approval_and_rejection_flow_is_unchanged(): void
    {
        $tenant = $this->tenantOn('Free');
        $this->actingAsOwner($tenant);

        $response = $this->postJson('/api/v1/subscription/storage-addon-request', [
            'storage_package' => '10gb',
            'payment_reference' => 'REF-FREE-1',
        ])->assertCreated();

        $this->assertSame(10, $response->json('data.storage_size'));
        $addon = StorageAddon::where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('pending', $addon->status);
        $this->assertSame('REF-FREE-1', $addon->payment_reference);
        $this->assertEquals(2, $addon->monthly_price);
        $this->assertSame(10, app(StorageAddonService::class)->totalStorageAllowance($tenant));

        $admin = User::factory()->create();
        $admin->assignRole('deendoon_platform_administrator');
        $service = app(StorageAddonService::class);

        $service->approve($addon, $admin);
        $this->assertSame('active', $addon->fresh()->status);
        $this->assertSame(20, $service->totalStorageAllowance($tenant));

        $second = $this->addon($tenant, 'pending', 25);
        $service->reject($second, ['Payment Not Verified'], null, $admin);
        $this->assertSame('rejected', $second->fresh()->status);
        $this->assertSame(20, $service->totalStorageAllowance($tenant));
    }

    public function test_a_trial_that_expires_into_the_free_plan_keeps_the_same_10_gb(): void
    {
        $tenant = Tenant::create(['business_name' => 'Trial Co']);
        TenantSubscription::factory()->for($tenant, 'tenant')->for($this->plan('Trial'), 'plan')->create([
            'status' => 'trialing',
            'trial_ends_at' => now()->subMinute(),
        ]);
        $this->useBytes($tenant, 5 * self::GB);
        $service = app(StorageAddonService::class);

        $this->assertSame(10, $service->totalStorageAllowance($tenant));

        $this->artisan('subscriptions:expire-trials')->assertExitCode(0);

        $this->assertSame('Free', TenantSubscription::where('tenant_id', $tenant->id)->firstOrFail()->plan->name);
        $this->assertSame(10, $service->totalStorageAllowance($tenant));
        $this->assertFalse($this->uploadIsRefused($tenant));
    }
}
