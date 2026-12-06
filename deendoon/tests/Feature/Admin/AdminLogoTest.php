<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Admin Panel shows the same current Deendoon logo as the public landing
 * page (one shared asset, never a second copy), on the login page and in the
 * sidebar every admin page renders.
 */
class AdminLogoTest extends TestCase
{
    use RefreshDatabase;

    private const LOGO = 'images/landing/deendoon-logo.png';

    private const OLD_LOGO = 'images/deendoon-logo.png';

    public function test_the_admin_login_page_uses_the_current_logo(): void
    {
        $html = $this->get('/admin/login')->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, self::LOGO));
        $this->assertStringNotContainsString(self::OLD_LOGO, $html);
    }

    public function test_the_admin_sidebar_uses_the_current_logo_on_admin_pages(): void
    {
        $this->seed(RoleSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('deendoon_platform_administrator');

        foreach (['/admin/subscriptions', '/admin/storage-requests', '/admin/settings'] as $path) {
            $html = $this->actingAs($admin)->get($path)->assertOk()->getContent();

            $this->assertSame(1, substr_count($html, self::LOGO), $path);
            $this->assertStringNotContainsString(self::OLD_LOGO, $html, $path);
        }
    }

    public function test_the_shared_logo_asset_is_present_and_is_the_one_the_landing_page_uses(): void
    {
        $logo = public_path(self::LOGO);

        $this->assertFileExists($logo);
        $this->assertSame([2049, 2049], array_slice(getimagesize($logo), 0, 2));
        $this->get('/')->assertOk()->assertSee(self::LOGO, false);
    }

    public function test_the_admin_login_form_itself_is_unchanged(): void
    {
        $this->get('/admin/login')
            ->assertOk()
            ->assertSee('Super Admin Control Center')
            ->assertSee('name="email"', false)
            ->assertSee('name="password"', false)
            ->assertSee('name="_token"', false);
    }
}
