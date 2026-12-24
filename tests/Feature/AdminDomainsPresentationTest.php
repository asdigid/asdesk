<?php

namespace Tests\Feature;

use App\Models\HostingAccount;
use App\Models\HostingDomain;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\WorkspaceSessionTestCase;

class AdminDomainsPresentationTest extends WorkspaceSessionTestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_primary_domains_keep_their_disabled_checkbox_and_neutral_dns_badge(): void
    {
        $admin = User::factory()->administrator()->create();
        $root = '/home/example/a-very-long-document-root/public_html';
        $account = HostingAccount::factory()->create([
            'status' => 'active',
            'ssl_status' => 'issued',
            'document_root' => $root,
        ]);
        HostingDomain::create([
            'hosting_account_id' => $account->id,
            'name' => 'shop.'.$account->primary_domain,
            'kind' => 'subdomain',
            'status' => 'active',
            'document_root' => $root.'/shop',
            'php_version' => $account->php_version,
            'ssl_requested' => false,
            'ssl_status' => 'not_requested',
            'dns_status' => 'ready',
            'stage' => 'complete',
            'created_by' => $admin->id,
        ]);

        $this->actingInWorkspace($admin)->get(route('admin.domains.index'))
            ->assertOk()
            ->assertSee('disabled aria-label="Select '.$account->primary_domain.'"', false)
            ->assertSee('Primary domains are managed in User Accounts.')
            ->assertSee('data-tone="neutral">Not verified', false)
            ->assertSee('data-tone="success">Authoritative ready', false)
            ->assertSee('data-domain-copy="'.$root.'"', false)
            ->assertSee('Showing 1–2 of 2 websites')
            ->assertSee('data-domain-open', false)
            ->assertSee('data-domain-selection-live', false);
    }

    public function test_redirects_tab_renders_an_inline_editor_with_admin_endpoints(): void
    {
        $admin = User::factory()->administrator()->create();

        $this->actingInWorkspace($admin)->get(route('admin.domains.index', ['section' => 'redirects']))
            ->assertOk()
            ->assertSee('data-redirect-website', false)
            ->assertSee('data-redirect-rule', false)
            ->assertSee('Save redirects')
            ->assertSee('data-store="/admin/web-server/operations"', false)
            ->assertDontSee('Manage redirects');
    }

    public function test_table_footer_keeps_pagination_and_sort_parameters(): void
    {
        $admin = User::factory()->administrator()->create();
        HostingAccount::factory()->count(11)->create(['status' => 'active']);

        $this->actingInWorkspace($admin)->get(route('admin.domains.index', [
            'kind' => 'primary', 'sort' => 'name', 'direction' => 'desc', 'per_page' => 10, 'page' => 2,
        ]))
            ->assertOk()
            ->assertSee('Showing 11–11 of 11 websites')
            ->assertSee('direction=desc')
            ->assertSee('rel="prev"', false);
    }
}
