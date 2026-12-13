<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\DomainOperation;
use App\Models\HostingAccount;
use App\Models\HostingDomain;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\WorkspaceSessionTestCase;

class DomainActionProgressTest extends WorkspaceSessionTestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function operation(string $action = 'delete', string $status = 'queued', string $stage = 'queued'): DomainOperation
    {
        $admin = User::factory()->administrator()->create();
        $owner = HostingAccount::factory()->create(['status' => 'active']);
        $domain = HostingDomain::query()->create(['hosting_account_id' => $owner->id, 'created_by' => $admin->id, 'name' => 'shop.example.org', 'kind' => 'subdomain', 'parent_domain' => $owner->primary_domain, 'document_root' => '/home/'.$owner->username.'/domains/shop/public_html', 'php_version' => '8.4', 'status' => 'active', 'ssl_requested' => true, 'ssl_status' => 'issued', 'dns_status' => 'ready']);

        return DomainOperation::query()->create(['hosting_domain_id' => $domain->id, 'domain_name' => $domain->name, 'requested_by' => $admin->id, 'action' => $action, 'status' => $status, 'stage' => $stage, 'message' => 'Reviewed operation result.', 'payload' => ['private' => 'never-public']]);
    }

    public function test_guest_and_non_admin_cannot_read_existing_operation_progress(): void
    {
        $operation = $this->operation();
        $url = '/admin/setup-progress/domain-operation/'.$operation->id;
        $this->getJson($url)->assertUnauthorized();
        $this->actingInWorkspace(User::factory()->create(['is_admin' => false, 'is_active' => true]))->getJson($url)->assertForbidden();
    }

    public function test_deletion_has_five_worker_stages_and_does_not_expose_payload(): void
    {
        $operation = $this->operation('delete', 'running', 'website');
        $this->actingInWorkspace(User::findOrFail($operation->requested_by));
        $this->getJson('/admin/setup-progress/domain-operation/'.$operation->id)->assertOk()->assertJsonPath('index', 3)->assertJsonCount(5, 'steps')->assertJsonPath('steps.3.label', 'Retire and verify HTTP 410')->assertJsonPath('busy', true)->assertJsonMissingPath('payload')->assertDontSee('never-public');
    }

    public function test_success_is_available_after_domain_record_has_been_deleted(): void
    {
        $operation = $this->operation('delete', 'succeeded', 'complete');
        $this->actingInWorkspace(User::findOrFail($operation->requested_by));
        HostingDomain::findOrFail($operation->hosting_domain_id)->delete();
        $this->getJson('/admin/setup-progress/domain-operation/'.$operation->id)->assertOk()->assertJsonPath('completed', true)->assertJsonPath('index', 4)->assertJsonPath('name', 'shop.example.org')->assertJsonPath('heading', 'Domain deleted successfully')->assertJsonPath('busy', false);
    }

    public function test_failed_deletion_keeps_failed_stage_and_never_invents_a_finish_time(): void
    {
        $operation = $this->operation('delete', 'failed', 'website');
        $this->actingInWorkspace(User::findOrFail($operation->requested_by));
        $this->getJson('/admin/setup-progress/domain-operation/'.$operation->id)->assertOk()->assertJsonPath('completed', false)->assertJsonPath('failed', true)->assertJsonPath('steps.3.state', 'failed')->assertJsonPath('finished', null);
    }

    public function test_completed_ssl_attempt_with_pending_certificate_is_attention(): void
    {
        $operation = $this->operation('ssl', 'succeeded', 'complete');
        $this->actingInWorkspace(User::findOrFail($operation->requested_by));
        HostingDomain::findOrFail($operation->hosting_domain_id)->update(['ssl_status' => 'pending', 'status' => 'ssl_pending']);
        $this->getJson('/admin/setup-progress/domain-operation/'.$operation->id)->assertOk()->assertJsonPath('completed', false)->assertJsonPath('attention', true)->assertJsonPath('status', 'ssl_pending')->assertJsonPath('index', 3)->assertJsonPath('busy', false);
    }

    public function test_document_root_update_includes_php_verification_stage(): void
    {
        $operation = $this->operation('edit_root', 'running', 'verification');
        $this->actingInWorkspace(User::findOrFail($operation->requested_by));
        $this->getJson('/admin/setup-progress/domain-operation/'.$operation->id)->assertOk()->assertJsonCount(6, 'steps')->assertJsonPath('index', 4)->assertJsonPath('steps.4.label', 'Verify PHP identity');
    }

    public function test_missing_domain_does_not_claim_http_or_https_readiness(): void
    {
        $operation = $this->operation('ssl', 'succeeded', 'complete');
        $this->actingInWorkspace(User::findOrFail($operation->requested_by));
        HostingDomain::findOrFail($operation->hosting_domain_id)->delete();
        $this->getJson('/admin/setup-progress/domain-operation/'.$operation->id)->assertOk()->assertJsonPath('completed', false)->assertJsonPath('heading', 'SSL readiness needs review')->assertJsonPath('message', 'The domain record is unavailable. SSL readiness cannot be verified.');
    }
}
