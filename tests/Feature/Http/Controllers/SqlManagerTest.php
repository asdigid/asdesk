<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\HostingAccount;
use App\Models\SqlDatabase;
use App\Models\SqlOperation;
use App\Models\SqlUser;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class SqlManagerTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function database(HostingAccount $account): SqlDatabase
    {
        return SqlDatabase::query()->create(['name' => $account->username.'_shop', 'hosting_account_id' => $account->id, 'managed' => true, 'present' => true, 'message' => 'Managed']);
    }

    private function sqlUser(HostingAccount $account): SqlUser
    {
        return SqlUser::query()->create(['name' => $account->username.'_user', 'host' => 'localhost', 'hosting_account_id' => $account->id, 'managed' => true, 'present' => true, 'access_verified' => true, 'grants' => [], 'message' => 'Managed']);
    }

    public function test_clients_cannot_read_or_queue_sql_operations(): void
    {
        $this->get('/admin/sql/databases')->assertRedirect('/admin/login');
        $this->actingAs(User::factory()->create(['is_admin' => false, 'is_active' => true]));
        $this->get('/admin/sql/databases')->assertForbidden();
        $this->postJson('/admin/sql/operations', [])->assertForbidden();
        $this->assertDatabaseCount('sql_operations', 0);
    }

    public function test_admin_can_filter_and_sort_databases_and_users(): void
    {
        $this->actingAs(User::factory()->administrator()->create());
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $database = $this->database($account);
        $this->sqlUser($account);
        SqlDatabase::query()->create(['name' => 'asdig_panel', 'managed' => false, 'present' => true, 'message' => 'System']);
        $this->get('/admin/sql/databases?q=shop&sort=bytes_used&direction=desc')->assertOk()->assertSee($database->name)->assertDontSee('asdig_panel');
        $this->get('/admin/sql/databases?tab=users')->assertOk()->assertSee($account->username.'_user')->assertSee('localhost');
        $this->getJson('/admin/sql/databases?sort=password')->assertUnprocessable();
    }

    public function test_create_user_stores_only_native_hash_and_hides_payload(): void
    {
        $this->actingAs(User::factory()->administrator()->create());
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $password = 'Abc123!xyz90';
        $short = substr($password, 0, 11);
        $this->postJson('/admin/sql/operations', ['action' => 'create_user', 'hosting_account_id' => $account->id, 'suffix' => 'shop', 'password' => $short, 'password_confirmation' => $short])->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertDatabaseCount('sql_operations', 0);
        $this->postJson('/admin/sql/operations', ['action' => 'create_user', 'hosting_account_id' => $account->id, 'suffix' => 'shop', 'password' => $password, 'password_confirmation' => $password])->assertAccepted();
        $operation = SqlOperation::query()->sole();
        $this->assertStringNotContainsString($password, json_encode($operation->payload));
        $this->assertSame('*'.strtoupper(sha1(sha1($password, true))), $operation->payload['password_hash']);
        $this->getJson('/admin/sql/operations/'.$operation->id.'/progress')->assertOk()->assertJsonMissingPath('payload')->assertJsonMissingPath('password_hash');
    }

    public function test_foreign_and_observed_resources_are_not_manageable(): void
    {
        $this->actingAs(User::factory()->administrator()->create());
        $owner = HostingAccount::factory()->create(['status' => 'active']);
        $foreign = HostingAccount::factory()->create(['status' => 'active']);
        $database = $this->database($foreign);
        $user = $this->sqlUser($owner);
        $this->postJson('/admin/sql/operations', ['action' => 'grant', 'hosting_account_id' => $owner->id, 'database' => $database->name, 'sql_user' => $user->name, 'role' => 'full'])->assertUnprocessable();
        $database->update(['hosting_account_id' => $owner->id, 'managed' => false]);
        $this->postJson('/admin/sql/operations', ['action' => 'delete_database', 'hosting_account_id' => $owner->id, 'database' => $database->name, 'confirmation' => $database->name])->assertUnprocessable();
        $this->assertDatabaseCount('sql_operations', 0);
    }

    public function test_exact_delete_confirmation_and_one_pending_operation_per_account(): void
    {
        $this->actingAs(User::factory()->administrator()->create());
        $owner = HostingAccount::factory()->create(['status' => 'active']);
        $database = $this->database($owner);
        $data = ['action' => 'delete_database', 'hosting_account_id' => $owner->id, 'database' => $database->name, 'confirmation' => 'wrong'];
        $this->postJson('/admin/sql/operations', $data)->assertUnprocessable();
        $data['confirmation'] = 'DELETE';
        $this->postJson('/admin/sql/operations', $data)->assertAccepted();
        $this->postJson('/admin/sql/operations', $data)->assertUnprocessable();
        $this->assertDatabaseCount('sql_operations', 1);
    }

    public function test_creation_requires_active_account_valid_suffix_and_password_confirmation(): void
    {
        $this->actingAs(User::factory()->administrator()->create());
        $owner = HostingAccount::factory()->create(['status' => 'suspended']);
        $this->postJson('/admin/sql/operations', ['action' => 'create_database', 'hosting_account_id' => $owner->id, 'suffix' => 'shop'])->assertUnprocessable();
        $owner->update(['status' => 'active']);
        $this->postJson('/admin/sql/operations', ['action' => 'create_database', 'hosting_account_id' => $owner->id, 'suffix' => '../mysql'])->assertUnprocessable();
        $this->postJson('/admin/sql/operations', ['action' => 'create_user', 'hosting_account_id' => $owner->id, 'suffix' => 'shop', 'password' => 'short', 'password_confirmation' => 'different'])->assertUnprocessable();
    }
}
