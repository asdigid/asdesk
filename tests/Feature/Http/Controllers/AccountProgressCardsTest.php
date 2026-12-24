<?php

namespace Tests\Feature\Http\Controllers;

use App\Http\Controllers\CreationProgressController;
use App\Models\HostingAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class AccountProgressCardsTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actingAs(User::factory()->administrator()->create());
    }

    public function test_queued_account_shows_cards_and_loading_without_success_actions(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'pending']);
        $this->get('/admin/accounts/'.$account->id)->assertOk()->assertSee('Creating your account')->assertSee('data-account-progress-cards', false)->assertSee('asdig-account-spinner')->assertDontSee('data-account-result-actions', false)->assertDontSee('Account created successfully');
    }

    public function test_ready_https_account_shows_details_and_actions_without_creation_progress(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'active', 'ssl_requested' => true, 'ssl_status' => 'issued', 'provisioning_stage' => 'complete']);
        $response = $this->get('/admin/accounts/'.$account->id);
        $response->assertOk()->assertDontSee('Account created successfully')->assertDontSee('data-account-progress-cards', false)->assertSee('Edit Account')->assertSee('Manage / Suspend')->assertSee('Create Another Account')->assertSee('Open Website')->assertSee('Back to User Accounts')->assertSee('href="https://'.$account->primary_domain.'"', false);
        $response->assertSeeInOrder(['Edit Account', 'Manage / Suspend', 'Open Website', 'Back to User Accounts', 'Create Another Account']);
    }

    public function test_ssl_delay_keeps_http_result_and_has_no_loading_spinner(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'ssl_pending', 'ssl_requested' => true, 'ssl_status' => 'pending', 'provisioning_stage' => 'ssl']);
        $response = $this->get('/admin/accounts/'.$account->id);
        $response->assertOk()->assertSee('Website ready — SSL pending')->assertSee('data-step-state="attention"', false)->assertSee('Open HTTP Website')->assertDontSee('href="https://'.$account->primary_domain.'"', false);
        $this->assertDoesNotMatchRegularExpression('/<span\b[^>]*class="[^"]*\basdig-account-spinner\b/', $response->getContent());
    }

    public function test_account_progress_payload_exposes_the_public_dns_ssl_pending_reason(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'ssl_pending', 'ssl_requested' => true, 'ssl_status' => 'pending', 'provisioning_stage' => 'ssl']);
        $message = 'Website and PHP are ready over HTTP. Public DNS for '.$account->primary_domain.' does not point only to this server, so SSL was not issued. Correct its A/AAAA records; SSL will retry automatically.';
        $account->forceFill(['provisioning_error' => $message])->save();

        $response = app(CreationProgressController::class)->account($account);

        $this->assertSame($message, $response->getData(true)['message']);
        $this->assertSame('ssl_pending', $response->getData(true)['status']);
    }

    public function test_suspended_accounts_never_offer_an_open_website_action(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'suspended']);
        $this->get('/admin/accounts/'.$account->id)->assertOk()->assertSee('Account suspended')->assertDontSee('Open Website')->assertDontSee('Open HTTP Website')->assertDontSee('Account created successfully');
    }

    public function test_delete_confirmation_is_separate_from_account_management(): void
    {
        $account = HostingAccount::factory()->create(['status' => 'active']);
        $this->get('/admin/accounts/'.$account->id.'/manage')->assertOk()->assertSee('Suspend Account')->assertDontSee('name="confirmation"', false);
        $this->get('/admin/accounts/'.$account->id.'/delete')->assertOk()->assertSee('Delete Account')->assertSee('name="confirmation"', false)->assertDontSee('Suspend Account');
        $this->get('/admin/accounts/'.$account->id)->assertOk()->assertSee('Manage / Suspend')->assertSee('href="/admin/accounts/'.$account->id.'/delete"', false);
    }
}
