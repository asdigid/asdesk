<?php

namespace Tests\Feature;

use Tests\TestCase;

class ClientMailExplorerViewTest extends TestCase
{
    public function test_search_dialog_only_has_search_controls_and_active_managed_choices(): void
    {
        $html = view('client-mail-explorer-form', [
            'account' => (object) ['id' => 5],
            'mailboxes' => collect([
                (object) ['id' => 11, 'name' => 'active@example.test', 'managed' => true, 'status' => 'active'],
                (object) ['id' => 12, 'name' => 'suspended@example.test', 'managed' => true, 'status' => 'suspended'],
                (object) ['id' => 13, 'name' => 'unmanaged@example.test', 'managed' => false, 'status' => 'active'],
            ]),
        ])->render();
        foreach (['data-client-mail-explorer-template', 'value="mailbox_explore"', 'name="resource_id"', 'name="search_folder"', 'name="search_days"', 'name="search_sender"', 'name="search_recipient"', 'name="search_subject"', 'pattern="INSPECT"', 'active@example.test'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        foreach (['name="password"', 'name="quota_mb"', 'name="routing"', 'name="delegate_id"', 'suspended@example.test', 'unmanaged@example.test'] as $text) {
            $this->assertStringNotContainsString($text, $html);
        }
    }
}
