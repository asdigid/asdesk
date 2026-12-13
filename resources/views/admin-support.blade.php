@extends('admin-layout')
@section('title', 'Support')

@section('content')
    <h1 class="mb-4 text-xl font-semibold">Support</h1>
    @include('support-request', ['supportPanel' => 'Administrator'])
@endsection
