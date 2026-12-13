<?php

namespace Tests\Feature;

use App\Models\DomainOperation;
use App\Models\HostingAccount;
use App\Models\HostingDomain;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\WorkspaceSessionTestCase;

class DomainDeleteScopeTest extends WorkspaceSessionTestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function fixture(bool $admin = false): HostingDomain
    {
        $u = User::factory()->create(['is_active' => true, 'is_admin' => $admin]);
        $a = HostingAccount::factory()->create(['status' => 'active', 'login_user_id' => $u->id]);
        $this->actingInWorkspace($u, $admin ? 'web' : 'customer');

        return HostingDomain::create(['hosting_account_id' => $a->id, 'name' => 'shop.'.$a->primary_domain, 'kind' => 'subdomain', 'status' => 'active', 'document_root' => '/home/'.$a->username.'/domains/shop/public_html', 'php_version' => $a->php_version, 'ssl_requested' => false, 'ssl_status' => 'not_requested', 'dns_status' => 'ready', 'stage' => 'complete', 'created_by' => $u->id]);
    }

    public function test_old_client_confirmation_cannot_queue_new_destructive_scope(): void
    {
        $domain = $this->fixture();
        $url = '/client/domains/'.$domain->id.'/operations';
        $request = ['action' => 'delete', 'confirmation' => 'DELETE', 'acknowledge' => true];
        $this->postJson($url, $request)->assertUnprocessable()->assertJsonValidationErrors('delete_scope');
        $this->postJson($url, $request + ['delete_scope' => 'website_files_dns_v1'])->assertUnprocessable()->assertJsonValidationErrors('delete_scope');
        $this->assertDatabaseCount('domain_operations', 0);
    }

    public function test_confirmed_client_delete_records_full_scope(): void
    {
        $d = $this->fixture();
        $this->postJson('/client/domains/'.$d->id.'/operations', ['action' => 'delete', 'confirmation' => 'DELETE', 'acknowledge' => true, 'delete_scope' => 'website_files_backup_v3', 'files_confirmation' => 'DELETE FILES'])->assertAccepted();
        $this->assertSame(['delete_scope' => 'website_files_backup_v3', 'files_confirmation' => 'DELETE FILES'], DomainOperation::sole()->payload['changes']);
        $this->assertDatabaseHas('hosting_domains', ['id' => $d->id]);
    }

    public function test_admin_requires_both_existing_confirmations(): void
    {
        $d = $this->fixture(true);
        $url = '/admin/domains/'.$d->id.'/operations';
        $data = ['action' => 'delete', 'confirmation' => 'DELETE', 'delete_scope' => 'website_files_backup_v3', 'files_confirmation' => 'DELETE FILES'];
        $this->postJson($url, $data + ['acknowledge' => false])->assertUnprocessable();
        $this->postJson($url, $data + ['acknowledge' => true])->assertAccepted();
        $this->assertSame(['delete_scope' => 'website_files_backup_v3', 'files_confirmation' => 'DELETE FILES'], DomainOperation::sole()->payload['changes']);
    }

    public function test_client_bulk_delete_also_records_full_scope(): void
    {
        $d = $this->fixture();
        $this->postJson('/client/domains/'.$d->id.'/operations', ['action' => 'delete', 'ids' => [$d->id], 'confirmation' => 'DELETE', 'acknowledge' => true, 'delete_scope' => 'website_files_backup_v3', 'files_confirmation' => 'DELETE FILES'])->assertAccepted();
        $this->assertSame(['delete_scope' => 'website_files_backup_v3', 'files_confirmation' => 'DELETE FILES'], DomainOperation::sole()->payload['changes']);
    }
}
