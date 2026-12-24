<?php

namespace Tests\Feature;

use Tests\TestCase;

class ClientMailActivityViewTest extends TestCase
{
    private function card(string $tab, bool $snapshot, array $rows = []): string
    {
        return view('client-mail-activity-card', [
            'tab' => $tab, 'checkedAt' => null, 'account' => (object) ['id' => 5],
            'accounts' => collect([(object) ['id' => 5, 'username' => 'client']]),
            'activityOptions' => collect($tab === 'queue' ? ['deferred'] : ['sent']),
            'filters' => [], 'perPage' => 20, 'activitySnapshot' => $snapshot, 'rows' => collect($rows),
        ])->render();
    }

    public function test_uncollected_and_empty_are_distinct(): void
    {
        $this->assertStringContainsString('No queue snapshot is available', $this->card('queue', false));
        $this->assertStringContainsString('No eligible messages match', $this->card('queue', true));
        $this->assertStringContainsString('No delivery-event snapshot is available', $this->card('logs', false));
        $this->assertStringContainsString('No matching delivery events', $this->card('logs', true));
    }

    public function test_queue_is_read_only_and_escapes_message_metadata(): void
    {
        $html = $this->card('queue', true, [['name' => 'ABC123', 'status' => 'deferred', 'arrival' => 1700000000, 'sender' => '<script>bad</script>', 'recipients' => ['user@example.test']]]);
        foreach (['ABC123', 'Arrival (UTC)', 'Recipients', 'Exact queue ID', 'name="status"', 'Refresh Queue', '&lt;script&gt;bad&lt;/script&gt;'] as $value) {
            $this->assertStringContainsString($value, $html);
        }
        foreach (['<script>bad</script>', 'name="action"', 'Delete selected', 'Retry delivery'] as $value) {
            $this->assertStringNotContainsString($value, $html);
        }
    }

    public function test_log_outcomes_and_queue_identifiers_are_visible(): void
    {
        $html = $this->card('logs', true, [['time' => '2026-11-20', 'domain' => 'example.test', 'outcome' => 'sent', 'queue_id' => 'DEF123']]);
        foreach (['DEF123', 'Outcome', 'Refresh Logs', 'example.test'] as $value) {
            $this->assertStringContainsString($value, $html);
        }
        $this->assertStringNotContainsString('Recent Mail Service Logs', $html);
    }
}
