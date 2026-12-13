<?php

namespace App\Http\Controllers;

use App\Models\Reseller;
use App\ResellerUsage;
use App\Models\ResellerPackage;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ResellerLifecycleController extends Controller
{
    public function index(Request $request): View
    {
        $columns = ['name' => 'Reseller', 'accounts_count' => 'Assigned accounts', 'status' => 'Status'];
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'archived'])],
            'sort' => ['nullable', Rule::in(array_keys($columns))],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);
        $query = Reseller::query()->withCount('accounts');
        $term = trim($filters['q'] ?? '');
        if ($term !== '') {
            $query->whereRaw("name LIKE ? ESCAPE '!'", ['%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%']);
        }
        $status = $filters['status'] ?? null;
        if ($status === 'archived') {
            $query->whereNotNull('archived_at');
        } elseif ($status !== null) {
            $query->whereNull('archived_at')->where('is_active', $status === 'active');
        }
        $sort = $filters['sort'] ?? 'name';
        $direction = $filters['direction'] ?? 'asc';
        if ($sort === 'status') {
            $query->orderByRaw('CASE WHEN archived_at IS NOT NULL THEN 1 WHEN is_active = 1 THEN 0 ELSE 2 END '.$direction);
        } else {
            $query->orderBy($sort, $direction);
        }

        return view('reseller-lifecycle-index', [
            'resellers' => $query->orderBy('id')->paginate(20)->appends($filters),
            'columns' => $columns,
            'filters' => $filters,
            'sort' => $sort,
            'direction' => $direction,
        ]);
    }

    public function manage(Reseller $reseller): View
    {
        return view('reseller-lifecycle', [
            'reseller' => $reseller,
            'assigned' => $reseller->accounts()->count(),
            'usageReport' => ResellerUsage::report($reseller),
        ]);
    }

    public function save(Request $request, Reseller $reseller): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'mode' => ['required', Rule::in(['usage', 'disable', 'archive'])],
            'warning_percent' => ['required_if:mode,usage', 'nullable', 'integer', 'between:1,100'],
            'admission_guard' => ['sometimes', 'boolean'],
            'confirm_archive' => ['accepted_if:mode,archive'],
        ]);
        DB::transaction(function () use ($request, $reseller, $data): void {
            $current = Reseller::query()->lockForUpdate()->findOrFail($reseller->id);
            if ($current->archived_at !== null) {
                throw ValidationException::withMessages(['mode' => 'This reseller is already archived.']);
            }
            if ($data['mode'] === 'usage') {
                $current->usage_warning_percent = (int) $data['warning_percent'];
                $current->usage_admission_guard = $request->boolean('admission_guard');
                $event = 'Reseller usage policy updated';
            } elseif ($data['mode'] === 'disable') {
                $current->is_active = false;
                $event = 'Reseller access and new assignments disabled for offboarding';
            } else {
                if ($current->is_active || $current->reservedAccountCount(true) > 0) {
                    throw ValidationException::withMessages(['mode' => 'Disable access and wait for all account transfers to finish before archiving.']);
                }
                $current->archived_at = now();
                $event = 'Reseller archived';
            }
            $current->save();
            $current->record($request->user()->id, $event);
        }, 3);

        return $request->expectsJson()
            ? response()->json(['message' => 'Reseller updated.'])
            : to_route('admin.resellers.lifecycle', $reseller)->with('status', 'Reseller updated.');
    }

    public function package(Request $request, ResellerPackage $package): View
    {
        return view('reseller-package-assignment', [
            'package' => $package,
            'resellers' => Reseller::query()->whereNull('archived_at')->orderBy('name')->get(),
            'review' => null,
        ]);
    }

    public function previewPackage(Request $request, ResellerPackage $package): View
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'list', 'min:1', 'max:20'],
            'ids.*' => ['required', 'integer', 'distinct', 'min:1'],
        ]);
        $resellers = Reseller::query()->whereNull('archived_at')->whereKey($data['ids'])->orderBy('name')->get();
        if ($resellers->count() !== count($data['ids'])) {
            throw ValidationException::withMessages(['ids' => 'One or more resellers are unavailable.']);
        }
        $limits = $package->limits();
        $review = $resellers->map(fn (Reseller $reseller): array => [
            'reseller' => $reseller,
            'used' => $reseller->reservedAccountCount(),
        ]);
        $token = bin2hex(random_bytes(24));
        $request->session()->put('reseller_package_review', [
            'token' => $token,
            'package' => $package->id, 'limits' => $limits, 'ids' => $resellers->modelKeys(),
            'expires' => now()->addMinutes(10)->timestamp,
        ]);

        return view('reseller-package-assignment', compact('package', 'resellers', 'review', 'token'));
    }

    public function applyPackage(Request $request, ResellerPackage $package): RedirectResponse
    {
        $data = $request->validate(['confirm' => ['accepted'], 'token' => ['required', 'string', 'size:48']]);
        $review = $request->session()->get('reseller_package_review');
        if (! $review || ! hash_equals($review['token'], $data['token']) || $review['package'] !== $package->id || $review['expires'] < now()->timestamp) {
            return to_route('admin.resellers.packages.assignment', $package)->withErrors(['confirm' => 'Preview the package assignment again.']);
        }
        $request->session()->forget('reseller_package_review');
        try {
            DB::transaction(function () use ($request, $package, $review): void {
                $current = ResellerPackage::query()->sharedLock()->findOrFail($package->id);
                if ($current->limits() !== $review['limits']) {
                    throw ValidationException::withMessages(['package' => 'The package changed. Preview it again.']);
                }
                $resellers = Reseller::query()->whereNull('archived_at')->whereKey($review['ids'])->orderBy('id')->lockForUpdate()->get();
                if ($resellers->count() !== count($review['ids'])) {
                    throw ValidationException::withMessages(['ids' => 'One or more resellers are unavailable. Preview the selection again.']);
                }
                foreach ($resellers as $reseller) {
                    $reseller->ensureAccountCapacity((int) $review['limits']['account_limit'], 0);
                    $reseller->resellerPackage()->associate($current);
                    $reseller->package_limits = $review['limits'];
                    $reseller->forceFill($review['limits'])->save();
                    $reseller->record($request->user()->id, 'Reseller package reapplied: '.$current->name);
                }
            }, 3);
        } catch (ValidationException $error) {
            throw $error->redirectTo(route('admin.resellers.packages.assignment', $package));
        }

        return to_route('admin.resellers.packages.index')->with('status', 'Reseller package limits applied.');
    }
}
