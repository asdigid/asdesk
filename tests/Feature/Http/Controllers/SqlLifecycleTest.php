<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\HostingAccount;
use App\Models\SqlDatabase;
use App\Models\SqlOperation;
use App\Models\SqlUser;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class SqlLifecycleTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actingAs(User::factory()->administrator()->create());
    }

    private function owner(): HostingAccount
    {
        return HostingAccount::factory()->create(['status' => 'active', 'username' => 'xkar']);
    }

    private function database(HostingAccount $owner, string $suffix = 'store'): SqlDatabase
    {
        return SqlDatabase::query()->create(['name' => $owner->username.'_'.$suffix, 'hosting_account_id' => $owner->id, 'managed' => true, 'present' => true, 'access_users' => [], 'message' => 'Managed']);
    }

    private function user(HostingAccount $owner, array $grants): SqlUser
    {
        return SqlUser::query()->create(['name' => $owner->username.'_login', 'host' => 'localhost', 'hosting_account_id' => $owner->id, 'managed' => true, 'present' => true, 'access_verified' => true, 'grants' => $grants, 'message' => 'Managed']);
    }

    private function connect(SqlDatabase $database, SqlUser $user): void
    {
        $database->update(['access_users' => [['name' => $user->name, 'host' => 'localhost', 'owner' => $user->hosting_account_id, 'role' => 'full', 'managed' => true]], 'access_count' => 1]);
    }

    public function test_create_form_defaults_to_matching_user_and_has_database_only_choice(): void
    {
        $this->get('/admin/sql/databases')->assertOk()->assertSee('name="creation_mode"', false)->assertSee('value="with_user" selected', false)->assertSee('Database only');
    }

    public function test_combined_create_queues_scoped_user_and_hash_without_plaintext(): void
    {
        $owner = $this->owner();
        $password = 'Fixture-SQL-Password-2026';
        $this->postJson('/admin/sql/operations', ['action' => 'create_database', 'creation_mode' => 'with_user', 'hosting_account_id' => $owner->id, 'suffix' => 'store', 'password' => $password, 'password_confirmation' => $password])->assertAccepted();
        $operation = SqlOperation::query()->sole();
        $this->assertSame('create_database_user', $operation->action);
        $this->assertSame('full', $operation->payload['role']);
        $this->assertSame('*'.strtoupper(sha1(sha1($password, true))), $operation->payload['password_hash']);
        $this->assertStringNotContainsString($password, json_encode($operation->payload));
        $this->getJson('/admin/sql/operations/'.$operation->id.'/progress')->assertOk()->assertJsonMissingPath('payload')->assertJsonMissingPath('password_hash');
    }

    public function test_combined_create_requires_password_and_confirmation(): void
    {
        $owner = $this->owner();
        $input = ['action' => 'create_database', 'creation_mode' => 'with_user', 'hosting_account_id' => $owner->id, 'suffix' => 'store'];
        $this->postJson('/admin/sql/operations', $input)->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->postJson('/admin/sql/operations', array_merge($input, ['password' => 'Fixture-Strong-SQL-Password', 'password_confirmation' => 'different']))->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertDatabaseCount('sql_operations', 0);
    }

    public function test_database_only_does_not_queue_user_or_password(): void
    {
        $owner = $this->owner();
        $this->postJson('/admin/sql/operations', ['action' => 'create_database', 'creation_mode' => 'database_only', 'hosting_account_id' => $owner->id, 'suffix' => 'store'])->assertAccepted();
        $operation = SqlOperation::query()->sole();
        $this->assertSame('create_database', $operation->action);
        $this->assertNull($operation->payload['password_hash']);
        $this->assertNull($operation->payload['user']);
    }

    public function test_matching_username_collision_is_rejected_without_password_change(): void
    {
        $owner = $this->owner();
        SqlUser::query()->create(['name' => 'xkar_store', 'host' => 'localhost', 'managed' => false, 'present' => true, 'message' => 'Read-only']);
        $password = 'Fixture-Strong-SQL-Password';
        $input = ['action' => 'create_database', 'creation_mode' => 'with_user', 'hosting_account_id' => $owner->id, 'suffix' => 'store', 'password' => $password, 'password_confirmation' => $password];
        $this->postJson('/admin/sql/operations', $input)->assertUnprocessable()->assertJsonValidationErrors('suffix');
        $this->assertDatabaseCount('sql_operations', 0);
        $input['creation_mode'] = 'database_only';
        unset($input['password'],$input['password_confirmation']);
        $this->postJson('/admin/sql/operations', $input)->assertAccepted();
    }

    public function test_database_delete_queues_auto_revoke_and_preserves_users_in_metadata(): void
    {
        $owner = $this->owner();
        $database = $this->database($owner);
        $user = $this->user($owner, [$database->name => 'full', 'xkar_keep' => 'read_only']);
        $this->connect($database, $user);
        $this->postJson('/admin/sql/operations', ['action' => 'delete_database', 'hosting_account_id' => $owner->id, 'database' => $database->name, 'confirmation' => 'DELETE'])->assertAccepted();
        $this->assertSame('delete_database', SqlOperation::query()->sole()->action);
        $this->assertTrue($user->fresh()->present);
        $this->assertSame('read_only', $user->fresh()->grants['xkar_keep']);
    }

    public function test_unverified_database_access_still_requires_review(): void
    {
        $owner = $this->owner();
        $database = $this->database($owner);
        $user = $this->user($owner, [$database->name => 'full']);
        $this->connect($database, $user);
        $user->update(['access_verified' => false]);
        $this->postJson('/admin/sql/operations', ['action' => 'delete_database', 'hosting_account_id' => $owner->id, 'database' => $database->name, 'confirmation' => 'DELETE'])->assertUnprocessable()->assertJsonValidationErrors('database');
        $this->assertDatabaseCount('sql_operations', 0);
    }

    public function test_bulk_database_delete_accepts_assigned_users_after_sealed_review(): void
    {
        $owner = $this->owner();
        $a = $this->database($owner, 'one');
        $b = $this->database($owner, 'two');
        $user = $this->user($owner, [$a->name => 'full', $b->name => 'full']);
        $this->connect($a, $user);
        $this->connect($b, $user);
        $token = $this->postJson('/admin/sql/bulk/preview', ['kind' => 'databases', 'action' => 'delete_database', 'ids' => [$a->id, $b->id]])->assertOk()->json('token');
        $this->postJson('/admin/sql/bulk', ['token' => $token, 'confirmation' => 'DELETE'])->assertAccepted()->assertJsonCount(2, 'operations');
        $this->assertDatabaseCount('sql_operations', 2);
    }

    public function test_creation_and_deletion_have_distinct_progress_stages(): void
    {
        $owner = $this->owner();
        foreach (['create_database_user' => ['database', 'user', 'grant'], 'delete_database' => ['backup', 'revoke', 'apply']] as $action => $stages) {
            $operation = SqlOperation::query()->create(['hosting_account_id' => $owner->id, 'requested_by' => auth()->id(), 'action' => $action, 'status' => 'queued', 'stage' => 'queued', 'message' => 'Queued', 'payload' => []]);
            $response = $this->get('/admin/sql/operations/'.$operation->id)->assertOk();
            foreach ($stages as $stage) {
                $response->assertSee('data-sql-op-step="'.$stage.'"', false);
            }
        }
    }
}
