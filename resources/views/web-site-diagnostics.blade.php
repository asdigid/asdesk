<section aria-labelledby="web-site-diagnostics-title" class="mb-5 rounded-xl border border-slate-200 bg-white p-5">
    <h2 id="web-site-diagnostics-title" class="text-lg font-semibold">Site Diagnostics</h2>
    <p class="mt-2 text-sm text-slate-600">Check an active ASDesk website from this server. HTTP and HTTPS use the site’s hostname on loopback. Redirects are left in place for inspection.</p>
    <form data-web-site-operation method="post" action="{{ route('admin.web-server.site-diagnostics', absolute: false) }}" class="mt-4 flex flex-wrap items-end gap-3">
        @csrf
        <label class="text-sm">Website hostname
            <input name="website" list="web-diagnostic-sites" value="{{ old('website', $siteCheckDomain) }}" maxlength="253" required class="mt-1 block rounded-lg border border-slate-300 px-3 py-2">
        </label>
        <datalist id="web-diagnostic-sites">
            @foreach ($diagnosticSites as $website)
                <option value="{{ $website }}"></option>
            @endforeach
        </datalist>
        <button type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Check Website</button>
    </form>
    @error('website')
        <p role="alert" class="mt-3 text-sm text-red-800">{{ $message }}</p>
    @enderror

    <div data-web-diagnostic-result>
    @if ($siteCheck)
        <div class="mt-4 border-t border-slate-200 pt-4">
            <h3 class="font-semibold">{{ $siteCheckDomain }}</h3>
            <p class="mt-2 text-sm text-slate-600">{{ $siteCheck->message }}</p>
            @if (in_array($siteCheck->status, ['queued', 'running'], true))
                <a class="mt-2 inline-flex text-sm text-blue-700 underline" href="{{ route('admin.web-server.index', ['tab' => 'domains'], absolute: false) }}">Refresh result</a>
            @endif
            @if ($siteCheckResult)
                <dl class="mt-4 grid gap-4 text-sm sm:grid-cols-2">
                    <div><dt class="font-semibold">NGINX configuration test</dt><dd>{{ str_replace('_', ' ', ucfirst($siteCheckResult['nginx'])) }}</dd></div>
                    <div><dt class="font-semibold">On-disk virtual host</dt><dd>{{ str_replace('_', ' ', ucfirst($siteCheckResult['vhost'])) }}</dd></div>
                    <div><dt class="font-semibold">Configured FastCGI socket</dt><dd>{{ str_replace('_', ' ', ucfirst($siteCheckResult['upstream'])) }}</dd></div>
                    <div><dt class="font-semibold">PHP {{ $siteCheckResult['php'] }} FPM service and socket</dt><dd>{{ str_replace('_', ' ', ucfirst($siteCheckResult['fpm_service'])) }} · {{ str_replace('_', ' ', ucfirst($siteCheckResult['fpm_socket'])) }}</dd></div>
                    @foreach (['http' => 'HTTP', 'https' => 'HTTPS'] as $key => $label)
                        <div><dt class="font-semibold">{{ $label }}</dt><dd>{{ str_replace('_', ' ', ucfirst($siteCheckResult[$key]['status'])) }}@if ($siteCheckResult[$key]['code']) · HTTP {{ $siteCheckResult[$key]['code'] }}@endif</dd></div>
                    @endforeach
                </dl>
                <p class="mt-3 text-xs text-slate-600">Checked {{ $siteCheckResult['checked_at'] }}. Socket connectivity does not establish that the application executed PHP. Loopback results do not cover public DNS, proxies, or external reachability.</p>
            @endif
        </div>
    @endif
    </div>
</section>
