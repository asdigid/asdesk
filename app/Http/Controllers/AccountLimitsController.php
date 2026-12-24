<?php

namespace App\Http\Controllers;

use App\Contracts\HostingAccountLimitsExtension;
use App\Models\HostingAccount;
use App\Models\HostingDomain;
use App\Models\MailResource;
use App\Models\SqlDatabase;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class AccountLimitsController extends Controller
{
    public function __invoke(Request $request): View
    {
        $filters = $request->validate([
            'account' => ['nullable', 'integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $query = HostingAccount::query();
        $extensions = app()->tagged(HostingAccountLimitsExtension::class);
        foreach ($extensions as $extension) {
            $extension->prepare($query);
        }

        $accounts = $query
            ->addSelect([
                'additional_domains' => HostingDomain::query()->selectRaw('count(*)')
                    ->whereColumn('hosting_domains.hosting_account_id', 'hosting_accounts.id'),
                'database_count' => SqlDatabase::query()->selectRaw('count(*)')
                    ->whereColumn('sql_databases.hosting_account_id', 'hosting_accounts.id')
                    ->where('managed', true)->where('present', true),
                'mailbox_count' => MailResource::query()->selectRaw('count(*)')
                    ->whereColumn('mail_resources.hosting_account_id', 'hosting_accounts.id')
                    ->where('kind', 'mailbox')->where('managed', true)->where('present', true),
            ])
            ->when(isset($filters['account']), fn ($query) => $query->whereKey($filters['account']))
            ->when(isset($filters['search']), function ($query) use ($filters): void {
                $pattern = '%'.$filters['search'].'%';
                $query->where(fn ($search) => $search->whereLike('username', $pattern)->orWhereLike('primary_domain', $pattern));
            })
            ->orderBy('username')->orderBy('id')->paginate(20)->withQueryString();

        return view('account-limits', [
            'accounts' => $accounts,
            'filtered' => isset($filters['account']) || isset($filters['search']),
            'search' => $filters['search'] ?? '',
            'accountLimitExtensions' => $extensions,
        ]);
    }
}
