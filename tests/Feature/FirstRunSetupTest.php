<?php

namespace Tests\Feature;

use App\Http\Controllers\MailManagerController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Tests\WorkspaceSessionTestCase;

class FirstRunSetupTest extends WorkspaceSessionTestCase
{
    use RefreshDatabase;

    public function test_setup_requires_administrator_access(): void
    {
        $this->get('/admin/first-run')->assertRedirect(route('login'));

        $this->actingInWorkspace(User::factory()->create())
            ->get('/admin/first-run')->assertForbidden();
    }

    public function test_fresh_install_offers_setup_and_an_administrator_can_resume_it(): void
    {
        config(['asdesk.first_run_setup' => true]);
        $this->actingInWorkspace(User::factory()->administrator()->create());

        $this->get('/admin')->assertRedirect(route('admin.first-run.show'));
        $this->get('/admin/first-run')->assertOk()->assertSee('id="asdesk-first-run-dialog"', false)->assertSee('Administrator email');
        $this->post('/admin/first-run', ['direction' => 'next'])->assertRedirect();
        $this->post('/admin/first-run', ['direction' => 'later', 'domain' => 'Example.com'])
            ->assertRedirect(route('admin.dashboard'));
        $this->get('/admin/first-run')->assertOk()->assertSee('example.com');
        $this->post('/admin/first-run', ['direction' => 'next'])->assertRedirect();
        $this->get('/admin/first-run')->assertOk()->assertSee('No BIND check recorded');
        Process::fake(['*' => Process::result(output: '["ns1.example.com","ns2.example.com"]')]);
        $this->post('/admin/first-run', ['direction' => 'check-dns'])->assertRedirect();
        $this->get('/admin/first-run')->assertOk()->assertSee('ns1.example.com, ns2.example.com');
        $this->post('/admin/first-run', ['direction' => 'next'])->assertRedirect();
        $this->get('/admin/first-run')->assertOk()
            ->assertSee('bash asdesk-install.sh --install-account-provisioning --apply')
            ->assertSee('value="create" disabled', false);
        $this->post('/admin/first-run', ['direction' => 'create'])->assertRedirect(route('admin.first-run.show'));
        $this->getJson('/admin/first-run?provisioning_status=1')->assertExactJson(['available' => false, 'state' => 'manual']);

        $wakeDirectory = config('queue.asdig_wake_directory');
        mkdir($wakeDirectory);
        touch($wakeDirectory.'/accounts');
        try {
            $this->getJson('/admin/first-run?provisioning_status=1')->assertExactJson(['available' => true, 'state' => 'manual']);
            $this->get('/admin/first-run')->assertOk()->assertDontSee('value="create" disabled', false);
            $this->post('/admin/first-run', ['direction' => 'create'])
                ->assertRedirect(route('admin.hosting-accounts.create', ['primary_domain' => 'example.com']));
            $this->get('/admin/accounts/create?primary_domain=example.com')->assertOk()->assertSee('value="example.com"', false);
        } finally {
            unlink($wakeDirectory.'/accounts');
            rmdir($wakeDirectory);
        }
    }

    public function test_first_run_saves_the_certificate_contact_before_account_creation(): void
    {
        $this->actingInWorkspace(User::factory()->administrator()->create());
        DB::table('server_settings_states')->insert([
            'id' => 1,
            'facts' => json_encode(['hostname' => 'host.example.com', 'primary_ip' => '192.0.2.1'], JSON_THROW_ON_ERROR),
            'checked_at' => now(),
        ]);

        $this->get('/admin/first-run')->assertOk()
            ->assertSee('Save hostname')
            ->assertSee('value="host.example.com"', false)
            ->assertSee('TLS certificate contact email');

        $this->postJson('/admin/first-run', [
            'direction' => 'save-certificate-email',
            'certificate_email' => 'not-an-email',
        ])->assertUnprocessable()->assertJsonValidationErrors('certificate_email');

        $this->post('/admin/first-run', [
            'direction' => 'save-certificate-email',
            'certificate_email' => 'certificates@example.com',
        ])->assertRedirect(route('admin.first-run.show'));

        $this->get('/admin/first-run')->assertOk()
            ->assertSee('value="certificates@example.com"', false);
        $this->assertDatabaseCount('hosting_accounts', 0);
    }

    public function test_first_run_queues_managed_mail_once_while_setup_is_pending(): void
    {
        $administrator = User::factory()->administrator()->create();
        $mail = app(MailManagerController::class);

        $operation = $mail->queueManagedMailSetup($administrator->id, 'certificates@example.com', firstRun: true);

        $this->assertSame('managed_mail_setup', $operation->action);
        $this->assertSame('queued', $operation->status);
        $this->assertSame(['certificate_email' => 'certificates@example.com'], $operation->payload);
        $this->assertNull($mail->queueManagedMailSetup($administrator->id, 'certificates@example.com', firstRun: true));
        $this->assertDatabaseCount('mail_operations', 1);
    }

    public function test_first_run_hostname_form_queues_the_existing_server_setting(): void
    {
        $admin = User::factory()->administrator()->create();
        $this->actingInWorkspace($admin);
        DB::table('server_settings_states')->insert([
            'id' => 1,
            'facts' => json_encode(['hostname' => 'old.example.com'], JSON_THROW_ON_ERROR),
            'checked_at' => now(),
        ]);

        $this->postJson(route('admin.server-settings.store'), [
            'action' => 'hostname',
            'expected_hostname' => 'old.example.com',
            'hostname' => 'new.example.com',
            'acknowledge' => '1',
        ])->assertAccepted();

        $this->assertDatabaseHas('server_settings_operations', [
            'action' => 'hostname',
            'requested_by' => $admin->id,
            'status' => 'queued',
        ]);
    }

    public function test_nameserver_step_renders_the_form_then_displays_saved_worker_results(): void
    {
        $admin = User::factory()->administrator()->create();
        $this->actingInWorkspace($admin);

        $this->post('/admin/first-run', ['direction' => 'next'])->assertRedirect();
        config(['app.url' => 'https://181.41.217.135:2087']);
        $this->get('/admin/first-run')->assertOk()
            ->assertSee('data-asdesk-wizard-nameservers', false)
            ->assertSee('name="nameserver_pair[0][ipv4]" required maxlength="15" value="181.41.217.135"', false)
            ->assertSee('name="nameserver_pair[1][ipv4]" required maxlength="15" value="181.41.217.135"', false)
            ->assertSee('Save Nameserver Defaults')
            ->assertDontSee('Saved nameservers');
        config(['app.url' => 'https://127.0.0.1:2087']);
        $this->get('/admin/first-run')->assertOk()
            ->assertSee('name="nameserver_pair[0][ipv4]" required maxlength="15" value=""', false);

        DB::table('server_settings_operations')->insert([
            'requested_by' => $admin->id,
            'action' => 'dns_nameserver_setup',
            'status' => 'succeeded',
            'stage' => 'complete',
            'message' => 'Nameserver defaults saved.',
            'payload' => '{}',
            'result' => json_encode(['nameserver_pair' => [
                ['name' => 'ns1.example.com', 'ipv4' => '192.0.2.10'],
                ['name' => 'ns2.example.com', 'ipv4' => '192.0.2.11'],
            ]], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->get('/admin/first-run')->assertOk()
            ->assertSee('Saved nameservers')
            ->assertSee('ns1.example.com')
            ->assertSee('192.0.2.11');
    }
}
