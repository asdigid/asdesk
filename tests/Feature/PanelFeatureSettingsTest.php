<?php

namespace Tests\Feature;

use App\Http\Middleware\IsolateWorkspaceSession;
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

}
