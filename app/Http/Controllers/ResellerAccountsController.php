<?php

namespace App\Http\Controllers;

use App\Http\Requests\FilterHostingAccountsRequest;
use App\Models\AccountOperation;
use App\Models\HostingAccount;
use App\Models\HostingPackage;
use App\Models\Reseller;
use App\PanelFeatureSettings;
use App\WebsitePhpDefault;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ResellerAccountsController extends Controller
{
    public function index(FilterHostingAccountsRequest $request): View
    {
        $reseller = Reseller::forLogin($request->user());
        $accounts = HostingAccount::query()->whereBelongsTo($reseller);
        $pendingCount = (clone $accounts)->where('status', HostingAccount::STATUS_PENDING)->count();
        $packages = HostingPackage::query()->whereIn('id', (clone $accounts)->select('hosting_package_id'))->orderBy('name')->get(['id', 'name']);

        return view('hosting-accounts-index', [
            'isResellerList' => true,
            'reseller' => $reseller,
            'canCreateAccount' => PanelFeatureSettings::resellerNavigation()['create'] && $reseller->allows('create'),
            'accounts' => $request->ordered($request->filter($accounts))->paginate((int) ($request->validated('per_page') ?? 20))->withQueryString(),
            'filters' => $request->validated(),
            'packages' => $packages,
            'pendingCount' => $pendingCount,
        ]);
    }

    public function create(Request $request): View
    {
        $reseller = Reseller::forLogin($request->user());

        return view('reseller-page-create', [
            'reseller' => $reseller, 'packages' => $this->approvedPackages($reseller),
            'remaining' => $reseller->account_limit ? max(0, $reseller->account_limit - $reseller->reservedAccountCount()) : null,
            'websitePhpDefault' => WebsitePhpDefault::version(),
            'websitePhpVersions' => $reseller->allows('php_version') ? WebsitePhpDefault::availableVersions() : [],
        ]);
    }

    public function packages(Request $request, HostingPackageController $editor): View
    {
        $reseller = Reseller::forLogin($request->user());

        if ($request->query->has('edit')) {
            $id = filter_var($request->query('edit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            abort_unless($id, 404);

            return $editor->edit($request, HostingPackage::query()->where('owner_reseller_id', $reseller->id)->findOrFail($id));
        }
        if ($request->query('create') === '1') {
            return $editor->create($request);
        }

        $filters = $request->validate(['q' => ['nullable', 'string', 'max:80']]);
        $search = trim($filters['q'] ?? '');
        $packages = HostingPackage::query()
            ->where(fn ($query) => $query->where('owner_reseller_id', $reseller->id)->orWhere(fn ($approved) => $approved
                ->whereNull('owner_reseller_id')->where('is_active', true)->whereIn('id', $reseller->approved_packages ?? [])))
            ->when($search !== '', fn ($query) => $query->where('name', 'like', '%'.$search.'%'))
            ->withCount(['accounts' => fn ($accounts) => $accounts->where('reseller_id', $reseller->id)])
            ->orderBy('name')->orderBy('id')->paginate(20)->withQueryString();

        return view('reseller-page-packages', compact('reseller', 'packages', 'search'));
    }

    public function show(Request $request, int $account, CreationProgressController $progress, AccountDialogController $dialogs): View|JsonResponse
    {
        $reseller = Reseller::forLogin($request->user());
        $account = $reseller->accounts()->findOrFail($account);
        if ($request->expectsJson()) {
            if ($request->query->has('operation')) {
                $operationId = $request->validate(['operation' => ['required', 'integer', 'min:1']])['operation'];
                $operation = AccountOperation::query()->where('hosting_account_id', $account->id)
                    ->where('requested_by', $request->user()->id)->whereIn('action', ['edit', 'credentials', 'suspend', 'resume', 'backup', 'ssl'])
                    ->findOrFail($operationId);

                return $dialogs->operationProgress($operation, $account);
            }

            return $progress->resellerAccount($account);
        }

        $operations = AccountOperation::query()->where('hosting_account_id', $account->id)->where('requested_by', $request->user()->id)
            ->latest('id')->limit(10)->get(['id', 'action', 'status', 'created_at']);

        return view('reseller-account-show', compact('reseller', 'account', 'operations'));
    }

    public function manage(Request $request, int $account): View
    {
        $reseller = Reseller::forLogin($request->user());
        $account = $reseller->accounts()->findOrFail($account);

        return view('reseller-account-manage', ['reseller' => $reseller, 'account' => $account]);
    }

    public function edit(Request $request, int $account): View
    {
        $reseller = Reseller::forLogin($request->user());
        $account = $reseller->accounts()->findOrFail($account);
        abort_unless($reseller->allows('contact') || $reseller->allows('package'), 403);

        return view('reseller-account-edit', ['reseller' => $reseller, 'account' => $account, 'packages' => $this->approvedPackages($reseller)]);
    }

    public function update(Request $request, int $account, AccountOperationController $operations): RedirectResponse|JsonResponse
    {
        $contact = $request->validate([
            'contact_name' => ['required', 'string', 'max:120', 'not_regex:/[\x00-\x1F\x7F]/'],
            'contact_email' => ['required', 'email', 'max:254'],
        ]);

        $operation = DB::transaction(function () use ($request, $account, $operations, $contact): AccountOperation {
            $target = HostingAccount::query()->lockForUpdate()->findOrFail($account);
            $reseller = Reseller::forLogin($request->user(), true);
            abort_unless($target->reseller_id === $reseller->id, 404);
            abort_unless($reseller->allows('contact'), 403);

            $operation = $operations->enqueueDelegatedContact($target, $contact, $request->user()->id);
            $reseller->record($request->user()->id, 'Contact update queued for '.$target->username);

            return $operation;
        }, 3);

        return $request->expectsJson() ? $operations->resellerQueuedResponse($operation)
            : to_route('reseller.accounts.show', $account)->with('status', 'Contact update queued.');
    }

    /** @return Collection<int, HostingPackage> */
    private function approvedPackages(Reseller $reseller): Collection
    {
        return HostingPackage::query()->whereIn('id', $reseller->approved_packages ?? [])->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('owner_reseller_id')->orWhere('owner_reseller_id', $reseller->id))->orderBy('name')->get();
    }
}
