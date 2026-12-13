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
#cm-root label{display:grid;gap:5px}#cm-root label.cm-check{display:flex;align-items:center;gap:8px}
#cm-root input,#cm-root select,#cm-root textarea{width:100%}#cm-root input[type=checkbox]{width:auto}
#cm-root .cm-primary{background:var(--color-primary);color:var(--color-on-primary);border-color:var(--color-border)}
#cm-root button{padding:7px 12px;font-size:13px;font-weight:500}
#cm-root button:disabled{opacity:.5;cursor:wait}.cm-actions{display:flex;align-items:center;flex-wrap:wrap;gap:8px;margin-top:14px}
#cm-root .cm-table{overflow:auto}#cm-root table{min-width:560px}#cm-root td{overflow-wrap:anywhere}
#cm-root td button{border:0;background:transparent;padding:3px 6px}
#cm-root .cm-error{color:var(--color-danger);background:var(--color-surface-subtle);border:1px solid var(--color-border);border-radius:6px;padding:10px}
#cm-root textarea{min-height:240px;font:13px/1.6 ui-monospace,monospace}
#cm-root dialog{border:1px solid var(--color-border);border-radius:9px;padding:20px;width:min(640px,calc(100% - 24px));max-height:85dvh;overflow:auto;background:var(--color-surface);color:var(--color-text)}
#cm-root dialog::backdrop{background:color-mix(in srgb, var(--color-overlay) 40%, transparent)}
#cm-root .cm-dialog-head{display:flex;justify-content:space-between;align-items:center;gap:16px;margin-bottom:14px}
#cm-root progress{width:100%;height:9px;accent-color:var(--color-primary)}#cm-root details{font-size:12px;margin-top:12px}
#cm-root .cm-metric{font-size:23px;font-weight:600;color:var(--color-link)}
#cm-root pre{white-space:pre-wrap;overflow-wrap:anywhere;background:var(--color-surface-subtle);padding:10px;border-radius:4px;font-size:12px}
#cm-status{font-size:13px;margin-bottom:14px}#cm-root [hidden]{display:none!important}
#cm-review-contents{max-height:min(22rem,50vh);overflow:auto}
#cm-review-contents th{position:sticky;top:0;background:var(--color-surface-subtle)}
#cm-review-notes:not(:empty){margin:8px 0 14px}
#cm-root .cb-restore-choices{max-height:min(14rem,40vh);overflow:auto;overflow-wrap:anywhere}
#cm-root .cb-restore-choices > div + div{margin-top:4px}
#cm-root{max-width:1120px}#cm-root .cm-primary{background:var(--color-primary);border-color:var(--color-border)}#cm-root progress{accent-color:var(--color-primary)}#cm-root section{border:1px solid var(--color-border);border-radius:10px;background:var(--color-surface);padding:20px}#cm-root .cb-tabs{display:flex;gap:4px;overflow:auto;border-bottom:1px solid var(--color-border);margin-bottom:20px}#cm-root .cb-tabs button{border:0;border-radius:0;background:transparent;padding:12px;color:var(--color-text-secondary);white-space:nowrap}#cm-root .cb-tabs button[aria-current]{color:var(--color-link);border-bottom:2px solid var(--color-border);font-weight:600}#cm-root table{width:100%;border-collapse:collapse;text-align:left;font-size:13px}#cm-root :is(td,th){padding:10px 12px;border-bottom:1px solid var(--color-border)}#cm-root th{background:var(--color-surface-subtle);font-size:12px}#cm-root #cm-progress{width:min(560px,94vw)}#cm-root #cm-history a{color:var(--color-link);padding:4px 8px}#cm-root #cb-search{max-width:280px;font-size:13px}
#cm-root .cb-restore-grid{display:grid;grid-template-columns:minmax(0,1fr) minmax(150px,.7fr) minmax(0,1.2fr);gap:14px;align-items:end}#cm-root #cb-restore-account .cm-toolbar{display:flex;margin:0;align-items:end;gap:8px}#cm-root #cb-restore-account .cm-toolbar label{min-width:0;max-width:none}#cm-root .cb-restore-grid>.cm-actions{grid-column:1/-1}#cm-root .cb-operation-history>summary{font-size:13px;font-weight:600;cursor:pointer;padding:12px 0}#cm-root dialog h2{margin:0}@media(max-width:760px){#cm-root .cb-restore-grid{grid-template-columns:1fr}#cm-root #cb-restore-account .cm-toolbar{flex-wrap:nowrap}}
dialog[data-client-backup-dialog]{box-sizing:border-box;border:1px solid var(--color-border);border-radius:12px;padding:20px;background:var(--color-surface);color:var(--color-text);box-shadow:0 20px 60px color-mix(in srgb, var(--color-shadow) 14.9%, transparent);max-width:calc(100vw - 24px)!important;max-height:calc(100dvh - 32px)!important}dialog[data-client-backup-dialog]:not([open]){display:none!important}dialog[data-client-backup-dialog]::backdrop{background:color-mix(in srgb, var(--color-overlay) 45%, transparent)}dialog[data-client-backup-dialog] .cm-dialog-head{display:flex;align-items:center;justify-content:space-between;gap:16px;margin-bottom:16px}dialog[data-client-backup-dialog] h2{margin:0;font-size:16px;font-weight:600}dialog[data-client-backup-dialog] button{padding:7px 12px;font-size:13px;border:1px solid var(--color-border);border-radius:6px;background:var(--color-surface)}dialog[data-client-backup-dialog] .cm-primary{background:var(--color-primary);border-color:var(--color-border);color:var(--color-on-primary)}dialog[data-client-backup-dialog] .cm-actions{display:flex;gap:10px;margin-top:16px}dialog[data-client-backup-dialog] progress{display:block;width:100%;height:9px;accent-color:var(--color-primary);margin:14px 0}dialog[data-client-backup-dialog] details{font-size:12px;margin-top:12px}dialog[data-client-backup-dialog] pre{font-size:12px;line-height:1.6;white-space:pre-wrap;overflow-wrap:anywhere;background:var(--color-surface-subtle);padding:12px;border-radius:6px}dialog[data-client-backup-dialog] [hidden]{display:none!important}
</style>
</head><body data-customer-role="client">
@include('customer-workspace-sidebar',['workspaceRole'=>'client','canOpenReseller'=>$canOpenReseller,'canOpenClient'=>true])
<main id="customer-content" class="customer-content">
@php($titles=['disk'=>'Disk Usage','sftp'=>'SFTP Accounts','protection'=>'Directory Protection','backup'=>'Backup & Restore','restore'=>'Backup & Restore','cron'=>'Scheduled Tasks'])
@include('customer-client-header',['clientPageTitle'=>$titles[$page]])
<div class="customer-page-heading"><h1>{{ $titles[$page] }}</h1></div>
<div id="cm-root" class="cm-wrap" data-page="{{ $page }}" data-base="{{ url('/client/management') }}" data-token="{{ csrf_token() }}">
<div id="cb-account-home"><div class="cm-toolbar" id="cb-account-toolbar"><label>Hosting account<select id="cm-account"><option value="">Choose hosting account</option>@foreach($accounts as $account)<option value="{{ $account->id }}" data-user="{{ $account->username }}">{{ $account->username }} · {{ $account->primary_domain }}</option>@endforeach</select></label><button type="button" id="cm-refresh">Refresh</button></div></div>
<div id="cm-status" role="status" aria-live="polite">Choose a hosting account.</div>
<nav class="cb-tabs" aria-label="Backup sections"><button type="button" data-backup-tab="backup">Backup Manager</button><button type="button" data-backup-tab="automatic">Automatic Backup</button><button type="button" data-backup-tab="restore">Restore Backups</button></nav>
<div id="cm-content" hidden>
<div data-backup-panel="backup"><section><h2>Create new backup</h2><p class="cm-note">Create a full ASDesk account archive. Review its contents before restoring; coverage depends on managed resources.</p><button type="button" id="cm-create-backup" class="cm-primary">Create full account backup</button><p id="cb-entitlement" class="cm-note"></p></section></div>
<div data-backup-panel="automatic" hidden><section><h2>Automatic Backup</h2><p class="cm-note">Your administrator manages scheduling and retention. Times below use UTC.</p><div id="cb-automatic"></div></section></div>
<div data-backup-panel="restore" hidden><section><h2>Select backup</h2><p class="cm-note">Review verifies the archive and checksums without changing your account. Restore is available only from this account’s completed, local ASDesk backups.</p><form id="cm-review-form" class="cb-restore-grid"><div id="cb-restore-account"></div><label>Backup type<select id="cb-backup-type"><option value="">All backup types</option><option value="daily">Daily</option><option value="weekly">Weekly</option><option value="monthly">Monthly</option><option value="manual">Manual / Full account</option></select></label><label>Backup<select name="backup_id" required></select></label><div class="cm-actions"><button data-backup-review class="cm-primary">Review backup</button></div></form></section>
<section id="cm-restore-section" hidden><h2 id="cm-review-heading">Verified backup contents</h2><div id="cm-review-contents" role="region" aria-labelledby="cm-review-heading" tabindex="0"></div><div id="cm-review-notes"></div><form id="cm-restore-form">
<div class="grid gap-4 md:grid-cols-3">
<fieldset data-restore-card="files" class="rounded-lg border border-slate-200 p-4 disabled:opacity-60">
<legend>Website files</legend>
<label class="cm-check"><input type="checkbox" name="components[]" value="files"> Restore website files</label>
<p class="cm-note" data-website-backup-coverage hidden></p>
<div data-website-restore-options hidden>
<label>Sites to restore
<select data-website-restore-mode><option value="all">All eligible sites</option><option value="selected">Selected sites</option></select>
</label>
<div data-website-restore-choices hidden></div>
<p class="cm-note" data-website-restore-summary></p>
</div>
<p class="cm-note" data-restore-unavailable="files" hidden>No eligible missing website directories were found. Review a backup that contains the registered website paths.</p>
</fieldset>
<fieldset data-restore-card="database" class="rounded-lg border border-slate-200 p-4 disabled:opacity-60" disabled>
<legend>Database</legend>
<label class="cm-check"><input type="checkbox" name="components[]" value="database"> Restore databases into new names</label>
<p class="cm-note" data-restore-unavailable="database" hidden>This backup has no database dump.</p>
<div data-restore-field="database" hidden></div>
</fieldset>
<fieldset data-restore-card="mailbox" class="rounded-lg border border-slate-200 p-4 disabled:opacity-60" disabled>
<legend>Mailbox</legend>
<label class="cm-check"><input type="checkbox" name="components[]" value="mailbox"> Restore messages into existing mailboxes</label>
<p class="cm-note" data-restore-unavailable="mailbox" hidden>This backup has no mailbox archive.</p>
<p class="cm-note" data-restore-mailbox-note hidden>Only verified archives for active mailboxes on this account can be selected.</p>
<label data-mailbox-mode hidden>Mailbox restore mode
<select name="mailbox_mode" disabled>
<option value="existing">Restore messages to existing mailboxes</option>
<option value="full">Full mailbox restore</option>
</select>
</label>
<p class="cm-note" data-mailbox-full-note hidden>Missing mailboxes will be recreated. Set a new password before signing in.</p>
<div data-restore-field="mailbox" hidden></div>
</fieldset>
</div>
<fieldset data-restore-confirmation hidden disabled>
<legend>Confirm restore</legend>
<label class="cm-check"><input type="checkbox" name="acknowledge" required>I have a current backup and understand this changes account data.</label>
<label>Type RESTORE to confirm<input name="confirmation" required pattern="RESTORE" autocomplete="off"></label>
</fieldset>
<div class="cm-actions">
<button type="submit" data-restore-submit class="cm-primary" disabled>Review selected components</button>
</div>
</form></section>
</div>
<section><h2>Available backups</h2><div id="cb-backup-list" class="cm-table"></div><p id="cb-empty-backups" class="cm-note"></p></section>
<details class="cb-operation-history"><summary>Backup & restore operation history</summary><section><div class="cm-dialog-head"><h2>Recent operations</h2><input id="cb-search" placeholder="Search operation or status" aria-label="Search history"></div><div id="cm-history" class="cm-table"></div><p class="cm-note">Latest 200 operations. Failed and removed archives appear here for reference.</p></section></details>
</div>
<dialog id="cm-progress" style="position:fixed!important;inset:auto!important;top:50%!important;left:50%!important;transform:translate(-50%,-50%)!important;margin:0!important;width:min(560px,94vw)!important;height:fit-content;max-height:90dvh;overflow:auto"><div class="cm-dialog-head"><h2>Operation progress</h2><button type="button" data-close-progress>Close</button></div><progress></progress><p data-progress-message></p><details><summary>Show / hide details</summary><pre data-progress-details></pre></details></dialog>
<dialog id="cm-confirm" style="position:fixed!important;inset:auto!important;top:50%!important;left:50%!important;transform:translate(-50%,-50%)!important;margin:0!important;width:min(640px,94vw)!important;height:fit-content;max-height:90dvh;overflow:auto"><div class="cm-dialog-head"><h2>Confirm changes</h2></div><p data-confirm-message></p><div class="cm-actions"><button type="button" data-confirm-yes class="cm-primary">Continue</button><button type="button" data-confirm-no>Cancel</button></div></dialog>
</div></main>
@include('customer-workspace-script')
@include('client-backup-workspace-script')
</body></html>
