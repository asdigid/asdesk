<?php

namespace Tests\Feature;

use App\Http\Middleware\IsolateWorkspaceSession;
use App\Models\AccountOperation;
use App\Models\HostingAccount;
use App\Models\Reseller;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DedicatedHostingIpTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_allocates_only_inventory_addresses_and_cannot_release_a_reserved_ip(): void
    {
        $this->withoutVite()->withoutMiddleware([IsolateWorkspaceSession::class, ThrottleRequests::class]);
        $admin = User::factory()->administrator()->create();
        $login = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        $reseller = Reseller::factory()->create(['login_user_id' => $login->id, 'login_enabled' => true, 'privileges' => ['dedicated_ip']]);
        $account = HostingAccount::factory()->create(['reseller_id' => $reseller->id, 'status' => 'active']);
        $second = HostingAccount::factory()->create(['reseller_id' => $reseller->id, 'status' => 'active']);
        $foreign = HostingAccount::factory()->create(['status' => 'active']);

        $this->actingAs($admin)->get(route('admin.resellers.ips.index'))->assertOk()->assertSee('No addresses allocated.');
        DB::table('server_settings_states')->insert([
            'id' => 1,
            'checked_at' => now(),
            'facts' => json_encode(['primary_ip' => '192.0.2.10', 'network' => ['addresses' => [
                ['address' => '192.0.2.10', 'scope' => 'global'],
                ['address' => '192.0.2.11', 'scope' => 'global'],
            ]]], JSON_THROW_ON_ERROR),
        ]);
        $this->postJson(route('admin.resellers.ips.allocate'), ['reseller_id' => $reseller->id, 'address' => '192.0.2.10'])
            ->assertUnprocessable()->assertJsonValidationErrors('address');
        $this->post(route('admin.resellers.ips.allocate'), ['reseller_id' => $reseller->id, 'address' => '192.0.2.11'])->assertRedirect();
        $ip = DB::table('dedicated_hosting_ips')->sole();
        $this->actingAs($login)->get(route('reseller.workspace.show', 'ip'))->assertOk()->assertSee('192.0.2.11');
        $this->post(route('reseller.hosting.ip.assign', $foreign), ['ip' => $ip->id])->assertNotFound();
        $this->post(route('reseller.hosting.ip.assign', $account), ['ip' => $ip->id])->assertRedirect();
        $operation = AccountOperation::query()->sole();
        $this->assertSame('dedicated_ip', $operation->action);
        $this->assertSame(['previous' => null, 'target' => $ip->id], $operation->payload['changes']);
        $this->assertDatabaseHas('dedicated_hosting_ips', ['id' => $ip->id, 'reserved_by_operation' => $operation->id, 'hosting_account_id' => null]);

        $this->postJson(route('reseller.hosting.ip.assign', $second), ['ip' => $ip->id])->assertUnprocessable();
        $this->actingAs($admin)->deleteJson(route('admin.resellers.ips.release', $ip->id))->assertUnprocessable();
    }

    public function test_only_the_allocated_reseller_with_permission_can_use_an_address(): void
    {
        $this->withoutVite()->withoutMiddleware([IsolateWorkspaceSession::class, ThrottleRequests::class]);
        $login = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        $reseller = Reseller::factory()->create(['login_user_id' => $login->id, 'login_enabled' => true]);
        $account = HostingAccount::factory()->create(['reseller_id' => $reseller->id, 'status' => 'active']);
        $owner = Reseller::factory()->create();
        $ip = DB::table('dedicated_hosting_ips')->insertGetId(['address' => '192.0.2.12', 'reseller_id' => $owner->id]);

        $this->actingAs($login)->post(route('reseller.hosting.ip.assign', $account), ['ip' => $ip])->assertForbidden();
        $reseller->forceFill(['privileges' => ['dedicated_ip']])->save();
        $this->post(route('reseller.hosting.ip.assign', $account), ['ip' => $ip])->assertNotFound();
        $this->assertDatabaseCount('account_operations', 0);
    }
}
