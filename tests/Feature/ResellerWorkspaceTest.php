<?php

namespace Tests\Feature;

use App\Http\Middleware\IsolateWorkspaceSession;
use App\Models\HostingAccount;
use App\Models\Reseller;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ResellerWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(IsolateWorkspaceSession::class);
    }

    public function test_administrator_can_link_an_existing_panel_user_when_creating_a_reseller(): void
    {
        $this->withoutVite();
        $admin = User::factory()->administrator()->create();
        $login = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        $originalPassword = $login->password;

        $this->actingAs($admin)->postJson(route('admin.resellers.store'), [
            'name' => 'Linked reseller',
            'contact_email' => 'billing@example.test',
            'login_email' => strtoupper($login->email),
            'is_active' => true,
        ])->assertCreated();

        $reseller = Reseller::query()->where('name', 'Linked reseller')->sole();
        $this->assertEquals($login->id, $reseller->login_user_id);
        $this->assertSame($originalPassword, $login->fresh()->password);
        $this->post('/admin/logout');

        $this->post('/reseller/login', ['email' => $login->email, 'password' => 'password'])
            ->assertRedirect(route('reseller.dashboard'));
        $this->get('/reseller')->assertOk()->assertSee('Linked reseller')
            ->assertSee('Choose workspace login')->assertSee($login->email)->assertSee('Sign in to Client');
        HostingAccount::factory()->create(['login_user_id' => $login->id, 'status' => 'active']);
        $this->get('/reseller')->assertOk()->assertSee('Open Client workspace')->assertDontSee('Sign in to Client');
    }

    public function test_administrator_can_link_an_existing_reseller_from_settings(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->administrator()->create());
        $reseller = Reseller::factory()->create();
        $login = User::factory()->create(['is_admin' => false, 'is_active' => true]);

        $settings = route('admin.resellers.settings', $reseller);
        $this->get($settings)->assertOk()->assertSee('Link existing login');
        $this->post(route('admin.resellers.settings.save', $reseller), [
            'mode' => 'login',
            'email' => $login->email,
            'link_existing_login' => 1,
            'login_active' => 1,
        ])->assertRedirect($settings);
        $this->assertEquals($login->id, $reseller->fresh()->login_user_id);
        $this->get($settings)->assertOk()->assertSee($login->email)->assertSee('Save sign-in access');
    }

    public function test_reseller_creation_rejects_ineligible_panel_logins(): void
    {
        $admin = User::factory()->administrator()->create();
        $usedLogin = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        Reseller::factory()->create(['login_user_id' => $usedLogin->id]);

        $this->actingAs($admin);
        foreach ([$admin, $usedLogin, User::factory()->suspended()->create()] as $login) {
            $this->postJson(route('admin.resellers.store'), [
                'name' => 'Invalid linked reseller',
                'contact_email' => 'billing@example.test',
                'login_email' => $login->email,
                'is_active' => true,
            ])->assertUnprocessable()->assertJsonValidationErrors('login_email');
        }
        $this->assertDatabaseMissing('resellers', ['name' => 'Invalid linked reseller']);
    }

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
