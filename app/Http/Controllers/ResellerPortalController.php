<?php

namespace App\Http\Controllers;

use App\Models\AccountOperation;
use App\Models\HostingAccount;
use App\Models\HostingDomain;
use App\Models\Reseller;
use App\Models\User;
use App\ResellerUsage;
use App\Support\ResellerTicketQueue;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ResellerPortalController extends Controller
{
    public function index(Request $request): View
    {
        $reseller = Reseller::forLogin($request->user());

        $serverFacts = json_decode(DB::table('server_settings_states')->where('id', 1)->value('facts') ?? '{}', true);
        $accountCount = $reseller->accounts()->count();

        return view('reseller-portal', [
            'reseller' => $reseller,
            'accountCount' => $accountCount,
            'usageReport' => ResellerUsage::report($reseller),
            'remaining' => $reseller->account_limit ? max(0, $reseller->account_limit - $reseller->reservedAccountCount()) : null,
            'failedOperationCount' => $this->operations($reseller, $request->user()->id, true)->count(),
            'sslIssues' => $reseller->allows('ssl') ? $this->sslIssues($reseller, $serverFacts['ssl_workspace']['rows'] ?? []) : null,
            'awaitingReplyCount' => $reseller->allows('support') ? ResellerTicketQueue::for($reseller)->count() : null,
        ]);
    }

    public function redirectWorkspace(Request $request, string $section): RedirectResponse
    {
        Reseller::forLogin($request->user());
        $url = $section === 'support'
            ? route('reseller.support.index', absolute: false)
            : route('reseller.workspace.show', $section, absolute: false);
        $query = $request->getQueryString();

        return redirect()->to($url.($query !== null ? '?'.$query : ''), 301);
    }

    public function workspace(Request $request, string $section): View
    {
        $reseller = Reseller::forLogin($request->user());
        if (in_array($section, ['domains', 'dns'], true)) {
            return $this->domainsAndDns($request, $reseller, $section);
        }

        $data = ['reseller' => $reseller];
        $view = $section;
        if (in_array($section, ['ssl', 'ip'], true)) {
            $data['accounts'] = $reseller->accounts()->orderBy('username')->paginate(20)->withQueryString();
        }

        if ($section === 'ssl') {
            $view = 'certificates';
            $data['tab'] = $section;
            $data['label'] = strtoupper($section);
        } elseif ($section === 'ip') {
            $data['sharedIp'] = json_decode(DB::table('server_settings_states')->where('id', 1)->value('facts') ?? '{}', true)['primary_ip'] ?? null;
            $data['dedicatedIps'] = DB::table('dedicated_hosting_ips')->where('reseller_id', $reseller->id)->orderBy('address')->get();
        } elseif ($section === 'operations') {
            $data['showFailedOperations'] = $request->boolean('failed_operations');
            $data['operations'] = $this->operations($reseller, $request->user()->id, $data['showFailedOperations'])
                ->latest('id')->paginate(15, ['id', 'account_username', 'action', 'status', 'message', 'created_at'])->withQueryString();
        } elseif ($section === 'backups') {
            $data['backups'] = $reseller->allows('backup') ? AccountOperation::query()
                ->whereIn('hosting_account_id', $reseller->accounts()->select('id'))
                ->where('action', 'backup')->latest('id')->paginate(15, ['id', 'account_username', 'status', 'created_at']) : null;
        }

        return view('reseller-page-'.$view, $data);
    }

    private function domainsAndDns(Request $request, Reseller $reseller, string $section): View
    {
        abort_if($section === 'dns' && ! ($reseller->allows('dns_view') || $reseller->allows('dns_edit')), 403);

        $tab = $section === 'dns' ? 'zones' : 'domains';
        $search = trim($request->string('q')->substr(0, 253)->toString());
        $kind = $request->query('kind');
        $primary = $reseller->accounts()->selectRaw("hosting_accounts.id as id, hosting_accounts.id as account_id, primary_domain as hostname, username, 'primary' as kind, status, ssl_status");
        $additional = DB::table('hosting_domains as domains')
            ->join('hosting_accounts as accounts', 'accounts.id', '=', 'domains.hosting_account_id')
            ->where('accounts.reseller_id', $reseller->id)
            ->select('domains.id', 'accounts.id as account_id', 'domains.name as hostname', 'accounts.username', 'domains.kind', 'domains.status', 'domains.ssl_status');

        if ($tab === 'zones') {
            $primary->whereIn('status', ['active', 'ssl_pending']);
            $additional->whereIn('accounts.status', ['active', 'ssl_pending'])
                ->whereIn('domains.kind', ['addon', 'subdomain'])
                ->whereIn('domains.status', ['active', 'ssl_pending', 'dns_pending']);
        }

        $inventory = DB::query()->fromSub($primary->unionAll($additional), 'reseller_domains');
        if ($tab === 'zones') {
            $inventory->join('dns_zones', 'dns_zones.name', '=', 'reseller_domains.hostname')
                ->where('dns_zones.message', '<>', 'Zone deleted from this server.')
                ->select('reseller_domains.*');
        }

        $direction = $request->query('direction') === 'desc' ? 'desc' : 'asc';
        $size = (int) $request->query('per_page', 20);
        $entries = $inventory
            ->when($tab === 'domains' && in_array($kind, ['primary', 'addon', 'subdomain', 'alias'], true), fn ($query) => $query->where('kind', $kind))
            ->when($search !== '', fn ($query) => $query->where(fn ($match) => $match
                ->whereLike('hostname', '%'.$search.'%')->orWhereLike('username', '%'.$search.'%')))
            ->orderBy('hostname', $direction)->orderBy('account_id')
            ->paginate(in_array($size, [10, 20, 50, 100], true) ? $size : 20)->withQueryString();

        return view('reseller-page-dns', compact('reseller', 'section', 'tab', 'search', 'kind', 'direction', 'entries'));
    }

    private function operations(Reseller $reseller, int $actor, bool $failed): Builder
    {
        return AccountOperation::query()->where('requested_by', $actor)
            ->whereIn('hosting_account_id', $reseller->accounts()->select('id'))
            ->when($failed, fn ($query) => $query->where('status', 'failed')->where('created_at', '>=', now()->subDays(7)));
    }

    /** @return array{count: int, examples: Collection} */
    private function sslIssues(Reseller $reseller, array $inventory): array
    {
        $certificateAlerts = collect($inventory)
            ->filter(fn (array $row): bool => in_array($row['status'] ?? null, ['Expired', 'Expiring soon', 'Unavailable'], true))
            ->pluck('id');
        $accountIds = $certificateAlerts->filter(fn ($id): bool => is_string($id) && preg_match('/^account-[1-9][0-9]*$/D', $id))
            ->map(fn (string $id): int => (int) substr($id, 8));
        $siteIds = $certificateAlerts->filter(fn ($id): bool => is_string($id) && preg_match('/^site-[1-9][0-9]*$/D', $id))
            ->map(fn (string $id): int => (int) substr($id, 5));

        $primary = HostingAccount::query()->where('reseller_id', $reseller->id)
            ->whereIn('status', ['active', 'ssl_pending'])->where(function ($query) use ($accountIds): void {
                $query->where(fn ($pending) => $pending->where('ssl_requested', true)->where('ssl_status', '<>', 'issued'))
                    ->orWhereIntegerInRaw('id', $accountIds);
            })->selectRaw('id AS account_id, primary_domain AS hostname');

        $additional = HostingDomain::query()->whereIn('hosting_account_id', $reseller->accounts()->select('id')->whereIn('status', ['active', 'ssl_pending']))
            ->whereIn('kind', ['addon', 'subdomain'])->whereIn('status', ['active', 'ssl_pending', 'dns_pending'])
            ->where(function ($query) use ($siteIds): void {
                $query->where(fn ($pending) => $pending->where('ssl_requested', true)->where('ssl_status', '<>', 'issued'))
                    ->orWhereIntegerInRaw('id', $siteIds)
                    ->orWhere('certificate_expires_at', '<=', now('UTC')->addDays(30));
            })->selectRaw('hosting_account_id AS account_id, name AS hostname');
        $issues = DB::query()->fromSub($primary->unionAll($additional), 'ssl_issues');

        return ['count' => (clone $issues)->count(), 'examples' => $issues->orderBy('hostname')->limit(3)->get()];
    }

    public function changePassword(Request $request): RedirectResponse
    {
        Reseller::forLogin($request->user());
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:1024'],
            'password' => ['required', 'string', 'min:12', 'max:72', 'confirmed'],
        ]);
        if (strlen($data['password']) > 72 || str_contains($data['password'], chr(0))) {
            throw ValidationException::withMessages(['password' => 'Use a password of up to 72 bytes without null characters.']);
        }
        DB::transaction(function () use ($request, $data): void {
            $reseller = Reseller::forLogin($request->user(), true);
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            if (! $user->is_active || $user->is_admin || ! Hash::check($data['current_password'], $user->password)) {
                throw ValidationException::withMessages(['current_password' => 'The current password is incorrect.']);
            }
            $user->password = $data['password'];
            $user->setRememberToken(null);
            $user->save();
            $request->user()->setRawAttributes($user->getAttributes(), true);
            $reseller->record($user->id, 'Reseller changed their panel password');
        }, 3);
        $request->session()->regenerate();

        return to_route('reseller.workspace.show', 'profile')->with('status', 'Password updated.');
    }

    public function operate(Request $request, int $account, AccountOperationController $operations): RedirectResponse|JsonResponse
    {
        Reseller::forLogin($request->user());
        $data = $request->validate([
            'action' => ['required', Rule::in(['credentials', 'suspend', 'resume', 'package'])],
            'hosting_package_id' => ['exclude_unless:action,package', 'required', 'integer', Rule::exists('hosting_packages', 'id')->where('is_active', true)],
            'password' => ['exclude_unless:action,credentials', 'required', 'string', 'min:12', 'max:128', 'confirmed', 'not_regex:/[\x00-\x1F\x7F]/'],
        ]);
        $operation = DB::transaction(function () use ($request, $account, $operations, $data): AccountOperation {
            $target = HostingAccount::query()->whereKey($account)->lockForUpdate()->firstOrFail();
            $reseller = Reseller::forLogin($request->user(), true);
            abort_unless($target->reseller_id === $reseller->id, 404);
            $privilege = $data['action'] === 'resume' ? 'suspend' : $data['action'];
            abort_unless($reseller->allows($privilege), 403);
            $actor = $request->user()->id;
            if ($privilege === 'package') {
                $package = (int) $data['hosting_package_id'];
                abort_unless(in_array($package, $reseller->approved_packages ?? [], true), 403);
                $operation = $operations->enqueueDelegatedPackage($target, $package, $actor);
            } else {
                $operation = $operations->enqueueDelegatedOperation($target, $data['action'], $data['password'] ?? null, $actor);
            }
            $reseller->record($actor, ucfirst($data['action']).' queued for '.$target->username);

            return $operation;
        }, 3);

        if ($request->expectsJson()) {
            return $operations->resellerQueuedResponse($operation);
        }

        return to_route($data['action'] === 'package' ? 'reseller.accounts.show' : 'reseller.accounts.manage', $account)
            ->with('status', 'Account operation queued.');
    }
}
