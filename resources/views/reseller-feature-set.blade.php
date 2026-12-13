<div>
    <label for="hosting_feature_set_id" class="block text-sm font-medium text-slate-700">Feature set</label>
    <select id="hosting_feature_set_id" name="hosting_feature_set_id" class="mt-2 w-full rounded-lg border border-slate-300 bg-white p-2 text-sm">
        <option value="">Use individual reseller privileges</option>
        @foreach ($featureSets as $featureSet)
            <option value="{{ $featureSet->id }}" @selected((string) old('hosting_feature_set_id', $reseller->hosting_feature_set_id) === (string) $featureSet->id)>{{ $featureSet->name }}</option>
        @endforeach
    </select>
    <p class="mt-2 text-xs text-slate-600">Applies to all accounts this reseller manages. <a class="text-blue-700 underline" href="{{ route('admin.hosting-feature-sets.index', absolute: false) }}">Manage feature sets</a>.</p>
</div>
