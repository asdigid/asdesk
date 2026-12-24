<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\HostingAccount;
use App\Models\HostingDomain;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\WorkspaceSessionTestCase;

class DomainProgressControllerTest extends WorkspaceSessionTestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actingInWorkspace(User::factory()->administrator()->create());
    }

    private function queuedDomain(): HostingDomain
    {
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $this->post('/admin/domains', ['hosting_account_id' => $account->id, 'label' => 'shop', 'ssl_requested' => '1'])->assertRedirect();

        return HostingDomain::query()->sole();
    }

    public function test_queued_page_shows_the_six_steps_and_does_not_offer_premature_success(): void
    {
        $domain = $this->queuedDomain();
        $response = $this->get('/admin/domains/'.$domain->id);
        $response->assertOk()->assertSee('Creating your subdomain')->assertSee('PHP check')->assertSee('data-domain-spinner', false)->assertDontSee('Subdomain created successfully');
        $this->assertMatchesRegularExpression('/<div\b(?=[^>]*\bdata-domain-result-actions\b)(?=[^>]*\shidden(?:\s|=|>))[^>]*>/', $response->getContent());
        $this->getJson('/admin/domains/'.$domain->id.'/progress')->assertOk()->assertJsonPath('ssl_requested', true)->assertJsonPath('kind', 'subdomain')->assertJsonPath('stage', 'queued')->assertJsonMissingPath('created_by');
    }

    public function test_ssl_pending_result_explains_that_https_is_not_ready(): void
    {
        $domain = $this->queuedDomain();
        $domain->update(['status' => 'ssl_pending', 'stage' => 'ssl_pending', 'dns_status' => 'ready']);
        $response = $this->get('/admin/domains/'.$domain->id);
        $response->assertOk()->assertSee('Website ready — SSL pending')->assertDontSee('Subdomain created successfully');
        $this->assertDoesNotMatchRegularExpression('/<div\b(?=[^>]*\bdata-domain-result-actions\b)(?=[^>]*\shidden(?:\s|=|>))[^>]*>/', $response->getContent());
    }

    public function test_hosting_packages_are_linked_under_user_accounts(): void
    {
        $response = $this->get('/admin/domains');
        $response->assertOk()->assertSee('Hosting Packages')->assertSee(route('admin.hosting-packages.index', absolute: false), false)->assertDontSee('User Quotas');
        $html = $response->getContent();
        $start = strpos($html, 'data-menu-key="accounts"');
        $end = strpos($html, '</details>', $start);
        $this->assertStringContainsString('data-sidebar-child="packages"', substr($html, $start, $end - $start));
    }
}
