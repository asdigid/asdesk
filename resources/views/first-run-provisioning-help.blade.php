@unless ($accountWakeAvailable)
    <section id="account-provisioning-help" data-setup-state="{{ $accountSetupState }}" class="space-y-2 rounded-lg border border-amber-200 bg-amber-50 p-4">
        <h3 class="font-semibold">Account provisioning</h3>
        @switch ($accountSetupState)
            @case ('waiting')
                <p class="text-sm">Save your nameserver defaults in step 2 to enable account provisioning automatically.</p>
                @break
            @case ('running')
                <p class="text-sm">ASDesk is enabling account provisioning. This wizard will update when the queue is available.</p>
                @break
            @case ('failed')
                <p class="text-sm">Automatic setup hit an error. If it persists, check the setup log over SSH:</p>
                <pre class="overflow-x-auto rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm"><code>journalctl -u asdesk-account-setup.service -n 50 --no-pager</code></pre>
                @break
            @case ('ready')
                <p class="text-sm">Setup completed. Waiting for the account queue to become available.</p>
                @break
            @default
                <p class="text-sm">After saving nameserver defaults, sign in to this VPS over SSH as root and run this from the extracted installer directory:</p>
                <pre class="overflow-x-auto rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm"><code>bash asdesk-install.sh --install-account-provisioning --apply</code></pre>
                <p class="text-sm">The wizard will update when the queue becomes available.</p>
        @endswitch
    </section>
@endunless
