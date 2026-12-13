<?php

namespace Tests\Feature;

use App\Http\Middleware\IsolateWorkspaceSession;
use App\Models\HostingAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ClientSslInventoryTest extends TestCase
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
        $u = User::factory()->create(['is_active' => true, 'is_admin' => false]);
        HostingAccount::factory()->create(['login_user_id' => $u->id, 'status' => 'active']);
        $this->actingAs($u);

        return $u;
    }

    public function test_client_can_queue_metadata_refresh_but_cannot_supply_worker_payload(): void
    {
        $u = $this->client();
        $this->postJson('/client/ssl-inventory', ['action' => 'ssl_install', 'target' => 'panel'])->assertAccepted();
        $row = DB::table('server_settings_operations')->first();
        $this->assertSame('client_ssl_inventory', $row->action);
        $this->assertSame('{}', $row->payload);
        $this->assertSame($u->id, (int) $row->requested_by);
    }

    public function test_progress_exposes_no_private_result(): void
    {
        $u = $this->client();
        $id = DB::table('server_settings_operations')->insertGetId(['requested_by' => $u->id, 'action' => 'client_ssl_inventory', 'payload' => '{}', 'result' => '{"private":"DO-NOT-EXPOSE"}', 'status' => 'succeeded', 'stage' => 'complete', 'message' => 'private details', 'created_at' => now(), 'updated_at' => now()]);
        $this->getJson('/client/ssl-inventory/'.$id)->assertOk()->assertJsonPath('done', true)->assertDontSee('DO-NOT-EXPOSE')->assertDontSee('private details');
        $this->client();
        $this->getJson('/client/ssl-inventory/'.$id)->assertNotFound();
    }

    public function test_inactive_client_is_refused(): void
    {
        $u = $this->client();
        $u->forceFill(['is_active' => false])->save();
        $this->actingAs($u->fresh());
        $this->postJson('/client/ssl-inventory')->assertForbidden();
    }
}
