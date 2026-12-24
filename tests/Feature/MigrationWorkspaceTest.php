<?php

namespace Tests\Feature;

use App\Http\Controllers\ServerToolsController;
use App\Http\Middleware\IsolateWorkspaceSession;
use App\Models\HostingAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;
use Tests\TestCase;

class MigrationWorkspaceTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite()->withoutMiddleware(IsolateWorkspaceSession::class);
    }

    public function test_admin_can_open_both_importers_from_the_migration_workspace(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'is_active' => true]);
        $this->actingAs($admin)->get('/admin/migration')->assertOk()
            ->assertSee('href="/admin/migration/cwp"', false)->assertSee('href="/admin/migration/cpanel"', false);
        $this->get('/admin/migration/cwp')->assertOk()->assertSee('Import CWP Backup')->assertSee('Review Backup');
        $this->get('/admin/migration/cpanel')->assertOk()->assertSee('cPanel Migration')->assertSee('data-cpanel-upload', false);
        $this->get('/admin/migration/cwp/guide')->assertOk()->assertSee('Run a checkpointed migration');
        $this->get('/admin/cwp-migration')->assertOk()->assertSee('Import CWP Backup');
    }

    public function test_importers_keep_admin_access_and_validate_their_own_archive_formats(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false, 'is_active' => true]));
        $this->get('/admin/migration')->assertForbidden();
        $this->get('/admin/migration/cwp')->assertForbidden();
        $this->get('/admin/migration/cpanel')->assertForbidden();

        $admin = User::factory()->create(['is_admin' => true, 'is_active' => true]);
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $this->actingAs($admin);
        DB::table('server_settings_states')->insertOrIgnore(['id' => 1, 'facts' => '{}', 'checked_at' => now()]);
        $this->postJson('/admin/cwp-migration', ['operation' => 'plan', 'account' => $account->id, 'archive' => '/root/not-staged.tgz'])
            ->assertUnprocessable()->assertJsonValidationErrors('archive');
        $this->post('/admin/cwp-migration', ['operation' => 'plan', 'account' => $account->id, 'archive' => '/root/cwp-migration/account.tgz'])
            ->assertRedirect('/admin/migration/cwp?operation=1');
        $this->getJson('/admin/migration/cwp?operation=1')->assertOk()->assertJsonPath('status', 'queued');

        $job = str_repeat('a', 32);
        $this->mock(ServerToolsController::class, function (MockInterface $worker) use ($job, $account): void {
            $worker->shouldReceive('manageCpanelMigration')->once()
                ->withArgs(fn (Request $request, array $input): bool => $input['operation'] === 'plan'
                    && $input['archive'] === 'cpmove-example.tar.gz' && $input['account'] === $account->id)
                ->andReturn(['ok' => true, 'job' => $job]);
        });
        $this->postJson('/admin/migration/cpanel/plan', ['archive' => '../cpmove-example.tar.gz'])
            ->assertUnprocessable()->assertJsonValidationErrors('archive');
        $this->postJson('/admin/migration/cpanel/plan', ['archive' => 'cpmove-example.tar.gz', 'account' => $account->id])
            ->assertAccepted()->assertJsonPath('job_url', '/admin/migration/cpanel?job='.$job);
    }
}
