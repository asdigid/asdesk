(() => {
    'use strict';
    const health = document.querySelector('[aria-labelledby="service-health-heading"]');
    const maintenance = document.querySelector('[data-dashboard-maintenance]');
    if (!health || !maintenance) return;
    function openErrors() {
        const dialog = maintenance.querySelector('[data-maintenance-dialog]');
        if (!dialog.querySelector('[data-maintenance-error]')) return false;
        dialog.showModal();
        return true;
    }
    openErrors();
    maintenance.addEventListener('click', event => {
        const dialog = maintenance.querySelector('[data-maintenance-dialog]');
        if (event.target.closest('[data-open-maintenance]')) dialog.showModal();
        if (event.target.closest('[data-close-maintenance]')) dialog.close();
    });
    let submitting = false;
    maintenance.addEventListener('submit', async event => {
        const form = event.target;
        const details = form.closest('[data-maintenance-windows], [data-maintenance-dialog]');
        if (!details) return;
        event.preventDefault();
        if (submitting) return;
        const notice = details.querySelector('[data-maintenance-notice]');
        const button = event.submitter || form.querySelector('button[type="submit"]');
        const data = new FormData(form);
        submitting = true;
        button.disabled = true;
        notice.textContent = 'Updating maintenance windows…';
        try {
            const response = await fetch(form.action, {
                method: 'POST',
                body: data,
                credentials: 'same-origin',
                headers: {Accept: 'text/html'},
                cache: 'no-store',
            });
            if (!response.ok) throw new Error();
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const updated = page.querySelector('[aria-labelledby="service-health-heading"]');
            const updatedMaintenance = page.querySelector('[data-dashboard-maintenance]');
            const windows = updatedMaintenance?.querySelector('[data-maintenance-windows]');
            if (!updated || !windows) throw new Error();
            health.replaceChildren(...updated.childNodes);
            maintenance.replaceChildren(...updatedMaintenance.childNodes);
            if (!openErrors()) maintenance.querySelector('#dashboard-maintenance-heading').focus();
        } catch {
            notice.textContent = 'Could not verify the update. Refresh Overview before retrying.';
        } finally {
            button.disabled = false;
            submitting = false;
        }
    });
})();
