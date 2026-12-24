const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.resolve(__dirname, '../../public/asdig-domain-workspace.js'), 'utf8');

function workspace(action = 'delete') {
    const events = {};
    const control = key => ({disabled: false, addEventListener(type, callback) { events[key + type] = callback; }});
    const review = control('review'), apply = control('apply');
    const ack = {checked: false}, confirmation = {value: ''};
    const bulkScope = {...control('scope'), value: 'website_keep_files_v2'}, bulkFiles = {...control('files'), value: ''};
    const close = {textContent: ''}, deletion = {hidden: true};
    const bulk = {
        open: false,
        querySelector(selector) { return selector === '[data-domain-bulk-close]' ? close : deletion; },
        showModal() { this.open = true; },
    };
    const calls = [];
    const context = {
        toolbar: {
            dataset: {previewUrl: '/preview', bulkUrl: '/bulk'},
            querySelector(selector) { return selector === '[data-domain-bulk-review]' ? review : {value: action}; },
        },
        apply, bulk, ack, confirmation, bulkScope, bulkFiles, bulkNote: {textContent: ''},
        bulkGeneration: 0, bulkTimer: null, token: '', items: [], action: '', busy: false, done: false,
        selected: () => [4, 7], clearTimeout() {}, setTimeout() {}, pollBulk() {}, renderBulk() {}, closeBulk() {}, finish() {},
        async json(url, payload) {
            calls.push({url, payload});
            return url === '/preview' ? {confirmation_token: 'review-token', names: {4: 'one.example', 7: 'two.example'}} : {results: []};
        },
    };
    vm.createContext(context);
    for (const marker of ['function enable()', "toolbar.querySelector('[data-domain-bulk-review]').addEventListener", "apply.addEventListener('click'", "bulkScope.addEventListener('change'"]) {
        const line = source.split('\n').find(line => line.trim().startsWith(marker));
        assert.ok(line, 'Expected domain bulk handler');
        vm.runInContext(line, context);
    }
    return {events, calls, apply, ack, confirmation, context, bulkScope, bulkFiles};
}

test('bulk delete preview and confirmed queue use the file-preserving scope', async () => {
    const view = workspace();
    await view.events.reviewclick();
    assert.equal(view.calls[0].payload.delete_scope, 'website_keep_files_v2');
    assert.equal(view.apply.disabled, true);
    await view.events.applyclick();
    assert.equal(view.calls.length, 1);
    view.ack.checked = true;
    view.confirmation.value = 'DELETE';
    view.context.enable();
    assert.equal(view.apply.disabled, false);
    await view.events.applyclick();
    assert.equal(view.calls[1].payload.delete_scope, 'website_keep_files_v2');
    assert.equal(view.calls[1].payload.confirmation_token, 'review-token');
    assert.equal(view.calls[1].payload.confirmation, 'DELETE');
    assert.deepEqual(Array.from(view.calls[1].payload.ids), [4, 7]);
});

test('bulk SSL review has no delete scope', async () => {
    const view = workspace('ssl');
    await view.events.reviewclick();
    assert.equal(view.calls[0].payload.delete_scope, null);
    assert.equal(view.apply.disabled, false);
});


test('changing to file removal requires review again and both typed confirmations', async () => {
    const view = workspace();
    await view.events.reviewclick();
    view.bulkScope.value = 'website_files_backup_v3';
    await view.events.scopechange();
    assert.equal(view.calls[1].payload.delete_scope, 'website_files_backup_v3');
    assert.equal(view.apply.disabled, true);
    view.ack.checked = true;
    view.confirmation.value = 'DELETE';
    view.context.enable();
    assert.equal(view.apply.disabled, true);
    view.bulkFiles.value = 'DELETE FILES';
    view.context.enable();
    assert.equal(view.apply.disabled, false);
    await view.events.applyclick();
    assert.equal(view.calls[2].payload.delete_scope, 'website_files_backup_v3');
    assert.equal(view.calls[2].payload.files_confirmation, 'DELETE FILES');
});
