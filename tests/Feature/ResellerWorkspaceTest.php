<?php

namespace Tests\Feature;

use App\Models\HostingAccount;
use App\Models\Reseller;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ResellerWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_reseller_cannot_operate_another_resellers_account_or_access_admin_routes(): void
    {
        $user = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        $owner = Reseller::factory()->create(['is_active' => true]);
        $owner->forceFill(['login_user_id' => $user->id, 'privileges' => ['suspend']])->save();
        $other = Reseller::factory()->create();
        $account = HostingAccount::factory()->create(['reseller_id' => $other->id]);

        $this->actingAs($user)->post(route('reseller.accounts.operate', $account), ['action' => 'suspend'])->assertNotFound();
        $this->get(route('admin.resellers.index'))->assertForbidden();
        $this->assertDatabaseMissing('account_operations', ['hosting_account_id' => $account->id]);
    }

    public function test_owned_account_still_requires_the_specific_privilege(): void
    {
        $user = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        $owner = Reseller::factory()->create(['is_active' => true]);
        $owner->forceFill(['login_user_id' => $user->id, 'privileges' => []])->save();
        $account = HostingAccount::factory()->create(['reseller_id' => $owner->id]);

        $this->actingAs($user)->post(route('reseller.accounts.operate', $account), ['action' => 'suspend'])->assertForbidden();
        $this->assertDatabaseMissing('account_operations', ['hosting_account_id' => $account->id]);
    }
}
