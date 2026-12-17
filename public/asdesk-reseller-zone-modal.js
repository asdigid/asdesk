(() => {
    const dialog = document.querySelector('#reseller-zone-dialog')
    if (!dialog?.showModal) return

    const content = dialog.querySelector('[data-zone-content]')
    const status = dialog.querySelector('[data-zone-status]')
    const refresh = dialog.querySelector('[data-zone-refresh]')
    const close = dialog.querySelector('[data-zone-close]')
    let opener
    let url
    let pending
    let submitting = false

    function display(html) {
        const page = new DOMParser().parseFromString(html, 'text/html')
        const zone = [...page.querySelectorAll('[data-reseller-zone]')]
            .find(section => section.dataset.resellerZone === url.searchParams.get('zone'))
        if (!zone) throw Error('The selected DNS zone could not be loaded.')
        const feedback = zone.querySelector('[data-zone-feedback]')
        status.textContent = feedback?.textContent.trim() ?? ''
        feedback?.remove()
        const filters = zone.querySelector('[data-zone-filters]')
        if (filters) filters.hidden = false
        content.replaceChildren(zone)
    }

    async function loadZone() {
        pending?.abort()
        const controller = new AbortController()
        pending = controller
        status.textContent = 'Loading DNS records…'
        try {
            const response = await fetch(url, {signal: controller.signal, cache: 'no-store'})
            if (!response.ok || response.redirected) throw Error('DNS records could not be loaded. Check your session and access.')
            const html = await response.text()
            if (dialog.open && pending === controller) display(html)
        } catch (error) {
            if (dialog.open && pending === controller && error.name !== 'AbortError') status.textContent = error.message
        }
    }

    document.addEventListener('click', event => {
        const link = event.target.closest('[data-reseller-zone-link]')
        if (!link || event.defaultPrevented || event.button > 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return
        event.preventDefault()
        opener = link
        url = new URL(link.href)
        content.replaceChildren()
        dialog.showModal()
        loadZone()
    })
    refresh.addEventListener('click', loadZone)
    close.addEventListener('click', () => dialog.close())
    dialog.addEventListener('cancel', event => { if (submitting) event.preventDefault() })
    dialog.addEventListener('close', () => {
        pending?.abort()
        opener?.focus()
    })

    function filterRecords() {
        const search = content.querySelector('[data-zone-search]')?.value.trim().toLowerCase() ?? ''
        const type = content.querySelector('[data-zone-type]')?.value ?? ''
        const records = [...content.querySelectorAll('[data-zone-record]')]
        for (const row of records) {
            const fields = [row.cells[0].textContent, row.cells[3].textContent]
            row.hidden = Boolean((type && row.dataset.zoneRecord !== type) || !fields.some(value => value.toLowerCase().includes(search)))
        }
        const empty = content.querySelector('[data-zone-empty]')
        if (empty) empty.hidden = records.some(row => !row.hidden)
    }

    content.addEventListener('input', event => {
        if (event.target.matches('[data-zone-search], [data-zone-type]')) filterRecords()
    })

    content.addEventListener('submit', async event => {
        event.preventDefault()
        if (submitting) return
        const form = event.target
        const endpoint = new URL(form.getAttribute('action'), location.href)
        if (endpoint.origin !== location.origin || !endpoint.pathname.startsWith(url.pathname + '/dns/')) return
        const data = new FormData(form, event.submitter)
        submitting = true
        close.disabled = refresh.disabled = true
        if (event.submitter) event.submitter.disabled = true
        status.textContent = 'Submitting DNS change…'
        try {
            const response = await fetch(endpoint, {method: 'POST', body: data, headers: {Accept: 'application/json'}})
            if (response.status === 422) {
                const error = await response.json()
                throw Error(Object.values(error.errors ?? {}).flat().join(' ') || error.message)
            }
            const result = new URL(response.url, location.href)
            if (!response.ok || !response.redirected || result.origin !== url.origin || result.pathname !== url.pathname) {
                throw Error('The change could not be confirmed. Refresh the records before retrying.')
            }
            display(await response.text())
        } catch (error) {
            status.textContent = error.message
        } finally {
            submitting = false
            close.disabled = refresh.disabled = false
            if (event.submitter) event.submitter.disabled = false
        }
    })
})()
