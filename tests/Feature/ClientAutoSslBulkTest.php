<?php

namespace Tests\Feature;

use App\Http\Middleware\IsolateWorkspaceSession;
use App\Models\DomainOperation;
use App\Models\HostingAccount;
use App\Models\HostingDomain;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class ClientAutoSslBulkTest extends TestCase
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
        $a = HostingAccount::factory()->create(['login_user_id' => $u->id, 'status' => 'active']);
        $this->actingAs($u);

        return [$u, $a];
    }

    private function site(HostingAccount $a, string $name, string $ssl = 'not_requested'): HostingDomain
    {
        return HostingDomain::create(['hosting_account_id' => $a->id, 'name' => $name, 'kind' => 'subdomain', 'status' => 'active', 'document_root' => '/home/'.$a->username.'/domains/site/public_html', 'php_version' => '8.4', 'ssl_requested' => false, 'ssl_status' => $ssl, 'dns_status' => 'ready', 'stage' => 'active', 'created_by' => $a->login_user_id]);
    }

    public function test_page_offers_bulk_requests_without_losing_row_details(): void
    {
        [$u,$a] = $this->fixture();
        $site = $this->site($a, 'first.example.com');
        $this->getJson('/client/domains?workspace=ssl&tab=autossl')->assertOk()->assertSee('data-client-domain-toolbar')->assertSee('data-client-domain-select-page')->assertSee('data-domain-detail')->assertSee('Select first.example.com');
    }

    public function test_multiple_owned_sites_queue_separate_ssl_operations(): void
    {
        [$u,$a] = $this->fixture();
        $one = $this->site($a, 'one.example.com');
        $two = $this->site($a, 'two.example.com');
        $this->postJson('/client/domains/'.$one->id.'/operations', ['action' => 'ssl', 'ids' => [$one->id, $two->id]])->assertAccepted()->assertJsonCount(2, 'operations');
        $this->assertDatabaseCount('domain_operations', 2);
        $this->assertSame([$u->id], DomainOperation::pluck('requested_by')->unique()->values()->all());
    }

    public function test_issued_or_foreign_site_aborts_entire_bulk_request(): void
    {
        [$u,$a] = $this->fixture();
        $one = $this->site($a, 'one.example.com');
        $issued = $this->site($a, 'issued.example.com', 'issued');
        $this->postJson('/client/domains/'.$one->id.'/operations', ['action' => 'ssl', 'ids' => [$one->id, $issued->id]])->assertUnprocessable();
        $this->assertDatabaseCount('domain_operations', 0);
        $other = HostingAccount::factory()->create(['status' => 'active']);
        $foreign = $this->site($other, 'foreign.example.com');
        $this->postJson('/client/domains/'.$one->id.'/operations', ['action' => 'ssl', 'ids' => [$one->id, $foreign->id]])->assertNotFound();
        $this->assertDatabaseCount('domain_operations', 0);
    }
}
