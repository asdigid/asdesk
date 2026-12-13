<?php

namespace Tests\Feature;

use App\Http\Middleware\IsolateWorkspaceSession;
use App\Models\AccountOperation;
use App\Models\HostingAccount;
use App\Models\User;
use App\PanelFeatureSettings;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ScriptInstallerTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite()->withoutMiddleware(IsolateWorkspaceSession::class);
    }

    public function test_history_and_progress_are_scoped_to_the_client_account(): void
    {
        DB::table(PanelFeatureSettings::TABLE)->insert([
            'id' => 1,
            'apps_enabled' => false,
            'mailing_lists_enabled' => true,
            'script_installer_enabled' => true,
        ]);
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $otherAccount = HostingAccount::factory()->create(['status' => 'active']);
        $client = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        $client->forceFill(['linux_hosting_account_id' => $account->id])->save();
        $admin = User::factory()->administrator()->create();
        $installation = $this->installation($account, $client, 'owned-installation');
        $other = $this->installation($otherAccount, $admin, 'private-installation');

        $this->actingAs($client)->get(route('client.scripts.index'))
            ->assertOk()->assertSee('owned-installation')->assertDontSee('private-installation');
        $this->getJson(route('client.scripts.progress', $installation))
            ->assertOk()->assertJsonPath('status', 'succeeded')->assertJsonMissingPath('payload');
        $this->getJson(route('client.scripts.progress', $other))->assertNotFound();
        $this->get(route('admin.scripts.index'))->assertForbidden();

        $this->actingAs($admin)->get(route('admin.scripts.index'))
            ->assertOk()->assertSee('owned-installation')->assertSee('private-installation');
    }

    public function test_disabling_script_installer_hides_its_routes(): void
    {
        $admin = User::factory()->administrator()->create();
        DB::table(PanelFeatureSettings::TABLE)->updateOrInsert(['id' => 1], ['apps_enabled' => true, 'script_installer_enabled' => false, 'mailing_lists_enabled' => true]);

        $this->actingAs($admin)->get(route('admin.scripts.index'))->assertNotFound();
    }

    public function test_next_phase_switches_are_off_by_default_and_can_be_saved_independently(): void
    {
        $admin = User::factory()->administrator()->create();
        $this->actingAs($admin)->get('/admin/workspaces/billing')->assertNotFound();
        $this->get('/admin/workspaces/site-builder')->assertNotFound();
        $this->get(route('admin.scripts.index'))->assertNotFound();

        $this->post('/admin/asdig-settings/general', [
            'administrator_email' => null,
            'mailing_lists_enabled' => 1,
            'apps_enabled' => 0,
            'billing_enabled' => 1,
            'script_installer_enabled' => 0,
            'site_builder_enabled' => 0,
        ])->assertRedirect();

        $this->get('/admin/workspaces/billing')->assertOk();
        $this->get('/admin/workspaces/site-builder')->assertNotFound();
        $this->get(route('admin.scripts.index'))->assertNotFound();
    }

    private function installation(HostingAccount $account, User $actor, string $directory): AccountOperation
    {
        return AccountOperation::query()->forceCreate([
            'hosting_account_id' => $account->id,
            'account_username' => $account->username,
            'requested_by' => $actor->id,
            'action' => 'wordpress',
            'status' => 'succeeded',
            'stage' => 'complete',
            'payload' => ['directory' => $directory, 'domain' => $account->primary_domain],
        ]);
    }
}
