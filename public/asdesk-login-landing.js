(() => {
    'use strict';
    const root = document.querySelector('[data-login-landing]');
    if (!root) return;
    const client = root.querySelector('[data-client-login]');
    const toggle = root.querySelector('[data-landing-toggle]');
    const countdown = root.querySelector('[data-landing-countdown]');
    const seconds = root.querySelector('[data-landing-seconds]');
    const status = root.querySelector('[data-landing-status]');
    let remaining = 15000;
    let deadline;
    let timer;

    function pause() {
        if (timer === undefined) return;
        remaining = Math.max(0, deadline - Date.now());
        clearInterval(timer);
        timer = undefined;
        countdown.hidden = true;
        status.textContent = 'Automatic redirect paused.';
        toggle.textContent = 'Resume';
    }

    function updateCountdown() {
        const timeLeft = Math.max(0, deadline - Date.now());
        seconds.textContent = String(Math.ceil(timeLeft / 1000));
        if (timeLeft === 0) {
            clearInterval(timer);
            timer = undefined;
            remaining = 0;
            countdown.hidden = true;
            status.textContent = 'Opening Client sign in…';
            toggle.disabled = true;
            window.location.assign(client.href);
        }
    }

    function resume() {
        deadline = Date.now() + remaining;
        countdown.hidden = false;
        status.textContent = '';
        toggle.textContent = 'Pause';
        timer = setInterval(updateCountdown, 250);
        updateCountdown();
    }

    toggle.addEventListener('click', () => {
        if (timer === undefined) {
            resume();
        } else {
            pause();
        }
    });
    window.addEventListener('pagehide', pause);
    window.addEventListener('pageshow', (event) => {
        if (event.persisted && remaining === 0) {
            remaining = 15000;
            status.textContent = 'Automatic redirect paused.';
            toggle.textContent = 'Resume';
            toggle.disabled = false;
        }
    });
    resume();
})();
