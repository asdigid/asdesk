@extends('reseller-layout')
@section('title', 'Create Account')
@section('content')
<div data-reseller-account-modal-content class="space-y-6">
    @if (! $reseller->allows('create') || $remaining === 0)
        <section class="rounded-xl border bg-white p-5">
            <h1>Create Account</h1>
            <p>{{ $remaining === 0 && $reseller->allows('create') ? 'All account slots are in use.' : 'Ask Admin to enable hosting account creation for this reseller.' }}</p>
        </section>
    @else
        @include('hosting-account-create-form', ['isResellerCreate' => true])
    @endif
</div>
@endsection
