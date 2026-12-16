@php($editable = $domain && in_array($domain->kind, ['addon', 'subdomain', 'alias'], true) && in_array($domain->status, ['active', 'ssl_pending', 'dns_pending'], true) && in_array($account->status, ['active', 'ssl_pending'], true) && ! $busy)
<div data-domain-detail-key="{{ $domain ? 'site-'.$domain->id : 'primary-'.$account->id }}">
<style data-asdig-domain-compact>
#asdig-domain-dialog [data-domain-dialog-note]:empty { display:none; }
#asdig-domain-dialog [data-domain-dialog-body] { padding:20px; }
#asdig-domain-dialog [data-domain-detail-key] > h3 { font-size:14px; line-height:20px; }
#asdig-domain-dialog [data-domain-detail-key] > p { margin-top:4px; }
#asdig-domain-dialog [data-domain-detail-key] > dl { margin:12px 0 16px; gap:16px 24px; }
#asdig-domain-dialog [data-domain-detail-key] dt { font-size:12px; line-height:16px; }
#asdig-domain-dialog [data-domain-detail-key] dd { margin-top:4px; font-size:13px; line-height:20px; }
#asdig-domain-dialog [data-domain-detail-key] > div { padding-top:0; border-top:0; }
#asdig-domain-dialog [data-domain-detail-key] form h4 { font-size:13px; line-height:20px; }
#asdig-domain-dialog [data-domain-detail-key] form p { margin-top:8px; margin-bottom:8px; line-height:20px; }
#asdig-domain-dialog [data-domain-detail-key] form label { font-size:13px; font-weight:500; }
#asdig-domain-dialog [data-domain-detail-key] input:not([type=checkbox]):not([type=hidden]) { padding:7px 12px; font-size:13px; line-height:20px; }
#asdig-domain-dialog [data-domain-detail-key] button { padding:7px 12px; font-size:13px; line-height:20px; }
#asdig-domain-dialog [data-domain-detail-key] details { padding:16px 0 0; border:0; border-top:1px solid var(--color-border); border-radius:0; }
#asdig-domain-dialog [data-domain-detail-key] details summary { font-size:13px; line-height:20px; }
#asdig-domain-dialog [data-domain-detail-key] form + form { padding-top:16px; }
</style>
<h3 class="break-words text-xl font-semibold">{{ $domain?->name ?? $account->primary_domain }}</h3><p class="mt-2 text-sm text-slate-500">Owned by {{ $account->username }}</p><dl class="my-6 grid gap-5 sm:grid-cols-2">@foreach(['Type' => ($domain?->kind ?? 'primary'), 'Parent domain' => ($domain?->parent_domain ?? '—'), 'Document root' => ($domain?->kind === 'alias' ? 'Shared with target' : ($domain?->document_root ?? $account->document_root)), 'PHP' => ($domain?->php_version ?? $account->php_version), 'Status' => ($domain?->status ?? $account->status), 'SSL' => ($domain?->ssl_status ?? $account->ssl_status), 'DNS' => ($domain?->dns_status ?? 'not_checked')] as $label => $value)<div><dt class="text-xs text-slate-500">{{ $label }}</dt><dd class="mt-2 break-words text-sm font-medium">{{ $value }}</dd></div>@endforeach</dl>
@if(! $domain && $reseller)
<p>Primary domains are managed through Hosting Accounts.</p>
<a href="{{ route('reseller.accounts.show', $account, absolute: false) }}">Open Account</a>
@elseif(! $domain)
<p class="rounded-lg bg-blue-50 p-4 text-sm text-blue-800">Primary domains are managed through User Accounts. You can also edit their website path here.</p>
<a class="text-sm text-blue-700" href="{{ route('admin.security.ssl-certificates', ['tab' => 'autossl', 'target' => $domain ? 'site-'.$domain->id : 'account-'.$account->id], absolute: false) }}">Manage SSL certificates</a>
@if (in_array($account->status, ['active', 'ssl_pending'], true) && ! $busy)
<form data-domain-operation action="{{ route('admin.hosting-accounts.update', $account, absolute: false) }}" method="POST" class="mt-5 space-y-3">@csrf @method('PATCH')
<input type="hidden" name="action" value="edit"><input type="hidden" name="contact_name" value="{{ $account->contact_name }}"><input type="hidden" name="contact_email" value="{{ $account->contact_email }}"><input type="hidden" name="php_version" value="{{ $account->php_version }}"><input type="hidden" name="ssl_requested" value="{{ (int) $account->ssl_requested }}">
<h4 class="text-sm font-semibold">Edit Domain</h4><label class="block text-sm font-medium">Document root<input name="document_root" value="{{ $account->document_root ?? '/home/'.$account->username.'/public_html' }}" required maxlength="512" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm"></label>
<p class="text-xs leading-6 text-slate-500">Use an existing account-owned directory within the current account scope. Files are not moved. Symlinks and overlapping website paths are refused.</p><button type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Save Changes</button>
</form>
@else
<p class="mt-4 text-sm text-amber-800">Path editing is unavailable while the account is busy or suspended.</p>
@endif
<a href="{{ route('admin.hosting-accounts.show', $account, absolute: false) }}" class="mt-5 inline-block text-sm font-medium text-blue-600">Open Account</a>
@elseif($domain->kind === 'observed')<p class="rounded-lg bg-slate-50 p-4 text-sm text-slate-600">Existing site — read-only inventory. Its configuration has not been adopted or changed.</p>
@elseif(! $editable)<p class="rounded-lg bg-amber-50 p-4 text-sm text-amber-800">Another operation is running, or the account/domain is not ready for management. Check its creation progress before retrying.</p><a href="{{ route($reseller ? 'reseller.domains.show' : 'admin.domains.show', $domain, absolute: false) }}" class="mt-4 inline-block text-sm text-blue-600">Open Domain Progress</a>
@elseif($reseller && ! $reseller->allows('create'))
<p>This domain is read-only for your reseller login.</p>
@else
<div class="space-y-5 border-t border-slate-100 pt-5">
<form data-domain-operation action="{{ route($reseller ? 'reseller.domains.operations' : 'admin.domains.operations', $domain, absolute: false) }}" method="POST">@csrf<input type="hidden" name="action" value="ssl"><h4 class="text-sm font-semibold">SSL certificate</h4><p class="my-3 text-xs leading-6 text-slate-500">Retry DNS and certificate validation. {{ $domain->kind === 'alias' ? 'The alias becomes available after HTTPS is issued.' : 'HTTP stays available if SSL is pending.' }}</p><button type="submit" @disabled($domain->ssl_status === 'issued') class="rounded-lg border border-blue-200 px-4 py-2 text-sm font-semibold text-blue-700 disabled:opacity-40">{{ $domain->ssl_status === 'issued' ? 'SSL already issued' : 'Retry SSL' }}</button></form>
@if($domain->kind !== 'alias')
<form data-domain-operation action="{{ route($reseller ? 'reseller.domains.operations' : 'admin.domains.operations', $domain, absolute: false) }}" method="POST" class="space-y-3 border-t border-slate-100 pt-5">@csrf<input type="hidden" name="action" value="edit_root"><h4 class="text-sm font-semibold">Edit Domain</h4><label class="block text-sm font-semibold">Document root<input name="document_root" value="{{ $domain->document_root }}" maxlength="512" required class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm"></label><p class="text-xs leading-6 text-slate-500">Use an account-owned directory inside <code>/home/{{ $account->username }}/</code>. Missing directories are created as the hosting user. Files are not moved. Symlinks and overlapping websites are refused.</p><button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Save Changes</button></form>
@endif
<details class="rounded-lg border border-red-200 p-4"><summary class="cursor-pointer text-sm font-semibold text-red-700">{{ $domain->kind === 'alias' ? 'Remove Alias' : 'Delete Domain' }}</summary><form data-domain-operation action="{{ route($reseller ? 'reseller.domains.operations' : 'admin.domains.operations', $domain, absolute: false) }}" method="POST" class="mt-4 space-y-4">@csrf<input type="hidden" name="action" value="delete">@if($domain->kind === 'alias')
<input type="hidden" name="delete_scope" value="website_keep_files_v2">
<p>Remove this alias. The target website and its files are preserved.</p>
@else
@if($reseller)
<input type="hidden" name="delete_scope" value="website_keep_files_remove_empty_mail_v1">
<p>Deletion also removes an empty local mail registration owned by this account. Mailboxes, aliases, and external mail registrations require administrator review.</p>
@else
@include('domain-delete-files-option')
@endif
<p class="text-sm leading-6 text-slate-600">Remove this domain and its managed DNS records. Website files are kept by default. External DNS and certificates are retained. Remove dependent domains first.</p>
@endif<label class="block text-sm">Type <strong>DELETE</strong> to confirm<input name="confirmation" required pattern="DELETE" autocomplete="off" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2"></label><label class="flex gap-2 text-sm"><input type="checkbox" name="acknowledge" value="1" required>I understand this deletion scope.</label><button class="rounded-lg border border-red-200 px-4 py-2 text-sm font-semibold text-red-700">Confirm Deletion</button></form></details>
</div>
@endif
</div>
