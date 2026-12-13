<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CustomerServiceProxyTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public static function panelPorts(): array
    {
        return [
            'client' => [2083, '/client', '/client/login'],
            'administrator' => [2087, '/admin', '/admin/login'],
        ];
    }

    #[DataProvider('panelPorts')]
    public function test_local_proxy_keeps_customer_hostname_and_port_in_login_redirects(int $port, string $path, string $login): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1', 'SERVER_PORT' => $port])
            ->withHeaders([
                'X-Forwarded-Host' => 'manage.kerja.site:'.$port,
                'X-Forwarded-Port' => (string) $port,
                'X-Forwarded-Proto' => 'https',
            ])
            ->get('https://manage.xkar.web.id:'.$port.$path)
            ->assertRedirect('https://manage.kerja.site:'.$port.$login);
    }

    public function test_public_client_cannot_override_hostname_with_forwarded_headers(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.25', 'SERVER_PORT' => 2087])
            ->withHeaders([
                'X-Forwarded-Host' => 'attacker.example:2083',
                'X-Forwarded-Port' => '2083',
                'X-Forwarded-Proto' => 'http',
            ])
            ->get('https://manage.xkar.web.id:2087/admin')
            ->assertRedirect('https://manage.xkar.web.id:2087/admin/login');
    }
}
