<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\HostingAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Tests\WorkspaceSessionTestCase;

class AdminDashboardControllerTest extends WorkspaceSessionTestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_redirects_guests_to_sign_in(): void
    {
        $this->get('/admin')->assertRedirectToRoute('login');
    }

    public function test_forbids_clients_from_admin_dashboard(): void
    {
        $user = User::factory()->create();

        $this->actingInWorkspace($user)->get('/admin')->assertForbidden();
    }

    public function test_revokes_dashboard_access_for_suspended_administrator(): void
    {
        $user = User::factory()->administrator()->suspended()->create();

        $this->actingInWorkspace($user)->get('/admin')->assertForbidden();
    }

    public function test_renders_dashboard_and_escapes_administrator_name(): void
    {
        $user = User::factory()->administrator()->create(['name' => '<script>alert(1)</script>']);

        $response = $this->actingInWorkspace($user)->get('/admin');

        $response->assertOk()->assertSee('Administrator access is ready.')
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_counts_account_states_and_uses_completion_time_for_recent_backups(): void
    {
        $this->travelTo(now()->startOfMinute());
        $admin = User::factory()->administrator()->create();
        HostingAccount::factory()->create(['status' => 'active']);
        HostingAccount::factory()->create(['status' => 'suspended']);
        HostingAccount::factory()->create(['status' => 'pending']);
        foreach ([
            ['queued', now()->subDays(3), null, 'suspend'],
            ['failed', now()->subDays(2), now()->subDays(2), 'resume'],
            ['failed', now()->subHours(2), now()->subHours(2), 'resume'],
            ['succeeded', now()->subHour(), now()->subHour(), 'backup'],
            ['succeeded', now()->subDays(2), now()->subDays(2), 'backup'],
        ] as [$status, $updatedAt, $finishedAt, $action]) {
            DB::table('account_operations')->insert([
                'account_username' => 'testuser', 'action' => $action, 'payload' => '{}',
                'status' => $status, 'stage' => 'complete', 'requested_by' => $admin->id,
                'message' => 'PRIVATE_DIAGNOSTIC_TOKEN', 'created_at' => now()->subDays(4),
                'updated_at' => $updatedAt, 'finished_at' => $finishedAt,
            ]);
        }

        $this->actingInWorkspace($admin)->get('/admin')->assertOk()
            ->assertViewHas('cards', function (array $cards): bool {
                $values = collect($cards)->pluck('value', 'label');

                return $values['Hosting accounts'] === 3
                    && $values['Active accounts'] === 1
                    && $values['Suspended accounts'] === 1
                    && $values['Successful backups · 24h'] === 1;
            })
            ->assertViewHas('queues', function (array $queues): bool {
                $accounts = collect($queues)->firstWhere('label', 'Accounts & Backups');

                return $accounts['queued'] === 1 && $accounts['failed'] === 1;
            })
            ->assertDontSee('PRIVATE_DIAGNOSTIC_TOKEN');
    }

    public function test_shows_snapshot_time_and_excludes_uninstalled_services(): void
    {
        $admin = User::factory()->administrator()->create();
        DB::table('server_settings_states')->insert([
            'id' => 1, 'checked_at' => now(),
            'facts' => json_encode(['startup_services' => [
                'checked_at' => '2026-11-01T01:02:03+00:00',
                'services' => [
                    ['id' => 'nginx.service', 'name' => 'NGINX', 'installed' => true, 'state' => 'active', 'startup' => 'enabled'],
                    ['id' => 'not-installed.service', 'name' => 'Absent Service', 'installed' => false, 'state' => 'inactive'],
                ],
            ]]),
        ]);

        $this->actingInWorkspace($admin)->get('/admin')->assertOk()
            ->assertSee('01 Nov, 08:02 WIB')
            ->assertSee('NGINX')->assertDontSee('Absent Service')
            ->assertSee('No operations recorded yet.');
        $this->get('/admin?dashboard_cards=1')->assertOk()
            ->assertSee('data-dashboard-update="memory"', false)
            ->assertSee('data-dashboard-checked=', false)
            ->assertDontSee('<!DOCTYPE html>', false);
    }

    public function test_live_service_status_replaces_stale_state_without_reusing_runtime_controls(): void
    {
        $this->actingInWorkspace(User::factory()->administrator()->create());
        DB::table('server_settings_states')->insert([
            'id' => 1, 'checked_at' => now(),
            'facts' => json_encode(['startup_services' => [
                'checked_at' => '2026-11-01T01:02:03+00:00',
                'services' => [
                    ['id' => 'postfix.service', 'installed' => true, 'state' => 'inactive',
                        'substate' => 'dead', 'startup' => 'enabled', 'runtime_actions' => ['start']],
                ],
            ]], JSON_THROW_ON_ERROR),
        ]);
        Process::fake(['*systemctl*' => Process::result(
            output: "Id=postfix.service\nNames=postfix.service\nActiveState=active\nSubState=running\nUnitFileState=enabled\nMainPID=1234\n",
        )]);

        $this->getJson('/admin/service-monitor/status?dashboard=1')->assertOk()
            ->assertJsonPath('inventory.services.0.state', 'active')
            ->assertJsonPath('inventory.services.0.runtime_actions', []);
        $this->getJson('/admin/service-monitor/status')->assertOk()
            ->assertJsonPath('inventory.services.0.state', 'inactive');
        Process::fake(['*systemctl*' => Process::result(exitCode: 1)]);
        $this->getJson('/admin/service-monitor/status?dashboard=1')->assertOk()
            ->assertJsonPath('inventory.checked_at', '2026-11-01T01:02:03+00:00')
            ->assertJsonPath('inventory.services.0.state', 'inactive');
    }

    public function test_healthy_check_details_start_expanded(): void
    {
        $check = ['label' => 'SMTP', 'status' => 'Healthy', 'detail' => 'Greeting received.'];
        $this->view('service-health', [
            'healthReady' => true,
            'healthStale' => false,
            'health' => ['checked_at_epoch' => now()->timestamp, 'checked_at' => now()->toIso8601String(),
                'alerts_enabled' => false, 'alerts_pending' => 0, 'incidents' => []],
            'healthChecks' => collect([$check]),
            'healthyChecks' => collect([$check]),
            'problemChecks' => collect(),
            'overviewTime' => static fn (string $date): string => $date,
            'healthLabels' => ['smtp' => 'SMTP'],
            'healthWindows' => [],
        ])->assertSee('<details open data-dashboard-detail="healthy"', false);
    }
}
