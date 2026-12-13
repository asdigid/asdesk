(() => {
    const picker = document.querySelector('[data-modsec-site-picker]');
    if (!picker || picker.dataset.ajaxReady || !window.fetch || !window.AbortController) return;
    const account = picker.elements.namedItem('account');
    const button = picker.querySelector('[data-modsec-site-check]');
    const status = document.querySelector('[data-modsec-site-status]');
    const result = document.querySelector('[data-modsec-site-result]');
    if (!account || !button || !status || !result) return;

    picker.dataset.ajaxReady = 'true';
    button.hidden = true;
    let pending;
    let applying = false;
    const shared = document.querySelector('[data-modsec-shared-result]');
    const feedback = document.querySelector('[data-modsec-feedback]');
    const applyStatus = document.querySelector('[data-modsec-apply-status]');

    async function refresh() {
        if (applying) return;
        pending?.abort();
        const request = new AbortController();
        pending = request;
        const selected = account.value;
        result.replaceChildren();
        button.hidden = true;
        status.textContent = selected ? 'Checking website…' : '';
        result.setAttribute('aria-busy', String(Boolean(selected)));
        if (!selected) return;

        const url = new URL(picker.action, location.href);
        url.searchParams.set('account', selected);
        const timeout = setTimeout(() => request.abort(), 30000);
        try {
            const response = await fetch(url, {
                signal: request.signal,
                cache: 'no-store',
                headers: { Accept: 'text/html' },
            });
            if (!response.ok || response.redirected) throw new Error('Status request failed.');
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const fresh = page.querySelector('[data-modsec-site-result]');
            if (!fresh || fresh.dataset.account !== selected) throw new Error('Website status was unavailable.');
            if (pending !== request || !picker.isConnected) return;
            result.replaceChildren(...fresh.childNodes);
            status.textContent = 'Website status updated.';
        } catch {
            if (pending !== request || !picker.isConnected) return;
            status.textContent = 'Could not check the website. Select Check website to retry.';
            button.hidden = false;
        } finally {
            clearTimeout(timeout);
            if (pending === request) result.setAttribute('aria-busy', 'false');
        }
    }

    async function apply(event) {
        const form = event.target;
        if (!form.matches('[data-modsec-apply]') || !feedback || !applyStatus || !shared) return;
        event.preventDefault();
        if (applying) return;
        const submitter = event.submitter ?? form.querySelector('button[name="operation"]');
        const data = new FormData(form);
        if (submitter?.name === 'operation') data.set('operation', submitter.value);
        if (!data.get('operation')) return;
        const siteApply = data.has('account');
        const buttons = [...document.querySelectorAll('[data-modsec-apply] button')];
        applying = true;
        account.disabled = true;
        buttons.forEach(button => { button.disabled = true; });
        feedback.replaceChildren();
        applyStatus.hidden = false;
        applyStatus.textContent = 'Testing and applying configuration…';
        let refreshSelected = false;
        try {
            const response = await fetch(form.action, {
                method: 'POST',
                body: data,
                cache: 'no-store',
                headers: { Accept: 'text/html' },
            });
            if (!response.ok) throw new Error('Apply request failed.');
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const messages = page.querySelector('[data-modsec-feedback]');
            const freshShared = page.querySelector('[data-modsec-shared-result]');
            if (!messages || !freshShared) throw new Error('Apply response was unavailable.');
            if (!picker.isConnected) return;
            feedback.replaceChildren(...messages.childNodes);
            shared.replaceChildren(...freshShared.childNodes);
            const freshSite = page.querySelector('[data-modsec-site-result]');
            if (siteApply && freshSite?.dataset.account === account.value) {
                result.replaceChildren(...freshSite.childNodes);
            } else {
                refreshSelected = Boolean(account.value);
            }
            applyStatus.hidden = Boolean(feedback.querySelector('[role="status"], [role="alert"]'));
            applyStatus.textContent = applyStatus.hidden ? '' : 'Apply result could not be confirmed. Check the current mode.';
        } catch {
            applyStatus.textContent = 'Apply result could not be confirmed. Check the current mode before retrying.';
            refreshSelected = Boolean(account.value);
        } finally {
            applying = false;
            account.disabled = false;
            buttons.forEach(button => { button.disabled = false; });
        }
        if (refreshSelected && picker.isConnected) await refresh();
    }

    shared?.addEventListener('submit', apply);
    result.addEventListener('submit', apply);
    account.addEventListener('change', refresh);
    picker.addEventListener('submit', event => {
        event.preventDefault();
        refresh();
    });
})();
