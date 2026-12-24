<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\HostingAccount;
use App\Models\HostingDomain;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class SetupTotalTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actingAs(User::factory()->administrator()->create());
    }

    public function test_account_total_stays_fixed_after_later_updates(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'active', 'created_at' => '2026-11-06 10:00:00']);
        $account->forceFill(['setup_finished_at' => '2026-11-06 10:00:42', 'updated_at' => '2026-11-07 10:00:00'])->save();
        $this->get('/admin/accounts/'.$account->id)->assertOk()->assertSee('Total time')->assertSee('00:42');
    }

    public function test_previous_completed_account_does_not_invent_a_total(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $this->get('/admin/accounts/'.$account->id)->assertOk()->assertSee('Not recorded');
    }

    public function test_domain_progress_exposes_server_timing_and_failure_stop(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $domain = HostingDomain::query()->create(['hosting_account_id' => $account->id, 'name' => 'timed.'.$account->primary_domain, 'kind' => 'subdomain', 'status' => 'failed', 'stage' => 'ssl', 'document_root' => '/home/'.$account->username.'/domains/timed/public_html', 'php_version' => '8.4', 'ssl_requested' => true, 'ssl_status' => 'pending', 'dns_status' => 'ready', 'created_by' => auth()->id(), 'created_at' => '2026-11-06 10:00:00', 'setup_stopped_at' => '2026-11-06 10:00:18']);
        $this->get('/admin/domains/'.$domain->id)->assertOk()->assertSee('Stopped after')->assertSee('00:18');
        $this->getJson('/admin/domains/'.$domain->id.'/progress')->assertOk()->assertJsonPath('timing.end', 1793959218);
    }
}
