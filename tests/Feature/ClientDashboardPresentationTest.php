<?php

namespace Tests\Feature;

use App\Http\Middleware\IsolateWorkspaceSession;
use App\Models\AccountOperation;
use App\Models\HostingAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ClientDashboardPresentationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_failure_filter_includes_older_recent_failures_for_only_the_selected_account(): void
    {
        $this->withoutVite()->withoutMiddleware(IsolateWorkspaceSession::class);
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $other = HostingAccount::factory()->create(['status' => 'active']);
        $user = User::factory()->create(['is_admin' => false, 'is_active' => true, 'linux_hosting_account_id' => $account->id]);

        $failed = $this->operation($user, $account, 'failed');
        $foreign = $this->operation($user, $other, 'failed');
        for ($index = 0; $index < 8; $index++) {
            $this->operation($user, $account, 'succeeded');
        }
        $recentFailure = $this->operation($user, $account, 'failed');

        $this->actingAs($user)->get(route('client.dashboard'))
            ->assertOk()
            ->assertSee('2 failed in the last 24 hours')
            ->assertSeeInOrder(['Operation #'.$recentFailure->id.' stopped.', 'Succeeded'])
            ->assertSee('Earlier operations')
            ->assertSee("Package limits aren't available yet.", false);

        $this->get(route('client.dashboard', ['operations' => 'failed']))
            ->assertOk()
            ->assertSee('Operation #'.$failed->id.' stopped.')
            ->assertDontSee('Operation #'.$foreign->id.' stopped.')
            ->assertDontSee('Private worker output')
            ->assertViewHas('dashboard', fn (array $dashboard) => $dashboard['failedOperations']->getCollection()->pluck('id')->all() === [$recentFailure->id, $failed->id]);
    }

    public function test_dashboard_displays_utc_times_and_certificate_expiry_without_seconds(): void
    {
        $this->withoutVite()->withoutMiddleware(IsolateWorkspaceSession::class);
        $instant = now('UTC')->setMicrosecond(0);
        $expires = $instant->copy()->addDays(7);
        $account = HostingAccount::factory()->create([
            'status' => 'active',
            'ssl_requested' => true,
            'ssl_status' => 'issued',
            'package_snapshot' => ['php_max_children' => 5],
        ]);
        $user = User::factory()->create(['is_admin' => false, 'is_active' => true, 'linux_hosting_account_id' => $account->id]);
        DB::table('server_settings_states')->insert([
            'id' => 1,
            'checked_at' => $instant,
            'facts' => json_encode([
                'startup_services' => ['checked_at' => $instant->toIso8601String(), 'services' => [
                    ['id' => 'nginx.service', 'installed' => true, 'state' => 'active'],
                ]],
                'ssl_workspace' => ['rows' => [[
                    'id' => 'account-'.$account->id,
                    'hostname' => $account->primary_domain,
                    'owner' => $account->username,
                    'notAfter' => $expires->format('M j H:i:s Y').' GMT',
                ]]],
            ], JSON_THROW_ON_ERROR),
        ]);

        $this->actingAs($user)->get(route('client.dashboard'))
            ->assertOk()
            ->assertSee('Last checked: '.$instant->format('Y-m-d H:i').' UTC')
            ->assertSee('Certificate issued')
            ->assertSee($expires->format('Y-m-d'))
            ->assertSee('in 7 days')
            ->assertSee('PHP workers')
            ->assertDontSee("Package limits aren't available yet.");
    }

    private function operation(User $user, HostingAccount $account, string $status): AccountOperation
    {
        $operation = new AccountOperation;
        $operation->forceFill([
            'hosting_account_id' => $account->id,
            'account_username' => $account->username,
            'requested_by' => $user->id,
            'action' => 'backup',
            'status' => $status,
            'stage' => 'complete',
            'message' => 'Private worker output',
            'payload' => [],
            'finished_at' => now(),
        ])->save();

        return $operation;
    }
}
