@if(is_array($verification) && ($verification['version'] ?? null) === 1)
<details class="mt-3 text-sm">
<summary class="cursor-pointer font-semibold">Authentication verification: {{ !empty($verification['verified']) ? 'Passed' : 'Needs review' }}</summary>
<div class="mt-2 space-y-2">
<p>Signing key ownership: {{ ($verification['key_status'] ?? '') === 'pass' ? 'Verified' : 'Missing, changed or unavailable' }}.</p>
<p>Rspamd uses this signing key: {{ !empty($verification['signing_configured']) ? 'Yes' : 'Not confirmed' }}.</p>
@foreach($verification['resolvers'] ?? [] as $check)
<p><strong>{{ $check['resolver'] ?? 'Resolver' }}</strong><br>
SPF authorizes server IPv4: {{ match($check['spf'] ?? '') {'pass' => 'Verified', 'review' => 'Review existing mechanisms or includes', 'fail' => 'Not verified', default => 'Lookup unavailable'} }}<br>
DKIM matches actual signing key: {{ match($check['dkim'] ?? '') {'pass' => 'Verified', 'fail' => 'Not verified', default => 'Key or lookup unavailable'} }}<br>
DMARC policy: {{ match($check['dmarc'] ?? '') {'pass' => 'Verified', 'fail' => 'Missing or invalid', default => 'Lookup unavailable'} }}.</p>
@endforeach
@if(!empty($verification['checked']))<p>Checked {{ gmdate('d M Y, H:i', (int) $verification['checked']) }} UTC.</p>@endif
<p>DNS and signing-key checks only. Message delivery and alignment are not tested.</p>
</div>
</details>
@else
<p class="mt-2 text-xs">No verification report yet. Choose Verify DNS and signing key to run the check.</p>
@endif
