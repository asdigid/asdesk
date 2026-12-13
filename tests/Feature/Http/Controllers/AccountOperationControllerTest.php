<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\AccountOperation;
use App\Models\HostingAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\WorkspaceSessionTestCase;

class AccountOperationControllerTest extends WorkspaceSessionTestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function account(string $status = 'active', bool $ssl = false): HostingAccount
    {
        $account = HostingAccount::factory()->create();
        $account->status = $status;
        $account->php_version = '8.4';
        $account->ssl_requested = $ssl;
        $account->ssl_status = $ssl ? 'issued' : 'not_requested';
        $account->save();

        return $account;
    }

    /** @return array<string, mixed> */
    private function editInput(): array
    {
        return ['contact_name' => 'Updated Contact', 'contact_email' => 'updated@example.com', 'php_version' => '8.3', 'ssl_requested' => '0'];
    }

    public function test_guests_are_redirected_and_clients_are_forbidden_from_management(): void
    {
        $account = $this->account();
        $this->get('/admin/accounts/'.$account->id.'/manage')->assertRedirectToRoute('login');
        $this->actingInWorkspace(User::factory()->create())->post('/admin/accounts/'.$account->id.'/operations', ['action' => 'suspend'])->assertForbidden();
        $this->assertDatabaseCount('account_operations', 0);
    }

    public function test_suspended_administrator_cannot_queue_operations(): void
    {
        $account = $this->account();
        $this->actingInWorkspace(User::factory()->administrator()->suspended()->create())
            ->patch('/admin/accounts/'.$account->id, $this->editInput())->assertForbidden();
        $this->assertDatabaseCount('account_operations', 0);
    }

    public function test_edit_queues_validated_changes_without_mutating_the_account(): void
    {
        $account = $this->account();
        $oldVersion = $account->php_version;
        $admin = User::factory()->administrator()->create();

        $response = $this->actingInWorkspace($admin)->patch('/admin/accounts/'.$account->id, $this->editInput());

        $operation = AccountOperation::query()->sole();
        $response->assertRedirectToRoute('admin.account-operations.show', $operation);
        $this->assertSame('queued', $operation->status);
        $this->assertSame('edit', $operation->action);
        $this->assertSame($admin->id, $operation->requested_by);
        $this->assertSame('8.3', $operation->payload['changes']['php_version']);
        $this->assertSame($account->username, $operation->payload['before']['username']);
        $this->assertSame($oldVersion, $account->fresh()->php_version);
        $this->assertDatabaseHas('hosting_accounts', ['id' => $account->id, 'contact_email' => $account->contact_email]);
    }

    /** @return array<string, array{string, mixed}> */
    public static function invalidEdits(): array
    {
        return [
            'name required' => ['contact_name', ''],
            'name too long' => ['contact_name', str_repeat('a', 121)],
            'name control characters' => ['contact_name', "Bad\nName"],
            'email invalid' => ['contact_email', 'not-email'],
            'PHP unsupported' => ['php_version', '7.4'],
            'SSL invalid' => ['ssl_requested', 'bad'],
            'username immutable' => ['username', 'root'],
            'domain immutable' => ['primary_domain', 'other.example.com'],
            'path immutable' => ['document_root', '/etc'],
            'status immutable' => ['status', 'active'],
            'creator immutable' => ['created_by', 99],
        ];
    }

    #[DataProvider('invalidEdits')]
    public function test_invalid_or_privileged_edit_is_rejected(string $field, mixed $value): void
    {
        $account = $this->account();
        $input = array_merge($this->editInput(), [$field => $value]);
        $this->actingInWorkspace(User::factory()->administrator()->create())->patch('/admin/accounts/'.$account->id, $input)
            ->assertSessionHasErrors($field);
        $this->assertDatabaseCount('account_operations', 0);
    }

    public function test_ssl_cannot_be_disabled_through_editing(): void
    {
        $account = $this->account('active', true);
        $this->actingInWorkspace(User::factory()->administrator()->create())->patch('/admin/accounts/'.$account->id, $this->editInput())
            ->assertSessionHasErrors(['ssl_requested' => 'SSL cannot be disabled here. Existing certificates are preserved.']);
        $this->assertDatabaseCount('account_operations', 0);
    }

    public function test_suspended_account_requires_reactivation_before_php_changes(): void
    {
        $account = $this->account('suspended');
        $this->actingInWorkspace(User::factory()->administrator()->create())->patch('/admin/accounts/'.$account->id, $this->editInput())
            ->assertSessionHasErrors(['account' => 'Reactivate the account before changing PHP or SSL.']);
        $this->assertDatabaseCount('account_operations', 0);
    }

    public function test_second_operation_is_refused_while_first_is_queued(): void
    {
        $account = $this->account();
        $this->actingInWorkspace(User::factory()->administrator()->create());
        $this->post('/admin/accounts/'.$account->id.'/operations', ['action' => 'suspend'])->assertRedirect();
        $this->postJson('/admin/accounts/'.$account->id.'/operations', ['action' => 'suspend'])
            ->assertUnprocessable()->assertJsonValidationErrors('account')
            ->assertJsonPath('errors.account.0', 'Another operation is already queued or running for this account.');
        $this->assertDatabaseCount('account_operations', 1);
    }

    public function test_delete_requires_delete_keyword_and_acknowledgement(): void
    {
        $account = $this->account();
        $this->actingInWorkspace(User::factory()->administrator()->create())
            ->post('/admin/accounts/'.$account->id.'/operations', ['action' => 'delete', 'confirmation' => 'wrong'])
            ->assertSessionHasErrors(['confirmation', 'acknowledge']);
        $this->assertDatabaseCount('account_operations', 0);
        $this->assertModelExists($account);
    }

    public function test_username_and_lowercase_delete_are_rejected_as_deletion_confirmation(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $this->actingInWorkspace(User::factory()->administrator()->create());
        foreach ([$account->username, 'delete'] as $confirmation) {
            $this->postJson('/admin/accounts/'.$account->id.'/operations', ['action' => 'delete', 'confirmation' => $confirmation, 'acknowledge' => '1'])->assertUnprocessable()->assertJsonValidationErrors('confirmation');
        }
        $this->assertDatabaseCount('account_operations', 0);
    }

    public function test_delete_page_explains_owned_resource_backup_and_shared_resource_preservation(): void
    {
        $account = $this->account();
        $this->actingInWorkspace(User::factory()->administrator()->create())
            ->get(route('admin.account-operations.delete', $account, absolute: false))
            ->assertOk()->assertSee('account_owned_resources_v1')->assertSee('owned databases')
            ->assertSee('Shared resources are preserved');
    }

    public function test_old_delete_confirmation_cannot_silently_delete_owned_resources(): void
    {
        $account = $this->account();
        $this->actingInWorkspace(User::factory()->administrator()->create())
            ->postJson('/admin/accounts/'.$account->id.'/operations', [
                'action' => 'delete', 'confirmation' => 'DELETE', 'acknowledge' => '1',
            ])->assertUnprocessable()->assertJsonValidationErrors('delete_scope');
        $this->assertDatabaseCount('account_operations', 0);
        $this->assertDatabaseHas('hosting_accounts', ['id' => $account->id]);
    }

    public function test_confirmed_delete_is_only_queued_and_does_not_delete_data_in_web_request(): void
    {
        $account = $this->account();
        $this->actingInWorkspace(User::factory()->administrator()->create())
            ->post('/admin/accounts/'.$account->id.'/operations', ['action' => 'delete', 'confirmation' => 'DELETE', 'acknowledge' => '1', 'delete_scope' => 'account_owned_resources_v1'])
            ->assertRedirect();
        $operation = AccountOperation::query()->sole();
        $this->assertSame('delete', $operation->action);
        $this->assertSame(['delete_scope' => 'account_owned_resources_v1'], $operation->payload['changes']);
        $this->assertSame('queued', $operation->status);
        $this->assertSame($account->username, $operation->payload['confirmation']);
        $this->assertModelExists($account);
    }

    public function test_pending_account_does_not_accept_management_operations(): void
    {
        $account = $this->account('pending');
        $this->actingInWorkspace(User::factory()->administrator()->create())->post('/admin/accounts/'.$account->id.'/operations', ['action' => 'suspend'])
            ->assertSessionHasErrors('account');
        $this->assertDatabaseCount('account_operations', 0);
    }

    public function test_unsupported_action_is_rejected(): void
    {
        $account = $this->account();
        $this->actingInWorkspace(User::factory()->administrator()->create())->post('/admin/accounts/'.$account->id.'/operations', ['action' => 'shell'])
            ->assertSessionHasErrors('action');
        $this->assertDatabaseCount('account_operations', 0);
    }

    public function test_resume_is_only_available_for_suspended_accounts(): void
    {
        $account = $this->account();
        $this->actingInWorkspace(User::factory()->administrator()->create())->post('/admin/accounts/'.$account->id.'/operations', ['action' => 'resume'])
            ->assertSessionHasErrors('account');
        $this->assertDatabaseCount('account_operations', 0);
    }

    public function test_operation_progress_is_protected_and_escapes_messages(): void
    {
        $account = $this->account();
        $this->actingInWorkspace(User::factory()->administrator()->create())->post('/admin/accounts/'.$account->id.'/operations', ['action' => 'suspend']);
        $operation = AccountOperation::query()->sole();
        $operation->message = '<script>unsafe()</script>';
        $operation->save();
        $this->get('/admin/account-operations/'.$operation->id)->assertOk()
            ->assertSee('&lt;script&gt;', false)->assertDontSee('<script>unsafe()</script>', false)
            ->assertSee('data-account-status="pending"', false);
        $this->actingInWorkspace(User::factory()->create())->get('/admin/account-operations/'.$operation->id)->assertForbidden();
    }

    public function test_completed_deletion_keeps_a_viewable_operation_receipt(): void
    {
        $account = $this->account();
        $this->actingInWorkspace(User::factory()->administrator()->create())->post('/admin/accounts/'.$account->id.'/operations', ['action' => 'delete', 'confirmation' => 'DELETE', 'acknowledge' => '1', 'delete_scope' => 'account_owned_resources_v1']);
        $operation = AccountOperation::query()->sole();
        $operation->status = 'succeeded';
        $operation->message = 'Account deleted.';
        $operation->save();
        $account->delete();
        $this->get('/admin/account-operations/'.$operation->id)->assertOk()->assertSee('Account deleted.')->assertSee($account->username)->assertDontSee('View Account');
        $this->assertNull($operation->fresh()->hosting_account_id);
    }

    public function test_suspended_account_page_has_no_provisioning_spinner(): void
    {
        $account = $this->account('suspended');
        $this->actingInWorkspace(User::factory()->administrator()->create())->get('/admin/accounts/'.$account->id)
            ->assertOk()->assertSee('Account suspended')->assertDontSee('Creating your account');
    }
}
