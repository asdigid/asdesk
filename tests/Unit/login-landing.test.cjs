const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync('public/asdesk-login-landing.js', 'utf8');
function page() {
    let now = 0, tick;
    const redirects = [], events = {};
    const elements = Object.fromEntries(['client-login', 'admin-login', 'landing-stay', 'landing-countdown', 'landing-seconds', 'landing-status'].map(name => [name, {
        href: `https://manage.example.test/${name}`, textContent: '', hidden: false,
        addEventListener(event, callback) {events[`${name}:${event}`] = callback;},
    }]));
    vm.runInNewContext(source, {
        document: {querySelector: () => ({querySelector: selector => elements[selector.slice(6, -1)]})},
        Date: {now: () => now}, setInterval: callback => {tick = callback; return 1;}, clearInterval: () => {},
        window: {location: {assign: url => redirects.push(url)}, addEventListener: (event, callback) => {events[event] = callback;}},
    });
    return {elements, redirects, events, advance: value => {now = value; tick();}};
}
test('redirects only to client login after fifteen seconds, once', () => {
    const p = page();
    p.advance(14999);
    assert.deepEqual(p.redirects, []);
    assert.equal(p.elements['landing-seconds'].textContent, '1');
    p.advance(15000);
    p.advance(20000);
    assert.deepEqual(p.redirects, [p.elements['client-login'].href]);
});
test('Stay here permanently cancels the countdown for this visit', () => {
    const p = page();
    p.events['landing-stay:click']();
    p.advance(60000);
    assert.deepEqual(p.redirects, []);
    assert.equal(p.elements['landing-stay'].disabled, true);
    assert.equal(p.elements['landing-countdown'].hidden, true);
    assert.match(p.elements['landing-status'].textContent, /paused/);
});
for (const event of ['client-login:click', 'admin-login:click', 'pagehide']) {
    test(`${event} cancels automatic navigation`, () => {
        const p = page();
        p.events[event]();
        p.advance(16000);
        assert.deepEqual(p.redirects, []);
    });
}
