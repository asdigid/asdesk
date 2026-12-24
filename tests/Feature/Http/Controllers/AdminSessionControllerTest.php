<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminSessionControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_renders_sign_in_for_guests(): void
    {
        $this->get('/admin/login')->assertOk()->assertSee('Administrator sign in');
    }

    public function test_redirects_signed_in_administrators_to_dashboard(): void
    {
        $user = User::factory()->administrator()->create();

        $this->actingAs($user)->get('/admin/login')->assertRedirectToRoute('admin.dashboard');
    }

    public function test_signs_in_active_administrator_and_rotates_session(): void
    {
        $user = User::factory()->administrator()->create();
        $this->withSession(['marker' => 'before-login']);
        $previousSessionId = session()->getId();

        $response = $this->post('/admin/login', ['email' => $user->email, 'password' => 'password']);

        $response->assertRedirectToRoute('admin.dashboard');
        $this->assertAuthenticatedAs($user);
        $this->assertNotSame($previousSessionId, session()->getId());
    }

    public function test_accepts_case_normalized_administrator_email(): void
    {
        $user = User::factory()->administrator()->create(['email' => 'admin@example.test']);

        $response = $this->post('/admin/login', ['email' => 'ADMIN@EXAMPLE.TEST', 'password' => 'password']);

        $response->assertRedirectToRoute('admin.dashboard');
        $this->assertAuthenticatedAs($user);
    }

    public function test_rejects_wrong_password_without_flashing_it(): void
    {
        $user = User::factory()->administrator()->create();

        $response = $this->from('/admin/login')->post('/admin/login', [
            'email' => $user->email, 'password' => 'incorrect-password',
        ]);

        $response->assertRedirect('/admin/login')->assertSessionHasErrors([
            'email' => 'These credentials do not match an active administrator account.',
        ])->assertSessionMissing('_old_input.password');
        $this->assertGuest();
    }

    public function test_rejects_client_even_with_injected_administrator_flag(): void
    {
        $user = User::factory()->create();

        $response = $this->from('/admin/login')->post('/admin/login', [
            'email' => $user->email, 'password' => 'password', 'is_admin' => true, 'is_active' => true,
        ]);

        $response->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertDatabaseHas('users', ['id' => $user->id, 'is_admin' => false]);
    }

    public function test_rejects_suspended_administrator(): void
    {
        $user = User::factory()->administrator()->suspended()->create();

        $response = $this->from('/admin/login')->post('/admin/login', ['email' => $user->email, 'password' => 'password']);

        $response->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    /** @return array<string, array{array<string, mixed>, array<string, string>}> */
    public static function invalidInputs(): array
    {
        return [
            'missing fields' => [[], ['email' => 'The email field is required.', 'password' => 'The password field is required.']],
            'invalid email' => [['email' => 'invalid', 'password' => 'password'], ['email' => 'The email field must be a valid email address.']],
            'non-string email' => [['email' => ['invalid'], 'password' => 'password'], ['email' => 'The email field must be a string.']],
            'long email' => [['email' => str_repeat('a', 244).'@example.test', 'password' => 'password'], ['email' => 'The email field must not be greater than 254 characters.']],
            'non-string password' => [['email' => 'admin@example.test', 'password' => ['password']], ['password' => 'The password field must be a string.']],
            'long password' => [['email' => 'admin@example.test', 'password' => str_repeat('a', 1025)], ['password' => 'The password field must not be greater than 1024 characters.']],
        ];
    }

    #[DataProvider('invalidInputs')]
    public function test_rejects_invalid_input_with_validation_messages(array $input, array $errors): void
    {
        $response = $this->from('/admin/login')->post('/admin/login', $input);

        $response->assertRedirect('/admin/login')->assertSessionHasErrors($errors);
        $this->assertGuest();
    }

    public function test_returns_429_after_five_failed_attempts_for_one_account(): void
    {
        $this->freezeTime();
        $user = User::factory()->administrator()->create();
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post('/admin/login', ['email' => $user->email, 'password' => 'wrong']);
        }

        $response = $this->post('/admin/login', ['email' => $user->email, 'password' => 'password']);

        $response->assertTooManyRequests();
        $this->assertGuest();
    }

    public function test_returns_429_for_password_spraying_across_accounts(): void
    {
        $this->freezeTime();
        for ($attempt = 0; $attempt < 30; $attempt++) {
            $this->post('/admin/login', ['email' => "unknown{$attempt}@example.test", 'password' => 'wrong']);
        }

        $response = $this->post('/admin/login', ['email' => 'another@example.test', 'password' => 'wrong']);

        $response->assertTooManyRequests();
        $this->assertGuest();
    }

    public function test_sign_in_limit_expires_after_one_minute(): void
    {
        $this->freezeTime();
        $user = User::factory()->administrator()->create();
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post('/admin/login', ['email' => $user->email, 'password' => 'wrong']);
        }
        $this->travel(61)->seconds();

        $response = $this->post('/admin/login', ['email' => $user->email, 'password' => 'password']);

        $response->assertRedirectToRoute('admin.dashboard');
        $this->assertAuthenticatedAs($user);
    }

    public function test_logout_invalidates_session_and_csrf_token(): void
    {
        $user = User::factory()->administrator()->create();
        $this->actingAs($user)->withSession(['private-marker' => 'secret', '_token' => 'old-token']);
        $oldId = session()->getId();

        $response = $this->post('/admin/logout');

        $response->assertRedirectToRoute('login')->assertSessionMissing('private-marker');
        $this->assertGuest();
        $this->assertNotSame($oldId, session()->getId());
        $this->assertNotSame('old-token', session()->token());
    }

    public function test_logout_does_not_accept_get_requests(): void
    {
        $this->get('/admin/logout')->assertMethodNotAllowed();
    }

    public function test_no_public_registration_endpoint_exists(): void
    {
        $this->get('/register')->assertNotFound();
        $this->post('/register', [])->assertNotFound();
    }
}
