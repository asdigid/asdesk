(() => {
    const root = document.querySelector('[data-reseller-ssl-auto]');
    if (!root) return;
    const dialog = root.querySelector('[data-ssl-operation]');
    const title = dialog.querySelector('[data-ssl-operation-title]');
    const results = dialog.querySelector('[data-ssl-operation-rows]');
    const note = dialog.querySelector('[data-ssl-operation-note]');
    const progress = dialog.querySelector('[data-ssl-progress]');
    const apply = dialog.querySelector('[data-ssl-apply]');
    const close = dialog.querySelector('[data-ssl-close]');
    const details = root.querySelector('[data-ssl-details-dialog]');
    const inventory = root.querySelector('[data-ssl-inventory]');
    const detailsAction = details.querySelector('[data-ssl-details-action]');
    let detailsChoice;
    const targetFor = box => ({
        name: box.dataset.hostname, endpoint: box.dataset.endpoint, key: 'target', value: box.value,
    });
    const choices = () => [...root.querySelectorAll('[data-ssl-choice]:enabled')];
    let batch = [];
    let busy = false;

    function selection() {
        const eligible = choices();
        const selected = eligible.filter(box => box.checked).length;
        const page = root.querySelector('[data-ssl-select-page]');
        page.disabled = !eligible.length;
        page.checked = selected > 0 && selected === eligible.length;
        page.indeterminate = selected > 0 && selected !== eligible.length;
        root.querySelector('[data-ssl-count]').textContent = selected + ' selected';
        root.querySelector('[data-ssl-bulk]').disabled = !selected || selected > 20;
        root.querySelector('[data-ssl-clear]').disabled = !selected;
    }

    function show(items, heading, review) {
        batch = items;
        title.textContent = heading;
        note.textContent = '';
        progress.hidden = true;
        apply.hidden = !review;
        results.replaceChildren(...items.map(item => {
            item.line = document.createElement('li');
            item.line.textContent = item.name;
            return item.line;
        }));
        dialog.showModal();
    }

    async function json(url, options = {}) {
        const target = new URL(url, location.href);
        if (target.origin !== location.origin) throw Error('Unexpected certificate operation URL.');
        const response = await fetch(target, {
            ...options, cache: 'no-store', redirect: 'error', headers: {Accept: 'application/json'},
        });
        const data = await response.json();
        if (!response.ok) throw Error(Object.values(data.errors ?? {}).flat().join(' ') || data.message || 'Certificate request failed.');
        return data;
    }

    async function track(item) {
        const data = new FormData();
        data.set('_token', inventory.elements._token.value);
        data.set(item.key, item.value);
        const queued = await json(item.endpoint, {method: 'POST', body: data});
        if (!queued.progress_url) throw Error('Unable to confirm that the request was queued.');
        for (let attempt = 0; attempt < 180; attempt++) {
            const state = await json(queued.progress_url);
            item.line.textContent = item.name + ' · ' + (state.message || state.status);
            if (state.done) return ['succeeded', 'completed'].includes(state.status);
            await new Promise(resolve => setTimeout(resolve, 2000));
        }
        throw Error('Still processing. Check Operation History before retrying.');
    }

    async function run() {
        if (busy) return;
        busy = true;
        apply.hidden = true;
        close.disabled = true;
        progress.hidden = false;
        progress.max = batch.length;
        progress.value = 0;
        let successful = 0;
        for (const item of batch) {
            try {
                if (await track(item)) successful++;
            } catch (error) {
                item.line.textContent = item.name + ' · ' + error.message;
            }
            progress.value++;
        }
        title.textContent = successful === batch.length ? 'Certificate operations completed' : 'Certificate operations finished with errors';
        try {
            const response = await fetch(location.href, {cache: 'no-store', redirect: 'error'});
            if (!response.ok) throw Error();
            const document = new DOMParser().parseFromString(await response.text(), 'text/html');
            const updated = document.querySelector('[data-ssl-results]');
            if (!updated) throw Error();
            root.querySelector('[data-ssl-results]').replaceWith(updated);
            selection();
            note.textContent = 'Certificate list refreshed.';
        } catch {
            note.textContent = 'Reload the page to see the latest certificate inventory.';
        } finally {
            busy = false;
            close.disabled = false;
        }
    }

    root.addEventListener('change', event => {
        if (event.target.matches('[data-ssl-select-page]')) choices().slice(0, 20).forEach(box => box.checked = event.target.checked);
        if (event.target.matches('[data-ssl-choice], [data-ssl-select-page]')) selection();
    });
    root.addEventListener('click', event => {
        if (event.target.closest('[data-ssl-clear]')) {
            choices().forEach(box => box.checked = false);
            selection();
        }
        if (event.target.closest('[data-ssl-bulk]')) {
            show(choices().filter(box => box.checked).map(targetFor), 'Review AutoSSL requests', true);
        }
        const row = event.target.closest('[data-ssl-row]');
        if (!row || event.target.closest('button,input,label') || window.getSelection()?.toString() ||
            event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        const labels = ['Domain', 'Account', 'SSL state', 'Certificate', 'Expires (UTC)', 'Days left', 'Renewal'];
        details.querySelector('[data-ssl-details-fields]').replaceChildren(...labels.map((label, index) => {
            const field = document.createElement('div');
            const term = document.createElement('dt');
            const value = document.createElement('dd');
            term.textContent = label;
            value.textContent = row.cells[index + 1].textContent.trim();
            field.append(term, value);
            return field;
        }));
        detailsChoice = row.querySelector('[data-ssl-choice]');
        detailsAction.hidden = detailsChoice.disabled;
        detailsAction.textContent = detailsChoice.dataset.sslAction;
        details.showModal();
    });
    detailsAction.addEventListener('click', () => {
        if (busy || detailsChoice.disabled) return;
        details.close();
        show([targetFor(detailsChoice)], detailsAction.textContent, false);
        void run();
    });
    inventory.addEventListener('submit', event => {
        event.preventDefault();
        show([{name: 'Certificate inventory', endpoint: inventory.getAttribute('action'), key: 'action', value: 'ssl_inventory'}],
            'Refreshing certificates', false);
        void run();
    });
    apply.addEventListener('click', () => void run());
    close.addEventListener('click', () => dialog.close());
    dialog.addEventListener('cancel', event => { if (busy) event.preventDefault(); });
    selection();
})();
