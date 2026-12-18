@extends('admin-layout')
@section('title', 'Migration')
@section('content')
    @include('migration-workspace-tabs', ['selectedMigration' => 'overview'])
    <h1 class="text-2xl font-bold">Migration</h1>
    <p class="mt-2 text-sm text-slate-600">Choose the panel that created your backup. Each importer reviews the archive before you can restore its contents.</p>

    <div class="mt-5 grid gap-4 md:grid-cols-2">
        <section class="space-y-3 rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="font-semibold">CWP Migration</h2>
            <p class="text-sm text-slate-600">Select a CWP archive already staged on the server and choose its destination account.</p>
            <a class="inline-block text-sm font-medium text-blue-700 underline" href="{{ route('admin.migration.cwp', absolute: false) }}">Open CWP importer</a>
        </section>
        <section class="space-y-3 rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="font-semibold">cPanel Migration</h2>
            <p class="text-sm text-slate-600">Upload a full cPanel backup or cpmove archive, or select one staged on the server.</p>
            <a class="inline-block text-sm font-medium text-blue-700 underline" href="{{ route('admin.migration.cpanel', absolute: false) }}">Open cPanel importer</a>
        </section>
    </div>
@endsection
