<?php

namespace Tests\Feature;

use App\Models\DnsZone;
use App\Models\HostingAccount;
use App\Models\HostingDomain;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\WorkspaceSessionTestCase;

class ClientDnsWorkspaceTest extends WorkspaceSessionTestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function client(string $domain = 'owned.example.com'): array
    {
        $user = User::factory()->create(['is_active' => true, 'is_admin' => false]);
        $account = HostingAccount::factory()->create(['status' => 'active', 'login_user_id' => $user->id, 'primary_domain' => $domain]);
        $this->actingInWorkspace($user, 'customer');

        return [$user, $account];
    }

    private function zone(string $name, array $records): DnsZone
    {
        return DnsZone::query()->create(['name' => $name, 'records' => $records, 'editable' => true, 'message' => 'Verified', 'checked_at' => now()]);
    }

    public function test_only_exact_owned_zones_and_public_record_fields_are_shown(): void
    {
        $this->client();
        $own = $this->zone('owned.example.com', [['name' => 'www', 'type' => 'A', 'ttl' => 3600, 'value' => '192.0.2.1', 'private_note' => 'PRIVATE-INTERNAL']]);
        $this->zone('example.com', [['name' => 'private', 'type' => 'TXT', 'ttl' => 60, 'value' => 'PARENT-SECRET']]);
        $foreign = $this->zone('foreign.example.net', [['name' => 'private', 'type' => 'TXT', 'ttl' => 60, 'value' => 'FOREIGN-SECRET']]);

        $response = $this->getJson('/client/domains?workspace=dns&tab=dns');

        $response->assertOk()->assertSee('192.0.2.1')->assertDontSee('PRIVATE-INTERNAL')->assertDontSee('PARENT-SECRET')->assertDontSee('FOREIGN-SECRET');
        $this->getJson('/client/domains?workspace=dns&tab=dns&zone='.$foreign->id)->assertNotFound();
        $this->get('/client/domains?workspace=dns&tab=dns&download=csv&zone='.$foreign->id)->assertNotFound();
        $this->getJson('/client/domains?workspace=dns&tab=dns&zone='.$own->id)->assertOk();
    }

    public function test_filters_pagination_and_csv_export_include_all_matching_pages(): void
    {
        $this->client();
        $records = [];
        for ($index = 0; $index < 12; $index++) {
            $records[] = ['name' => 'mail'.$index, 'type' => 'TXT', 'ttl' => 60, 'value' => $index === 0 ? '=DANGEROUS()' : 'matching-value'];
        }
        $records[] = ['name' => 'www', 'type' => 'A', 'ttl' => 3600, 'value' => '192.0.2.90'];
        $zone = $this->zone('owned.example.com', $records);
        $query = '/client/domains?workspace=dns&tab=dns&record_type=TXT&per_page=10&zone='.$zone->id;

        $this->getJson($query)->assertOk()->assertSee('mail0')->assertDontSee('192.0.2.90');
        $this->getJson($query.'&page=2')->assertOk()->assertSee('mail11');
        $export = $this->get($query.'&download=csv');
        $export->assertOk();
        $csv = $export->streamedContent();
        $this->assertStringContainsString("'=DANGEROUS()", $csv);
        $this->assertStringContainsString('mail11', $csv);
        $this->assertStringNotContainsString('192.0.2.90', $csv);
        $this->getJson($query.'&q=www')->assertOk()->assertSee('No DNS records match');
    }

    public function test_dns_zones_tab_can_queue_creation_only_for_an_owned_domain(): void
    {
        [$user, $account] = $this->client();
        $zones = '/client/domains?workspace=dns&tab=zones';
        $this->get($zones)->assertOk()->assertSee('DNS Zones')->assertDontSee('class="client-domain-tabs"', false)->assertSee('Add DNS Zone');
        $this->post('/client/dns-zones', ['name' => 'foreign.example.net'])->assertNotFound();
        $this->assertDatabaseCount('dns_operations', 0);

        $this->post('/client/dns-zones', ['name' => $account->primary_domain])->assertRedirect();
        $this->assertDatabaseHas('dns_operations', [
            'zone_name' => $account->primary_domain, 'action' => 'create_zone', 'status' => 'queued', 'requested_by' => $user->id,
        ]);
        $this->get($zones)->assertOk()->assertSee('Creating')->assertDontSee('Add DNS Zone');
        $this->postJson('/client/dns-zones', ['name' => $account->primary_domain])->assertUnprocessable();
        $this->assertDatabaseCount('dns_operations', 1);
    }

    public function test_an_owned_alias_zone_appears_while_dns_is_pending(): void
    {
        [$user, $account] = $this->client();
        $zone = $this->zone('alias.example.net', [['name' => '@', 'type' => 'A', 'ttl' => 300, 'value' => '192.0.2.5']]);
        HostingDomain::query()->create([
            'hosting_account_id' => $account->id, 'created_by' => $user->id,
            'name' => $zone->name, 'kind' => 'alias', 'status' => 'dns_pending', 'parent_domain' => $account->primary_domain,
            'document_root' => '/home/'.$account->username.'/public_html', 'php_version' => $account->php_version,
        ]);
        $url = '/client/domains?workspace=dns&tab=dns';

        $this->getJson($url)->assertOk()->assertSee($zone->name);
        $this->getJson($url.'&zone='.$zone->id)->assertOk()->assertSee('192.0.2.5')->assertSee('Back to DNS Zones');
        $response = $this->getJson('/client/domains?workspace=dns&tab=zones&availability=available&q=Alias');
        $response->assertOk()->assertSee('data-client-dns-zone-row', false)->assertSee('Manage Records')->assertDontSee($account->primary_domain);
        $this->assertStringContainsString('Showing 1–1 of 1 zones', $response->json('html'));
        $this->getJson('/client/domains?workspace=dns&tab=zones&availability=missing&q=Alias')
            ->assertOk()->assertSee('No DNS zones match these filters.');
        $this->client('other.example.org');
        $this->getJson($url.'&zone='.$zone->id)->assertNotFound();
    }

    public function test_addon_zone_is_allowed_but_unrelated_account_filters_are_blocked(): void
    {
        [$user, $account] = $this->client();
        HostingDomain::query()->create(['hosting_account_id' => $account->id, 'created_by' => $user->id, 'name' => 'addon.example.net', 'kind' => 'addon', 'status' => 'active', 'document_root' => '/home/'.$account->username.'/domains/addon.example.net/public_html', 'php_version' => $account->php_version]);
        $zone = $this->zone('addon.example.net', [['name' => '@', 'type' => 'A', 'ttl' => 60, 'value' => '192.0.2.2']]);
        $other = HostingAccount::factory()->create(['status' => 'active']);

        $this->getJson('/client/domains?workspace=dns&tab=dns&zone='.$zone->id)->assertOk()->assertSee('192.0.2.2');
        $this->getJson('/client/domains?workspace=dns&tab=dns&account='.$other->id)->assertNotFound();
        $this->getJson('/client/domains?workspace=dns&tab=dns&record_type=INVALID')->assertUnprocessable()->assertJsonValidationErrors('record_type');
    }

    public function test_missing_zones_have_clear_empty_state_and_do_not_create_operations(): void
    {
        $this->client();

        $this->getJson('/client/domains?workspace=dns&tab=dns')->assertOk()->assertSee('No DNS zone is available');
        $this->assertDatabaseCount('dns_operations', 0);
    }

    public function test_guests_and_administrators_cannot_use_client_dns(): void
    {
        $this->getJson('/client/domains?workspace=dns&tab=dns')->assertUnauthorized();
        $this->actingInWorkspace(User::factory()->administrator()->create())->getJson('/client/domains?workspace=dns&tab=dns')->assertUnauthorized();
    }
}
