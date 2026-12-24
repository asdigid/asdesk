(() => {
    const root = document.querySelector('[data-native-recovery]');
    if (!root || root.dataset.nativeBound) return;
    root.dataset.nativeBound = 'true';
    const activity = root.querySelector('[data-native-activity]');
    const workspaceSignal = window.asdigWorkspaceSignal?.();
    const lifetime = new AbortController();
    const signal = lifetime.signal;
    let stage = new AbortController(), stageTimer, filterTimer, listingRequest;
    let submitting = false, refreshing = false, generation = 0, modalHidden = false;
    const on = (node, type, handler, options = {}) => node?.addEventListener(type, handler, {...options, signal});
    const requestSignal = (owner, timeout = 15000) => AbortSignal.any([signal, owner, AbortSignal.timeout(timeout)]);
    const pageURL = value => {
        const url = new URL(value, location.href);
        if (url.origin !== location.origin || url.pathname !== '/admin/backup-recovery/native' || url.username || url.password || url.hash) throw new Error('Unexpected recovery URL.');
        return url;
    };
    const showActivity = (message, failed = false, open = true) => {
        if (!activity) return;
        if (open && !activity.open) {activity.showModal();modalHidden = false;}
        activity.querySelector('[data-native-progress-close]').textContent = failed ? 'Done' : 'Hide progress';
        activity.querySelector('[data-native-activity-title]').textContent = failed ? 'Recovery activity · Stopped' : 'Recovery activity · Processing';
        activity.querySelector('[data-native-activity-message]').textContent = message;
        const bar = activity.querySelector('[data-native-progress]');
        bar.dataset.progressState = failed ? 'critical' : 'running';
        if (failed) {
            bar.value = 0;
        } else {
            bar.removeAttribute('value');
        }
    };
    function stopStage() {
        generation++;stage.abort();clearTimeout(stageTimer);stage = new AbortController();
    }
    async function getPage(value, owner = stage.signal) {
        const url = pageURL(value);
        const response = await fetch(url.href, {headers:{Accept:'text/html'},credentials:'same-origin',cache:'no-store',signal:requestSignal(owner)});
        if (!response.ok || pageURL(response.url || url.href).origin !== location.origin) throw new Error('Recovery content could not be loaded. Check your session and try Refresh Status.');
        return {url, page:new DOMParser().parseFromString(await response.text(), 'text/html')};
    }
    function applyPage(page, url) {
        const next = page.querySelector('[data-native-cards]');
        const nextActivity = page.querySelector('[data-native-activity]');
        if (!next || !nextActivity) throw new Error('Recovery content is unavailable. Refresh Status before continuing.');
        const current = root.querySelector('[data-native-cards]');
        if (!current) throw new Error('Recovery cards are unavailable. Refresh this page.');
        stopStage();listingRequest?.abort();clearTimeout(filterTimer);
        // Keep the same dialog in the top layer while updating the cards beneath it.
        current.replaceWith(next);
        activity.replaceChildren(...nextActivity.childNodes);
        activity.dataset.autoOpen = nextActivity.dataset.autoOpen;
        const reopen = root.querySelector('[data-native-progress-open]');
        if (reopen) reopen.hidden = !url.searchParams.has('job');
        else {
            const nextReopen = page.querySelector('[data-native-progress-open]');
            if (nextReopen) activity.before(nextReopen);
        }
        history.replaceState(history.state, '', url.href);
        initStage();
        if (activity.open) activity.querySelector('[data-native-progress-close]')?.focus?.({preventScroll:true});
    }
    async function refreshCards(value = location.href) {
        if (refreshing || signal.aborted || !root.isConnected) return;
        refreshing = true;
        const version = generation;
        try {
            const {url, page} = await getPage(value);
            if (version !== generation || signal.aborted || !root.isConnected) return;
            applyPage(page, url);
        } finally {refreshing = false;}
    }
    async function loadListing(value) {
        const url = pageURL(value);
        listingRequest?.abort();const owner = new AbortController();listingRequest = owner;
        const list = root.querySelector('[data-native-list]');
        if (!list) return;
        const finish = window.asdigTableLoading?.(list.querySelector('table'), 'Updating deleted accounts') || (() => {});
        list.querySelector('[data-native-list-message]').textContent = window.asdigTableLoading ? '' : 'Loading accounts…';
        try {
            const {page} = await getPage(url, owner.signal);
            const next = page.querySelector('[data-native-list]');
            if (!next) throw new Error('Account list unavailable. Check your session.');
            if (owner.signal.aborted || !list.isConnected) return;
            const focused = list.contains(document.activeElement) ? document.activeElement : null;
            const name = focused?.name;
            const selection = focused?.tagName === 'INPUT' ? [focused.selectionStart,focused.selectionEnd] : null;
            list.replaceWith(next);
            const field = name ? next.querySelector('[data-native-filters]')?.elements.namedItem(name) : null;
            field?.focus({preventScroll:true});
            if (selection && field?.setSelectionRange) field.setSelectionRange(...selection);
            history.replaceState(history.state, '', url.href);
        } catch (error) {
            if (!owner.signal.aborted && !signal.aborted) list.querySelector('[data-native-list-message]').textContent = error.message;
        } finally {finish();}
    }
    function filterURL(form) {
        const url = new URL(form.action, location.href);
        url.search = new URLSearchParams(new FormData(form)).toString();
        return url;
    }
    async function submitStep(form) {
        if (submitting || refreshing || form.dataset.uncertain === 'true' || !form.reportValidity()) return;
        const target = new URL(form.action, location.href);
        const native = /^\/admin\/backup-recovery\/native\/(?:inspect|provision|register|verify)$/.test(target.pathname);
        const review = form.dataset.nativeRestoreAction === 'review';
        const restore = form.dataset.restoreAction === 'components';
        if (target.origin !== location.origin || target.search || target.hash || (!native && !(review && /^\/admin\/backups\/[1-9][0-9]*\/review$/.test(target.pathname)) && !(restore && /^\/admin\/restore-backup\/[1-9][0-9]*\/components$/.test(target.pathname)))) return;
        const data = new FormData(form), buttons = [...form.querySelectorAll('button')];
        submitting = true;buttons.forEach(button => {button.disabled = true;});
        stopStage();
        const owner = stage.signal;
        showActivity(review ? 'Step 3 · Checking the restore backup…' : restore ? 'Step 4 · Submitting selected data…' : target.pathname.endsWith('/provision') ? 'Preparing the account with a generated password…' : target.pathname.endsWith('/register') ? 'Preparing the restore backup…' : 'Checking the selected backup…');
        let uncertain = false;
        try {
            const response = await fetch(target.href, {method:'POST',credentials:'same-origin',headers:{Accept:'application/json'},body:data,signal:requestSignal(owner,20000)});
            uncertain = response.ok || response.status >= 500;
            if (!response.ok) {
                const error = await response.json();
                throw new Error(Object.values(error.errors || {}).flat().join(' ') || error.message || 'This step could not be submitted.');
            }
            let page, url;
            if (native) {
                url = pageURL(response.url);
                page = new DOMParser().parseFromString(await response.text(), 'text/html');
            } else {
                const body = await response.json();
                if (!Number.isSafeInteger(body.operation_id) || body.operation_id < 1) throw new Error('Unexpected restore response.');
                const next = pageURL(location.href);
                if (review) next.searchParams.set('review', String(body.operation_id));
                history.replaceState(history.state, '', next.href);
                ({page,url} = await getPage(next, owner));
            }
            if (signal.aborted || owner.aborted || !root.isConnected) return;
            // Release the submit lock before scheduling the next automatic step.
            submitting = false;
            applyPage(page, url);
        } catch (error) {
            if (signal.aborted) return;
            uncertain ||= ['AbortError','TimeoutError','TypeError','SyntaxError'].includes(error.name);
            if (uncertain) form.dataset.uncertain = 'true';
            showActivity((uncertain ? 'The request may already be queued. Use Refresh Status before submitting again. ' : '') + error.message, true);
        } finally {
            submitting = false;
            if (!uncertain && form.isConnected) buttons.forEach(button => {button.disabled = false;});
        }
    }
    function initStage() {
        if (signal.aborted || !root.isConnected) return;
        const confirmation = root.querySelector('[data-native-setup-confirm]');
        if (confirmation) {
            let approved = false;
            try {approved = sessionStorage.getItem('asdig-native-recovery-consent:'+confirmation.dataset.nativeSetupConfirm) === 'approved';} catch (error) {}
            confirmation.hidden = approved;
            if (!approved) {if (activity.open) activity.close();return;}
        }
        if (activity.dataset.autoOpen === 'true' && !modalHidden && !activity.open) activity.showModal();
        const autoPassword = root.querySelector('[data-native-auto-password]');
        if (autoPassword) syncPassword(autoPassword);
        const automatic = root.querySelector('[data-native-auto-provision]');
        if (automatic && !automatic.dataset.started) {
            automatic.dataset.started = 'true';
            const form = autoPassword?.form;
            if (form?.reportValidity()) {queueMicrotask(() => {if (form.isConnected) form.requestSubmit();});return;}
            automatic.textContent = 'Complete the required contact details to continue.';
            form?.closest('details')?.setAttribute('open','');
            if (activity.open) activity.close();
        }
        const operation = root.querySelector('[data-native-operation]');
        const job = root.querySelector('[data-native-job]');
        const node = operation || job;
        if (!node) return;
        const url = new URL(node.dataset.url, location.href);
        const valid = operation ? /^\/admin\/account-operations\/[1-9][0-9]*\/progress$/ : /^\/admin\/backup-recovery\/native\/jobs\/[a-f0-9]{32}$/;
        if (url.origin !== location.origin || !valid.test(url.pathname)) return;
        const owner = stage.signal, version = generation;
        const poll = async () => {
            if (owner.aborted || signal.aborted || !node.isConnected) return;
            try {
                const response = await fetch(url.href, {credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'},signal:requestSignal(owner)});
                if (!response.ok) throw new Error('Progress temporarily unavailable. Checking again…');
                const result = await response.json();
                if (owner.aborted || version !== generation) return;
                if (job?.hasAttribute('data-native-auto-register') && result.provisioning) {
                    if (result.provision_failed || result.state === 'failed') {showActivity(result.message || 'Account preparation stopped.',true);return;}
                    showActivity(result.destination_account ? 'Account ready. Preparing the restore backup…' : 'Waiting for account provisioning…',false,false);
                    if (Number.isSafeInteger(result.destination_account) && result.destination_account > 0) {
                        const form = root.querySelector('form[action$="/register"]');
                        if (!form) throw new Error('Registration form unavailable. Use Refresh Status.');
                        const option = new Option('Matched account',String(result.destination_account));
                        form.elements.account.add(option);form.elements.account.value=option.value;
                        form.elements.confirmation.checked=true;form.requestSubmit();return;
                    }
                } else if (operation ? ['succeeded','failed'].includes(result.status) : ['complete','failed'].includes(result.state)) {
                    await refreshCards();return;
                } else {
                    activity.querySelector('[data-native-activity-message]').textContent = result.message || ('Processing · '+String(result.stage || result.state || 'queued').replaceAll('_',' '));
                }
            } catch (error) {
                if (owner.aborted || signal.aborted) return;
                activity.querySelector('[data-native-activity-message]').textContent = 'Progress temporarily unavailable. Use Refresh Status or wait for the next check.';
            }
            if (!owner.aborted && version === generation) stageTimer = setTimeout(poll,3000);
        };
        stageTimer = setTimeout(poll,1000);
    }
    function syncPassword(checkbox) {
        root.querySelectorAll('[data-native-manual-password]').forEach(label => {label.hidden=checkbox.checked;label.querySelector('input').disabled=checkbox.checked;});
    }
    on(root,'submit',event => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) return;
        event.preventDefault();event.stopImmediatePropagation();
        if (form.matches('[data-native-filters]')) {clearTimeout(filterTimer);loadListing(filterURL(form));}
        else submitStep(form);
    },{capture:true});
    on(root,'click',event => {
        const close = event.target.closest('[data-native-progress-close]');
        if (close) {modalHidden=true;activity.close();return;}
        const reopen = event.target.closest('[data-native-progress-open]');
        if (reopen) {modalHidden=false;if (!activity.open) activity.showModal();return;}
        const proceed = event.target.closest('[data-native-setup-proceed]');
        if (proceed) {
            const confirmation = proceed.closest('[data-native-setup-confirm]');
            try {sessionStorage.setItem('asdig-native-recovery-consent:'+confirmation.dataset.nativeSetupConfirm,'approved');}
            catch (error) {confirmation.querySelector('p').textContent='Browser session storage is required to continue.';return;}
            proceed.disabled=true;confirmation.hidden=true;modalHidden=false;initStage();return;
        }
        const link = event.target.closest('a');
        if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button > 0) return;
        if (link.hasAttribute('data-native-page')) {event.preventDefault();event.stopImmediatePropagation();clearTimeout(filterTimer);loadListing(link.href);return;}
        const url = new URL(link.href,location.href);
        if (url.origin === location.origin && url.pathname === '/admin/backup-recovery/native') {
            event.preventDefault();event.stopImmediatePropagation();
            if (submitting || refreshing) return;
            refreshCards(url).catch(error => showActivity(error.message,true));
        }
    },{capture:true});
    on(root,'input',event => {
        if (!event.target.matches('[data-native-filters] input[name="search"]')) return;
        listingRequest?.abort();clearTimeout(filterTimer);
        const form=event.target.form;filterTimer=setTimeout(() => loadListing(filterURL(form)),350);
    });
    on(root,'change',event => {
        if (event.target.matches('[data-native-auto-password]')) syncPassword(event.target);
        if (event.target.matches('[data-native-filters] select')) {clearTimeout(filterTimer);loadListing(filterURL(event.target.form));}
    });
    on(activity,'cancel',event => event.preventDefault());
    const stop = () => {stopStage();listingRequest?.abort();clearTimeout(filterTimer);lifetime.abort();};
    workspaceSignal?.addEventListener('abort',stop,{once:true});
    on(window,'pagehide',stop,{once:true});
    initStage();
})();
