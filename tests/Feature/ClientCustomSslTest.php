<?php

namespace Tests\Feature;

use App\Http\Middleware\IsolateWorkspaceSession;
use App\Models\HostingAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class ClientCustomSslTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withoutMiddleware(IsolateWorkspaceSession::class);
    }

    private function client(): array
    {
        $user = User::factory()->create(['is_active' => true, 'is_admin' => false]);
        $account = HostingAccount::factory()->create(['login_user_id' => $user->id, 'status' => 'active', 'primary_domain' => 'owned.example.com']);
        $this->actingAs($user);

        return [$user, $account];
    }

    public function test_custom_workspace_renders_owned_target(): void
    {
        [$user,$account] = $this->client();
        $this->getJson('/client/domains?workspace=ssl&tab=custom')->assertOk()->assertSee('Generate a CSR')->assertSee('account-'.$account->id);
    }

    public function test_foreign_and_service_targets_are_refused_before_queueing(): void
    {
        $this->client();
        $foreign = HostingAccount::factory()->create(['status' => 'active']);
        foreach (['account-'.$foreign->id, 'panel', 'postfix'] as $target) {
            $this->postJson('/client/custom-ssl', ['target' => $target, 'action' => 'ssl_generate', 'kind' => 'csr'])->assertNotFound();
        }
        $this->assertDatabaseCount('server_settings_operations', 0);
    }

    public function test_invalid_certificate_sources_and_references_are_refused(): void
    {
        [$user,$account] = $this->client();
        $this->postJson('/client/custom-ssl', ['target' => 'account-'.$account->id, 'action' => 'ssl_preview', 'source' => 'managed', 'generated' => 1])->assertUnprocessable();
        $this->postJson('/client/custom-ssl', ['target' => 'account-'.$account->id, 'action' => 'ssl_install', 'review' => 9999, 'acknowledge' => true])->assertNotFound();
        $this->assertDatabaseCount('server_settings_operations', 0);
    }

    public function test_guests_and_admins_cannot_use_client_custom_ssl(): void
    {
        $this->postJson('/client/custom-ssl', ['action' => 'ssl_generate', 'target' => 'account-1'])->assertUnauthorized();
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_active' => true]));
        $this->postJson('/client/custom-ssl', ['action' => 'ssl_generate', 'target' => 'account-1'])->assertForbidden();
    }
}
