@extends('admin-layout')
@section('title', 'Feature Sets')
@section('content')
<div class="mb-6 flex flex-wrap items-center justify-between gap-4">
    <div><h1 class="text-2xl font-semibold">Feature Sets</h1><p class="mt-2 text-sm text-slate-600">Create reusable permission profiles for reseller accounts.</p></div>
    <a class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white" href="{{ route('admin.hosting-feature-sets.create', absolute: false) }}">Create feature set</a>
</div>
@if (session('status'))
    <p role="status" class="mb-4 text-sm text-emerald-800">{{ session('status') }}</p>
@endif
<div class="overflow-auto rounded-xl border border-slate-200 bg-white">
    <table class="w-full text-left text-sm">
        <thead class="border-b border-slate-200 bg-slate-50"><tr><th class="p-4">Name</th><th class="p-4">Allowed actions</th><th class="p-4">Resellers</th></tr></thead>
        <tbody>
            @forelse ($featureSets as $featureSet)
                <tr class="border-b border-slate-200">
                    <td class="p-4"><a class="font-semibold text-blue-700 underline" href="{{ route('admin.hosting-feature-sets.edit', $featureSet, absolute: false) }}">{{ $featureSet->name }}</a></td>
                    <td class="p-4">{{ implode(', ', array_intersect_key(\App\Models\HostingFeatureSet::CAPABILITIES, array_flip($featureSet->capabilities))) ?: 'None' }}</td>
                    <td class="p-4">{{ $featureSet->resellers_count }}</td>
                </tr>
            @empty
                <tr><td colspan="3" class="p-4 text-slate-600">No feature sets have been created.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
<div class="mt-4">{{ $featureSets->links() }}</div>
@endsection
