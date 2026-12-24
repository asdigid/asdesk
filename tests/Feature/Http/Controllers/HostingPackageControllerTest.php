<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\AccountOperation;
use App\Models\HostingAccount;
use App\Models\HostingPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class HostingPackageControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    /** @return array<string, mixed> */
    private function packageInput(): array
    {
        return ['name' => 'Starter', 'description' => 'Small websites', 'is_active' => '1', 'disk_space_mb' => 10240,
            'bandwidth_gb' => 100, 'domains_limit' => 5, 'databases_limit' => 10, 'mailboxes_limit' => 10,
            'ftp_accounts_limit' => 1, 'process_limit' => 40, 'php_max_children' => 6, 'request_timeout' => 240,
            'open_files' => 2048, 'backup_enabled' => '1'];
    }

    /** @return array<string, mixed> */
    private function accountInput(?HostingPackage $package = null): array
    {
        $input = ['password' => 'Fixture-Strong-Password-2026', 'password_confirmation' => 'Fixture-Strong-Password-2026', 'contact_name' => 'Client', 'contact_email' => 'client@example.com', 'username' => 'packageclient', 'primary_domain' => 'client.example.com', 'php_version' => '8.4', 'ssl_requested' => '0'];
        if ($package !== null) {
            $input['hosting_package_id'] = $package->id;
        }

        return $input;
    }

    public function test_guests_and_clients_cannot_manage_packages(): void
    {
        $this->get('/admin/packages')->assertRedirectToRoute('login');
        $this->actingAs(User::factory()->create())->post('/admin/packages', $this->packageInput())->assertForbidden();
        $this->assertDatabaseCount('hosting_packages', 0);
    }

    public function test_suspended_administrator_cannot_create_packages(): void
    {
        $this->actingAs(User::factory()->administrator()->suspended()->create())->post('/admin/packages', $this->packageInput())->assertForbidden();
        $this->assertDatabaseCount('hosting_packages', 0);
    }

    public function test_creates_package_with_process_limit_and_runtime_controls(): void
    {
        $response = $this->actingAs(User::factory()->administrator()->create())->post('/admin/packages', $this->packageInput());
        $package = HostingPackage::query()->sole();
        $response->assertRedirectToRoute('admin.hosting-packages.edit', $package);
        $this->assertDatabaseHas('hosting_packages', ['id' => $package->id, 'process_limit' => 40, 'php_max_children' => 6, 'open_files' => 2048, 'revision' => 1]);
        $this->assertDatabaseCount('hosting_accounts', 0);
    }

    /** @return array<string, array{string, mixed}> */
    public static function invalidInputs(): array
    {
        return [
            'name required' => ['name', ''], 'name too long' => ['name', str_repeat('x', 81)],
            'description too long' => ['description', str_repeat('x', 501)],
            'active flag' => ['is_active', 'bad'], 'negative disk' => ['disk_space_mb', -1],
            'negative bandwidth' => ['bandwidth_gb', -1], 'too many domains' => ['domains_limit', 100001],
            'negative databases' => ['databases_limit', -1], 'negative mailboxes' => ['mailboxes_limit', -1],
            'negative FTP count' => ['ftp_accounts_limit', -1], 'zero processes' => ['process_limit', 0],
            'excess processes' => ['process_limit', 4097], 'zero PHP workers' => ['php_max_children', 0],
            'excess PHP workers' => ['php_max_children', 17], 'timeout below minimum' => ['request_timeout', 9],
            'timeout above maximum' => ['request_timeout', 601], 'open files below minimum' => ['open_files', 255],
            'open files above maximum' => ['open_files', 65537], 'backup flag' => ['backup_enabled', 'bad'],
            'shell flag' => ['shell_access', 'bad'],
        ];
    }

    #[DataProvider('invalidInputs')]
    public function test_invalid_package_fields_are_rejected(string $field, mixed $value): void
    {
        $this->actingAs(User::factory()->administrator()->create())->post('/admin/packages', array_merge($this->packageInput(), [$field => $value]))
            ->assertSessionHasErrors($field);
        $this->assertDatabaseCount('hosting_packages', 0);
    }

    public function test_php_workers_cannot_exceed_configured_total_processes(): void
    {
        $this->actingAs(User::factory()->administrator()->create())->post('/admin/packages', array_merge($this->packageInput(), ['process_limit' => 2]))
            ->assertSessionHasErrors(['php_max_children' => 'PHP workers must not exceed the configured total process limit.']);
        $this->assertDatabaseCount('hosting_packages', 0);
    }

    public function test_zero_process_budget_explains_that_zero_is_not_allowed(): void
    {
        $this->actingAs(User::factory()->administrator()->create())->post('/admin/packages', array_merge($this->packageInput(), ['process_limit' => 0]))
            ->assertSessionHasErrors(['process_limit' => 'Total processes must be between 1 and 4096; 0 is not allowed.']);
        $this->assertDatabaseCount('hosting_packages', 0);
    }

    public function test_package_names_must_be_unique(): void
    {
        HostingPackage::factory()->create(['name' => 'Starter']);
        $this->actingAs(User::factory()->administrator()->create())->post('/admin/packages', $this->packageInput())->assertSessionHasErrors('name');
        $this->assertDatabaseCount('hosting_packages', 1);
    }

    public function test_account_captures_package_runtime_limits_and_saved_process_budget(): void
    {
        $package = HostingPackage::factory()->create(['php_max_children' => 6, 'request_timeout' => 240, 'open_files' => 2048]);
        $this->actingAs(User::factory()->administrator()->create())->post('/admin/accounts', $this->accountInput($package))->assertRedirect();
        $account = HostingAccount::query()->sole();
        $this->assertSame($package->id, $account->hosting_package_id);
        $this->assertSame(6, $account->php_max_children);
        $this->assertSame(240, $account->request_timeout);
        $this->assertSame(2048, $account->open_files);
        $this->assertSame(40, $account->package_snapshot['process_limit']);
        $this->assertSame(1, $account->package_snapshot['revision']);
        $this->assertSame('pending', $account->status);
    }

    public function test_inactive_package_cannot_be_selected_or_assigned(): void
    {
        $package = HostingPackage::factory()->create(['is_active' => false]);
        $this->actingAs(User::factory()->administrator()->create());
        $this->get('/admin/accounts/create')->assertOk()->assertDontSee($package->name);
        $this->post('/admin/accounts', $this->accountInput($package))->assertSessionHasErrors('hosting_package_id');
        $this->assertDatabaseCount('hosting_accounts', 0);
    }

    public function test_runtime_limits_cannot_be_injected_in_account_request(): void
    {
        $this->actingAs(User::factory()->administrator()->create())->post('/admin/accounts', array_merge($this->accountInput(), ['php_max_children' => 16, 'request_timeout' => 600, 'open_files' => 65536, 'package_snapshot' => ['shell_access' => true]]))
            ->assertSessionHasErrors(['php_max_children', 'request_timeout', 'open_files', 'package_snapshot']);
        $this->assertDatabaseCount('hosting_accounts', 0);
    }

    public function test_account_without_package_keeps_legacy_defaults(): void
    {
        $this->actingAs(User::factory()->administrator()->create())->post('/admin/accounts', $this->accountInput())->assertRedirect();
        $account = HostingAccount::query()->sole();
        $this->assertNull($account->hosting_package_id);
        $this->assertNull($account->php_max_children);
        $this->assertNull($account->open_files);
    }

    public function test_package_update_does_not_change_existing_account_snapshot(): void
    {
        $package = HostingPackage::factory()->create(['name' => 'Starter', 'php_max_children' => 3]);
        $this->actingAs(User::factory()->administrator()->create())->post('/admin/accounts', $this->accountInput($package));
        $account = HostingAccount::query()->sole();
        $this->patch('/admin/packages/'.$package->id, $this->packageInput())->assertRedirectToRoute('admin.hosting-packages.edit', $package);
        $this->assertSame(2, $package->fresh()->revision);
        $this->assertSame(6, $package->fresh()->php_max_children);
        $this->assertSame(3, $account->fresh()->php_max_children);
        $this->assertSame(1, $account->fresh()->package_snapshot['revision']);
    }

    public function test_used_package_cannot_be_deleted(): void
    {
        $package = HostingPackage::factory()->create();
        $this->actingAs(User::factory()->administrator()->create())->post('/admin/accounts', $this->accountInput($package));
        $this->delete('/admin/packages/'.$package->id)->assertSessionHasErrors(['package' => 'This package is assigned to accounts. Deactivate it instead of deleting it.']);
        $this->assertModelExists($package);
    }

    public function test_unused_package_can_be_deleted_without_creating_account_operations(): void
    {
        $package = HostingPackage::factory()->create();
        $this->actingAs(User::factory()->administrator()->create())->delete('/admin/packages/'.$package->id)->assertRedirectToRoute('admin.hosting-packages.index');
        $this->assertDatabaseMissing('hosting_packages', ['id' => $package->id]);
        $this->assertDatabaseCount('account_operations', 0);
    }

    public function test_package_labels_are_escaped_and_enforcement_status_is_visible(): void
    {
        $package = HostingPackage::factory()->create(['name' => '<script>unsafe()</script>']);
        $this->actingAs(User::factory()->administrator()->create())->get('/admin/packages')->assertOk()
            ->assertSee('&lt;script&gt;', false)->assertDontSee('<script>unsafe()</script>', false)->assertSee('Saved only');
        $this->get('/admin/packages/'.$package->id.'/edit')->assertOk()->assertSee('Total Linux processes / threads')->assertSee('SSH access is configured separately on each account.');
    }

    public function test_account_management_snapshot_includes_runtime_limits(): void
    {
        $package = HostingPackage::factory()->create(['php_max_children' => 6]);
        $this->actingAs(User::factory()->administrator()->create())->post('/admin/accounts', $this->accountInput($package));
        $account = HostingAccount::query()->sole();
        $account->status = 'active';
        $account->save();
        $this->post('/admin/accounts/'.$account->id.'/operations', ['action' => 'suspend'])->assertRedirect();
        $operation = AccountOperation::query()->sole();
        $this->assertSame(6, $operation->payload['before']['php_max_children']);
    }
}
