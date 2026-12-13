<button type="button" command="show-modal" commandfor="managed-mail-setup"
    class="rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white">Set Up Mail and Webmail</button>
<dialog id="managed-mail-setup" aria-labelledby="managed-mail-setup-title" closedby="none"
    class="asdig-discard-dialog rounded-xl border border-slate-200 bg-white p-6 text-left">
    <h2 id="managed-mail-setup-title" class="text-lg font-semibold">Set Up Mail and Webmail</h2>
    <form data-mail-settings-form method="post" action="{{ route('admin.email.operations.store', absolute: false) }}" class="mt-4 space-y-3">
        @csrf
        <input type="hidden" name="action" value="managed_mail_setup">
        <label class="block text-sm font-semibold" for="managed-mail-certificate-email">Mail certificate contact email</label>
        <input id="managed-mail-certificate-email" name="certificate_email" type="email" required maxlength="254"
            value="{{ old('certificate_email', $mailSetupContact) }}"
            class="block w-full rounded-lg border border-slate-300 px-3 py-2">
        @error('certificate_email') <p role="alert">{{ $message }}</p> @enderror
        @error('action') <p role="alert">{{ $message }}</p> @enderror
        <p data-mail-settings-error role="alert" hidden></p>
        <button type="submit" class="rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white">Start Setup</button>
        <button type="button" command="close" commandfor="managed-mail-setup">Close</button>
    </form>
</dialog>
