<?php

namespace Tests\Feature;

use App\Http\Middleware\IsolateWorkspaceSession;
use App\Models\HostingAccount;
use App\Models\HostingDomain;
use App\Models\User;
use App\Support\ClientTotp;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class ClientSettingsTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withoutMiddleware(IsolateWorkspaceSession::class);
    }

    private function client(): User
    {
        $user = User::factory()->create(['is_admin' => false, 'is_active' => true, 'password' => 'OriginalSecret123!']);
        HostingAccount::factory()->create(['status' => 'active', 'login_user_id' => $user->id]);

        return $user;
    }

    public function test_verified_email_can_create_and_link_a_second_hosting_account(): void
    {
        config(['mail.default' => 'smtp', 'mail.from.address' => 'panel@example.test']);
        $mailer = app('mail.manager')->mailer('array');
        Mail::shouldReceive('mailer')->with('smtp')->twice()->andReturn($mailer);
        Process::fake(['*client-pam-auth*' => Process::result()]);

        $accounts = HostingAccount::factory()->count(2)->create(['status' => 'active']);
        foreach ($accounts as $account) {
            $linuxUser = User::factory()->create(['linux_hosting_account_id' => $account->id, 'is_active' => true]);
            $this->actingAs($linuxUser)->postJson('/client/settings', [
                'action' => 'send_email_link',
                'email' => 'owner@example.test',
                'current_password' => 'Linux-account-password!',
            ])->assertOk();

            $message = $mailer->getSymfonyTransport()->messages()->last()->getOriginalMessage();
            $this->assertSame('owner@example.test', $message->getTo()[0]->getAddress());
            $this->assertSame(1, preg_match('/code is ([0-9]{6})/', $message->getTextBody(), $matches));

            $this->postJson('/client/settings', [
                'action' => 'confirm_email_link',
                'code' => $matches[1],
                'password' => 'Shared-panel-password!',
                'password_confirmation' => 'Shared-panel-password!',
            ])->assertOk()->assertSessionMissing('client_email_link');
        }

        $login = User::query()->where('email', 'owner@example.test')->sole();
        $this->assertEqualsCanonicalizing($accounts->modelKeys(), $login->clientAccounts()->pluck('id')->all());
    }

    public function test_wrong_panel_password_cannot_link_an_account_to_an_existing_email(): void
    {
        $linkedLogin = $this->client();
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $linuxUser = User::factory()->create(['linux_hosting_account_id' => $account->id, 'is_active' => true]);

        $this->actingAs($linuxUser)->withSession([
            'client_email_link' => [
                'user' => $linuxUser->id,
                'account' => $account->id,
                'email' => $linkedLogin->email,
                'code' => Hash::make('123456'),
                'expires' => now()->addMinutes(10)->timestamp,
                'attempts' => 0,
            ],
        ])->postJson('/client/settings', [
            'action' => 'confirm_email_link',
            'code' => '123456',
            'password' => 'Wrong-panel-password!',
        ])->assertUnprocessable()->assertJsonValidationErrors('password');

        $this->assertNull($account->fresh()->login_user_id);
    }

    public function test_administrator_can_reset_a_linked_panel_password(): void
    {
        $login = $this->client();
        $account = $login->clientAccounts()->firstOrFail();

        $this->actingAs(User::factory()->administrator()->create())->post(
            route('admin.hosting-accounts.client-login', $account), [
                'action' => 'reset_password',
                'password' => 'New-panel-password!',
                'password_confirmation' => 'New-panel-password!',
            ],
        )->assertRedirectToRoute('admin.hosting-accounts.show', $account);

        $this->assertTrue(Hash::check('New-panel-password!', $login->fresh()->password));
    }

    public function test_only_active_clients_can_open_settings(): void
    {
        $this->get('/client/settings')->assertRedirect();
        $this->actingAs(User::factory()->create(['is_admin' => true]))->get('/client/settings')->assertForbidden();
        $this->actingAs(User::factory()->create(['is_admin' => false, 'is_active' => true]))->get('/client/settings')->assertForbidden();
        $this->flushSession();
        $user = $this->client();
        $this->actingAs($user)->get('/client/settings')->assertOk()->assertSee('Two-factor authentication')->assertSee('Active sessions');
        $user->is_active = false;
        $user->save();
        $this->get('/client/settings')->assertForbidden();
    }

    public function test_profile_changes_do_not_accept_privileges_or_email(): void
    {
        $user = $this->client();
        $this->actingAs($user)->postJson('/client/settings', ['action' => 'profile', 'name' => '<script>example</script>', 'is_admin' => true, 'email' => 'other@example.test'])->assertOk();
        $this->assertFalse((bool) $user->fresh()->is_admin);
        $this->assertSame($user->email, $user->fresh()->email);
        $this->get('/client/settings')->assertSee('&lt;script&gt;example&lt;/script&gt;', false)->assertDontSee('<script>example</script>', false);
    }

    public function test_password_requires_current_password_and_updates_only_own_login(): void
    {
        $user = $this->client();
        $other = $this->client();
        $body = ['action' => 'password', 'current_password' => 'Wrong', 'password' => 'NewSecret123456!', 'password_confirmation' => 'NewSecret123456!'];
        $this->actingAs($user)->postJson('/client/settings', $body)->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $body['current_password'] = 'OriginalSecret123!';
        $this->postJson('/client/settings', $body)->assertOk();
        $this->assertTrue(Hash::check('NewSecret123456!', $user->fresh()->password));
        $this->assertTrue(Hash::check('OriginalSecret123!', $other->fresh()->password));
    }

    public function test_linux_credentials_cannot_be_changed_through_panel_password(): void
    {
        $user = $this->client();
        $user->forceFill(['linux_hosting_account_id' => $user->clientAccounts()->first()->id])->save();
        $this->actingAs($user)->postJson('/client/settings', ['action' => 'password', 'current_password' => 'OriginalSecret123!'])->assertForbidden();
    }

    public function test_totp_matches_known_vector_and_rejects_replays(): void
    {
        $this->travelTo(Carbon::createFromTimestampUTC(59));
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        $this->assertSame('287082', ClientTotp::code($secret, 1));
        $this->assertSame(1, ClientTotp::step($secret, '287082'));
        $this->assertNull(ClientTotp::step($secret, '287082', 1));
        $this->assertNull(ClientTotp::step($secret, '000000'));
    }

    public function test_enrollment_verifies_before_enabling_and_hides_stored_secrets(): void
    {
        $this->freezeTime();
        $user = $this->client();
        $setup = $this->actingAs($user)->postJson('/client/settings', ['action' => 'setup', 'current_password' => 'OriginalSecret123!'])->assertOk()->json();
        $this->assertNull($user->fresh()->client_totp_secret);
        $this->postJson('/client/settings', ['action' => 'enable', 'current_password' => 'OriginalSecret123!', 'code' => 'invalid'])->assertUnprocessable();
        $result = $this->postJson('/client/settings', ['action' => 'enable', 'current_password' => 'OriginalSecret123!', 'code' => ClientTotp::code($setup['secret'], intdiv(now()->timestamp, 30))])->assertOk();
        $this->assertCount(8, $result->json('recovery_codes'));
        $this->assertSame($setup['secret'], $user->fresh()->client_totp_secret);
        $this->assertNotSame($setup['secret'], DB::table('users')->where('id', $user->id)->value('client_totp_secret'));
        $this->assertArrayNotHasKey('client_totp_secret', $user->fresh()->toArray());
        $this->assertArrayNotHasKey('client_recovery_codes', $user->fresh()->toArray());
    }

    public function test_second_factor_blocks_other_client_routes_and_consumes_recovery_once(): void
    {
        $user = $this->client();
        $secret = ClientTotp::secret();
        $user->forceFill(['client_totp_secret' => $secret, 'client_recovery_codes' => [hash('sha256', 'single-use-recovery')]])->save();
        $this->actingAs($user)->get('/client/settings')->assertRedirect('/client/settings/verify');
        $this->getJson('/client/management/cron')->assertStatus(423);
        $this->get('/client/settings/verify')->assertOk();
        $this->postJson('/client/settings/verify', ['code' => 'single-use-recovery'])->assertOk();
        $this->assertSame([], $user->fresh()->client_recovery_codes);
        $this->get('/client/settings')->assertOk();
        $this->postJson('/client/settings/verify', ['code' => 'single-use-recovery'])->assertUnprocessable();
    }

    public function test_challenge_does_not_allow_arbitrary_redirects(): void
    {
        $this->freezeTime();
        $user = $this->client();
        $secret = ClientTotp::secret();
        $user->forceFill(['client_totp_secret' => $secret])->save();
        $this->actingAs($user)->postJson('/client/settings/verify', ['code' => ClientTotp::code($secret, intdiv(now()->timestamp, 30)), 'redirect' => 'https://evil.example'])->assertOk()->assertJsonPath('redirect', '/client');
    }

    public function test_signin_history_is_scoped_to_the_current_user(): void
    {
        $user = $this->client();
        $other = $this->client();
        DB::table('client_login_events')->insert([
            ['user_id' => $user->id, 'ip_address' => '192.0.2.10', 'user_agent' => 'Own browser', 'created_at' => now()],
            ['user_id' => $other->id, 'ip_address' => '192.0.2.20', 'user_agent' => 'Private browser', 'created_at' => now()],
        ]);
        $this->actingAs($user)->get('/client/settings')->assertOk()->assertSee('Own browser')->assertDontSee('Private browser')->assertDontSee('192.0.2.20');
    }

    public function test_expired_authenticator_setup_cannot_be_enabled(): void
    {
        $user = $this->client();
        $this->actingAs($user)->withSession(['client_totp_setup' => ['secret' => ClientTotp::secret(), 'expires' => now()->subMinute()->timestamp]])
            ->postJson('/client/settings', ['action' => 'enable', 'current_password' => 'OriginalSecret123!', 'code' => '123456'])->assertUnprocessable();
        $this->assertNull($user->fresh()->client_totp_secret);
    }

    public function test_dashboard_does_not_count_deleted_or_failed_websites(): void
    {
        $user = $this->client();
        $account = $user->clientAccounts()->first();
        foreach (['active', 'failed', 'deleted'] as $status) {
            HostingDomain::query()->create(['hosting_account_id' => $account->id, 'name' => $status.'.'.$account->primary_domain, 'kind' => 'subdomain', 'status' => $status, 'document_root' => '/home/'.$account->username.'/domains/'.$status.'/public_html', 'php_version' => '8.4', 'ssl_requested' => false, 'ssl_status' => 'not_requested', 'dns_status' => 'ready', 'stage' => 'complete', 'created_by' => $user->id]);
        }
        $this->actingAs($user)->get('/client')->assertOk()->assertViewHas('dashboard', fn ($dashboard) => $dashboard['subdomains'] === 1);
        $other = $this->client()->clientAccounts()->first();
        $this->get('/client?account='.$other->id)->assertNotFound();
    }

    public function test_real_password_login_records_history_and_requires_second_factor(): void
    {
        $user = $this->client();
        $user->forceFill(['client_totp_secret' => ClientTotp::secret()])->save();
        $this->post('/client/login', ['email' => $user->email, 'password' => 'OriginalSecret123!'])->assertRedirect('/client');
        $this->get('/client')->assertRedirect('/client/settings/verify');
        $this->assertDatabaseHas('client_login_events', ['user_id' => $user->id]);
    }

    public function test_revoking_sessions_does_not_touch_another_users_sessions(): void
    {
        config(['session.driver' => 'database']);
        $user = $this->client();
        $other = $this->client();
        foreach (['own-other' => $user->id, 'foreign' => $other->id] as $id => $owner) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $owner, 'payload' => '', 'last_activity' => now()->timestamp]);
        }
        $this->actingAs($user)->postJson('/client/settings', ['action' => 'sessions', 'current_password' => 'OriginalSecret123!'])->assertOk();
        $this->assertDatabaseMissing('sessions', ['id' => 'own-other']);
        $this->assertDatabaseHas('sessions', ['id' => 'foreign']);
    }

    public function test_dashboard_uses_only_own_usage_samples_for_selected_month(): void
    {
        $this->travelTo(Carbon::parse('2026-11-20 12:00:00 UTC'));
        $user = $this->client();
        $account = $user->clientAccounts()->first();
        $other = $this->client()->clientAccounts()->first();
        DB::table('reseller_usage_samples')->insert([
            ['hosting_account_id' => $account->id, 'metric' => 'bandwidth', 'period' => '2026-11', 'bytes' => 1073741824, 'measured_at' => now()],
            ['hosting_account_id' => $account->id, 'metric' => 'bandwidth', 'period' => '2026-10', 'bytes' => 2147483648, 'measured_at' => now()],
            ['hosting_account_id' => $other->id, 'metric' => 'bandwidth', 'period' => '2026-11', 'bytes' => 999999, 'measured_at' => now()],
        ]);
        $this->actingAs($user)->get('/client')->assertOk()->assertViewHas('dashboard', fn ($dashboard) => $dashboard['usage']['bandwidth']['value'] === 1.0);
        $this->get('/client?period=previous')->assertOk()->assertViewHas('dashboard', fn ($dashboard) => $dashboard['usage']['bandwidth']['value'] === 2.0);
    }
}
