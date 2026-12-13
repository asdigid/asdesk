<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveHostingPackageRequest;
use App\Models\HostingPackage;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class HostingPackageController extends Controller
{
    public function index(): View
    {
        return view('hosting-packages-index', ['packages' => HostingPackage::query()->withCount('accounts')->orderBy('name')->orderBy('id')->paginate(20)]);
    }

    public function create(): View
    {
        return view('hosting-packages-form', ['package' => new HostingPackage([
            'is_active' => true, 'process_limit' => 40, 'php_max_children' => 3, 'request_timeout' => 120,
            'open_files' => 1024, 'disk_space_mb' => 0, 'bandwidth_gb' => 0, 'domains_limit' => 1,
            'databases_limit' => 10, 'mailboxes_limit' => 10, 'ftp_accounts_limit' => 1,
            'backup_enabled' => true,
        ])]);
    }

    public function store(SaveHostingPackageRequest $request): RedirectResponse|JsonResponse
    {
        $package = HostingPackage::query()->create($request->validated());

        if ($request->expectsJson()) {
            return response()->json([
                'id' => $package->id, 'name' => $package->name, 'active' => (bool) $package->is_active, 'php_max_children' => $package->php_max_children, 'process_limit' => $package->process_limit,
                'backup_enabled' => (bool) $package->backup_enabled,
            ], 201);
        }

        return redirect()->route('admin.hosting-packages.edit', $package)->with('status', 'Package created. It is available for new accounts when active.');
    }

    public function edit(HostingPackage $hostingPackage): View
    {
        return view('hosting-packages-form', ['package' => $hostingPackage->loadCount('accounts')]);
    }

    public function update(SaveHostingPackageRequest $request, HostingPackage $hostingPackage): RedirectResponse
    {
        DB::transaction(function () use ($request, $hostingPackage): void {
            $current = HostingPackage::query()->whereKey($hostingPackage->id)->lockForUpdate()->firstOrFail();
            $current->fill($request->validated());
            $current->revision++;
            $current->save();
        });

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
