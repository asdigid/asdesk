<?php

namespace Tests\Feature;

use App\Http\Middleware\IsolateWorkspaceSession;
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

    public function test_dns_and_ssl_actions_require_current_ownership_and_delegated_permissions(): void
    {
        $login = User::factory()->create(['is_active' => true, 'is_admin' => false]);
        $reseller = Reseller::factory()->create(['login_user_id' => $login->id, 'is_active' => true, 'login_enabled' => true, 'privileges' => ['dns_view']]);
        $owned = HostingAccount::factory()->create(['reseller_id' => $reseller->id, 'status' => 'active', 'ssl_requested' => false]);
        $other = HostingAccount::factory()->create(['status' => 'active']);
        $zone = DnsZone::query()->create(['name' => $owned->primary_domain, 'revision' => str_repeat('a', 64), 'editable' => true, 'message' => 'Ready']);
        $foreignZone = DnsZone::query()->create(['name' => $other->primary_domain, 'revision' => str_repeat('a', 64), 'editable' => true, 'message' => 'Ready']);
        $record = ['action' => 'add', 'revision' => $zone->revision, 'name' => $owned->primary_domain, 'type' => 'A', 'ttl' => 3600, 'value' => '192.0.2.12'];

        $this->actingAs($login)->get(route('reseller.hosting.show', ['account' => $owned, 'tab' => 'dns']))->assertOk()->assertDontSee('Add DNS record');
        $this->post(route('reseller.hosting.dns.store', ['account' => $owned, 'zone' => $zone]), $record)->assertForbidden();
        $this->post(route('reseller.hosting.ssl.store', $owned), ['target' => 'account-'.$owned->id])->assertForbidden();
        $reseller->forceFill(['privileges' => ['dns_edit', 'ssl']])->save();

        $this->get(route('reseller.hosting.show', ['account' => $owned, 'tab' => 'ssl']))->assertOk()->assertSee('Request SSL');
        $this->post(route('reseller.hosting.dns.store', ['account' => $owned, 'zone' => $foreignZone]), $record)->assertNotFound();
        $this->post(route('reseller.hosting.ssl.store', $other), ['target' => 'account-'.$other->id])->assertNotFound();
        $this->post(route('reseller.hosting.dns.store', ['account' => $owned, 'zone' => $zone]), $record)->assertRedirect();
        $dns = DB::table('dns_operations')->sole();
        $this->assertSame($owned->id, json_decode($dns->payload, true)['reseller_account']);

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
            'Hosting Accounts', 'Create Account', 'Approved Packages', 'Hosting Settings', 'Nameservers',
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
