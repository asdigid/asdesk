<?php

namespace App\Http\Controllers;

use App\Console\ScheduledBackups;
use App\Http\Requests\FilterHostingAccountsRequest;
use App\Http\Requests\StoreHostingAccountRequest;
use App\Models\HostingAccount;
use App\Models\HostingPackage;
use App\Models\Reseller;
use App\ResellerUsage;
use App\WebsitePhpDefault;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class HostingAccountController extends Controller
{
    public function index(FilterHostingAccountsRequest $request): View
    {
        return view('hosting-accounts-index', [
            'accounts' => $request->ordered($request->filter(HostingAccount::query()))->paginate((int) ($request->validated('per_page') ?? 20))->withQueryString(),
            'filters' => $request->validated(),
            'packages' => HostingPackage::query()->orderBy('name')->get(['id', 'name']),
            'resellers' => Reseller::query()->orderBy('name')->get(['id', 'name']),
            'pendingCount' => HostingAccount::query()->where('status', HostingAccount::STATUS_PENDING)->count(),
        ]);
    }

    public function export(FilterHostingAccountsRequest $request): StreamedResponse
    {
        $query = $request->ordered($request->filter(HostingAccount::query()))->with('reseller');

        return response()->streamDownload(function () use ($query): void {
            $output = fopen('php://output', 'wb');
            $safe = static function (mixed $value): string {
                $text = str_replace(["\r", "\n", "\t", "\0"], ' ', (string) $value);

                return preg_match('/\A\s*[=+\-@]/u', $text) ? "'".$text : $text;
            };
            fputcsv($output, ['ID', 'Username', 'Domain', 'Contact name', 'Contact email', 'Package', 'Reseller', 'PHP', 'SSH setting', 'SSH effective', 'SSL', 'Status', 'Website path', 'Created UTC'], ',', '"', '');
            foreach ($query->lazy(200) as $account) {
                $row = [$account->id, $account->username, $account->primary_domain, $account->contact_name, $account->contact_email, $account->package_snapshot['name'] ?? 'Server defaults', $account->reseller?->name ?? 'Administrator', $account->php_version, $account->ssh_enabled ? 'Enabled' : 'Disabled', $account->status === 'suspended' ? 'Blocked' : ($account->ssh_enabled ? 'Enabled' : 'Disabled'), $account->sslLabel(), $account->statusLabel(), $account->document_root, $account->created_at?->utc()->format('Y-m-d H:i:s')];
                fputcsv($output, array_map($safe, $row), ',', '"', '');
            }
            fclose($output);
        }, 'asdig-accounts-'.now()->utc()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function create(): View
    {
        return view('hosting-accounts-create', [
            'websitePhpDefault' => WebsitePhpDefault::version(),
            'websitePhpVersions' => WebsitePhpDefault::VERSIONS,
            'packages' => HostingPackage::query()->where('is_active', true)->orderBy('name')->get(),
            'resellers' => Reseller::query()->where('is_active', true)->orderBy('name')->get(),
        ]);
    }

    public function store(StoreHostingAccountRequest $request): RedirectResponse|JsonResponse
    {
        $delegated = $request->routeIs('reseller.accounts.store');
        $account = DB::transaction(function () use ($request, $delegated): HostingAccount {
            $reseller = $delegated ? Reseller::forLogin($request->user(), true) : null;
            if ($delegated) {
                abort_unless($reseller->allows('create'), 403);
                abort_if($request->boolean('backup_enabled') && ! $reseller->allows('backup'), 403);
                foreach (['reseller_id', 'document_root', 'scheduled_backup'] as $field) {
                    abort_if($request->has($field), 403);
                }
                abort_if($request->boolean('ssh_enabled') && ! $reseller->allows('ssh'), 403);
                $phpVersion = $request->validated('php_version');
                if ($phpVersion !== 'default') {
                    abort_unless($reseller->allows('php_version'), 403);
                    if (! in_array($phpVersion, WebsitePhpDefault::availableVersions(), true)) {
                        throw ValidationException::withMessages(['php_version' => 'Choose an installed, active PHP version or the website default.']);
                    }
                }
                if ($request->filled('hosting_package_id')) {
                    abort_unless($reseller->allows('package') && in_array((int) $request->validated('hosting_package_id'), $reseller->approved_packages ?? [], true), 403);
                }
            }
            $package = null;
            if ($request->filled('hosting_package_id')) {
                $package = HostingPackage::query()->whereKey($request->validated('hosting_package_id'))->where('is_active', true)->lockForUpdate()->first();
                if ($package === null) {
                    throw ValidationException::withMessages(['hosting_package_id' => 'The selected package is no longer available.']);
                }
            }
            $account = new HostingAccount($request->safe()->only([
                'contact_name', 'contact_email', 'username', 'primary_domain', 'php_version',
            ]));
            if ($account->php_version === 'default') {
                $account->php_version = WebsitePhpDefault::version();
            }
            $account->document_root = $request->validated('document_root') ?? '/home/'.$account->username.'/public_html';
            $account->ssl_requested = $request->boolean('ssl_requested');
            $account->pending_password_hash = HostingAccount::linuxPasswordHash($request->validated('password'));
            $account->ssh_enabled = $request->boolean('ssh_enabled');
            if ($request->filled('reseller_id')) {
                $reseller = Reseller::query()->whereKey($request->validated('reseller_id'))->where('is_active', true)->lockForUpdate()->first();
                if ($reseller === null) {
                    throw ValidationException::withMessages(['reseller_id' => 'The selected reseller is no longer available.']);
                }
            }
            if ($reseller !== null) {
                $reseller->ensureAccountCapacity($reseller->account_limit);
                ResellerUsage::checkAdmission($reseller);
                ResellerUsage::checkAllocations($reseller, $package?->accountSnapshot());
                $account->reseller_id = $reseller->id;
            }
            $account->status = HostingAccount::STATUS_PENDING;
            $account->created_by = $request->user()->id;
            if ($package !== null) {
                $account->hosting_package_id = $package->id;
                $account->package_snapshot = $package->accountSnapshot();
                $account->php_max_children = $package->php_max_children;
                $account->request_timeout = $package->request_timeout;
                $account->open_files = $package->open_files;
            }
            if ($delegated) {
                $packageAllowsBackup = $package?->backup_enabled ?? true;
                $backupChoice = $request->boolean('backup_enabled', $packageAllowsBackup && $reseller->allows('backup'));
                abort_if($backupChoice && (! $reseller->allows('backup') || ! $packageAllowsBackup), 403);
                $account->package_snapshot = array_merge($account->package_snapshot ?? [], ['backup_enabled' => $backupChoice, 'reseller_backup_enabled' => $backupChoice]);
            }
            $account->save();
            $reseller?->record($request->user()->id, 'Provisioning queued for '.$account->username);
            if (! $delegated && $request->boolean('scheduled_backup', $package?->backup_enabled ?? false)) {
                ScheduledBackups::enroll((int) $account->id);
            }

            return $account;
        }, 3);

        if ($delegated) {
            if ($request->ajax() && $request->expectsJson()) {
                return response()->json(['url' => route('reseller.accounts.show', $account, absolute: false)], 202)
                    ->header('Cache-Control', 'no-store, private');
            }

            return to_route('reseller.accounts.show', $account)->with('status', 'Account queued for automatic provisioning.')
                ->with('show_account_setup_progress', true);
        }

        return redirect()->route('admin.hosting-accounts.show', $account)
            ->with('status', 'Account queued for automatic provisioning.');
    }

    public function show(HostingAccount $hostingAccount): View
    {
        return view('hosting-accounts-show', ['account' => $hostingAccount->load('createdBy', 'reseller', 'loginUser')]);
    }
}
