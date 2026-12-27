<!doctype html><html lang="{{ app()->getLocale() }}"><head>
@include('asdesk-color-tokens')<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="csrf-token" content="{{ csrf_token() }}">
<title>File Management · ASDesk</title>
@vite(['resources/css/app.css','resources/js/app.js'])
@include('customer-workspace-assets')
<style>
#cft-root{max-width:1120px}#cft-root section{padding:18px;margin-bottom:16px}#cft-root h2{font-size:15px;margin-bottom:10px}
#cft-root label{display:grid;gap:5px;font-size:13px}#cft-root .cft-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,250px),1fr));gap:14px}
#cft-root .cft-actions{display:flex;align-items:center;flex-wrap:wrap;gap:8px;margin:14px 0}
#cft-root .cft-log-controls{display:grid;grid-template-columns:minmax(180px,1fr) minmax(140px,180px) auto auto;align-items:end;gap:14px}#cft-root .cft-log-controls button{min-height:36px;white-space:nowrap}@media(max-width:850px){#cft-root .cft-log-controls{grid-template-columns:repeat(2,minmax(0,1fr))}}@media(max-width:480px){#cft-root .cft-log-controls{grid-template-columns:1fr}}
#cft-root button{font-size:13px;padding:7px 12px;font-weight:500}#cft-root button:disabled{opacity:.5}
#cft-root .cft-primary{background:var(--color-primary);color:var(--color-on-primary);border-color:var(--color-border)}
#cft-root .cft-ftp-row{cursor:pointer}#cft-root .cft-ftp-row:focus-visible{outline:2px solid var(--color-focus-ring);outline-offset:-2px}#cft-root dialog dl{display:grid;grid-template-columns:100px minmax(0,1fr);gap:8px 14px}#cft-root dialog dd{margin:0;overflow-wrap:anywhere}
#cft-root input,#cft-root select{width:100%}#cft-root .cft-note{font-size:12px;line-height:1.6;color:var(--color-text-secondary);margin:10px 0}
#cft-root .cft-alert{background:var(--color-warning-bg);border:1px solid var(--color-warning);padding:12px;border-radius:6px;font-size:13px}
#cft-root pre{font:12px/1.6 ui-monospace,monospace;white-space:pre-wrap;overflow-wrap:anywhere;max-height:55dvh;overflow:auto;padding:12px;background:var(--color-surface-subtle);border-radius:4px}
#cft-root .cft-table{overflow:auto}#cft-root table{min-width:500px}#cft-status{font-size:13px;margin-bottom:12px}
#cft-root dialog{position:fixed;inset:0;transform:none;margin:auto;box-sizing:border-box;border:1px solid var(--color-border);border-radius:12px;padding:20px;width:94vw;max-width:var(--cft-dialog-width,800px);min-width:0;height:fit-content;max-height:90dvh;overflow:auto;background:var(--color-surface);color:var(--color-text)}@media(max-width:640px){#cft-root dialog{width:96vw;max-height:94dvh;padding:16px}}
#cft-root dialog::backdrop{background:color-mix(in srgb, var(--color-overlay) 40%, transparent)}#cft-progress-message{white-space:pre-line;overflow-wrap:anywhere}#cft-root progress{width:100%;height:9px;accent-color:var(--color-primary)}
#cft-root .cft-head{display:flex;align-items:center;justify-content:space-between;gap:14px;margin-bottom:14px}
#cft-root details{font-size:12px;margin-top:12px}#cft-root .cft-error{color:var(--color-danger)}#cft-root [hidden]{display:none!important}
#cft-root .cft-account-toolbar{display:flex;align-items:flex-end;gap:14px;flex-wrap:wrap}#cft-root .cft-account-toolbar>label{flex:1 1 280px;min-width:0}#cft-root .cft-account-toolbar>#cft-refresh{margin:0;min-height:36px;white-space:nowrap}#cft-root .cft-status-group{display:flex;align-items:center;gap:8px;font-size:13px;min-height:36px;max-width:100%}#cft-root #cft-status{display:inline-flex;align-items:center;margin:0;padding:4px 10px;border-radius:999px;border:1px solid var(--color-border);background:var(--color-surface-subtle);color:var(--color-text-secondary);font-size:12px;line-height:1.5;overflow-wrap:anywhere}#cft-root #cft-status[data-state=ready]{color:var(--color-success);border-color:var(--color-success);background:var(--color-surface-subtle)}#cft-root #cft-status[data-state=loading]{color:var(--color-link);border-color:var(--color-border);background:var(--color-active-bg)}#cft-root #cft-status[data-state=error]{color:var(--color-danger);border-color:var(--color-danger);background:var(--color-danger-bg)}@media(max-width:600px){#cft-root .cft-account-toolbar>label{flex-basis:100%}}
</style></head><body data-customer-role="client">
@include('customer-workspace-sidebar',['workspaceRole'=>'client'])
<main id="customer-content" class="customer-content">
@php($titles=['lock'=>'File System Lock','scan'=>'Antivirus Scan','ftp'=>'FTP Accounts','logs'=>'Log Viewer','repair'=>'Fix Permissions'])
@include('customer-client-header',['clientPageTitle'=>$titles[$page]])
<div class="customer-page-heading"><h1>{{ $titles[$page] }}</h1></div>
@php($workspacePaths = ['lock' => '/client/files/lock', 'scan' => '/client/files/scan', 'ftp' => '/client/files/ftp', 'logs' => '/client/files/logs', 'repair' => '/client/files/fix-permission'])
<div id="cft-root" data-page="{{ $page }}" data-base="{{ url($workspacePaths[$page].'/data') }}" data-token="{{ csrf_token() }}">
<section class="cft-account-toolbar"><label>Hosting account<select id="cft-account"><option value="">Choose account</option>@foreach($accounts as $account)<option value="{{ $account->id }}">{{ $account->username }} · {{ $account->primary_domain }}</option>@endforeach</select></label><button type="button" id="cft-refresh">Refresh</button><div class="cft-status-group"><span>Status:</span><span id="cft-status" data-state="idle" role="status" aria-live="polite"><span id="cft-status-text">Choose a hosting account</span></span></div></section>
<div id="cft-content" hidden>
<section><div class="{{ $page === 'logs' ? 'cft-log-controls' : 'cft-grid' }}"><label>Website<select id="cft-site"></select></label>
@if(in_array($page,['lock','scan','repair','ftp']))<label>Folder inside website<input id="cft-path" value="/" maxlength="512" placeholder="/assets"></label>@endif
@if($page==='logs')<label>Source<select id="cft-source"><option value="error">Error log</option><option value="access">Access log</option></select></label><button type="button" id="cft-load-log" class="cft-primary">Load log</button><button type="button" id="cft-enable-log">Enable dedicated logs</button>@endif
</div>
@if($page==='lock')
<p class="cft-alert">Lock makes the selected folder and its contents immutable. Uploads, application writes and updates will fail there. Unlock before repairing or restoring. Choose a static folder where possible.</p>
<p id="cft-lock-state" class="cft-note"></p><div class="cft-actions"><button type="button" data-job="lock" class="cft-primary">Lock folder</button><button type="button" data-job="unlock">Unlock managed folder</button></div>
<p class="cft-note">One locked folder per account. Limit: 10,000 entries. Symlinks, hard-linked files, mount crossings and unowned entries stop the operation and trigger rollback. Unlock restores only flags set by this tool.</p>
@elseif($page==='scan')
<p class="cft-note">Read-only ClamAV scan as your hosting user. Findings are reported; files are never deleted or quarantined. Signature downloads must finish before the first scan.</p><div class="cft-actions"><button type="button" data-job="scan" class="cft-primary">Start scan</button></div>
<p class="cft-note">Limits: 100 MiB per file, 200 MiB archive scan size, up to 850 seconds. Links and other mounts are excluded. Review output for skipped or unreadable files.</p>
@elseif($page==='repair')
<p class="cft-note">Sets account-owned website folders to 0755 and files to 0644. It does not reassign ownership, modify application content, repair databases or reset passwords.</p><div class="cft-actions"><button type="button" data-job="repair" class="cft-primary">Repair website permissions</button></div><p class="cft-note">Root-owned or foreign-owned files require administrator review. Unlock the website first.</p>
@elseif($page==='logs')

<p class="cft-note">Read-only tail of this website’s dedicated Nginx log, up to 32 KiB. Other websites and system logs are excluded.</p><pre id="cft-log"></pre>
@elseif($page==='ftp')
<p class="cft-note" id="cft-ftp-connection"></p><div id="cft-ftp-rows" class="cft-table"></div>
<form id="cft-ftp-form">
<label>Login suffix<input name="suffix" required pattern="[a-z][a-z0-9_]{0,15}" maxlength="16"></label>
<div class="cft-grid" style="margin-top:14px">
<label>FTP password<input name="password" type="password" required minlength="12" maxlength="128" autocomplete="new-password"></label>
<label>Confirm password<input name="password_confirmation" type="password" required minlength="12" maxlength="128" autocomplete="new-password"></label>
</div>
<div class="cft-actions"><button type="button" id="cft-ftp-generate">Generate password</button><button type="button" id="cft-ftp-show" aria-pressed="false">Show passwords</button></div>
<p class="cft-note" id="cft-ftp-password-note" role="status">Use 12–128 characters.</p>
<div class="cft-actions"><button type="submit" class="cft-primary">Create FTP login</button></div>
</form>
<p class="cft-note">The login is prefixed automatically. Up to ten logins per account. Connect using explicit FTP over TLS and enter the data folder. Disabling or removing a login blocks new sign-ins. Existing sessions continue until disconnected or idle timeout; other accounts’ sessions are not interrupted. Existing logins must be removed before changing their folder or password.</p>
@endif
</section>
<section id="cft-history-section" hidden><h2>Recent file jobs</h2><div id="cft-history" class="cft-actions"></div></section>
<section id="cft-result-section" hidden><h2>Last job result</h2><pre id="cft-result"></pre></section>
</div>
<dialog id="cft-dialog"><div class="cft-head"><h2>File operation</h2><button type="button" id="cft-close">Close</button></div><div id="cft-confirm-content"><p id="cft-confirm-message"></p><label>Type <strong id="cft-keyword"></strong><input id="cft-confirm-input" autocomplete="off"></label><div class="cft-actions"><button type="button" id="cft-apply" class="cft-primary">Apply</button></div></div><div id="cft-progress" hidden><progress></progress><p id="cft-progress-message"></p><details><summary>Show / hide details</summary><pre id="cft-progress-details"></pre></details></div></dialog>
</div></main>
@include('customer-workspace-script')
@include('client-file-tools-script')
</body></html>
