@if (isset($plan['compatibility']))
    @php($compatibility = $plan['compatibility'])
    <section class="mt-4 rounded-lg border border-slate-200 p-3 text-sm">
        <h3 class="font-semibold">Compatibility report</h3>
        <dl class="mt-2 grid gap-3 sm:grid-cols-2">
            <div><dt class="font-medium">Staging space</dt><dd>{{ ($compatibility['space_ready'] ?? false) ? 'Estimated space available' : 'Space needs attention' }} · {{ number_format(($compatibility['free_bytes'] ?? 0) / 1073741824, 2) }} GiB free</dd></div>
            <div><dt class="font-medium">Selected components</dt><dd>{{ number_format(($compatibility['component_bytes'] ?? 0) / 1048576, 2) }} MiB in archive</dd></div>
            <div><dt class="font-medium">Source PHP</dt><dd>
                @forelse ($compatibility['php'] ?? [] as $php)
                    <span class="block">PHP {{ $php['version'] }} · {{ $php['installed'] ? 'Installed on destination' : 'Runtime installation or application upgrade required' }}</span>
                @empty
                    Version not detected. Verify application requirements before publishing.
                @endforelse
            </dd></div>
            @if (isset($compatibility['destination_php']))
                <div><dt class="font-medium">Destination PHP</dt><dd>{{ $compatibility['destination_php'] }} · {{ ($compatibility['php_matches'] ?? false) ? 'Matches detected source versions' : 'Version differs. Test application compatibility.' }}</dd></div>
            @endif
        </dl>
        <p class="mt-3 text-slate-600">Review PHP extensions, application configuration, database access, and Apache .htaccess behavior on the destination before cutover.</p>
        @if (! empty($compatibility['manual_components']))
            <p class="mt-2 text-amber-800">Archived settings requiring manual configuration · {{ implode(', ', $compatibility['manual_components']) }}</p>
        @endif
    </section>
@endif
