<!doctype html>
<html lang="{{ app()->getLocale() }}"><head>
@include('asdesk-color-tokens')<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="csrf-token" content="{{ csrf_token() }}">
<title>Client Tools · ASDesk</title>
@vite(['resources/css/app.css','resources/js/app.js'])
@include('customer-workspace-assets')
<style>
.cm-wrap{max-width:1120px}.cm-toolbar{display:flex;align-items:end;flex-wrap:wrap;gap:12px;margin-bottom:18px}.cm-toolbar label{flex:1;max-width:420px}.cm-toolbar select{width:100%}
#cm-root section{padding:18px;margin-bottom:16px}#cm-root h2{font-size:15px;margin:0 0 10px}
#cm-root .cm-note{font-size:12px;color:var(--color-text-secondary);line-height:1.6;margin:8px 0}
#cm-root .cm-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,260px),1fr));gap:14px}
#cm-root .cm-password-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px;margin-top:14px}@media(max-width:600px){#cm-root .cm-password-grid{grid-template-columns:1fr}}
#cm-root label{display:grid;gap:5px}#cm-root label.cm-check{display:flex;align-items:center;gap:8px}
#cm-root input,#cm-root select,#cm-root textarea{width:100%}#cm-root input[type=checkbox]{width:auto}
#cm-root #cm-sftp-form .cm-grid{align-items:start}#cm-root #cm-sftp-form label{align-content:start}#cm-root #cm-sftp-form :is(input[name=directory],textarea[name=public_key]){box-sizing:border-box;height:40px;min-height:40px;margin:0;padding:8px 10px;line-height:22px}#cm-root #cm-sftp-form textarea[name=public_key]{resize:none;white-space:pre;overflow:auto}
#cm-root .cm-primary{background:var(--color-primary);color:var(--color-on-primary);border-color:var(--color-border)}
#cm-root button{padding:7px 12px;font-size:13px;font-weight:500}
#cm-root button:disabled{opacity:.5;cursor:wait}.cm-actions{display:flex;align-items:center;flex-wrap:wrap;gap:8px;margin-top:14px}
#cm-root .cm-table{overflow:auto}#cm-root table{min-width:560px}#cm-root td{overflow-wrap:anywhere}
#cm-root td button{border:0;background:transparent;padding:3px 6px}
#cm-root .cm-error{color:var(--color-danger);background:var(--color-surface-subtle);border:1px solid var(--color-border);border-radius:6px;padding:10px}
#cm-root textarea{min-height:240px;font:13px/1.6 ui-monospace,monospace}
dialog[data-client-management-dialog]{position:fixed;inset:0;margin:auto;box-sizing:border-box;border:1px solid var(--color-border);border-radius:9px;padding:20px;width:min(640px,calc(100% - 24px));max-height:85dvh;overflow:auto;background:var(--color-surface);color:var(--color-text)}
dialog[data-client-management-dialog]::backdrop{background:color-mix(in srgb, var(--color-overlay) 40%, transparent)}
[data-client-management-dialog] .cm-dialog-head{display:flex;justify-content:space-between;align-items:center;gap:16px;margin-bottom:14px}
[data-client-management-dialog] progress{width:100%;height:9px;accent-color:var(--color-primary)}#cm-root details{font-size:12px;margin-top:12px}
#cm-root .cm-cron-fields{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:10px;margin:12px 0}#cm-root .cm-cron-preview{white-space:pre-wrap;overflow-wrap:anywhere;background:var(--color-surface-subtle);border:1px solid var(--color-border);border-radius:6px;padding:10px;font:12px/1.6 ui-monospace,monospace;margin:10px 0}#cm-root #cm-cron-form textarea{min-height:160px;max-height:360px;white-space:pre;overflow:auto}#cm-root #cm-cron-history{max-height:300px}#cm-root #cm-cron-history thead{position:sticky;top:0;z-index:1;background:var(--color-surface-subtle)}@media(max-width:650px){#cm-root .cm-cron-fields{grid-template-columns:repeat(2,minmax(0,1fr))}}
#cm-root .cm-metric{font-size:23px;font-weight:600;color:var(--color-link)}
[data-client-management-dialog] pre{white-space:pre-wrap;overflow-wrap:anywhere;background:var(--color-surface-subtle);padding:10px;border-radius:4px;font-size:12px}
#cm-status{font-size:13px;margin-bottom:14px}#cm-root [hidden]{display:none!important}
</style>
</head><body data-customer-role="client">
@include('customer-workspace-sidebar',['workspaceRole'=>'client','canOpenReseller'=>$canOpenReseller,'canOpenClient'=>true])
<main id="customer-content" class="customer-content">
@php($titles=['disk'=>'Disk Usage','sftp'=>'SFTP Accounts','protection'=>'Directory Protection','backup'=>'Backup','restore'=>'Restore','cron'=>'Scheduled Tasks','ssh-keys'=>'SSH Keys','shell'=>'Shell Access'])
@include('customer-client-header',['clientPageTitle'=>$titles[$page]])
<div class="customer-page-heading"><h1>{{ $titles[$page] }}</h1></div>
<div id="cm-root" class="cm-wrap" data-page="{{ $page }}" data-base="{{ url('/client/management') }}" data-token="{{ csrf_token() }}">
<div class="cm-toolbar"><label>Hosting account<select id="cm-account"><option value="">Choose hosting account</option>@foreach($accounts as $account)<option value="{{ $account->id }}" data-user="{{ $account->username }}">{{ $account->username }} · {{ $account->primary_domain }}</option>@endforeach</select></label><button type="button" id="cm-refresh">Refresh</button></div>
<div id="cm-status" role="status" aria-live="polite">Choose a hosting account.</div>
<div id="cm-content" hidden>
@if($page==='disk')
<section><h2>Home storage</h2><div id="cm-metrics" class="cm-grid"></div><p class="cm-note">Allocated file storage inside your home directory. Database and external mail storage are excluded. Hard links are counted once. Links and mounted directories are skipped.</p></section>
<section><h2>Largest folders</h2><p class="cm-note">Up to 100 top-level folders, ordered by allocated size.</p><div id="cm-folders" class="cm-table"></div></section>
<section><h2>Largest files</h2><div id="cm-largest" class="cm-table"></div></section>
@elseif(in_array($page,['ssh-keys','shell'],true))
<section id="cm-ssh-disabled" hidden>
    <p>SSH is disabled for this hosting account. Ask your administrator to enable it.</p>
</section>
<section id="cm-ssh-enabled" hidden>
    @if($page==='ssh-keys')
        <h2>Authorized public keys</h2>
        <p class="cm-note">Manage Ed25519 public keys added through the client panel. Keep your private key on your device.</p>
        <div id="cm-ssh-keys" class="cm-table"></div>
        <form id="cm-ssh-key-form">
            <label>Ed25519 public key<input type="text" name="public_key" placeholder="ssh-ed25519 …" maxlength="1024" autocomplete="off" spellcheck="false" required></label>
            <div class="cm-actions"><button class="cm-primary" type="submit">Add public key</button></div>
        </form>
    @else
        <h2>Connect via SSH</h2>
        <p class="cm-note">Shell access is enabled. Use an SSH client on your device to connect as the selected hosting user.</p>
        <p id="cm-shell-command" class="cm-note"></p>
        <a href="{{ route('client.management.index',['page'=>'ssh-keys'],absolute:false) }}">Manage SSH keys</a>
    @endif
</section>
@elseif($page==='sftp')
<section><h2>Connection</h2><p class="cm-note">Key-only, jailed SFTP access. Shell access must be disabled for this hosting account. The administrator must have enabled the ASDesk SFTP service and its port.</p><pre id="cm-connection"></pre><div id="cm-sftp-rows"></div>
<form id="cm-sftp-form"><div class="cm-grid"><label>Folder inside your home<input name="directory" maxlength="512" placeholder="Leave empty for your home directory"></label><label>Ed25519 public key<textarea name="public_key" required maxlength="1024" rows="1" placeholder="ssh-ed25519 AAAA…"></textarea></label></div><p class="cm-note">Paste a public key only. Saving replaces this account’s existing SFTP key and enables access.</p><div class="cm-actions"><button class="cm-primary">Save and enable</button><button type="button" data-sftp-action="enable">Enable</button><button type="button" data-sftp-action="disable">Disable</button><button type="button" data-sftp-action="revoke">Revoke key</button></div></form></section>
@elseif($page==='cron')
<section><h2>Cron jobs</h2><p class="cm-note">Schedule commands to run as your hosting user. Choose a preset or a custom schedule, add the command to the editor, then validate and save.</p>
<div class="cm-grid" style="margin-bottom:12px"><label>Schedule preset<select id="cm-cron-preset"><option value="* * * * *">Every minute</option><option value="*/5 * * * *" selected>Every five minutes</option><option value="0 * * * *">Hourly</option><option value="0 2 * * *">Daily at 02:00</option><option value="0 2 * * 0">Weekly on Sunday at 02:00</option><option value="0 2 1 * *">Monthly on day 1 at 02:00</option><option value="custom">Custom schedule</option></select></label><label>Command<input id="cm-cron-command" maxlength="4096" placeholder="/usr/bin/date &gt;&gt; ~/cron.log 2&gt;&amp;1" autocomplete="off" spellcheck="false"></label></div>
<div id="cm-cron-custom" class="cm-cron-fields" hidden>
@foreach (['Minute (0–59)', 'Hour (0–23)', 'Day (1–31)', 'Month (1–12)', 'Weekday (0–7)'] as $label)
<label>{{ $label }}<input data-cron-field value="*" maxlength="120" autocomplete="off" spellcheck="false" aria-label="{{ $label }}"></label>
@endforeach
</div>
<p class="cm-note">Server timezone. Use full executable paths and redirect output to your own log. Custom schedules accept numbers, *, ranges, lists and steps; 0 and 7 both mean Sunday.</p>
<pre id="cm-cron-preview" class="cm-cron-preview" aria-live="polite">Enter a command to preview its schedule.</pre>
<button type="button" id="cm-cron-add">Add to editor</button>
<form id="cm-cron-form" style="margin-top:14px"><label>Crontab editor<textarea name="crontab" maxlength="65536" spellcheck="false" rows="7" aria-describedby="cm-cron-editor-help"></textarea></label><p id="cm-cron-editor-help" class="cm-note">Adding a line does not save it. Existing jobs, comments and environment settings stay in the editor. Edit or remove lines here; the server validates the complete crontab before saving.</p><div class="cm-actions"><button class="cm-primary">Validate and save</button></div></form></section>
<section><h2>Recent cron activity</h2><p class="cm-note">Command starts and finishes from Cronie over the last seven days (latest 2,000 service log entries, up to 50 matches). These events do not prove command success; check your configured output log.</p><div id="cm-cron-history" class="cm-table" role="region" tabindex="0" aria-label="Recent cron activity"></div></section>
@elseif($page==='protection')
<section><h2>Protected directories</h2><p class="cm-note">Visitors must enter the username and password for the protected folder. Existing files stay in place. Use HTTPS before enabling protection; HTTP Basic authentication does not encrypt passwords by itself.</p><div id="cm-protection-rows" class="cm-table"></div></section>
<section><h2>Add or update protection</h2><form id="cm-protection-form"><div class="cm-grid"><label>Website<select name="hostname" required></select></label><label>Website path<input name="path" required placeholder="e.g. /members" maxlength="512"></label><label>Username<input name="login" required pattern="[A-Za-z0-9_-]{1,32}" maxlength="32" autocomplete="off"></label></div><div class="cm-password-grid"><label>New directory password<input name="password" type="password" required minlength="12" maxlength="256" autocomplete="new-password"></label><label>Confirm password<input name="password_confirmation" type="password" required minlength="12" maxlength="256" autocomplete="new-password"></label></div><div class="cm-actions"><button type="button" id="cm-protection-generate">Generate password</button><button type="button" id="cm-protection-show" aria-pressed="false">Show passwords</button></div><p class="cm-note" id="cm-protection-password-note" role="status">Choose a separate username and password for visitors to this folder. Use 12–256 characters for the password.</p><p class="cm-note">Enter a path relative to the selected website’s document root. For example, /members requires an existing members folder inside that root. Use / to protect the whole website. Each path has one username and password. Saving the same path replaces both.</p><div class="cm-actions"><button class="cm-primary">Save protection</button></div></form></section>
@elseif($page==='backup')
<section><h2>Account backups</h2><p class="cm-note">Creates a native ASDesk account backup using the existing worker. Coverage depends on managed resources; review the backup before restoring. Backups contain sensitive account data—store downloads securely.</p><button type="button" id="cm-create-backup" class="cm-primary">Create backup</button></section>
<section><h2>Recent backups and operations</h2><div id="cm-history" class="cm-table"></div><p class="cm-note">Showing the latest 50 backup and restore operations for this account.</p></section>
@elseif($page==='restore')
<section><h2>Select backup</h2><p class="cm-note">Review verifies the archive and checksums without changing your account. Restore is available only from this account’s completed, local ASDesk backups.</p><form id="cm-review-form"><label>Backup<select name="backup_id" required></select></label><div class="cm-actions"><button class="cm-primary">Review backup</button></div></form></section>
<section id="cm-restore-section" hidden><h2>Verified backup contents</h2><div id="cm-review-contents"></div><form id="cm-restore-form"><div class="cm-grid"><label>Restore component<select name="operation"><option value="files">Website files</option><option value="database">Database into a new name</option><option value="mailbox">Messages into an existing mailbox</option></select></label><label data-restore-field="database" hidden>Database dump<select name="source_database"></select></label><label data-restore-field="database" hidden>New database suffix<input name="suffix" pattern="[a-z][a-z0-9_]{0,31}" maxlength="32"></label><label data-restore-field="mailbox" hidden>Mailbox archive<select name="mailbox"></select></label></div><p class="cm-note">Website restoration follows the native restore worker’s checks. Database restoration creates a new prefixed database. Mailbox restoration requires an active mailbox belonging to this account. Account credentials and administrator settings are not restored here.</p><label class="cm-check"><input type="checkbox" name="acknowledge" required>I have a current backup and understand this changes account data.</label><label>Type RESTORE to confirm<input name="confirmation" required pattern="RESTORE" autocomplete="off"></label><div class="cm-actions"><button class="cm-primary">Restore selected component</button></div></form></section>
<section><h2>Recent operations</h2><div id="cm-history" class="cm-table"></div></section>
@endif
</div>
<dialog data-client-management-dialog id="cm-progress"><div class="cm-dialog-head"><h2>Operation progress</h2><button type="button" data-close-progress>Close</button></div><progress></progress><p data-progress-message></p><details><summary>Show / hide details</summary><pre data-progress-details></pre></details></dialog>
<dialog data-client-management-dialog id="cm-confirm"><div class="cm-dialog-head"><h2>Confirm changes</h2></div><p data-confirm-message></p><div class="cm-actions"><button type="button" data-confirm-yes class="cm-primary">Continue</button><button type="button" data-confirm-no>Cancel</button></div></dialog>
</div></main>
@include('customer-workspace-script')
@include('client-management-script')
</body></html>
