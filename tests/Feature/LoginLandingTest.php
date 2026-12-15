<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class LoginLandingTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_both_entry_points_offer_the_same_direct_logins(): void
    {
        $this->withoutVite();
        config(['app.url' => 'https://manage.xkar.web.id:2087']);

        foreach (['/', '/login'] as $path) {
            $this->get($path)
                ->assertOk()
                ->assertViewIs('login-landing')
                ->assertViewHas('clientLoginUrl', 'https://manage.xkar.web.id:2083/client/login')
                ->assertViewHas('adminLoginUrl', 'https://manage.xkar.web.id:2087/admin/login')
                ->assertViewHas('resellerLoginUrl', 'https://manage.xkar.web.id:2083/reseller/login')
                ->assertSee('Reseller sign in')
                ->assertSee('>Pause</button>', false)
                ->assertSee('Client sign in')
                ->assertSee('Administrator sign in')
                ->assertSee('src="data:image/svg+xml;base64,', false)
                ->assertSee('data:image/webp;base64,', false)
                ->assertSee('.asdesk-login-chooser {', false)
                ->assertDontSee('href="/asdesk-login.css', false)
                ->assertSee('data-landing-seconds', false)
                ->assertSee('width: min(100%, 594px)', false)
                ->assertSee('data-landing-toggle', false)
                ->assertDontSee('src="/asdesk-login-landing.js', false);
        }
    }

    public function test_customer_manage_login_choices_keep_the_forwarded_customer_hostname(): void
    {
        $this->withoutVite();
        config(['app.url' => 'https://manage.xkar.web.id:2087']);

        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeaders(['X-Forwarded-Host' => 'manage.kerja.site:2083'])
            ->get('https://manage.xkar.web.id:2083/login')
            ->assertOk()
            ->assertViewHas('clientLoginUrl', 'https://manage.kerja.site:2083/client/login')
            ->assertViewHas('resellerLoginUrl', 'https://manage.kerja.site:2083/reseller/login')
            ->assertViewHas('adminLoginUrl', 'https://manage.kerja.site:2087/admin/login');
    }

    public function test_login_destinations_do_not_follow_an_untrusted_request_host(): void
    {
        $this->withoutVite();
        config(['app.url' => 'https://manage.xkar.web.id']);

        $this->get('https://untrusted.example/login')
            ->assertOk()
            ->assertViewHas('clientLoginUrl', 'https://manage.xkar.web.id:2083/client/login');
    }

    public function test_invalid_canonical_hostname_does_not_generate_login_links(): void
    {
        $this->withoutVite();
        config(['app.url' => 'https://invalid_host']);

        $this->get('/login')->assertServiceUnavailable();
    }

    public function test_direct_login_pages_remain_available(): void
    {
        $this->withoutVite();

        $this->get('https://manage.xkar.web.id:2083/client/login')->assertOk()->assertViewIs('admin-login')->assertViewHas('loginArea', 'client')
            ->assertSee('href="https://manage.xkar.web.id:2087/admin/login">Administrator sign in', false)
            ->assertDontSee('Customer sign in')
            ->assertSee('src="data:image/svg+xml;base64,', false)
            ->assertSee('data:image/webp;base64,', false)
            ->assertSee('.asdesk-login-input svg {', false)
            ->assertDontSee('/asdesk-login.css?', false);
        $this->get('https://manage.xkar.web.id:2087/admin/login')->assertOk()->assertViewIs('admin-login')->assertViewHas('loginArea', 'admin')
            ->assertSee('href="https://manage.xkar.web.id:2083/client/login">Client sign in', false)
            ->assertSee('src="data:image/svg+xml;base64,', false)
            ->assertSee('data:image/webp;base64,', false)
            ->assertSee('.asdesk-login-input svg {', false)
            ->assertDontSee('/asdesk-login.css?', false);
    }

    public function test_existing_shared_login_post_still_validates_credentials(): void
    {
        $this->postJson('/login', [])->assertUnprocessable()->assertJsonValidationErrors(['email', 'password']);
    }
}
