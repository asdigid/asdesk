<?php

namespace App\Http\Controllers;

use App\Models\AccountOperation;
use App\Models\HostingAccount;
use App\Models\HostingPackage;
use App\Models\Reseller;
use App\ResellerUsage;
use App\WebsitePhpDefault;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ResellerAccountsController extends Controller
{
    private const STATES = [
        'pending' => 'Pending',
        'provisioning' => 'Provisioning',
        'active' => 'Active',
        'ssl_pending' => 'SSL pending',
        'suspended' => 'Suspended',
        'failed' => 'Failed',
    ];

    public function index(Request $request): View
    {
        $reseller = Reseller::forLogin($request->user());
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:120'], 'status' => ['nullable', Rule::in(array_keys(self::STATES))]]);
        $search = trim($filters['q'] ?? '');
        $status = $filters['status'] ?? null;
        $accounts = $reseller->accounts()
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $matches) => $matches
                ->where('username', 'like', '%'.$search.'%')->orWhere('primary_domain', 'like', '%'.$search.'%')))
            ->when($status, fn (Builder $query) => $query->where('status', $status))
            ->orderBy('username')->paginate(20)->withQueryString();

        return view('reseller-accounts-index', [
            'reseller' => $reseller, 'accounts' => $accounts, 'search' => $search, 'status' => $status,
            'states' => self::STATES, 'usageReport' => ResellerUsage::report($reseller),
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

    public function packages(Request $request): View
    {
        $reseller = Reseller::forLogin($request->user());

        return view('reseller-page-packages', ['reseller' => $reseller, 'packages' => $this->approvedPackages($reseller)]);
    }

    public function show(Request $request, int $account, CreationProgressController $progress): View|JsonResponse
    {
        $reseller = Reseller::forLogin($request->user());
        $account = $reseller->accounts()->findOrFail($account);
        if ($request->expectsJson()) {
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

    public function update(Request $request, int $account, AccountOperationController $operations): RedirectResponse
    {
        $contact = $request->validate([
            'contact_name' => ['required', 'string', 'max:120', 'not_regex:/[\x00-\x1F\x7F]/'],
            'contact_email' => ['required', 'email', 'max:254'],
        ]);

        DB::transaction(function () use ($request, $account, $operations, $contact): void {
            $target = HostingAccount::query()->lockForUpdate()->findOrFail($account);
            $reseller = Reseller::forLogin($request->user(), true);
            abort_unless($target->reseller_id === $reseller->id, 404);
            abort_unless($reseller->allows('contact'), 403);

            $operations->enqueueDelegatedContact($target, $contact, $request->user()->id);
            $reseller->record($request->user()->id, 'Contact update queued for '.$target->username);
        }, 3);

        return to_route('reseller.accounts.show', $account)->with('status', 'Contact update queued.');
    }

    /** @return Collection<int, HostingPackage> */
    private function approvedPackages(Reseller $reseller): Collection
    {
        return HostingPackage::query()->whereIn('id', $reseller->approved_packages ?? [])->where('is_active', true)->orderBy('name')->get();
    }
}
