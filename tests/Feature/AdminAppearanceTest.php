<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminAppearanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_preferences_persist_and_are_applied_to_the_admin_page(): void
    {
        $admin = User::factory()->administrator()->create();

        $this->actingAs($admin)->post(route('admin.asdig-settings.appearance.update'), [
            'admin_theme' => 'dark',
            'admin_language' => 'id',
        ])->assertRedirect(route('admin.asdig-settings.index', ['section' => 'themes-languages']));

        $this->assertDatabaseHas('users', [
            'id' => $admin->id, 'admin_theme' => 'dark', 'admin_language' => 'id',
        ]);

        $this->withoutVite()->actingAs($admin->fresh())
            ->get(route('admin.asdig-settings.index', ['section' => 'themes-languages']))
            ->assertOk()
            ->assertSee('lang="id"', false)
            ->assertSee('data-asdig-theme="dark"', false)
            ->assertSee('Tema & Bahasa');
    }

    public function test_invalid_preferences_and_customer_updates_are_rejected(): void
    {
        $admin = User::factory()->administrator()->create();
        $this->actingAs($admin)->post(route('admin.asdig-settings.appearance.update'), [
            'admin_theme' => 'orange', 'admin_language' => 'xx',
        ])->assertSessionHasErrorsIn('adminAppearance', ['admin_theme', 'admin_language']);

        $customer = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        $this->actingAs($customer)->post(route('admin.asdig-settings.appearance.update'), [
            'admin_theme' => 'dark', 'admin_language' => 'id',
        ])->assertForbidden();
    }
}
