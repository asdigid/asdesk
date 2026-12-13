<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class AdminNavigationTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_dashboard_contains_the_asdig_roadmap_without_obsolete_cwp_tools(): void
    {
        $response = $this->actingAs(User::factory()->administrator()->create())->get('/admin');
        $response->assertOk()->assertSee('ASDesk Settings')->assertSee('DNF Package Manager')->assertSee('SOGo Webmail')->assertSee('Backups &amp; Migration', false)->assertSee('CWP Migration')->assertSee('ASDesk Server Migration')->assertSee('Planned')->assertDontSee('CWP Secure Kernel')->assertDontSee('CWP Addons')->assertDontSee('Roundcube')->assertDontSee('Edit Accounts');
    }

    public function test_live_navigation_links_remain_available_and_the_active_group_opens(): void
    {
        $response = $this->actingAs(User::factory()->administrator()->create())->get('/admin/accounts');
        $response->assertOk()->assertSee(route('admin.hosting-accounts.index', absolute: false), false)->assertSee(route('admin.hosting-accounts.create', absolute: false), false)->assertSee(route('admin.hosting-packages.index', absolute: false), false)->assertSee(route('admin.resellers.index', absolute: false), false)->assertSee('data-menu-key="accounts" data-menu-label="User Accounts" data-menu-active="true"', false);
    }

    public function test_desktop_and_mobile_search_inputs_have_unique_ids_and_the_toggle_stays_in_sidebar(): void
    {
        $this->actingAs(User::factory()->administrator()->create())->get('/admin')->assertOk()->assertSee('id="desktop-menu-search"', false)->assertSee('id="mobile-menu-search"', false)->assertSee('id="desktop-sidebar-toggle"', false)->assertSee('asdig-navigation.js');
    }
}
