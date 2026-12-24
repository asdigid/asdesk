<?php

namespace Tests\Feature;

use App\Http\Middleware\IsolateWorkspaceSession;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class WebServerRefreshThrottleTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(IsolateWorkspaceSession::class);
    }

    public function test_inventory_polling_does_not_block_manual_web_server_refresh(): void
    {
        $this->actingAs(User::factory()->administrator()->create());

        for ($attempt = 0; $attempt < 8; $attempt++) {
            $this->getJson('/admin/live-inventory/999999')->assertNotFound();
        }

        $response = $this->postJson('/admin/web-server/operations', ['action' => 'web_scan']);

        $response->assertAccepted();
        $this->assertDatabaseHas('server_settings_operations', [
            'id' => $response->json('operation_id'), 'action' => 'web_scan', 'status' => 'queued',
        ]);
    }

    public function test_inventory_polling_does_not_exhaust_inventory_request_budget(): void
    {
        $this->actingAs(User::factory()->administrator()->create());

        for ($attempt = 0; $attempt < 31; $attempt++) {
            $this->getJson('/admin/live-inventory/999999')->assertNotFound();
        }

        $this->postJson('/admin/live-inventory', ['module' => 'web'])->assertAccepted();
        $this->assertDatabaseHas('server_settings_operations', ['action' => 'web_inventory_read', 'status' => 'queued']);
    }

    public function test_manual_web_server_operations_remain_rate_limited(): void
    {
        $this->actingAs(User::factory()->administrator()->create());

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/admin/web-server/operations', ['action' => 'invalid'])->assertUnprocessable();
        }

        $this->postJson('/admin/web-server/operations', ['action' => 'web_scan'])->assertTooManyRequests();
        $this->assertDatabaseCount('server_settings_operations', 0);
    }
}
