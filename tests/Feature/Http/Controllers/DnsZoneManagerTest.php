<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\DnsOperation;
use App\Models\DnsZone;
use App\Models\DomainOperation;
use App\Models\HostingAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class DnsZoneManagerTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function zone(): DnsZone
    {
        return DnsZone::query()->create(['name' => 'example.com', 'editable' => true, 'revision' => str_repeat('a', 64), 'message' => 'Ready', 'checked_at' => now(), 'records' => [['id' => str_repeat('b', 64), 'name' => 'www.example.com.', 'type' => 'A', 'ttl' => 300, 'value' => '192.0.2.1', 'editable' => true], ['id' => str_repeat('c', 64), 'name' => 'example.com.', 'type' => 'NS', 'ttl' => 300, 'value' => 'ns.other.net.', 'editable' => false]]]);
    }

    private function input(): array
    {
        return ['action' => 'add', 'revision' => str_repeat('a', 64), 'name' => 'shop', 'type' => 'A', 'ttl' => 300, 'value' => '192.0.2.2'];
    }

    public function test_guests_and_clients_cannot_read_or_write_dns(): void
    {
        $zone = $this->zone();
        $this->get('/admin/dns/zones')->assertRedirect('/admin/login');
        $this->actingAs(User::factory()->create(['is_admin' => false, 'is_active' => true]));
        $this->get('/admin/dns/zones')->assertForbidden();
        $this->postJson('/admin/dns/zones/'.$zone->id.'/records', $this->input())->assertForbidden();
        $this->assertDatabaseCount('dns_operations', 0);
    }

    public function test_admin_filters_sorts_and_opens_zone_records(): void
    {
        $this->actingAs(User::factory()->administrator()->create());
        $zone = $this->zone();
        DnsZone::query()->create(['name' => 'other.net', 'editable' => false, 'message' => 'Review']);
        $this->get('/admin/dns/zones?q=example&sort=name&direction=desc')->assertOk()->assertSee('example.com')->assertDontSee('other.net');
        $this->get('/admin/dns/zones/'.$zone->id.'?type=A')->assertOk()->assertViewHas('records', static function ($records): bool {
            return $records->total() === 1
                && collect($records->items())->pluck('type')->all() === ['A']
                && collect($records->items())->pluck('value')->all() === ['192.0.2.1'];
        });
        $this->getJson('/admin/dns/zones?sort=payload')->assertUnprocessable();
    }

    public function test_record_page_size_is_bounded_and_preserves_pagination(): void
    {
        $this->actingAs(User::factory()->administrator()->create());
        $zone = $this->zone();
        $zone->update(['records' => array_map(static fn (int $number): array => ['id' => hash('sha256', (string) $number), 'name' => sprintf('host%02d.example.com.', $number), 'type' => 'A', 'ttl' => 300, 'value' => '192.0.2.1', 'editable' => true], range(1, 12))]);

        $this->get('/admin/dns/zones/'.$zone->id.'?per_page=10&page=2')->assertOk()->assertViewHas('records', static fn ($records): bool => $records->perPage() === 10 && $records->count() === 2 && $records->total() === 12);
        $this->getJson('/admin/dns/zones/'.$zone->id.'?per_page=100')->assertUnprocessable()->assertJsonValidationErrors('per_page');
    }

    public function test_exports_include_all_filtered_csv_records_and_complete_zone_text(): void
    {
        $this->actingAs(User::factory()->administrator()->create());
        $zone = $this->zone();

        $csv = $this->get('/admin/dns/zones/'.$zone->id.'/export?format=csv&type=A&page=2');
        $csv->assertOk()->assertDownload('example.com.csv');
        $this->assertStringContainsString('www.example.com.', $csv->streamedContent());
        $this->assertStringNotContainsString('ns.other.net.', $csv->streamedContent());
        $text = $this->get('/admin/dns/zones/'.$zone->id.'/export?format=txt&type=A');
        $text->assertOk()->assertDownload('example.com.txt');
        $this->assertStringContainsString("example.com.\t300\tIN\tNS\tns.other.net.\n", $text->streamedContent());
        $this->getJson('/admin/dns/zones/'.$zone->id.'/export?format=html')->assertUnprocessable();
        $this->assertDatabaseCount('dns_operations', 0);
    }

    public function test_clients_cannot_export_zone_records(): void
    {
        $zone = $this->zone();
        $this->actingAs(User::factory()->create(['is_admin' => false, 'is_active' => true]));

        $this->get('/admin/dns/zones/'.$zone->id.'/export?format=csv')->assertForbidden();
    }

    public function test_cleanup_only_identifies_deleted_names_without_service_dependencies(): void
    {
        $admin = User::factory()->administrator()->create();
        $this->actingAs($admin);
        $zone = $this->zone();
        DomainOperation::query()->create(['domain_name' => 'www.example.com', 'action' => 'delete', 'status' => 'succeeded', 'payload' => [], 'requested_by' => $admin->id]);

        $this->get('/admin/dns/zones/'.$zone->id.'?cleanup=1&cleanup_scope=all')->assertOk()->assertViewHas('records', static fn ($records): bool => collect($records->items())->firstWhere('type', 'A')['cleanup_status'] === 'Possible leftover');
        $records = $zone->records;
        $records[] = ['id' => str_repeat('d', 64), 'name' => 'example.com.', 'type' => 'MX', 'ttl' => 300, 'value' => '10 www.example.com.', 'editable' => true];
        $zone->update(['records' => $records]);
        $this->get('/admin/dns/zones/'.$zone->id.'?cleanup=1&cleanup_scope=all')->assertOk()->assertViewHas('records', static fn ($records): bool => collect($records->items())->firstWhere('type', 'A')['cleanup_status'] === 'Protected / service');
        $this->postJson('/admin/dns/zones/'.$zone->id.'/records', ['action' => 'bulk_delete', 'cleanup' => true, 'revision' => $zone->revision, 'ids' => [str_repeat('b', 64)], 'confirmation' => 'DELETE', 'acknowledge' => true])->assertUnprocessable()->assertJsonValidationErrors('ids');
        $this->assertDatabaseCount('dns_operations', 0);
    }

    public function test_cleanup_preserves_recreated_sites_and_unknown_records(): void
    {
        $admin = User::factory()->administrator()->create();
        $this->actingAs($admin);
        $zone = $this->zone();
        $this->get('/admin/dns/zones/'.$zone->id.'?cleanup=1&cleanup_scope=all')->assertOk()->assertViewHas('records', static fn ($records): bool => collect($records->items())->firstWhere('type', 'A')['cleanup_status'] === 'Unmanaged');
        DomainOperation::query()->create(['domain_name' => 'www.example.com', 'action' => 'delete', 'status' => 'succeeded', 'payload' => [], 'requested_by' => $admin->id]);
        HostingAccount::factory()->create(['primary_domain' => 'example.com']);

        $this->get('/admin/dns/zones/'.$zone->id.'?cleanup=1&cleanup_scope=all')->assertOk()->assertViewHas('records', static fn ($records): bool => collect($records->items())->firstWhere('type', 'A')['cleanup_status'] === 'In use');
    }

    public function test_cleanup_review_sorts_classifications_in_both_directions(): void
    {
        $this->actingAs(User::factory()->administrator()->create());
        $zone = $this->zone();
        $url = '/admin/dns/zones/'.$zone->id.'?cleanup=1&cleanup_scope=all&per_page=10&sort=cleanup_status';

        $this->get($url.'&direction=asc')->assertOk()->assertViewHas('records', static fn ($records): bool => $records->perPage() === 10 && collect($records->items())->pluck('cleanup_status')->all() === ['Protected / service', 'Unmanaged']);
        $this->get($url.'&direction=desc')->assertOk()->assertViewHas('records', static fn ($records): bool => collect($records->items())->pluck('cleanup_status')->all() === ['Unmanaged', 'Protected / service']);
        $this->get($url.'&direction=asc&type=A')->assertOk()->assertViewHas('records', static fn ($records): bool => $records->total() === 1 && collect($records->items())->pluck('type')->all() === ['A']);
    }

    public function test_cleanup_defaults_to_leftovers_including_www_counterparts(): void
    {
        $admin = User::factory()->administrator()->create();
        $this->actingAs($admin);
        $zone = $this->zone();
        DomainOperation::query()->create(['domain_name' => 'example.com', 'action' => 'delete', 'status' => 'succeeded', 'payload' => [], 'requested_by' => $admin->id]);

        $this->get('/admin/dns/zones/'.$zone->id.'?cleanup=1')->assertOk()->assertViewHas('records', static fn ($records): bool => $records->total() === 1 && collect($records->items())->pluck('name')->all() === ['www.example.com.']);
        HostingAccount::factory()->create(['primary_domain' => 'example.com']);
        $this->get('/admin/dns/zones/'.$zone->id.'?cleanup=1')->assertOk()->assertViewHas('records', static fn ($records): bool => $records->total() === 0);
    }

    public function test_cleanup_queues_reviewed_candidates_through_existing_bulk_deletion(): void
    {
        $admin = User::factory()->administrator()->create();
        $this->actingAs($admin);
        $zone = $this->zone();
        DomainOperation::query()->create(['domain_name' => 'www.example.com', 'action' => 'delete', 'status' => 'succeeded', 'payload' => [], 'requested_by' => $admin->id]);

        $this->postJson('/admin/dns/zones/'.$zone->id.'/records', ['action' => 'bulk_delete', 'cleanup' => true, 'revision' => $zone->revision, 'ids' => [str_repeat('b', 64)], 'confirmation' => 'DELETE', 'acknowledge' => true])->assertAccepted();
        $this->assertSame(['ids' => [str_repeat('b', 64)]], DnsOperation::query()->sole()->payload['record']);
        $this->assertCount(2, $zone->fresh()->records);
    }

    public function test_admin_queues_validated_record_change_without_changing_snapshot(): void
    {
        $admin = User::factory()->administrator()->create();
        $this->actingAs($admin);
        $zone = $this->zone();
        $this->postJson('/admin/dns/zones/'.$zone->id.'/records', $this->input())->assertAccepted()->assertJsonStructure(['url']);
        $operation = DnsOperation::query()->sole();
        $this->assertSame('queued', $operation->status);
        $this->assertSame($admin->id, $operation->requested_by);
        $this->assertSame(300, $operation->payload['record']['ttl']);
        $this->assertCount(2, $zone->fresh()->records);
        $this->getJson('/admin/dns/operations/'.$operation->id.'/progress')->assertOk()->assertJsonMissingPath('payload')->assertJsonPath('status', 'queued');
    }

    public function test_readonly_stale_and_busy_zones_refuse_changes(): void
    {
        $this->actingAs(User::factory()->administrator()->create());
        $zone = $this->zone();
        $this->postJson('/admin/dns/zones/'.$zone->id.'/records', array_replace($this->input(), ['revision' => str_repeat('d', 64)]))->assertUnprocessable();
        $zone->update(['editable' => false]);
        $this->postJson('/admin/dns/zones/'.$zone->id.'/records', $this->input())->assertUnprocessable();
        $zone->update(['editable' => true]);
        $this->postJson('/admin/dns/zones/'.$zone->id.'/records', $this->input())->assertAccepted();
        $this->postJson('/admin/dns/zones/'.$zone->id.'/records', $this->input())->assertUnprocessable();
        $this->assertDatabaseCount('dns_operations', 1);
    }

    public function test_delete_needs_delete_keyword_and_protected_records_are_refused(): void
    {
        $this->actingAs(User::factory()->administrator()->create());
        $zone = $this->zone();
        $data = ['action' => 'delete', 'revision' => $zone->revision, 'record_id' => str_repeat('b', 64), 'confirmation' => 'wrong'];
        $this->postJson('/admin/dns/zones/'.$zone->id.'/records', $data)->assertUnprocessable();
        $this->postJson('/admin/dns/zones/'.$zone->id.'/records', array_replace($data, ['record_id' => str_repeat('c', 64), 'confirmation' => 'DELETE']))->assertUnprocessable();
        $this->postJson('/admin/dns/zones/'.$zone->id.'/records', array_replace($data, ['confirmation' => 'DELETE']))->assertAccepted();
        $this->assertNull(DnsOperation::query()->sole()->payload['record']);
    }

    public function test_invalid_record_fields_are_not_queued(): void
    {
        $this->actingAs(User::factory()->administrator()->create());
        $zone = $this->zone();
        foreach ([['ttl' => 0], ['type' => 'SOA'], ['name' => "bad\nname"], ['value' => "bad\nvalue"]] as $bad) {
            $this->postJson('/admin/dns/zones/'.$zone->id.'/records', array_replace($this->input(), $bad))->assertUnprocessable();
        }
        $this->assertDatabaseCount('dns_operations', 0);
    }

    public function test_multiline_add_is_queued_without_changing_inventory(): void
    {
        $zone = $this->zone();
        $this->actingAs(User::factory()->administrator()->create())->postJson('/admin/dns/zones/'.$zone->id.'/records', ['action' => 'multi_add', 'revision' => $zone->revision, 'records_text' => "shop 300 A 192.0.2.2\napi 300 A 192.0.2.3"])->assertAccepted();
        $operation = DnsOperation::query()->sole();
        $this->assertSame('multi_add', $operation->action);
        $this->assertStringContainsString('api 300 A', $operation->payload['record']['text']);
        $this->assertSame($zone->records, $zone->fresh()->records);
    }

    public function test_bulk_delete_requires_confirmation_acknowledgement_and_editable_ids(): void
    {
        $zone = $this->zone();
        $this->actingAs(User::factory()->administrator()->create());
        $input = ['action' => 'bulk_delete', 'revision' => $zone->revision, 'ids' => [str_repeat('b', 64)]];
        $this->postJson('/admin/dns/zones/'.$zone->id.'/records', $input)->assertUnprocessable()->assertJsonValidationErrors(['confirmation', 'acknowledge']);
        $this->postJson('/admin/dns/zones/'.$zone->id.'/records', array_replace($input, ['confirmation' => 'DELETE', 'acknowledge' => '1', 'ids' => [str_repeat('c', 64)]]))->assertUnprocessable()->assertJsonValidationErrors('ids');
        $this->assertDatabaseCount('dns_operations', 0);
        $this->postJson('/admin/dns/zones/'.$zone->id.'/records', $input + ['confirmation' => 'DELETE', 'acknowledge' => '1'])->assertAccepted();
        $this->assertSame([str_repeat('b', 64)], DnsOperation::query()->sole()->payload['record']['ids']);
    }

    public function test_text_mode_payload_and_shared_progress_contract(): void
    {
        $zone = $this->zone();
        $this->actingAs(User::factory()->administrator()->create())->postJson('/admin/dns/zones/'.$zone->id.'/records', ['action' => 'text_edit', 'revision' => $zone->revision, 'zone_text' => 'www.example.com. 300 IN A 192.0.2.3'])->assertAccepted();
        $operation = DnsOperation::query()->sole();
        $this->assertSame('text_edit', $operation->action);
        $this->getJson('/admin/setup-progress/dns-operation/'.$operation->id)->assertOk()->assertJsonPath('kind', 'dns-operation')->assertJsonPath('busy', true)->assertJsonMissingPath('payload');
        $this->actingAs(User::factory()->create())->getJson('/admin/setup-progress/dns-operation/'.$operation->id)->assertForbidden();
    }
}
