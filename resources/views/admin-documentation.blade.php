@extends('admin-layout')
@section('title', 'Documentation')

@section('content')
    @unless ($canEditGuides)
        <h1 class="mb-2 text-xl font-semibold">Panel Guides</h1>
        <p class="asdig-guide-copy mb-4 text-sm">Find step-by-step instructions for common ASDesk tasks, including domain setup and backups.</p>
    @endunless
    @include('documentation-guides', ['guides' => $guides, 'canEditGuides' => $canEditGuides])
@endsection
