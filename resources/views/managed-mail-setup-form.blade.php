<form data-mail-settings-form method="post" action="{{ route('admin.email.operations.store', absolute: false) }}" class="my-4 space-y-3 rounded-xl border border-slate-200 bg-white p-4">
    @csrf
    <input type="hidden" name="action" value="managed_mail_setup">
    <label class="block text-sm font-semibold" for="managed-mail-certificate-email">Mail certificate contact email</label>
    <input id="managed-mail-certificate-email" name="certificate_email" type="email" required maxlength="254"
        value="{{ old('certificate_email', $mailSetupContact) }}"
        class="block w-full rounded-lg border border-slate-300 px-3 py-2">
    @error('certificate_email') <p role="alert">{{ $message }}</p> @enderror
    @error('action') <p role="alert">{{ $message }}</p> @enderror
    <p data-mail-settings-error role="alert" hidden></p>
    <button type="submit" class="rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white">Set Up Mail and Webmail</button>
</form>
