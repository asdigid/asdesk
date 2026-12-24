<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\WorkspaceSessionTestCase;

class ServerSettingsControllerTest extends WorkspaceSessionTestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function snapshot(): void
    {
        DB::table('server_settings_states')->insert(['id' => 1, 'facts' => json_encode(['hostname' => 'old.example.com', 'primary_ip' => '192.0.2.1', 'rdns' => [], 'ipv6' => false]), 'checked_at' => now()]);
    }

    public function test_only_administrators_can_access_settings_or_queue_operations(): void
    {
        $this->actingInWorkspace(User::factory()->create())->get('/admin/server-settings')->assertForbidden();
        $this->postJson('/admin/server-settings/operations', ['action' => 'check'])->assertForbidden();
        $this->getJson('/admin/server-settings/history?before=100')->assertForbidden();
        $this->getJson('/admin/setup-progress/server-operation/1')->assertForbidden();
        $this->assertDatabaseCount('server_settings_operations', 0);
    }

    public function test_settings_show_identity_and_ptr_checks_without_executing_privileged_commands(): void
    {
        $this->snapshot();
        $this->actingInWorkspace(User::factory()->administrator()->create())->get('/admin/server-settings')->assertOk()->assertSee('old.example.com')->assertSee('rDNS / PTR results')->assertSee('no public IPv6')->assertSee('Review Hostname Change');
    }

    public function test_settings_show_when_the_server_snapshot_is_stale(): void
    {
        DB::table('server_settings_states')->insert(['id' => 1, 'facts' => '{}', 'checked_at' => now()->subMinutes(8)]);

        $this->actingInWorkspace(User::factory()->administrator()->create())
            ->get('/admin/server-settings')->assertOk()->assertSee('Last snapshot:')->assertSee('The server worker snapshot is stale.');
    }

    public function test_ssl_workspace_shows_current_and_stale_inventory_snapshots(): void
    {
        DB::table('server_settings_states')->insert(['id' => 1, 'facts' => json_encode([
            'ssl_workspace' => ['rows' => [], 'lineages' => [], 'checked_at' => now()->subMinute()->toIso8601String()],
        ]), 'checked_at' => now()]);
        $this->actingInWorkspace(User::factory()->administrator()->create());

        $this->get('/admin/security/ssl-certificates?tab=installed')->assertOk()->assertSee('Snapshot current');

        DB::table('server_settings_states')->update(['facts' => json_encode([
            'ssl_workspace' => ['rows' => [], 'lineages' => [], 'checked_at' => now()->subMinutes(11)->toIso8601String()],
        ])]);
        $this->get('/admin/security/ssl-certificates?tab=installed')->assertOk()
            ->assertSee('Snapshot is stale; the next worker scan is pending.');
    }

    public function test_recent_history_loads_in_bounded_newest_first_batches(): void
    {
        $this->snapshot();
        $admin = User::factory()->administrator()->create();
        $this->actingInWorkspace($admin);
        $ids = [];
        for ($number = 1; $number <= 10; $number++) {
            $ids[] = DB::table('server_settings_operations')->insertGetId(['requested_by' => $admin->id, 'action' => 'check', 'status' => 'succeeded', 'stage' => 'complete', 'message' => 'Check '.$number, 'payload' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        }

        $this->get('/admin/server-settings')->assertOk()->assertSee('Advanced identity details')->assertSee('Load more')->assertViewHas('recent', static fn ($recent): bool => $recent->count() === 8 && (int) $recent->first()->id === $ids[9])->assertViewHas('recentHasMore', true);
        $this->getJson('/admin/server-settings/history?before='.$ids[2])->assertOk()->assertJsonCount(2, 'operations')->assertJsonPath('operations.0.message', 'Check 2')->assertJsonPath('operations.1.message', 'Check 1')->assertJsonPath('has_more', false);
        $this->getJson('/admin/server-settings/history?before=0')->assertUnprocessable();
    }

    public function test_recheck_queues_once_and_progress_excludes_private_payload(): void
    {
        $this->snapshot();
        $this->actingInWorkspace(User::factory()->administrator()->create());
        $id = $this->postJson('/admin/server-settings/operations', ['action' => 'check'])->assertAccepted()->json('operation_id');
        $this->postJson('/admin/server-settings/operations', ['action' => 'check'])->assertUnprocessable();
        $this->assertDatabaseCount('server_settings_operations', 1);
        $this->getJson('/admin/setup-progress/server-operation/'.$id)->assertOk()->assertJsonPath('kind', 'server-operation')->assertJsonPath('busy', true)->assertJsonMissingPath('payload');
    }

    public function test_hostname_change_requires_acknowledgement_and_matching_snapshot(): void
    {
        $this->snapshot();
        $admin = User::factory()->administrator()->create();
        $this->actingInWorkspace($admin);
        $input = ['action' => 'hostname', 'hostname' => 'new.example.com', 'expected_hostname' => 'old.example.com'];
        $this->postJson('/admin/server-settings/operations', $input)->assertUnprocessable()->assertJsonValidationErrors('acknowledge');
        $this->postJson('/admin/server-settings/operations', array_replace($input, ['acknowledge' => '1', 'expected_hostname' => 'stale.example.com']))->assertUnprocessable()->assertJsonValidationErrors('hostname');
        $this->assertDatabaseCount('server_settings_operations', 0);
        $this->postJson('/admin/server-settings/operations', $input + ['acknowledge' => '1'])->assertAccepted();
        $operation = DB::table('server_settings_operations')->where('action', 'hostname')->first();
        $this->assertSame('new.example.com', json_decode($operation->payload, true)['hostname']);
        $this->assertSame('old.example.com', json_decode(DB::table('server_settings_states')->find(1)->facts, true)['hostname']);
    }

    public function test_hostname_apply_does_not_require_dns_or_rdns_readiness(): void
    {
        $this->snapshot();
        $this->actingInWorkspace(User::factory()->administrator()->create());
        $this->postJson('/admin/server-settings/operations', ['action' => 'hostname', 'hostname' => 'new.example.com', 'expected_hostname' => 'old.example.com', 'acknowledge' => '1', 'preflight_id' => 999])->assertAccepted();
        $this->assertDatabaseCount('server_settings_operations', 1);
    }

    public function test_service_ssl_scan_is_readonly_and_uses_shared_progress(): void
    {
        $this->snapshot();
        $this->actingInWorkspace(User::factory()->administrator()->create());

        $id = $this->postJson('/admin/server-settings/operations', ['action' => 'ssl_scan'])->assertAccepted()->json('operation_id');
        $this->getJson('/admin/setup-progress/server-operation/'.$id)->assertOk()->assertJsonPath('name', 'Service certificate inventory')->assertJsonMissingPath('payload');
        $this->assertDatabaseHas('server_settings_operations', ['action' => 'ssl_scan', 'status' => 'queued']);
    }

    public function test_service_ssl_requires_current_inventory_available_targets_and_acknowledgement(): void
    {
        $this->snapshot();
        $facts = ['hostname' => 'old.example.com', 'service_ssl' => ['revision' => str_repeat('a', 64), 'targets' => [['id' => 'panel', 'label' => 'Panel', 'hostname' => 'manage.example.com', 'available' => true], ['id' => 'postfix', 'label' => 'SMTP', 'available' => false]]]];
        DB::table('server_settings_states')->where('id', 1)->update(['facts' => json_encode($facts)]);
        $this->actingInWorkspace(User::factory()->administrator()->create());
        $input = ['action' => 'ssl', 'services' => ['panel'], 'revision' => str_repeat('a', 64)];

        $this->postJson('/admin/server-settings/operations', $input)->assertUnprocessable()->assertJsonValidationErrors('acknowledge');
        $this->postJson('/admin/server-settings/operations', array_replace($input, ['acknowledge' => '1', 'revision' => str_repeat('b', 64)]))->assertUnprocessable()->assertJsonValidationErrors('services');
        $this->postJson('/admin/server-settings/operations', array_replace($input, ['acknowledge' => '1', 'services' => ['postfix']]))->assertUnprocessable()->assertJsonValidationErrors('services');
        $this->assertDatabaseCount('server_settings_operations', 0);
        Cache::forever('asdesk.mail.certificate_contact', 'certificates@example.com');
        $id = $this->postJson('/admin/server-settings/operations', $input + ['acknowledge' => '1', 'certificate_path' => '/tmp/untrusted', 'hostname' => 'attacker.example.com', 'email' => 'attacker@example.com'])->assertAccepted()->json('operation_id');
        $payload = json_decode(DB::table('server_settings_operations')->find($id)->payload, true);
        $this->assertCount(3, $payload);
        $this->assertSame(['panel'], $payload['services']);
        $this->assertSame(str_repeat('a', 64), $payload['revision']);
        $this->assertSame('certificates@example.com', $payload['email']);
        $this->assertSame(str_repeat('a', 64), $payload['revision']);
        $this->get('/admin/server-settings')->assertOk()->assertSee('Service SSL')->assertSee('manage.example.com');
    }

    public function test_dns_readiness_can_be_queued_without_mutation_acknowledgement(): void
    {
        $this->snapshot();
        $this->actingInWorkspace(User::factory()->administrator()->create())->postJson('/admin/server-settings/operations', ['action' => 'preflight', 'hostname' => 'new.example.com', 'expected_hostname' => 'old.example.com'])->assertAccepted();
        $this->assertDatabaseHas('server_settings_operations', ['action' => 'preflight', 'status' => 'queued']);
        $this->assertDatabaseMissing('server_settings_operations', ['action' => 'hostname']);
    }
}
