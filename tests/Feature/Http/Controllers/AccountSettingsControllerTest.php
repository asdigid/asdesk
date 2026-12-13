<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\AccountOperation;
use App\Models\HostingAccount;
use App\Models\HostingPackage;
use App\Models\Reseller;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\WorkspaceSessionTestCase;

class AccountSettingsControllerTest extends WorkspaceSessionTestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    /** @return array<string, mixed> */
    private function input(): array
    {
        return ['password' => 'Fixture-Strong-Password-2026', 'password_confirmation' => 'Fixture-Strong-Password-2026', 'contact_name' => 'Client', 'contact_email' => 'client@example.com', 'username' => 'clienttest', 'primary_domain' => 'client.example.com', 'php_version' => '8.4', 'ssl_requested' => '0', 'ssh_enabled' => '1'];
    }

    public function test_creates_account_with_independent_ssh_package_and_reseller(): void
    {
        $package = HostingPackage::factory()->create();
        $reseller = Reseller::factory()->create();
        $this->actingInWorkspace(User::factory()->administrator()->create())->post('/admin/accounts', array_merge($this->input(), ['hosting_package_id' => $package->id, 'reseller_id' => $reseller->id]))->assertRedirect();
        $account = HostingAccount::query()->sole();
        $this->assertTrue($account->ssh_enabled);
        $this->assertSame($reseller->id, $account->reseller_id);
        $this->assertSame($package->id, $account->hosting_package_id);
        $this->assertArrayNotHasKey('shell_access', $account->package_snapshot);
        $this->assertSame('pending', $account->status);
    }

    public function test_create_and_edit_display_package_reseller_and_ssh_controls(): void
    {
        $package = HostingPackage::factory()->create(['name' => 'Starter plan']);
        $reseller = Reseller::factory()->create(['name' => 'Agency One']);
        $this->actingInWorkspace(User::factory()->administrator()->create());
        $this->get('/admin/accounts/create')->assertOk()->assertSee('Starter plan')->assertSee('Agency One')->assertSee('Enable SSH access');
        $this->post('/admin/accounts', array_merge($this->input(), ['hosting_package_id' => $package->id, 'reseller_id' => $reseller->id]));
        $account = HostingAccount::query()->sole();
        $account->status = 'active';
        $account->save();
        $this->get('/admin/accounts/'.$account->id.'/edit')->assertOk()->assertSee('Starter plan')->assertSee('Agency One')->assertSee('SSH access')->assertSee('page-ssh-access');
    }

    public function test_edit_queues_package_and_reseller_without_changing_live_account(): void
    {
        $package = HostingPackage::factory()->create(['php_max_children' => 6]);
        $reseller = Reseller::factory()->create();
        $account = HostingAccount::factory()->create(['status' => 'active', 'ssl_requested' => false]);
        $this->actingInWorkspace(User::factory()->administrator()->create())->patch('/admin/accounts/'.$account->id, array_merge(collect($this->input())->except(['username', 'primary_domain', 'password', 'password_confirmation'])->all(), ['hosting_package_id' => $package->id, 'reseller_id' => $reseller->id]))->assertRedirect();
        $operation = AccountOperation::query()->sole();
        $this->assertSame(6, $operation->payload['changes']['php_max_children']);
        $this->assertSame($reseller->id, $operation->payload['changes']['reseller_id']);
        $this->assertTrue($operation->payload['changes']['ssh_enabled']);
        $this->assertNull($account->fresh()->hosting_package_id);
        $this->assertFalse($account->fresh()->ssh_enabled);
    }

    public function test_retaining_same_package_preserves_captured_revision(): void
    {
        $package = HostingPackage::factory()->create(['php_max_children' => 3]);
        $this->actingInWorkspace(User::factory()->administrator()->create())->post('/admin/accounts', array_merge($this->input(), ['hosting_package_id' => $package->id]));
        $account = HostingAccount::query()->sole();
        $account->status = 'active';
        $account->save();
        $package->php_max_children = 8;
        $package->revision = 2;
        $package->save();
        $this->patch('/admin/accounts/'.$account->id, array_merge(collect($this->input())->except(['username', 'primary_domain', 'password', 'password_confirmation'])->all(), ['hosting_package_id' => $package->id]))->assertRedirect();
        $operation = AccountOperation::query()->sole();
        $this->assertSame(3, $operation->payload['changes']['php_max_children']);
        $this->assertSame(1, $operation->payload['changes']['package_snapshot']['revision']);
    }

    public function test_inactive_reseller_cannot_receive_new_accounts(): void
    {
        $reseller = Reseller::factory()->create(['is_active' => false]);
        $this->actingInWorkspace(User::factory()->administrator()->create())->post('/admin/accounts', array_merge($this->input(), ['reseller_id' => $reseller->id]))->assertSessionHasErrors('reseller_id');
        $this->assertDatabaseCount('hosting_accounts', 0);
    }

    public function test_guests_and_unprivileged_users_cannot_manage_resellers(): void
    {
        $this->get('/admin/resellers')->assertRedirectToRoute('login');
        $this->actingInWorkspace(User::factory()->create())->post('/admin/resellers', ['name' => 'Agency', 'contact_email' => 'agency@example.com', 'is_active' => '1'])->assertForbidden();
        $this->assertDatabaseCount('resellers', 0);
    }

    public function test_reseller_creation_edit_and_account_count(): void
    {
        $this->actingInWorkspace(User::factory()->administrator()->create())->post('/admin/resellers', ['name' => 'Agency', 'contact_email' => 'agency@example.com', 'is_active' => '1'])->assertRedirect();
        $reseller = Reseller::query()->sole();
        $this->patch('/admin/resellers/'.$reseller->id, ['name' => 'Agency Updated', 'contact_email' => 'agency@example.com', 'is_active' => '0'])->assertRedirect();
        $this->assertDatabaseHas('resellers', ['id' => $reseller->id, 'name' => 'Agency Updated', 'is_active' => false]);
        $this->get('/admin/resellers')->assertOk()->assertSee('Agency Updated')->assertSee('Inactive');
    }

    public function test_reseller_validation_and_privilege_injection_are_rejected(): void
    {
        $this->actingInWorkspace(User::factory()->administrator()->create())->post('/admin/resellers', ['name' => '', 'contact_email' => 'invalid', 'is_active' => 'bad', 'is_admin' => true])->assertSessionHasErrors(['name', 'contact_email', 'is_active', 'is_admin']);
        $this->assertDatabaseCount('resellers', 0);
    }

    public function test_reseller_labels_are_html_escaped(): void
    {
        Reseller::factory()->create(['name' => '<script>alert(1)</script>']);
        $this->actingInWorkspace(User::factory()->administrator()->create())->get('/admin/accounts/create')->assertOk()->assertSee('&lt;script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_package_form_no_longer_contains_ssh_setting(): void
    {
        $this->actingInWorkspace(User::factory()->administrator()->create())->get('/admin/packages/create')->assertOk()->assertDontSee('name="shell_access"', false)->assertSee('SSH access is configured separately on each account.');
    }

    public function test_suspended_account_cannot_change_ssh_or_package(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'suspended', 'ssl_requested' => false, 'php_version' => '8.4']);
        $this->actingInWorkspace(User::factory()->administrator()->create())->patch('/admin/accounts/'.$account->id, collect($this->input())->except(['username', 'primary_domain', 'password', 'password_confirmation'])->all())->assertSessionHasErrors('account');
        $this->assertDatabaseCount('account_operations', 0);
    }

    public function test_invalid_assignment_ids_and_ssh_flags_are_rejected(): void
    {
        $this->actingInWorkspace(User::factory()->administrator()->create())->post('/admin/accounts', array_merge($this->input(), ['ssh_enabled' => 'bad', 'reseller_id' => 999, 'hosting_package_id' => 999]))->assertSessionHasErrors(['ssh_enabled', 'reseller_id', 'hosting_package_id']);
        $this->assertDatabaseCount('hosting_accounts', 0);
    }

    public function test_document_root_edit_is_queued_without_changing_the_live_path(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'active', 'ssl_requested' => false]);
        $path = '/home/'.$account->username.'/app/public';
        $input = ['contact_name' => 'Client', 'contact_email' => 'client@example.com', 'php_version' => $account->php_version, 'ssl_requested' => '0', 'document_root' => $path];
        $this->actingInWorkspace(User::factory()->administrator()->create())->patchJson('/admin/accounts/'.$account->id, $input)->assertAccepted();
        $this->assertSame($path, AccountOperation::query()->sole()->payload['changes']['document_root']);
        $this->assertNotSame($path, $account->fresh()->document_root);
        $this->get('/admin/accounts/'.$account->id.'/edit')->assertOk()->assertSee('name="document_root"', false);
    }

    public function test_suspended_account_cannot_queue_a_document_root_change(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'suspended', 'ssl_requested' => false]);
        $input = ['contact_name' => 'Client', 'contact_email' => 'client@example.com', 'php_version' => $account->php_version, 'ssl_requested' => '0', 'document_root' => '/home/'.$account->username.'/app/public'];
        $this->actingInWorkspace(User::factory()->administrator()->create())->patchJson('/admin/accounts/'.$account->id, $input)->assertUnprocessable()->assertJsonValidationErrors('document_root');
        $this->assertDatabaseCount('account_operations', 0);
    }

    public function test_account_operation_progress_uses_shared_modal_contract_without_exposing_payload(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'active', 'ssl_requested' => false]);
        $this->actingInWorkspace(User::factory()->administrator()->create())->patchJson('/admin/accounts/'.$account->id, ['contact_name' => 'Client', 'contact_email' => 'client@example.com', 'php_version' => $account->php_version, 'ssl_requested' => '0'])->assertAccepted();
        $operation = AccountOperation::query()->sole();
        $this->getJson('/admin/setup-progress/account-operation/'.$operation->id)->assertOk()->assertJsonPath('kind', 'account-operation')->assertJsonPath('detail_url', '/admin/accounts/'.$account->id)->assertJsonPath('detail_label', 'Back to Account Details')->assertJsonPath('busy', true)->assertJsonMissingPath('payload');
        $operation->forceFill(['status' => 'failed', 'stage' => 'verification'])->save();
        $this->getJson('/admin/setup-progress/account-operation/'.$operation->id)->assertOk()->assertJsonPath('failed', true)->assertJsonPath('completed', false);
        $operation->forceFill(['status' => 'succeeded', 'stage' => 'complete'])->save();
        $this->getJson('/admin/setup-progress/account-operation/'.$operation->id)->assertOk()->assertJsonPath('completed', true)->assertJsonPath('busy', false);
        $this->actingInWorkspace(User::factory()->create())->getJson('/admin/setup-progress/account-operation/'.$operation->id)->assertForbidden();
    }
}
