@props(['id', 'text', 'focusable' => true])

@once
<style>
.asdesk-tooltip{position:relative;display:inline-flex;align-items:center;max-width:100%}
.asdesk-tooltip:focus-visible{outline:2px solid var(--asdig-accent,var(--customer-accent));outline-offset:3px}
.asdesk-tooltip > [role=tooltip]{visibility:hidden;position:absolute;z-index:5;inset:auto auto calc(100% + 2px) 0;width:max-content;max-width:min(20rem,70vw);padding:.375rem .5rem;border:1px solid var(--asdig-border,var(--customer-border));border-radius:.375rem;background:var(--asdig-dark-panel,var(--customer-soft,var(--asdig-surface)));color:var(--asdig-ink,currentColor);font-size:.8125rem;font-weight:400;white-space:normal;overflow-wrap:anywhere;pointer-events:none}
.asdesk-tooltip:is(:hover,:focus-within) > [role=tooltip]{visibility:visible}
</style>
@endonce
<span {{ $attributes->class(['asdesk-tooltip']) }} @if($focusable) tabindex="0" aria-describedby="{{ $id }}" @endif>
    {{ $slot }}
    <span id="{{ $id }}" role="tooltip">{{ $text }}</span>
</span>
