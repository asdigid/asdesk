<?php

namespace App\Http\Controllers;

use App\Contracts\HostingAccountDirectoryProvider;
use App\HostingAccountProvisioner;
use App\Http\Requests\FilterHostingAccountsRequest;
use App\Http\Requests\StoreHostingAccountRequest;
use App\Models\HostingAccount;
use App\Models\HostingPackage;
use App\WebsitePhpDefault;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class HostingAccountController extends Controller
{
    public function index(FilterHostingAccountsRequest $request): View
    {
        $viewData = [];
        foreach (app()->tagged(HostingAccountDirectoryProvider::class) as $provider) {
            $viewData = array_replace($viewData, $provider->viewData('index'));
        }

        return view('hosting-accounts-index', array_replace([
            'accounts' => $request->ordered($request->filter(HostingAccount::query()))->paginate((int) ($request->validated('per_page') ?? 20))->withQueryString(),
            'filters' => $request->validated(),
            'packages' => HostingPackage::query()->orderBy('name')->get(['id', 'name']),
            'pendingCount' => HostingAccount::query()->where('status', HostingAccount::STATUS_PENDING)->count(),
        ], $viewData));
    }

    public function export(FilterHostingAccountsRequest $request): StreamedResponse
    {
        $query = $request->ordered($request->filter(HostingAccount::query()));
        $providers = app()->tagged(HostingAccountDirectoryProvider::class);
        $headers = ['ID', 'Username', 'Domain', 'Contact name', 'Contact email', 'Package', 'PHP', 'SSH setting', 'SSH effective', 'SSL', 'Status', 'Website path', 'Created UTC'];
        foreach ($providers as $provider) {
            $headers = array_merge($headers, $provider->exportHeaders());
            $query->with($provider->exportRelations());
        }

        return response()->streamDownload(function () use ($query, $providers, $headers): void {
            $output = fopen('php://output', 'wb');
            $safe = static function (mixed $value): string {
                $text = str_replace(["\r", "\n", "\t", "\0"], ' ', (string) $value);

                return preg_match('/\A\s*[=+\-@]/u', $text) ? "'".$text : $text;
            };
            fputcsv($output, $headers, ',', '"', '');
            foreach ($query->lazy(200) as $account) {
                $row = [$account->id, $account->username, $account->primary_domain, $account->contact_name, $account->contact_email, $account->package_snapshot['name'] ?? 'Server defaults', $account->php_version, $account->ssh_enabled ? 'Enabled' : 'Disabled', $account->status === 'suspended' ? 'Blocked' : ($account->ssh_enabled ? 'Enabled' : 'Disabled'), $account->sslLabel(), $account->statusLabel(), $account->document_root, $account->created_at?->utc()->format('Y-m-d H:i:s')];
                foreach ($providers as $provider) {
                    $row = array_merge($row, $provider->exportValues($account));
                }
                fputcsv($output, array_map($safe, $row), ',', '"', '');
            }
            fclose($output);
        }, 'asdig-accounts-'.now()->utc()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function create(): View
    {
        $viewData = [];
        foreach (app()->tagged(HostingAccountDirectoryProvider::class) as $provider) {
            $viewData = array_replace($viewData, $provider->viewData('create'));
        }

        return view('hosting-accounts-create', array_replace([
            'websitePhpDefault' => WebsitePhpDefault::version(),
            'websitePhpVersions' => WebsitePhpDefault::VERSIONS,
            'packages' => HostingPackage::query()->where('is_active', true)->orderBy('name')->get(),
        ], $viewData));
    }

    public function store(StoreHostingAccountRequest $request, HostingAccountProvisioner $provisioner): RedirectResponse|JsonResponse
    {
        $account = $provisioner->create(
            $request->validated(),
            $request->user(),
            scheduledBackup: $request->has('scheduled_backup') ? $request->boolean('scheduled_backup') : null,
        );

        if ($request->expectsJson() || $request->routeIs('asdig-api.v1.accounts.store')) {
            return response()->json([
                'data' => [
                    'account_id' => $account->id,
                    'username' => $account->username,
                    'primary_domain' => $account->primary_domain,
                    'status' => $account->status,
                    'status_url' => route('asdig-api.v1.accounts.show', ['id' => $account->id], absolute: false),
                ],
            ], 202)->header('Cache-Control', 'no-store, private');
        }

        return redirect()->route('admin.hosting-accounts.show', $account)
            ->with('status', 'Account queued for automatic provisioning.');
    }

    public function show(HostingAccount $hostingAccount): View
    {
        $relations = ['createdBy', 'loginUser'];
        foreach (app()->tagged(HostingAccountDirectoryProvider::class) as $provider) {
            $relations = array_merge($relations, $provider->exportRelations());
        }

        return view('hosting-accounts-show', ['account' => $hostingAccount->load($relations)]);
    }
}
