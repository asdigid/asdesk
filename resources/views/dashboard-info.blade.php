<x-tooltip :id="$id" :text="$description" :focusable="false" class="customer-dashboard-info">
    <button type="button" aria-label="{{ $label }}" aria-describedby="{{ $id }}">
        <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.75" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 10v6m0-9h.01"/></svg>
    </button>
</x-tooltip>
