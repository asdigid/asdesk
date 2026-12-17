<?php

namespace Tests\Feature;

use App\Http\Middleware\IsolateWorkspaceSession;
use App\Models\AccountOperation;
use App\Models\DnsZone;
use App\Models\HostingAccount;
use App\Models\HostingDomain;
use App\Models\Reseller;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ResellerDelegationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite()->withoutMiddleware([IsolateWorkspaceSession::class, ThrottleRequests::class]);
    }

    public function test_dashboard_attention_uses_reseller_scope_and_links_to_filtered_work(): void
    {
        $login = User::factory()->create(['is_active' => true, 'is_admin' => false]);
        $customer = User::factory()->create();
        $reseller = Reseller::factory()->create([
            'login_user_id' => $login->id, 'login_enabled' => true, 'privileges' => ['ssl', 'support'],
        ]);
        $account = HostingAccount::factory()->create([
            'reseller_id' => $reseller->id, 'status' => 'ssl_pending',
            'ssl_requested' => true, 'ssl_status' => 'pending',
        ]);
        $foreign = HostingAccount::factory()->create(['status' => 'ssl_pending', 'ssl_requested' => true, 'ssl_status' => 'pending']);

        foreach ([[$account, now()], [$account, now()->subDays(8)], [$foreign, now()]] as [$target, $created]) {
            AccountOperation::query()->forceCreate([
                'hosting_account_id' => $target->id, 'account_username' => $target->username,
                'requested_by' => $login->id, 'action' => 'backup', 'status' => 'failed',
                'payload' => [], 'created_at' => $created,
            ]);
        }
        foreach ([
            [$account, 'Awaiting reseller', 'open', null],
            [$account, 'Escalated already', 'open', now()],
            [$account, 'Awaiting customer', 'waiting_client', null],
            [$foreign, 'Foreign ticket', 'open', null],
        ] as [$target, $subject, $status, $escalated]) {
            DB::table('support_tickets')->insert([
                'hosting_account_id' => $target->id, 'user_id' => $customer->id, 'subject' => $subject,
                'status' => $status, 'escalated_at' => $escalated, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->actingAs($login)->get(route('reseller.dashboard'))->assertOk()
            ->assertSee('1 failed operation')->assertSee('1 SSL issue')->assertSee('1 ticket awaiting a reply')
            ->assertSee(route('reseller.hosting.show', ['account' => $account, 'tab' => 'ssl'], absolute: false))
            ->assertDontSee($foreign->primary_domain);
        $this->get(route('reseller.workspace.show', ['section' => 'operations', 'failed_operations' => 1]))->assertOk()
            ->assertViewHas('operations', fn ($operations) => $operations->total() === 1);
        $this->get(route('reseller.support.index', ['awaiting_reply' => 1]))->assertOk()
            ->assertSee('Awaiting reseller')->assertDontSee('Escalated already')
            ->assertDontSee('Awaiting customer')->assertDontSee('Foreign ticket');

        $reseller->forceFill(['privileges' => []])->save();
        $this->get(route('reseller.dashboard'))->assertOk()->assertSee('1 failed operation')
            ->assertDontSee('1 SSL issue')->assertDontSee('1 ticket awaiting a reply');
        $this->get(route('reseller.support.index', ['awaiting_reply' => 1]))->assertForbidden();
    }

    public function test_reseller_reviews_assigned_operations_and_closes_only_assigned_tickets(): void
    {
        $user = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        $reseller = Reseller::factory()->create([
            'login_user_id' => $user->id, 'login_enabled' => true, 'is_active' => true,
            'privileges' => ['support'], 'hosting_feature_set_id' => null,
        ]);
        $assigned = HostingAccount::factory()->create(['reseller_id' => $reseller->id, 'status' => 'active']);
        $other = HostingAccount::factory()->create(['status' => 'active']);
        $operations = [];
        $tickets = [];
        foreach ([$assigned, $other] as $account) {
            $operations[] = AccountOperation::query()->forceCreate([
                'hosting_account_id' => $account->id, 'account_username' => $account->username,
                'requested_by' => $user->id, 'action' => 'backup', 'status' => 'failed', 'payload' => [],
            ])->id;
            $tickets[] = DB::table('support_tickets')->insertGetId([
                'hosting_account_id' => $account->id, 'user_id' => $user->id, 'subject' => 'Support fixture',
                'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->actingAs($user)->get('/reseller/operations?status=needs_review')->assertOk()
            ->assertSee('value="accounts:'.$operations[0].'"', false)
            ->assertDontSee('value="accounts:'.$operations[1].'"', false);
        $this->get('/reseller/operations?detail=accounts:'.$operations[0])->assertOk()->assertSee('Operation #'.$operations[0]);
        $this->get('/reseller/operations?detail=accounts:'.$operations[1])->assertNotFound();
        $this->get('/reseller/operations?account='.$other->id)->assertNotFound();
        $this->post('/reseller/operations', [
            'action' => 'resolve', 'selection' => ['accounts:'.$operations[0], 'accounts:'.$operations[1]],
        ])->assertNotFound();
        $this->assertDatabaseMissing('operation_resolutions', ['module' => 'accounts', 'operation_id' => $operations[0]]);
        $this->post('/reseller/operations', [
            'action' => 'resolve', 'selection' => ['accounts:'.$operations[0]],
        ])->assertRedirect();
        $this->assertDatabaseHas('operation_resolutions', ['module' => 'accounts', 'operation_id' => $operations[0], 'resolved_by' => $user->id]);
        $this->post('/reseller/support/'.$tickets[1], ['action' => 'close'])->assertNotFound();
        $this->get('/reseller/support/'.$tickets[0])->assertOk()->assertSee('Close ticket');
        $this->post('/reseller/support/'.$tickets[0], ['action' => 'close'])->assertRedirect();
        $this->assertDatabaseHas('support_tickets', ['id' => $tickets[0], 'status' => 'closed']);
    }

    public function test_dns_and_ssl_actions_require_current_ownership_and_delegated_permissions(): void
    {
        $login = User::factory()->create(['is_active' => true, 'is_admin' => false]);
        $reseller = Reseller::factory()->create(['login_user_id' => $login->id, 'is_active' => true, 'login_enabled' => true, 'privileges' => ['dns_view']]);
        $owned = HostingAccount::factory()->create(['reseller_id' => $reseller->id, 'status' => 'active', 'ssl_requested' => false]);
        $other = HostingAccount::factory()->create(['status' => 'active']);
        $zone = DnsZone::query()->create(['name' => $owned->primary_domain, 'revision' => str_repeat('a', 64), 'editable' => true, 'message' => 'Ready']);
        $foreignZone = DnsZone::query()->create(['name' => $other->primary_domain, 'revision' => str_repeat('a', 64), 'editable' => true, 'message' => 'Ready']);
        $record = ['action' => 'add', 'revision' => $zone->revision, 'name' => $owned->primary_domain, 'type' => 'A', 'ttl' => 3600, 'value' => '192.0.2.12'];

        $zone->update(['records' => [['id' => str_repeat('b', 64), 'name' => 'www.'.$owned->primary_domain, 'type' => 'A', 'ttl' => 3600, 'value' => '192.0.2.12', 'editable' => true]]]);
        $this->actingAs($login)->get(route('reseller.hosting.show', ['account' => $owned, 'tab' => 'dns']))
            ->assertOk()->assertSee('data-reseller-zone', false)->assertSee('192.0.2.12')
            ->assertDontSee('Add Record')->assertDontSee('Edit or delete');
        $this->get(route('reseller.hosting.show', ['account' => $owned, 'tab' => 'dns', 'zone' => $zone->name, 'type' => 'TXT', 'per_page' => 10]))
            ->assertOk()->assertSee('Cleanup review')->assertSee('No matching records.')->assertDontSee('192.0.2.12');

        $this->get(route('reseller.workspace.show', ['section' => 'domains']))
            ->assertOk()->assertSee($owned->primary_domain)->assertDontSee($other->primary_domain);
        $this->get(route('reseller.workspace.show', ['section' => 'dns', 'q' => $other->primary_domain]))
            ->assertOk()->assertSee('No zones match these filters.');
        $this->get('/reseller/workspace/dns?q=example.org&page=2')
            ->assertRedirect('/reseller/dns?page=2&q=example.org')->assertStatus(301);
        $this->get(route('reseller.workspace.show', ['section' => 'dns']))
            ->assertOk()->assertSee('View records')
            ->assertSee($owned->primary_domain)->assertDontSee($other->primary_domain);
        $this->get(route('reseller.hosting.show', ['account' => $owned, 'tab' => 'dns', 'zone' => $other->primary_domain]))
            ->assertNotFound();
        $this->post(route('reseller.hosting.dns.store', ['account' => $owned, 'zone' => $zone]), $record)->assertForbidden();
        $this->post(route('reseller.hosting.ssl.store', $owned), ['target' => 'account-'.$owned->id])->assertForbidden();
        $reseller->forceFill(['privileges' => ['dns_edit', 'ssl']])->save();

        $this->get(route('reseller.hosting.show', ['account' => $owned, 'tab' => 'dns']))
            ->assertOk()->assertSee('Add Record')->assertSee('Details / Edit')->assertSee('Delete Record');

        $this->get(route('reseller.hosting.show', ['account' => $owned, 'tab' => 'ssl']))->assertOk()->assertSee('Request SSL');
        $this->post(route('reseller.hosting.dns.store', ['account' => $owned, 'zone' => $foreignZone]), $record)->assertNotFound();
        $this->post(route('reseller.hosting.ssl.store', $other), ['target' => 'account-'.$other->id])->assertNotFound();
        $this->post(route('reseller.hosting.dns.store', ['account' => $owned, 'zone' => $zone]), $record)->assertRedirect();
        $dns = DB::table('dns_operations')->sole();
        $this->assertSame($owned->id, json_decode($dns->payload, true)['reseller_account']);
        $endpoint = route('reseller.hosting.dns.store', ['account' => $owned, 'zone' => $zone]);
        $recordId = str_repeat('b', 64);
        foreach ([
            array_replace($record, ['action' => 'edit', 'record_id' => $recordId, 'value' => '192.0.2.13']),
            ['action' => 'delete', 'record_id' => $recordId, 'revision' => $zone->revision, 'confirmation' => 'DELETE'],
            ['action' => 'multi_add', 'revision' => $zone->revision, 'records_text' => 'www 3600 IN A 192.0.2.14'],
            ['action' => 'text_edit', 'revision' => $zone->revision, 'zone_text' => 'www 3600 IN A 192.0.2.15', 'acknowledge' => '1'],
            ['action' => 'bulk_delete', 'revision' => $zone->revision, 'ids' => [$recordId], 'confirmation' => 'DELETE', 'acknowledge' => '1'],
        ] as $change) {
            DB::table('dns_operations')->where('status', 'queued')->update(['status' => 'succeeded']);
            $this->postJson($endpoint, $change)->assertAccepted()->assertJsonStructure(['progress_url']);
            $this->assertDatabaseHas('dns_operations', ['dns_zone_id' => $zone->id, 'action' => $change['action'], 'status' => 'queued']);
        }

        $this->post(route('reseller.hosting.ssl.store', $owned), ['target' => 'account-'.$owned->id])->assertRedirect();
        $operation = DB::table('account_operations')->sole();
        $changes = json_decode($operation->payload, true)['changes'];
        $this->assertTrue($changes['ssl_requested']);
        $this->assertTrue($changes['reseller_ssl']);
        $this->assertSame($reseller->id, $changes['reseller_id']);

        DB::table('account_operations')->where('id', $operation->id)->update(['status' => 'succeeded']);
        $owned->forceFill(['ssl_requested' => true, 'ssl_status' => 'issued'])->save();
        $this->post(route('reseller.hosting.ssl.store', $owned), ['target' => 'account-'.$owned->id])->assertRedirect();
        $renewal = DB::table('server_settings_operations')->sole();
        $this->assertSame(['target' => 'account-'.$owned->id, 'reseller_account' => $owned->id], json_decode($renewal->payload, true));
    }

    public function test_reseller_domain_forms_progress_and_operations_are_scoped_to_owned_accounts(): void
    {
        $login = User::factory()->create(['is_active' => true, 'is_admin' => false]);
        $reseller = Reseller::factory()->create(['login_user_id' => $login->id, 'is_active' => true, 'login_enabled' => true, 'privileges' => ['create']]);
        $owned = HostingAccount::factory()->create(['reseller_id' => $reseller->id, 'status' => 'active', 'ssl_status' => 'issued', 'primary_domain' => 'qa-owner.example.org']);
        $foreign = HostingAccount::factory()->create(['status' => 'active', 'ssl_status' => 'issued', 'primary_domain' => 'qa-foreign.example.org']);

        $this->actingAs($login)->get('/reseller/domains')
            ->assertOk()->assertSee('Add Domain')->assertSee('data-reseller-domain-details', false);
        $this->get('/reseller/domains/create')->assertOk()->assertSee($owned->primary_domain)
            ->assertDontSee($foreign->primary_domain)->assertSee('Domain Alias');
        $this->get('/reseller/domains/details/primary/'.$foreign->id)->assertNotFound();
        $this->postJson('/reseller/domains', ['hosting_account_id' => $foreign->id, 'kind' => 'addon', 'domain_name' => 'addon.example.net', 'ssl_requested' => false])->assertNotFound();
        $this->postJson('/reseller/domains', ['hosting_account_id' => $owned->id, 'kind' => 'alias', 'domain_name' => 'alias.example.net', 'parent_domain' => $foreign->primary_domain])->assertUnprocessable()->assertJsonValidationErrors('parent_domain');

        foreach ([
            ['kind' => 'addon', 'domain_name' => 'addon.example.net', 'ssl_requested' => false],
            ['kind' => 'subdomain', 'label' => 'shop', 'parent_domain' => $owned->primary_domain, 'ssl_requested' => false],
            ['kind' => 'alias', 'domain_name' => 'alias.example.net', 'parent_domain' => $owned->primary_domain],
        ] as $input) {
            $this->post('/reseller/domains', ['hosting_account_id' => $owned->id] + $input)->assertRedirect();
            $this->assertDatabaseHas('hosting_domains', ['hosting_account_id' => $owned->id, 'kind' => $input['kind'], 'created_by' => $login->id, 'status' => 'queued']);
        }

        $domain = HostingDomain::query()->where('kind', 'addon')->sole();
        $domain->update(['status' => 'active']);
        $this->get('/reseller/domains/'.$domain->id.'/setup-progress')->assertOk()->assertJsonPath('kind', 'domain');
        $this->get('/reseller/domains/'.$domain->id.'/progress')->assertOk()->assertJsonPath('kind', 'addon');
        $this->get('/reseller/domains/'.$domain->id)->assertOk()->assertSee('Back to Domains');
        $this->get('/reseller/domains/details/site/'.$domain->id)->assertOk()->assertSee('Save Changes');
        $operation = $this->postJson('/reseller/domains/'.$domain->id.'/operations', [
            'action' => 'edit_root',
            'document_root' => '/home/'.$owned->username.'/domains/addon.example.net/new-root',
        ])->assertAccepted();
        $this->getJson($operation->json('progress_url'))->assertOk()->assertJsonPath('kind', 'domain-operation');

        $domain->update(['hosting_account_id' => $foreign->id]);
        $this->getJson($operation->json('progress_url'))->assertNotFound();
        $this->get('/reseller/domains/details/site/'.$domain->id)->assertNotFound();
        $this->get('/reseller/domains/'.$domain->id.'/setup-progress')->assertNotFound();
        $this->postJson('/reseller/domains/'.$domain->id.'/operations', ['action' => 'ssl'])->assertNotFound();

        $reseller->forceFill(['privileges' => ['dns_view']])->save();
        $this->get('/reseller/domains/create')->assertForbidden();
        $this->get('/reseller/domains')->assertOk()->assertDontSee('data-domain-add', false);
    }

    public function test_reseller_can_follow_its_dns_operation_through_completion(): void
    {
        $login = User::factory()->create(['is_active' => true, 'is_admin' => false]);
        $otherLogin = User::factory()->create(['is_active' => true, 'is_admin' => false]);
        $reseller = Reseller::factory()->create([
            'login_user_id' => $login->id, 'is_active' => true, 'login_enabled' => true, 'privileges' => ['dns_edit'],
        ]);
        $account = HostingAccount::factory()->create(['reseller_id' => $reseller->id, 'status' => 'active']);
        $zone = DnsZone::query()->create([
            'name' => $account->primary_domain, 'revision' => str_repeat('a', 64), 'editable' => true, 'message' => 'Ready',
        ]);
        $params = ['account' => $account, 'zone' => $zone];
        $submission = $this->actingAs($login)->postJson(route('reseller.hosting.dns.store', $params), [
            'action' => 'add', 'revision' => $zone->revision, 'name' => 'www', 'type' => 'A', 'ttl' => 300, 'value' => '192.0.2.12',
        ])->assertAccepted();
        $operation = DB::table('dns_operations')->sole();
        $progress = route('reseller.hosting.dns.export', $params + ['operation' => $operation->id], absolute: false);

        $submission->assertJsonPath('progress_url', $progress);
        $this->getJson($progress)->assertOk()->assertJsonPath('kind', 'dns-operation')->assertJsonPath('status', 'queued');
        DB::table('dns_operations')->where('id', $operation->id)->update(['status' => 'failed', 'message' => 'DNS validation stopped.']);
        $this->getJson($progress)->assertOk()->assertJsonPath('failed', true)->assertJsonPath('message', 'DNS validation stopped.');
        DB::table('dns_operations')->where('id', $operation->id)->update(['status' => 'completed', 'stage' => 'complete']);
        $this->getJson($progress)->assertOk()->assertJsonPath('completed', true);
        DB::table('dns_operations')->where('id', $operation->id)->update(['requested_by' => $otherLogin->id]);
        $this->getJson($progress)->assertNotFound();
    }

    public function test_read_only_reseller_can_export_only_their_assigned_dns_zone(): void
    {
        $login = User::factory()->create(['is_active' => true, 'is_admin' => false]);
        $reseller = Reseller::factory()->create([
            'login_user_id' => $login->id, 'is_active' => true, 'login_enabled' => true, 'privileges' => ['dns_view'],
        ]);
        $owned = HostingAccount::factory()->create(['reseller_id' => $reseller->id, 'status' => 'active']);
        $other = HostingAccount::factory()->create(['status' => 'active']);
        $zone = DnsZone::query()->create(['name' => $owned->primary_domain, 'message' => 'Ready', 'records' => [
            ['name' => 'demo.'.$owned->primary_domain.'.', 'type' => 'TXT', 'ttl' => 300, 'value' => '"export fixture"'],
            ['name' => $owned->primary_domain.'.', 'type' => 'NS', 'ttl' => 300, 'value' => 'ns.example.net.'],
        ]]);
        $foreignZone = DnsZone::query()->create(['name' => $other->primary_domain, 'message' => 'Ready']);
        $params = ['account' => $owned, 'zone' => $zone];

        $csv = $this->actingAs($login)->get(route('reseller.hosting.dns.export', $params + ['format' => 'csv', 'type' => 'TXT']))
            ->assertOk()->assertDownload($zone->name.'.csv')->streamedContent();
        $this->assertStringContainsString('export fixture', $csv);
        $this->assertStringNotContainsString('ns.example.net.', $csv);

        $text = $this->get(route('reseller.hosting.dns.export', $params + ['format' => 'txt', 'type' => 'TXT']))
            ->assertOk()->assertDownload($zone->name.'.txt')->streamedContent();
        $this->assertStringContainsString('ns.example.net.', $text);

        $this->get(route('reseller.hosting.dns.export', ['account' => $owned, 'zone' => $foreignZone, 'format' => 'txt']))
            ->assertNotFound();
    }

    public function test_side_menu_defaults_backup_and_addon_certificate_requests(): void
    {
        $login = User::factory()->create(['is_active' => true, 'is_admin' => false]);
        $reseller = Reseller::factory()->create([
            'login_user_id' => $login->id, 'is_active' => true, 'login_enabled' => true,
            'privileges' => ['create', 'nameservers', 'ssl', 'backup'],
        ]);
        $account = HostingAccount::factory()->create(['reseller_id' => $reseller->id, 'status' => 'active']);
        $domain = HostingDomain::query()->create(['hosting_account_id' => $account->id, 'name' => 'addon.example.net', 'document_root' => '/home/sample/addon', 'php_version' => '8.4', 'kind' => 'addon', 'status' => 'active', 'ssl_status' => 'not_requested', 'ssl_requested' => false]);

        $this->actingAs($login)->get('/reseller')->assertOk()->assertSeeInOrder([
            'Hosting Accounts', 'Accounts', 'Packages', 'Hosting Settings', 'Nameservers',
            'IP Assignment', 'Backups &amp; Restore', 'Operation History', 'Account Settings',
        ], false);
        $this->post(route('reseller.nameservers.save'), ['ns1' => 'ns1.example.net', 'ns2' => 'ns2.example.net'])->assertRedirect();
        $this->assertSame(['ns1.example.net', 'ns2.example.net'], $reseller->fresh()->nameservers);
        $this->post(route('reseller.hosting.ssl.store', $account), ['target' => 'site-'.$domain->id])->assertRedirect();
        $this->assertDatabaseHas('domain_operations', ['hosting_domain_id' => $domain->id, 'action' => 'ssl', 'requested_by' => $login->id]);
        $this->post(route('reseller.hosting.backup.store', $account))->assertRedirect();
        $this->assertDatabaseHas('account_operations', ['hosting_account_id' => $account->id, 'action' => 'backup', 'requested_by' => $login->id]);
    }

    public function test_support_escalation_keeps_internal_messages_out_of_customer_views_and_other_resellers(): void
    {
        $login = User::factory()->create(['is_active' => true, 'is_admin' => false]);
        $customer = User::factory()->create(['is_active' => true, 'is_admin' => false]);
        $reseller = Reseller::factory()->create(['login_user_id' => $login->id, 'is_active' => true, 'login_enabled' => true, 'privileges' => ['support']]);
        $account = HostingAccount::factory()->create(['reseller_id' => $reseller->id, 'login_user_id' => $customer->id, 'status' => 'active']);
        $this->actingAs($customer)->post(route('client.support.store'), [
            'account' => $account->id, 'subject' => 'Customer DNS question', 'body' => 'I need help with DNS.',
        ])->assertRedirect();
        $ticket = DB::table('support_tickets')->sole();

        $this->actingAs($login)->get(route('reseller.support.index'))->assertOk()->assertSee($ticket->subject);
        $this->post(route('reseller.support.update', $ticket->id), ['action' => 'reply', 'body' => 'Public reseller reply'])->assertRedirect();
        $this->post(route('reseller.support.update', $ticket->id), ['action' => 'escalate', 'body' => 'Private escalation context'])->assertRedirect();
        $this->post(route('reseller.support.update', $ticket->id), ['action' => 'escalate', 'body' => 'Duplicate escalation'])->assertRedirect();
        $this->assertDatabaseCount('support_messages', 3);
        $this->get(route('reseller.support.show', $ticket->id))->assertOk()->assertSee('Escalated to Admin');

        $this->actingAs($customer)->get(route('client.support.show', $ticket->id))
            ->assertOk()->assertSee('Public reseller reply')->assertDontSee('Private escalation context');
        $this->get(route('client.support.index'))->assertOk()->assertDontSee('Private escalation context');
        $this->actingAs(User::factory()->administrator()->create())->get(route('admin.support-inbox.show', $ticket->id))
            ->assertOk()->assertSee('Private escalation context');

        $nextLogin = User::factory()->create(['is_active' => true, 'is_admin' => false]);
        $nextReseller = Reseller::factory()->create(['login_user_id' => $nextLogin->id, 'is_active' => true, 'login_enabled' => true, 'privileges' => ['support']]);
        $account->forceFill(['reseller_id' => $nextReseller->id])->save();
        $this->actingAs($login)->get(route('reseller.support.show', $ticket->id))->assertNotFound();
        $this->actingAs($nextLogin)->get(route('reseller.support.show', $ticket->id))->assertOk()->assertDontSee('Private escalation context');
    }
}
