<p class="mt-3 text-sm">
    Certificate contact email
    @if ($certificateEmail)
        <strong>{{ $certificateEmail }}</strong>
    @else
        <span>Required for new issuance.</span>
    @endif
    <a class="underline" href="{{ route('admin.asdig-settings.index', 'general', absolute: false) }}">ASDesk Settings</a>
</p>
