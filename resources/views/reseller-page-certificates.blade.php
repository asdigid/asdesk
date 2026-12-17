@extends('reseller-layout')
@section('title', 'SSL Certificates')

@push('head')
    <style>
        #reseller-certificate-list { padding: 0; overflow: hidden; }
        #reseller-certificate-list :is(th, td) { padding: 8px 14px; vertical-align: middle; }
        #reseller-certificate-list > :is(p, nav) { padding: 10px 14px; }
    </style>
@endpush

@section('content')
    <header>
        <h1 class="text-2xl font-semibold">SSL Certificates</h1>
        <p class="mt-1 text-sm" style="color:var(--color-text-secondary)">Review SSL status and manage certificates for your assigned hosting accounts.</p>
    </header>

    <section id="reseller-certificate-list" aria-label="Hosting account certificates">
        @unless ($reseller->allows('ssl'))
            <p>Ask an administrator to enable SSL access for your reseller account.</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead>
                        <tr>
                            <th scope="col">Primary domain</th>
                            <th scope="col">Hosting account</th>
                            <th scope="col">SSL status</th>
                            <th scope="col">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($accounts as $account)
                            <tr>
                                <td class="font-medium">{{ $account->primary_domain }}</td>
                                <td>{{ $account->username }}</td>
                                <td>{{ ucfirst(str_replace('_', ' ', $account->ssl_status ?? 'not_checked')) }}</td>
                                <td>
                                    <a class="rounded-lg border border-slate-200 px-3 py-1.5 text-sm" href="{{ route('reseller.hosting.show', ['account' => $account, 'tab' => 'ssl'], absolute: false) }}">Manage Certificates</a>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4">No assigned hosting accounts.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $accounts->links() }}
        @endunless
    </section>
@endsection
