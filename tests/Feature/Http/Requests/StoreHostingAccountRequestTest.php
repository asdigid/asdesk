<?php

namespace Tests\Feature\Http\Requests;

use App\Models\HostingAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\WorkspaceSessionTestCase;

class StoreHostingAccountRequestTest extends WorkspaceSessionTestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    /** @return array<string, string> */
    private function accountInput(): array
    {
        return ['password' => 'Fixture-Strong-Password-2026', 'password_confirmation' => 'Fixture-Strong-Password-2026', 'contact_name' => 'Contact', 'contact_email' => 'client@example.test', 'username' => 'clientone', 'primary_domain' => 'example.test', 'php_version' => '8.4'];
    }

    public function test_uses_default_public_html_path_when_omitted(): void
    {
        $admin = User::factory()->administrator()->create();

        $response = $this->actingInWorkspace($admin)->post('/admin/accounts', $this->accountInput());

        $response->assertSessionHasNoErrors();
        $this->assertDatabaseHas('hosting_accounts', ['username' => 'clientone', 'document_root' => '/home/clientone/public_html', 'ssl_requested' => false]);
    }

    public function test_uses_default_path_when_custom_field_is_blank(): void
    {
        $admin = User::factory()->administrator()->create();

        $response = $this->actingInWorkspace($admin)->post('/admin/accounts', array_merge($this->accountInput(), ['document_root' => '']));

        $response->assertSessionHasNoErrors();
        $this->assertDatabaseHas('hosting_accounts', ['document_root' => '/home/clientone/public_html']);
    }

    /** @return array<string, array{string}> */
    public static function allowedPaths(): array
    {
        return [
            'Laravel public directory' => ['/home/clientone/bayar/public'],
            'srv account directory' => ['/srv/www/clientone/site/public'],
            'var account directory' => ['/var/www/clientone/public_html'],
            'domain directory' => ['/home/clientone/example.test/public'],
        ];
    }

    #[DataProvider('allowedPaths')]
    public function test_saves_account_scoped_custom_path(string $path): void
    {
        $admin = User::factory()->administrator()->create();

        $response = $this->actingInWorkspace($admin)->post('/admin/accounts', array_merge($this->accountInput(), ['document_root' => $path]));

        $response->assertSessionHasNoErrors();
        $this->assertDatabaseHas('hosting_accounts', ['document_root' => $path]);
    }

    /** @return array<string, array{mixed, string}> */
    public static function forbiddenPaths(): array
    {
        $message = 'Use an account-specific path under /home/USERNAME/, /srv/www/USERNAME/, or /var/www/USERNAME/ without dot segments or spaces.';

        return [
            'root directory' => ['/root', $message],
            'another account' => ['/home/otheruser/public_html', $message],
            'relative path' => ['public_html', $message],
            'traversal' => ['/home/clientone/../root', $message],
            'dot segment' => ['/home/clientone/./public_html', $message],
            'shell characters' => ['/home/clientone/site;id', $message],
            'space' => ['/home/clientone/my site', $message],
            'double slash' => ['/home/clientone//public', $message],
            'non-string path' => [['invalid'], 'The document root field must be a string.'],
            'long path' => [str_repeat('a', 513), 'The document root field must not be greater than 512 characters.'],
        ];
    }

    #[DataProvider('forbiddenPaths')]
    public function test_rejects_unsafe_custom_paths_without_saving(mixed $path, string $message): void
    {
        $admin = User::factory()->administrator()->create();

        $response = $this->actingInWorkspace($admin)->from('/admin/accounts/create')
            ->post('/admin/accounts', array_merge($this->accountInput(), ['document_root' => $path]));

        $response->assertSessionHasErrors(['document_root' => $message]);
        $this->assertDatabaseCount('hosting_accounts', 0);
    }

    public function test_allows_asdig_while_reserving_asdesk(): void
    {
        $admin = User::factory()->administrator()->create();

        $this->actingInWorkspace($admin)->post('/admin/accounts', array_merge($this->accountInput(), ['username' => 'asdesk']))
            ->assertSessionHasErrors(['username' => 'This username is reserved for a system service.']);

        $this->actingInWorkspace($admin)->post('/admin/accounts', array_merge($this->accountInput(), ['username' => 'asdig']))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('hosting_accounts', 1);
        $this->assertDatabaseHas('hosting_accounts', ['username' => 'asdig', 'document_root' => '/home/asdig/public_html']);
    }

    public function test_records_ssl_request_without_marking_account_active(): void
    {
        $admin = User::factory()->administrator()->create();

        $response = $this->actingInWorkspace($admin)->post('/admin/accounts', array_merge($this->accountInput(), ['ssl_requested' => '1']));

        $response->assertSessionHasNoErrors();
        $this->assertDatabaseHas('hosting_accounts', ['ssl_requested' => true, 'status' => 'pending']);
        $this->assertTrue(HostingAccount::query()->sole()->ssl_requested);
    }

    public function test_allows_ssl_to_be_disabled(): void
    {
        $admin = User::factory()->administrator()->create();

        $response = $this->actingInWorkspace($admin)->post('/admin/accounts', array_merge($this->accountInput(), ['ssl_requested' => '0']));

        $response->assertSessionHasNoErrors();
        $this->assertDatabaseHas('hosting_accounts', ['ssl_requested' => false]);
    }

    public function test_rejects_invalid_ssl_option(): void
    {
        $admin = User::factory()->administrator()->create();

        $response = $this->actingInWorkspace($admin)->from('/admin/accounts/create')
            ->post('/admin/accounts', array_merge($this->accountInput(), ['ssl_requested' => 'invalid']));

        $response->assertSessionHasErrors(['ssl_requested' => 'The ssl requested field must be true or false.']);
        $this->assertDatabaseCount('hosting_accounts', 0);
    }

    public function test_renders_custom_path_ssl_and_sidebar_controls(): void
    {
        $admin = User::factory()->administrator()->create();

        $response = $this->actingInWorkspace($admin)->get('/admin/accounts/create');

        $response->assertOk()->assertSee('name="document_root"', false)
            ->assertSee('name="ssl_requested"', false)
            ->assertSee('Generate free SSL after provisioning')
            ->assertSee('id="desktop-sidebar-toggle"', false);
    }
}
