<?php

namespace Tests\Feature\Http\Controllers;

use App\Http\Middleware\IsolateWorkspaceSession;
use App\Models\AccountOperation;
use App\Models\HostingAccount;
use App\Models\HostingPackage;
use App\Models\Reseller;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

class AccountListControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withoutMiddleware(IsolateWorkspaceSession::class);
    }

    public function test_filters_search_status_php_ssh_ssl_package_and_reseller(): void
    {
        $package = HostingPackage::factory()->create();
        $reseller = Reseller::factory()->create();
        $account = HostingAccount::factory()->create(['username' => 'filtertarget', 'status' => 'active', 'php_version' => '8.4', 'ssh_enabled' => true, 'ssl_requested' => true, 'ssl_status' => 'issued', 'hosting_package_id' => $package->id, 'reseller_id' => $reseller->id]);
        $other = HostingAccount::factory()->create(['username' => 'otheraccount', 'status' => 'suspended']);
        $this->actingAs(User::factory()->administrator()->create())->get('/admin/accounts?'.http_build_query(['q' => 'filtertarget', 'status' => 'active', 'php' => '8.4', 'ssh' => 'enabled', 'ssl' => 'issued', 'package' => $package->id, 'reseller' => $reseller->id]))->assertOk()->assertSee($account->primary_domain)->assertDontSee($other->primary_domain);
    }

    public function test_search_treats_wildcards_as_literal_characters(): void
    {
        $account = HostingAccount::factory()->create(['contact_name' => '100% customer']);
        $other = HostingAccount::factory()->create(['contact_name' => 'Different name']);
        $this->actingAs(User::factory()->administrator()->create())->get('/admin/accounts?q=100%25')->assertOk()->assertSee($account->primary_domain)->assertDontSee($other->primary_domain);
    }

    public function test_export_respects_filters_and_excludes_credential_material(): void
    {
        $account = HostingAccount::factory()->create(['username' => 'exporttarget', 'contact_name' => '=HYPERLINK("bad")', 'status' => 'active', 'pending_password_hash' => 'PRIVATE_HASH_SENTINEL']);
        $other = HostingAccount::factory()->create(['status' => 'suspended']);
        $response = $this->actingAs(User::factory()->administrator()->create())->get('/admin/accounts/export?status=active');
        $response->assertOk()->assertDownload();
        $csv = $response->streamedContent();
        $this->assertStringContainsString('exporttarget', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString($other->primary_domain, $csv);
        $this->assertStringNotContainsString('PRIVATE_HASH_SENTINEL', $csv);
        $this->assertStringNotContainsString('pending_password_hash', $csv);
    }

    public function test_clients_cannot_filter_export_or_bulk_manage_admin_accounts(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $this->actingAs(User::factory()->create())->get('/admin/accounts/export')->assertForbidden();
        $this->postJson('/admin/accounts/bulk/preview', ['ids' => [$account->id], 'action' => 'suspend'])->assertForbidden();
        $this->assertDatabaseCount('account_operations', 0);
    }

    public function test_bulk_suspension_queues_eligible_accounts_and_skips_pending(): void
    {
        $active = HostingAccount::factory()->create(['status' => 'active']);
        $pending = HostingAccount::factory()->create(['status' => 'pending']);
        $this->actingAs(User::factory()->administrator()->create());
        $input = ['ids' => [$active->id, $pending->id], 'action' => 'suspend'];
        $token = $this->postJson('/admin/accounts/bulk/preview', $input)->assertOk()->json('confirmation_token');
        $this->postJson('/admin/accounts/bulk', array_merge($input, ['confirmation_token' => $token]))->assertStatus(202)->assertJsonPath('results.0.status', 'queued')->assertJsonPath('results.1.status', 'skipped');
        $this->assertDatabaseCount('account_operations', 1);
        $this->assertSame('active', $active->fresh()->status);
    }

    public function test_bulk_deletion_rejects_a_review_token_from_the_old_scope(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $admin = User::factory()->administrator()->create();
        $token = Crypt::encryptString(json_encode([
            'ids' => [$account->id], 'names' => [$account->id => $account->username],
            'action' => 'delete', 'actor' => $admin->id, 'expires' => now()->timestamp + 600,
        ], JSON_THROW_ON_ERROR));
        $this->actingAs($admin)->postJson('/admin/accounts/bulk', [
            'ids' => [$account->id], 'action' => 'delete', 'confirmation_token' => $token,
            'delete_confirmation' => 'DELETE', 'acknowledge' => '1',
        ])->assertUnprocessable()->assertJsonValidationErrors('confirmation_token');
        $this->assertDatabaseCount('account_operations', 0);
    }

    public function test_bulk_delete_requires_review_token_exact_confirmation_and_acknowledgement(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $this->actingAs(User::factory()->administrator()->create());
        $input = ['ids' => [$account->id], 'action' => 'delete'];
        $token = $this->postJson('/admin/accounts/bulk/preview', $input)->assertOk()->json('confirmation_token');
        $this->postJson('/admin/accounts/bulk', array_merge($input, ['confirmation_token' => $token]))->assertUnprocessable()->assertJsonValidationErrors(['delete_confirmation', 'acknowledge']);
        $this->postJson('/admin/accounts/bulk', array_merge($input, ['confirmation_token' => $token, 'delete_confirmation' => 'DELETE', 'acknowledge' => '1']))->assertStatus(202);
        $this->assertSame($account->username, AccountOperation::query()->sole()->payload['confirmation']);
        $this->assertModelExists($account);
    }

    public function test_token_cannot_be_reused_for_different_selection_or_administrator(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $other = HostingAccount::factory()->create(['status' => 'active']);
        $this->actingAs(User::factory()->administrator()->create());
        $token = $this->postJson('/admin/accounts/bulk/preview', ['ids' => [$account->id], 'action' => 'suspend'])->json('confirmation_token');
        $this->postJson('/admin/accounts/bulk', ['ids' => [$other->id], 'action' => 'suspend', 'confirmation_token' => $token])->assertUnprocessable();
        $this->actingAs(User::factory()->administrator()->create())->postJson('/admin/accounts/bulk', ['ids' => [$account->id], 'action' => 'suspend', 'confirmation_token' => $token])->assertUnprocessable();
        $this->assertDatabaseCount('account_operations', 0);
    }

    public function test_bulk_ssl_can_enable_ssl_for_an_existing_active_account(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'active', 'ssl_requested' => false]);
        $this->actingAs(User::factory()->administrator()->create());
        $input = ['ids' => [$account->id], 'action' => 'ssl'];
        $token = $this->postJson('/admin/accounts/bulk/preview', $input)->json('confirmation_token');
        $this->postJson('/admin/accounts/bulk', array_merge($input, ['confirmation_token' => $token]))->assertStatus(202)->assertJsonPath('results.0.status', 'queued');
        $operation = AccountOperation::query()->sole();
        $this->assertSame('edit', $operation->action);
        $this->assertTrue($operation->payload['changes']['ssl_requested']);
        $this->assertFalse($account->fresh()->ssl_requested);
    }

    public function test_invalid_bulk_payloads_filters_and_duplicate_ids_are_rejected(): void
    {
        $this->actingAs(User::factory()->administrator()->create())->getJson('/admin/accounts?status=invalid')->assertUnprocessable();
        $this->postJson('/admin/accounts/bulk/preview', ['ids' => [1, 1], 'action' => 'root'])->assertUnprocessable()->assertJsonValidationErrors(['ids.0', 'action']);
        $this->assertDatabaseCount('account_operations', 0);
    }
}
