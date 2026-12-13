<label class="block text-sm">Website files
    <select name="delete_scope" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
        <option value="website_keep_files_v2">Keep website files (default)</option>
        <option value="website_files_backup_v3">Remove website files with a private recovery backup</option>
    </select>
</label>
<p class="text-sm">Removing files moves the website directory out of its live location into a private recovery backup. Shared directories and unsafe paths are refused.</p>
<label class="block text-sm">If removing website files, also type DELETE FILES
    <input name="files_confirmation" autocomplete="off" placeholder="DELETE FILES" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2">
</label>
