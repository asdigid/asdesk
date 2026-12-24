@extends('admin-layout')
@section('title', 'About & Version')

@section('content')
    <h1 class="mb-4 text-xl font-semibold">About &amp; Version</h1>
    @include('about-version', ['showRuntime' => true])
@endsection
