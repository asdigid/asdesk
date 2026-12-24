<span @if($asTab ?? false) role="tab" aria-selected="false" @endif aria-disabled="true" class="inline-flex items-center gap-2 rounded-lg border border-slate-200 bg-slate-50 px-4 py-2 text-sm text-slate-500">
    @if($showMenuIcon ?? false)@include('admin-menu-icon', ['iconLabel' => $label])@endif<span>{{ $label }}</span> <span class="text-xs">Planned</span>
</span>
