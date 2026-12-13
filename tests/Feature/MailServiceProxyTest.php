<?php

namespace Tests\Feature;

use App\Http\Middleware\IsolateWorkspaceSession;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class MailServiceProxyTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withoutMiddleware(IsolateWorkspaceSession::class);
    }

    private function prepareAdministrator(): void
    {
        $admin = User::factory()->administrator()->create();
        $this->actingAs($admin);
        DB::table('server_settings_states')->insert([
            'id' => 1, 'facts' => json_encode(['hostname' => 'medina.xkar.web.id']), 'checked_at' => now(),
        ]);
        DB::table('asdig_general_settings_revisions')->insert([
            'administrator_email' => 'admin@example.com', 'saved_by' => $admin->id, 'created_at' => now(),
        ]);
    }

    private function mailRequest(): array
    {
        return [
            'action' => 'service_proxy_apply', 'proxy_service' => 'mail',
            'expected_hostname' => 'medina.xkar.web.id',
            'mail_target' => 'https://mail.xkar.web.id', 'acknowledge' => '1',
        ];
    }

    public function test_server_settings_exposes_separate_webmail_proxy_form(): void
    {
        $this->prepareAdministrator();
        $this->get('/admin/server-settings')->assertOk()
            ->assertSee('Global customer Webmail proxies')
            ->assertSee('https://webmail.xkar.web.id');
    }

    public function test_webmail_skipped_domains_show_the_required_dns_record_on_settings_page(): void
    {
        $this->prepareAdministrator();
        DB::table('server_settings_operations')->insert([
            'requested_by' => auth()->id(), 'action' => 'service_proxy_apply', 'status' => 'succeeded', 'stage' => 'complete',
            'message' => 'One Webmail domain requires DNS setup.', 'payload' => json_encode(['proxy_service' => 'webmail']),
            'result' => json_encode(['skipped_domains' => [['domain' => 'kerja.site', 'reason' => 'A record required: webmail.kerja.site -> 104.168.82.69, TTL 300.']]]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->get('/admin/server-settings')->assertOk()
            ->assertSee('webmail.kerja.site')
            ->assertSee('104.168.82.69, TTL 300.');
    }

    public function test_administrator_can_queue_webmail_independently_of_mail_and_manage(): void
    {
        $this->prepareAdministrator();
        $request = $this->mailRequest();
        unset($request['mail_target']);
        $request['proxy_service'] = 'webmail';
        $request['webmail_target'] = 'https://webmail.xkar.web.id';

        $response = $this->postJson('/admin/server-settings/operations', $request);

        $response->assertAccepted();
        $operation = DB::table('server_settings_operations')->find($response->json('operation_id'));
        $payload = json_decode($operation->payload, true);
        $this->assertSame('webmail', $payload['proxy_service']);
        $this->assertSame('https://webmail.xkar.web.id', $payload['webmail_target']);
        $this->assertSame('admin@example.com', $payload['email']);
        $this->assertArrayNotHasKey('mail_target', $payload);
        $this->assertArrayNotHasKey('manage_target', $payload);
    }

    #[TestWith(['http://webmail.xkar.web.id'])]
    #[TestWith(['https://webmail.xkar.web.id:2087'])]
    #[TestWith(['https://webmail.xkar.web.id/path'])]
    public function test_webmail_target_requires_https_on_port_443(string $target): void
    {
        $this->prepareAdministrator();
        $this->postJson('/admin/server-settings/operations', [
            'action' => 'service_proxy_apply', 'proxy_service' => 'webmail',
            'expected_hostname' => 'medina.xkar.web.id', 'webmail_target' => $target, 'acknowledge' => '1',
        ])->assertUnprocessable()->assertJsonValidationErrors('webmail_target');
        $this->assertDatabaseCount('server_settings_operations', 0);
    }

    public function test_administrator_can_queue_mail_without_a_manage_target(): void
    {
        $this->prepareAdministrator();

        $response = $this->postJson('/admin/server-settings/operations', $this->mailRequest());

        $response->assertAccepted();
        $operation = DB::table('server_settings_operations')->find($response->json('operation_id'));
        $this->assertSame('service_proxy_apply', $operation->action);
        $this->assertSame('queued', $operation->status);
        $payload = json_decode($operation->payload, true);
        $this->assertCount(4, $payload);
        $this->assertSame('medina.xkar.web.id', $payload['expected_hostname']);
        $this->assertSame('mail', $payload['proxy_service']);
        $this->assertSame('https://mail.xkar.web.id', $payload['mail_target']);
        $this->assertSame('admin@example.com', $payload['email']);
    }

    #[TestWith(['http://mail.xkar.web.id'])]
    #[TestWith(['https://mail.xkar.web.id:2087'])]
    #[TestWith(['https://user:secret@mail.xkar.web.id'])]
    #[TestWith(['https://mail.xkar.web.id/SOGo/'])]
    public function test_invalid_mail_targets_are_rejected(string $target): void
    {
        $this->prepareAdministrator();
        $request = $this->mailRequest();
        $request['mail_target'] = $target;

        $this->postJson('/admin/server-settings/operations', $request)
            ->assertUnprocessable()->assertJsonValidationErrors('mail_target');
        $this->assertDatabaseCount('server_settings_operations', 0);
    }

    public function test_mail_request_requires_acknowledgement(): void
    {
        $this->prepareAdministrator();
        $request = $this->mailRequest();
        unset($request['acknowledge']);

        $this->postJson('/admin/server-settings/operations', $request)
            ->assertUnprocessable()->assertJsonValidationErrors('acknowledge');
        $this->assertDatabaseCount('server_settings_operations', 0);
    }

    public function test_guest_cannot_queue_mail_proxies(): void
    {
        $this->postJson('/admin/server-settings/operations', $this->mailRequest())->assertUnauthorized();
        $this->assertDatabaseCount('server_settings_operations', 0);
    }

    public function test_client_cannot_queue_mail_proxies(): void
    {
        $this->actingAs(User::factory()->create());

        $this->postJson('/admin/server-settings/operations', $this->mailRequest())->assertForbidden();
        $this->assertDatabaseCount('server_settings_operations', 0);
    }

    public function test_legacy_manage_request_still_queues_without_mail_fields(): void
    {
        $this->prepareAdministrator();

        $response = $this->postJson('/admin/server-settings/operations', [
            'action' => 'service_proxy_apply', 'expected_hostname' => 'medina.xkar.web.id',
            'manage_target' => 'https://manage.xkar.web.id:2087', 'acknowledge' => '1',
        ]);

        $response->assertAccepted();
        $payload = json_decode(DB::table('server_settings_operations')->find($response->json('operation_id'))->payload, true);
        $this->assertSame('https://manage.xkar.web.id:2087', $payload['manage_target']);
        $this->assertArrayNotHasKey('mail_target', $payload);
        $this->assertArrayNotHasKey('proxy_service', $payload);
    }

    public function test_settings_show_independent_mail_and_manage_forms(): void
    {
        $this->prepareAdministrator();
        config(['app.url' => 'https://manage.xkar.web.id:2087']);

        $this->get('/admin/server-settings')->assertOk()
            ->assertSee('Review and Apply Mail Proxies')
            ->assertSee('Review and Apply Global Proxies')
            ->assertViewHas('mailTarget', 'https://mail.xkar.web.id');
    }
}
