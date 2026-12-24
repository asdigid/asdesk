<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\AccountOperation;
use App\Models\HostingAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\WorkspaceSessionTestCase;

class AccountDialogControllerTest extends WorkspaceSessionTestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_guests_and_clients_cannot_view_account_dialog_or_change_credentials(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $this->get('/admin/accounts/'.$account->id.'/dialog')->assertRedirectToRoute('login');
        $this->actingInWorkspace(User::factory()->create())->get('/admin/accounts/'.$account->id.'/dialog')->assertForbidden();
        $this->postJson('/admin/accounts/'.$account->id.'/credentials', ['ssh_enabled' => '1'])->assertForbidden();
        $this->assertDatabaseCount('account_operations', 0);
    }

    public function test_dialog_is_read_only_until_edit_and_contains_credentials_tab(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $this->actingInWorkspace(User::factory()->administrator()->create())->get('/admin/accounts/'.$account->id.'/dialog')->assertOk()
            ->assertSee('Edit Account')->assertSee('Credentials')->assertSee('data-settings-fields disabled', false)
            ->assertSee('Save Changes')->assertSee('Apply Changes')->assertSee('Leave both fields blank to preserve the current password.');
    }

    public function test_password_is_hashed_and_queued_without_changing_the_live_account(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'active', 'ssh_enabled' => false]);
        $response = $this->actingInWorkspace(User::factory()->administrator()->create())->postJson('/admin/accounts/'.$account->id.'/credentials', ['ssh_enabled' => '1', 'password' => 'Example-Strong-Password-2026', 'password_confirmation' => 'Example-Strong-Password-2026']);
        $response->assertStatus(202)->assertJsonPath('status', 'queued');
        $operation = AccountOperation::query()->sole();
        $hash = $operation->payload['changes']['password_hash'];
        $this->assertStringStartsWith('$6$rounds=100000$', $hash);
        $this->assertSame($hash, crypt('Example-Strong-Password-2026', $hash));
        $this->assertStringNotContainsString('Example-Strong-Password-2026', json_encode($operation->payload));
        $this->assertFalse($account->fresh()->ssh_enabled);
        $this->assertNull($account->fresh()->password_changed_at);
        $this->assertArrayNotHasKey('payload', $operation->toArray());
    }

    public function test_blank_password_preserves_existing_password_and_allows_ssh_toggle(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $this->actingInWorkspace(User::factory()->administrator()->create())->postJson('/admin/accounts/'.$account->id.'/credentials', ['ssh_enabled' => '1', 'password' => '', 'password_confirmation' => ''])->assertStatus(202);
        $this->assertNull(AccountOperation::query()->sole()->payload['changes']['password_hash']);
    }

    public function test_mismatched_weak_or_injected_credentials_are_rejected(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $this->actingInWorkspace(User::factory()->administrator()->create())->postJson('/admin/accounts/'.$account->id.'/credentials', ['ssh_enabled' => '1', 'password' => 'short', 'password_confirmation' => 'different', 'password_hash' => '$6$injected'])->assertUnprocessable()->assertJsonValidationErrors(['password', 'password_hash']);
        $this->assertDatabaseCount('account_operations', 0);
    }

    public function test_duplicate_credential_requests_are_rejected(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $this->actingInWorkspace(User::factory()->administrator()->create())->postJson('/admin/accounts/'.$account->id.'/credentials', ['ssh_enabled' => '1'])->assertStatus(202);
        $this->postJson('/admin/accounts/'.$account->id.'/credentials', ['ssh_enabled' => '1'])->assertUnprocessable()->assertJsonValidationErrors('account');
        $this->assertDatabaseCount('account_operations', 1);
    }

    public function test_operation_progress_never_exposes_password_hash_or_payload(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $this->actingInWorkspace(User::factory()->administrator()->create())->postJson('/admin/accounts/'.$account->id.'/credentials', ['ssh_enabled' => '1', 'password' => 'Example-Strong-Password-2026', 'password_confirmation' => 'Example-Strong-Password-2026']);
        $operation = AccountOperation::query()->sole();
        $this->getJson('/admin/account-operations/'.$operation->id.'/progress')->assertOk()->assertJsonPath('id', $operation->id)->assertJsonMissingPath('payload')->assertDontSee($operation->payload['changes']['password_hash']);
        $this->actingInWorkspace(User::factory()->create())->getJson('/admin/account-operations/'.$operation->id.'/progress')->assertForbidden();
    }

    public function test_create_account_requires_confirmed_password_and_hides_pending_hash(): void
    {
        $admin = User::factory()->administrator()->create();
        $input = ['contact_name' => 'Client', 'contact_email' => 'client@example.com', 'username' => 'clienttest', 'primary_domain' => 'client.example.com', 'php_version' => '8.4'];
        $this->actingInWorkspace($admin)->postJson('/admin/accounts', $input)->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->post('/admin/accounts', array_merge($input, ['password' => 'Example-Strong-Password-2026', 'password_confirmation' => 'Example-Strong-Password-2026']))->assertRedirect();
        $account = HostingAccount::query()->sole();
        $this->assertStringStartsWith('$6$rounds=100000$', $account->pending_password_hash);
        $this->assertArrayNotHasKey('pending_password_hash', $account->toArray());
        $this->get('/admin/accounts/'.$account->id.'/dialog')->assertOk()->assertDontSee($account->pending_password_hash);
    }

    public function test_list_uses_clickable_rows_and_removes_duplicate_edit_menu(): void
    {
        HostingAccount::factory()->create();
        $this->actingInWorkspace(User::factory()->administrator()->create())->get('/admin/accounts')->assertOk()
            ->assertSee('data-account-row=', false)->assertSee('asdig-account-dialog', false)->assertDontSee('Edit Accounts');
    }

    public function test_dialog_escapes_account_contact_and_never_prefills_password(): void
    {
        $account = HostingAccount::factory()->create(['contact_name' => '<script>alert(1)</script>', 'status' => 'active']);
        $this->actingInWorkspace(User::factory()->administrator()->create())->get('/admin/accounts/'.$account->id.'/dialog')->assertOk()->assertSee('&lt;script&gt;', false)->assertDontSee('<script>alert(1)</script>', false)->assertDontSee('value="Example-Strong-Password-2026"', false);
    }
}
