<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\HostingAccount;
use App\Models\HostingDomain;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\WorkspaceSessionTestCase;

class DomainControllerTest extends WorkspaceSessionTestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_guests_and_non_administrators_cannot_manage_domains(): void
    {
        $this->get('/admin/domains')->assertRedirectToRoute('login');
        $this->actingInWorkspace(User::factory()->create())->get('/admin/domains')->assertForbidden();
        $this->postJson('/admin/domains', [])->assertForbidden();
        $this->assertDatabaseCount('hosting_domains', 0);
    }

    public function test_owned_subdomain_is_queued_with_derived_path_and_no_changes_to_the_account(): void
    {
        $account = HostingAccount::factory()->create(['username' => 'clientone', 'primary_domain' => 'example.com', 'status' => 'active']);
        $this->actingInWorkspace(User::factory()->administrator()->create())->post('/admin/domains', ['hosting_account_id' => $account->id, 'label' => 'Shop', 'ssl_requested' => '1'])->assertRedirect();
        $domain = HostingDomain::query()->sole();
        $this->assertSame('shop.example.com', $domain->name);
        $this->assertSame('/home/clientone/domains/shop/public_html', $domain->document_root);
        $this->assertSame('queued', $domain->status);
        $this->assertTrue($domain->ssl_requested);
        $this->assertSame('active', $account->fresh()->status);
    }

    public function test_rejects_suspended_owner_and_unsafe_paths(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'suspended']);
        $this->actingInWorkspace(User::factory()->administrator()->create())->postJson('/admin/domains', ['hosting_account_id' => $account->id, 'label' => 'shop', 'ssl_requested' => '0'])->assertUnprocessable()->assertJsonValidationErrors('hosting_account_id');
        $this->postJson('/admin/domains', ['hosting_account_id' => $account->id, 'label' => '../bad', 'ssl_requested' => '1', 'document_root' => '/etc'])->assertUnprocessable()->assertJsonValidationErrors('label');
        $active = HostingAccount::factory()->create(['status' => 'active']);
        $this->postJson('/admin/domains', ['hosting_account_id' => $active->id, 'label' => 'shop', 'ssl_requested' => '1', 'document_root' => '/etc'])
            ->assertUnprocessable()->assertJsonValidationErrors('document_root');
        $this->assertDatabaseCount('hosting_domains', 0);
    }

    public function test_duplicate_and_reserved_hostnames_are_rejected(): void
    {
        $account = HostingAccount::factory()->create(['primary_domain' => 'xkar.web.id', 'status' => 'active']);
        $this->actingInWorkspace(User::factory()->administrator()->create());
        $input = ['hosting_account_id' => $account->id, 'label' => 'shop', 'ssl_requested' => '0'];
        $this->post('/admin/domains', $input)->assertRedirect();
        $this->postJson('/admin/domains', $input)->assertUnprocessable()->assertJsonValidationErrors('label');
        $this->postJson('/admin/domains', array_merge($input, ['label' => 'manage']))->assertUnprocessable()->assertJsonValidationErrors('label');
        $this->assertDatabaseCount('hosting_domains', 1);
    }

    public function test_inventory_is_escaped_and_progress_never_exposes_root_journals(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $this->actingInWorkspace(User::factory()->administrator()->create())->post('/admin/domains', ['hosting_account_id' => $account->id, 'label' => 'shop', 'ssl_requested' => '0']);
        $domain = HostingDomain::query()->sole();
        $domain->message = '<script>unsafe</script>';
        $domain->save();
        $this->get('/admin/domains/'.$domain->id)->assertOk()->assertSee('&lt;script&gt;unsafe&lt;/script&gt;', false)->assertDontSee('<script>unsafe</script>', false);
        $this->getJson('/admin/domains/'.$domain->id.'/progress')->assertOk()->assertJsonPath('status', 'queued')->assertJsonMissingPath('created_by')->assertJsonMissingPath('document_root');
        $this->get('/admin/domains')->assertOk()->assertSee($domain->name)->assertSee($account->primary_domain);
    }
}
