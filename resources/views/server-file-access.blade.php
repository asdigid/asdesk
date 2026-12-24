@extends('admin-layout')
@section('title', 'Server mode verification')
@section('content')
@fragment('verification')
<section data-server-verification class="mx-auto max-w-xl space-y-4 rounded-xl border border-slate-200 p-5">
    <h1 class="text-lg font-semibold">Server mode verification</h1>
    @if ($error)
        <p role="alert" class="text-sm text-red-700">{{ $error }}</p>
    @endif
    @if ($state === 'enroll')
        <p class="text-sm">Set up your Admin authenticator in ASDesk Settings before unlocking Server mode.</p>
        <a href="{{ route('admin.asdig-settings.index', ['section' => 'security'], absolute: false) }}" class="text-sm text-blue-700">Open Security settings</a>
    @elseif ($state === 'verify')
        @if ($requiresCode)
        <p class="text-sm">Use the same authenticator as Admin Login. If you just verified, wait for the next code.</p>
        @endif
        <form method="POST" action="{{ route('admin.file-workspace.server-verify', absolute: false) }}" class="space-y-3">
            @csrf
            <label class="block text-sm">ASDesk administrator password
                <input type="password" name="password" autocomplete="current-password" required class="mt-1 block w-full rounded border border-slate-300 p-2">
            </label>
            @if ($requiresCode)
            <label class="block text-sm">Admin authenticator or recovery code
                <input name="code" autocomplete="one-time-code" maxlength="64" required class="mt-1 block w-full rounded border border-slate-300 p-2">
            </label>
            @endif
            <label class="block text-sm">Server mode duration
                <select name="duration_minutes" class="mt-1 block w-full rounded border border-slate-300 p-2">
                    @foreach ($durations as $duration)
                        <option value="{{ $duration }}" @selected($minutes === $duration)>{{ $duration }} minutes</option>
                    @endforeach
                </select>
            </label>
            <button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Unlock Server mode</button>
        </form>
    @else
        <a data-server-verification-next href="{{ route('admin.file-workspace.server-access', absolute: false) }}" class="text-sm text-blue-700">Return to verification</a>
    @endif
</section>
@endfragment
<a href="{{ route('admin.file-workspace.explorer') }}" class="mx-auto mt-3 block max-w-xl text-sm text-blue-700">Open Normal mode</a>
@endsection
