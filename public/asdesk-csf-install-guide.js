(() => {
    const opener = document.querySelector('[data-csf-install-open]');
    const dialog = document.getElementById('csf-install-guide');
    if (!opener || typeof dialog?.showModal !== 'function') return;

    opener.addEventListener('click', (event) => {
        if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        dialog.showModal();
    });
})();

(() => {
    const dialog = document.getElementById('csf-confirm-action');
    if (typeof dialog?.showModal !== 'function') return;

    const details = dialog.querySelector('#csf-confirm-details');
    let pending;
    for (const form of document.querySelectorAll('#main-content form[data-csf-confirm]')) {
        const typed = form.querySelector('[data-csf-typed-confirm]');
        const confirmation = typed.querySelector('input');
        typed.hidden = true;
        confirmation.disabled = true;

        form.addEventListener('submit', event => {
            if (!confirmation.disabled) return;
            event.preventDefault();
            event.stopImmediatePropagation();
            if (dialog.open) return;

            const submitter = event.submitter;
            if (form.dataset.csfConfirm === 'INSTALL') {
                const ssh = form.elements.namedItem('ssh_port').value;
                const panel = form.elements.namedItem('panel_port').value;
                details.textContent = `Install CSF in testing mode with SSH port ${ssh} and panel port ${panel}?`;
            } else {
                const action = submitter?.textContent.trim();
                if (!action) return;
                details.textContent = `Run “${action}” on this server?`;
            }
            pending = {form, submitter, confirmation};
            dialog.returnValue = 'cancel';
            dialog.showModal();
        });
    }

    dialog.addEventListener('close', () => {
        const action = pending;
        pending = null;
        if (!action || dialog.returnValue !== 'confirm' || !action.form.isConnected) return;

        const {form, submitter, confirmation} = action;
        confirmation.value = form.dataset.csfConfirm;
        confirmation.disabled = false;
        try {
            form.requestSubmit(submitter || undefined);
        } finally {
            confirmation.disabled = true;
            confirmation.value = '';
        }
    });
})();

(() => {
    const dialog = document.getElementById('csf-install-progress');
    const installer = document.getElementById('csf-panel-installer');
    if (typeof dialog?.showModal !== 'function' || !window.fetch || !AbortSignal.timeout) return;

    const title = dialog.querySelector('#csf-progress-title');
    const status = dialog.querySelector('[data-csf-progress-status]');
    const log = dialog.querySelector('[data-csf-progress-log]');
    const copy = dialog.querySelector('[data-csf-copy-log]');
    const copyFeedback = dialog.querySelector('[data-csf-copy-feedback]');
    const close = dialog.querySelector('[data-csf-close-progress]');
    const dismiss = dialog.querySelector('[data-csf-dismiss-progress]');
    const check = dialog.querySelector('[data-csf-check-progress]');
    const view = installer?.querySelector('[data-csf-view-progress]');
    const form = installer?.querySelector('[data-csf-install-form]');
    const statusURL = dialog.dataset.statusUrl;
    let timer;
    let deadline;
    let controlJob;

    function renderLog(output) {
        // Strip ANSI control sequences from terminal output.
        const clean = output.replace(/\x1b\[[0-?]*[ -/]*[@-~]/g, '');
        if (log.textContent !== clean) {
            const follow = log.scrollHeight - log.scrollTop - log.clientHeight < 24;
            log.textContent = clean;
            if (follow) log.scrollTop = log.scrollHeight;
        }
        copy.disabled = !clean.trim();
    }

    async function request(url, options = {}) {
        const response = await fetch(url, {
            credentials: 'same-origin', cache: 'no-store', redirect: 'error',
            headers: {Accept: 'application/json'}, signal: AbortSignal.timeout(30000),
            ...options,
        });
        const data = await response.json();
        if (!response.ok) {
            throw Error(data.message || 'The installer request failed.');
        }
        return data;
    }

    function finish(message, statusUnknown = false) {
        status.textContent = message;
        close.disabled = dismiss.disabled = false;
        check.hidden = !statusUnknown;
    }

    async function poll() {
        if (!dialog.open || !dialog.isConnected) return;
        try {
            const url = new URL(statusURL, location.href);
            if (controlJob) url.searchParams.set('job', controlJob);
            const data = await request(url);
            if (!dialog.open || !dialog.isConnected) return;
            if (typeof data.log === 'string') renderLog(data.log);
            if (data.running) {
                status.textContent = controlJob ? 'CSF action is running…' : 'Installation is running…';
                deadline = Date.now() + 20000;
            } else if (data.result) {
                const label = controlJob ? 'CSF action' : 'Installation';
                finish(data.result === 'success' ? `${label} completed.` : `${label} failed. Review the output below.`);
                return;
            } else if (Date.now() >= deadline) {
                finish('No job result is available yet.', true);
                return;
            }
        } catch {
            if (Date.now() >= deadline) {
                finish('Could not read job status. Check again to see the latest result.', true);
                return;
            }
        }
        timer = setTimeout(poll, 1500);
    }

    function followProgress() {
        clearTimeout(timer);
        close.disabled = dismiss.disabled = true;
        check.hidden = true;
        deadline = Date.now() + 20000;
        void poll();
    }

    function openProgress() {
        controlJob = undefined;
        title.textContent = 'CSF installation';
        status.textContent = 'Checking installation status…';
        copyFeedback.textContent = '';
        dialog.showModal();
        followProgress();
    }

    for (const element of installer?.querySelectorAll('[data-csf-inline-progress]') ?? []) element.hidden = true;
    if (view) {
        view.hidden = false;
        view.addEventListener('click', openProgress);
    }
    renderLog(log.textContent);
    copy.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(log.textContent);
            copyFeedback.textContent = 'Log copied.';
        } catch {
            log.focus();
            const range = document.createRange();
            range.selectNodeContents(log);
            const selection = window.getSelection();
            selection.removeAllRanges();
            selection.addRange(range);
            copyFeedback.textContent = 'Log selected. Copy it using your device.';
        }
    });
    check.addEventListener('click', followProgress);
    close.addEventListener('click', () => dialog.close());
    dismiss.addEventListener('click', () => dialog.close());
    dialog.addEventListener('cancel', event => {
        if (close.disabled) event.preventDefault();
    });
    dialog.addEventListener('close', () => {
        clearTimeout(timer);
        if (document.dispatchEvent(new Event('asdig-csf-refresh', {cancelable: true}))) {
            location.assign(statusURL);
        }
    });

    form?.addEventListener('submit', async event => {
        event.preventDefault();
        if (dialog.open) return;
        controlJob = undefined;
        title.textContent = 'CSF installation';
        renderLog('');
        copyFeedback.textContent = '';
        status.textContent = 'Submitting installation…';
        close.disabled = dismiss.disabled = true;
        check.hidden = true;
        dialog.showModal();
        try {
            await request(form.action, {method: 'POST', body: new FormData(form)});
        } catch (error) {
            finish(error.message || 'Could not submit the installation request.', true);
            return;
        }
        status.textContent = 'Installation queued…';
        followProgress();
    });

    const controls = document.querySelector('[data-csf-control-form]');
    controls?.addEventListener('submit', async event => {
        const submitter = event.submitter;
        if (!submitter) return;
        event.preventDefault();
        if (dialog.open) return;

        controlJob = Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('');
        const body = new FormData(controls);
        body.set('operation', submitter.value);
        body.set('job', controlJob);
        title.textContent = submitter.textContent.trim();
        status.textContent = 'Submitting CSF action…';
        copyFeedback.textContent = '';
        renderLog('');
        close.disabled = dismiss.disabled = true;
        check.hidden = true;
        dialog.showModal();

        try {
            await request(controls.action, {method: 'POST', body});
        } catch (error) {
            finish(error.message || 'Could not confirm that the CSF action started.', true);
            return;
        }
        status.textContent = 'CSF action queued…';
        followProgress();
    });

    if (installer?.dataset.installRunning === '1') openProgress();
})();

(() => {
    const menu = document.querySelector('[data-csf-config-files]');
    const modal = document.getElementById('csf-config-modal');
    if (!menu || typeof modal?.showModal !== 'function' || !window.fetch || !AbortSignal.timeout) return;

    const title = modal.querySelector('#csf-config-title');
    const status = modal.querySelector('[data-csf-config-status]');
    const output = modal.querySelector('[data-csf-config-output]');
    const editor = modal.querySelector('[data-csf-port-editor]');
    const save = editor.querySelector('button');
    const fileEditor = modal.querySelector('[data-csf-file-editor]');
    const content = fileEditor.querySelector('textarea');
    const saveFile = fileEditor.querySelector('button');
    let file;
    let revision;
    let original;
    let lineEnding;

    const dirty = () => !fileEditor.hidden && content.value !== original;
    function syncButtons() {
        saveFile.disabled = saving || !dirty();
        save.disabled = saving || dirty();
        content.readOnly = saving;
        for (const button of modal.querySelectorAll('form[method="dialog"] button')) {
            button.disabled = saving;
        }
    }
    let requestNumber = 0;
    let saving = false;

    async function post(form, operation, fields = {}) {
        const body = new FormData(form);
        body.set('operation', operation);
        for (const [key, value] of Object.entries(fields)) body.set(key, value);
        const response = await fetch(form.action, {
            method: 'POST', body, credentials: 'same-origin', cache: 'no-store',
            headers: {Accept: 'application/json'}, signal: AbortSignal.timeout(30000),
        });
        const data = await response.json();
        if (!response.ok || !data.ok) throw Error(data.message || 'The configuration request failed.');
        return data;
    }

    async function load(operation, successMessage = '') {
        const request = ++requestNumber;
        try {
            const result = await post(menu, operation);
            if (!modal.open || request !== requestNumber) return;
            file = operation;
            revision = result.revision;
            fileEditor.hidden = !revision;
            output.hidden = Boolean(revision);
            if (revision) {
                const bytes = Uint8Array.from(atob(result.encoded_content), character => character.charCodeAt(0));
                const source = new TextDecoder('utf-8', {ignoreBOM: true}).decode(bytes);
                lineEnding = source.includes('\r\n') && !source.replaceAll('\r\n', '').includes('\n') ? '\r\n' : '\n';
                content.value = source;
                original = content.value;
            } else {
                output.textContent = result.output || 'This file is empty.';
            }
            syncButtons();
            status.textContent = successMessage || (!revision ? 'Preview only. This file exceeds the editor limit or is not UTF-8 text.' : '');
            if (operation !== 'config') return;
            if (!result.ports?.ok) {
                status.textContent = [successMessage, result.ports?.message || 'Port settings are unavailable.'].filter(Boolean).join(' ');
                editor.hidden = true;
                return;
            }
            for (const field of editor.querySelectorAll('[data-csf-setting]')) {
                const key = field.dataset.csfSetting;
                const value = result.ports.settings[key];
                field.textContent = key === 'TESTING' ? ({'1': 'On', '0': 'Off'}[value] || 'Unknown') : value;
            }
            editor.hidden = false;
        } catch (error) {
            if (!modal.open || request !== requestNumber) return;
            status.textContent = [successMessage, error.message || 'Could not load the configuration file.'].filter(Boolean).join(' ');
        }
    }

    menu.addEventListener('submit', event => {
        if (!event.submitter) return;
        event.preventDefault();
        if (modal.open) return;
        title.textContent = event.submitter.textContent.trim();
        status.textContent = 'Loading configuration…';
        editor.hidden = true;
        output.hidden = true;
        fileEditor.hidden = true;
        modal.showModal();
        void load(event.submitter.value);
    });

    editor.addEventListener('submit', async event => {
        event.preventDefault();
        if (saving || dirty()) return;
        saving = true;
        syncButtons();
        status.textContent = 'Saving ports…';
        try {
            const result = await post(editor, 'add-tcp-ports');
            await load('config', result.message);
        } catch (error) {
            status.textContent = error.message || 'Could not save port settings.';
        } finally {
            saving = false;
            syncButtons();
        }
    });

    content.addEventListener('input', syncButtons);

    fileEditor.addEventListener('submit', async event => {
        event.preventDefault();
        if (saving || !dirty()) return;
        const draft = content.value;
        const bytes = new TextEncoder().encode(draft.replaceAll('\n', lineEnding));
        if (bytes.length > 262144) {
            status.textContent = 'The file exceeds the 256 KiB editor limit.';
            return;
        }
        let binary = '';
        for (const byte of bytes) binary += String.fromCharCode(byte);
        saving = true;
        syncButtons();
        status.textContent = 'Saving changes…';
        try {
            const result = await post(fileEditor, 'save-file', {
                file, revision, encoded_content: btoa(binary),
            });
            revision = result.revision;
            original = draft;
            if (file === 'config') {
                editor.hidden = true;
                await load(file, result.message);
            } else {
                status.textContent = result.message;
            }
        } catch (error) {
            status.textContent = error.message || 'Could not save the configuration file.';
        } finally {
            saving = false;
            syncButtons();
        }
    });

    function confirmClose(event) {
        if (saving || (dirty() && !window.confirm('Discard unsaved changes?'))) event.preventDefault();
    }

    modal.addEventListener('cancel', confirmClose);
    for (const form of modal.querySelectorAll('form[method="dialog"]')) {
        form.addEventListener('submit', confirmClose);
    }
    modal.addEventListener('close', () => { requestNumber++; });
})();
