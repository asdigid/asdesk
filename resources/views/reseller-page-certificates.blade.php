@extends('reseller-layout')
@section('title', $label)
@section('content')
<section id="{{ $tab }}">
            <h2>{{ $label }}</h2>
            @if (! ($tab === 'dns' ? $reseller->allows('dns_view') || $reseller->allows('dns_edit') : $reseller->allows('ssl')))
                <p>Ask Admin to enable {{ $label }} access for this reseller.</p>
            @elseif ($accounts->isEmpty())
                <p>No assigned accounts.</p>
            @else
                <ul class="space-y-2">
                    @foreach ($accounts as $account)
                        <li><a class="underline" href="{{ route('reseller.hosting.show', ['account' => $account, 'tab' => $tab], absolute: false) }}">{{ $account->username }} · {{ $account->primary_domain }}</a></li>
                    @endforeach
                </ul>
                <div>{{ $accounts->fragment($tab)->links() }}</div>
            @endif
        </section>
@endsection
