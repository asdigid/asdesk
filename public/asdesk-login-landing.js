(() => {
    'use strict';
    const root = document.querySelector('[data-login-landing]');
    if (!root) return;
    const client = root.querySelector('[data-client-login]');
    const admin = root.querySelector('[data-admin-login]');
    const stay = root.querySelector('[data-landing-stay]');
    const countdown = root.querySelector('[data-landing-countdown]');
    const seconds = root.querySelector('[data-landing-seconds]');
    const status = root.querySelector('[data-landing-status]');
    const deadline = Date.now() + 15000;
    let stopped = false;
    let timer;
    function stop(message = '') {
        stopped = true;
        clearInterval(timer);
        countdown.hidden = true;
        status.textContent = message;
    }
    timer = setInterval(() => {
        if (stopped) return;
        const remaining = Math.max(0, Math.ceil((deadline - Date.now()) / 1000));
        seconds.textContent = String(remaining);
        if (remaining === 0) {
            stop('Opening Client sign in…');
            window.location.assign(client.href);
        }
    }, 250);
    stay.addEventListener('click', () => {
        stop('Automatic redirect paused. Choose a login whenever you are ready.');
        stay.disabled = true;
    });
    client.addEventListener('click', () => stop());
    admin.addEventListener('click', () => stop());
    window.addEventListener('pagehide', () => stop('Automatic redirect paused. Choose a login whenever you are ready.'), {once: true});
})();
