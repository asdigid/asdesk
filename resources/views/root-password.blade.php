@extends('admin-layout')
@section('title', 'Root Password')
@section('content')
<div class="max-w-3xl">
    <h1 class="text-2xl font-semibold">Change Root Password</h1>
    <p class="mt-2 text-sm text-slate-500">Enter the current Linux root password and choose a new one.</p>
    @if (session('status'))
        <p role="status" class="mt-4 rounded-lg bg-emerald-50 p-4 text-sm text-emerald-800">{{ session('status') }}</p>
    @endif
    @if ($errors->any())
        <ul role="alert" class="mt-4 list-inside list-disc rounded-lg bg-red-50 p-4 text-sm text-red-800">
            @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
        </ul>
    @endif
    <section class="mt-6 rounded-xl border border-slate-200 bg-white p-6">
        <form data-password-fields method="post" action="{{ route('admin.root-password.apply', absolute: false) }}" class="space-y-4">
            @csrf
            @foreach ([
                ['current_password', 'Current Linux root password', 'current-password'],
                ['password', 'New Linux root password', 'new-password'],
                ['password_confirmation', 'Confirm new password', 'new-password'],
            ] as [$field, $label, $autocomplete])
                <div>
                    <label for="root-{{ $field }}" class="block text-sm">{{ $label }}</label>
                    <div class="mt-1">
                        <input data-password-reveal-field id="root-{{ $field }}" type="password" name="{{ $field }}" autocomplete="{{ $autocomplete }}"
                            @if ($field !== 'current_password') minlength="12" @endif
                            required class="w-full rounded-lg border border-slate-300 p-2">
                    </div>
                </div>
            @endforeach
            <label class="flex items-center gap-2 text-sm">
                <input type="checkbox" data-password-reveal-all autocomplete="off"
                    aria-controls="root-current_password root-password root-password_confirmation" class="rounded border-slate-300">
                Show all passwords
            </label>
            <p class="text-sm text-slate-600">Use at least 12 characters. After changing the password, verify administrative access separately.</p>
            <button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Change Root Password</button>
        </form>
    </section>
    <section class="mt-6 rounded-xl border border-slate-200 bg-white p-6">
        <h2 class="font-semibold">Terminal procedure</h2>
        <ol class="mt-4 list-decimal space-y-4 pl-5 text-sm text-slate-700">
            <li>Confirm that you can open the provider console or sign in with an account that has sudo access. Keep your current administrative session open.</li>
            <li>
                Run this command as root and follow the interactive prompts.
                <pre class="mt-2 overflow-x-auto rounded-lg bg-slate-100 p-3"><code>clear
passwd root</code></pre>
                <p class="mt-2">From an account with sudo access, use <code>sudo passwd root</code>.</p>
            </li>
            <li>Verify administrative access in a separate session before closing your current session. Use the provider console if SSH password login is disabled.</li>
        </ol>
    </section>
    <section class="mt-6 rounded-xl border border-slate-200 bg-white p-6">
        <h2 class="font-semibold">Forgot the root password?</h2>
        <p class="mt-2 text-sm text-slate-700">Sign in to your hosting provider’s server control panel and select your server. Look for a root password reset option or follow the provider’s recovery instructions.</p>
        <p class="mt-2 text-sm text-slate-700">If the reset option is unavailable or you cannot sign in, contact your hosting provider’s support team for help resetting the root password.</p>
    </section>
    <p class="mt-4 text-sm text-slate-500">The Linux root password and ASDesk administrator password are separate.</p>
</div>
@endsection
