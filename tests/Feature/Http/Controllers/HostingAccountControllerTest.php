<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\HostingAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class HostingAccountControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    /** @return array<string, string> */
    private function validInput(): array
    {
        return [
            'contact_name' => 'Client Contact', 'contact_email' => 'client@example.test',
            'password' => 'Fixture-Strong-Password-2026', 'password_confirmation' => 'Fixture-Strong-Password-2026',
            'username' => 'clientone', 'primary_domain' => 'example.test', 'php_version' => '8.4',
        ];
    }

    public function test_redirects_guests_to_login(): void
    {
        $this->get('/admin/accounts')->assertRedirectToRoute('login');
    }

    public function test_rejects_unauthenticated_account_creation(): void
    {
        $this->post('/admin/accounts', $this->validInput())->assertRedirectToRoute('login');

        $this->assertDatabaseCount('hosting_accounts', 0);
    }

    public function test_forbids_clients_from_listing_account_requests(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/admin/accounts')->assertForbidden();
    }

    public function test_forbids_clients_from_creating_account_requests(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/admin/accounts', $this->validInput())->assertForbidden();

        $this->assertDatabaseCount('hosting_accounts', 0);
    }

    public function test_forbids_suspended_administrators(): void
    {
        $admin = User::factory()->administrator()->suspended()->create();

        $this->actingAs($admin)->post('/admin/accounts', $this->validInput())->assertForbidden();

        $this->assertDatabaseCount('hosting_accounts', 0);
    }

    public function test_lists_empty_account_requests(): void
    {
        $admin = User::factory()->administrator()->create();

        $this->actingAs($admin)->get('/admin/accounts')
            ->assertOk()->assertSee('No account requests yet');
    }

    public function test_renders_account_request_form(): void
    {
        $admin = User::factory()->administrator()->create();

        $this->actingAs($admin)->get('/admin/accounts/create')
            ->assertOk()->assertSee('Create Account');
    }

    public function test_saves_pending_request_and_ignores_privileged_input(): void
    {
        $admin = User::factory()->administrator()->create();
        $other = User::factory()->administrator()->create();
        $input = array_merge($this->validInput(), ['status' => 'active', 'created_by' => $other->id, 'is_admin' => true, 'home_directory' => '/root']);

        $response = $this->actingAs($admin)->post('/admin/accounts', $input);

        $account = HostingAccount::query()->sole();
        $response->assertRedirectToRoute('admin.hosting-accounts.show', $account)->assertSessionHas('status');
        $this->assertDatabaseHas('hosting_accounts', array_merge(collect($this->validInput())->except(['password', 'password_confirmation'])->all(), ['status' => 'pending', 'created_by' => $admin->id]));
        $this->assertDatabaseCount('users', 2);
    }

    public function test_normalizes_domain_username_and_email_before_saving(): void
    {
        $admin = User::factory()->administrator()->create();
        $input = array_merge($this->validInput(), ['username' => ' CLIENTONE ', 'primary_domain' => ' EXAMPLE.TEST ', 'contact_email' => ' CLIENT@EXAMPLE.TEST ']);

        $response = $this->actingAs($admin)->post('/admin/accounts', $input);

        $response->assertSessionHasNoErrors();
        $this->assertDatabaseHas('hosting_accounts', collect($this->validInput())->except(['password', 'password_confirmation'])->all());
    }

    /** @return array<string, array{string, mixed, string}> */
    public static function invalidValues(): array
    {
        return [
            'short username' => ['username', 'ab', 'The username field must be at least 3 characters.'],
            'long username' => ['username', str_repeat('a', 17), 'The username field must not be greater than 16 characters.'],
            'shell characters' => ['username', 'test;id', 'Use a lowercase letter first, followed by lowercase letters, numbers, or underscores.'],
            'reserved username' => ['username', 'root', 'This username is reserved for a system service.'],
            'domain with protocol' => ['primary_domain', 'https://example.test', 'Enter a domain such as example.com, without a protocol, path, or trailing dot.'],
            'domain without suffix' => ['primary_domain', 'localhost', 'Enter a domain such as example.com, without a protocol, path, or trailing dot.'],
            'overlong domain label' => ['primary_domain', str_repeat('a', 64).'.test', 'Enter a domain such as example.com, without a protocol, path, or trailing dot.'],
            'invalid email' => ['contact_email', 'invalid', 'The contact email field must be a valid email address.'],
            'unsupported PHP' => ['php_version', '7.4', 'Select PHP 8.3, 8.4, or 8.5.'],
            'non-string PHP' => ['php_version', ['8.4'], 'The php version field must be a string.'],
            'long contact name' => ['contact_name', str_repeat('a', 121), 'The contact name field must not be greater than 120 characters.'],
            'non-string name' => ['contact_name', ['invalid'], 'The contact name field must be a string.'],
            'non-string email' => ['contact_email', ['invalid'], 'The contact email field must be a string.'],
            'long email' => ['contact_email', str_repeat('a', 255), 'The contact email field must not be greater than 254 characters.'],
            'non-string username' => ['username', ['invalid'], 'The username field must be a string.'],
            'non-string domain' => ['primary_domain', ['invalid'], 'The primary domain field must be a string.'],
            'long domain' => ['primary_domain', str_repeat('a', 254), 'The primary domain field must not be greater than 253 characters.'],
        ];
    }

    #[DataProvider('invalidValues')]
    public function test_rejects_invalid_request_without_saving(string $field, mixed $value, string $message): void
    {
        $admin = User::factory()->administrator()->create();
        $input = array_merge($this->validInput(), [$field => $value]);

        $response = $this->actingAs($admin)->from('/admin/accounts/create')->post('/admin/accounts', $input);

        $response->assertRedirect('/admin/accounts/create')->assertSessionHasErrors([$field => $message]);
        $this->assertDatabaseCount('hosting_accounts', 0);
    }

    /** @return array<string, array{string}> */
    public static function supportedPhpVersions(): array
    {
        return ['PHP 8.3' => ['8.3'], 'PHP 8.5' => ['8.5']];
    }

    #[DataProvider('supportedPhpVersions')]
    public function test_accepts_other_installed_php_versions(string $version): void
    {
        $admin = User::factory()->administrator()->create();
        $input = array_merge($this->validInput(), ['php_version' => $version]);

        $response = $this->actingAs($admin)->post('/admin/accounts', $input);

        $response->assertSessionHasNoErrors();
        $this->assertDatabaseHas('hosting_accounts', collect($input)->except(['password', 'password_confirmation'])->all());
        $account = HostingAccount::query()->sole();
        $this->assertSame($account->pending_password_hash, crypt($input['password'], $account->pending_password_hash));
        $this->assertArrayNotHasKey('pending_password_hash', $account->toArray());
    }

    public function test_requires_all_account_details(): void
    {
        $admin = User::factory()->administrator()->create();

        $response = $this->actingAs($admin)->from('/admin/accounts/create')->post('/admin/accounts', []);

        $response->assertSessionHasErrors([
            'contact_name' => 'The contact name field is required.',
            'contact_email' => 'The contact email field is required.',
            'username' => 'The username field is required.',
            'primary_domain' => 'The primary domain field is required.',
            'php_version' => 'The php version field is required.',
        ]);
        $this->assertDatabaseCount('hosting_accounts', 0);
    }

    public function test_rejects_duplicate_normalized_username(): void
    {
        $admin = User::factory()->administrator()->create();
        HostingAccount::factory()->for($admin, 'createdBy')->create(['username' => 'clientone']);

        $response = $this->actingAs($admin)->from('/admin/accounts/create')
            ->post('/admin/accounts', array_merge($this->validInput(), ['username' => 'CLIENTONE']));

        $response->assertSessionHasErrors(['username' => 'The username has already been taken.']);
        $this->assertDatabaseCount('hosting_accounts', 1);
    }

    public function test_rejects_duplicate_normalized_domain(): void
    {
        $admin = User::factory()->administrator()->create();
        HostingAccount::factory()->for($admin, 'createdBy')->create(['primary_domain' => 'example.test']);

        $response = $this->actingAs($admin)->from('/admin/accounts/create')
            ->post('/admin/accounts', array_merge($this->validInput(), ['primary_domain' => 'EXAMPLE.TEST']));

        $response->assertSessionHasErrors(['primary_domain' => 'The primary domain has already been taken.']);
        $this->assertDatabaseCount('hosting_accounts', 1);
    }

    public function test_renders_details_and_escapes_contact_name(): void
    {
        $admin = User::factory()->administrator()->create();
        $account = HostingAccount::factory()->for($admin, 'createdBy')->create(['contact_name' => '<script>alert(1)</script>']);

        $response = $this->actingAs($admin)->get('/admin/accounts/'.$account->id);

        $response->assertOk()->assertSee('Pending provisioning')
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_forbids_clients_from_viewing_details(): void
    {
        $admin = User::factory()->administrator()->create();
        $client = User::factory()->create();
        $account = HostingAccount::factory()->for($admin, 'createdBy')->create();

        $this->actingAs($client)->get('/admin/accounts/'.$account->id)->assertForbidden();
    }

    public function test_returns_404_for_missing_account(): void
    {
        $admin = User::factory()->administrator()->create();

        $this->actingAs($admin)->get('/admin/accounts/999999')->assertNotFound();
    }

    public function test_paginates_newest_requests_first(): void
    {
        $admin = User::factory()->administrator()->create();
        HostingAccount::factory()->for($admin, 'createdBy')->count(21)->create();
        $newest = HostingAccount::query()->orderByDesc('id')->firstOrFail();
        $oldest = HostingAccount::query()->orderBy('id')->firstOrFail();

        $response = $this->actingAs($admin)->get('/admin/accounts');

        $response->assertOk()->assertSee($newest->username)->assertDontSee($oldest->username);
    }
}
