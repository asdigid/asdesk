(() => {
    'use strict';
    const anchors = new WeakMap();
    const waiting = new Set(['pending', 'queued', 'provisioning', 'dns_pending', 'ssl_pending']);
    function tick() {
        for (const node of document.querySelectorAll('[data-setup-time]')) {
            const d = node.dataset;
            const start = Number(d.timeStart), end = Number(d.timeEnd), server = Number(d.timeNow);
            const label = node.querySelector('[data-time-label]'), value = node.querySelector('[data-time-value]');
            if (!label || !value) continue;
            if (d.timeMode === 'stage') {
                node.hidden = d.timeKnown !== 'true';
                if (node.hidden) continue;
                let anchor = anchors.get(node);
                if (!anchor || anchor.server !== server) {
                    anchor = {server, clock: performance.now()}; anchors.set(node, anchor);
                }
                const live = d.timeState === 'provisioning';
                const seconds = Math.max(0, Math.floor(Number(d.timeBase || 0) + (live ? server + (performance.now() - anchor.clock) / 1000 - start : 0)));
                label.textContent = live ? 'Elapsed' : 'Time';
                value.textContent = String(Math.floor(seconds / 60)).padStart(2, '0') + ':' + String(seconds % 60).padStart(2, '0');
                continue;
            }
            const live = waiting.has(d.timeState) && !end;
            if (!Number.isFinite(start) || start <= 0 || (!end && !live) || !Number.isFinite(server) || server <= 0) {
                label.textContent = 'Total time'; value.textContent = 'Not recorded'; continue;
            }
            let anchor = anchors.get(node);
            if (!anchor || anchor.server !== server) {
                anchor = {server, clock: performance.now()}; anchors.set(node, anchor);
            }
            const finish = end || anchor.server + (performance.now() - anchor.clock) / 1000;
            const seconds = Math.max(0, Math.floor(finish - start));
            label.textContent = end ? (d.timeState === 'failed' ? 'Stopped after' : 'Total time') : 'Elapsed';
            value.textContent = String(Math.floor(seconds / 60)).padStart(2, '0') + ':' + String(seconds % 60).padStart(2, '0');
        }
    }
    tick();
    const timer = setInterval(tick, 1000);
    document.addEventListener('visibilitychange', tick);
    window.addEventListener('pagehide', () => clearInterval(timer), {once: true});
})();
