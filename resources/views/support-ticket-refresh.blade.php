<script>
(() => {
    const ticket = document.querySelector('[data-support-ticket]');
    if (!ticket || ticket.dataset.supportStatus === 'closed') return;

    const thread = ticket.querySelector('[data-support-thread]');
    const url = window.location.href;
    let pending = false;

    async function refresh() {
        if (pending || document.hidden || !ticket.isConnected || window.location.href !== url) return;

        pending = true;
        try {
            const response = await fetch(url, {
                cache: 'no-store',
                redirect: 'manual',
                signal: AbortSignal.timeout(10000),
            });

            if (response.type === 'opaqueredirect' || [401, 403, 404].includes(response.status)) {
                stop();
                return;
            }
            if (!response.ok) return;

            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const updatedTicket = page.querySelector('[data-support-ticket]');
            if (updatedTicket?.dataset.supportTicket !== ticket.dataset.supportTicket ||
                !ticket.isConnected || window.location.href !== url) return;

            const status = ticket.querySelector('[data-support-ticket-status]');
            const updatedStatus = updatedTicket.querySelector('[data-support-ticket-status]');
            if (status && updatedStatus && status.textContent !== updatedStatus.textContent) {
                status.textContent = updatedStatus.textContent;
            }
            const updatedThread = updatedTicket.querySelector('[data-support-thread]');
            if (updatedThread && thread.innerHTML !== updatedThread.innerHTML) {
                thread.replaceChildren(...updatedThread.childNodes);
            }

            if (updatedTicket.dataset.supportStatus === 'closed') {
                ticket.querySelector('[data-support-closed]').hidden = false;
                ticket.querySelector('[data-support-reply] textarea').readOnly = true;
                ticket.querySelector('[data-support-reply] button').disabled = true;
                ticket.querySelector('button[form="asdig-support-close-form"]')?.remove();
                ticket.querySelector('[data-support-close]')?.remove();
                stop();
            }
        } catch {
            // Retry on the next interval after a temporary connection failure.
        } finally {
            pending = false;
        }
    }

    function stop() {
        window.clearInterval(timer);
        document.removeEventListener('visibilitychange', refresh);
    }

    const timer = window.setInterval(refresh, 15000);
    document.addEventListener('visibilitychange', refresh);
})();
</script>
