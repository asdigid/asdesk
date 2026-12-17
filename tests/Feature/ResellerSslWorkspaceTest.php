<?php

namespace Tests\Feature;

use App\Http\Middleware\IsolateWorkspaceSession;
use App\Models\HostingAccount;
use App\Models\HostingDomain;
use App\Models\Reseller;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ResellerSslWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_tabs_and_filters_list_only_certificates_for_assigned_websites(): void
    {
        [$login, $reseller, $account] = $this->assignedAccount();
        $site = HostingDomain::query()->create([
            'hosting_account_id' => $account->id, 'kind' => 'addon', 'name' => 'assigned.example.net',
            'document_root' => '/home/example/assigned', 'php_version' => '8.4', 'status' => 'active', 'ssl_status' => 'issued',
        ]);
        $other = HostingAccount::factory()->create(['status' => 'active']);
        DB::table('server_settings_states')->updateOrInsert(['id' => 1], ['facts' => json_encode(['ssl_workspace' => ['rows' => [[
            'id' => 'site-'.$site->id, 'hostname' => $site->name, 'owner' => $account->username,
            'status' => 'Valid', 'renewal' => 'Certbot', 'notAfter' => now('UTC')->addDays(60)->format('M j H:i:s Y').' GMT',
        ]]]]), 'checked_at' => now()]);
        $index = route('reseller.workspace.show', 'ssl');

        $this->withoutVite()->withoutMiddleware(IsolateWorkspaceSession::class)->actingAs($login);
        $response = $this->get($index.'?ssl=issued&q=assigned')->assertOk()
            ->assertSee('Auto SSL')->assertSee('Custom SSL')->assertSee($site->name)->assertSee('Certbot')
            ->assertDontSee($account->primary_domain)->assertDontSee($other->primary_domain);
        $this->assertMatchesRegularExpression('/<input[^>]*data-ssl-choice[^>]+value="site-'.$site->id.'"(?:(?!disabled)[^>])*>/', $response->getContent());
        $this->get($index.'?tab=custom')->assertOk()
            ->assertSee('Certificate / intermediate chain')->assertSee($site->name)->assertDontSee($other->primary_domain);

        $reseller->forceFill(['privileges' => []])->save();
        $this->get($index.'?tab=custom')->assertOk()->assertDontSee($site->name)->assertDontSee('Install certificate');
        $this->postJson(route('reseller.ssl.store'), ['action' => 'ssl_inventory'])->assertForbidden();
    }

    public function test_custom_workflow_is_scoped_to_the_current_website_and_worker_references(): void
    {
        [$login, $reseller, $account] = $this->assignedAccount();
        $other = HostingAccount::factory()->create(['status' => 'active']);
        $endpoint = route('reseller.ssl.store');
        $target = 'account-'.$account->id;
        $this->withoutMiddleware(IsolateWorkspaceSession::class)->actingAs($login);

        $this->postJson($endpoint, ['action' => 'ssl_generate', 'kind' => 'csr', 'target' => 'account-'.$other->id])->assertNotFound();
        $queued = $this->postJson($endpoint, [
            'action' => 'ssl_generate', 'kind' => 'csr', 'target' => $target, 'hostname' => 'outside.example.net',
        ])->assertAccepted();
        $generation = DB::table('server_settings_operations')->sole();
        $payload = json_decode($generation->payload, true);
        $this->assertSame($account->primary_domain, $payload['hostname']);
        $this->assertSame($account->id, $payload['reseller_account']);
        $this->getJson($queued->json('progress_url'))->assertOk()->assertJsonPath('status', 'queued');

        DB::table('server_settings_operations')->where('id', $generation->id)->update([
            'status' => 'succeeded', 'finished_at' => now(), 'result' => json_encode(['pem' => 'public CSR']),
        ]);
        $this->getJson($queued->json('progress_url'))->assertOk()->assertJsonPath('pem', 'public CSR');
        $this->postJson($endpoint, ['action' => 'ssl_preview', 'target' => $target, 'generated' => $generation->id])->assertAccepted();
        $review = DB::table('server_settings_operations')->where('action', 'ssl_preview')->sole();
        DB::table('server_settings_operations')->where('id', $review->id)->update(['status' => 'succeeded', 'finished_at' => now()]);
        $this->postJson($endpoint, [
            'action' => 'ssl_install', 'target' => $target, 'review' => $review->id, 'acknowledge' => '1',
        ])->assertAccepted();

        $account->forceFill(['reseller_id' => null])->save();
        $this->getJson($queued->json('progress_url'))->assertNotFound();
        $this->postJson($endpoint, ['action' => 'ssl_generate', 'kind' => 'csr', 'target' => $target])->assertNotFound();
        $this->assertTrue($reseller->fresh()->allows('ssl'));
    }

    public function test_auto_ssl_and_inventory_return_scoped_progress(): void
    {
        [$login, $reseller, $account] = $this->assignedAccount();
        $site = HostingDomain::query()->create([
            'hosting_account_id' => $account->id, 'kind' => 'subdomain', 'name' => 'ssl.example.net',
            'document_root' => '/home/example/ssl', 'php_version' => '8.4', 'status' => 'active', 'ssl_status' => 'not_requested',
        ]);
        $this->withoutMiddleware(IsolateWorkspaceSession::class)->actingAs($login);
        $queued = $this->postJson(route('reseller.hosting.ssl.store', $account), ['target' => 'site-'.$site->id])
            ->assertAccepted();
        $this->getJson($queued->json('progress_url'))->assertOk()->assertJsonPath('status', 'queued')->assertJsonPath('done', false);
        DB::table('domain_operations')->where('hosting_domain_id', $site->id)->update(['status' => 'succeeded', 'stage' => 'complete']);
        $this->getJson($queued->json('progress_url'))->assertOk()->assertJsonPath('done', true);
        $refresh = $this->postJson(route('reseller.ssl.store'), ['action' => 'ssl_inventory'])->assertAccepted();
        $this->getJson($refresh->json('progress_url'))->assertOk()->assertJsonPath('status', 'queued');

        $reseller->forceFill(['privileges' => []])->save();
        $this->getJson($queued->json('progress_url'))->assertForbidden();
        $this->getJson($refresh->json('progress_url'))->assertForbidden();
    }

    private function assignedAccount(): array
    {
        $login = User::factory()->create(['is_active' => true, 'is_admin' => false]);
        $reseller = Reseller::factory()->create([
            'login_user_id' => $login->id, 'is_active' => true, 'login_enabled' => true, 'privileges' => ['ssl'],
        ]);
        $account = HostingAccount::factory()->create(['reseller_id' => $reseller->id, 'status' => 'active']);

        return [$login, $reseller, $account];
    }
}
