<?php

namespace Tests\Feature;

use App\Http\Middleware\IsolateWorkspaceSession;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DirectoryCleanupTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withoutMiddleware(IsolateWorkspaceSession::class);
    }

    public function test_page_and_scan_are_admin_only(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false, 'is_active' => true]));
        $this->get('/admin/domains/directory-cleanup')->assertForbidden();
        $this->postJson('/admin/domains/directory-cleanup', ['mode' => 'scan'])->assertForbidden();
        $this->assertDatabaseCount('server_settings_operations', 0);
    }

    public function test_admin_can_open_page_and_queue_a_scan(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_active' => true]));
        $this->get('/admin/domains/directory-cleanup')->assertOk()->assertSee('Scan directories')->assertSee('data-csrf=', false)->assertSee('data-sidebar-child="directory-cleanup"', false);
        $this->get('/admin/domains')->assertOk()->assertDontSee('data-domain-cleanup-tab', false)->assertDontSee('data-cleanup-rows', false);
        $this->postJson('/admin/domains/directory-cleanup', ['mode' => 'scan'])->assertAccepted();
        $this->assertDatabaseHas('server_settings_operations', ['action' => 'directory_cleanup', 'status' => 'queued']);
    }

    public function test_deletion_requires_keyword_and_checkbox(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_active' => true]));
        $this->postJson('/admin/domains/directory-cleanup', ['mode' => 'delete', 'scan' => 1, 'key' => str_repeat('a', 64)])->assertUnprocessable();
        $this->assertDatabaseCount('server_settings_operations', 0);
    }

    public function test_scan_from_another_actor_is_not_accepted(): void
    {
        $other = User::factory()->create(['is_admin' => true, 'is_active' => true]);
        $id = DB::table('server_settings_operations')->insertGetId(['action' => 'directory_cleanup', 'requested_by' => $other->id, 'payload' => '{"mode":"scan"}', 'status' => 'succeeded', 'stage' => 'complete', 'message' => 'Complete', 'finished_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_active' => true]));
        $this->postJson('/admin/domains/directory-cleanup', ['mode' => 'delete', 'scan' => $id, 'key' => str_repeat('a', 64), 'confirmation' => 'DELETE', 'acknowledge' => true])->assertNotFound();
        $this->getJson('/admin/directory-cleanup/'.$id)->assertNotFound();
    }
}
