<footer class="customer-main-footer">
    <span>© {{ now()->year }} PT Asah Digital Indonesia</span>
    <nav aria-label="Help and support">
        <a href="{{ route('client.settings.index', ['view' => 'documentation'], absolute: false) }}">Documentation</a>
        <span aria-hidden="true">·</span>
        <a href="{{ route('client.support.index', absolute: false) }}">Support</a>
    </nav>
</footer>
<a href="#customer-content" class="asdig-back-to-top customer-back-to-top" aria-label="Back to top" title="Back to top" hidden>
    <span aria-hidden="true">↑</span>
</a>
<script src="{{ asset('asdesk-navigation.js') }}?v={{ hash_file('sha256', public_path('asdesk-navigation.js')) }}" defer></script>
