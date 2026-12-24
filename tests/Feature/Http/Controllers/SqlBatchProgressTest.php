<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\HostingAccount;
use App\Models\SqlOperation;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class SqlBatchProgressTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function operations(): array
    {
        $admin = User::factory()->administrator()->create();
        $owner = HostingAccount::factory()->create(['status' => 'active']);
        $items = [];
        foreach (['backup', 'queued'] as $stage) {
            $items[] = SqlOperation::query()->create(['hosting_account_id' => $owner->id, 'requested_by' => $admin->id, 'action' => 'delete_database', 'status' => $stage === 'queued' ? 'queued' : 'running', 'stage' => $stage, 'message' => 'Deleting database safely.', 'payload' => ['secret' => 'not-public']]);
        }

        return [$admin, $items];
    }

    public function test_batch_reports_each_real_stage_without_exposing_payload(): void
    {
        [$admin,$items] = $this->operations();
        $this->actingAs($admin);
        $this->getJson('/admin/setup-progress/sql-bulk/'.$items[0]->id.'?ids[]='.$items[0]->id.'&ids[]='.$items[1]->id)->assertOk()->assertJsonPath('busy', true)->assertJsonPath('steps.0.label', '3/7 — Save database backup')->assertJsonPath('steps.1.state', 'waiting')->assertJsonMissingPath('payload')->assertDontSee('not-public');
    }

    public function test_mixed_completion_is_not_reported_as_success(): void
    {
        [$admin,$items] = $this->operations();
        $this->actingAs($admin);
        $items[0]->update(['status' => 'completed', 'stage' => 'complete', 'finished_at' => now()]);
        $items[1]->update(['status' => 'failed', 'stage' => 'backup', 'finished_at' => now()]);
        $this->getJson('/admin/setup-progress/sql-bulk/'.$items[0]->id.'?ids[]='.$items[0]->id.'&ids[]='.$items[1]->id)->assertOk()->assertJsonPath('busy', false)->assertJsonPath('completed', false)->assertJsonPath('failed', true)->assertJsonPath('steps.1.state', 'failed');
    }

    public function test_non_admin_is_refused_and_admin_selection_must_match_batch(): void
    {
        [$admin,$items] = $this->operations();
        $url = '/admin/setup-progress/sql-bulk/'.$items[0]->id.'?ids[]='.$items[0]->id.'&ids[]='.$items[1]->id;
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs(User::factory()->create(['is_admin' => false, 'is_active' => true]))->getJson($url)->assertForbidden();
        $this->actingAs($admin)->getJson('/admin/setup-progress/sql-bulk/'.$items[1]->id.'?ids[]='.$items[0]->id.'&ids[]='.$items[1]->id)->assertNotFound();
        $this->getJson('/admin/setup-progress/sql-bulk/'.$items[0]->id.'?ids[]='.$items[0]->id.'&ids[]='.$items[0]->id)->assertUnprocessable();
    }
}
