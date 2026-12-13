<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\HostingAccount;
use App\Models\MailOperation;
use App\Models\MailResource;
use App\Models\MailServerState;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\WorkspaceSessionTestCase;

class MailManagerTest extends WorkspaceSessionTestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function admin(): User
    {
        $admin = User::factory()->administrator()->create();
        $this->actingInWorkspace($admin);

        return $admin;
    }

    private function ready(): void
    {
        MailServerState::query()->forceCreate(['id' => 1, 'verified' => true, 'status' => 'ready', 'message' => 'Verified', 'checked_at' => now(), 'facts' => ['services' => ['postfix' => 'active'], 'hostname' => 'medina.xkar.web.id']]);
    }

    private function owner(): HostingAccount
    {
        return HostingAccount::factory()->create(['status' => 'active', 'username' => 'xkar', 'primary_domain' => 'xkar.web.id']);
    }

    private function domain(HostingAccount $owner): MailResource
    {
        return MailResource::query()->create(['kind' => 'domain', 'name' => 'xkar.web.id', 'hosting_account_id' => $owner->id, 'managed' => true, 'present' => true, 'status' => 'local', 'details' => ['routing' => 'local', 'revision' => 'reviewed']]);
    }

    private function mailbox(HostingAccount $owner): MailResource
    {
        return MailResource::query()->create(['kind' => 'mailbox', 'name' => 'info@xkar.web.id', 'hosting_account_id' => $owner->id, 'managed' => true, 'present' => true, 'status' => 'active', 'quota_bytes' => 1073741824, 'details' => ['domain' => 'xkar.web.id', 'revision' => 'reviewed']]);
    }

    public function test_guests_and_clients_cannot_read_or_queue_mail_operations(): void
    {
        $this->get('/admin/email')->assertRedirect('/admin/login');
        $this->actingInWorkspace(User::factory()->create(['is_admin' => false, 'is_active' => true]));
        $this->get('/admin/email')->assertForbidden();
        $this->postJson('/admin/email/operations', ['action' => 'check'])->assertForbidden();
    }

    public function test_all_workspace_tabs_render_before_foundation_is_installed(): void
    {
        $this->admin();
        $this->get('/admin/email?tab=overview')->assertOk()->assertSee('Setup or verification required');
        foreach (['domains', 'mailboxes', 'aliases', 'spam', 'queue', 'logs', 'webmail', 'dkim', 'spf', 'dmarc'] as $tab) {
            $this->get('/admin/email?tab='.$tab)->assertOk()
                ->assertSee('data-ready="false"', false)->assertSee('data-tab="'.$tab.'"', false);
        }
    }

    public function test_dkim_view_shows_public_record_and_verification_instead_of_domain_creation(): void
    {
        $this->admin();
        $this->ready();
        $owner = $this->owner();
        $domain = $this->domain($owner);
        $domain->update(['details' => ['public_key' => 'cHVibGljLWtleQ==', 'dkim_verified' => true, 'dns' => ['checked' => 1794067200]]]);
        $this->get('/admin/email?tab=dkim')->assertOk()
            ->assertSee('DKIM signing records')
            ->assertSee('asdig._domainkey.xkar.web.id')
            ->assertSee('v=DKIM1; k=rsa; p=cHVibGljLWtleQ==')
            ->assertSee('DNS verified')
            ->assertDontSee('data-mail-create="domain_create"', false);
        $this->get('/admin/email?tab=dkim&q=nomatch')->assertOk()->assertSee('No matching mail domains.');
    }

    public function test_spf_view_shows_multiple_published_records_without_claiming_authentication_passed(): void
    {
        $this->admin();
        $this->ready();
        $owner = $this->owner();
        $domain = $this->domain($owner);
        $this->mailbox($owner);
        $domain->update(['details' => ['dns' => ['checked' => 1794067200, 'spf' => "\"v=spf1 ip4:104.168.82.69 ~all\"\n\"v=spf1 include:other.example -all\"\n\"unrelated TXT record\""], 'spf_value' => 'v=spf1 ip4:104.168.82.69 ~all']]);
        $response = $this->get('/admin/email?tab=spf')->assertOk()
            ->assertSee('SPF sender authorization')
            ->assertSee('Multiple SPF records')
            ->assertSee('include:other.example')
            ->assertSee('Suggested baseline for this server');
        $document = new DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $results = (new DOMXPath($document))->query('//*[@data-mail-results]')->item(0);
        $this->assertNotNull($results);
        $this->assertStringNotContainsString('info@xkar.web.id', $results->textContent);
    }

    public function test_dmarc_view_preserves_existing_policy_and_shows_its_dns_name(): void
    {
        $this->admin();
        $this->ready();
        $owner = $this->owner();
        $domain = $this->domain($owner);
        $domain->update(['details' => ['dns' => ['checked' => 1794067200, 'dmarc' => '"v=DMARC1; p=reject; rua=mailto:reports@xkar.web.id"'], 'dmarc_value' => 'v=DMARC1; p=none']]);
        $this->get('/admin/email?tab=dmarc')->assertOk()
            ->assertSee('DMARC policy records')
            ->assertSee('_dmarc.xkar.web.id')
            ->assertSee('p=reject')
            ->assertSee('Record found')
            ->assertDontSee('Suggested starting policy');
        $this->assertDatabaseCount('mail_operations', 0);
    }

    public function test_dmarc_view_flags_multiple_records_and_offers_a_baseline_only_when_no_record_is_detected(): void
    {
        $this->admin();
        $this->ready();
        $owner = $this->owner();
        $domain = $this->domain($owner);
        $domain->update(['details' => ['dns' => ['checked' => 1794067200, 'dmarc' => "\"v=DMARC1; p=none\"\n\"v=DMARC1; p=reject\""]]]);
        $this->get('/admin/email?tab=dmarc')->assertOk()->assertSee('Multiple DMARC records')->assertDontSee('Suggested starting policy');
        $domain->update(['details' => ['dns' => ['checked' => 1794067200, 'dmarc' => '']]]);
        $this->get('/admin/email?tab=dmarc')->assertOk()->assertSee('No DMARC record detected')->assertSee('Suggested starting policy')->assertSee('v=DMARC1; p=none');
    }

    public function test_readiness_gate_blocks_mail_changes_but_allows_a_check(): void
    {
        $this->admin();
        $owner = $this->owner();
        $this->postJson('/admin/email/operations', ['action' => 'domain_create', 'hosting_account_id' => $owner->id, 'domain' => 'xkar.web.id', 'routing' => 'external'])->assertUnprocessable();
        $this->postJson('/admin/email/operations', ['action' => 'check'])->assertAccepted();
        $this->assertDatabaseCount('mail_operations', 1);
    }

    public function test_stale_readiness_is_not_accepted(): void
    {
        $this->admin();
        $this->ready();
        MailServerState::query()->whereKey(1)->update(['checked_at' => now()->subMinutes(4)]);
        $owner = $this->owner();
        $this->postJson('/admin/email/operations', ['action' => 'domain_create', 'hosting_account_id' => $owner->id, 'domain' => 'xkar.web.id', 'routing' => 'external'])->assertUnprocessable();
    }

    public function test_local_routing_requires_explicit_confirmation_and_ownership(): void
    {
        $this->admin();
        $this->ready();
        $owner = $this->owner();
        $input = ['action' => 'domain_create', 'hosting_account_id' => $owner->id, 'domain' => 'xkar.web.id', 'routing' => 'local'];
        $this->postJson('/admin/email/operations', $input)->assertUnprocessable()->assertJsonValidationErrors('confirmation');
        $input['domain'] = 'someone-else.example';
        $input['confirmation'] = 'LOCAL';
        $this->postJson('/admin/email/operations', $input)->assertUnprocessable()->assertJsonValidationErrors('domain');
        $input['domain'] = 'xkar.web.id';
        $this->postJson('/admin/email/operations', $input)->assertAccepted();
        $this->assertSame('LOCAL', MailOperation::query()->sole()->payload['confirmation']);
    }

    public function test_mailbox_creation_stores_hash_and_integer_quota_without_plain_password(): void
    {
        $this->admin();
        $this->ready();
        $owner = $this->owner();
        $this->domain($owner);
        $password = 'Abc123!xyz90';
        $short = substr($password, 0, 11);
        $this->postJson('/admin/email/operations', ['action' => 'mailbox_create', 'hosting_account_id' => $owner->id, 'domain' => 'xkar.web.id', 'local_part' => 'info', 'quota_mb' => '1024', 'password' => $short, 'password_confirmation' => $short])->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertDatabaseCount('mail_operations', 0);
        $this->postJson('/admin/email/operations', ['action' => 'mailbox_create', 'hosting_account_id' => $owner->id, 'domain' => 'xkar.web.id', 'local_part' => 'info', 'quota_mb' => '1024', 'password' => $password, 'password_confirmation' => $password])->assertAccepted();
        $op = MailOperation::query()->sole();
        $this->assertSame(1024, $op->payload['quota_mb']);
        $this->assertMatchesRegularExpression('/\A\$6\$rounds=100000\$/', $op->payload['password_hash']);
        $this->assertStringNotContainsString($password, json_encode($op->payload));
        $this->getJson('/admin/email/operations/'.$op->id.'/progress')->assertOk()->assertJsonMissingPath('payload')->assertJsonMissingPath('password_hash');
    }

    public function test_client_can_queue_create_edit_and_delete_for_their_own_mailboxes(): void
    {
        $this->ready();
        $owner = $this->owner();
        $this->domain($owner);
        $client = User::factory()->create([
            'is_admin' => false, 'is_active' => true, 'linux_hosting_account_id' => $owner->id,
        ]);
        $this->actingInWorkspace($client, 'customer');
        $url = '/client/email/operations';
        $account = ['hosting_account_id' => $owner->id];
        $password = 'Fixture-mail-password-2026';

        $this->postJson($url, $account + [
            'action' => 'mailbox_create', 'domain' => $owner->primary_domain, 'local_part' => 'info',
            'quota_mb' => 1024, 'password' => $password, 'password_confirmation' => $password,
        ])->assertAccepted();
        $created = MailOperation::query()->sole();
        $this->assertSame($client->id, $created->requested_by);
        $this->assertSame('info@'.$owner->primary_domain, $created->payload['name']);
        $this->assertStringNotContainsString($password, json_encode($created->payload));

        // Model the inventory published by a successful create without running a live worker.
        $created->forceFill(['status' => 'completed'])->save();
        $mailbox = $this->mailbox($owner);
        $resource = $account + ['resource_id' => $mailbox->id];

        $this->postJson($url, $resource + ['action' => 'mailbox_quota', 'quota_mb' => 512])->assertAccepted();
        $edited = MailOperation::query()->where('action', 'mailbox_quota')->sole();
        $this->assertSame(['name' => $mailbox->name, 'revision' => 'reviewed', 'quota_mb' => 512], $edited->payload);
        $this->assertSame($mailbox->quota_bytes, $mailbox->fresh()->quota_bytes);

        $edited->forceFill(['status' => 'completed'])->save();
        $this->postJson($url, $resource + [
            'action' => 'mailbox_password', 'password' => $password, 'password_confirmation' => $password,
        ])->assertAccepted();
        $passwordEdit = MailOperation::query()->where('action', 'mailbox_password')->sole();
        $this->assertMatchesRegularExpression('/^[$]6[$]rounds=100000[$]/', $passwordEdit->payload['password_hash']);
        $this->assertStringNotContainsString($password, json_encode($passwordEdit->payload));
        $passwordEdit->forceFill(['status' => 'completed'])->save();

        $this->postJson($url, $resource + ['action' => 'mailbox_delete', 'confirmation' => 'DELETE'])->assertAccepted();
        $deleted = MailOperation::query()->where('action', 'mailbox_delete')->sole();
        $this->assertSame($mailbox->name, $deleted->payload['name']);
        $this->assertTrue($mailbox->fresh()->present);
    }

    public function test_mailbox_quota_edit_queues_the_reviewed_mailbox_and_leaves_live_quota_unchanged(): void
    {
        $this->admin();
        $this->ready();
        $mailbox = $this->mailbox($this->owner());

        $this->postJson('/admin/email/operations', [
            'action' => 'mailbox_quota', 'resource_id' => $mailbox->id, 'quota_mb' => 512,
        ])->assertAccepted();

        $operation = MailOperation::query()->sole();
        $this->assertSame('mailbox_quota', $operation->action);
        $this->assertSame(['name' => $mailbox->name, 'revision' => 'reviewed', 'quota_mb' => 512], $operation->payload);
        $this->assertSame($mailbox->quota_bytes, $mailbox->fresh()->quota_bytes);
    }

    public function test_delete_requires_delete_word_and_does_not_delete_in_web_request(): void
    {
        $this->admin();
        $this->ready();
        $owner = $this->owner();
        $box = $this->mailbox($owner);
        $input = ['action' => 'mailbox_delete', 'resource_id' => $box->id, 'confirmation' => 'wrong'];
        $this->postJson('/admin/email/operations', $input)->assertUnprocessable()->assertJsonValidationErrors('confirmation');
        $input['confirmation'] = 'DELETE';
        $this->postJson('/admin/email/operations', $input)->assertAccepted();
        $this->assertTrue($box->fresh()->present);
        $this->assertSame('DELETE', MailOperation::query()->sole()->payload['confirmation']);
    }

    public function test_existing_unmanaged_resources_cannot_be_adopted_from_modal(): void
    {
        $this->admin();
        $this->ready();
        $owner = $this->owner();
        $box = $this->mailbox($owner);
        $box->update(['managed' => false]);
        $this->postJson('/admin/email/operations', ['action' => 'mailbox_suspend', 'resource_id' => $box->id])->assertUnprocessable();
        $this->assertDatabaseCount('mail_operations', 0);
    }

    public function test_list_filters_sorting_and_credential_free_csv(): void
    {
        $this->admin();
        $owner = $this->owner();
        $this->mailbox($owner);
        MailResource::query()->create(['kind' => 'mailbox', 'name' => 'other@example.com', 'managed' => false, 'present' => true, 'status' => 'review', 'details' => []]);
        $this->get('/admin/email?tab=mailboxes&q=info&sort=status&direction=desc')->assertOk()->assertSee('info@xkar.web.id')->assertDontSee('other@example.com')->assertSee('aria-sort="descending"', false);
        $response = $this->get('/admin/email/export?tab=mailboxes&q=info')->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringContainsString('info@xkar.web.id', $csv);
        $this->assertStringNotContainsString('other@example.com', $csv);
        $this->assertStringNotContainsString('password', $csv);
    }

    public function test_only_one_pending_mail_change_is_queued(): void
    {
        $this->admin();
        $this->ready();
        $this->postJson('/admin/email/operations', ['action' => 'check'])->assertAccepted();
        $this->postJson('/admin/email/operations', ['action' => 'check'])->assertUnprocessable();
        $this->assertDatabaseCount('mail_operations', 1);
    }

    public function test_spam_scores_are_validated_and_encoded_as_numbers(): void
    {
        $this->admin();
        $this->ready();
        $this->postJson('/admin/email/operations', ['action' => 'spam_update', 'reject_score' => 6, 'header_score' => 8])->assertUnprocessable();
        $this->postJson('/admin/email/operations', ['action' => 'spam_update', 'reject_score' => '15', 'header_score' => '6'])->assertAccepted();
        $this->assertSame(15, MailOperation::query()->sole()->payload['reject_score']);
    }

    public function test_mailbox_and_check_progress_pages_render_and_include_timers(): void
    {
        $admin = $this->admin();
        foreach (['check', 'mailbox_delete'] as $action) {
            $op = MailOperation::query()->create(['requested_by' => $admin->id, 'action' => $action, 'status' => 'queued', 'stage' => 'queued', 'message' => 'Queued', 'payload' => []]);
            $this->get('/admin/email/operations/'.$op->id)->assertOk()->assertSee('data-mail-operation', false)->assertSee('data-mail-total', false);
        }
    }
}
