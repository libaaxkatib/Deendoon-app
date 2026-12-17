<?php

namespace Tests\Feature\ReminderTemplates;

use App\Models\Customer;
use App\Models\Debt;
use App\Models\MessageTemplate;
use App\Models\Reminder;
use App\Models\Tenant;
use App\Models\User;
use App\Services\MessageTemplateService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * What the API hands the apps: the 18 templates in the approved sequence (not
 * alphabetical), each carrying its sort_order, and every template rendering
 * cleanly with the four supported placeholders.
 */
class MessageTemplateOrderingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    private function actingAsTenantAdmin(Tenant $tenant): User
    {
        $user = User::factory()->create();
        $user->tenant()->associate($tenant);
        $user->save();
        $user->assignRole('admin');
        $this->withHeader('Authorization', 'Bearer '.$user->createToken('test')->plainTextToken);

        return $user;
    }

    private function provisionedTenant(string $name = 'Acme Co'): Tenant
    {
        $tenant = Tenant::create(['business_name' => $name]);
        app(MessageTemplateService::class)->provisionDefaults($tenant);

        return $tenant;
    }

    public function test_the_api_returns_the_eighteen_templates_in_the_approved_sequence_for_each_channel(): void
    {
        $tenant = $this->provisionedTenant();
        $this->actingAsTenantAdmin($tenant);

        foreach (['whatsapp', 'sms'] as $channel) {
            $data = $this->getJson("/api/v1/message-templates?channel={$channel}")->assertStatus(200)->json('data');

            $this->assertSame(MessageTemplateService::SEQUENCE, array_column($data, 'name'), "{$channel}: approved order, not alphabetical");
            $this->assertSame(range(10, 180, 10), array_column($data, 'sort_order'));
            $this->assertSame([$channel], array_values(array_unique(array_column($data, 'channel'))));
            $this->assertSame('Last Reminder', $data[14]['name']);
            $this->assertSame('Fourteenth Reminder', $data[13]['name']);
        }
    }

    public function test_without_a_channel_both_copies_of_each_template_stay_together_in_sequence(): void
    {
        $tenant = $this->provisionedTenant();
        $this->actingAsTenantAdmin($tenant);

        $data = $this->getJson('/api/v1/message-templates')->assertStatus(200)->json('data');

        $this->assertCount(36, $data);
        $names = array_column($data, 'name');
        $this->assertSame(array_values(array_unique($names)), MessageTemplateService::SEQUENCE);
        $this->assertSame(array_merge(...array_map(fn ($n) => [$n, $n], MessageTemplateService::SEQUENCE)), $names);
    }

    public function test_a_template_outside_the_sequence_follows_the_eighteen_and_has_no_sort_order(): void
    {
        $tenant = $this->provisionedTenant();
        MessageTemplate::factory()->for($tenant, 'tenant')->create(['name' => 'Aaa Custom', 'channel' => 'whatsapp']);
        $this->actingAsTenantAdmin($tenant);

        $data = $this->getJson('/api/v1/message-templates?channel=whatsapp')->json('data');

        $this->assertCount(19, $data);
        $this->assertSame('Aaa Custom', $data[18]['name'], 'sorted after the approved 18 even though it is alphabetically first');
        $this->assertNull($data[18]['sort_order']);
    }

    public function test_custom_template_names_follow_the_eighteen_in_plain_byte_order_whatever_the_database_collation(): void
    {
        $tenant = $this->provisionedTenant();
        foreach (['zzz custom', 'Éclair', 'Aaa Custom', 'Zulu', 'éa', 'Mmm custom', 'a lower'] as $name) {
            MessageTemplate::factory()->for($tenant, 'tenant')->create(['name' => $name, 'channel' => 'whatsapp']);
        }
        $this->actingAsTenantAdmin($tenant);

        $data = $this->getJson('/api/v1/message-templates?channel=whatsapp')->json('data');

        $names = array_column($data, 'name');
        $this->assertSame(MessageTemplateService::SEQUENCE, array_slice($names, 0, 18));
        // PHP compares bytes: capitals, then lower case, then the UTF-8 accented names (0xC3 ...). A database collation
        // (PostgreSQL's, for instance) may order them differently; the API must not depend on it.
        $expected = ['Aaa Custom', 'Mmm custom', 'Zulu', 'a lower', 'zzz custom', 'Éclair', 'éa'];
        $this->assertSame($expected, array_slice($names, 18));
        $this->assertSame(array_fill(0, 7, null), array_slice(array_column($data, 'sort_order'), 18));
    }

    public function test_the_list_is_scoped_to_the_tenant_and_stays_admin_only(): void
    {
        $mine = $this->provisionedTenant('Mine');
        $this->provisionedTenant('Other');
        $this->actingAsTenantAdmin($mine);

        $this->assertCount(18, $this->getJson('/api/v1/message-templates?channel=sms')->json('data'));

        // Sanctum caches the authenticated user for the rest of the request cycle; switch users cleanly.
        $this->app['auth']->forgetGuards();
        $outsider = Tenant::create(['business_name' => 'Staff Co']);
        $user = User::factory()->create();
        $user->tenant()->associate($outsider);
        $user->save();
        $this->withHeader('Authorization', 'Bearer '.$user->createToken('t')->plainTextToken);
        $this->getJson('/api/v1/message-templates')->assertStatus(403);
    }

    public function test_every_new_reminder_renders_with_the_four_placeholders_and_leaves_nothing_unfilled(): void
    {
        $tenant = $this->provisionedTenant('Acme Cleaning Co');
        $customer = Customer::factory()->for($tenant, 'tenant')->create(['name' => 'Hodan Store', 'phone' => '254712345678']);
        $debt = Debt::factory()->for($tenant, 'tenant')->for($customer, 'customer')->create();
        $reminder = Reminder::factory()->for($tenant, 'tenant')->paymentDue()
            ->create(['related_entity_type' => 'debt', 'related_entity_id' => $debt->id, 'amount_due' => 2150, 'due_date' => '2026-12-15']);
        $this->actingAsTenantAdmin($tenant);

        foreach (MessageTemplateService::NEW_REMINDER_NAMES as $name) {
            foreach (['whatsapp', 'sms'] as $channel) {
                $template = MessageTemplate::where('name', $name)->where('channel', $channel)->firstOrFail();

                $text = $this->postJson('/api/v1/messages/render', ['template_id' => $template->id, 'reminder_id' => $reminder->id])
                    ->assertStatus(200)->json('data.rendered_text');

                $this->assertStringStartsWith('Walaal Hodan Store,', $text, "{$name} ({$channel})");
                $this->assertStringEndsWith("Mahadsanid,\nAcme Cleaning Co", $text, "{$name} ({$channel})");
                $this->assertStringContainsString('2,150.00', $text, $name);
                $this->assertStringContainsString('Dec 15, 2026', $text, $name);
                $this->assertDoesNotMatchRegularExpression('/\{[a-z_]+\}/', $text, "{$name} ({$channel}) has an unfilled placeholder");
            }
        }
    }

    public function test_the_original_templates_still_render_exactly_as_before(): void
    {
        $tenant = $this->provisionedTenant('Acme Co');
        $customer = Customer::factory()->for($tenant, 'tenant')->create(['name' => 'Hodan Store']);
        $debt = Debt::factory()->for($tenant, 'tenant')->for($customer, 'customer')->create();
        $reminder = Reminder::factory()->for($tenant, 'tenant')->paymentDue()
            ->create(['related_entity_type' => 'debt', 'related_entity_id' => $debt->id, 'amount_due' => 2150, 'due_date' => '2026-12-15']);
        $this->actingAsTenantAdmin($tenant);

        $first = MessageTemplate::where('name', 'First Reminder')->where('channel', 'whatsapp')->firstOrFail();
        $text = $this->postJson('/api/v1/messages/render', ['template_id' => $first->id, 'reminder_id' => $reminder->id])->json('data.rendered_text');

        $this->assertSame(
            "Walaal Hodan Store,\n\nWaxaan rajaynaynaa inaad caafimaad qabto.\n\nWaxaan ku xusuusinaynaa in lagugu leeyahay deyn dhan 2,150.00, taas oo lagaa rabay inaad bixiso ugu dambayn Dec 15, 2026.\n\nWaxaan si xushmad leh kaaga codsanaynaa inaad bixiso deyntaada.\n\nHaddii ay jirto cabasho ama warbixin dheeraad ah, fadlan nala wadaag sida ugu dhaqsaha badan.\n\nMahadsanid,\nAcme Co",
            $text,
        );
    }
}
