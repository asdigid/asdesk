const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const context = {module: {exports: {}}, URL, location: {href: 'https://panel.example:2087/admin/accounts/13', origin: 'https://panel.example:2087'}};
vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../public/asdig-account-actions.js'), 'utf8'), context);
const {submissionURL} = context.module.exports;
for (const action of ['suspend', 'resume', 'ssl', 'delete']) {
    test(action + ' uses the form attribute when the action field shadows form.action', () => {
        const form = {action: {name: 'action', value: action}, getAttribute: name => name === 'action' ? '/admin/accounts/13/operations' : null};
        assert.equal(submissionURL(form).href, 'https://panel.example:2087/admin/accounts/13/operations');
    });
}
test('create and edit submissions remain supported', () => {
    for (const url of ['/admin/accounts', '/admin/accounts/13']) {
        assert.equal(submissionURL({getAttribute: () => url}).pathname, url);
    }
});
test('foreign origins and unrelated routes remain rejected', () => {
    for (const url of ['https://other.example/admin/accounts/13/operations', '/admin/settings', '/admin/accounts/13/operations?extra=1']) {
        assert.throws(() => submissionURL({getAttribute: () => url}));
    }
});
