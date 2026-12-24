<?php

namespace Tests\Feature\Console\Commands;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CreatePanelAdministratorTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_creates_administrator_with_hashed_password(): void
    {
        $this->artisan('asdig:admin:create')
            ->expectsQuestion('Administrator name', 'Server Administrator')
            ->expectsQuestion('Administrator email', 'ADMIN@example.test')
            ->expectsQuestion('Password (at least 12 characters)', 'long-test-password')
            ->expectsQuestion('Confirm password', 'long-test-password')
            ->expectsOutput('Administrator created. No password was printed.')
            ->assertSuccessful();

        $this->assertDatabaseHas('users', ['email' => 'admin@example.test', 'is_admin' => true, 'is_active' => true]);
        $user = User::where('email', 'admin@example.test')->firstOrFail();
        $this->assertTrue(Hash::check('long-test-password', $user->password));
    }

    public function test_rejects_password_confirmation_mismatch(): void
    {
        $this->artisan('asdig:admin:create')
            ->expectsQuestion('Administrator name', 'Administrator')
            ->expectsQuestion('Administrator email', 'admin@example.test')
            ->expectsQuestion('Password (at least 12 characters)', 'long-test-password')
            ->expectsQuestion('Confirm password', 'different-test-password')
            ->expectsOutput('The password field confirmation does not match.')
            ->assertFailed();

        $this->assertDatabaseCount('users', 0);
    }

    public function test_asks_for_the_name_again_when_left_blank(): void
    {
        $this->artisan('asdig:admin:create')
            ->expectsQuestion('Administrator name', '')
            ->expectsOutput('Enter an administrator name to continue.')
            ->expectsQuestion('Administrator name', 'Server Administrator')
            ->expectsQuestion('Administrator email', 'admin@example.test')
            ->expectsQuestion('Password (at least 12 characters)', 'long-test-password')
            ->expectsQuestion('Confirm password', 'long-test-password')
            ->assertSuccessful();

        $this->assertDatabaseHas('users', ['name' => 'Server Administrator', 'email' => 'admin@example.test']);
    }

    public function test_does_not_promote_an_existing_client(): void
    {
        $user = User::factory()->create();

        $this->artisan('asdig:admin:create')
            ->expectsQuestion('Administrator name', 'Administrator')
            ->expectsQuestion('Administrator email', $user->email)
            ->expectsQuestion('Password (at least 12 characters)', 'long-test-password')
            ->expectsQuestion('Confirm password', 'long-test-password')
            ->expectsOutput('The email has already been taken.')
            ->assertFailed();

        $this->assertDatabaseHas('users', ['id' => $user->id, 'is_admin' => false]);
        $this->assertDatabaseCount('users', 1);
    }
}
