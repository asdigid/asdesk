<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\HostingAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class AccountProvisioningFlowTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function account(string $status, ?string $stage = null, bool $ssl = false): HostingAccount
    {
        $account = HostingAccount::factory()->create();
        $account->status = $status;
        $account->provisioning_stage = $stage;
        $account->ssl_requested = $ssl;
        $account->save();

        return $account;
    }

    public function test_guests_and_clients_cannot_read_account_progress(): void
    {
        $account = $this->account('pending');
        $url = '/admin/accounts/'.$account->id;
        $this->get($url)->assertRedirectToRoute('login');
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
    }

    public function test_suspended_administrator_cannot_read_progress(): void
    {
        $account = $this->account('pending');
        $this->actingAs(User::factory()->administrator()->suspended()->create())
            ->get('/admin/accounts/'.$account->id)->assertForbidden();
    }

    public function test_canonical_routes_generate_short_account_urls(): void
    {
        $account = $this->account('pending');
        $this->assertSame('/admin/accounts', route('admin.hosting-accounts.index', absolute: false));
        $this->assertSame('/admin/accounts/create', route('admin.hosting-accounts.create', absolute: false));
        $this->assertSame('/admin/accounts/'.$account->id, route('admin.hosting-accounts.show', $account, absolute: false));
    }

    public function test_legacy_bookmarks_redirect_to_canonical_urls(): void
    {
        $account = $this->account('pending');
        $this->actingAs(User::factory()->administrator()->create());
        $this->get('/admin/hosting-accounts')->assertStatus(301)->assertRedirect('/admin/accounts');
        $this->get('/admin/hosting-accounts/create')->assertStatus(301)->assertRedirect('/admin/accounts/create');
        $this->get('/admin/hosting-accounts/'.$account->id)->assertStatus(301)->assertRedirect('/admin/accounts/'.$account->id);
    }

    public function test_legacy_redirect_is_still_protected(): void
    {
        $account = $this->account('pending');
        $this->get('/admin/hosting-accounts/'.$account->id)->assertRedirectToRoute('login');
        $this->actingAs(User::factory()->create())->get('/admin/hosting-accounts/'.$account->id)->assertForbidden();
    }

    public function test_pending_request_shows_queued_progress_without_success(): void
    {
        $account = $this->account('pending');
        $this->actingAs(User::factory()->administrator()->create())->get('/admin/accounts/'.$account->id)
            ->assertOk()->assertSee('Creating your account')->assertSee('Your request is queued.')
            ->assertSee('data-account-status="pending"', false)->assertDontSee('Account created successfully');
    }

    public function test_progress_reflects_current_worker_stage(): void
    {
        $account = $this->account('provisioning', 'php');
        $this->actingAs(User::factory()->administrator()->create())->get('/admin/accounts/'.$account->id)
            ->assertOk()->assertSee('Configure isolated PHP pool')->assertSee('aria-current="step"', false)
            ->assertSee('In progress')->assertDontSee('Account created successfully');
    }

    public function test_ssl_delay_is_not_reported_as_completed_setup(): void
    {
        $account = $this->account('ssl_pending', 'ssl', true);
        $this->actingAs(User::factory()->administrator()->create())->get('/admin/accounts/'.$account->id)
            ->assertOk()->assertSee('Website ready — SSL pending')->assertSee('Waiting for SSL')
            ->assertDontSee('Account created successfully')->assertSee('Open HTTP Website')->assertDontSee('href="https://'.$account->primary_domain.'"', false);
    }

    public function test_active_account_shows_details_and_https_website_link(): void
    {
        $account = $this->account('active', 'complete', true);
        $account->ssl_status = 'issued';
        $account->save();
        $this->actingAs(User::factory()->administrator()->create())->get('/admin/accounts/'.$account->id)
            ->assertOk()->assertDontSee('Account created successfully')->assertDontSee('data-account-progress-cards', false)->assertSee('Open Website')
            ->assertSee('href="https://'.$account->primary_domain.'"', false)
            ->assertDontSee('In progress');
    }

    public function test_success_without_ssl_links_to_http_and_omits_ssl_step(): void
    {
        $account = $this->account('active', 'complete');
        $this->actingAs(User::factory()->administrator()->create())->get('/admin/accounts/'.$account->id)
            ->assertOk()->assertDontSee('Account created successfully')->assertDontSee('data-account-progress-cards', false)
            ->assertSee('href="http://'.$account->primary_domain.'"', false)
            ->assertDontSee('Issue and verify SSL certificate');
    }

    public function test_failure_does_not_show_success_and_escapes_error_content(): void
    {
        $account = $this->account('failed', 'php');
        $account->provisioning_error = '<script>alert("unsafe")</script>';
        $account->save();
        $this->actingAs(User::factory()->administrator()->create())->get('/admin/accounts/'.$account->id)
            ->assertOk()->assertSee('Account setup needs attention')->assertSee('Stopped')
            ->assertSee('&lt;script&gt;', false)->assertDontSee('<script>alert("unsafe")</script>', false)
            ->assertDontSee('Account created successfully');
    }
}
