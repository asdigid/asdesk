const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const context = {module: {exports: {}}};
vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../public/asdesk-dns-advanced.js'), 'utf8'), context);
const {serializeRows} = context.module.exports;
const empty = () => ({name: '', type: 'A', ttl: '300', value: ''});
test('ten initial blank rows are skipped when two records are filled', () => {
    const rows = Array.from({length: 10}, empty);
    rows[0] = {name: 'www', type: 'A', ttl: '300', value: '104.168.82.69'};
    rows[8] = {name: 'api', type: 'A', ttl: '14400', value: '104.168.82.69'};
    assert.equal(serializeRows(rows), 'www 300 A 104.168.82.69\napi 14400 A 104.168.82.69');
});
test('TXT quoting and spaces remain intact', () => {
    assert.equal(serializeRows([{name: '@', type: 'TXT', ttl: '300', value: '"v=spf1 -all" "second chunk"'}]), '@ 300 TXT "v=spf1 -all" "second chunk"');
});
test('incomplete fields identify the row', () => {
    assert.throws(() => serializeRows([empty(), {name: 'www', type: 'A', ttl: '300', value: ''}]), /Row 2/);
});
test('zero records and more than fifty rows are rejected', () => {
    assert.throws(() => serializeRows(Array.from({length: 10}, empty)), /at least one/);
    assert.throws(() => serializeRows(Array.from({length: 51}, empty)), /50/);
});
test('invalid TTL and newline injection are rejected', () => {
    assert.throws(() => serializeRows([{name: 'www', type: 'A', ttl: '1', value: '104.168.82.69'}]), /TTL/);
    assert.throws(() => serializeRows([{name: 'www', type: 'A', ttl: '300', value: '104.168.82.69\nother 300 A 1.1.1.1'}]), /one record per row/);
});
test('protected or unsupported record types cannot be submitted through field rows', () => {
    assert.throws(() => serializeRows([{name: '@', type: 'NS', ttl: '300', value: 'ns.example.net.'}]), /supported type/);
});
