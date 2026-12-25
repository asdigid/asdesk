<?php

namespace Tests\Feature;

use App\Models\HostingAccount;
use App\Models\MailResource;
use App\Models\MailServerState;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\WorkspaceSessionTestCase;

class ClientMailboxPresentationTest extends WorkspaceSessionTestCase
{
    use LazilyRefreshDatabase;

    public function test_local_mailbox_management_enables_client_mailbox_creation(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $client = User::factory()->create([
            'is_admin' => false,
            'is_active' => true,
            'linux_hosting_account_id' => $account->id,
        ]);
        MailServerState::query()->forceCreate([
            'id' => 1,
            'verified' => false,
            'status' => 'local',
            'message' => 'Local mailbox management available',
            'checked_at' => now(),
            'facts' => ['jkt_local_management' => true],
        ]);

        $this->actingInWorkspace($client, 'customer');

        $response = $this->get('/client/email?group=accounts&tab=mailboxes');

        $response->assertOk()
            ->assertSee('Create Mailbox')
            ->assertSee('data-mail-auto-check="true"', escape: false)
            ->assertDontSee('Refresh Mail');
        preg_match('/<button\b(?=[^>]*data-mail-open)([^>]*)>Create Mailbox<\/button>/', $response->getContent(), $matches);
        $this->assertArrayHasKey(1, $matches);
        $this->assertStringNotContainsString('disabled', $matches[1]);
    }

    public function test_client_mailbox_rows_open_pro_style_actions(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $client = User::factory()->create([
            'is_admin' => false,
            'is_active' => true,
            'linux_hosting_account_id' => $account->id,
        ]);
        MailServerState::query()->forceCreate([
            'id' => 1,
            'verified' => true,
            'status' => 'ready',
            'message' => 'Verified',
            'checked_at' => now(),
            'facts' => [],
        ]);
        MailResource::query()->create([
            'kind' => 'mailbox',
            'name' => 'hello@example.test',
            'hosting_account_id' => $account->id,
            'managed' => true,
            'present' => true,
            'status' => 'active',
            'quota_bytes' => 67108864,
            'details' => ['domain' => 'example.test'],
        ]);

        $this->actingInWorkspace($client, 'customer');

        $this->get('/client/email?group=accounts&tab=mailboxes')
            ->assertOk()
            ->assertSee('data-mail-auto-check="false"', escape: false)
            ->assertDontSee('Refresh Mail')
            ->assertSee('<thead><tr><th>Name</th><th>Status</th><th>Quota</th><th>Updated</th></tr></thead>', escape: false)
            ->assertSee('data-mail-editable="1"', escape: false)
            ->assertSee('aria-label="Manage hello@example.test"', escape: false)
            ->assertSee('Hosting account:', escape: false)
            ->assertSee('Grant Mailbox Delegation');
    }

    public function test_client_mailbox_creation_stays_disabled_without_verified_or_local_mail(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $client = User::factory()->create([
            'is_admin' => false,
            'is_active' => true,
            'linux_hosting_account_id' => $account->id,
        ]);
        MailServerState::query()->forceCreate([
            'id' => 1,
            'verified' => false,
            'status' => 'unavailable',
            'message' => 'Unavailable',
            'checked_at' => now(),
            'facts' => [],
        ]);

        $this->actingInWorkspace($client, 'customer');

        $response = $this->get('/client/email?group=accounts&tab=mailboxes');

        preg_match('/<button\b(?=[^>]*data-mail-open)([^>]*)>Create Mailbox<\/button>/', $response->getContent(), $matches);
        $this->assertArrayHasKey(1, $matches);
        $this->assertStringContainsString('disabled', $matches[1]);
    }
}
