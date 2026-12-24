@once
<style>
.asdesk-table-footer{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:.5rem 1rem;padding:.75rem 1rem;border-top:1px solid var(--asdig-border,var(--customer-border));font-size:.875rem}
.asdesk-table-footer p{margin:0}
.asdesk-table-footer .asdesk-table-footer-note{margin-top:.25rem;color:var(--asdig-muted,var(--customer-muted));font-size:.8125rem}
.asdesk-table-pages{display:flex;flex-wrap:wrap;gap:.25rem;align-items:center}
.asdesk-table-pages :is(a,span){display:inline-flex;align-items:center;min-height:32px;padding:.25rem .5rem;border:1px solid var(--asdig-border,var(--customer-border));border-radius:.375rem}
.asdesk-table-pages [aria-current=page]{background:var(--asdig-accent-soft,var(--customer-soft));font-weight:600}
.asdesk-table-pages [aria-disabled]{color:var(--asdig-muted,var(--customer-muted))}
@media(max-width:639px){.asdesk-table-pages :is(a,span):not([rel],[aria-disabled],[aria-current]){display:none}}
</style>
@endonce
<div class="asdesk-table-footer">
    <div>
        <p>{{ $paginator->total() ? 'Showing '.$paginator->firstItem().'–'.$paginator->lastItem().' of '.$paginator->total().' '.$itemLabel : 'Showing 0 '.$itemLabel }}</p>
        @if(!empty($tableNote))<p class="asdesk-table-footer-note">{{ $tableNote }}</p>@endif
    </div>
    @if($paginator->hasPages())
        <div data-table-pagination>{{ $paginator->links('table-footer-pagination') }}</div>
    @endif
</div>
