@extends('admin-layout')

@section('title', 'Create Account')
@section('account-workspace-navigation', '1')

@section('content')
    @include('hosting-account-create-form', ['isResellerCreate' => false])
@endsection
