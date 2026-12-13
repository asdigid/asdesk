<section class="rounded-2xl border border-slate-200 bg-white p-6">
    <h2 class="font-semibold">Reseller feature set</h2>
    <label for="hosting_feature_set_id" class="mt-4 block text-sm">Feature set</label>
    <select id="hosting_feature_set_id" name="hosting_feature_set_id" class="mt-2 rounded-lg border border-slate-300 p-2 text-sm">
        <option value="">Use reseller privileges only</option>
        @foreach ($featureSets as $featureSet)
            <option value="{{ $featureSet->id }}" @selected((string) old('hosting_feature_set_id', $package->hosting_feature_set_id) === (string) $featureSet->id)>{{ $featureSet->name }}</option>
        @endforeach
    </select>
    <p class="mt-2 text-sm text-slate-600">Applies to reseller actions on accounts using this package as soon as you save. Account resource limits follow the captured package revision.</p>
</section>
