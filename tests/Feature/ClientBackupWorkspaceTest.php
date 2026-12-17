<?php

namespace Tests\Feature;

use App\Http\Middleware\IsolateWorkspaceSession;
use App\Models\AccountOperation;
use App\Models\HostingAccount;
use App\Models\HostingFeatureSet;
use App\Models\Reseller;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ClientBackupWorkspaceTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withoutMiddleware(IsolateWorkspaceSession::class);
    }

    private function client(): array
    {
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $user = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        $user->forceFill(['linux_hosting_account_id' => $account->id])->save();

        return [$user, $account];
    }

    public function test_backup_allowance_is_intersection_of_account_package_and_reseller(): void
    {
        $reseller = new Reseller(['is_active' => true]);
        $reseller->forceFill(['privileges' => ['backup']]);
        $reseller->setRelation('featureSet', null);
        $account = new HostingAccount;
        $account->forceFill(['reseller_id' => 1, 'package_snapshot' => ['backup_enabled' => true]]);
        $account->setRelation('reseller', $reseller);
        $this->assertTrue($account->clientBackupEnabled());
        $reseller->forceFill(['privileges' => []]);
        $this->assertFalse($account->clientBackupEnabled());
        $reseller->forceFill(['privileges' => ['backup']]);
        $account->package_snapshot = ['backup_enabled' => false];
        $this->assertFalse($account->clientBackupEnabled());
        $account->package_snapshot = ['backup_enabled' => true, 'reseller_backup_enabled' => false];
        $this->assertFalse($account->clientBackupEnabled());
        $feature = new HostingFeatureSet(['capabilities' => ['create']]);
        $reseller->setRelation('featureSet', $feature);
        $account->package_snapshot = ['backup_enabled' => true];
        $this->assertFalse($account->clientBackupEnabled());
    }

    public function test_workspace_and_data_are_scoped_to_own_account(): void
    {
        [$user,$account] = $this->client();
        $other = HostingAccount::factory()->create(['status' => 'active']);
        $this->actingAs($user);
        $this->get('/client/management/backup')->assertOk()->assertSee('Backup Manager')->assertSee('Automatic Backup')->assertSee('Restore Backups')->assertSee('Type RESTORE');
        $this->getJson('/client/management/backup/data?account='.$other->id)->assertNotFound();
        $this->getJson('/client/management/backup/data?account='.$account->id)->assertOk()->assertJsonPath('backup_enabled', true)->assertJsonStructure(['operations', 'automatic' => ['enrolled', 'tiers']]);
    }

    public function test_disabled_backup_is_denied_before_any_operation_is_created(): void
    {
        [$user,$account] = $this->client();
        $account->forceFill(['package_snapshot' => ['backup_enabled' => false]])->save();
        $this->actingAs($user)->postJson('/client/management/backup', ['account' => $account->id, 'operation' => 'create'])->assertUnprocessable();
        $this->assertDatabaseCount('account_operations', 0);
    }

    public function test_another_accounts_review_or_download_is_denied(): void
    {
        [$user,$account] = $this->client();
        $other = HostingAccount::factory()->create(['status' => 'active']);
        $operation = new AccountOperation;
        $operation->forceFill(['hosting_account_id' => $other->id, 'account_username' => $other->username, 'requested_by' => $user->id, 'action' => 'backup', 'status' => 'succeeded', 'stage' => 'complete', 'message' => 'Private', 'payload' => []])->save();
        $this->actingAs($user)->get('/client/management/backups/'.$operation->id.'/download')->assertNotFound();
        $this->postJson('/client/management/restore', ['account' => $account->id, 'operation' => 'review', 'backup_id' => $operation->id])->assertNotFound();
    }

    public function test_reseller_cannot_force_backup_without_capability(): void
    {
        $user = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        $reseller = Reseller::factory()->create();
        $reseller->forceFill(['login_user_id' => $user->id, 'login_enabled' => true, 'privileges' => ['create'], 'hosting_feature_set_id' => null])->save();
        $this->actingAs($user)->postJson('/reseller/accounts', [
            'contact_name' => 'Client', 'contact_email' => 'client@example.test', 'username' => 'testbackup',
            'primary_domain' => 'backup.example.test', 'php_version' => 'default',
            'password' => 'ExampleStrongPass123!', 'password_confirmation' => 'ExampleStrongPass123!',
            'backup_enabled' => true,
        ])->assertForbidden();
        $this->assertDatabaseMissing('hosting_accounts', ['username' => 'testbackup']);
    }

    public function test_reseller_backup_workspace_requires_current_delegation(): void
    {
        $user = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        $reseller = Reseller::factory()->create([
            'login_user_id' => $user->id, 'login_enabled' => true, 'is_active' => true,
            'privileges' => ['backup'], 'hosting_feature_set_id' => null,
        ]);
        $assigned = HostingAccount::factory()->create(['reseller_id' => $reseller->id, 'status' => 'active']);
        $other = HostingAccount::factory()->create(['status' => 'active']);
        $foreign = AccountOperation::query()->forceCreate([
            'hosting_account_id' => $other->id, 'account_username' => $other->username,
            'requested_by' => $user->id, 'action' => 'backup', 'status' => 'succeeded', 'payload' => [],
        ]);

        $this->actingAs($user)->get('/reseller/backups')->assertOk()
            ->assertSee('Restore Backups')->assertSee($assigned->username)->assertDontSee($other->username);
        $this->getJson('/reseller/backups?read=backup&account='.$other->id)->assertNotFound();
        $this->getJson('/reseller/backups?progress='.$foreign->id)->assertNotFound();
        $this->get('/reseller/backups?download='.$foreign->id)->assertNotFound();
        $this->postJson('/reseller/backups', [
            'page' => 'restore', 'operation' => 'review', 'account' => $assigned->id, 'backup_id' => $foreign->id,
        ])->assertNotFound();
        $this->postJson('/reseller/backups', [
            'page' => 'backup', 'operation' => 'create', 'account' => $assigned->id,
        ])->assertAccepted();
        $backup = AccountOperation::query()->where('hosting_account_id', $assigned->id)->sole();
        $this->assertSame(['reseller_backup' => true], $backup->payload['changes']);
        $this->getJson('/reseller/backups?progress='.$backup->id)->assertOk()->assertJsonPath('id', $backup->id);
        $backup->forceFill(['status' => 'succeeded'])->save();
        $review = $this->postJson('/reseller/backups', [
            'page' => 'restore', 'operation' => 'review', 'account' => $assigned->id, 'backup_id' => $backup->id,
        ])->assertAccepted();
        $reviewOperation = AccountOperation::findOrFail($review->json('operation_id'));
        $this->assertSame('restore_review', $reviewOperation->action);
        $this->assertSame($backup->id, $reviewOperation->payload['changes']['backup_id']);

        $reseller->forceFill(['privileges' => []])->save();
        $this->getJson('/reseller/backups?progress='.$backup->id)->assertForbidden();
        $this->postJson('/reseller/backups', [
            'page' => 'restore', 'operation' => 'review', 'account' => $assigned->id, 'backup_id' => $backup->id,
        ])->assertForbidden();
    }

    public function test_reseller_can_queue_deletion_only_for_assigned_backup_copies(): void
    {
        $user = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        $reseller = Reseller::factory()->create([
            'login_user_id' => $user->id, 'login_enabled' => true, 'is_active' => true,
            'privileges' => ['backup'], 'hosting_feature_set_id' => null,
        ]);
        $assigned = HostingAccount::factory()->create(['reseller_id' => $reseller->id, 'status' => 'active']);
        $other = HostingAccount::factory()->create(['status' => 'active']);
        $archives = [];
        foreach ([$assigned, $other] as $account) {
            $archives[] = AccountOperation::query()->forceCreate([
                'hosting_account_id' => $account->id, 'account_username' => $account->username,
                'requested_by' => $user->id, 'action' => 'backup', 'status' => 'succeeded', 'payload' => [],
            ])->id;
        }
        $input = ['page' => 'backup', 'operation' => 'delete', 'account' => $assigned->id, 'scope' => 'both', 'confirmation' => 'DELETE'];
        $this->actingAs($user)->postJson('/reseller/backups', $input + ['backup_id' => $archives[1]])->assertNotFound();
        $this->assertDatabaseCount('server_settings_operations', 0);
        $result = $this->postJson('/reseller/backups', $input + ['backup_id' => $archives[0]])->assertAccepted();
        $id = $result->json('operation_id');
        $row = DB::table('server_settings_operations')->where('id', $id)->first();
        $this->assertSame('backup_delete', $row->action);
        $this->assertSame($assigned->id, json_decode($row->payload, true)['reseller_backup_account']);
        $this->getJson('/reseller/backups?deletion_progress='.$id)->assertOk()->assertJsonPath('status', 'queued');
        $assigned->forceFill(['reseller_id' => null])->save();
        $this->getJson('/reseller/backups?deletion_progress='.$id)->assertNotFound();
    }

    public function test_backup_types_follow_schedule_membership_and_removed_backups_are_not_downloadable(): void
    {
        [$user,$account] = $this->client();
        $operation = new AccountOperation;
        $operation->forceFill(['hosting_account_id' => $account->id, 'account_username' => $account->username, 'requested_by' => $user->id, 'action' => 'backup', 'status' => 'succeeded', 'stage' => 'complete', 'payload' => ['backup_deletion' => ['local_deleted' => true]]])->save();
        DB::table('asdig_scheduled_backup_copies')->insert(['account_operation_id' => $operation->id, 'frequency' => 'daily']);
        $this->actingAs($user)->getJson('/client/management/backup/data?account='.$account->id)->assertOk()->assertJsonPath('operations.0.backup_types.0', 'daily')->assertJsonPath('operations.0.downloadable', false);
    }
}
