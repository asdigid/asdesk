<?php

namespace App\Http\Controllers;

use App\Models\ResellerPackage;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ResellerPackageController extends Controller
{
    public function index(Request $request): View
    {
        $columns = ['name' => 'Package'];
        foreach (ResellerPackage::LIMITS as $field => [$label]) {
            $columns[$field] = $label;
        }
        $input = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'edit' => ['nullable', 'integer', 'min:1'],
            'sort' => ['nullable', Rule::in(array_keys($columns))],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);
        $sort = $input['sort'] ?? 'name';
        $direction = $input['direction'] ?? 'asc';
        $packages = ResellerPackage::query();
        $term = trim($input['q'] ?? '');
        if ($term !== '') {
            $packages->whereRaw("name LIKE ? ESCAPE '!'", ['%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%']);
        }
        if ($sort === 'name') {
            $packages->orderBy('name', $direction);
        } else {
            $packages->orderByRaw("COALESCE(CAST(JSON_EXTRACT(settings, ?) AS DECIMAL(20, 0)), 0) ".$direction, ['$.'.$sort]);
        }

        return view('reseller-packages', [
            'packages' => $packages->orderBy('id')->paginate(20)->appends($input),
            'columns' => $columns,
            'q' => $input['q'] ?? '',
            'sort' => $sort,
            'direction' => $direction,
            'editing' => isset($input['edit']) ? ResellerPackage::query()->findOrFail($input['edit']) : null,
        ]);
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        return $this->save($request, new ResellerPackage);
    }

    public function update(Request $request, ResellerPackage $package): RedirectResponse|JsonResponse
    {
        return $this->save($request, $package);
    }

    private function save(Request $request, ResellerPackage $package): RedirectResponse|JsonResponse
    {
        $rules = ['name' => ['required', 'string', 'max:120', Rule::unique('reseller_presets', 'name')->ignore($package->id)]];
        foreach (ResellerPackage::LIMITS as $field => [, $maximum]) {
            $rules[$field] = ['required', 'integer', 'between:0,'.$maximum];
        }
        $input = $request->validate($rules);
        DB::transaction(function () use ($package, $input): void {
            $current = $package->exists ? ResellerPackage::query()->lockForUpdate()->findOrFail($package->id) : $package;
            $current->name = $input['name'];
            $current->settings = array_replace($current->settings ?? [], array_map('intval', array_intersect_key($input, ResellerPackage::LIMITS)));
            $current->save();
        }, 3);

        return $request->expectsJson()
            ? response()->json(['message' => 'Reseller package saved.'])
            : to_route('admin.resellers.packages.index')->with('status', 'Reseller package saved.');
    }
}
