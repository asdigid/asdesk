<!doctype html>
<html lang="{{ app()->getLocale() }}"><head>
@include('asdesk-color-tokens')<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="csrf-token" content="{{ csrf_token() }}"><title>Account Settings · ASDesk</title>
@vite(['resources/css/app.css','resources/js/app.js'])
@include('customer-workspace-assets')
<style>
.cs-card{padding:20px;margin-bottom:16px;background:var(--color-surface);border:1px solid var(--color-border);border-radius:10px}.cs-tabs{display:flex;gap:4px;overflow:auto;border-bottom:1px solid var(--color-border);margin-bottom:20px}.cs-tabs button{border:0;border-bottom:2px solid transparent;border-radius:0;padding:10px 14px;white-space:nowrap;background:transparent}.cs-tabs button[aria-selected=true]{color:var(--color-link);border-bottom-color:var(--color-border);font-weight:600}.cs-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,240px),1fr));gap:16px}.cs-card label{display:grid;gap:6px;font-size:13px}.cs-card input{width:100%}.cs-card h2{font-size:15px;margin:0 0 12px}.cs-card p{font-size:13px;line-height:1.6;color:var(--color-text-secondary)}.cs-card button{font-size:13px;padding:7px 12px}.cs-card form{display:grid;gap:14px}.cs-card form button{justify-self:start}.cs-status{padding:10px 0;white-space:pre-wrap;overflow-wrap:anywhere}.cs-card table{width:100%;font-size:13px}.cs-card td,.cs-card th{padding:10px;text-align:left;border-bottom:1px solid var(--color-border);overflow-wrap:anywhere}.cs-card .cs-primary{background:var(--color-primary);color:var(--color-on-primary)}.cs-card [hidden],[data-cs-panel][hidden]{display:none!important}.cs-label{display:inline-block;border-radius:20px;background:var(--color-active-bg);color:var(--color-link);padding:3px 9px;font-size:12px}.cs-password-current{max-width:520px}.cs-password-confirm{position:relative;display:block}.cs-password-confirm input{padding-inline-end:2.5rem}.cs-password-confirm [data-account-password-mark]{position:absolute;inset-inline-end:.875rem;top:50%;transform:translateY(-50%);font-weight:700;pointer-events:none}.cs-password-confirm [data-match="true"]{color:var(--color-text-green)}.cs-password-confirm [data-match="false"]{color:var(--color-danger)}.cs-password-confirm input[aria-invalid="true"]{border-color:var(--color-danger)}
</style></head><body data-customer-role="client">
@if(!$challenge)@include('customer-workspace-sidebar',['workspaceRole'=>'client'])@endif
<main id="customer-content" class="customer-content">
@if(!$challenge)@include('customer-client-header',['clientPageTitle'=>'Account Settings'])@endif
<div class="customer-page-heading"><h1>{{ $challenge ? 'Verify your sign-in' : \App\AdminAppearance::text('Account Settings') }}</h1></div>
<div data-client-settings data-url="{{ route($challenge?'client.settings.verify':'client.settings.update', $challenge && request()->boolean('files') ? ['files' => 1] : [], absolute:false) }}" data-token="{{ csrf_token() }}">
@if($challenge)
<section class="cs-card"><h2>Two-factor authentication</h2><p>Enter your authenticator code or one unused recovery code.</p><form><label>Code<input name="code" required autocomplete="one-time-code" maxlength="64" autofocus></label><button class="cs-primary">Verify</button></form><p role="status" class="cs-status" aria-live="polite"></p></section>
@else
<nav class="cs-tabs" role="tablist" aria-label="Account settings">@foreach(['profile'=>'Profile','password'=>'Password','security'=>'Security','sessions'=>'Sessions','appearance'=>__('asdig-client::appearance.title')] as $key=>$label)<button type="button" role="tab" id="cs-tab-{{ $key }}" aria-controls="cs-panel-{{ $key }}" data-cs-tab="{{ $key }}" aria-selected="{{ $loop->first?'true':'false' }}">{{ $label }}</button>@endforeach</nav>
<section class="cs-card" data-cs-panel="profile" id="cs-panel-profile" role="tabpanel" aria-labelledby="cs-tab-profile"><h2>Profile</h2><form><input type="hidden" name="action" value="profile"><div class="cs-grid"><label>Display name<input name="name" value="{{ $settingsUser->name }}" maxlength="120" required autocomplete="name"></label>@unless($settingsUser->linux_hosting_account_id)<label>Login email<input value="{{ $settingsUser->email }}" readonly></label>@endunless</div><button class="cs-primary">Save profile</button></form><p role="status" class="cs-status" aria-live="polite"></p></section>
@if($canLinkEmail ?? false)
<section class="cs-card" data-cs-panel="profile" aria-labelledby="client-link-email-heading">
    <h2 id="client-link-email-heading">Set up email login</h2>
    <form>
        <input type="hidden" name="action" value="send_email_link">
        <div class="cs-grid">
            <label>Login email<input name="email" type="email" maxlength="254" required autocomplete="email"></label>
            <label>Current hosting password<input name="current_password" type="password" required autocomplete="current-password" maxlength="1024"></label>
        </div>
        <button type="submit" class="cs-primary">Send verification code</button>
    </form>
    <form class="mt-4" data-email-link-confirm @unless(session('client_email_link')) hidden @endunless>
        <input type="hidden" name="action" value="confirm_email_link">
        <p>Use your existing panel password, or choose and confirm a new password of at least 12 characters for a new email login.</p>
        <div class="cs-grid">
            <label>Verification code<input name="code" required autocomplete="one-time-code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6"></label>
            <label>Panel password<input name="password" type="password" required maxlength="72" autocomplete="new-password"></label>
            <label>Confirm new panel password<input name="password_confirmation" type="password" maxlength="72" autocomplete="new-password"></label>
        </div>
        <button type="submit" class="cs-primary">Link hosting account</button>
    </form>
    <p role="status" class="cs-status" aria-live="polite"></p>
</section>
@endif
<section class="cs-card" data-cs-panel="password" id="cs-panel-password" role="tabpanel" aria-labelledby="cs-tab-password" hidden><h2>Panel password</h2>
@if($settingsUser->linux_hosting_account_id)<p>This login uses hosting credentials. Ask your administrator to change them.</p>
@else<form data-password-fields><input type="hidden" name="action" value="password"><label class="cs-password-current">Current password<input name="current_password" type="password" required autocomplete="current-password"></label><div class="cs-grid"><label>New password<input name="password" type="password" minlength="12" maxlength="72" required autocomplete="new-password"></label><label>Confirm password<span class="cs-password-confirm"><input name="password_confirmation" type="password" minlength="12" maxlength="72" required autocomplete="new-password" aria-describedby="cs-password-match"><span data-account-password-mark aria-hidden="true" hidden></span></span><span id="cs-password-match" data-account-password-match role="status" class="sr-only"></span></label></div><div class="flex flex-wrap items-center gap-3"><button type="button" data-password-generate>Generate password</button><button type="button" data-password-toggle aria-pressed="false">Show password</button><span data-password-note role="status" class="text-xs"></span></div><p>Changes your panel login only. Hosting and mailbox passwords are separate.</p><button class="cs-primary">Change password</button></form>@endif<p role="status" class="cs-status" aria-live="polite"></p></section>
<section class="cs-card" data-cs-panel="security" id="cs-panel-security" role="tabpanel" aria-labelledby="cs-tab-security" hidden><h2>Two-factor authentication <span class="cs-label">{{ !($clientAuthenticatorAvailable ?? true) ? 'Disabled by administrator' : ($settingsUser->client_totp_secret ? 'Enabled' : 'Not enabled') }}</span></h2>
@if($clientAuthenticatorAvailable ?? true)<p>Use an authenticator app. Save recovery codes privately. Each can be used once.</p><form><input type="hidden" name="action" value="{{ $settingsUser->client_totp_secret?'disable':'setup' }}"><div class="cs-grid"><label>Current password<input name="current_password" type="password" required autocomplete="current-password"></label><label data-cs-code @if(!$settingsUser->client_totp_secret) hidden @endif>Authenticator or recovery code<input name="code" maxlength="64" autocomplete="one-time-code" @if($settingsUser->client_totp_secret) required @endif></label></div><button class="cs-primary">{{ $settingsUser->client_totp_secret?'Disable two-factor authentication':'Set up authenticator' }}</button></form>@else<p>Authenticator setup and verification are unavailable while this setting is off. Any saved enrollment is paused and retained.</p>@endif<p role="status" class="cs-status" aria-live="polite"></p></section>
<section class="cs-card" data-cs-panel="sessions" id="cs-panel-sessions" role="tabpanel" aria-labelledby="cs-tab-sessions" hidden><h2>Active sessions</h2><p>Recent activity for your login. This is not a historical sign-in log.</p>
@if(config('session.driver')==='database')<div style="overflow:auto"><table><thead><tr><th>Session</th><th>IP address</th><th>Last activity (UTC)</th><th>Browser</th></tr></thead><tbody>@forelse($sessions as $item)<tr><td>{{ $item->id===session()->getId()?'Current':'Other' }}</td><td>{{ $item->ip_address ?: 'Unavailable' }}</td><td>{{ gmdate('Y-m-d H:i:s',$item->last_activity) }}</td><td>{{ $item->user_agent ?: 'Unavailable' }}</td></tr>@empty<tr><td colspan="4">No active sessions recorded.</td></tr>@endforelse</tbody></table></div>
@if(!$settingsUser->linux_hosting_account_id)<form><input type="hidden" name="action" value="sessions"><label>Current password<input name="current_password" type="password" required autocomplete="current-password"></label><button>Sign out other sessions</button></form>@endif
@else<p>Session listing requires database session storage.</p>@endif<p role="status" class="cs-status" aria-live="polite"></p>
<h2>Recent password sign-ins</h2><p>Sign-ins recorded since this update. Authenticator verification may still be required.</p><div style="overflow:auto"><table><thead><tr><th>Time (UTC)</th><th>IP address</th><th>Browser</th></tr></thead><tbody>@forelse($loginEvents as $event)<tr><td>{{ $event->created_at }}</td><td>{{ $event->ip_address }}</td><td>{{ $event->user_agent }}</td></tr>@empty<tr><td colspan="3">No sign-ins recorded yet.</td></tr>@endforelse</tbody></table></div>
<a href="{{ route('client.security-center.directory-protection.index', absolute: false) }}">Directory Protection</a> · <a href="{{ route('client.file-tools.index',['page'=>'lock'],absolute:false) }}">File System Lock</a></section>
<section class="cs-card" data-cs-panel="appearance" id="cs-panel-appearance" role="tabpanel" aria-labelledby="cs-tab-appearance" hidden>
    <h2>{{ __('asdig-client::appearance.title') }}</h2>
    @if(session('client_appearance_saved'))
        <p role="status">{{ __('asdig-client::appearance.saved') }}</p>
    @endif
    @include('client-appearance-controls', ['quick' => false])
</section>
@endif
</div>
</main>
@if(!$challenge)@include('customer-workspace-script')@include('customer-page-loader')@endif
<script src="{{ asset('asdesk-password-fields.js') }}?v={{ hash_file('sha256', public_path('asdesk-password-fields.js')) }}" defer></script>
<script>
(()=>{'use strict';const root=document.querySelector('[data-client-settings]');if(!root)return;
function tab(key){if(!['profile','password','security','sessions','appearance'].includes(key))key='profile';root.querySelectorAll('[data-cs-panel]').forEach(p=>p.hidden=p.dataset.csPanel!==key);root.querySelectorAll('[data-cs-tab]').forEach(b=>b.setAttribute('aria-selected',String(b.dataset.csTab===key)));}
root.querySelectorAll('[data-cs-tab]').forEach(b=>b.onclick=()=>{tab(b.dataset.csTab);history.replaceState(null,'','#'+b.dataset.csTab);});tab(location.hash.slice(1));
root.querySelectorAll('form:not([data-client-appearance-form])').forEach(form=>form.onsubmit=async event=>{event.preventDefault();const button=form.querySelector('button'),status=form.closest('section').querySelector('[role=status]');button.disabled=true;status.textContent='Saving…';try{const body=Object.fromEntries(new FormData(form));const response=await fetch(root.dataset.url,{method:'POST',credentials:'same-origin',headers:{'Accept':'application/json','Content-Type':'application/json','X-CSRF-TOKEN':root.dataset.token},body:JSON.stringify(body)});const data=await response.json();if(!response.ok)throw Error(data.errors?Object.values(data.errors).flat().join(' '):data.message||'Request failed.');status.textContent=data.message;if(data.secret){status.textContent+='\nSetup key: '+data.secret;form.querySelector('[name=action]').value='enable';form.querySelector('[data-cs-code]').hidden=false;form.querySelector('[name=code]').required=true;button.textContent='Confirm and enable';}else{form.querySelectorAll('input[type=password],[name=code]').forEach(input=>input.value='');}if(data.recovery_codes?.length){status.textContent+='\n'+data.recovery_codes.join('\n');form.hidden=true;}if(body.action==='disable')form.hidden=true;if(body.action==='send_email_link')form.closest('section').querySelector('[data-email-link-confirm]').hidden=false;if(body.action==='confirm_email_link')form.closest('section').querySelectorAll('form').forEach(item=>item.hidden=true);if(data.redirect)location.assign(data.redirect);}catch(error){status.textContent=error.message;}finally{button.disabled=false;}});
})();
</script></body></html>
