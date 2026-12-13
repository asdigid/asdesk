const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const context = {module: {exports: {}}, URL, location: {href: 'https://panel.example/admin/accounts', origin: 'https://panel.example'}};
vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../public/asdig-creation-flow.js'), 'utf8'), context);
const {accountBatchResult, valid} = context.module.exports;
const item = {id: 1, username: 'client', status: 'queued', operation_id: 10};
function response(overrides = {}) {
    return {kind: 'account-operation', id: 10, name: 'client', status: 'running', message: 'Applying settings', busy: true, completed: false, failed: false, attention: false, steps: [{key: 'queued', label: 'Queued', state: 'done'}, {key: 'website', label: 'Update website', state: 'running'}, {key: 'complete', label: 'Complete', state: 'waiting'}], index: 1, server_now: 100, created: 90, finished: null, ...overrides};
}
test('running account reports the actual worker stage and partial progress', () => {
    const result = accountBatchResult([item], new Map([[10, response()]]), 1);
    assert.equal(result.busy, true);
    assert.equal(result.completed, false);
    assert.equal(result.progress_percent, 50);
    assert.match(result.steps[0].label, /Update website/);
    assert.equal(valid(result, {kind: 'account-bulk', id: 1}), true);
});
test('all successful accounts finish with a completed result', () => {
    const result = accountBatchResult([item], new Map([[10, response({busy: false, completed: true, status: 'completed', finished: 99})]]), 1);
    assert.equal(result.completed, true);
    assert.equal(result.busy, false);
    assert.equal(result.progress_percent, 100);
    assert.equal(result.finished, 99);
});
test('failed and skipped requests remain visible and never count as success', () => {
    const skipped = {id: 2, username: 'other', status: 'skipped', message: 'Already active', operation_id: null};
    const result = accountBatchResult([item, skipped], new Map([[10, response({busy: false, failed: true, status: 'failed'})]]), 1);
    assert.equal(result.completed, false);
    assert.equal(result.failed, true);
    assert.equal(result.steps[0].state, 'failed');
    assert.equal(result.steps[1].state, 'skipped');
    assert.match(result.message, /1 failed; 1 skipped; 0 pending/);
});
test('an all-skipped selection finishes without fetching nonexistent operations', () => {
    const result = accountBatchResult([{id: 1, username: 'client', operation_id: null, status: 'skipped'}], new Map(), 1);
    assert.equal(result.busy, false);
    assert.equal(result.attention, true);
    assert.equal(result.completed, false);
});
test('a mismatched operation or username is rejected', () => {
    assert.throws(() => accountBatchResult([item], new Map([[10, response({name: 'wrong'})]]), 1));
    assert.throws(() => accountBatchResult([item], new Map([[10, response({id: 99})]]), 1));
    assert.throws(() => accountBatchResult([item], new Map(), 1));
});
test('the progress contract supports the existing fifty-account selection limit', () => {
    const items = Array.from({length: 50}, (_, i) => ({id: i + 1, username: 'client' + i, operation_id: null, status: 'skipped'}));
    const result = accountBatchResult(items, new Map(), 1);
    assert.equal(result.steps.length, 50);
    assert.equal(valid(result, {kind: 'account-bulk', id: 1}), true);
    assert.equal(valid(result, {kind: 'sql-bulk', id: 1}), false);
});
