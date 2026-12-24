<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\HostingAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class AccountRefinementControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_username_sorting_is_applied_before_pagination(): void
    {
        HostingAccount::factory()->create(['username' => 'zuluaccount']);
        HostingAccount::factory()->create(['username' => 'alphaaccount']);
        $this->actingAs(User::factory()->administrator()->create())->get('/admin/accounts?sort=username&direction=asc')->assertOk()->assertSeeInOrder(['View account alphaaccount', 'View account zuluaccount']);
        $this->get('/admin/accounts?sort=username&direction=desc')->assertOk()->assertSeeInOrder(['View account zuluaccount', 'View account alphaaccount']);
    }

    public function test_search_filters_are_preserved_while_sorting_domains(): void
    {
        HostingAccount::factory()->create(['username' => 'sortone', 'contact_name' => 'Sort target', 'primary_domain' => 'zulu.example.com']);
        HostingAccount::factory()->create(['username' => 'sorttwo', 'contact_name' => 'Sort target', 'primary_domain' => 'alpha.example.com']);
        HostingAccount::factory()->create(['username' => 'excludeduser', 'contact_name' => 'Other contact']);
        $this->actingAs(User::factory()->administrator()->create())->get('/admin/accounts?q=Sort+target&sort=domain&direction=asc')->assertOk()->assertSeeInOrder(['View account sorttwo', 'View account sortone'])->assertDontSee('View account excludeduser');
    }

    public function test_invalid_sort_columns_and_directions_are_rejected(): void
    {
        $this->actingAs(User::factory()->administrator()->create())->getJson('/admin/accounts?sort=username%20DESC%3BDROP&direction=sideways')->assertUnprocessable()->assertJsonValidationErrors(['sort', 'direction']);
    }

    public function test_export_preserves_the_selected_order(): void
    {
        HostingAccount::factory()->create(['username' => 'zuluaccount']);
        HostingAccount::factory()->create(['username' => 'alphaaccount']);
        $response = $this->actingAs(User::factory()->administrator()->create())->get('/admin/accounts/export?sort=username&direction=asc');
        $response->assertOk();
        $csv = $response->streamedContent();
        $this->assertLessThan(strpos($csv, 'zuluaccount'), strpos($csv, 'alphaaccount'));
    }

    public function test_ajax_response_includes_replaceable_results_and_sort_links(): void
    {
        HostingAccount::factory()->create();
        $this->actingAs(User::factory()->administrator()->create())->withHeader('X-Requested-With', 'XMLHttpRequest')->get('/admin/accounts?sort=ssh&direction=asc')->assertOk()->assertSee('id="asdig-account-results"', false)->assertSee('data-account-sort', false)->assertSee('aria-sort="ascending"', false);
    }

    public function test_both_dialogs_disable_implicit_dismissal_and_use_centered_styles(): void
    {
        $this->actingAs(User::factory()->administrator()->create())->get('/admin/accounts')->assertOk()->assertSee('id="asdig-account-dialog" closedby="none"', false)->assertSee('id="asdig-bulk-dialog" closedby="none"', false)->assertSee('asdig-account-workspace.css');
    }
}
