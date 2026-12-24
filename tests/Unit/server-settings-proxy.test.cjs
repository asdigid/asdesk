const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function target() {
    const listeners = new Map();
    return {
        addEventListener(type, handler) {
            if (!listeners.has(type)) listeners.set(type, []);
            listeners.get(type).push(handler);
        },
        emit(type, event = {}) {
            for (const handler of listeners.get(type) || []) handler(event);
        },
    };
}

function settings(response, {withProgress = true, service = 'manage'} = {}) {
    const container = {dataset: {operationId: ''}};
    const message = {textContent: ''};
    const review = {textContent: ''};
    const confirm = target(), cancel = target();
    let open = false;
    const dialog = {
        ...target(),
        setAttribute() {},
        showModal() { open = true; },
        close() { open = false; },
        querySelector(selector) {
            return {'[data-hostname-review]': review, '[data-hostname-apply]': confirm, '[data-hostname-cancel]': cancel}[selector];
        },
    };
    const document = {
        ...target(),
        getElementById: () => container,
        createElement: () => dialog,
        body: {append() {}},
        querySelector: selector => selector === '#asdig-server-settings' ? container : message,
        querySelectorAll: () => [],
    };
    const requests = [], progress = [];
    const window = withProgress ? {asdigCreationProgress: (...args) => progress.push(args)} : {};
    const fields = [['_token', 'test-token'], ['action', 'service_proxy_apply'],
        ['expected_hostname', 'medina.xkar.web.id'], ['manage_target', 'https://manage.xkar.web.id:2087']];
    if (service === 'mail') {
        fields.pop();
        fields.push(['proxy_service', 'mail'], ['mail_target', 'https://mail.xkar.web.id']);
    }
    const form = {
        fields,
        matches: selector => selector === '[data-server-setting]',
        reportValidity: () => true,
        querySelector: selector => selector === '[name="action"]' ? {value: 'service_proxy_apply'} : (['mail', 'webmail'].includes(service) ? {value: service} : null),
    };
    const context = {
        window, document, AbortController, setTimeout, clearTimeout,
        FormData: class extends Map { constructor(source) { super(source.fields); } },
        fetch: async (url, options) => { requests.push({url, options}); return response; },
    };
    vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../public/asdig-server-settings.js'), 'utf8'), context);
    return {
        review, message, requests, progress, confirm, cancel,
        open: () => open,
        submit: () => document.emit('submit', {target: form, preventDefault() {}}),
    };
}

const accepted = () => ({ok: true, status: 202, redirected: false, json: async () => ({operation_id: 42})});
const flush = () => new Promise(setImmediate);

test('review and confirm queues a Manage operation with acknowledgement and shows its number', async () => {
    const ui = settings(accepted());
    ui.submit();
    assert.equal(ui.open(), true);
    assert.equal(ui.requests.length, 0);
    assert.match(ui.review.textContent, /Only manage.customer-domain must point to this server/);
    ui.confirm.emit('click');
    await flush();
    assert.equal(ui.open(), false);
    assert.equal(ui.requests.length, 1);
    const request = ui.requests[0];
    assert.equal(request.url, '/admin/server-settings/operations');
    assert.equal(request.options.method, 'POST');
    assert.equal(request.options.body.get('action'), 'service_proxy_apply');
    assert.equal(request.options.body.get('acknowledge'), '1');
    assert.equal(request.options.body.get('manage_target'), 'https://manage.xkar.web.id:2087');
    assert.match(ui.message.textContent, /Operation #42 queued/);
    assert.equal(ui.progress.length, 1);
    assert.equal(ui.progress[0][0], '/admin/server-operations/42');
});

test('cancelling the review does not queue an operation', async () => {
    const ui = settings(accepted());
    ui.submit();
    ui.cancel.emit('click');
    ui.confirm.emit('click');
    await flush();
    assert.equal(ui.open(), false);
    assert.equal(ui.requests.length, 0);
});

test('validation failures are visible after the review dialog closes', async () => {
    const ui = settings({ok: false, status: 422, json: async () => ({errors: {action: ['Set an administrator email.']}})});
    ui.submit();
    ui.confirm.emit('click');
    await flush();
    assert.equal(ui.open(), false);
    assert.equal(ui.message.textContent, 'Set an administrator email.');
    assert.equal(ui.progress.length, 0);
});

test('a queued operation remains visible when the progress component is unavailable', async () => {
    const ui = settings(accepted(), {withProgress: false});
    ui.submit();
    ui.confirm.emit('click');
    await flush();
    assert.match(ui.message.textContent, /Operation #42 queued/);
});


test('Mail review queues a Mail-only operation through the same confirmation flow', async () => {
    const ui = settings(accepted(), {service: 'mail'});
    ui.submit();
    assert.equal(ui.requests.length, 0);
    assert.match(ui.review.textContent, /Only Mail DNS is required/);
    ui.confirm.emit('click');
    await flush();
    assert.equal(ui.requests.length, 1);
    const data = ui.requests[0].options.body;
    assert.equal(data.get('action'), 'service_proxy_apply');
    assert.equal(data.get('proxy_service'), 'mail');
    assert.equal(data.get('mail_target'), 'https://mail.xkar.web.id');
    assert.equal(data.has('manage_target'), false);
    assert.equal(data.get('acknowledge'), '1');
    assert.match(ui.message.textContent, /Operation #42 queued/);
});


test('Webmail proxy review names the independent Webmail service', () => {
    const view = settings(accepted(), {service: 'webmail'});
    view.submit();
    assert.equal(view.open(), true);
    assert.match(view.review.textContent, /webmail\.customer-domain/);
    assert.match(view.review.textContent, /Existing Mail and Manage proxies are preserved/);
    assert.equal(view.requests.length, 0);
});
