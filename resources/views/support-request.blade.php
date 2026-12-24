<section class="max-w-3xl space-y-4 rounded-lg border border-slate-200 bg-white p-5" data-support-request data-panel="{{ $supportPanel }}">
    <h2 class="text-lg font-semibold">Prepare a support request</h2>
    <p>Describe what happened and include the affected website and any error message. Leave out passwords, tokens, and private keys.</p>
    <div class="space-y-3" data-support-fields hidden>
        <label class="block">Subject
            <input data-support-subject class="block w-full rounded border border-slate-200 p-2" maxlength="120">
        </label>
        <label class="block">Website or account
            <input data-support-site class="block w-full rounded border border-slate-200 p-2" maxlength="255">
        </label>
        <label class="block">What happened?
            <textarea data-support-details class="block w-full rounded border border-slate-200 p-2" rows="5" maxlength="3000"></textarea>
        </label>
    </div>
    <label class="block">Message to share
        <textarea data-support-message class="block w-full rounded border border-slate-200 p-2" rows="9" placeholder="Write your support request here"></textarea>
    </label>
    @if (filter_var(config('asdig-support.address'), FILTER_VALIDATE_EMAIL))
        <a data-support-email data-address="{{ config('asdig-support.address') }}" class="inline-block underline" href="mailto:{{ config('asdig-support.address') }}">Open email draft</a>
    @else
        <p class="text-sm">Copy your message and send it through your usual support channel.</p>
    @endif
</section>
<script>
(() => {
    const root = document.querySelector('[data-support-request]');
    const fields = root.querySelector('[data-support-fields]');
    const subject = fields.querySelector('[data-support-subject]');
    const site = fields.querySelector('[data-support-site]');
    const details = fields.querySelector('[data-support-details]');
    const message = root.querySelector('[data-support-message]');
    const email = root.querySelector('[data-support-email]');

    const updateEmail = () => {
        if (email) {
            const title = subject.value.trim() || 'ASDesk support request';
            email.href = 'mailto:' + email.dataset.address + '?subject=' + encodeURIComponent(title) + '&body=' + encodeURIComponent(message.value);
        }
    };

    const updateMessage = () => {
        const lines = ['Panel: ' + root.dataset.panel];
        if (subject.value.trim()) lines.push('Subject: ' + subject.value.trim());
        if (site.value.trim()) lines.push('Website or account: ' + site.value.trim());
        if (details.value.trim()) lines.push('', details.value.trim());
        message.value = lines.join('\n');
        updateEmail();
    };

    fields.addEventListener('input', updateMessage);
    message.addEventListener('input', updateEmail);
    fields.hidden = false;
    message.readOnly = true;
    updateMessage();
})();
</script>
