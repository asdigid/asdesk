<?php

namespace Tests\Feature;

use App\Http\Middleware\IsolateWorkspaceSession;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class WebsiteMailPathTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withoutMiddleware(IsolateWorkspaceSession::class);
    }

    private function requestData(int $enabled = 1): array
    {
        return [
            'action' => 'web_host_apply', 'site' => 'asdig-account-customer.conf',
            'revision' => str_repeat('a', 64), 'overrides' => ['webmail_path' => $enabled],
            'acknowledge' => true,
        ];
    }

    #[TestWith([1])]
    #[TestWith([0])]
    public function test_administrator_can_queue_webmail_setting_for_one_website(int $enabled): void
    {
        $admin = User::factory()->administrator()->create();
        $this->actingAs($admin);
        DB::table('server_settings_states')->insert(['id' => 1, 'facts' => '{}', 'checked_at' => now()]);

        $response = $this->postJson('/admin/web-server/operations', $this->requestData($enabled));

        $response->assertAccepted();
        $operation = DB::table('server_settings_operations')->find($response->json('operation_id'));
        $payload = json_decode($operation->payload, true);
        $this->assertSame('web_host_apply', $operation->action);
        $this->assertSame('queued', $operation->status);
        $this->assertSame($admin->id, $operation->requested_by);
        $this->assertSame('asdig-account-customer.conf', $payload['site']);
        $this->assertSame(['webmail_path' => $enabled], $payload['overrides']);
        $this->assertDatabaseCount('server_settings_operations', 1);
    }

    public function test_webmail_is_opt_in_and_existing_website_settings_still_work(): void
    {
        $this->actingAs(User::factory()->administrator()->create());
        $request = $this->requestData();
        $request['overrides'] = ['client_max_body_size' => 25];

        $response = $this->postJson('/admin/web-server/operations', $request);

        $response->assertAccepted();
        $payload = json_decode(DB::table('server_settings_operations')->find($response->json('operation_id'))->payload, true);
        $this->assertSame(['client_max_body_size' => 25], $payload['overrides']);
    }

    public function test_invalid_webmail_setting_is_rejected(): void
    {
        $this->actingAs(User::factory()->administrator()->create());
        $request = $this->requestData();
        $request['overrides']['webmail_path'] = 2;

        $this->postJson('/admin/web-server/operations', $request)
            ->assertUnprocessable()->assertJsonValidationErrors('overrides.webmail_path');
        $this->assertDatabaseCount('server_settings_operations', 0);
    }

    public function test_webmail_setting_requires_review_acknowledgement(): void
    {
        $this->actingAs(User::factory()->administrator()->create());
        $request = $this->requestData();
        $request['acknowledge'] = false;

        $this->postJson('/admin/web-server/operations', $request)
            ->assertUnprocessable()->assertJsonValidationErrors('acknowledge');
        $this->assertDatabaseCount('server_settings_operations', 0);
    }

    public function test_domain_configuration_shows_the_optional_webmail_setting(): void
    {
        $this->actingAs(User::factory()->administrator()->create());
        DB::table('server_settings_states')->insert(['id' => 1, 'facts' => '{}', 'checked_at' => now()]);

        $this->get('/admin/web-server?tab=domains')->assertOk()
            ->assertSee('/mail ASDIG Space shortcut on this hostname')->assertSee('Use global default')
            ->assertSee('Apply Global /mail Default')
            ->assertSee('Apply Global /webmail Default')
            ->assertSee('/webmail Webmail Lite shortcut on this hostname')
            ->assertSee('web-host-mail-path', escape: false);
    }

    #[TestWith([1])]
    #[TestWith([0])]
    public function test_administrator_can_set_the_global_default_for_existing_and_future_domains(int $enabled): void
    {
        $admin = User::factory()->administrator()->create();
        $this->actingAs($admin);

        $response = $this->postJson('/admin/web-server/operations', [
            'action' => 'web_mail_path_apply', 'enabled' => $enabled, 'acknowledge' => true,
        ]);

        $response->assertAccepted();
        $operation = DB::table('server_settings_operations')->find($response->json('operation_id'));
        $this->assertSame('web_mail_path_apply', $operation->action);
        $this->assertSame($admin->id, $operation->requested_by);
        $this->assertSame(['enabled' => $enabled], json_decode($operation->payload, true));
    }

    public function test_administrator_can_enable_independent_global_webmail_default(): void
    {
        $this->actingAs(User::factory()->administrator()->create());
        $response = $this->postJson('/admin/web-server/operations', [
            'action' => 'web_mail_path_apply', 'shortcut' => 'webmail', 'enabled' => 1, 'acknowledge' => true,
        ])->assertAccepted();
        $operation = DB::table('server_settings_operations')->find($response->json('operation_id'));
        $this->assertSame(['enabled' => 1, 'shortcut' => 'webmail'], json_decode($operation->payload, true));
        $this->getJson('/admin/setup-progress/server-operation/'.$operation->id)->assertOk()
            ->assertJsonPath('name', 'Global /webmail default');
    }

    public function test_webmail_per_domain_override_is_separate_from_mail(): void
    {
        $this->actingAs(User::factory()->administrator()->create());
        $request = $this->requestData();
        $request['overrides'] = ['webmail_path' => 0, 'webmail_lite_path' => 1];
        $response = $this->postJson('/admin/web-server/operations', $request)->assertAccepted();
        $operation = DB::table('server_settings_operations')->find($response->json('operation_id'));
        $this->assertSame($request['overrides'], json_decode($operation->payload, true)['overrides']);
    }

    public function test_status_keeps_global_mail_and_webmail_reports_separate(): void
    {
        $admin = User::factory()->administrator()->create();
        $this->actingAs($admin);
        foreach (['mail', 'webmail'] as $shortcut) {
            DB::table('server_settings_operations')->insert([
                'requested_by' => $admin->id, 'action' => 'web_mail_path_apply', 'status' => 'succeeded', 'stage' => 'complete',
                'message' => $shortcut, 'payload' => json_encode(['enabled' => 1, 'shortcut' => $shortcut]),
                'result' => json_encode(['message' => $shortcut]), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->getJson('/admin/web-server/status')->assertOk()
            ->assertJsonPath('webmail_report.message', 'mail')
            ->assertJsonPath('webmail_lite_report.message', 'webmail');
    }

    public function test_global_default_requires_acknowledgement_and_a_valid_enabled_setting(): void
    {
        $this->actingAs(User::factory()->administrator()->create());

        $this->postJson('/admin/web-server/operations', ['action' => 'web_mail_path_apply', 'enabled' => 2])
            ->assertUnprocessable()->assertJsonValidationErrors(['enabled', 'acknowledge']);
        $this->assertDatabaseCount('server_settings_operations', 0);
    }

    public function test_global_default_does_not_accept_a_client_supplied_site_or_private_inheritance_state(): void
    {
        $this->actingAs(User::factory()->administrator()->create());

        $this->postJson('/admin/web-server/operations', [
            'action' => 'web_mail_path_apply', 'enabled' => 1, 'acknowledge' => true,
            'site' => 'customer.conf', 'overrides' => ['_webmail_default' => 1],
        ])->assertUnprocessable()->assertJsonValidationErrors(['site', 'overrides']);
        $this->assertDatabaseCount('server_settings_operations', 0);
    }

    public function test_customer_cannot_change_the_global_default(): void
    {
        $this->actingAs(User::factory()->create());

        $this->postJson('/admin/web-server/operations', [
            'action' => 'web_mail_path_apply', 'enabled' => 1, 'acknowledge' => true,
        ])->assertForbidden();
        $this->assertDatabaseCount('server_settings_operations', 0);
    }

    public function test_global_report_lists_skipped_domains_in_web_server_status(): void
    {
        $admin = User::factory()->administrator()->create();
        $this->actingAs($admin);
        $report = ['message' => 'One domain skipped.', 'rows' => [
            ['domain' => 'customer.example', 'status' => 'skipped', 'reason' => 'Existing /mail route.'],
        ]];
        $operationId = DB::table('server_settings_operations')->insertGetId([
            'requested_by' => $admin->id, 'action' => 'web_mail_path_apply', 'status' => 'succeeded', 'stage' => 'complete',
            'message' => $report['message'], 'payload' => '{}', 'result' => json_encode($report),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->getJson('/admin/web-server/status')->assertOk()
            ->assertJsonPath('webmail_report.rows.0.domain', 'customer.example')
            ->assertJsonPath('webmail_report.rows.0.status', 'skipped');
        $this->getJson('/admin/setup-progress/server-operation/'.$operationId)->assertOk()
            ->assertJsonPath('name', 'Global /mail default')
            ->assertJsonPath('detail_url', '/admin/web-server?tab=domains');
    }

    public function test_customer_cannot_queue_admin_website_configuration(): void
    {
        $this->actingAs(User::factory()->create());

        $this->postJson('/admin/web-server/operations', $this->requestData())->assertForbidden();
        $this->assertDatabaseCount('server_settings_operations', 0);
    }

    public function test_guest_cannot_queue_website_configuration(): void
    {
        $this->postJson('/admin/web-server/operations', $this->requestData())->assertUnauthorized();
        $this->assertDatabaseCount('server_settings_operations', 0);
    }
}
