<?php

namespace Tests\Feature;

use App\Http\Middleware\IsolateWorkspaceSession;
use App\Models\HostingAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WebServerHistoryTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(IsolateWorkspaceSession::class)->withoutVite();
    }

    public function test_full_history_paginates_older_checks_without_changing_their_utc_timestamp(): void
    {
        $admin = User::factory()->administrator()->create();
        foreach (range(1, 26) as $id) {
            DB::table('server_settings_operations')->insert([
                'id' => $id,
                'requested_by' => $admin->id,
                'action' => 'web_scan',
                'status' => 'succeeded',
                'message' => 'Snapshot '.$id,
                'payload' => '{}',
                'created_at' => '2026-12-06 10:00:00',
            ]);
        }

        $this->actingAs($admin)->get('/admin/web-server?checks=all&checks_page=2')
            ->assertOk()
            ->assertSee('Web server check history')
            ->assertViewHas('webHistory', fn ($history) => $history->total() === 26
                && $history->count() === 1
                && $history->first()->id === 1
                && $history->first()->created_at === '2026-12-06 10:00:00');
    }

    public function test_retired_rows_show_duplicate_ids_and_current_hostname_use(): void
    {
        $admin = User::factory()->administrator()->create();
        $account = HostingAccount::factory()->create(['status' => 'active']);

        foreach ([$account->primary_domain, $account->primary_domain, 'retired.example.test'] as $hostname) {
            DB::table('domain_operations')->insert([
                'domain_name' => $hostname,
                'action' => 'delete',
                'status' => 'succeeded',
                'payload' => '{}',
                'requested_by' => $admin->id,
                'updated_at' => '2026-12-06 10:00:00',
            ]);
        }

        $this->actingAs($admin)->get('/admin/web-server?tab=conf-editor', ['X-ASDIG-Retired-Table' => '1'])
            ->assertOk()
            ->assertSee('#1')
            ->assertSee('#2')
            ->assertDontSee('#3')
            ->assertSee('Kept: in use by a current domain')
            ->assertSee('Eligible for DNS check')
            ->assertSee('data-retired-at="2026-12-06 10:00:00"', false);
    }
}
