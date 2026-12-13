<?php

namespace Tests\Feature;

use App\Http\Middleware\IsolateWorkspaceSession;
use App\Models\DnsOperation;
use App\Models\DnsZone;
use App\Models\HostingAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class ClientDnsEditorTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withoutMiddleware(IsolateWorkspaceSession::class);
    }

    private function fixture(): array
    {
        $u = User::factory()->create(['is_active' => true, 'is_admin' => false]);
        $a = HostingAccount::factory()->create(['login_user_id' => $u->id, 'status' => 'active', 'primary_domain' => 'owned.example.com']);
        $z = DnsZone::create(['name' => 'owned.example.com', 'editable' => true, 'revision' => str_repeat('a', 64), 'message' => 'Approved', 'records' => [['id' => str_repeat('b', 64), 'name' => 'www.owned.example.com.', 'type' => 'A', 'ttl' => 3600, 'value' => '192.0.2.1', 'editable' => true], ['id' => str_repeat('c', 64), 'name' => 'owned.example.com.', 'type' => 'NS', 'ttl' => 3600, 'value' => 'ns.example.com.', 'editable' => false]]]);
        $this->actingAs($u);

        return [$u, $a, $z];
    }

    private function edit(): array
    {
        return ['action' => 'edit', 'revision' => str_repeat('a', 64), 'record_id' => str_repeat('b', 64), 'name' => 'www', 'type' => 'A', 'ttl' => 3600, 'value' => '192.0.2.2'];
    }

    public function test_record_click_editor_is_available_and_old_editor_tab_resolves_to_dns(): void
    {
        $this->fixture();
        $this->getJson('/client/domains?workspace=dns&tab=dns')->assertOk()->assertSee('data-dns-record')->assertSee('Add Record')->assertDontSee('DNS Editor');
        $this->getJson('/client/domains?workspace=dns&tab=editor')->assertOk()->assertSee('data-dns-record');
    }

    public function test_edit_queues_real_actor_revision_and_record_without_mutating_snapshot(): void
    {
        [$u,$a,$z] = $this->fixture();
        $this->postJson('/client/dns-zones/'.$z->id.'/records', $this->edit())->assertAccepted()->assertJsonStructure(['progress_url']);
        $op = DnsOperation::firstOrFail();
        $this->assertSame($u->id, $op->requested_by);
        $this->assertSame('edit', $op->action);
        $this->assertSame(str_repeat('a', 64), $op->payload['revision']);
        $this->assertSame('192.0.2.2', $op->payload['record']['value']);
        $this->assertSame('192.0.2.1', $z->fresh()->records[0]['value']);
        $this->postJson('/client/dns-zones/'.$z->id.'/records', $this->edit())->assertUnprocessable();
    }

    public function test_stale_and_protected_records_and_privileged_actions_are_rejected(): void
    {
        [$u,$a,$z] = $this->fixture();
        $url = '/client/dns-zones/'.$z->id.'/records';
        $this->postJson($url, array_replace($this->edit(), ['revision' => str_repeat('d', 64)]))->assertUnprocessable();
        $this->postJson($url, array_replace($this->edit(), ['record_id' => str_repeat('c', 64)]))->assertUnprocessable();
        $this->postJson($url, array_replace($this->edit(), ['action' => 'text_edit']))->assertUnprocessable();
        $this->postJson($url, array_replace($this->edit(), ['type' => 'NS']))->assertUnprocessable();
        $this->assertDatabaseCount('dns_operations', 0);
    }

    public function test_foreign_and_shared_zones_are_not_writable(): void
    {
        [$u,$a,$z] = $this->fixture();
        $foreign = DnsZone::create(['name' => 'foreign.example.net', 'editable' => true, 'message' => 'Approved', 'revision' => str_repeat('a', 64), 'records' => []]);
        $this->postJson('/client/dns-zones/'.$foreign->id.'/records', $this->edit())->assertNotFound();
        HostingAccount::factory()->create(['primary_domain' => 'other.owned.example.com', 'status' => 'active']);
        $this->postJson('/client/dns-zones/'.$z->id.'/records', $this->edit())->assertForbidden();
        $this->assertDatabaseCount('dns_operations', 0);
    }

    public function test_delete_requires_explicit_confirmation_and_progress_is_private(): void
    {
        [$u,$a,$z] = $this->fixture();
        $url = '/client/dns-zones/'.$z->id.'/records';
        $data = ['action' => 'delete', 'revision' => str_repeat('a', 64), 'record_id' => str_repeat('b', 64)];
        $this->postJson($url, $data)->assertUnprocessable();
        $this->postJson($url, $data + ['confirmation' => 'DELETE'])->assertAccepted();
        $op = DnsOperation::firstOrFail();
        $this->assertNull($op->payload['record']);
        $this->getJson('/client/dns-operations/'.$op->id)->assertOk()->assertDontSee('payload');
        $this->actingAs(User::factory()->create(['is_active' => true, 'is_admin' => false]));
        $this->getJson('/client/dns-operations/'.$op->id)->assertNotFound();
    }

    public function test_add_is_supported_and_inactive_users_cannot_submit(): void
    {
        [$u,$a,$z] = $this->fixture();
        $data = $this->edit();
        $data['action'] = 'add';
        unset($data['record_id']);
        $this->postJson('/client/dns-zones/'.$z->id.'/records', $data)->assertAccepted();
        $this->assertNull(DnsOperation::firstOrFail()->payload['record_id']);
        $u->forceFill(['is_active' => false])->save();
        $inactive = $u->fresh();
        $this->assertFalse((bool) $inactive->is_active);
        $this->actingAs($inactive);
        $this->postJson('/client/dns-zones/'.$z->id.'/records', $data)->assertForbidden();
    }
}
