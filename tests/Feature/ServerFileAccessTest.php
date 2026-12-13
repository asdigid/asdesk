<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\ClientTotp;
use App\Support\ServerFileTotp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ServerFileAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_rfc_totp_vectors_and_replay(): void
    {
        $secret = '12345678901234567890';
        $this->assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', ServerFileTotp::key($secret));
        $this->assertSame('287082', ServerFileTotp::code($secret, 1));
        $this->assertSame('081804', ServerFileTotp::code($secret, 37037036));
        $this->assertSame(1, ServerFileTotp::match($secret, '287082', 59, 0));
        $this->assertNull(ServerFileTotp::match($secret, '287082', 59, 1));
    }

    public function test_root_explorer_and_operations_require_a_grant(): void
    {
        $this->actingAs(User::factory()->administrator()->create());
        $this->get('/admin/file-manager/explorer?server=1')->assertRedirect(route('admin.file-workspace.server-access'));
        $this->postJson('/admin/file-manager/actions', ['scope' => 'server', 'action' => 'list'])->assertForbidden();
        $this->get('/admin/file-manager/explorer')->assertOk();
    }

    public function test_server_mode_can_unlock_with_password_only_when_policy_is_off(): void
    {
        $user = User::factory()->administrator()->create();
        DB::table('asdig_mfa_policy')->where('id', 1)->update(['server_mode' => false]);
        $this->actingAs($user);
        $this->get('/admin/file-manager/server-access')
            ->assertOk()
            ->assertDontSee('name="code"', false);

        $this->post('/admin/file-manager/server-access', ['password' => 'wrong'])->assertUnprocessable();
        $this->post('/admin/file-manager/server-access', ['password' => 'password', 'duration_minutes' => 5])
            ->assertRedirect(route('admin.file-workspace.explorer', ['server' => 1]))
            ->assertSessionHas('server-file-grant')
            ->assertSessionMissing('panel_mfa');
    }

    public function test_recovery_code_unlocks_once_and_normal_mode_revokes_grant(): void
    {
        $user = User::factory()->administrator()->create();
        $legacyCode = str_repeat('a', 24);
        $code = str_repeat('b', 16);
        $user->forceFill([
            'client_totp_secret' => ClientTotp::secret(),
            'client_recovery_codes' => [hash('sha256', $code)],
        ])->save();
        DB::table('server_file_mfa')->insert([
            'user_id' => $user->id,
            'secret' => Crypt::encryptString(random_bytes(20)),
            'recovery_hashes' => json_encode([hash('sha256', $legacyCode)], JSON_THROW_ON_ERROR),
            'last_step' => 0,
        ]);

        $this->actingAs($user);
        $this->post('/admin/file-manager/server-access', ['password' => 'wrong', 'code' => $code])->assertUnprocessable();
        $this->post('/admin/file-manager/server-access', ['password' => 'password', 'code' => $legacyCode])->assertUnprocessable();
        $response = $this->post('/admin/file-manager/server-access', ['password' => 'password', 'code' => $code]);
        $response->assertRedirect(route('admin.file-workspace.explorer', ['server' => 1]));
        $response->assertSessionHas('server-file-grant');
        $cookieName = config('session.cookie');
        $cookie = $response->getCookie($cookieName, false);
        $this->assertNotNull($cookie);
        $this->withUnencryptedCookie($cookieName, $cookie->getValue());
        $this->get('/admin/file-manager/explorer?server=1')->assertOk();
        $this->get('/admin/file-manager/explorer')->assertOk();
        $this->postJson('/admin/file-manager/actions', ['scope' => 'server', 'action' => 'list'])->assertForbidden();
        $this->post('/admin/file-manager/server-access', ['password' => 'password', 'code' => $code])->assertUnprocessable();
    }
}
