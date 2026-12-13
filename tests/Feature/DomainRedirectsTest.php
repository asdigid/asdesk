<?php

namespace Tests\Feature;

use App\Models\HostingAccount;
use App\Models\HostingDomain;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\WorkspaceSessionTestCase;

class DomainRedirectsTest extends WorkspaceSessionTestCase
{
    use LazilyRefreshDatabase;

    public function test_client_can_load_save_and_clear_redirects_for_an_owned_website(): void
    {
        $client = User::factory()->create();
        $account = HostingAccount::factory()->create(['status' => 'active', 'login_user_id' => $client->id]);
        $site = HostingDomain::create([
            'hosting_account_id' => $account->id, 'created_by' => $client->id,
            'name' => 'redirects.example.com', 'kind' => 'addon', 'status' => 'active',
            'php_version' => $account->php_version, 'document_root' => '/home/'.$account->username.'/domains/redirects.example.com/public_html',
        ]);
        $revision = str_repeat('a', 64);
        $rules = [['source' => '/old', 'target' => '/new', 'code' => 302]];
        $this->actingInWorkspace($client, 'customer')->withoutVite();
        $this->getJson('/client/domains?tab=redirects')->assertOk()->assertSee($site->name)->assertSee('data-redirect-progress', false);
        $url = '/client/domains/'.$site->id.'/operations';
        $result = $this->postJson($url, ['action' => 'redirect_read', 'site_kind' => 'site'])->assertAccepted();
        $operation = DB::table('server_settings_operations')->sole();
        $this->assertSame(['site_kind' => 'domain', 'site_id' => $site->id], json_decode($operation->payload, true));
        DB::table('server_settings_operations')->where('id', $operation->id)->update([
            'status' => 'succeeded', 'stage' => 'complete', 'result' => json_encode(['site' => ['redirect_rules' => [], 'redirect_revision' => $revision]]),
        ]);
        $this->getJson($result->json('progress_url'))->assertOk()->assertJsonPath('site.revision', $revision)->assertJsonPath('stage', 'complete');

        foreach ([$rules, []] as $submittedRules) {
            $save = $this->postJson($url, ['action' => 'redirect_save', 'site_kind' => 'site', 'revision' => $revision, 'acknowledge' => true, 'rules' => $submittedRules])->assertAccepted();
            $operation = DB::table('server_settings_operations')->latest('id')->first();
            $this->assertSame('client_redirect_apply', $operation->action);
            $this->assertSame($submittedRules, json_decode($operation->payload, true)['rules']);
            DB::table('server_settings_operations')->where('id', $operation->id)->update(['status' => 'running', 'stage' => 'apply']);
            $this->getJson($save->json('progress_url'))->assertOk()->assertJsonPath('stage', 'apply')->assertJsonPath('done', false);
            DB::table('server_settings_operations')->where('id', $operation->id)->update(['status' => 'succeeded', 'stage' => 'complete']);
        }

        $other = User::factory()->create();
        HostingAccount::factory()->create(['status' => 'active', 'login_user_id' => $other->id]);
        $this->actingInWorkspace($other, 'customer');
        $this->postJson($url, ['action' => 'redirect_read', 'site_kind' => 'site'])->assertNotFound();
        $this->getJson($result->json('progress_url'))->assertNotFound();
    }

    public function test_redirect_requests_queue_behind_running_server_work_and_appear_in_the_admin_monitor(): void
    {
        $admin = User::factory()->administrator()->create();
        $client = User::factory()->create();
        $account = HostingAccount::factory()->create(['status' => 'active', 'login_user_id' => $client->id]);
        DB::table('server_settings_operations')->insert([
            'requested_by' => $admin->id, 'action' => 'web_scan', 'status' => 'running',
            'stage' => 'validating', 'message' => 'Checking NGINX', 'payload' => '{}',
            'created_at' => now()->subMinutes(6), 'updated_at' => now()->subMinutes(6),
        ]);

        $this->actingInWorkspace($client, 'customer')->withoutVite();
        $url = '/client/domains/'.$account->id.'/operations';
        $this->postJson($url, ['action' => 'redirect_read', 'site_kind' => 'primary'])->assertAccepted();
        $save = $this->postJson($url, [
            'action' => 'redirect_save', 'site_kind' => 'primary',
            'revision' => str_repeat('a', 64), 'acknowledge' => true, 'rules' => [],
        ])->assertAccepted();
        $this->getJson($save->json('progress_url'))->assertOk()
            ->assertJsonPath('stage', 'queued')->assertJsonPath('done', false);
        $this->get('/admin/task-queue')->assertRedirect();

        $this->actingInWorkspace($admin);
        $this->postJson('/admin/web-server/operations', [
            'action' => 'web_redirect_apply', 'site' => 'redirects.example.com.conf',
            'revision' => str_repeat('a', 64), 'acknowledge' => true, 'rules' => [],
        ])->assertAccepted();

        $this->assertSame(
            ['web_scan', 'client_redirect_read', 'client_redirect_apply', 'web_redirect_apply'],
            DB::table('server_settings_operations')->orderBy('id')->pluck('action')->all(),
        );
        $this->get('/admin/task-queue')->assertOk()
            ->assertSeeInOrder(['Web scan', 'Load website settings', 'Save website redirects'])
            ->assertSee('No update in 5 minutes');
        config(['queue.asdig_wake_directory' => storage_path('nonexistent-task-queue-test')]);
        $this->post('/admin/task-queue/server-settings/wake')->assertRedirectToRoute('admin.task-queue.index')
            ->assertSessionHas('queue_notice', 'The Server settings worker could not be signaled. Queued work remains saved. Check the queue recovery service.');
        $this->post('/admin/task-queue/invalid/wake')->assertNotFound();
        $this->get('/admin/task-queue', ['X-ASDesk-Queue' => 'results'])->assertOk()
            ->assertSee('data-task-queue-results', false);
    }

    public function test_admin_rejects_redirect_loops_and_can_queue_valid_rules(): void
    {
        $this->actingInWorkspace(User::factory()->administrator()->create());
        $input = ['action' => 'web_redirect_apply', 'site' => 'redirects.example.com.conf', 'revision' => str_repeat('a', 64), 'acknowledge' => true];
        $loop = [['source' => '/old', 'target' => '/old', 'code' => 301]];
        $this->postJson('/admin/web-server/operations', $input + ['rules' => $loop])->assertUnprocessable()->assertJsonValidationErrors('rules');
        $this->assertDatabaseCount('server_settings_operations', 0);
        $rules = [['source' => '/old', 'target' => '/new', 'code' => 301]];
        $this->postJson('/admin/web-server/operations', $input + ['rules' => $rules])->assertAccepted();
        $operation = DB::table('server_settings_operations')->sole();
        $this->assertSame($rules, json_decode($operation->payload, true)['rules']);
    }
}
