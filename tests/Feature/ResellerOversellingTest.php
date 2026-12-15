<?php

namespace Tests\Feature;

use App\Http\Middleware\IsolateWorkspaceSession;
use App\Models\HostingAccount;
use App\Models\HostingPackage;
use App\Models\Reseller;
use App\Models\User;
use App\PanelFeatureSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;

class ResellerOversellingTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_switch_controls_package_allocations_but_preserves_the_account_limit(): void
    {
        $this->withoutVite()->withoutMiddleware([IsolateWorkspaceSession::class, ThrottleRequests::class]);
        $admin = User::factory()->administrator()->create();
        $login = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        $package = HostingPackage::factory()->create(['disk_space_mb' => 60, 'bandwidth_gb' => 60]);
        $reseller = Reseller::factory()->create([
            'login_user_id' => $login->id, 'login_enabled' => true, 'disk_quota_mb' => 100,
            'bandwidth_limit_gb' => 100, 'account_limit' => 2,
            'privileges' => ['create', 'package'], 'approved_packages' => [$package->id],
        ]);
        HostingAccount::factory()->create(['reseller_id' => $reseller->id, 'package_snapshot' => $package->accountSnapshot()]);
        $navigation = array_fill_keys(array_keys(PanelFeatureSettings::RESELLER_NAVIGATION), '1');

        $this->actingAs($admin)->get(route('admin.resellers.navigation.edit'))->assertOk()->assertSee('Allow overselling');
        $this->post(route('admin.resellers.navigation.update'), ['navigation' => $navigation, 'overselling' => '0'])->assertRedirect();

        $input = [
            'username' => 'quotaone', 'primary_domain' => 'quotaone.example.com', 'php_version' => 'default',
            'contact_name' => 'Test customer', 'contact_email' => 'quota@example.com',
            'password' => 'safe-password-for-test', 'password_confirmation' => 'safe-password-for-test',
            'hosting_package_id' => $package->id,
        ];
        $this->actingAs($login)->postJson(route('reseller.accounts.store'), $input)
            ->assertUnprocessable()->assertJsonValidationErrors('hosting_package_id');
        $this->assertDatabaseMissing('hosting_accounts', ['username' => 'quotaone']);

        $this->actingAs($admin)->post(route('admin.resellers.navigation.update'), [
            'navigation' => $navigation, 'overselling' => '1',
        ])->assertRedirect();
        $this->actingAs($login)->post(route('reseller.accounts.store'), $input)->assertRedirect();
        $this->assertDatabaseHas('hosting_accounts', ['username' => 'quotaone', 'reseller_id' => $reseller->id]);
        $this->postJson(route('reseller.accounts.store'), array_replace($input, [
            'username' => 'quotatwo', 'primary_domain' => 'quotatwo.example.com',
        ]))->assertUnprocessable()->assertJsonValidationErrors('reseller_id');
    }

    public function test_edit_reseller_can_override_and_resume_inheriting_the_global_setting(): void
    {
        $this->withoutVite()->withoutMiddleware([IsolateWorkspaceSession::class, ThrottleRequests::class]);
        $this->actingAs(User::factory()->administrator()->create());
        $reseller = Reseller::factory()->create();
        $other = Reseller::factory()->create();
        $navigation = array_fill_keys(array_keys(PanelFeatureSettings::RESELLER_NAVIGATION), '1');
        $this->post(route('admin.resellers.navigation.update'), ['navigation' => $navigation, 'overselling' => '0'])->assertRedirect();
        $this->get(route('admin.resellers.edit', $reseller))->assertOk()->assertSee('Use global default (Disabled)');
        $this->assertFalse($reseller->allowsOverselling());
        $update = ['name' => $reseller->name, 'contact_email' => $reseller->contact_email, 'is_active' => true];

        $this->patch(route('admin.resellers.update', $reseller), $update + ['overselling_override' => '1'])->assertRedirect();
        $this->assertTrue($reseller->fresh()->allowsOverselling());
        $this->assertFalse($other->allowsOverselling());

        $this->post(route('admin.resellers.navigation.update'), ['navigation' => $navigation, 'overselling' => '1'])->assertRedirect();
        $this->patch(route('admin.resellers.update', $reseller), $update + ['overselling_override' => '0'])->assertRedirect();
        $this->assertFalse($reseller->fresh()->allowsOverselling());
        $this->assertTrue($other->allowsOverselling());

        $this->patch(route('admin.resellers.update', $reseller), $update + ['overselling_override' => ''])->assertRedirect();
        $this->assertNull($reseller->fresh()->overselling_override);
        $this->assertTrue($reseller->fresh()->allowsOverselling());
    }

    public function test_a_queued_package_downgrade_does_not_free_bandwidth_before_it_succeeds(): void
    {
        $this->withoutVite()->withoutMiddleware([IsolateWorkspaceSession::class, ThrottleRequests::class]);
        $admin = User::factory()->administrator()->create();
        $login = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        $large = HostingPackage::factory()->create(['disk_space_mb' => 60, 'bandwidth_gb' => 80]);
        $small = HostingPackage::factory()->create(['disk_space_mb' => 30, 'bandwidth_gb' => 25]);
        $reseller = Reseller::factory()->create([
            'login_user_id' => $login->id, 'login_enabled' => true, 'bandwidth_limit_gb' => 100,
            'privileges' => ['package'], 'approved_packages' => [$large->id, $small->id],
        ]);
        $first = HostingAccount::factory()->create([
            'reseller_id' => $reseller->id, 'status' => 'active',
            'hosting_package_id' => $large->id, 'package_snapshot' => $large->accountSnapshot(),
        ]);
        $second = HostingAccount::factory()->create([
            'reseller_id' => $reseller->id, 'status' => 'active',
            'hosting_package_id' => $small->id, 'package_snapshot' => $small->accountSnapshot(),
        ]);
        $this->actingAs($admin)->post(route('admin.resellers.navigation.update'), [
            'navigation' => array_fill_keys(array_keys(PanelFeatureSettings::RESELLER_NAVIGATION), '1'), 'overselling' => '0',
        ])->assertRedirect();

        $this->actingAs($login)->post(route('reseller.accounts.operate', $first), [
            'action' => 'package', 'hosting_package_id' => $small->id,
        ])->assertRedirect();
        $this->assertDatabaseHas('account_operations', ['hosting_account_id' => $first->id, 'status' => 'queued']);
        $this->postJson(route('reseller.accounts.operate', $second), [
            'action' => 'package', 'hosting_package_id' => $large->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('hosting_package_id');
    }
}
