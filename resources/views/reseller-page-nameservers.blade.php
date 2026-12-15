@extends('reseller-layout')
@section('title', 'Nameservers')
@section('content')
<section id="nameservers">
        <h2>{{ \App\AdminAppearance::text('Nameservers') }}</h2>
        <p class="mb-3">Defaults for new accounts. Register glue records at your registrar if the nameserver is inside the domain it serves.</p>
        @if ($reseller->allows('nameservers'))
            <form method="POST" action="{{ route('reseller.nameservers.save') }}" class="flex flex-wrap items-end gap-3">
                @csrf
                <label>Primary <input class="block" name="ns1" maxlength="253" value="{{ old('ns1', $reseller->nameservers[0] ?? '') }}"></label>
                <label>Secondary <input class="block" name="ns2" maxlength="253" value="{{ old('ns2', $reseller->nameservers[1] ?? '') }}"></label>
                <button>Save nameservers</button>
            </form>
        @else
            <p>{{ $reseller->nameservers ? implode(' · ', $reseller->nameservers) : 'Server defaults' }}</p>
        @endif
    </section>
@endsection
