@extends('admin-layout')
@section('title', 'Reseller Usage and Offboarding')
@section('content')
<div class="space-y-5 text-sm">
    <a data-reseller-lifecycle-link href="{{ route('admin.resellers.lifecycle.index') }}" class="text-blue-700 underline">Back to Usage &amp; Offboarding</a>
    <div data-reseller-modal-content class="space-y-5 text-sm">
    <h1 class="text-2xl font-semibold">Usage policy and offboarding</h1>
    <p class="text-sm text-slate-600">{{ $reseller->name }}</p>
    @include('reseller-usage-report')
    @if (session('status'))<p role="status" class="text-green-800">{{ session('status') }}</p>@endif
    @if ($errors->any())<p role="alert" class="text-red-800">{{ $errors->first() }}</p>@endif
    @if ($reseller->archived_at)
        <p>Archived {{ $reseller->archived_at->utc()->format('Y-m-d H:i') }} UTC.</p>
    @else
        <form method="post" action="{{ route('admin.resellers.lifecycle.save', $reseller) }}" class="space-y-3 rounded-xl border bg-white p-5">
            @csrf<input type="hidden" name="mode" value="usage">
            <h2 class="text-base font-semibold">Usage policy</h2>
            <label class="block">Warning threshold (%)
                <input name="warning_percent" type="number" min="1" max="100" value="{{ old('warning_percent', $reseller->usage_warning_percent) }}" required class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
            </label>
            <label class="block"><input type="checkbox" name="admission_guard" value="1" @checked($reseller->usage_admission_guard)> Block new assignments and incoming transfers when a measured allowance is reached or readings are incomplete</label>
            <p class="text-sm text-slate-600">The guard checks account admission. Existing disk writes and network traffic continue under the server’s current configuration.</p>
            <button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Save usage policy</button>
        </form>
        <section class="space-y-4 rounded-xl border bg-white p-5">
            <h2 class="text-base font-semibold">Offboarding</h2>
            <ol class="list-decimal space-y-4 pl-5">
                <li>
                    @if ($reseller->is_active)
                        <form method="post" action="{{ route('admin.resellers.lifecycle.save', $reseller) }}">
                            @csrf<input type="hidden" name="mode" value="disable">
                            <button class="text-blue-700 underline">Disable sign-in and new assignments</button>
                        </form>
                    @else
                        Sign-in and new assignments disabled.
                    @endif
                </li>
                <li><a href="{{ route('admin.resellers.ownership', ['owner' => $reseller->id]) }}" class="text-blue-700 underline">Transfer remaining accounts</a> · {{ $assigned }} assigned</li>
                <li>
                    <form method="post" action="{{ route('admin.resellers.lifecycle.save', $reseller) }}" class="space-y-2">
                        @csrf<input type="hidden" name="mode" value="archive">
                        <label class="block"><input name="confirm_archive" type="checkbox" value="1" required> Archive this reseller and retain its activity history</label>
                        <button @disabled($reseller->is_active || $assigned > 0) class="rounded-lg border px-4 py-2 text-sm disabled:opacity-50">Archive reseller</button>
                    </form>
                </li>
            </ol>
        </section>
    @endif
    </div>
</div>
@endsection
