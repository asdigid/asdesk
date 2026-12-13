<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\HostingAccount;
use App\Models\SqlDatabase;
use App\Models\SqlOperation;
use App\Models\SqlUser;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class SqlRefinementTest extends TestCase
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
        return HostingAccount::factory()->create(['status' => 'active']);
    }

    private function db(HostingAccount $owner, string $suffix = 'shop', array $access = []): SqlDatabase
    {
        return SqlDatabase::query()->create(['name' => $owner->username.'_'.$suffix, 'hosting_account_id' => $owner->id, 'managed' => true, 'present' => true, 'message' => 'Managed', 'access_users' => $access, 'access_count' => count($access)]);
    }

    private function sqlUser(HostingAccount $owner, string $suffix = 'user', array $grants = []): SqlUser
    {
        return SqlUser::query()->create(['name' => $owner->username.'_'.$suffix, 'host' => 'localhost', 'hosting_account_id' => $owner->id, 'managed' => true, 'present' => true, 'access_verified' => true, 'connections' => 2, 'grants' => $grants, 'message' => 'Managed']);
    }

    public function test_database_rows_show_verified_sql_users_and_access(): void
    {
        $owner = $this->owner();
        $database = $this->db($owner);
        $user = $this->sqlUser($owner, 'user', [$database->name => 'full']);
        $database->update(['access_users' => [['name' => $user->name, 'host' => 'localhost', 'role' => 'full', 'owner' => $owner->id, 'managed' => true]], 'access_count' => 1]);
        $this->get('/admin/sql/databases')->assertOk()->assertSee('SQL Users / Access')->assertSee($user->name)->assertSee('Full database access')->assertSee('data-sql-user-access', false);
    }

    public function test_owner_access_and_availability_headers_are_sortable(): void
    {
        $owner = $this->owner();
        $this->db($owner);
        $this->sqlUser($owner);
        foreach (['owner', 'access', 'availability'] as $sort) {
            $this->get('/admin/sql/databases?sort='.$sort.'&direction=desc')->assertOk()->assertSee('aria-sort="descending"', false);
        }
        $this->get('/admin/sql/databases?tab=users&sort=connections')->assertOk()->assertSee('Connections');
    }

    public function test_csv_respects_filters_and_excludes_credentials(): void
    {
        $owner = $this->owner();
        $database = $this->db($owner);
        SqlDatabase::query()->create(['name' => 'unrelated', 'managed' => false, 'present' => true, 'message' => 'Observed']);
        $response = $this->get('/admin/sql/export?q=shop');
        $response->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringContainsString($database->name, $csv);
        $this->assertStringNotContainsString('unrelated', $csv);
        $this->assertStringNotContainsString('password_hash', $csv);
        SqlDatabase::query()->create(['name' => '=SUM(1+1)', 'managed' => false, 'present' => true, 'message' => 'Observed']);
        $this->assertStringContainsString("'=SUM", $this->get('/admin/sql/export')->streamedContent());
    }

    public function test_revoke_and_change_access_reject_unconnected_database_before_queueing(): void
    {
        $owner = $this->owner();
        $database = $this->db($owner);
        $user = $this->sqlUser($owner);
        foreach (['revoke', 'change_access'] as $action) {
            $this->postJson('/admin/sql/operations', ['action' => $action, 'hosting_account_id' => $owner->id, 'sql_user' => $user->name, 'database' => $database->name, 'role' => 'read_only'])->assertUnprocessable()->assertJsonValidationErrors('database');
        }
        $this->assertDatabaseCount('sql_operations', 0);
    }

    public function test_delete_user_with_grants_requires_delete_word_and_queues_auto_revoke(): void
    {
        $owner = $this->owner();
        $database = $this->db($owner);
        $user = $this->sqlUser($owner, 'user', [$database->name => 'full']);
        $input = ['action' => 'delete_user', 'hosting_account_id' => $owner->id, 'sql_user' => $user->name, 'confirmation' => $user->name];
        $this->postJson('/admin/sql/operations', $input)->assertUnprocessable();
        $input['confirmation'] = 'DELETE';
        $this->postJson('/admin/sql/operations', $input)->assertAccepted();
        $this->assertSame('DELETE', SqlOperation::query()->sole()->payload['confirmation']);
    }

    public function test_database_delete_is_blocked_before_queue_when_assigned_users_remain(): void
    {
        $owner = $this->owner();
        $database = $this->db($owner, 'shop', [['name' => 'assigned', 'host' => 'localhost', 'role' => 'full', 'managed' => true]]);
        $this->postJson('/admin/sql/operations', ['action' => 'delete_database', 'hosting_account_id' => $owner->id, 'database' => $database->name, 'confirmation' => 'DELETE'])->assertUnprocessable()->assertJsonValidationErrors('database');
    }

    public function test_bulk_delete_queues_two_users_of_same_owner_after_sealed_review(): void
    {
        $owner = $this->owner();
        $a = $this->sqlUser($owner, 'one');
        $b = $this->sqlUser($owner, 'two');
        $review = $this->postJson('/admin/sql/bulk/preview', ['kind' => 'users', 'action' => 'delete_user', 'ids' => [$a->id, $b->id]])->assertOk();
        $token = $review->json('token');
        $this->postJson('/admin/sql/bulk', ['token' => $token, 'confirmation' => 'wrong'])->assertUnprocessable();
        $response = $this->postJson('/admin/sql/bulk', ['token' => $token, 'confirmation' => 'DELETE'])->assertAccepted();
        $this->assertCount(2, $response->json('operations'));
        $this->assertDatabaseCount('sql_operations', 2);
    }

    public function test_bulk_review_is_actor_bound_and_detects_grant_changes(): void
    {
        $owner = $this->owner();
        $user = $this->sqlUser($owner);
        $input = ['kind' => 'users', 'action' => 'revoke_all', 'ids' => [$user->id]];
        $token = $this->postJson('/admin/sql/bulk/preview', $input)->assertOk()->json('token');
        $user->update(['grants' => [$owner->username.'_shop' => 'full']]);
        $this->postJson('/admin/sql/bulk', ['token' => $token])->assertUnprocessable();
        $this->actingAs(User::factory()->administrator()->create());
        $this->postJson('/admin/sql/bulk', ['token' => $token])->assertUnprocessable();
        $this->assertDatabaseCount('sql_operations', 0);
    }

    public function test_readonly_and_unverified_resources_cannot_be_bulk_selected(): void
    {
        $owner = $this->owner();
        $user = $this->sqlUser($owner);
        $user->update(['access_verified' => false]);
        $this->postJson('/admin/sql/bulk/preview', ['kind' => 'users', 'action' => 'delete_user', 'ids' => [$user->id]])->assertUnprocessable();
    }
}
