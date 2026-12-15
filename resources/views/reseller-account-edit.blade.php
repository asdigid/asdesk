@extends('reseller-layout')
@section('title', 'Edit Account')
@section('content')
<div data-reseller-account-modal-content class="space-y-6">
<a class="underline" data-account-edit-back href="{{ route('reseller.accounts.show', $account, absolute: false) }}">← Account details</a>
<div><h1>Edit Account</h1><p>{{ $account->username }} · {{ $account->primary_domain }}</p></div>
@if ($reseller->allows('contact') && in_array($account->status, ['active', 'ssl_pending', 'suspended'], true))
    <section class="rounded-xl border bg-white p-5">
        <h2>Contact details</h2>
        <form method="POST" action="{{ route('reseller.accounts.update', $account, absolute: false) }}" class="mt-3 grid gap-4 sm:grid-cols-2">
            @csrf @method('PATCH')
            <label>Contact name<input name="contact_name" value="{{ old('contact_name', $account->contact_name) }}" maxlength="120" required></label>
            <label>Contact email<input name="contact_email" type="email" value="{{ old('contact_email', $account->contact_email) }}" maxlength="254" required></label>
            <div><button class="customer-primary">Save contact details</button></div>
        </form>
    </section>
@endif
@if ($reseller->allows('package') && in_array($account->status, ['active', 'ssl_pending'], true))
    <section class="rounded-xl border bg-white p-5">
        <h2>Hosting package</h2>
        @if ($packages->isEmpty())
            <p>No hosting packages have been approved.</p>
        @else
            <form method="POST" action="{{ route('reseller.accounts.operate', $account, absolute: false) }}" class="mt-3 flex flex-wrap items-end gap-3">
                @csrf
                <label>Package<select name="hosting_package_id" required>
                    <option value="">Choose a package</option>
                    @foreach ($packages as $package)
                        <option value="{{ $package->id }}" @selected((int) old('hosting_package_id', $account->hosting_package_id) === $package->id)>{{ $package->name }}</option>
                    @endforeach
                </select></label>
                <button name="action" value="package" class="customer-primary">Assign package</button>
            </form>
        @endif
    </section>
@endif
<a class="underline" href="{{ route('reseller.accounts.manage', $account, absolute: false) }}">Cancel</a>
</div>
@endsection
