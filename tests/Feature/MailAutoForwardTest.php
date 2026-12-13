<?php

namespace Tests\Feature;

use App\Models\HostingAccount;
use App\Models\MailOperation;
use App\Models\MailResource;
use App\Models\MailServerState;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\WorkspaceSessionTestCase;

class MailAutoForwardTest extends WorkspaceSessionTestCase
{
    use LazilyRefreshDatabase;

    private function mailbox(): MailResource
    {
        $this->withoutVite();
        $this->actingInWorkspace(User::factory()->administrator()->create());

        MailServerState::query()->forceCreate([
            'id' => 1, 'verified' => true, 'status' => 'ready',
            'message' => 'Verified', 'checked_at' => now(), 'facts' => [],
        ]);
        $owner = HostingAccount::factory()->create(['status' => 'active']);

        return MailResource::query()->create([
            'kind' => 'mailbox', 'name' => 'mailbox@example.test', 'hosting_account_id' => $owner->id,
            'managed' => true, 'present' => true, 'status' => 'active',
            'details' => ['revision' => 'reviewed', 'auto_forward' => 'previous@example.test'],
        ]);
    }

    public function test_administrator_can_view_and_queue_forwarding_for_an_existing_mailbox(): void
    {
        $mailbox = $this->mailbox();

        $this->get('/admin/email?tab=auto_forward')->assertOk()
            ->assertSee('previous@example.test')->assertSee('Keep a copy in the original mailbox')
            ->assertSee('data-mail-auto-forward-row', escape: false);
        $this->postJson('/admin/email/operations', [
            'action' => 'mailbox_auto_forward', 'resource_id' => $mailbox->id,
            'forward_enabled' => '1', 'destination' => 'destination@example.test',
        ])->assertAccepted();

        $operation = MailOperation::query()->sole();
        $this->assertSame($mailbox->hosting_account_id, $operation->hosting_account_id);
        $this->assertSame([
            'name' => $mailbox->name, 'revision' => 'reviewed',
            'enabled' => true, 'destinations' => ['destination@example.test'], 'keep_copy' => true,
        ], $operation->payload);
    }

    public function test_administrator_can_queue_multiple_destinations_without_a_local_copy(): void
    {
        $mailbox = $this->mailbox();

        $this->postJson('/admin/email/operations', [
            'action' => 'mailbox_auto_forward', 'resource_id' => $mailbox->id,
            'forward_enabled' => '1',
            'forward_destinations' => "first@example.test, Second@example.test\nthird@example.test",
            'forward_keep_copy' => '0',
        ])->assertAccepted();

        $payload = MailOperation::query()->sole()->payload;
        $this->assertFalse($payload['keep_copy']);
        $this->assertSame(['first@example.test', 'second@example.test', 'third@example.test'], $payload['destinations']);
    }

    public function test_client_can_view_and_queue_forwarding_only_for_owned_mailboxes(): void
    {
        $mailbox = $this->mailbox();
        $client = User::factory()->create(['is_admin' => false, 'is_active' => true, 'linux_hosting_account_id' => $mailbox->hosting_account_id]);
        $other = $mailbox->replicate();
        $other->fill([
            'hosting_account_id' => HostingAccount::factory()->create(['status' => 'active'])->id,
            'name' => 'other-mailbox@example.test',
        ])->save();
        $this->actingInWorkspace($client, 'customer');

        $this->get('/client/email?group=accounts&tab=auto_forward')
            ->assertOk()
            ->assertSee('Edit forwarding')
            ->assertSee('previous@example.test')
            ->assertDontSee($other->name);

        $request = [
            'action' => 'mailbox_auto_forward',
            'hosting_account_id' => $mailbox->hosting_account_id,
            'forward_enabled' => '1',
            'forward_destinations' => 'First@example.test, Second@example.test',
            'forward_keep_copy' => '0',
        ];

        $this->postJson('/client/email/operations', $request + ['resource_id' => $other->id])->assertNotFound();
        $this->assertDatabaseEmpty('mail_operations');
        $this->postJson('/client/email/operations', $request + ['resource_id' => $mailbox->id])->assertAccepted();

        $operation = MailOperation::query()->sole();
        $this->assertSame($mailbox->hosting_account_id, $operation->hosting_account_id);
        $this->assertSame([
            'name' => $mailbox->name, 'revision' => 'reviewed', 'enabled' => true,
            'destinations' => ['first@example.test', 'second@example.test'], 'keep_copy' => false,
        ], $operation->payload);
    }

    public function test_client_can_queue_an_in_place_alias_destination_change_only_for_an_owned_alias(): void
    {
        $mailbox = $this->mailbox();
        $alias = MailResource::query()->create([
            'kind' => 'alias', 'name' => 'abuse@example.test', 'hosting_account_id' => $mailbox->hosting_account_id,
            'managed' => true, 'present' => true, 'status' => 'active',
            'details' => ['revision' => 'reviewed-alias', 'destination' => $mailbox->name],
        ]);
        $other = $alias->replicate();
        $other->fill([
            'name' => 'external@example.test',
            'hosting_account_id' => HostingAccount::factory()->create(['status' => 'active'])->id,
        ])->save();
        $this->get('/admin/email?tab=aliases')->assertOk()->assertSee('Change destination');
        $this->actingInWorkspace(User::factory()->create([
            'is_admin' => false, 'is_active' => true, 'linux_hosting_account_id' => $mailbox->hosting_account_id,
        ]), 'customer');

        $this->get('/client/email?group=accounts&tab=aliases')->assertOk()->assertSee('Change destination');
        $request = [
            'action' => 'alias_update', 'hosting_account_id' => $mailbox->hosting_account_id, 'destination' => 'support@example.test',
        ];
        $this->postJson('/client/email/operations', $request + ['resource_id' => $other->id])->assertNotFound();
        $this->postJson('/client/email/operations', $request + ['resource_id' => $mailbox->id])->assertUnprocessable();
        $this->postJson('/client/email/operations', $request + ['resource_id' => $alias->id])->assertAccepted();
        $this->assertSame($mailbox->name, $alias->fresh()->details['destination']);
        $this->assertSame([
            'name' => $alias->name, 'revision' => 'reviewed-alias', 'destination' => 'support@example.test',
        ], MailOperation::query()->sole()->payload);
    }

    public function test_a_mailbox_cannot_forward_to_itself(): void
    {
        $mailbox = $this->mailbox();

        $this->postJson('/admin/email/operations', [
            'action' => 'mailbox_auto_forward', 'resource_id' => $mailbox->id,
            'forward_enabled' => '1', 'forward_destinations' => ['other@example.test', $mailbox->name],
        ])->assertUnprocessable()->assertJsonValidationErrors('forward_destinations');

        $this->assertDatabaseEmpty('mail_operations');
    }

    public function test_forwarding_uses_the_reported_dovecot_limit(): void
    {
        $mailbox = $this->mailbox();
        $request = [
            'action' => 'mailbox_auto_forward', 'resource_id' => $mailbox->id, 'forward_enabled' => '1',
            'forward_destinations' => implode("\n", array_map(fn (int $number): string => "forward{$number}@example.test", range(1, 5))),
        ];

        $this->postJson('/admin/email/operations', $request)
            ->assertUnprocessable()->assertJsonValidationErrors('forward_destinations');

        MailServerState::query()->sole()->update([
            'facts' => ['configuration' => ['dovecot' => ['sieve_max_redirects' => '5']]],
        ]);
        $this->get('/admin/email?tab=auto_forward')->assertOk()->assertSee('Enter up to 5 addresses');
        $this->postJson('/admin/email/operations', $request)->assertAccepted();
        $this->assertCount(5, MailOperation::query()->sole()->payload['destinations']);
    }

    public function test_configuration_shows_the_limit_before_the_server_check(): void
    {
        $this->mailbox();

        $this->get('/admin/email?tab=configuration')->assertOk()
            ->assertSee('name="forward_recipient_limit"', escape: false)
            ->assertSee('<fieldset disabled', escape: false)
            ->assertSee('to unlock editing');
    }

    public function test_configuration_queues_a_limit_that_preserves_existing_rules(): void
    {
        $mailbox = $this->mailbox();
        $mailbox->update(['details' => ['auto_forward' => ['one@example.test', 'two@example.test']]]);
        $revision = str_repeat('a', 64);
        MailServerState::query()->sole()->update(['facts' => ['configuration_revision' => $revision]]);

        $this->get('/admin/email?tab=configuration')->assertOk()->assertSee('Maximum Auto Forward recipients per mailbox');
        $request = [
            'action' => 'configuration_update', 'configuration_revision' => $revision, 'confirmation' => 'APPLY',
            'message_size_mb' => 25, 'imap_connection_limit' => 10,
        ];
        $this->postJson('/admin/email/operations', $request + ['forward_recipient_limit' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('forward_recipient_limit');
        $this->postJson('/admin/email/operations', $request + ['forward_recipient_limit' => 8])->assertAccepted();
        $this->assertSame(8, MailOperation::query()->sole()->payload['forward_recipient_limit']);
    }

    public function test_forwarding_can_be_disabled_for_a_suspended_mailbox(): void
    {
        $mailbox = $this->mailbox();
        $mailbox->update(['status' => 'suspended']);

        $this->postJson('/admin/email/operations', [
            'action' => 'mailbox_auto_forward', 'resource_id' => $mailbox->id,
            'forward_enabled' => '0',
        ])->assertAccepted();

        $this->assertFalse(MailOperation::query()->sole()->payload['enabled']);
    }
}
