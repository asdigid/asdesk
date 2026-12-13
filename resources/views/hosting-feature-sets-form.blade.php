@extends('admin-layout')
@section('title', $featureSet->exists ? 'Edit Feature Set' : 'Create Feature Set')
@section('content')
<h1 class="text-2xl font-semibold">{{ $featureSet->exists ? 'Edit Feature Set' : 'Create Feature Set' }}</h1>
<p class="mt-2 text-sm text-slate-600">An assigned feature set controls the reseller’s actions across all their hosting accounts. Resellers without a set use their individual privileges.</p>
@if (session('status'))
    <p role="status" class="mt-4 text-sm text-emerald-800">{{ session('status') }}</p>
@endif
@if ($errors->any())
    <ul role="alert" class="mt-4 list-inside list-disc text-sm text-red-800">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
@endif
<form class="mt-6 space-y-4 rounded-xl border border-slate-200 bg-white p-6" method="post" action="{{ $featureSet->exists ? route('admin.hosting-feature-sets.update', $featureSet, absolute: false) : route('admin.hosting-feature-sets.store', absolute: false) }}">
    @csrf
    @if ($featureSet->exists)
        @method('PATCH')
    @endif
    <label class="block text-sm">Name <input class="mt-2 block w-full rounded-lg border border-slate-300 p-2" name="name" value="{{ old('name', $featureSet->name) }}" maxlength="80" required></label>
    <fieldset class="space-y-2">
        <legend class="mb-2 font-semibold">Allowed actions</legend>
        @foreach (\App\Models\HostingFeatureSet::CAPABILITIES as $key => $label)
            <label class="block text-sm"><input type="checkbox" name="capabilities[]" value="{{ $key }}" @checked(in_array($key, (array) old('capabilities', $errors->any() ? [] : $featureSet->capabilities), true))> {{ $label }}</label>
        @endforeach
    </fieldset>
    <button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Save feature set</button>
    <a class="ml-3 text-sm text-blue-700 underline" href="{{ route('admin.hosting-feature-sets.index', absolute: false) }}">Back to feature sets</a>
</form>
@if ($featureSet->exists)
    <form class="mt-6" method="post" action="{{ route('admin.hosting-feature-sets.destroy', $featureSet, absolute: false) }}">
        @csrf
        @method('DELETE')
        <button class="rounded-lg border border-red-200 px-4 py-2 text-sm text-red-800">Delete feature set</button>
    </form>
@endif
@endsection
