<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveHostingFeatureSetRequest;
use App\Models\HostingFeatureSet;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class HostingFeatureSetController extends Controller
{
    public function index(): View
    {
        return view('hosting-feature-sets-index', [
            'featureSets' => HostingFeatureSet::query()->withCount('resellers')->orderBy('name')->paginate(20),
        ]);
    }

    public function create(): View
    {
        return view('hosting-feature-sets-form', ['featureSet' => new HostingFeatureSet(['capabilities' => []])]);
    }

    public function store(SaveHostingFeatureSetRequest $request): RedirectResponse
    {
        $featureSet = HostingFeatureSet::query()->create($request->validated() + ['capabilities' => []]);

        return to_route('admin.hosting-feature-sets.edit', $featureSet)->with('status', 'Feature set created.');
    }

    public function edit(HostingFeatureSet $hostingFeatureSet): View
    {
        return view('hosting-feature-sets-form', ['featureSet' => $hostingFeatureSet]);
    }

    public function update(SaveHostingFeatureSetRequest $request, HostingFeatureSet $hostingFeatureSet): RedirectResponse
    {
        $hostingFeatureSet->update($request->validated() + ['capabilities' => []]);

        return to_route('admin.hosting-feature-sets.edit', $hostingFeatureSet)->with('status', 'Feature set updated.');
    }

    public function destroy(HostingFeatureSet $hostingFeatureSet): RedirectResponse
    {
        DB::transaction(function () use ($hostingFeatureSet): void {
            $current = HostingFeatureSet::query()->lockForUpdate()->findOrFail($hostingFeatureSet->id);
            if ($current->resellers()->exists()) {
                throw ValidationException::withMessages(['feature_set' => 'Remove this feature set from its resellers before deleting it.']);
            }
            $current->delete();
        }, 3);

        return to_route('admin.hosting-feature-sets.index')->with('status', 'Feature set deleted.');
    }
}
