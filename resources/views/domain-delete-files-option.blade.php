<label class="block text-sm">Website files
    <select name="delete_scope" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
        <option value="website_cascade_mail_v3">Delete domain and all mail resources (keep website files)</option>
        <option value="website_files_backup_v4">Delete domain and all mail resources; back up website files</option>
    </select>
</label>
<p class="text-sm">Removing files moves the website directory out of its live location into a private recovery backup. Shared directories and unsafe paths are refused.</p>
<p class="text-sm text-red-700">Deleting the domain also removes its mail domains, mailboxes, and aliases, including resources under its subdomains. Mailbox contents are saved in a private recovery archive before removal. Managed DNS records are removed; external DNS and certificates are retained.</p>
<label class="block text-sm">If removing website files, also type DELETE FILES
    <input name="files_confirmation" autocomplete="off" placeholder="DELETE FILES" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2">
</label>
