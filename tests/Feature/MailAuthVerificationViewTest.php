<?php

namespace Tests\Feature;

use App\Http\Middleware\IsolateWorkspaceSession;
use App\Models\HostingAccount;
use App\Models\MailOperation;
use App\Models\MailResource;
use App\Models\MailServerState;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class MailAuthVerificationViewTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_unchecked_report_prompts_verification_without_claiming_success(): void
    {
        $html = view('mail-auth-verification', ['verification' => null])->render();
        $this->assertStringContainsString('No verification report yet', $html);
        $this->assertStringNotContainsString('Authentication verification: Passed', $html);
    }

    public function test_verified_report_shows_public_dns_key_match_and_signing_configuration(): void
    {
        $html = view('mail-auth-verification', ['verification' => [
            'version' => 1, 'verified' => true, 'key_status' => 'pass', 'signing_configured' => true,
            'checked' => 1796500000, 'resolvers' => [
                ['resolver' => '1.1.1.1', 'spf' => 'pass', 'dkim' => 'pass', 'dmarc' => 'pass'],
                ['resolver' => '8.8.8.8', 'spf' => 'pass', 'dkim' => 'pass', 'dmarc' => 'pass'],
            ],
        ]])->render();
        foreach (['Authentication verification: Passed', 'Signing key ownership: Verified', 'Rspamd uses this signing key: Yes', '1.1.1.1', '8.8.8.8', 'DKIM matches actual signing key: Verified', 'Message delivery and alignment are not tested'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
    }

    public function test_lookup_failure_is_distinct_from_review_and_escapes_resolver_data(): void
    {
        $html = view('mail-auth-verification', ['verification' => [
            'version' => 1, 'verified' => false, 'key_status' => 'unavailable', 'signing_configured' => false,
            'resolvers' => [['resolver' => '<script>alert(1)</script>', 'spf' => 'review', 'dkim' => 'unavailable', 'dmarc' => 'unavailable']],
        ]])->render();
        $this->assertStringContainsString('Needs review', $html);
        $this->assertStringContainsString('Review existing mechanisms or includes', $html);
        $this->assertStringContainsString('Lookup unavailable', $html);
        $this->assertStringNotContainsString('<script>', $html);
    }

    public function test_client_authentication_tabs_show_the_verification_report(): void
    {
        $report = [
            'version' => 1, 'verified' => true, 'key_status' => 'pass', 'signing_configured' => true,
            'checked' => 1796500000, 'resolvers' => [
                ['resolver' => '1.1.1.1', 'spf' => 'pass', 'dkim' => 'pass', 'dmarc' => 'pass'],
                ['resolver' => '8.8.8.8', 'spf' => 'pass', 'dkim' => 'pass', 'dmarc' => 'pass'],
            ],
        ];
        $domain = (object) [
            'id' => 5, 'name' => 'customer.example', 'managed' => true, 'status' => 'local',
            'details' => ['public_key' => 'public-only', 'dns' => ['checked' => 1796500000, 'verification' => $report]],
        ];
        foreach (['dkim', 'spf', 'dmarc'] as $tab) {
            $html = view('client-mail-'.$tab, [
                'rows' => collect([$domain]), 'account' => (object) ['id' => 2, 'username' => 'customer'], 'ready' => true,
            ])->render();
            $this->assertStringContainsString('Authentication verification: Passed', $html);
            $this->assertStringContainsString('Verify DNS and signing key', $html);
        }
    }

    public function test_administrator_can_queue_verification_from_the_authentication_page(): void
    {
        $this->withoutVite();
        $this->withoutMiddleware(IsolateWorkspaceSession::class);
        $owner = HostingAccount::factory()->create(['status' => 'active']);
        MailServerState::query()->forceCreate([
            'id' => 1, 'verified' => true, 'status' => 'ready', 'message' => 'Verified', 'checked_at' => now(), 'facts' => [],
        ]);
        $resource = MailResource::query()->create([
            'kind' => 'domain', 'name' => $owner->primary_domain, 'hosting_account_id' => $owner->id,
            'managed' => true, 'present' => true, 'status' => 'local', 'details' => ['revision' => 'reviewed'],
        ]);
        $this->actingAs(User::factory()->administrator()->create())
            ->get('/admin/email?tab=dkim')->assertOk()->assertSee('Verify DNS and signing key')
            ->assertSee('data-mail-verify', escape: false)->assertSee('No verification report yet');
        $this->postJson('/admin/email/operations', ['action' => 'dns_check', 'resource_id' => $resource->id])
            ->assertStatus(202);
        $operation = MailOperation::query()->sole();
        $this->assertSame('dns_check', $operation->action);
        $this->assertSame($owner->primary_domain, $operation->payload['name']);
        $this->assertSame('queued', $operation->status);
    }
}
