<?php

namespace Tests\Feature;

use App\DatabaseEngineSettings;
use App\Http\Middleware\IsolateWorkspaceSession;
use App\Models\HostingAccount;
use App\Models\Reseller;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PanelFeatureSettingsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_administrator_can_disable_and_restore_optional_features(): void
    {
        $this->withoutVite();
        $this->withoutMiddleware(IsolateWorkspaceSession::class);
        $this->actingAs(User::factory()->administrator()->create());

        $this->get('/admin/asdig-settings/general')->assertOk()
            ->assertSee('href="/admin/asdig-settings/features"', false)
            ->assertDontSee('name="mailing_lists_enabled"', false);
        $this->get('/admin/asdig-settings/features')->assertOk()
            ->assertSee('action="/admin/asdig-settings/features"', false)
            ->assertSee('Save changes')->assertSee('Mailing List')->assertSee('Next phase')
            ->assertDontSee('name="administrator_email"', false);
        $this->get('/admin/email')->assertOk()->assertSee('data-mail-tab="mailing_lists"', escape: false);
        $this->get('/admin/workspaces/apps')->assertOk();

        $this->post('/admin/asdig-settings/general', [
            'administrator_email' => 'alerts@example.test',
        ])->assertRedirect();
        $this->post('/admin/asdig-settings/features', [
            'mailing_lists_enabled' => 0, 'apps_enabled' => 0,
        ])->assertRedirect('/admin/asdig-settings/features')->assertSessionHas('panel_features_status');
        $this->assertDatabaseHas('asdig_general_settings_revisions', ['administrator_email' => 'alerts@example.test']);
        $this->assertDatabaseCount('asdig_general_settings_revisions', 1);
        $this->get('/admin/email')->assertOk()->assertDontSee('data-mail-tab="mailing_lists"', escape: false);
        $this->get('/admin/workspaces/apps')->assertNotFound();
        $this->get('/admin/workspaces/billing')->assertNotFound();
        $this->post('/admin/email/mailing-lists', ['action' => 'create', 'name' => 'examples'])->assertNotFound();
        $this->getJson('/admin/email?tab=mailing_lists')->assertUnprocessable();

        $this->post('/admin/asdig-settings/general', [
            'administrator_email' => 'invalid-email', 'mailing_lists_enabled' => 1, 'apps_enabled' => 1,
        ])->assertSessionHasErrorsIn('generalSettings', 'administrator_email');
        $this->assertDatabaseHas('asdig_panel_feature_settings', ['mailing_lists_enabled' => 0, 'apps_enabled' => 0]);

        $this->post('/admin/asdig-settings/features', [
            'mailing_lists_enabled' => 1, 'apps_enabled' => 1,
        ])->assertRedirect('/admin/asdig-settings/features');
        $this->get('/admin/email')->assertOk()->assertSee('data-mail-tab="mailing_lists"', escape: false);
        $this->get('/admin/workspaces/apps')->assertOk();
    }

    public function test_enabling_optional_database_engines_queues_setup_before_exposing_the_tools(): void
    {
        $this->withoutVite()->withoutMiddleware(IsolateWorkspaceSession::class);
        $admin = User::factory()->administrator()->create();
        $this->actingAs($admin);
        DB::table('server_settings_states')->insert(['id' => 1, 'facts' => '{}', 'checked_at' => now()]);
        $settings = [
            'administrator_email' => 'alerts@example.test',
            'database_engines_present' => 1,
            'database_engines' => ['mongodb', 'postgresql'],
        ];

        $this->post('/admin/asdig-settings/general', $settings)->assertRedirect();
        $operation = DB::table('server_settings_operations')->sole();
        $this->assertSame('database_engine_install', $operation->action);
        $this->assertSame('queued', $operation->status);
        $this->assertEquals($admin->id, $operation->requested_by);
        $this->assertSame(['engines' => ['mongodb', 'postgresql']], json_decode($operation->payload, true));
        $this->assertSame(['mysql'], array_keys(DatabaseEngineSettings::tabs()));
        $this->get('/admin/database-tools/mongodb')->assertNotFound();

        $this->post('/admin/asdig-settings/general', $settings)->assertSessionHasErrorsIn('generalSettings', 'database_engines');
        $this->assertDatabaseCount('server_settings_operations', 1);

        $progress = '/admin/setup-progress/server-operation/'.$operation->id;
        $this->get('/admin/asdig-settings/general')->assertOk()
            ->assertSee('data-database-setup-url="'.$progress.'"', escape: false);
        $this->getJson($progress)->assertOk()->assertJsonPath('busy', true)
            ->assertJsonPath('enabled_engines', ['mysql']);

        DB::table('server_settings_operations')->where('id', $operation->id)->update([
            'status' => 'running', 'stage' => 'verification', 'message' => 'Verifying local MongoDB authentication.',
        ]);
        $this->getJson($progress)->assertOk()->assertJsonPath('stage', 'verification')
            ->assertJsonPath('message', 'Verifying local MongoDB authentication.');

        DB::table('asdig_general_settings_revisions')->insert([
            'database_engines' => '["mongodb"]', 'saved_by' => $admin->id, 'created_at' => now(),
        ]);
        DB::table('server_settings_operations')->where('id', $operation->id)->update([
            'status' => 'failed', 'message' => 'PostgreSQL setup needs a retry.',
        ]);
        $this->getJson($progress)->assertOk()->assertJsonPath('busy', false)->assertJsonPath('failed', true)
            ->assertJsonPath('enabled_engines', ['mysql', 'mongodb']);
    }

    public function test_disabling_resellers_hides_navigation_and_preserves_access_data(): void
    {
        $this->withoutVite()->withoutMiddleware(IsolateWorkspaceSession::class);
        $admin = User::factory()->administrator()->create();
        $login = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        $hosting = HostingAccount::factory()->create(['login_user_id' => $login->id, 'status' => 'active']);
        $reseller = Reseller::factory()->create([
            'hosting_account_id' => $hosting->id,
            'login_user_id' => $login->id,
            'is_active' => true,
            'login_enabled' => true,
        ]);
        $assignedAccount = HostingAccount::factory()->create(['reseller_id' => $reseller->id]);
        $settings = ['mailing_lists_enabled' => 1, 'apps_enabled' => 1];

        $this->actingAs($admin)->get('/admin/asdig-settings/features')->assertOk()
            ->assertSee('name="resellers_enabled"', false)
            ->assertSeeInOrder(['data-menu-key="sql"', 'data-menu-key="email"'], false);
        $this->get('/admin/resellers')->assertOk();
        $this->post('/admin/asdig-settings/features', [...$settings, 'resellers_enabled' => 0])->assertRedirect();
        $this->get('/admin/asdig-settings/features')->assertOk()->assertDontSee('data-menu-key="resellers"', false);
        $this->get('/admin/resellers')->assertNotFound();
        $this->get('/admin/hosting-feature-sets')->assertNotFound();
        $this->get('/')->assertOk()->assertDontSee('Reseller sign in');
        $this->get('/reseller/login')->assertNotFound();
        $this->post('/reseller/login')->assertNotFound();
        $this->actingAs($login)->get('/client')->assertOk()
            ->assertDontSee('class="customer-header-switch"', false)
            ->assertDontSee('href="/reseller"', false);
        $this->get('/reseller')->assertNotFound();
        $this->post('/reseller/logout')->assertRedirect(route('client.login'));
        $this->assertDatabaseHas('resellers', [
            'id' => $reseller->id, 'login_user_id' => $login->id, 'hosting_account_id' => $hosting->id, 'login_enabled' => true,
        ]);
        $this->assertDatabaseHas('hosting_accounts', ['id' => $assignedAccount->id, 'reseller_id' => $reseller->id]);

        $this->actingAs($admin)->post('/admin/asdig-settings/features', [...$settings, 'resellers_enabled' => 1])->assertRedirect();
        $this->get('/admin/resellers')->assertOk();
        $this->get('/')->assertOk()->assertSee('Reseller sign in');
        $this->actingAs($login)->get('/client')->assertOk()->assertSee('class="customer-header-switch"', false);
        $this->get('/reseller')->assertOk();
    }

    public function test_administrator_can_choose_each_webmail_provider_independently(): void
    {
        $this->withoutVite()->withoutMiddleware(IsolateWorkspaceSession::class);
        $this->actingAs(User::factory()->administrator()->create());

        $settings = [
            'mailing_lists_enabled' => 1,
            'apps_enabled' => 1,
            'sogo_enabled' => 0,
            'webmail_lite_enabled' => 0,
            'snappymail_enabled' => 1,
        ];

        $this->get('/admin/asdig-settings/features')->assertOk()
            ->assertSee('SOGo')->assertSee('WebMail Lite')->assertSee('SnappyMail');
        $this->post('/admin/asdig-settings/features', $settings)->assertRedirect();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
        $this->get('/api/internal/webmail/sogo')->assertForbidden();
        $this->get('/api/internal/webmail/webmail_lite')->assertForbidden();
        $this->get('/api/internal/webmail/snappymail')->assertNoContent();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.12'])
            ->get('/api/internal/webmail/snappymail')->assertForbidden();
        $this->get('/admin/email?tab=webmail')->assertOk()
            ->assertSee('<h2 class="text-lg font-semibold">SnappyMail</h2>', escape: false)
            ->assertDontSee('Install / Set Up SOGo')->assertDontSee('Install / Set Up WebMail Lite');

        $this->post('/admin/asdig-settings/features', [...$settings, 'sogo_enabled' => 1, 'snappymail_enabled' => 0])->assertRedirect();
        $this->get('/admin/email?tab=webmail')->assertOk()
            ->assertSee('Install / Set Up SOGo')->assertDontSee('Install / Set Up WebMail Lite')
            ->assertDontSee('<h2 class="text-lg font-semibold">SnappyMail</h2>', escape: false);

        $this->post('/admin/asdig-settings/features', [...$settings, 'snappymail_enabled' => 0])->assertRedirect();
        $this->get('/admin/email')->assertOk()->assertDontSee('data-mail-tab="webmail"', escape: false);
    }

    public function test_planned_app_tools_have_independent_switches(): void
    {
        $this->withoutVite()->withoutMiddleware(IsolateWorkspaceSession::class);
        $this->actingAs(User::factory()->administrator()->create());

        $paths = [
            'git_manager_enabled' => 'git-manager',
            'streaming_services_enabled' => 'streaming-services',
            'plugin_manager_enabled' => 'plugin-manager',
        ];
        foreach ($paths as $enabled => $workspace) {
            $this->post('/admin/asdig-settings/features', [
                'mailing_lists_enabled' => 1,
                'apps_enabled' => 0,
                ...array_replace(array_fill_keys(array_keys($paths), 0), [$enabled => 1]),
            ])->assertRedirect();

            foreach ($paths as $candidate) {
                $this->get('/admin/workspaces/'.$candidate)->assertStatus($candidate === $workspace ? 200 : 404);
            }
        }
    }
}
