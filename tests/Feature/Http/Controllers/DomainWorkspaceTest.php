<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\DomainOperation;
use App\Models\HostingAccount;
use App\Models\HostingDomain;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\WorkspaceSessionTestCase;

class DomainWorkspaceTest extends WorkspaceSessionTestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function site(string $label = 'shop', string $kind = 'subdomain'): HostingDomain
    {
        $account = HostingAccount::factory()->create(['status' => 'active']);

        return HostingDomain::query()->create(['hosting_account_id' => $account->id, 'name' => $label.'.'.$account->primary_domain, 'kind' => $kind, 'status' => $kind === 'observed' ? 'observed' : 'active', 'document_root' => '/home/'.$account->username.'/domains/'.$label.'/public_html', 'php_version' => $account->php_version, 'ssl_requested' => false, 'ssl_status' => 'not_requested', 'dns_status' => 'ready', 'stage' => 'complete', 'created_by' => User::factory()->administrator()->create()->id]);
    }

    public function test_list_combines_primary_and_subdomains_in_one_ajax_replaceable_table(): void
    {
        $site = $this->site();
        $this->actingInWorkspace(User::factory()->administrator()->create())->get('/admin/domains')->assertOk()->assertSee($site->name)->assertSee($site->account->primary_domain)->assertSee('id="asdig-domain-results"', false)->assertSee('data-domain-sort', false)->assertSee('data-domain-row', false);
    }

    public function test_filter_and_sort_are_validated_and_applied_to_the_combined_list(): void
    {
        $one = $this->site('alpha');
        $two = $this->site('zulu');
        $this->actingInWorkspace(User::factory()->administrator()->create());
        $this->get('/admin/domains?kind=subdomain&sort=name&direction=desc')->assertOk()->assertSeeInOrder([$two->name, $one->name])->assertDontSee('>Primary domain</td>', false);
        $this->get('/admin/domains?kind=subdomain&account='.$one->hosting_account_id)->assertOk()->assertSee($one->name)->assertDontSee($two->name);
        $this->getJson('/admin/domains?sort=name%20DESC%3BDROP&direction=sideways')->assertUnprocessable()->assertJsonValidationErrors(['sort', 'direction']);
    }

    public function test_non_administrators_cannot_read_dialogs_queue_actions_or_see_operations(): void
    {
        $site = $this->site();
        $this->actingInWorkspace(User::factory()->create())->get('/admin/domains/details/site/'.$site->id)->assertForbidden();
        $this->postJson('/admin/domains/'.$site->id.'/operations', ['action' => 'ssl'])->assertForbidden();
        $this->postJson('/admin/domains/bulk/preview', ['ids' => [$site->id], 'action' => 'ssl'])->assertForbidden();
        $this->assertDatabaseCount('domain_operations', 0);
    }

    public function test_ssl_is_queued_without_optimistically_modifying_the_domain(): void
    {
        $site = $this->site();
        $this->actingInWorkspace(User::factory()->administrator()->create())->postJson('/admin/domains/'.$site->id.'/operations', ['action' => 'ssl'])->assertAccepted();
        $operation = DomainOperation::query()->sole();
        $this->assertSame('ssl', $operation->action);
        $this->assertSame('queued', $operation->status);
        $this->assertFalse($site->fresh()->ssl_requested);
        $this->getJson('/admin/domain-operations/'.$operation->id.'/progress')->assertOk()->assertJsonMissingPath('payload')->assertJsonPath('status', 'queued');
    }

    public function test_custom_paths_and_observed_sites_are_refused_at_the_boundary(): void
    {
        $site = $this->site();
        $observed = $this->site('legacy', 'observed');
        $this->actingInWorkspace(User::factory()->administrator()->create());
        $this->postJson('/admin/domains/'.$site->id.'/operations', ['action' => 'edit_root', 'document_root' => '/etc'])->assertUnprocessable()->assertJsonValidationErrors('document_root');
        $this->postJson('/admin/domains/'.$observed->id.'/operations', ['action' => 'ssl'])->assertUnprocessable();
        $this->get('/admin/domains/details/primary/'.$site->hosting_account_id)->assertOk()->assertSee('Primary domains are managed through User Accounts.')->assertSee('name="document_root"', false);
        $this->assertDatabaseCount('domain_operations', 0);
    }

    public function test_delete_requires_delete_keyword_and_acknowledged_scope(): void
    {
        $site = $this->site();
        $this->actingInWorkspace(User::factory()->administrator()->create());
        $this->postJson('/admin/domains/'.$site->id.'/operations', ['action' => 'delete', 'delete_scope' => 'website_keep_files_v2', 'confirmation' => $site->name, 'acknowledge' => '1'])->assertUnprocessable()->assertJsonValidationErrors('confirmation');
        $this->postJson('/admin/domains/'.$site->id.'/operations', ['action' => 'delete', 'delete_scope' => 'website_keep_files_v2', 'confirmation' => 'delete', 'acknowledge' => '1'])->assertUnprocessable()->assertJsonValidationErrors('confirmation');
        $this->postJson('/admin/domains/'.$site->id.'/operations', ['action' => 'delete', 'delete_scope' => 'website_keep_files_v2', 'confirmation' => 'DELETE', 'acknowledge' => '0'])->assertUnprocessable();
        $this->get('/admin/domains/details/site/'.$site->id)->assertOk()->assertSee('Type <strong>DELETE</strong> to confirm', false);
        $this->postJson('/admin/domains/'.$site->id.'/operations', ['action' => 'delete', 'delete_scope' => 'website_keep_files_v2', 'confirmation' => 'DELETE', 'acknowledge' => '1'])->assertAccepted();
        $this->get('/admin/domains/details/site/'.$site->id)->assertOk()->assertDontSee('Type <strong>DELETE</strong> to confirm', false)->assertSee('Another operation is running');
        $this->assertSame($site->name, DomainOperation::query()->sole()->payload['confirmation']);
        $this->assertDatabaseHas('hosting_domains', ['id' => $site->id]);
    }

    public function test_bulk_requires_a_matching_actor_bound_preview_and_prevents_duplicate_queueing(): void
    {
        $site = $this->site();
        $admin = User::factory()->administrator()->create();
        $this->actingInWorkspace($admin);
        $input = ['ids' => [$site->id], 'action' => 'ssl'];
        $preview = $this->postJson('/admin/domains/bulk/preview', $input)->assertOk()->json('confirmation_token');
        $this->postJson('/admin/domains/bulk', array_merge($input, ['confirmation_token' => 'bad']))->assertUnprocessable();
        $this->postJson('/admin/domains/bulk', array_merge($input, ['confirmation_token' => $preview]))->assertAccepted()->assertJsonPath('results.0.status', 'queued');
        $this->postJson('/admin/domains/bulk', array_merge($input, ['confirmation_token' => $preview]))->assertAccepted()->assertJsonPath('results.0.status', 'skipped');
        $this->assertDatabaseCount('domain_operations', 1);
    }
}
