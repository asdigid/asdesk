(() => {
    'use strict';
    const actionPattern = /^\/admin\/accounts\/(?:create|[1-9][0-9]*\/(?:edit|manage|delete))$/;
    const accountPattern = /^\/admin\/accounts\/[1-9][0-9]*$/;
    const operationPattern = /^\/admin\/account-operations\/[1-9][0-9]*$/;
    function local(value, pattern) {
        const url = new URL(value, location.href);
        if (url.origin !== location.origin || url.username || url.password || url.search || url.hash || !pattern.test(url.pathname)) throw Error('Unexpected account URL.');
        return url;
    }
    function submissionURL(form, reseller = false) {
        return local(form.getAttribute('action'), reseller ? /^\/reseller\/(?:accounts(?:\/[1-9][0-9]*(?:\/operate)?)?|hosting\/[1-9][0-9]*\/backup)$/ : /^\/admin\/accounts(?:\/[1-9][0-9]*(?:\/operations)?)?$/);
    }
    if (typeof module !== 'undefined' && module.exports) module.exports = {submissionURL};
    if (typeof document === 'undefined') return;
    const reseller = document.body.dataset.customerRole === 'reseller';
    const resellerCreate = '/reseller/accounts/create';
    const resellerDetails = /^\/reseller\/accounts\/[1-9][0-9]*$/;
    const resellerAction = /^\/reseller\/accounts\/(?:create|[1-9][0-9]*\/(?:manage|edit))$/;
    const dialog = document.createElement('dialog');
    dialog.className = 'asdig-modal';
    dialog.dataset.accountActionModal = '';
    dialog.setAttribute('closedby', 'none');
    dialog.setAttribute('aria-labelledby', 'asdig-action-title');
    dialog.innerHTML = '<header class="sticky top-0 z-10 flex items-center justify-between gap-4 border-b border-slate-200 bg-white px-5 py-4"><div><h2 id="asdig-action-title" class="text-lg font-semibold">Account</h2><p id="asdig-action-description" class="mt-1 text-sm text-slate-500" hidden></p></div><button type="button" data-action-close class="rounded-lg border border-slate-200 px-3 py-2 text-sm" aria-label="Close">Close</button></header><div data-action-scroll><p data-action-message role="status" aria-live="polite" class="px-5 pt-4 text-sm text-blue-700"></p><div data-action-body class="p-5"></div></div><footer data-action-footer hidden></footer>';
    document.body.append(dialog);
    const body = dialog.querySelector('[data-action-body]');
    const footer = dialog.querySelector('[data-action-footer]');
    const scrollArea = dialog.querySelector('[data-action-scroll]');
    const message = dialog.querySelector('[data-action-message]');
    const description = dialog.querySelector('#asdig-action-description');
    let source = null, focus = null, dirty = false, posting = false, loading = false, epoch = 0;
    async function refreshContext(result) {
        document.dispatchEvent(new CustomEvent('asdig-account-list-refresh'));
        if (result?.completed && result.detail_url === '/admin/accounts' && accountPattern.test(location.pathname)) {
            location.assign('/admin/accounts');
            return;
        }
        if (reseller && result?.completed && resellerDetails.test(location.pathname)) {
            location.reload();
            return;
        }
        const panel = document.getElementById('asdig-account-status');
        if (!accountPattern.test(location.pathname) || !panel) return;
        const note = document.getElementById('asdig-account-refresh-note');
        try {
            const response = await request(location.href, {headers: {Accept: 'text/html'}});
            if (response.redirected || !response.ok) throw Error('Could not refresh account details.');
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const fresh = page.getElementById('asdig-account-status');
            if (!fresh || fresh.dataset.accountId !== panel.dataset.accountId) throw Error('Account identity changed.');
            for (const element of fresh.querySelectorAll('script, style, link')) element.remove();
            panel.replaceWith(fresh);
            if (note) note.textContent = result?.busy || !result ? 'Processing continues. You can reopen progress to check its status.' : result.failed ? 'Account changes failed. Review the operation before retrying.' : 'Account updated successfully.';
        } catch (error) { if (note) note.textContent = error.message + ' Refresh the page to check the latest details.'; }
    }
    window.asdigRefreshAccountContext = refreshContext;
    async function request(url, options = {}) {
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 20000);
        try { return await fetch(url, {credentials: 'same-origin', cache: 'no-store', signal: controller.signal, ...options}); }
        finally { clearTimeout(timeout); }
    }
    async function open(value, note = '') {
        const url = local(value, reseller ? /^\/reseller\/accounts\/(?:create|[1-9][0-9]*(?:\/(?:manage|edit))?)$/ : /^\/admin\/accounts\/(?:create|[1-9][0-9]*(?:\/(?:edit|manage|delete))?)$/);
        const creating = url.pathname === (reseller ? resellerCreate : '/admin/accounts/create');
        const managing = url.pathname.endsWith('/manage');
        const editing = url.pathname.endsWith('/edit');
        const deleting = url.pathname.endsWith('/delete');
        dialog.toggleAttribute('data-account-action-create', creating);
        dialog.toggleAttribute('data-account-action-compact', managing || editing || deleting);
        dialog.toggleAttribute('data-account-action-delete', deleting);
        const generation = ++epoch;
        loading = true; source = url.href; dirty = false;
        footer.replaceChildren();
        footer.hidden = true;
        body.replaceChildren(); message.textContent = 'Loading account…';
        description.hidden = true;
        description.textContent = '';
        dialog.removeAttribute('aria-describedby');
        if (!dialog.open) dialog.showModal();
        dialog.scrollTop = 0;
        scrollArea.scrollTop = 0;
        try {
            const response = await request(url.href, {headers: {Accept: 'text/html'}});
            if (response.redirected || !response.ok) throw Error('Account details are unavailable. Return to User Accounts to check the current state.');
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const content = reseller ? page.querySelector('[data-reseller-account-modal-content]') : deleting ? page.querySelector('#main-content [data-account-delete-content]') : page.getElementById('main-content');
            if (!content) throw Error('Unexpected account response.');
            if (generation !== epoch || !dialog.open) return;
            for (const node of content.querySelectorAll('script, style, link, dialog, footer')) node.remove();
            const backLink = content.querySelector('[data-account-management-back], [data-account-edit-back]');
            if (deleting) {
                description.textContent = page.querySelector('#main-content [data-account-management-summary]')?.textContent.trim() || '';
                if (description.textContent) {
                    description.hidden = false;
                    dialog.setAttribute('aria-describedby', description.id);
                }
            } else if (creating || managing || editing) {
                for (const nav of content.querySelectorAll('[data-workspace-tabs], [data-workspace-sections], [data-account-tabs]')) nav.remove();
                if (managing || editing) {
                    backLink?.remove();
                }
                const heading = content.querySelector('h1');
                const summary = heading?.nextElementSibling;
                if (summary?.matches('p')) {
                    description.textContent = summary.textContent.trim();
                    if (description.textContent) {
                        description.hidden = false;
                        dialog.setAttribute('aria-describedby', description.id);
                    }
                    if (heading.parentElement.childElementCount === 2) {
                        heading.parentElement.remove();
                    } else {
                        summary.remove();
                    }
                }
                heading?.remove();
            }
            const ids = new Map();
            for (const element of content.querySelectorAll('[id]')) {
                const original = element.id; element.id = 'account-action-' + original; ids.set(original, element.id);
            }
            for (const element of content.querySelectorAll('[for], [aria-describedby], [aria-labelledby], [aria-controls]')) {
                for (const attribute of ['for', 'aria-describedby', 'aria-labelledby', 'aria-controls']) {
                    if (element.hasAttribute(attribute)) element.setAttribute(attribute, element.getAttribute(attribute).split(' ').map(id => ids.get(id) || id).join(' '));
                }
            }
            if (managing) {
                const actions = content.querySelector('[data-account-manage-actions]');
                if (actions) footer.append(...actions.children);
                content.querySelector('[data-account-manage-settings]')?.remove();
                if (backLink) {
                    backLink.textContent = 'Open full account details →';
                    backLink.dataset.accountFullDetails = '';
                    footer.append(backLink);
                }
            } else if (editing) {
                const actions = content.querySelector('[data-account-edit-actions]');
                const form = actions?.closest('form');
                if (form) {
                    actions.querySelector('button[type="submit"]').setAttribute('form', form.id);
                    footer.append(actions.querySelector('a'), actions.querySelector('button'));
                    actions.remove();
                }
            }
            footer.hidden = !footer.childElementCount;
            body.replaceChildren(...content.childNodes);
            if (!managing && !editing && ![...body.querySelectorAll('a, button')].some(element => element.textContent.trim() === 'Cancel')) {
                const footer = document.createElement('div'); footer.className = 'mt-6 flex justify-end border-t border-slate-100 pt-4';
                const cancel = document.createElement('button'); cancel.type = 'button'; cancel.className = 'rounded-lg border border-slate-300 px-4 py-2.5 text-sm'; cancel.textContent = 'Cancel'; cancel.addEventListener('click', close);
                footer.append(cancel); body.append(footer);
            }
            document.getElementById('asdig-action-title').textContent = url.pathname.endsWith('/create') ? 'Create Account' : url.pathname.endsWith('/edit') ? 'Edit Account' : url.pathname.endsWith('/manage') ? 'Manage Account' : deleting ? 'Delete Account' : 'Account details';
            message.textContent = note;
            const domain = body.querySelector('[name="primary_domain"]'), username = body.querySelector('[name="username"]'), path = body.querySelector('[name="document_root"]');
            if (url.pathname.endsWith('/create') && domain && username) {
                let manual = Boolean(username.value);
                const reserved = new Set(['root','asdig','nginx','apache','mysql','named','postfix','dovecot','vmail','mail','daemon','bin','sys','sync','shutdown','halt','nobody','dbus','polkitd','rpc','sshd','chrony','systemd','ftp','operator','ntp']);
                const update = () => {
                    if (!manual) {
                        let value = domain.value.trim().toLowerCase().replace(/^www\./, '').split('.')[0].replace(/[^a-z0-9_]/g, '');
                        if (value && !/^[a-z]/.test(value)) value = 'u' + value;
                        if (value && (value.length < 3 || reserved.has(value) || value === 'asdesk')) value += 'user';
                        username.value = value.slice(0,16);
                    }
                    const account = /^[a-z][a-z0-9_]{2,15}$/.test(username.value) ? username.value : 'USERNAME';
                    if (!path) return;
                    path.placeholder = '/home/' + account + '/public_html';
                    const hint = body.querySelector('[id="account-action-default-document-root"]');
                    if (hint) hint.textContent = path.placeholder;
                };
                domain.addEventListener('input', update);
                username.addEventListener('input', () => { manual = Boolean(username.value); update(); });
                update();
            }
            if (reseller && creating) (domain || message).focus();
        } catch (error) { if (generation === epoch) message.textContent = error.message; }
        finally { if (generation === epoch) loading = false; }
    }
    async function close() {
        if (posting) { message.textContent = 'Submitting changes. Please wait.'; return; }
        if (dirty && !await window.asdigConfirmDiscard(dialog)) return;
        epoch++; loading = false; dialog.close(); body.replaceChildren(); footer.replaceChildren(); focus?.focus(); dirty = false;
    }
    dialog.querySelector('[data-action-close]').addEventListener('click', close);
    dialog.addEventListener('cancel', event => event.preventDefault());
    dialog.addEventListener('input', () => { dirty = true; });
    dialog.addEventListener('change', () => { dirty = true; });
    document.addEventListener('click', async event => {
        const link = event.target.closest('a[href]');
        if (!link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || link.target === '_blank') return;
        const url = new URL(link.href, location.href);
        const allowed = reseller
            ? resellerAction.test(url.pathname) ||
              (link.hasAttribute('data-reseller-account-details') && resellerDetails.test(url.pathname))
            : actionPattern.test(url.pathname);
        if (url.origin !== location.origin || !allowed || url.search || url.hash) return;
        if (posting || loading) { event.preventDefault(); return; }
        event.preventDefault();
        if (dirty && !await window.asdigConfirmDiscard(dialog)) return;
        const existing = link.closest('dialog');
        if (existing && existing !== dialog) {
            const closer = existing.querySelector('[data-dialog-close]');
            if (closer) { if (window.asdigCloseAccountDialog) { if (!await window.asdigCloseAccountDialog()) return; } else { closer.click(); if (existing.open) return; } }
            else existing.close();
        }
        if (existing !== dialog) focus = link;
        open(url.href);
    }, true);
    if (reseller) {
        const openRow = event => {
            const row = event.target.closest('[data-reseller-account-row]');
            if (!row || event.defaultPrevented || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            if (event.type === 'keydown' ? event.target !== row || !['Enter', ' '].includes(event.key) : event.button !== 0 || event.target.closest('a, button, input')) return;
            event.preventDefault();
            focus = row;
            void open(row.querySelector('[data-reseller-account-details]').href);
        };
        document.addEventListener('click', openRow);
        document.addEventListener('keydown', openRow);
    }
    dialog.addEventListener('click', async event => {
        const link = event.target.closest('a[href]');
        if (!link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || link.target === '_blank') return;
        if (link.textContent.trim() === 'Cancel') {
            event.preventDefault();
            if (posting || loading) return;
            const current = source && new URL(source);
            if (current?.pathname.endsWith('/edit')) {
                if (dirty && !await window.asdigConfirmDiscard(dialog)) return;
                open(current.pathname.replace(/\/edit$/, '/manage'));
            } else {
                close();
            }
            return;
        }
        const url = new URL(link.href, location.href);
        if (reseller && link.hasAttribute('data-reseller-setup-progress') && window.asdigCreationProgress) {
            event.preventDefault();
            window.asdigCreationProgress(url.href, {onClose: result => {
                if (result && !result.busy) {
                    void open(url.href);
                    void refreshContext(result);
                }
            }});
            return;
        }
        const history = link.closest('[data-account-recent-operations]');
        const current = source && new URL(source);
        if (history && current?.pathname.endsWith('/manage') &&
            url.origin === current.origin && url.pathname === current.pathname) {
            event.preventDefault();
            if (posting || loading) return;
            const generation = ++epoch;
            const refreshing = link.hasAttribute('data-account-history-refresh');
            const scrollPosition = scrollArea.scrollTop;
            loading = true;
            const results = history.querySelector('ul');
            const previousNotice = results.querySelector('[data-account-history-notice]');
            previousNotice?.remove();
            const notice = document.createElement('li');
            notice.dataset.accountHistoryNotice = '';
            notice.setAttribute('role', 'status');
            results.prepend(notice);
            results.setAttribute('data-account-history-loading', '');
            notice.textContent = 'Loading operations…';
            try {
                const response = await request(url.href, {headers: {Accept: 'text/html'}});
                if (response.redirected || !response.ok) throw Error('Could not load account operations. Try again.');
                const page = new DOMParser().parseFromString(await response.text(), 'text/html');
                const fresh = page.querySelector('#main-content [data-account-recent-operations]');
                if (!fresh) throw Error('Account operations are unavailable. Try again.');
                if (generation !== epoch || !dialog.open) return;
                history.replaceWith(fresh);
                const heading = fresh.querySelector('h2');
                heading.tabIndex = -1;
                const nextFocus = refreshing ? fresh.querySelector('[data-account-history-refresh]') : heading;
                nextFocus?.focus({preventScroll: true});
                scrollArea.scrollTop = refreshing ? scrollPosition : 0;
                message.textContent = '';
            } catch (error) {
                if (generation === epoch) {
                    notice.textContent = 'Could not load operations. Select the filter or page again to retry.';
                }
            } finally {
                if (generation === epoch) {
                    results.removeAttribute('data-account-history-loading');
                    loading = false;
                }
            }
            return;
        }
        if (url.origin === location.origin && operationPattern.test(url.pathname) && window.asdigCreationProgress) {
            event.preventDefault();
            if (dirty && !await window.asdigConfirmDiscard(dialog)) return;
            if (history) {
                if (posting || loading) return;
                const scrollPosition = scrollArea.scrollTop;
                window.asdigCreationProgress(url.href, {
                    onClose: () => {
                        if (!dialog.open || !link.isConnected) return;
                        link.focus({preventScroll: true});
                        scrollArea.scrollTop = scrollPosition;
                    },
                });
                return;
            }
            dirty = false;
            window.asdigCreationProgress(url.href, {onClose: result => refreshContext(result)});
        }
    });
    dialog.addEventListener('submit', async event => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) return;
        event.preventDefault();
        if (posting || loading || !form.reportValidity()) return;
        const password = form.querySelector('[name="password"]');
        const confirmation = form.querySelector('[name="password_confirmation"]');
        if (password && confirmation && password.value !== confirmation.value) { message.textContent = 'Password confirmation does not match.'; return; }
        let target;
        try { target = submissionURL(form, reseller); }
        catch (error) { message.textContent = error.message; return; }
        posting = true; message.textContent = 'Submitting account changes…';
        const payload = new FormData(form, event.submitter);
        const buttons = [...form.elements].filter(control => control instanceof HTMLButtonElement), previous = buttons.map(button => button.disabled);
        buttons.forEach(button => { button.disabled = true; });
        let accepted = false;
        try {
            const response = await request(target.href, {method: 'POST', headers: {Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest'}, body: payload});
            if (response.status === 422) {
                const data = await response.json();
                throw Error(Object.values(data.errors || {}).flat().join(' ') || 'Check the form fields.');
            }
            if (!response.ok) throw Error('Submission could not be confirmed. Check account history before retrying.');
            let progress, account;
            const creating = target.pathname === (reseller ? '/reseller/accounts' : '/admin/accounts');
            if (reseller && creating) {
                const data = await response.json();
                if (response.redirected || response.status !== 202 || typeof data.url !== 'string') throw Error('Unexpected provisioning response. Check the account list.');
                progress = local(data.url, resellerDetails).pathname;
            } else if (creating) {
                const data = await response.json();
                account = data?.data?.account_id;
                if (response.redirected || response.status !== 202 || !Number.isSafeInteger(account) || account < 1) throw Error('Unexpected account creation response. Check the account list.');
                progress = local('/admin/accounts/' + account, accountPattern).pathname;
            } else {
                const data = await response.json();
                account = Number(target.pathname.split('/')[3]);
                if (response.redirected || response.status !== 202 || data.account_id !== account || !Number.isSafeInteger(data.operation_id) || data.operation_id < 1) throw Error('Unexpected operation response. Check account history.');
                progress = reseller ? '/reseller/accounts/' + account + '?operation=' + data.operation_id : '/admin/account-operations/' + data.operation_id;
            }
            accepted = true;
            for (const field of form.querySelectorAll('[name="password"], [name="password_confirmation"]')) field.value = '';
            confirmation?.dispatchEvent(new Event('input', {bubbles: true}));
            dirty = false;
            const returnToAccount = async result => {
                if (result?.failed && !creating) {
                    buttons.forEach((button, index) => { button.disabled = previous[index]; });
                    message.textContent = result.message || 'Changes could not be applied. Review the values before retrying.';
                    dirty = true;
                    if(!dialog.open)dialog.showModal();
                    return;
                }
                body.replaceChildren();
                footer.replaceChildren();
                focus?.focus();
                await refreshContext(result);
            };
            const createURL = source;
            if (creating) void refreshContext();
            if (typeof window.asdigCreationProgress !== 'function') {
                location.assign(progress);
                return;
            }
            window.asdigCreationProgress(progress, {
                closeParentOnDismiss: creating,
                onClose: returnToAccount,
                onCreateAnother: creating ? () => open(createURL) : null,
            });
        } catch (error) {
            message.textContent = error.name === 'AbortError' ? 'Submission timed out. Check account history before retrying; it may already be queued.' : error.message;
        } finally {
            posting = false;
            if (!accepted) buttons.forEach((button, index) => { button.disabled = previous[index]; });
        }
    });
})();
// ASDIG stacked-progress lifecycle v1.
