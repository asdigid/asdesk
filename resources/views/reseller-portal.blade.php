@extends('reseller-layout')
@section('title', 'Dashboard')
@push('head')
    @include('customer-stat-styles')
@endpush
@section('content')
    @include('reseller-dashboard-cards')
    @include('reseller-dashboard-attention')
@endsection
