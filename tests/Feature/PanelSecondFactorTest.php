<?php

namespace Tests\Feature;

use App\Http\Middleware\IsolateWorkspaceSession;
use App\Models\HostingAccount;
use App\Models\User;
use App\Support\ClientTotp;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PanelSecondFactorTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withoutMiddleware(IsolateWorkspaceSession::class);
    }

    public function test_admin_login_and_file_actions_require_verification(): void
    {
        $password = 'PanelPassword123!';
        $secret = ClientTotp::secret();
        $admin = User::factory()->create(['is_admin' => true, 'is_active' => true, 'password' => $password]);
        $admin->forceFill(['client_totp_secret' => $secret])->save();
        DB::table('asdig_mfa_policy')->where('id', 1)->update(['admin_login' => true, 'admin_files' => true]);

        $this->post('/admin/login', ['email' => $admin->email, 'password' => $password])
            ->assertRedirect(route('admin.mfa.challenge'));
        $this->get(route('admin.dashboard'))->assertRedirect('/admin/mfa');
        $this->postJson(route('admin.file-workspace.operate'))->assertStatus(423);

        $code = ClientTotp::code($secret, intdiv(now()->timestamp, 30));
        $this->post('/admin/mfa', ['code' => $code])->assertRedirect(route('admin.dashboard'));
        $this->post('/admin/mfa', ['code' => $code])->assertSessionHasErrors('code');

        $this->travel(11)->minutes();
        $this->postJson(route('admin.file-workspace.operate'))->assertStatus(423)
            ->assertJsonPath('redirect', '/admin/mfa?files=1');
    }

    public function test_terminal_proxy_requires_its_own_verification_when_enabled(): void
    {
        $secret = ClientTotp::secret();
        $admin = User::factory()->administrator()->create();
        $admin->forceFill(['client_totp_secret' => $secret])->save();
        DB::table('asdig_mfa_policy')->where('id', 1)->update(['web_terminal' => true]);

        $this->actingAs($admin);
        $this->get(route('admin.web-terminal.authorize'))->assertForbidden();
        $this->get(route('admin.web-terminal.show'))->assertRedirect(route('admin.mfa.challenge', ['terminal' => 1]));

        $code = ClientTotp::code($secret, intdiv(now()->timestamp, 30));
        $this->post(route('admin.mfa.verify', ['terminal' => 1]), ['code' => $code])
            ->assertRedirect(route('admin.web-terminal.show'));
        $this->get(route('admin.web-terminal.authorize'))->assertNoContent();

        $this->travel(11)->minutes();
        $this->get(route('admin.web-terminal.authorize'))->assertForbidden();
    }

    public function test_client_file_action_requires_enrollment_when_policy_is_enabled(): void
    {
        $client = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        HostingAccount::factory()->create(['status' => 'active', 'login_user_id' => $client->id]);
        DB::table('asdig_mfa_policy')->where('id', 1)->update(['client_files' => true]);

        $this->actingAs($client)->postJson(route('client.files.operate'))->assertStatus(423)
            ->assertJsonPath('redirect', '/client/settings#security');
    }
}
