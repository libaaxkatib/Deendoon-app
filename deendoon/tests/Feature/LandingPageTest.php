<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Public landing page at "/". Also pins the URL architecture around it:
 * /admin/login stays the Admin Panel sign-in, protected admin routes stay
 * protected, and /api/v1 is unaffected.
 */
class LandingPageTest extends TestCase
{
    public function test_root_serves_the_public_landing_page(): void
    {
        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee('Smart Debt Recovery');
        $response->assertSee('Made Simple');
    }

    public function test_google_play_badge_is_the_official_asset_linking_to_the_listing(): void
    {
        $response = $this->get('/');

        $response->assertSee('alt="Get it on Google Play"', false);
        $response->assertSee('images/landing/google-play-badge.png', false);
        // Official badge only — no custom-styled imitation button text.
        $response->assertDontSee('Android app on');

        $badge = public_path('images/landing/google-play-badge.png');
        $this->assertFileExists($badge);
        $this->assertSame([646, 250], array_slice(getimagesize($badge), 0, 2));
    }

    public function test_hero_image_asset_is_present_and_page_text_has_no_customer_names(): void
    {
        $response = $this->get('/');

        $response->assertSee('images/landing/app-preview.jpg', false);
        $response->assertDontSee('Mohamed');
        $response->assertDontSee('Maxamed');
        $this->assertFileExists(public_path('images/landing/app-preview.jpg'));
        $this->assertSame([1080, 1920], array_slice(getimagesize(public_path('images/landing/app-preview.jpg')), 0, 2));
    }

    public function test_landing_page_uses_the_current_logo_everywhere(): void
    {
        $html = $this->get('/')->getContent();

        // Header + footer logo, favicon and apple-touch icon all use the current logo...
        $this->assertSame(4, substr_count($html, 'images/landing/deendoon-logo.png'));
        // ...and nothing on the page still references the previous logo or the empty favicon.ico.
        $this->assertStringNotContainsString('images/deendoon-logo.png', $html);
        $this->assertStringNotContainsString('favicon.ico', $html);

        $logo = public_path('images/landing/deendoon-logo.png');
        $this->assertFileExists($logo);
        $this->assertSame([2049, 2049], array_slice(getimagesize($logo), 0, 2));
    }

    public function test_landing_page_has_all_required_sections(): void
    {
        $response = $this->get('/');

        foreach (['id="features"', 'id="how-it-works"', 'id="download"', 'id="contact"'] as $anchor) {
            $response->assertSee($anchor, false);
        }
        foreach ([
            'Debt Management', 'Payment Tracking', 'Smart Reminders',
            'Customer Management', 'Reports and Analytics', 'Receipts and Statements',
            'Manage customers and debts', 'Record and track payments',
            'Send reminders and follow up', 'Monitor business performance',
        ] as $text) {
            $response->assertSee($text);
        }
    }

    public function test_landing_page_links_are_correct(): void
    {
        $response = $this->get('/');

        $response->assertSee('href="https://play.google.com/store/apps/details?id=com.deendoon.mobile"', false);
        $response->assertSee('href="https://wa.me/252615514692"', false);
        $response->assertSee('href="tel:+252615178666"', false);
        $response->assertSee('href="mailto:deendoonapp@gmail.com"', false);
        $response->assertSee('+252 61 5178666');
        $response->assertSee('+252 61 5514692');
    }

    public function test_landing_page_has_seo_and_social_metadata(): void
    {
        $response = $this->get('/');

        $response->assertSee('<title>Deendoon — Smart Debt Recovery Made Simple</title>', false);
        $response->assertSee('<meta name="description"', false);
        $response->assertSee('<link rel="icon"', false);
        $response->assertSee('<meta property="og:title"', false);
        $response->assertSee('<meta property="og:image"', false);
        $response->assertSee('<meta name="twitter:card"', false);
    }

    public function test_landing_page_does_not_link_to_the_admin_panel(): void
    {
        $response = $this->get('/');

        $response->assertDontSee('/admin');
        $response->assertDontSee('Super Admin');
    }

    public function test_admin_login_is_still_served(): void
    {
        $response = $this->get('/admin/login');

        $response->assertOk();
        $response->assertSee('Super Admin Control Center');
    }

    public function test_protected_admin_routes_still_redirect_guests_to_admin_login(): void
    {
        foreach (['/admin/dashboard', '/admin/businesses', '/admin/settings', '/admin/system'] as $path) {
            $this->get($path)->assertRedirect(route('admin.login'));
        }
    }

    public function test_api_v1_still_requires_authentication(): void
    {
        $this->getJson('/api/v1/customers')->assertUnauthorized();
    }
}
