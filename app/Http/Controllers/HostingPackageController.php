<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveHostingPackageRequest;
use App\Models\HostingPackage;
use App\Models\Reseller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class HostingPackageController extends Controller
{
    public function index(): View
    {
        return view('hosting-packages-index', ['packages' => HostingPackage::query()->withCount('accounts')->orderBy('name')->orderBy('id')->paginate(20)]);
    }

    public function create(Request $request): View
    {
        $reseller = $request->routeIs('reseller.accounts.packages') ? Reseller::forLogin($request->user()) : null;
        abort_if($reseller && ! $reseller->allows('package_management'), 403);

        return view('hosting-packages-form', ['reseller' => $reseller, 'package' => new HostingPackage([
            'is_active' => true, 'process_limit' => 40, 'php_max_children' => 3, 'request_timeout' => 120,
            'open_files' => 1024, 'disk_space_mb' => 0, 'bandwidth_gb' => 0, 'domains_limit' => 1,
            'databases_limit' => 10, 'mailboxes_limit' => 10, 'ftp_accounts_limit' => 1,
            'backup_enabled' => true,
        ])]);
    }

    public function store(SaveHostingPackageRequest $request): RedirectResponse|JsonResponse
    {
        if ($request->routeIs('reseller.accounts.packages.store')) {
            DB::transaction(function () use ($request): void {
                $reseller = Reseller::forLogin($request->user(), true);
                abort_unless($reseller->allows('package_management'), 403);
                $approved = $reseller->approved_packages ?? [];
                if (count($approved) >= 100) {
                    throw ValidationException::withMessages(['name' => 'The reseller has reached the 100-package limit.']);
                }
                $package = new HostingPackage($request->validated());
                $package->owner_reseller_id = $reseller->id;
                $package->save();
                $reseller->forceFill(['approved_packages' => [...$approved, $package->id]])->save();
            });

            return $request->expectsJson() ? response()->json(['message' => 'Package created.'], 201)
                : to_route('reseller.accounts.packages')->with('status', 'Package created.');
        }

        $package = HostingPackage::query()->create($request->validated());

        if ($request->expectsJson()) {
            return response()->json([
                'id' => $package->id, 'name' => $package->name, 'active' => (bool) $package->is_active, 'php_max_children' => $package->php_max_children, 'process_limit' => $package->process_limit,
                'backup_enabled' => (bool) $package->backup_enabled,
            ], 201);
        }

        return redirect()->route('admin.hosting-packages.edit', $package)->with('status', 'Package created. It is available for new accounts when active.');
    }

    public function edit(Request $request, HostingPackage $hostingPackage): View
    {
        $reseller = $request->routeIs('reseller.accounts.packages') ? Reseller::forLogin($request->user()) : null;
        if ($reseller) {
            abort_unless((int) $hostingPackage->owner_reseller_id === $reseller->id, 404);
            abort_unless($reseller->allows('package_management'), 403);
            $hostingPackage->loadCount(['accounts' => fn ($accounts) => $accounts->where('reseller_id', $reseller->id)]);
        } else {
            $hostingPackage->loadCount('accounts');
        }

        return view('hosting-packages-form', ['package' => $hostingPackage, 'reseller' => $reseller]);
    }

    public function updateReseller(SaveHostingPackageRequest $request): RedirectResponse|JsonResponse
    {
        return $this->update($request, $request->resellerPackage());
    }

    public function update(SaveHostingPackageRequest $request, HostingPackage $hostingPackage): RedirectResponse|JsonResponse
    {
        DB::transaction(function () use ($request, $hostingPackage): void {
            $reseller = $request->routeIs('reseller.accounts.packages.update') ? Reseller::forLogin($request->user(), true) : null;
            $current = HostingPackage::query()->whereKey($hostingPackage->id)->lockForUpdate()->firstOrFail();
            if ($reseller) {
                abort_unless((int) $current->owner_reseller_id === $reseller->id, 404);
                abort_unless($reseller->allows('package_management'), 403);
            }
            $current->fill($request->validated());
            $current->revision++;
            $current->save();
        });

        if ($request->routeIs('reseller.accounts.packages.update')) {
            return $request->expectsJson() ? response()->json(['message' => 'Package updated.'])
                : to_route('reseller.accounts.packages')->with('status', 'Package updated.');
        }

        return redirect()->route('admin.hosting-packages.edit', $hostingPackage)->with('status', 'Package updated. Existing accounts keep their captured settings; new accounts use this revision.');
    }

    public function destroy(HostingPackage $hostingPackage): RedirectResponse
    {
        DB::transaction(function () use ($hostingPackage): void {
            $current = HostingPackage::query()->whereKey($hostingPackage->id)->lockForUpdate()->firstOrFail();
            if ($current->accounts()->exists()) {
                throw ValidationException::withMessages(['package' => 'This package is assigned to accounts. Deactivate it instead of deleting it.']);
            }
            $current->delete();
        });

        return redirect()->route('admin.hosting-packages.index')->with('status', 'Unused package deleted.');
    }
}
