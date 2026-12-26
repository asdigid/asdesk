@php
    $backupWorkspaceProvider = collect(app()->tagged(\App\Contracts\ClientBackupWorkspaceAccess::class))
        ->first(fn ($provider) => $provider->handlesRequest(request()));
@endphp
<div id="cm-root" class="cm-wrap" data-page="{{ $page }}" data-base="{{ url('/client/management') }}" data-token="{{ csrf_token() }}" @if($backupWorkspaceProvider) data-workspace-endpoint="{{ route($backupWorkspaceProvider->workspaceRouteName(), absolute: false) }}" @endif>
<div id="cb-account-home"><div class="cm-toolbar" id="cb-account-toolbar"><label>Hosting account<select id="cm-account"><option value="">Choose hosting account</option>@foreach($accounts as $account)<option value="{{ $account->id }}" data-user="{{ $account->username }}">{{ $account->username }} · {{ $account->primary_domain }}</option>@endforeach</select></label><button type="button" id="cm-refresh">Refresh</button></div></div>
<div id="cm-status" role="status" aria-live="polite">Choose a hosting account.</div>
<nav class="cb-tabs" aria-label="Backup sections"><button type="button" data-backup-tab="backup">Backup Manager</button><button type="button" data-backup-tab="automatic">Automatic Backup</button><button type="button" data-backup-tab="restore">Restore Backups</button></nav>
<div id="cm-content" hidden>
<div data-backup-panel="backup"><section><h2>Create new backup</h2><p class="cm-note">Create a full ASDesk account archive. Review its contents before restoring; coverage depends on managed resources.</p><button type="button" id="cm-create-backup" class="cm-primary">Create full account backup</button><p id="cb-entitlement" class="cm-note"></p></section></div>
<div data-backup-panel="automatic" hidden><section><h2>Automatic Backup</h2><p class="cm-note">Your administrator manages scheduling and retention. Times below use UTC.</p><div id="cb-automatic"></div></section></div>
<div data-backup-panel="restore" hidden><section><h2>Select backup</h2><p class="cm-note">Review verifies the archive and checksums without changing your account. Restore is available only from this account’s completed, local ASDesk backups.</p><form id="cm-review-form" class="cb-restore-grid"><label>Backup type<select id="cb-backup-type"><option value="">All backup types</option><option value="daily">Daily</option><option value="weekly">Weekly</option><option value="monthly">Monthly</option><option value="manual">Manual / Full account</option></select></label><label>Backup<select name="backup_id" required></select></label><div class="cm-actions"><button data-backup-review class="cm-primary">Review backup</button></div></form></section>
<section id="cm-restore-section" hidden><h2 id="cm-review-heading">Verified backup contents</h2><div id="cm-review-contents" role="region" aria-labelledby="cm-review-heading" tabindex="0"></div><div id="cm-review-notes"></div><form id="cm-restore-form">
<div class="grid gap-4 md:grid-cols-3">
<fieldset data-restore-card="files" class="rounded-lg border border-slate-200 p-4 disabled:opacity-60">
<legend>Website files</legend>
<label class="cm-check"><input type="checkbox" name="components[]" value="files"> Restore a missing website folder</label>
<p class="cm-note" data-website-backup-coverage hidden></p>
<div data-website-restore-options hidden>
<label>Sites to restore
<select data-website-restore-mode><option value="all">All eligible sites</option><option value="selected">Selected sites</option></select>
</label>
<div data-website-restore-choices hidden></div>
<p class="cm-note" data-website-restore-summary></p>
</div>
<div data-missing-file-restore hidden>
<label class="cm-check"><input type="checkbox" name="components[]" value="missing_files"> Restore selected missing files</label>
<label class="mt-3 block">Website<select data-missing-file-domain></select></label>
<label class="mt-3 block">Find a missing file<input type="search" data-missing-file-search placeholder="Filter by file path" autocomplete="off"></label>
<div data-missing-file-choices class="mt-2 max-h-64 overflow-auto rounded border border-slate-200 p-2"></div>
<p class="cm-note">Only files currently missing from the selected website can be restored. Existing files stay untouched.</p>
</div>
<p class="cm-note" data-restore-unavailable="files" hidden>No backed-up website files or missing website folders are available for restore.</p>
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
