<!doctype html>
<html lang="{{ app()->getLocale() }}"><head>
@include('asdesk-color-tokens')<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="csrf-token" content="{{ csrf_token() }}">
<title>Client Tools · ASDesk</title>
@vite(['resources/css/app.css','resources/js/app.js'])
@include('customer-workspace-assets')
@include('backup-workspace-styles')
</head><body data-customer-role="client">
@include('customer-workspace-sidebar',['workspaceRole'=>'client','canOpenReseller'=>$canOpenReseller,'canOpenClient'=>true])
<main id="customer-content" class="customer-content">
@php($titles=['disk'=>'Disk Usage','sftp'=>'SFTP Accounts','protection'=>'Directory Protection','backup'=>'Backup & Restore','restore'=>'Backup & Restore','cron'=>'Scheduled Tasks'])
@include('customer-client-header',['clientPageTitle'=>$titles[$page]])
<div class="customer-page-heading"><h1>{{ $titles[$page] }}</h1></div>
@include('backup-workspace-content')
</div></main>
@include('customer-workspace-script')
@include('client-backup-workspace-script')
</body></html>
