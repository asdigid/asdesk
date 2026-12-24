@extends('admin-layout')
@section('title','Directory Cleanup')
@section('content')
@include('directory-cleanup-panel')
<script src="{{ asset('asdesk-directory-cleanup.js') }}?v={{ hash_file('sha256',public_path('asdesk-directory-cleanup.js')) }}" defer></script>
@endsection
