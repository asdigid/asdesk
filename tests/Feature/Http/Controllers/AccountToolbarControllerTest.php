<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\HostingAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class AccountToolbarControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actingAs(User::factory()->administrator()->create());
    }

    public function test_filters_are_automatic_and_export_uses_the_filter_form_from_the_toolbar(): void
    {
        $this->get('/admin/accounts')->assertOk()->assertDontSee('Apply filters')->assertSee('Filters update automatically.')->assertSee('data-account-columns', false)->assertSee('data-column-toggle="ssh"', false)->assertSee('form="asdig-account-filters"', false)->assertSeeInOrder(['data-bulk-toolbar', 'data-account-table-tools', 'Export CSV'], false);
    }

    public function test_edit_page_and_modal_show_current_ssh_selection(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'active', 'ssh_enabled' => true]);
        foreach (['edit' => 'page-ssh-access', 'dialog' => 'modal-ssh-access'] as $path => $id) {
            $this->get('/admin/accounts/'.$account->id.'/'.$path)->assertOk()->assertSee('id="'.$id.'" name="ssh_enabled"', false)->assertSee('value="1" selected', false);
        }
    }

    public function test_suspended_edit_explains_ssh_block_and_preserves_the_saved_setting(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'suspended', 'ssh_enabled' => true]);
        foreach (['edit', 'dialog'] as $path) {
            $this->get('/admin/accounts/'.$account->id.'/'.$path)->assertOk()->assertSee('SSH is blocked while suspended.')->assertSee('name="ssh_enabled" disabled', false)->assertSee('type="hidden" name="ssh_enabled" value="1"', false);
        }
    }
}
