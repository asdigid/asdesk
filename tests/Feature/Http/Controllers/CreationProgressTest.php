<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\HostingAccount;
use App\Models\HostingDomain;
use App\Models\SqlOperation;
use App\Models\SqlUser;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class CreationProgressTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_progress_requires_an_authenticated_administrator(): void
    {
        $account = HostingAccount::factory()->create();
        $this->getJson('/admin/setup-progress/account/'.$account->id)->assertUnauthorized();
        $this->actingAs(User::factory()->create(['is_admin' => false, 'is_active' => true]))->getJson('/admin/setup-progress/account/'.$account->id)->assertForbidden();
    }

    public function test_pending_account_has_numbered_steps_without_exposing_credentials(): void
    {
        $this->actingAs(User::factory()->administrator()->create());
        $account = HostingAccount::factory()->create(['status' => 'pending', 'provisioning_stage' => 'queued']);
        $this->getJson('/admin/setup-progress/account/'.$account->id)->assertOk()->assertJsonPath('busy', true)->assertJsonPath('index', 0)->assertJsonCount(8, 'steps')->assertJsonPath('steps.1.label', 'DNS setup')->assertJsonMissingPath('password')->assertJsonMissingPath('payload');
    }

    public function test_ssl_pending_is_attention_and_never_a_completed_result(): void
    {
        $this->actingAs(User::factory()->administrator()->create());
        $account = HostingAccount::factory()->create(['status' => 'ssl_pending', 'ssl_requested' => true, 'ssl_status' => 'pending', 'provisioning_stage' => 'ssl']);
        $this->getJson('/admin/setup-progress/account/'.$account->id)->assertOk()->assertJsonPath('completed', false)->assertJsonPath('attention', true)->assertJsonPath('busy', false)->assertJsonPath('index', 6)->assertJsonPath('steps.6.state', 'attention');
    }

    public function test_active_account_marks_ssl_not_requested_as_skipped(): void
    {
        $this->actingAs(User::factory()->administrator()->create());
        $account = HostingAccount::factory()->create(['status' => 'active', 'ssl_requested' => false, 'ssl_status' => 'not_requested']);
        $this->getJson('/admin/setup-progress/account/'.$account->id)->assertOk()->assertJsonPath('completed', true)->assertJsonPath('index', 7)->assertJsonPath('steps.6.state', 'skipped');
    }

    public function test_failed_domain_with_unknown_stage_does_not_invent_completed_steps(): void
    {
        $admin = User::factory()->administrator()->create();
        $this->actingAs($admin);
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $domain = HostingDomain::query()->create(['hosting_account_id' => $account->id, 'name' => 'shop.example.org', 'kind' => 'subdomain', 'status' => 'failed', 'stage' => 'failed', 'message' => 'Storage check stopped.', 'document_root' => '/home/'.$account->username.'/domains/shop/public_html', 'php_version' => '8.4', 'ssl_requested' => true, 'ssl_status' => 'pending', 'dns_status' => 'not_checked', 'created_by' => $admin->id]);
        $this->getJson('/admin/setup-progress/domain/'.$domain->id)->assertOk()->assertJsonPath('failed', true)->assertJsonPath('index', null)->assertJsonPath('steps.0.state', 'waiting')->assertJsonPath('completed', false);
    }

    public function test_sql_counts_are_specific_to_the_operation_and_payload_is_hidden(): void
    {
        $admin = User::factory()->administrator()->create();
        $this->actingAs($admin);
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $operation = SqlOperation::query()->create(['hosting_account_id' => $account->id, 'requested_by' => $admin->id, 'action' => 'create_database_user', 'status' => 'running', 'stage' => 'user', 'message' => 'Creating SQL user.', 'payload' => ['password_hash' => 'private']]);
        $this->getJson('/admin/setup-progress/sql/'.$operation->id)->assertOk()->assertJsonPath('index', 3)->assertJsonCount(7, 'steps')->assertJsonMissingPath('payload')->assertDontSee('private');
        $operation->update(['action' => 'create_database', 'status' => 'completed', 'stage' => 'complete', 'finished_at' => now()]);
        $this->getJson('/admin/setup-progress/sql/'.$operation->id)->assertOk()->assertJsonCount(5, 'steps')->assertJsonPath('index', 4)->assertJsonPath('completed', true);
    }

    public function test_database_only_can_connect_a_verified_existing_user_without_password(): void
    {
        $this->actingAs(User::factory()->administrator()->create());
        $owner = HostingAccount::factory()->create(['status' => 'active', 'username' => 'xkar']);
        $user = SqlUser::query()->create(['name' => 'xkar_existing', 'host' => 'localhost', 'hosting_account_id' => $owner->id, 'managed' => true, 'present' => true, 'access_verified' => true, 'grants' => ['xkar_keep' => 'read_only'], 'message' => 'Managed']);
        $this->postJson('/admin/sql/operations', ['action' => 'create_database', 'creation_mode' => 'database_only', 'hosting_account_id' => $owner->id, 'suffix' => 'new', 'existing_sql_user' => $user->name])->assertAccepted();
        $operation = SqlOperation::query()->sole();
        $this->assertSame('create_database_existing_user', $operation->action);
        $this->assertSame($user->name, $operation->payload['user']);
        $this->assertNull($operation->payload['password_hash']);
        $this->assertSame(['xkar_keep' => 'read_only'], $user->fresh()->grants);
    }

    public function test_cross_owner_or_unverified_existing_sql_user_is_refused_before_queueing(): void
    {
        $this->actingAs(User::factory()->administrator()->create());
        $owner = HostingAccount::factory()->create(['status' => 'active']);
        $other = HostingAccount::factory()->create(['status' => 'active']);
        $user = SqlUser::query()->create(['name' => 'other_login', 'host' => 'localhost', 'hosting_account_id' => $other->id, 'managed' => true, 'present' => true, 'access_verified' => true, 'grants' => [], 'message' => 'Managed']);
        $input = ['action' => 'create_database', 'creation_mode' => 'database_only', 'hosting_account_id' => $owner->id, 'suffix' => 'new', 'existing_sql_user' => $user->name];
        $this->postJson('/admin/sql/operations', $input)->assertUnprocessable()->assertJsonValidationErrors('existing_sql_user');
        $user->update(['hosting_account_id' => $owner->id, 'access_verified' => false]);
        $this->postJson('/admin/sql/operations', $input)->assertUnprocessable()->assertJsonValidationErrors('existing_sql_user');
        $this->assertDatabaseCount('sql_operations', 0);
    }
}
