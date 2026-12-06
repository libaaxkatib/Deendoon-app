<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Debt;
use App\Models\Invoice;
use App\Models\StorageAddon;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Services\DocumentService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Tests\TestCase;

/**
 * `GET /documents/storage-usage` (the mobile Documents screen's usage card)
 * must report the same allowance as `GET /subscription/storage` (the Storage
 * screen) and the upload gate: plan base + active add-ons, not a flat
 * default. Response shape and field names are unchanged.
 */
class StorageUsageAllowanceTest extends TestCase
{
    use RefreshDatabase;

    private const GB = 1024 ** 3;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
    }

    private function actingAsOwner(Tenant $tenant): void
    {
        $user = User::factory()->create();
        $user->tenant()->associate($tenant);
        $user->save();
        $user->assignRole('admin');

        $this->withHeader('Authorization', 'Bearer '.$user->createToken('test')->plainTextToken);
    }

    private function subscribe(Tenant $tenant, int $storageLimitGb): void
    {
        $plan = SubscriptionPlan::factory()->create(['storage_limit' => $storageLimitGb]);
        TenantSubscription::factory()->for($tenant, 'tenant')->for($plan, 'plan')->active()->create();
    }

    private function addon(Tenant $tenant, string $status, int $gb): void
    {
        StorageAddon::factory()->for($tenant, 'tenant')->create([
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

    public function test_total_bytes_is_the_plan_allowance_plus_active_addons(): void
    {
        $tenant = Tenant::create(['business_name' => 'Acme Co']);
        $this->subscribe($tenant, 10);
        $this->addon($tenant, 'active', 25);
        $this->useBytes($tenant, 7 * self::GB);
        $this->actingAsOwner($tenant);

        $this->getJson('/api/v1/documents/storage-usage')
            ->assertOk()
            ->assertJsonPath('data.used_bytes', 7 * self::GB)
            ->assertJsonPath('data.total_bytes', 35 * self::GB)
            ->assertJsonPath('data.used_percentage', 20);
    }

    public function test_it_agrees_with_the_storage_screen_endpoint(): void
    {
        $tenant = Tenant::create(['business_name' => 'Acme Co']);
        $this->subscribe($tenant, 10);
        $this->addon($tenant, 'active', 50);
        $this->useBytes($tenant, 3 * self::GB);
        $this->actingAsOwner($tenant);

        $usage = $this->getJson('/api/v1/documents/storage-usage')->assertOk()->json('data');
        $storage = $this->getJson('/api/v1/subscription/storage')->assertOk()->json('data');

        $this->assertSame($storage['storage_limit_gb'] * self::GB, $usage['total_bytes']);
        $this->assertSame($storage['storage_usage_bytes'], $usage['used_bytes']);
    }

    public function test_only_active_addons_raise_the_reported_total(): void
    {
        $tenant = Tenant::create(['business_name' => 'Acme Co']);
        $this->subscribe($tenant, 10);
        foreach (['pending', 'rejected', 'cancelled', 'expired'] as $status) {
            $this->addon($tenant, $status, 100);
        }
        $this->actingAsOwner($tenant);

        $this->getJson('/api/v1/documents/storage-usage')
            ->assertOk()
            ->assertJsonPath('data.total_bytes', 10 * self::GB);
    }

    public function test_the_response_shape_and_field_types_are_unchanged(): void
    {
        $tenant = Tenant::create(['business_name' => 'Acme Co']);
        $this->subscribe($tenant, 10);
        $this->actingAsOwner($tenant);

        $response = $this->getJson('/api/v1/documents/storage-usage')->assertOk();

        $response->assertJsonStructure(['success', 'message', 'data' => ['used_bytes', 'total_bytes', 'used_percentage']]);
        $this->assertSame(['used_bytes', 'total_bytes', 'used_percentage'], array_keys($response->json('data')));
        // The Flutter model reads these as `int`, `int` and `num`.
        $this->assertIsInt($response->json('data.used_bytes'));
        $this->assertIsInt($response->json('data.total_bytes'));
        $this->assertIsNumeric($response->json('data.used_percentage'));
    }

    public function test_a_business_with_no_plan_keeps_the_legacy_default_total(): void
    {
        $tenant = Tenant::create(['business_name' => 'No Plan Ltd']);
        $this->actingAsOwner($tenant);

        $this->getJson('/api/v1/documents/storage-usage')
            ->assertOk()
            ->assertJsonPath('data.total_bytes', 10 * self::GB);
    }

    public function test_usage_never_includes_another_tenants_files(): void
    {
        $tenant = Tenant::create(['business_name' => 'Acme Co']);
        $this->subscribe($tenant, 10);
        $other = Tenant::create(['business_name' => 'Other Co']);
        $this->subscribe($other, 10);
        $this->useBytes($other, 9 * self::GB);
        $this->actingAsOwner($tenant);

        $this->getJson('/api/v1/documents/storage-usage')
            ->assertOk()
            ->assertJsonPath('data.used_bytes', 0);
    }

    public function test_a_business_owner_is_still_refused_by_the_upload_gate_at_the_new_allowance(): void
    {
        // Enforcement is unchanged by the reporting alignment: at 10 GB used of a
        // 10 GB plan an upload is blocked, and a 25 GB add-on lifts the block.
        $tenant = Tenant::create(['business_name' => 'Acme Co']);
        $this->subscribe($tenant, 10);
        $this->useBytes($tenant, 10 * self::GB);
        $service = app(DocumentService::class);

        try {
            $service->assertCanUpload($tenant);
            $this->fail('Upload should be refused at the plan allowance.');
        } catch (HttpResponseException $e) {
            $this->assertSame(422, $e->getResponse()->getStatusCode());
        }

        $this->addon($tenant, 'active', 25);
        $service->assertCanUpload($tenant);
        $this->addToAssertionCount(1);
    }
}
