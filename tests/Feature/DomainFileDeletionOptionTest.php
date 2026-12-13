<?php

namespace Tests\Feature;

use App\Models\DomainOperation;
use App\Models\HostingAccount;
use App\Models\HostingDomain;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\WorkspaceSessionTestCase;

class DomainFileDeletionOptionTest extends WorkspaceSessionTestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function domain(bool $admin = true): HostingDomain
    {
        $user = $admin ? User::factory()->administrator()->create() : User::factory()->create(['is_active' => true, 'is_admin' => false]);
        $account = HostingAccount::factory()->create(['status' => 'active', 'login_user_id' => $user->id]);
        $this->actingInWorkspace($user, $admin ? 'web' : 'customer');

        return HostingDomain::query()->create([
            'hosting_account_id' => $account->id, 'name' => 'shop.'.$account->primary_domain,
            'kind' => 'subdomain', 'status' => 'active', 'document_root' => '/home/'.$account->username.'/domains/shop/public_html',
            'php_version' => $account->php_version, 'ssl_requested' => false, 'ssl_status' => 'not_requested',
            'dns_status' => 'ready', 'stage' => 'complete', 'created_by' => $user->id,
        ]);
    }

    private function deletion(): array
    {
        return ['action' => 'delete', 'delete_scope' => 'website_files_backup_v3',
            'confirmation' => 'DELETE', 'acknowledge' => true, 'files_confirmation' => 'DELETE FILES'];
    }

    public function test_client_can_queue_subdomain_creation_and_an_owned_document_root_change(): void
    {
        $existing = $this->domain(false);
        $account = HostingAccount::query()->findOrFail($existing->hosting_account_id);

        $this->postJson('/client/domains', [
            'hosting_account_id' => $account->id, 'kind' => 'subdomain', 'label' => 'software',
            'parent_domain' => $account->primary_domain, 'ssl_requested' => true,
        ])->assertAccepted()->assertJsonPath('name', 'software.'.$account->primary_domain);
        $this->assertDatabaseHas('hosting_domains', [
            'name' => 'software.'.$account->primary_domain, 'created_by' => $account->login_user_id, 'status' => 'queued',
        ]);

        $newRoot = '/home/'.$account->username.'/new-site';
        $this->postJson('/client/domains/'.$existing->id.'/operations', [
            'action' => 'edit_root', 'document_root' => $newRoot,
        ])->assertAccepted();
        $this->assertSame(['document_root' => $newRoot], DomainOperation::sole()->payload['changes']);
        $this->assertSame($existing->document_root, $existing->fresh()->document_root);
    }

    public function test_client_can_queue_an_addon_domain_for_their_active_account(): void
    {
        $existing = $this->domain(false);
        $account = HostingAccount::query()->findOrFail($existing->hosting_account_id);

        $this->postJson('/client/domains', [
            'hosting_account_id' => $account->id, 'kind' => 'addon', 'domain_name' => 'regression-example.org',
            'ssl_requested' => true,
        ])->assertAccepted()->assertJsonPath('name', 'regression-example.org');
        $this->assertDatabaseHas('hosting_domains', [
            'name' => 'regression-example.org', 'kind' => 'addon', 'hosting_account_id' => $account->id,
            'created_by' => $account->login_user_id, 'status' => 'queued',
        ]);
    }

    public function test_client_can_create_and_remove_an_alias_for_an_owned_https_website(): void
    {
        $target = $this->domain(false);
        $target->update(['ssl_requested' => true, 'ssl_status' => 'issued']);

        $this->postJson('/client/domains', [
            'hosting_account_id' => $target->hosting_account_id, 'kind' => 'alias',
            'domain_name' => 'alternate-example.org', 'parent_domain' => $target->name,
        ])->assertAccepted()->assertJsonPath('name', 'alternate-example.org');

        $alias = HostingDomain::query()->where('kind', 'alias')->sole();
        $this->assertSame($target->name, $alias->parent_domain);
        $this->assertSame($target->document_root, $alias->document_root);
        $this->assertTrue($alias->ssl_requested);
        $alias->update(['status' => 'dns_pending']);

        $this->get('/client/domains?tab=aliases')->assertOk()->assertSee('alternate-example.org');
        $this->get('/client/domains/details/site/'.$alias->id)->assertOk()
            ->assertSee('Remove Alias')->assertDontSee('Remove website files');
        $this->postJson('/client/domains/'.$target->id.'/operations', [
            'action' => 'delete', 'confirmation' => 'DELETE', 'acknowledge' => true, 'delete_scope' => 'website_keep_files_v2',
        ])->assertUnprocessable()->assertJsonValidationErrors('action');
        $url = '/client/domains/'.$alias->id.'/operations';
        $this->postJson($url, $this->deletion())->assertUnprocessable()->assertJsonValidationErrors('action');
        $this->postJson($url, ['action' => 'delete', 'confirmation' => 'DELETE', 'acknowledge' => true, 'delete_scope' => 'website_keep_files_v2'])->assertAccepted();
        $this->assertSame(['delete_scope' => 'website_keep_files_v2'], DomainOperation::sole()->payload['changes']);
    }

    public function test_admin_can_create_an_alias_for_a_primary_website(): void
    {
        $account = $this->domain()->account;
        $account->forceFill(['ssl_requested' => true, 'ssl_status' => 'issued', 'document_root' => '/home/'.$account->username.'/public_html'])->save();
        $this->get('/admin/domains/create?kind=alias')->assertOk()
            ->assertSee('Target website')->assertSee($account->primary_domain);

        $this->postJson('/admin/domains', [
            'hosting_account_id' => $account->id, 'kind' => 'alias',
            'domain_name' => 'alternate-example.org', 'parent_domain' => $account->primary_domain,
        ])->assertRedirect();

        $alias = HostingDomain::query()->where('kind', 'alias')->sole();
        $this->assertSame($account->primary_domain, $alias->parent_domain);
        $this->get('/admin/domains?kind=alias')->assertOk()->assertSee($alias->name);
    }

    public function test_client_cannot_alias_another_accounts_https_website_or_supply_a_path(): void
    {
        $other = $this->domain(false);
        $other->update(['ssl_requested' => true, 'ssl_status' => 'issued']);
        $mine = $this->domain(false);
        $input = [
            'hosting_account_id' => $mine->hosting_account_id, 'kind' => 'alias',
            'domain_name' => 'alternate-example.org', 'parent_domain' => $other->name,
        ];
        $this->postJson('/client/domains', $input)->assertUnprocessable()->assertJsonValidationErrors('parent_domain');
        $this->postJson('/client/domains', $input + ['document_root' => $mine->document_root])
            ->assertUnprocessable()->assertJsonValidationErrors('document_root');
        $this->assertDatabaseMissing('hosting_domains', ['kind' => 'alias']);
    }

    public function test_client_session_cookie_does_not_authenticate_an_admin_request(): void
    {
        $this->domain(false);

        $this->get('/client/domains')->assertOk();
        $this->getJson('/admin/domains')->assertUnauthorized();
        $this->actingInWorkspace(User::factory()->administrator()->create());
        $this->get('/admin/domains')->assertOk();
        $this->get('/client/domains')->assertOk();
    }

    public function test_admin_file_deletion_requires_a_second_exact_confirmation(): void
    {
        $domain = $this->domain();
        $request = $this->deletion();
        unset($request['files_confirmation']);
        $url = '/admin/domains/'.$domain->id.'/operations';
        $this->postJson($url, $request)->assertUnprocessable()->assertJsonValidationErrors('files_confirmation');
        $this->assertDatabaseCount('domain_operations', 0);
        $this->postJson($url, $this->deletion())->assertAccepted();
        $this->assertSame(['delete_scope' => 'website_files_backup_v3', 'files_confirmation' => 'DELETE FILES'], DomainOperation::sole()->payload['changes']);
        $this->assertDatabaseHas('hosting_domains', ['id' => $domain->id]);
    }

    public function test_admin_and_client_dialogs_offer_keep_files_as_the_first_option(): void
    {
        $domain = $this->domain();
        $this->get('/admin/domains/details/site/'.$domain->id)->assertOk()
            ->assertSee('Keep website files (default)')
            ->assertSee('Remove website files with a private recovery backup')
            ->assertSee('If removing website files, also type DELETE FILES');
        $domain = $this->domain(false);
        $this->get('/client/domains/details/site/'.$domain->id)->assertOk()
            ->assertSee('Keep website files (default)')
            ->assertSee('Remove website files with a private recovery backup');
    }

    public function test_keep_files_scope_remains_available_without_extra_confirmation(): void
    {
        $domain = $this->domain();
        $this->postJson('/admin/domains/'.$domain->id.'/operations', [
            'action' => 'delete', 'delete_scope' => 'website_keep_files_v2', 'confirmation' => 'DELETE', 'acknowledge' => true,
        ])->assertAccepted();
        $this->assertSame(['delete_scope' => 'website_keep_files_v2'], DomainOperation::sole()->payload['changes']);
    }

    public function test_client_can_queue_confirmed_file_deletion_for_their_own_domain(): void
    {
        $domain = $this->domain(false);
        $this->postJson('/client/domains/'.$domain->id.'/operations', $this->deletion())->assertAccepted();
        $this->assertSame('website_files_backup_v3', DomainOperation::sole()->payload['changes']['delete_scope']);
    }

    public function test_client_cannot_remove_files_for_another_accounts_domain(): void
    {
        $other = $this->domain(false);
        $this->domain(false);
        $this->postJson('/client/domains/'.$other->id.'/operations', $this->deletion())->assertNotFound();
        $this->assertDatabaseCount('domain_operations', 0);
    }

    public function test_bulk_scope_is_bound_to_the_review_token(): void
    {
        $domain = $this->domain();
        $preview = ['action' => 'delete', 'ids' => [$domain->id], 'delete_scope' => 'website_keep_files_v2'];
        $token = $this->postJson('/admin/domains/bulk/preview', $preview)->assertOk()->json('confirmation_token');
        $request = $this->deletion() + ['ids' => [$domain->id], 'confirmation_token' => $token];
        $this->postJson('/admin/domains/bulk', $request)->assertUnprocessable()->assertJsonValidationErrors('confirmation_token');
        $this->assertDatabaseCount('domain_operations', 0);
        $preview['delete_scope'] = 'website_files_backup_v3';
        $request['confirmation_token'] = $this->postJson('/admin/domains/bulk/preview', $preview)->assertOk()->json('confirmation_token');
        $this->postJson('/admin/domains/bulk', $request)->assertAccepted()->assertJsonPath('results.0.status', 'queued');
        $this->assertSame('website_files_backup_v3', DomainOperation::sole()->payload['changes']['delete_scope']);
    }

    public function test_client_bulk_deletion_carries_the_explicit_file_scope(): void
    {
        $domain = $this->domain(false);
        $this->postJson('/client/domains/'.$domain->id.'/operations', $this->deletion() + ['ids' => [$domain->id]])->assertAccepted();
        $this->assertSame('DELETE FILES', DomainOperation::sole()->payload['changes']['files_confirmation']);
    }
}
