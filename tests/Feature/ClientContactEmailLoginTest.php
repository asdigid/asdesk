<?php

namespace Tests\Feature;

use App\Models\HostingAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Process;
use Tests\WorkspaceSessionTestCase;

class ClientContactEmailLoginTest extends WorkspaceSessionTestCase
{
    use LazilyRefreshDatabase;

    public function test_client_can_sign_in_with_the_contact_email_and_linux_password(): void
    {
        $account = HostingAccount::factory()->create([
            'contact_email' => 'Desk@Example.test',
            'status' => 'active',
        ]);
        Process::fake(['*client-pam-auth*' => Process::result()]);

        $response = $this->post('/client/login', ['email' => 'DESK@example.test', 'password' => 'linux-password'])
            ->assertRedirectToRoute('client.dashboard');

        $this->assertSame(
            User::query()->where('linux_hosting_account_id', $account->id)->sole()->id,
            $response->baseRequest->session()->get(auth()->guard('customer')->getName()),
        );
        Process::assertRan(fn ($process) => $process->input === $account->username."\nlinux-password");
    }

    public function test_shared_contact_email_does_not_select_a_linux_account(): void
    {
        HostingAccount::factory()->count(2)->create(['contact_email' => 'desk@example.test', 'status' => 'active']);
        Process::fake();

        $this->post('/client/login', ['email' => 'desk@example.test', 'password' => 'linux-password'])
            ->assertSessionHasErrors('email');

        $this->assertFalse(session()->has(auth()->guard('customer')->getName()));
        Process::assertNothingRan();
    }

    public function test_linux_username_opens_its_account_when_the_contact_email_is_shared(): void
    {
        $accounts = HostingAccount::factory()->count(2)->create([
            'contact_email' => 'desk@example.test',
            'status' => 'active',
        ]);
        $account = $accounts->last();
        Process::fake(['*client-pam-auth*' => Process::result()]);

        $response = $this->post('/client/login', ['email' => $account->username, 'password' => 'linux-password'])
            ->assertRedirectToRoute('client.dashboard');

        $user = User::query()->where('linux_hosting_account_id', $account->id)->sole();
        $this->assertSame($user->id, $response->baseRequest->session()->get(auth()->guard('customer')->getName()));
        $this->assertSame([$account->id], $user->clientAccounts()->pluck('id')->all());
    }

    public function test_an_existing_panel_email_retains_its_own_password(): void
    {
        $user = User::factory()->create(['email' => 'desk@example.test']);
        HostingAccount::factory()->count(2)->create([
            'contact_email' => $user->email,
            'status' => 'active',
            'login_user_id' => $user->id,
        ]);
        Process::fake();

        $this->post('/client/login', ['email' => $user->email, 'password' => 'linux-password'])
            ->assertSessionHasErrors('email');
        $this->assertFalse(session()->has(auth()->guard('customer')->getName()));

        $response = $this->post('/client/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirectToRoute('client.dashboard');
        $this->assertSame($user->id, $response->baseRequest->session()->get(auth()->guard('customer')->getName()));
        $this->assertSame(2, $user->clientAccounts()->count());
        Process::assertNothingRan();
    }
}
