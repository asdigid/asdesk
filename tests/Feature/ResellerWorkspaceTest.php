<?php

namespace Tests\Feature;

use App\Http\Middleware\IsolateWorkspaceSession;
use App\Models\AccountOperation;
use App\Models\HostingAccount;
use App\Models\HostingPackage;
use App\Models\Reseller;
use App\Models\User;
use App\PanelFeatureSettings;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ResellerWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(IsolateWorkspaceSession::class);
    }

    public function test_reseller_pages_use_the_expanded_sidebar_submenu(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->administrator()->create());

        $sections = [
            'admin.resellers.index',
            'admin.hosting-feature-sets.index',
            'admin.resellers.packages.index',
            'admin.resellers.ownership',
            'admin.resellers.lifecycle.index',
            'admin.resellers.navigation.edit',
            'admin.resellers.ips.index',
        ];

        foreach ($sections as $section) {
            $response = $this->get(route($section))->assertOk();
            $document = HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR);
            $sidebar = $document->querySelector('#desktop-sidebar');
            $submenu = $sidebar?->querySelector('details[data-menu-key="accounts"] + details[data-menu-key="resellers"][open]');
            $this->assertNotNull($submenu);
            $this->assertCount(7, $submenu->querySelectorAll('a'));
            $this->assertNull($sidebar->querySelector('[data-menu-key="accounts"] [data-sidebar-child="resellers"]'));
            $this->assertStringContainsString('Reseller Packages', $submenu->textContent);
            $this->assertSame(route($section, absolute: false), $submenu->querySelector('a[aria-current="page"]')?->getAttribute('href'));
            $this->assertNull($document->querySelector('nav[data-workspace-tabs][aria-label="Resellers sections"]'));
        }
    }

    public function test_administrator_can_hide_reseller_navigation_without_revoking_permissions(): void
    {
        $this->withoutVite();
        $login = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        $reseller = Reseller::factory()->create([
            'login_user_id' => $login->id,
            'login_enabled' => true,
            'privileges' => ['support'],
        ]);
        $navigation = array_fill_keys(array_keys(PanelFeatureSettings::RESELLER_NAVIGATION), '0');

        $this->actingAs($login)->post(route('admin.resellers.navigation.update'), ['navigation' => $navigation])->assertForbidden();
        $this->actingAs(User::factory()->administrator()->create())
            ->post(route('admin.resellers.navigation.update'), ['navigation' => $navigation])
            ->assertRedirect(route('admin.resellers.navigation.edit'));

        $response = $this->actingAs($login)->get(route('reseller.dashboard'))->assertOk();
        $document = HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR);
        $this->assertCount(0, $document->querySelectorAll('#customer-sidebar nav a'));
        $this->assertTrue($reseller->fresh()->allows('support'));
        $this->get(route('reseller.support.index'))->assertOk();
    }

    public function test_dashboard_cards_distinguish_partial_and_missing_measurements(): void
    {
        $this->withoutVite();
        $login = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        $reseller = Reseller::factory()->create([
            'login_user_id' => $login->id, 'login_enabled' => true, 'account_limit' => 5,
            'disk_quota_mb' => 100, 'bandwidth_limit_gb' => 50,
        ]);
        $measured = HostingAccount::factory()->create(['reseller_id' => $reseller->id]);
        HostingAccount::factory()->create(['reseller_id' => $reseller->id]);
        DB::table('reseller_usage_samples')->insert([
            'hosting_account_id' => $measured->id, 'metric' => 'disk', 'period' => 'current',
            'bytes' => 80 * 1048576, 'measured_at' => now(),
        ]);

        $response = $this->actingAs($login)->get(route('reseller.dashboard'))->assertOk();
        $document = HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR);
        $cards = $document->querySelectorAll('#usage .customer-stat');
        $this->assertCount(3, $cards);
        $this->assertStringContainsString('3 slots available', $cards[0]->textContent);
        $this->assertStringContainsString('80.00', $cards[1]->textContent);
        $this->assertStringContainsString('1 of 2 accounts measured', $cards[1]->textContent);
        $this->assertStringContainsString('Not measured', $cards[2]->textContent);
        $this->assertStringContainsString('50 GiB', $cards[2]->textContent);
    }

    public function test_hosting_account_pages_follow_the_admin_flow_and_scope_contact_edits(): void
    {
        $this->withoutVite();
        $login = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        $approved = HostingPackage::factory()->create();
        $private = HostingPackage::factory()->create();
        $reseller = Reseller::factory()->create([
            'login_user_id' => $login->id, 'login_enabled' => true,
            'privileges' => ['create', 'contact', 'package', 'suspend'], 'approved_packages' => [$approved->id],
        ]);
        $account = HostingAccount::factory()->create(['reseller_id' => $reseller->id, 'status' => 'active']);
        $foreign = HostingAccount::factory()->create(['status' => 'active']);

        $this->actingAs(User::factory()->administrator()->create())->get(route('admin.hosting-accounts.index'))
            ->assertOk()->assertSee('data-bulk-toolbar', false)->assertSee($foreign->primary_domain);
        $this->get(route('admin.hosting-accounts.create'))
            ->assertOk()->assertSee('Account and domain')->assertSee('Generate password')
            ->assertSee('name="reseller_id"', false)->assertSee('name="document_root"', false);

        $dashboard = $this->actingAs($login)->get(route('reseller.dashboard'))->assertOk()
            ->assertSee('Needs attention')->assertDontSee($account->primary_domain);
        $document = HTMLDocument::createFromString($dashboard->getContent(), LIBXML_NOERROR);
        $this->assertCount(2, $document->querySelectorAll('#customer-content > section'));
        $list = $this->get(route('reseller.accounts.index'))->assertOk()
            ->assertSee($account->primary_domain)->assertDontSee($foreign->primary_domain);
        $listDocument = HTMLDocument::createFromString($list->getContent(), LIBXML_NOERROR);
        $this->assertNotNull($listDocument->querySelector('[data-account-list-create][href="/reseller/accounts/create"]'));
        $this->assertNull($listDocument->querySelector('#customer-sidebar a[href="/reseller/accounts/create"]'));
        $this->assertCount(1, $listDocument->querySelectorAll('[data-reseller-account-row]'));

        $this->get(route('reseller.accounts.index', ['q' => $account->contact_email, 'sort' => 'domain', 'per_page' => 10]), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()->assertSee($account->primary_domain)->assertDontSee($foreign->primary_domain);
        $this->get(route('reseller.accounts.index', ['q' => $foreign->primary_domain]))
            ->assertOk()->assertSee('No matching accounts');
        $this->get(route('reseller.accounts.create'))->assertOk()->assertSee('Account and domain')->assertSee('Generate password')->assertSee($approved->name)
            ->assertDontSee('name="reseller_id"', false)->assertDontSee('name="document_root"', false)->assertDontSee('name="ssh_enabled"', false);
        $this->get(route('reseller.accounts.packages'))->assertOk()->assertSee($approved->name)->assertDontSee($private->name);
        $this->get(route('reseller.accounts.show', $account))->assertOk()->assertSee('Edit Account')->assertSee('Manage Account');
        $this->get(route('reseller.accounts.edit', $account))->assertOk()->assertSee('Save contact details')->assertSee('Assign package');
        $this->get(route('reseller.accounts.manage', $account))->assertOk()->assertSee('Suspend account');
        foreach (['show', 'edit', 'manage'] as $page) {
            $this->get(route('reseller.accounts.'.$page, $foreign))->assertNotFound();
        }
        $contact = ['contact_name' => 'Updated customer', 'contact_email' => 'newcontact@example.com'];
        $this->patch(route('reseller.accounts.update', $foreign), $contact)->assertNotFound();
        $this->patch(route('reseller.accounts.update', $account), $contact + ['reseller_id' => $foreign->reseller_id, 'php_version' => '8.2'])
            ->assertRedirect(route('reseller.accounts.show', $account));
        $changes = AccountOperation::query()->sole()->payload['changes'];
        $this->assertTrue($changes['reseller_contact']);
        $this->assertSame($contact['contact_email'], $changes['contact_email']);
        $this->assertSame($account->php_version, $changes['php_version']);
        $this->assertSame($reseller->id, $changes['reseller_id']);

        $reseller->forceFill(['privileges' => ['package']])->save();
        $this->patch(route('reseller.accounts.update', $account), $contact)->assertForbidden();
    }

    public function test_reseller_modal_operations_return_scoped_progress(): void
    {
        $login = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        $reseller = Reseller::factory()->create([
            'login_user_id' => $login->id, 'login_enabled' => true, 'privileges' => ['contact', 'suspend'],
        ]);
        $account = HostingAccount::factory()->create(['reseller_id' => $reseller->id, 'status' => 'active']);
        $other = HostingAccount::factory()->create(['reseller_id' => $reseller->id, 'status' => 'active']);

        $edit = $this->actingAs($login)->patchJson(route('reseller.accounts.update', $account), [
            'contact_name' => 'Updated customer', 'contact_email' => 'changed@example.com',
        ])->assertAccepted()->assertJsonPath('account_id', $account->id);
        $manage = $this->postJson(route('reseller.accounts.operate', $other), ['action' => 'suspend'])
            ->assertAccepted()->assertJsonPath('account_id', $other->id);

        $operation = AccountOperation::query()->findOrFail($edit->json('operation_id'));
        $operation->forceFill(['message' => 'Private diagnostic'])->save();
        $this->getJson(route('reseller.accounts.show', ['account' => $account, 'operation' => $operation->id]))
            ->assertOk()->assertJsonPath('kind', 'account-operation')->assertJsonPath('busy', true)->assertDontSee('Private diagnostic');
        $this->getJson(route('reseller.accounts.show', ['account' => $account, 'operation' => $manage->json('operation_id')]))
            ->assertNotFound();
    }

    public function test_reseller_bulk_actions_review_owned_accounts_and_enforce_delegated_permissions(): void
    {
        $this->withoutVite();
        $login = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        $reseller = Reseller::factory()->create([
            'login_user_id' => $login->id, 'login_enabled' => true, 'privileges' => ['suspend'],
        ]);
        $accounts = HostingAccount::factory()->count(2)->create(['reseller_id' => $reseller->id, 'status' => 'active']);
        $foreign = HostingAccount::factory()->create(['status' => 'active']);

        $this->actingAs($login)->get(route('reseller.accounts.index'))->assertOk()
            ->assertSee('data-select-page', false)->assertSee('data-bulk-review', false)
            ->assertDontSee('<option value="delete">', false);
        $preview = route('reseller.accounts.bulk-preview');
        $this->postJson($preview, ['ids' => [$foreign->id], 'action' => 'suspend'])->assertNotFound();
        $this->postJson($preview, ['ids' => $accounts->modelKeys(), 'action' => 'delete'])->assertUnprocessable();
        $this->postJson($preview, ['ids' => $accounts->modelKeys(), 'action' => 'ssl'])->assertForbidden();

        $selection = ['ids' => $accounts->modelKeys(), 'action' => 'suspend'];
        $review = $this->postJson($preview, $selection)->assertOk();
        $result = $this->postJson(route('reseller.accounts.bulk'), $selection + ['confirmation_token' => $review->json('confirmation_token')])
            ->assertAccepted()->assertJsonCount(2, 'results')->assertJsonPath('results.0.status', 'queued');
        $this->getJson($result->json('results.0.progress_url'))->assertOk()->assertJsonPath('busy', true);
        $this->assertDatabaseCount('account_operations', 2);
    }

    public function test_resellers_can_manage_their_own_packages_and_search_approved_packages(): void
    {
        $this->withoutVite();
        $login = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        $approved = HostingPackage::factory()->create(['name' => 'Shared Starter']);
        $reseller = Reseller::factory()->create([
            'login_user_id' => $login->id, 'login_enabled' => true, 'privileges' => ['package'],
            'approved_packages' => [$approved->id],
        ]);
        $payload = HostingPackage::factory()->make(['name' => 'Customer Advanced'])->getAttributes();
        $this->actingAs($login)->get(route('reseller.accounts.packages', ['create' => 1]))->assertForbidden();
        $reseller->forceFill(['privileges' => ['package_management']])->save();
        $this->get(route('reseller.accounts.packages', ['create' => 1]))->assertOk()->assertSee('data-package-form', false);
        $this->postJson(route('reseller.accounts.packages.store'), $payload)->assertCreated();
        $owned = HostingPackage::query()->where('name', 'Customer Advanced')->sole();
        $this->assertEquals($reseller->id, $owned->owner_reseller_id);
        $this->assertContains($owned->id, $reseller->fresh()->approved_packages);
        $this->get(route('reseller.accounts.packages', ['q' => 'Advanced']))->assertOk()
            ->assertSee('Customer Advanced')->assertDontSee('Shared Starter');
        $this->get(route('reseller.accounts.packages', ['edit' => $owned->id]))->assertOk()->assertSee('Customer Advanced');
        $this->patchJson(route('reseller.accounts.packages.update', ['edit' => $owned->id]), [...$payload, 'name' => 'Customer Pro'])->assertOk();
        $this->assertSame(2, $owned->fresh()->revision);
        $this->patchJson(route('reseller.accounts.packages.update', ['edit' => $approved->id]), $payload)->assertNotFound();
        $reseller->forceFill(['privileges' => []])->save();
        $this->postJson(route('reseller.accounts.packages.store'), $payload)->assertForbidden();
        $admin = User::factory()->administrator()->create();
        $navigation = array_fill_keys(array_keys(PanelFeatureSettings::RESELLER_NAVIGATION), '1');
        $this->actingAs($admin)->post(route('admin.resellers.navigation.update'), [
            'navigation' => $navigation, 'reseller_package_management_enabled' => '1',
        ])->assertRedirect();
        $this->actingAs($login)->get(route('reseller.accounts.packages'))->assertOk()->assertSee('Add Package');
        $this->postJson(route('reseller.accounts.packages.store'), [...$payload, 'name' => 'Global Package'])->assertCreated();
        $this->patchJson(route('reseller.accounts.packages.update', ['edit' => $owned->id]), [...$payload, 'name' => 'Global Revision'])->assertOk();
        $this->assertFalse($reseller->fresh()->allows('package'));
        $this->actingAs($admin)->post(route('admin.resellers.navigation.update'), [
            'navigation' => $navigation, 'reseller_package_assignment_enabled' => '1',
        ])->assertRedirect();
        $this->assertTrue($reseller->fresh()->allows('package'));
        $account = HostingAccount::factory()->create(['reseller_id' => $reseller->id, 'status' => 'active']);
        $this->actingAs($login)->postJson(route('reseller.accounts.operate', $account), [
            'action' => 'package', 'hosting_package_id' => $approved->id,
        ])->assertAccepted();

    }

    public function test_reseller_creation_limits_php_and_ssh_to_granted_options(): void
    {
        $this->withoutVite();
        $login = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        $reseller = Reseller::factory()->create([
            'login_user_id' => $login->id, 'login_enabled' => true, 'privileges' => ['create'],
        ]);
        DB::table('server_settings_states')->insert([
            'id' => 1, 'checked_at' => now(), 'facts' => json_encode(['php' => ['versions' => [
                ['id' => '8.3', 'installed' => true, 'active' => true],
                ['id' => '8.5', 'installed' => true, 'active' => false],
            ]]], JSON_THROW_ON_ERROR),
        ]);
        $input = [
            'username' => 'phpchoice', 'primary_domain' => 'phpchoice.example.com',
            'contact_name' => 'Test customer', 'contact_email' => 'customer@example.com',
            'password' => 'Fixture-Strong-Password-2026', 'password_confirmation' => 'Fixture-Strong-Password-2026',
        ];
        $this->actingAs($login)->get(route('reseller.accounts.create'))->assertOk()
            ->assertDontSee('value="8.3"', false)->assertDontSee('name="ssh_enabled"', false);
        $this->postJson(route('reseller.accounts.store'), $input + ['php_version' => '8.3'])->assertForbidden();
        $this->postJson(route('reseller.accounts.store'), $input + ['php_version' => 'default', 'ssh_enabled' => true])->assertForbidden();

        $admin = User::factory()->administrator()->create();
        $settings = ['navigation' => array_fill_keys(array_keys(PanelFeatureSettings::RESELLER_NAVIGATION), '1')];
        $this->actingAs($admin)->post(route('admin.resellers.navigation.update'), $settings + [
            'reseller_php_version_enabled' => '1', 'reseller_ssh_enabled' => '1',
        ])->assertRedirect();
        $this->actingAs($login)->get(route('reseller.accounts.create'))->assertOk()
            ->assertSee('value="8.3"', false)->assertSee('name="ssh_enabled"', false);

        $this->actingAs($admin)->post(route('admin.resellers.navigation.update'), $settings + [
            'reseller_php_version_enabled' => '0', 'reseller_ssh_enabled' => '0',
        ])->assertRedirect();
        $reseller->forceFill(['privileges' => ['create', 'php_version', 'ssh']])->save();
        $this->actingAs($login)->get(route('reseller.accounts.create'))->assertOk()
            ->assertSee('value="8.3"', false)->assertDontSee('value="8.5"', false)->assertSee('name="ssh_enabled"', false);
        $this->postJson(route('reseller.accounts.store'), $input + ['php_version' => '8.5'])->assertUnprocessable()
            ->assertJsonValidationErrors('php_version');
        $this->post(route('reseller.accounts.store'), $input + ['php_version' => '8.3', 'ssh_enabled' => true])->assertRedirect()->assertSessionHas('show_account_setup_progress', true);
        $this->assertDatabaseHas('hosting_accounts', ['username' => 'phpchoice', 'php_version' => '8.3', 'ssh_enabled' => true]);
        $account = HostingAccount::query()->where('username', 'phpchoice')->sole();
        $url = route('reseller.accounts.show', $account);
        $details = $this->get($url)->assertOk();
        $document = HTMLDocument::createFromString($details->getContent(), LIBXML_NOERROR);
        $this->assertNotNull($document->querySelector('[data-reseller-setup-progress][data-open-on-load]'));
        $this->getJson($url)->assertOk()->assertJsonPath('kind', 'account')->assertJsonPath('busy', true);
        $account->forceFill(['status' => 'ssl_pending', 'provisioning_error' => 'Internal worker diagnostic'])->save();
        $this->getJson($url)->assertOk()->assertJsonPath('attention', true)->assertJsonPath('stage', 'ssl')
            ->assertDontSee('Internal worker diagnostic');
        $account->forceFill(['status' => 'active'])->save();
        $this->getJson($url)->assertOk()->assertJsonPath('completed', true);
        $this->getJson(route('reseller.accounts.show', HostingAccount::factory()->create()))->assertNotFound();
    }

    public function test_create_account_modal_receives_a_progress_url_for_the_queued_account(): void
    {
        $login = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        $reseller = Reseller::factory()->create([
            'login_user_id' => $login->id, 'login_enabled' => true, 'privileges' => ['create'],
        ]);

        $response = $this->actingAs($login)->postJson(route('reseller.accounts.store'), [
            'username' => 'modalcustomer',
            'php_version' => 'default',
            'primary_domain' => 'modalcustomer.example.com',
            'contact_name' => 'Modal customer',
            'contact_email' => 'modalcustomer@example.com',
            'password' => 'Fixture-Strong-Password-2026',
            'password_confirmation' => 'Fixture-Strong-Password-2026',
        ], ['X-Requested-With' => 'XMLHttpRequest'])->assertAccepted();

        $account = $reseller->accounts()->sole();
        $progressUrl = route('reseller.accounts.show', $account, absolute: false);
        $response->assertExactJson(['url' => $progressUrl]);
        $this->getJson($progressUrl)->assertOk()->assertJsonPath('busy', true);
    }

    public function test_administrator_can_link_an_existing_panel_user_when_creating_a_reseller(): void
    {
        $this->withoutVite();
        $admin = User::factory()->administrator()->create();
        $login = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        $originalPassword = $login->password;

        $this->actingAs($admin)->postJson(route('admin.resellers.store'), [
            'name' => 'Linked reseller',
            'contact_email' => 'billing@example.test',
            'login_email' => strtoupper($login->email),
            'is_active' => true,
        ])->assertCreated();

        $reseller = Reseller::query()->where('name', 'Linked reseller')->sole();
        $this->assertEquals($login->id, $reseller->login_user_id);
        $this->assertSame($originalPassword, $login->fresh()->password);
        $this->post('/admin/logout');

        $this->post('/reseller/login', ['email' => $login->email, 'password' => 'password'])
            ->assertRedirect(route('reseller.dashboard'));
        $dashboard = $this->get('/reseller')->assertOk()->assertSee('Linked reseller')
            ->assertSee('aria-label="Workspace: Reseller"', false)
            ->assertSee('href="/client/login">Client sign-in', false)
            ->assertSee('action="/reseller/appearance"', false)
            ->assertDontSee('href="/reseller/accounts/create"', false)
            ->assertSee('href="/reseller/workspace/dns"', false)
            ->assertSee('href="/reseller/workspace/domains"', false)
            ->assertSee('href="/reseller/workspace/ssl"', false)
            ->assertSee('href="/reseller/workspace/backups"', false)
            ->assertSee('href="/reseller/workspace/support"', false)
            ->assertDontSee('action="'.route('reseller.accounts.store').'"', false);
        $document = HTMLDocument::createFromString($dashboard->getContent(), LIBXML_NOERROR);
        $this->assertCount(3, $document->querySelectorAll('#customer-sidebar summary > svg.customer-menu-icon'));
        $this->assertCount(6, $document->querySelectorAll('#customer-sidebar .customer-menu-children a > svg.customer-secondary-icon'));
        $domainMenu = $document->querySelector('#customer-sidebar details:has(a[href="/reseller/workspace/domains"])');
        $this->assertSame('Domains and DNS', trim($domainMenu->querySelector('summary')->textContent));
        $this->assertSame('DNS Zone', trim($domainMenu->querySelector('a[href="/reseller/workspace/dns"]')->textContent));
        $this->postJson(route('reseller.appearance.update'), ['client_theme' => 'dark', 'client_language' => 'id'])
            ->assertOk();
        $this->assertDatabaseHas('users', ['id' => $login->id, 'client_theme' => 'dark', 'client_language' => 'id']);
        $this->get('/reseller')->assertOk()
            ->assertSee('<html lang="id" data-client-theme="dark">', false)
            ->assertSee('Ruang Kerja Reseller')
            ->assertSee('Pengaturan Hosting')
            ->assertSee('Riwayat Operasi');
        HostingAccount::factory()->create(['login_user_id' => $login->id, 'status' => 'active']);
        $this->get('/reseller')->assertOk()->assertSee('href="/client">Client</a>', false);
        $this->get('/client')->assertOk()->assertSee('aria-label="Workspace: Client"', false)
            ->assertSee('href="/reseller">Reseller</a>', false);
    }

    public function test_administrator_can_link_an_existing_reseller_from_settings(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->administrator()->create());
        $reseller = Reseller::factory()->create();
        $login = User::factory()->create(['is_admin' => false, 'is_active' => true]);

        $settings = route('admin.resellers.settings', $reseller);
        $this->get($settings)->assertOk()->assertSee('Link existing login');
        $this->post(route('admin.resellers.settings.save', $reseller), [
            'mode' => 'login',
            'email' => $login->email,
            'link_existing_login' => 1,
            'login_active' => 1,
        ])->assertRedirect($settings);
        $this->assertEquals($login->id, $reseller->fresh()->login_user_id);
        $this->get($settings)->assertOk()->assertSee($login->email)->assertSee('Save sign-in access');
    }

    public function test_administrator_can_manage_hosting_links_without_changing_reseller_access_or_assignments(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->administrator()->create());
        $login = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        $reseller = Reseller::factory()->create(['login_user_id' => $login->id, 'login_enabled' => true]);
        $assigned = HostingAccount::factory()->create(['reseller_id' => $reseller->id]);
        $first = HostingAccount::factory()->create(['status' => 'active']);
        $replacement = HostingAccount::factory()->create(['status' => 'ssl_pending']);
        $unavailable = HostingAccount::factory()->create(['status' => 'suspended']);
        $taken = HostingAccount::factory()->create(['status' => 'active']);
        Reseller::factory()->create(['hosting_account_id' => $taken->id]);

        $edit = route('admin.resellers.edit', $reseller);
        $update = route('admin.resellers.update', $reseller);
        $profile = $reseller->only(['name', 'contact_email', 'is_active']);
        $this->get($edit)->assertOk()->assertSee('No linked hosting account')
            ->assertSee($first->username)->assertDontSee($taken->username)->assertDontSee($unavailable->username);

        foreach ([$first->id, $replacement->id, null] as $accountId) {
            $this->patchJson($update, $profile + ['hosting_account_id' => $accountId])->assertOk();
            $this->assertDatabaseHas('resellers', [
                'id' => $reseller->id, 'hosting_account_id' => $accountId,
                'login_user_id' => $login->id, 'login_enabled' => true,
            ]);
            $this->assertDatabaseHas('hosting_accounts', ['id' => $assigned->id, 'reseller_id' => $reseller->id]);
        }

        $this->patchJson($update, $profile + ['hosting_account_id' => $first->id])->assertOk();
        $first->update(['status' => 'suspended']);
        $this->get($edit)->assertOk()->assertSee($first->username);
        $this->patchJson($update, $profile + ['hosting_account_id' => $first->id])->assertOk();
        $this->patchJson($update, $profile)->assertOk();
        foreach ([$unavailable->id, $taken->id] as $ineligibleId) {
            $this->patchJson($update, $profile + ['hosting_account_id' => $ineligibleId])
                ->assertUnprocessable()->assertJsonValidationErrors('hosting_account_id');
        }
        $this->assertDatabaseHas('resellers', ['id' => $reseller->id, 'hosting_account_id' => $first->id]);
    }

    public function test_reseller_creation_rejects_ineligible_panel_logins(): void
    {
        $admin = User::factory()->administrator()->create();
        $usedLogin = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        Reseller::factory()->create(['login_user_id' => $usedLogin->id]);

        $this->actingAs($admin);
        foreach ([$admin, $usedLogin, User::factory()->suspended()->create()] as $login) {
            $this->postJson(route('admin.resellers.store'), [
                'name' => 'Invalid linked reseller',
                'contact_email' => 'billing@example.test',
                'login_email' => $login->email,
                'is_active' => true,
            ])->assertUnprocessable()->assertJsonValidationErrors('login_email');
        }
        $this->assertDatabaseMissing('resellers', ['name' => 'Invalid linked reseller']);
    }

    public function test_reseller_cannot_operate_another_resellers_account_or_access_admin_routes(): void
    {
        $user = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        $owner = Reseller::factory()->create(['is_active' => true]);
        $owner->forceFill(['login_user_id' => $user->id, 'privileges' => ['suspend']])->save();
        $other = Reseller::factory()->create();
        $account = HostingAccount::factory()->create(['reseller_id' => $other->id]);

        $this->actingAs($user)->post(route('reseller.accounts.operate', $account), ['action' => 'suspend'])->assertNotFound();
        $this->get(route('admin.resellers.index'))->assertForbidden();
        $this->actingAs(User::factory()->create())->postJson(route('reseller.appearance.update'), [
            'client_theme' => 'dark', 'client_language' => 'id',
        ])->assertForbidden();
        $this->assertDatabaseMissing('account_operations', ['hosting_account_id' => $account->id]);
    }

    public function test_owned_account_still_requires_the_specific_privilege(): void
    {
        $user = User::factory()->create(['is_admin' => false, 'is_active' => true]);
        $owner = Reseller::factory()->create(['is_active' => true]);
        $owner->forceFill(['login_user_id' => $user->id, 'privileges' => []])->save();
        $account = HostingAccount::factory()->create(['reseller_id' => $owner->id]);

        $this->actingAs($user)->post(route('reseller.accounts.operate', $account), ['action' => 'suspend'])->assertForbidden();
        $this->assertDatabaseMissing('account_operations', ['hosting_account_id' => $account->id]);
    }
}
