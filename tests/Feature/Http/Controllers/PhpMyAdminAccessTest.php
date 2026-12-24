<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class PhpMyAdminAccessTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_guest_gateway_denies_without_redirecting(): void
    {
        $this->get('/admin/phpmyadmin/authorize')->assertUnauthorized()->assertHeader('Cache-Control', 'no-store, private');
        $this->get('/admin/phpmyadmin')->assertRedirect('/admin/login');
    }

    public function test_forged_identity_header_does_not_authorize_guest(): void
    {
        $this->withHeader('X-Asdig-Pma-Admin', '1')->get('/admin/phpmyadmin/authorize')->assertUnauthorized()->assertHeaderMissing('X-Asdig-Pma-Admin');
    }

    public function test_signing_out_removes_gateway_authorization(): void
    {
        $this->actingAs(User::factory()->administrator()->create());
        $this->get('/admin/phpmyadmin/authorize')->assertNoContent();
        auth()->logout();
        $this->get('/admin/phpmyadmin/authorize')->assertUnauthorized()->assertHeaderMissing('X-Asdig-Pma-Admin');
    }

    public function test_client_and_inactive_admin_cannot_access_gateway(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false, 'is_active' => true]));
        $this->get('/admin/phpmyadmin/authorize')->assertForbidden()->assertHeaderMissing('X-Asdig-Pma-Admin');
        $this->get('/admin/phpmyadmin')->assertForbidden();
        $admin = User::factory()->administrator()->create(['is_active' => false]);
        $this->actingAs($admin);
        $this->get('/admin/phpmyadmin/authorize')->assertForbidden();
    }

    public function test_active_admin_can_open_landing_and_gateway_has_no_credentials(): void
    {
        $admin = User::factory()->administrator()->create();
        $this->actingAs($admin);
        $this->get('/admin/phpmyadmin/authorize')->assertNoContent()->assertHeader('X-Asdig-Pma-Admin', (string) $admin->id);
        $this->get('/admin/phpmyadmin')->assertOk()->assertSee('Open phpMyAdmin')->assertSee('href="/phpmyadmin/"', false)->assertSee('Database Manager')->assertSee('No separate database sign-in is required.')->assertSee('All databases')->assertDontSee('3. Sign in to MariaDB');
    }
}
