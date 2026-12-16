(() => {
    const dialog = document.getElementById('asdig-domain-dialog')
    if (!dialog?.showModal) return

    const body = dialog.querySelector('[data-domain-dialog-body]')
    const note = dialog.querySelector('[data-domain-dialog-note]')
    const closeButton = dialog.querySelector('[data-domain-close]')
    let opener
    let loading
    let submitting = false
    let dirty = false

    async function close() {
        if (submitting || (dirty && !await window.asdigConfirmDiscard(dialog))) return
        dialog.close()
    }

    closeButton.addEventListener('click', close)
    dialog.addEventListener('cancel', event => {
        event.preventDefault()
        close()
    })
    dialog.addEventListener('close', () => {
        loading?.abort()
        opener?.focus()
    })
    body.addEventListener('input', () => { dirty = true })

    document.addEventListener('click', async event => {
        const link = event.target.closest('[data-reseller-domain-details]')
        if (!link || event.defaultPrevented || event.button > 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return
        const url = new URL(link.href)
        const detail = /^\/reseller\/domains\/details\/(primary|site)\/([1-9][0-9]*)$/.exec(url.pathname)
        if (url.origin !== location.origin || !detail) return

        event.preventDefault()
        loading?.abort()
        const request = new AbortController()
        loading = request
        opener = link
        dirty = false
        body.replaceChildren()
        note.textContent = 'Loading domain details…'
        if (!dialog.open) dialog.showModal()

        try {
            const response = await fetch(url, { signal: request.signal, cache: 'no-store' })
            if (!response.ok || response.redirected) throw Error('Domain details could not be loaded.')
            const page = new DOMParser().parseFromString(await response.text(), 'text/html')
            const content = page.querySelector('[data-domain-detail-key]')
            if (content?.dataset.domainDetailKey !== detail[1] + '-' + detail[2]) throw Error('Domain details could not be confirmed.')
            if (loading !== request || !dialog.open) return
            body.replaceChildren(content)
            note.textContent = ''
        } catch (error) {
            if (loading === request && dialog.open && error.name !== 'AbortError') note.textContent = error.message
        }
    })

    dialog.addEventListener('submit', async event => {
        const form = event.target
        if (!form.matches('[data-domain-operation]')) return
        event.preventDefault()
        if (submitting) return

        const url = new URL(form.getAttribute('action'), location.href)
        if (url.origin !== location.origin || !/^\/reseller\/domains\/[1-9][0-9]*\/operations$/.test(url.pathname)) {
            note.textContent = 'Unexpected form destination. Reopen the domain details and try again.'
            return
        }

        submitting = true
        closeButton.disabled = true
        const submit = event.submitter
        if (submit) submit.disabled = true
        note.textContent = 'Queuing domain operation…'
        let canRetry = false

        try {
            const response = await fetch(url, {
                method: 'POST',
                signal: AbortSignal.timeout(15000),
                headers: { Accept: 'application/json' },
                body: new FormData(form),
            })
            if (response.status === 422 || response.status === 429) {
                canRetry = true
                const data = await response.json()
                throw Error(Object.values(data.errors ?? {}).flat().join(' ') || data.message || 'Review the form and try again.')
            }
            if (response.status !== 202 || response.redirected) throw Error('The operation could not be confirmed. Refresh the list before retrying.')

            const data = await response.json()
            const progress = new URL(data.progress_url, location.href)
            if (!Number.isSafeInteger(data.operation_id) || data.operation_id < 1 || progress.origin !== location.origin
                || progress.pathname !== '/reseller/domain-operations/' + data.operation_id + '/progress') {
                throw Error('The queued operation could not be confirmed. Refresh the list before retrying.')
            }
            dirty = false
            note.textContent = 'Domain operation queued.'
            window.asdigCreationProgress(progress.pathname.replace(/\/progress$/, ''), {
                onClose: () => { if (dialog.open) dialog.close() },
            })
        } catch (error) {
            note.textContent = error.name === 'TimeoutError' || error instanceof TypeError
                ? 'The request was interrupted. Refresh the list before retrying.'
                : error.message
        } finally {
            submitting = false
            closeButton.disabled = false
            if (submit && canRetry) submit.disabled = false
        }
    })
})()
