@extends('reseller-layout')
@section('title', 'Account Settings')
@section('content')
<section id="profile" class="rounded-xl border bg-white p-5">
        <h2 class="font-semibold">{{ \App\AdminAppearance::text('Account Settings') }}</h2>
        <p class="mb-3 text-sm">Panel sign-in email · {{ request()->user()->email }}</p>
        <h3 class="font-semibold">{{ \App\AdminAppearance::text('Change panel password') }}</h3>
        <form method="post" action="{{ route('reseller.password.update') }}" class="mt-3 grid gap-3 sm:grid-cols-2">
            @csrf
            <label>Current password<input type="password" name="current_password" autocomplete="current-password" required class="block w-full rounded border p-2"></label>
            <label>New password<input type="password" name="password" autocomplete="new-password" minlength="12" maxlength="72" required class="block w-full rounded border p-2"></label>
            <label>Confirm new password<input type="password" name="password_confirmation" autocomplete="new-password" required class="block w-full rounded border p-2"></label>
            <div class="self-end"><button class="rounded-lg bg-blue-600 px-4 py-2 text-white">Update password</button></div>
        </form>
    </section>
@endsection
