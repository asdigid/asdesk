<?php

namespace Tests\Feature\Models;

use App\Models\HostingAccount;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class HostingAccountTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function labels(): array
    {
        return [
            'pending' => ['pending', 'Pending provisioning'],
            'provisioning' => ['provisioning', 'Provisioning'],
            'active' => ['active', 'Active'],
            'SSL pending' => ['ssl_pending', 'SSL pending'],
            'failed' => ['failed', 'Provisioning failed'],
            'unrecognized' => ['unexpected', 'Unknown status'],
        ];
    }

    #[DataProvider('labels')]
    public function test_reports_provisioning_state(string $status, string $label): void
    {
        $account = new HostingAccount;
        $account->status = $status;

        $this->assertSame($label, $account->statusLabel());
    }

    public function test_does_not_report_certificate_as_issued_before_success(): void
    {
        $account = new HostingAccount;
        $account->ssl_requested = true;
        $account->ssl_status = 'pending';

        $this->assertSame('Requested — pending issuance', $account->sslLabel());
    }

    public function test_reports_issued_certificate(): void
    {
        $account = new HostingAccount;
        $account->ssl_requested = true;
        $account->ssl_status = 'issued';

        $this->assertSame('Certificate issued', $account->sslLabel());
    }

    public function test_reports_ssl_not_requested(): void
    {
        $account = new HostingAccount;
        $account->ssl_requested = false;

        $this->assertSame('Not requested', $account->sslLabel());
    }
}
