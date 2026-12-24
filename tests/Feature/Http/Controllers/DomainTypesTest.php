<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\DomainOperation;
use App\Models\HostingAccount;
use App\Models\HostingDomain;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\WorkspaceSessionTestCase;

class DomainTypesTest extends WorkspaceSessionTestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actingInWorkspace(User::factory()->administrator()->create());
    }

    private function addon(HostingAccount $account, string $name = 'owned-example.org'): HostingDomain
    {
        return HostingDomain::query()->create(['hosting_account_id' => $account->id, 'name' => $name, 'kind' => 'addon', 'status' => 'active', 'parent_domain' => null, 'document_root' => '/home/'.$account->username.'/domains/'.$name.'/public_html', 'php_version' => $account->php_version, 'ssl_requested' => false, 'ssl_status' => 'not_requested', 'dns_status' => 'ready', 'created_by' => auth()->id()]);
    }

    public function test_addon_is_queued_under_an_existing_owner_without_creating_an_account(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $this->post('/admin/domains', ['kind' => 'addon', 'hosting_account_id' => $account->id, 'domain_name' => 'Fresh-Example.org', 'ssl_requested' => '1'])->assertRedirect();
        $domain = HostingDomain::query()->sole();
        $this->assertSame('fresh-example.org', $domain->name);
        $this->assertSame('addon', $domain->kind);
        $this->assertNull($domain->parent_domain);
        $this->assertSame('/home/'.$account->username.'/domains/fresh-example.org/public_html', $domain->document_root);
        $this->assertSame('queued', $domain->status);
        $this->assertDatabaseCount('hosting_accounts', 1);
    }

    public function test_subdomain_can_use_an_owned_ready_addon_parent(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $this->addon($account);
        $this->post('/admin/domains', ['kind' => 'subdomain', 'hosting_account_id' => $account->id, 'parent_domain' => 'owned-example.org', 'label' => 'shop', 'ssl_requested' => '0'])->assertRedirect();
        $this->assertDatabaseHas('hosting_domains', ['name' => 'shop.owned-example.org', 'parent_domain' => 'owned-example.org', 'document_root' => '/home/'.$account->username.'/domains/shop.owned-example.org/public_html']);
    }

    public function test_foreign_or_unready_addon_parents_are_rejected(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $other = HostingAccount::factory()->create(['status' => 'active']);
        $foreign = $this->addon($other);
        $input = ['kind' => 'subdomain', 'hosting_account_id' => $account->id, 'parent_domain' => $foreign->name, 'label' => 'shop', 'ssl_requested' => '0'];
        $this->postJson('/admin/domains', $input)->assertUnprocessable()->assertJsonValidationErrors('parent_domain');
        $foreign->update(['hosting_account_id' => $account->id, 'status' => 'queued']);
        $this->postJson('/admin/domains', $input)->assertUnprocessable()->assertJsonValidationErrors('parent_domain');
        $this->assertDatabaseCount('hosting_domains', 1);
    }

    public function test_primary_overlap_and_nonpublic_addon_hostnames_are_rejected(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'active', 'primary_domain' => 'example.com']);
        $input = ['kind' => 'addon', 'hosting_account_id' => $account->id, 'domain_name' => 'shop.example.com', 'ssl_requested' => '0'];
        $this->postJson('/admin/domains', $input)->assertUnprocessable()->assertJsonValidationErrors('domain_name');
        $this->postJson('/admin/domains', array_merge($input, ['domain_name' => 'bad.test']))->assertUnprocessable()->assertJsonValidationErrors('domain_name');
        $this->assertDatabaseCount('hosting_domains', 0);
    }

    public function test_parent_cannot_be_deleted_while_a_child_domain_is_registered(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $parent = $this->addon($account);
        $this->post('/admin/domains', ['kind' => 'subdomain', 'hosting_account_id' => $account->id, 'parent_domain' => $parent->name, 'label' => 'shop', 'ssl_requested' => '0'])->assertRedirect();
        $this->postJson('/admin/domains/'.$parent->id.'/operations', ['action' => 'delete', 'confirmation' => 'DELETE', 'acknowledge' => '1', 'delete_scope' => 'website_keep_files_v2'])->assertUnprocessable()->assertJsonValidationErrors('action');
        $this->assertDatabaseCount('domain_operations', 0);
    }

    public function test_tabs_and_parent_labels_are_available_without_a_duplicate_type_dropdown(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $this->addon($account);
        $this->post('/admin/domains', ['kind' => 'subdomain', 'hosting_account_id' => $account->id, 'parent_domain' => 'owned-example.org', 'label' => 'shop', 'ssl_requested' => '0']);
        $this->get('/admin/domains?kind=subdomain')->assertOk()->assertSee('data-domain-type-tabs', false)->assertSee('Primary domains')->assertSee('Addon domains')->assertSee('Parent: owned-example.org')->assertDontSee('<select name="kind"', false);
        $this->get('/admin/domains?kind=addon')->assertOk()->assertSee('owned-example.org')->assertDontSee('shop.owned-example.org');
        $this->get('/admin/domains/create?kind=addon')->assertOk()->assertSee('Add Domain')->assertSee('data-create-parent', false)->assertSee('data-create-preview', false);
    }

    public function test_addon_document_root_edit_uses_the_addon_scope(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $addon = $this->addon($account);
        $this->postJson('/admin/domains/'.$addon->id.'/operations', ['action' => 'edit_root', 'document_root' => '/home/'.$account->username.'/domains/'.$addon->name.'/app/public'])->assertAccepted();
        $operation = DomainOperation::query()->sole();
        $this->assertSame('addon', $operation->payload['before']['kind']);
        $this->assertNull($operation->payload['before']['parent_domain']);
    }
}
