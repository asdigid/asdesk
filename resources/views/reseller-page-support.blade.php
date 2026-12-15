@extends('reseller-layout')
@section('title', 'Support')
@section('content')
@unless ($reseller->allows('support'))
        <section id="support">
            <h2>{{ \App\AdminAppearance::text('Support') }}</h2>
            <p>Ask Admin to enable access to customer support tickets.</p>
        </section>
    @endunless
@endsection
