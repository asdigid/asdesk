@extends('admin-layout')
@section('title', 'Set up authenticator')
@section('content')
<section class="max-w-xl rounded-xl border border-slate-200 bg-white p-5">
    <h1 class="text-xl font-semibold">Set up authenticator</h1>
    @isset($recoveryCodes)
        <p class="my-3 text-sm">Save these recovery codes now. Each code works once.</p>
        <ul class="grid grid-cols-2 gap-2 font-mono">
            @foreach ($recoveryCodes as $code)
                <li>{{ $code }}</li>
            @endforeach
        </ul>
    @else
        <p class="my-3 text-sm">Add a time-based account in your authenticator app with this setup key, then enter the six-digit code.</p>
        <code class="break-all font-mono">{{ $setupKey }}</code>
        @isset($setupError)
            <p role="alert" class="mt-3 text-sm text-red-700">{{ $setupError }}</p>
        @endisset
        <form method="post" action="{{ route('admin.mfa.enroll', absolute: false) }}" class="mt-4 space-y-3">
            @csrf
            <input type="hidden" name="action" value="enable">
            <label class="block text-sm">Current password
                <input name="current_password" type="password" required autocomplete="current-password" class="block rounded border border-slate-300 p-2">
            </label>
            <label class="block text-sm">Authenticator code
                <input name="code" type="text" inputmode="numeric" maxlength="6" required autocomplete="one-time-code" class="block rounded border border-slate-300 p-2">
            </label>
            <button class="rounded bg-blue-700 px-3 py-2 text-sm text-white">Confirm enrollment</button>
        </form>
    @endisset
    <a class="mt-4 inline-block text-sm text-blue-700" href="{{ route('admin.asdig-settings.index', ['section' => 'security'], absolute: false) }}">Back to Security</a>
</section>
@endsection
