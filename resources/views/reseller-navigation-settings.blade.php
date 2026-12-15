@extends('admin-layout')
@section('title', 'Reseller Settings')
@section('content')
@include('panel-feature-switch-style')

<h1 class="text-2xl font-semibold">Reseller Settings</h1>
<p class="mb-5 mt-2 text-sm text-slate-600">Manage account creation, overselling, and the Reseller Workspace sidebar.</p>

<form method="POST" action="{{ route('admin.resellers.navigation.update', absolute: false) }}" class="overflow-hidden rounded-xl border border-slate-200 bg-white">
    @csrf
    <fieldset>
        <legend class="sr-only">Account creation</legend>
        <div aria-hidden="true" class="bg-slate-50 px-5 py-2 text-sm font-semibold">Account creation</div>
        @foreach ([
            'reseller_php_version_enabled' => ['Allow PHP version selection for all resellers', 'Offer installed, active PHP versions to every reseller who can create accounts.'],
            'reseller_ssh_enabled' => ['Allow SSH/SFTP during account creation for all resellers', 'Offer the SSH checkbox to every reseller who can create accounts. The checkbox starts off for each new account.'],
            'reseller_package_management_enabled' => ['Add and edit hosting packages', 'Show Add Package for every active reseller and allow them to edit their own packages. Assigning approved packages requires the separate assignment privilege.'],
            'reseller_package_assignment_enabled' => ['Assign approved hosting packages', 'Let every active reseller assign packages already approved for their workspace.'],
        ] as $field => [$label, $description])
            <div class="grid gap-1 border-t border-slate-100 px-5 py-2 text-sm sm:grid-cols-3 sm:gap-4">
                <label id="{{ $field }}-label" for="{{ $field }}" class="font-medium text-slate-700 sm:pt-1">{{ $label }}</label>
                <div class="sm:col-span-2">
                    <input type="hidden" name="{{ $field }}" value="0">
                    <label class="asdesk-feature-switch">
                        <input id="{{ $field }}" class="sr-only" type="checkbox" role="switch" name="{{ $field }}" value="1"
                            aria-labelledby="{{ $field }}-label" aria-describedby="{{ $field }}-help" @checked(old($field, $globalProvisioning[$field]))>
                        <span class="asdesk-feature-track" aria-hidden="true"></span>
                        <span class="asdesk-feature-on" aria-hidden="true">Enabled</span>
                        <span class="asdesk-feature-off" aria-hidden="true">Disabled</span>
                    </label>
                    <p id="{{ $field }}-help" class="text-slate-500">{{ $description }} Individual grants apply when this switch is off.</p>
                </div>
            </div>
        @endforeach
    </fieldset>
    <fieldset>
        <legend class="sr-only">Account limits</legend>
        <div aria-hidden="true" class="border-t border-slate-200 bg-slate-50 px-5 py-2 text-sm font-semibold">Account limits</div>
        <div class="grid gap-1 border-t border-slate-100 px-5 py-2 text-sm sm:grid-cols-3 sm:gap-4">
            <label for="reseller-overselling" class="font-medium text-slate-700 sm:pt-1">Allow overselling</label>
            <div class="sm:col-span-2">
                <input type="hidden" name="overselling" value="0">
                <label class="asdesk-feature-switch">
                    <input id="reseller-overselling" class="sr-only" type="checkbox" role="switch" name="overselling" value="1"
                        aria-describedby="reseller-overselling-help" @checked(old('overselling', $overselling))>
                    <span class="asdesk-feature-track" aria-hidden="true"></span>
                    <span class="asdesk-feature-on" aria-hidden="true">Enabled</span>
                    <span class="asdesk-feature-off" aria-hidden="true">Disabled</span>
                </label>
                <p id="reseller-overselling-help" class="text-slate-500">Set the default for whether package allocations can exceed a reseller’s total disk or monthly bandwidth allowance. Edit a reseller to override this default. Existing accounts, account limits, and measured usage rules stay in effect.</p>
            </div>
        </div>
    </fieldset>
    <fieldset>
        <legend class="sr-only">Workspace navigation</legend>
        <div aria-hidden="true" class="border-t border-slate-200 bg-slate-50 px-5 py-2 text-sm font-semibold">Workspace navigation</div>
        @foreach (\App\PanelFeatureSettings::RESELLER_NAVIGATION as $key => [$label, $description])
            <div class="grid gap-1 border-t border-slate-100 px-5 py-2 text-sm sm:grid-cols-3 sm:gap-4">
                <label for="reseller-menu-{{ $key }}" class="font-medium text-slate-700 sm:pt-1">{{ $label }}</label>
                <div class="sm:col-span-2">
                    <input type="hidden" name="navigation[{{ $key }}]" value="0">
                    <label class="asdesk-feature-switch">
                        <input id="reseller-menu-{{ $key }}" class="sr-only" type="checkbox" role="switch"
                            name="navigation[{{ $key }}]" value="1" aria-describedby="reseller-menu-help-{{ $key }}"
                            @checked(old('navigation.'.$key, $navigation[$key]))>
                        <span class="asdesk-feature-track" aria-hidden="true"></span>
                        <span class="asdesk-feature-on" aria-hidden="true">Enabled</span>
                        <span class="asdesk-feature-off" aria-hidden="true">Disabled</span>
                    </label>
                    <p id="reseller-menu-help-{{ $key }}" class="text-slate-500">{{ $description }}</p>
                </div>
            </div>
        @endforeach
    </fieldset>
    @foreach ($errors->all() as $error)
        <p role="alert" class="px-5 text-sm text-red-700">{{ $error }}</p>
    @endforeach
    <footer class="flex justify-end border-t border-slate-200 bg-slate-50 px-5 py-2">
        <button type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Save changes</button>
    </footer>
</form>
@endsection
