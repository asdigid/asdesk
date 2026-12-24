<div class="customer-stat">
    <div class="customer-stat-heading">
        <span>{{ $label }}</span>
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="{{ $icon }}"/></svg>
    </div>
    <div class="customer-stat-value">
        <strong @class(['customer-value-missing' => $value === null])>{{ $value === null ? \App\AdminAppearance::text('Not measured') : number_format($value, is_float($value) ? 2 : 0) }}</strong>
    </div>
    <p class="customer-stat-allowance">{{ $allowanceLabel }} <strong>{{ $limit }}</strong></p>
    @if ($note !== null)<p class="customer-stat-note">{{ $note }}</p>@endif
    @if ($warning !== null)<p class="customer-stat-note customer-stat-warning">{{ $warning }}</p>@endif
</div>
