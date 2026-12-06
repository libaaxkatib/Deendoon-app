<?php

namespace Tests\Feature\Admin;

use App\Enums\ReferenceDataCategory;
use App\Models\Customer;
use App\Models\Debt;
use App\Models\Invoice;
use App\Models\ReferenceData;
use App\Models\StorageAddon;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Services\DocumentService;
use App\Services\StorageAddonService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Admin Panel — Storage Requests queue, the Storage Overview card on the
 * per-business Subscription page, and the current/new-allowance approval
 * dialog. Approve/Reject behaviour itself is StorageAddonService's and is
 * covered by AdminSubscriptionManagementTest; here we pin that the queue
 * reaches the same actions, shows the right numbers, and stays
 * Platform-Administrator-only.
 */
class AdminStorageRequestsTest extends TestCase
{
    use RefreshDatabase;

    private const GB = 1024 ** 3;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
    }

    private function platformAdmin(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole('deendoon_platform_administrator');

        return $admin;
    }

    private function businessOwner(Tenant $tenant): User
    {
        $owner = User::factory()->create();
        $owner->tenant()->associate($tenant);
        $owner->save();
        $owner->assignRole('admin');

        return $owner;
    }

    private function subscribe(Tenant $tenant, int $storageLimitGb): SubscriptionPlan
    {
        $plan = SubscriptionPlan::factory()->create(['storage_limit' => $storageLimitGb]);
        TenantSubscription::factory()->for($tenant, 'tenant')->for($plan, 'plan')->active()->create();

        return $plan;
    }

    private function addon(Tenant $tenant, string $status, int $gb, array $overrides = []): StorageAddon
    {
        return StorageAddon::factory()->for($tenant, 'tenant')->create([
            'storage_package' => $gb.'gb',
            'storage_size' => $gb,
            'status' => $status,
            'payment_reference' => 'REF-'.strtoupper($tenant->business_name[0]).$gb,
            ...$overrides,
        ]);
    }

    private function useBytes(Tenant $tenant, int $bytes): void
    {
        $customer = Customer::factory()->for($tenant, 'tenant')->create();
        $debt = Debt::factory()->for($tenant, 'tenant')->for($customer, 'customer')->create();
        Invoice::factory()->for($tenant, 'tenant')->for($debt, 'debt')->create(['file_size' => $bytes]);
    }

    private function seedRejectionReason(string $label = 'Payment Not Verified'): void
    {
        ReferenceData::create([
            'tenant_id' => null,
            'category' => ReferenceDataCategory::StorageRejectionReason->value,
            'value_label' => $label,
            'is_active' => true,
        ]);
    }

    // --- Authorization ---

    public function test_guest_is_redirected_to_admin_login(): void
    {
        $this->get('/admin/storage-requests')->assertRedirect(route('admin.login'));
    }

    public function test_a_business_owner_cannot_view_the_queue_or_act_on_requests(): void
    {
        $tenant = Tenant::factory()->create(['business_name' => 'Hodan Trading']);
        $addon = $this->addon($tenant, 'pending', 25);
        $owner = $this->businessOwner($tenant);
        // A reason the owner's own tenant could pass validation with, so the 403 below is the
        // authorization gate itself rather than a validation failure that happens to come first.
        ReferenceData::create([
            'tenant_id' => $tenant->id,
            'category' => ReferenceDataCategory::StorageRejectionReason->value,
            'value_label' => 'Own Reason',
            'is_active' => true,
        ]);

        $this->actingAs($owner)->get('/admin/storage-requests')->assertForbidden();
        $this->actingAs($owner)->post(route('admin.subscriptions.storage-addons.approve', $addon))->assertForbidden();
        $this->actingAs($owner)->post(route('admin.subscriptions.storage-addons.reject', $addon), ['reasons' => ['Own Reason']])->assertForbidden();

        $this->assertSame('pending', $addon->fresh()->status);
    }

    public function test_the_sidebar_links_to_storage_requests(): void
    {
        $this->actingAs($this->platformAdmin())->get('/admin/storage-requests')
            ->assertOk()
            ->assertSee('Storage Requests')
            ->assertSee(route('admin.storage-requests.index'), false);
    }

    // --- Central listing ---

    public function test_queue_lists_pending_requests_across_businesses_with_allowance_details(): void
    {
        $hodan = Tenant::factory()->create(['business_name' => 'Hodan Trading']);
        $this->subscribe($hodan, 10);
        $this->addon($hodan, 'active', 25);
        $this->addon($hodan, 'pending', 50);

        $barwaqo = Tenant::factory()->create(['business_name' => 'Barwaqo Imports']);
        $this->subscribe($barwaqo, 5);
        $this->addon($barwaqo, 'pending', 10);

        $response = $this->actingAs($this->platformAdmin())->get('/admin/storage-requests');

        $response->assertOk();
        $response->assertSee('Hodan Trading');
        $response->assertSee('Barwaqo Imports');
        // Hodan: base 10 + active add-on 25 = 35 current allowance; requests +50 GB (50GB).
        $response->assertSee('10 GB');
        $response->assertSee('25 GB');
        $response->assertSee('35 GB');
        $response->assertSee('+ 50 GB');
        $response->assertSee('50GB');
        $response->assertSee('REF-H50');
        $response->assertSee('REF-B10');
        $response->assertSee('Pending');
        $response->assertSee(now()->format('M j, Y'));
        $response->assertSee('>2</span> pending requests', false);
    }

    public function test_queue_defaults_to_pending_and_can_show_other_statuses(): void
    {
        $tenant = Tenant::factory()->create(['business_name' => 'Hodan Trading']);
        $this->subscribe($tenant, 10);
        $this->addon($tenant, 'rejected', 25, ['payment_reference' => 'REF-REJECTED']);
        $other = Tenant::factory()->create(['business_name' => 'Barwaqo Imports']);
        $this->subscribe($other, 10);
        $this->addon($other, 'pending', 10, ['payment_reference' => 'REF-PENDING']);
        $admin = $this->platformAdmin();

        $this->actingAs($admin)->get('/admin/storage-requests')
            ->assertSee('REF-PENDING')->assertDontSee('REF-REJECTED');

        $this->actingAs($admin)->get('/admin/storage-requests?status=rejected')
            ->assertSee('REF-REJECTED')->assertDontSee('REF-PENDING');

        $this->actingAs($admin)->get('/admin/storage-requests?status=all')
            ->assertSee('REF-REJECTED')->assertSee('REF-PENDING');

        // An unknown status falls back to the pending queue.
        $this->actingAs($admin)->get('/admin/storage-requests?status=bogus')
            ->assertSee('REF-PENDING')->assertDontSee('REF-REJECTED');
    }

    public function test_queue_can_be_filtered_by_business_name_and_package(): void
    {
        $hodan = Tenant::factory()->create(['business_name' => 'Hodan Trading']);
        $this->subscribe($hodan, 10);
        $this->addon($hodan, 'pending', 25);
        $barwaqo = Tenant::factory()->create(['business_name' => 'Barwaqo Imports']);
        $this->subscribe($barwaqo, 10);
        $this->addon($barwaqo, 'pending', 100);
        $admin = $this->platformAdmin();

        $this->actingAs($admin)->get('/admin/storage-requests?search=hodan')
            ->assertSee('Hodan Trading')->assertDontSee('Barwaqo Imports');

        $this->actingAs($admin)->get('/admin/storage-requests?package=100gb')
            ->assertSee('Barwaqo Imports')->assertDontSee('Hodan Trading');
    }

    public function test_queue_shows_an_empty_state_and_handles_a_business_without_a_plan(): void
    {
        $admin = $this->platformAdmin();
        $this->actingAs($admin)->get('/admin/storage-requests')->assertSee('No pending storage requests.');

        $tenant = Tenant::factory()->create(['business_name' => 'No Plan Ltd']);
        $this->addon($tenant, 'pending', 10);

        $this->actingAs($admin)->get('/admin/storage-requests')
            ->assertOk()
            ->assertSee('No Plan Ltd')
            ->assertSee('No plan');
    }

    // --- Approval dialog: current allowance / requested / new total ---

    public function test_approval_dialog_shows_current_requested_and_resulting_allowance(): void
    {
        $tenant = Tenant::factory()->create(['business_name' => 'Hodan Trading']);
        $this->subscribe($tenant, 10);
        $this->addon($tenant, 'active', 25);
        $pending = $this->addon($tenant, 'pending', 50);
        $admin = $this->platformAdmin();

        foreach (['/admin/storage-requests', "/admin/subscriptions/{$tenant->id}"] as $url) {
            $this->actingAs($admin)->get($url)
                ->assertSee("approve-storage-addon-dialog-{$pending->id}", false)
                ->assertSeeInOrder(['Current allowance', '35 GB', 'Requested add-on (50GB)', '+ 50 GB', 'New total allowance', '85 GB']);
        }
    }

    public function test_approval_dialog_says_so_when_the_business_has_no_plan(): void
    {
        $tenant = Tenant::factory()->create(['business_name' => 'No Plan Ltd']);
        $this->addon($tenant, 'pending', 10);

        $this->actingAs($this->platformAdmin())->get('/admin/storage-requests')
            ->assertSee('cannot be calculated');
    }

    public function test_pending_and_rejected_addons_do_not_count_towards_the_current_allowance(): void
    {
        $tenant = Tenant::factory()->create(['business_name' => 'Hodan Trading']);
        $this->subscribe($tenant, 10);
        $this->addon($tenant, 'rejected', 100);
        $this->addon($tenant, 'cancelled', 100);
        $this->addon($tenant, 'pending', 25);

        $this->actingAs($this->platformAdmin())->get('/admin/storage-requests')
            ->assertSeeInOrder(['Current allowance', '10 GB', 'New total allowance', '35 GB']);
    }

    // --- Approve / reject reach the existing actions ---

    public function test_approving_from_the_queue_activates_the_addon_and_returns_to_the_queue(): void
    {
        $tenant = Tenant::factory()->create(['business_name' => 'Hodan Trading']);
        $this->subscribe($tenant, 10);
        $addon = $this->addon($tenant, 'pending', 25);
        $admin = $this->platformAdmin();

        $this->actingAs($admin)
            ->post(route('admin.subscriptions.storage-addons.approve', $addon), ['redirect_to' => 'storage-requests'])
            ->assertRedirect(route('admin.storage-requests.index'))
            ->assertSessionHas('status', 'Storage Add-on request approved.');

        $addon->refresh();
        $this->assertSame('active', $addon->status);
        $this->assertEquals($admin->id, $addon->approved_by);
        $this->assertNotNull($addon->started_at);
        $this->assertNotNull($addon->expires_at);
        $this->assertSame(35, app(StorageAddonService::class)->totalStorageAllowance($tenant));

        // No longer in the pending queue; its +25 GB is now part of the current allowance.
        $this->actingAs($admin)->get('/admin/storage-requests')->assertDontSee('REF-H25');
    }

    public function test_rejecting_from_the_queue_records_reasons_and_notes_and_returns_to_the_queue(): void
    {
        $this->seedRejectionReason('Payment Not Verified');
        $tenant = Tenant::factory()->create(['business_name' => 'Hodan Trading']);
        $this->subscribe($tenant, 10);
        $addon = $this->addon($tenant, 'pending', 25);

        $this->actingAs($this->platformAdmin())
            ->post(route('admin.subscriptions.storage-addons.reject', $addon), [
                'redirect_to' => 'storage-requests',
                'reasons' => ['Payment Not Verified'],
                'notes' => 'Reference did not match.',
            ])
            ->assertRedirect(route('admin.storage-requests.index'))
            ->assertSessionHas('status', 'Storage Add-on request rejected.');

        $addon->refresh();
        $this->assertSame('rejected', $addon->status);
        $this->assertSame('Reference did not match.', $addon->rejection_reason);
        $this->assertSame(['Payment Not Verified'], $addon->reasons()->pluck('reason_label')->all());
        $this->assertSame(10, app(StorageAddonService::class)->totalStorageAllowance($tenant));
    }

    public function test_rejecting_without_a_reason_is_refused_and_the_request_stays_pending(): void
    {
        $tenant = Tenant::factory()->create();
        $addon = $this->addon($tenant, 'pending', 25);

        $this->actingAs($this->platformAdmin())
            ->post(route('admin.subscriptions.storage-addons.reject', $addon), ['redirect_to' => 'storage-requests'])
            ->assertSessionHasErrors('reasons');

        $this->assertSame('pending', $addon->fresh()->status);
    }

    public function test_the_per_business_page_still_redirects_to_itself_and_ignores_other_redirect_targets(): void
    {
        $tenant = Tenant::factory()->create();
        $admin = $this->platformAdmin();

        $first = $this->addon($tenant, 'pending', 10);
        $this->actingAs($admin)
            ->post(route('admin.subscriptions.storage-addons.approve', $first))
            ->assertRedirect(route('admin.subscriptions.show', $tenant->id));

        $second = $this->addon($tenant, 'pending', 25);
        $this->actingAs($admin)
            ->post(route('admin.subscriptions.storage-addons.approve', $second), ['redirect_to' => 'https://evil.example/'])
            ->assertRedirect(route('admin.subscriptions.show', $tenant->id));
    }

    public function test_approving_an_already_reviewed_request_is_refused_with_a_message(): void
    {
        $tenant = Tenant::factory()->create();
        $addon = $this->addon($tenant, 'active', 25);

        $this->actingAs($this->platformAdmin())
            ->from('/admin/storage-requests?status=all')
            ->post(route('admin.subscriptions.storage-addons.approve', $addon), ['redirect_to' => 'storage-requests'])
            ->assertRedirect('/admin/storage-requests?status=all')
            ->assertSessionHasErrors(['action' => 'Only a pending Storage Add-on request may be approved.']);
    }

    // --- Storage Overview card ---

    public function test_storage_overview_shows_allowance_usage_remaining_and_percentage(): void
    {
        $tenant = Tenant::factory()->create(['business_name' => 'Hodan Trading']);
        $this->subscribe($tenant, 10);
        $this->addon($tenant, 'active', 25);
        $this->addon($tenant, 'pending', 50); // pending never counts
        $this->useBytes($tenant, 7 * self::GB);

        $response = $this->actingAs($this->platformAdmin())->get("/admin/subscriptions/{$tenant->id}");

        $response->assertOk();
        $response->assertSee('Storage Overview');
        $response->assertSeeInOrder([
            'Base Plan', '10 GB',
            'Active Add-ons', '25 GB',
            'Total Allocated', '35 GB',
            'Used', '7.00 GB',
            'Remaining', '28.00 GB',
            'Percentage Used', '20.0%',
        ]);
        $response->assertSee('role="progressbar"', false);
        $response->assertDontSee('Over allowance');
    }

    public function test_storage_overview_matches_the_authoritative_services(): void
    {
        $tenant = Tenant::factory()->create(['business_name' => 'Hodan Trading']);
        $this->subscribe($tenant, 10);
        $this->addon($tenant, 'active', 25);
        $this->useBytes($tenant, 3 * self::GB);

        $allowance = app(StorageAddonService::class)->totalStorageAllowance($tenant);
        $usage = app(DocumentService::class)->storageUsage($tenant);
        $this->assertSame(35, $allowance);

        $this->actingAs($this->platformAdmin())->get("/admin/subscriptions/{$tenant->id}")
            ->assertSee(number_format($usage['used_bytes'] / self::GB, 2).' GB')
            ->assertSee(number_format($usage['used_percentage'], 1).'%')
            ->assertSee($allowance.' GB');
    }

    public function test_storage_overview_counts_usage_even_though_the_platform_administrator_has_no_tenant(): void
    {
        // Regression: the models' tenant scope is "the authenticated user's
        // tenant", which for the tenant-less Platform Administrator matched
        // nothing and made every business look empty.
        $tenant = Tenant::factory()->create(['business_name' => 'Hodan Trading']);
        $this->subscribe($tenant, 10);
        $this->useBytes($tenant, 4 * self::GB);

        $this->actingAs($this->platformAdmin())->get("/admin/subscriptions/{$tenant->id}")
            ->assertSeeInOrder(['Used', '4.00 GB', 'Remaining', '6.00 GB']);
    }

    public function test_storage_overview_ignores_another_businesses_files(): void
    {
        $tenant = Tenant::factory()->create(['business_name' => 'Hodan Trading']);
        $this->subscribe($tenant, 10);
        $other = Tenant::factory()->create(['business_name' => 'Barwaqo Imports']);
        $this->subscribe($other, 10);
        $this->useBytes($other, 9 * self::GB);

        $this->actingAs($this->platformAdmin())->get("/admin/subscriptions/{$tenant->id}")
            ->assertSeeInOrder(['Used', '0.00 GB', 'Remaining', '10.00 GB', 'Percentage Used', '0.0%']);
    }

    public function test_storage_overview_flags_a_business_over_its_allowance(): void
    {
        $tenant = Tenant::factory()->create(['business_name' => 'Hodan Trading']);
        $this->subscribe($tenant, 10);
        $this->useBytes($tenant, 12 * self::GB);

        $this->actingAs($this->platformAdmin())->get("/admin/subscriptions/{$tenant->id}")
            ->assertSee('Over allowance')
            ->assertSeeInOrder(['Used', '12.00 GB', 'Remaining', '0.00 GB']);
    }

    public function test_storage_overview_handles_a_business_without_a_plan(): void
    {
        $tenant = Tenant::factory()->create(['business_name' => 'No Plan Ltd']);

        $this->actingAs($this->platformAdmin())->get("/admin/subscriptions/{$tenant->id}")
            ->assertOk()
            ->assertSee('Storage Overview')
            ->assertSee('No plan')
            ->assertSee('no subscription plan, so no allowance applies')
            ->assertDontSee('role="progressbar"', false);
    }
}
