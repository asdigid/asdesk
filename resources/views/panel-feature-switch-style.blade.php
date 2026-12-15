<style>
    .asdesk-feature-confirmation {
        position: fixed;
        inset: 0;
        z-index: 50;
        display: grid;
        place-items: center;
        padding: 1rem;
        pointer-events: none;
        animation: asdesk-feature-confirmation-dismiss 4s steps(1, end) forwards;
    }
    .asdesk-feature-confirmation p {
        margin: 0;
        padding: .875rem 1.25rem;
        border: 1px solid var(--color-border, #cbd5e1);
        border-radius: .75rem;
        background: var(--color-surface, #fff);
        color: var(--color-text, #0f172a);
        box-shadow: 0 12px 32px rgb(15 23 42 / .2);
        text-align: center;
        font-weight: 600;
    }
    .asdesk-feature-confirmation p > span {
        margin-inline-end: .5rem;
        color: #047857;
    }
    @keyframes asdesk-feature-confirmation-dismiss {
        to { visibility: hidden; }
    }
    .asdesk-feature-switch {
        display: inline-flex;
        align-items: center;
        gap: .625rem;
        min-height: 1.5rem;
        cursor: pointer;
    }
    .asdesk-feature-track {
        position: relative;
        display: inline-block;
        width: 2.625rem;
        height: 1.5rem;
        border-radius: 999px;
        background: #64748b;
    }
    .asdesk-feature-track::after {
        position: absolute;
        top: .1875rem;
        left: .1875rem;
        width: 1.125rem;
        height: 1.125rem;
        border-radius: 50%;
        background: #fff;
        content: '';
    }
    .asdesk-feature-switch input:checked + .asdesk-feature-track { background: #047857; }
    .asdesk-feature-switch input:checked + .asdesk-feature-track::after { transform: translateX(1.125rem); }
    .asdesk-feature-switch input:focus-visible + .asdesk-feature-track { outline: 2px solid var(--color-focus-ring, #2563eb); outline-offset: 3px; }
    .asdesk-feature-switch .asdesk-feature-on { display: none; }
    .asdesk-feature-switch input:checked ~ .asdesk-feature-on { display: inline; }
    .asdesk-feature-switch input:checked ~ .asdesk-feature-off { display: none; }
    .asdesk-feature-switch:has(input:disabled) { cursor: not-allowed; opacity: .6; }
    @media (forced-colors: active) {
        .asdesk-feature-track { border: 1px solid ButtonText; }
        .asdesk-feature-track::after { background: ButtonText; }
    }
</style>
@if (session('panel_features_status'))
    <div class="asdesk-feature-confirmation" role="status">
        <p><span aria-hidden="true">✓</span>{{ session('panel_features_status') }}</p>
    </div>
@endif
