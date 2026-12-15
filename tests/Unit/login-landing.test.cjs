const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync('public/asdesk-login-landing.js', 'utf8');
function page() {
    let now = 0, tick;
    const redirects = [], events = {};
    const elements = Object.fromEntries(['client-login', 'landing-toggle', 'landing-countdown', 'landing-seconds', 'landing-status'].map(name => [name, {
        href: `https://manage.example.test/${name}`, textContent: '', hidden: false,
        addEventListener(event, callback) {events[`${name}:${event}`] = callback;},
    }]));
    vm.runInNewContext(source, {
        document: {querySelector: () => ({querySelector: selector => elements[selector.slice(6, -1)]})},
        Date: {now: () => now}, setInterval: callback => {tick = callback; return 1;}, clearInterval: () => {tick = undefined;},
        window: {location: {assign: url => redirects.push(url)}, addEventListener: (event, callback) => {events[event] = callback;}},
    });
    return {elements, redirects, events, advance: value => {now = value; tick?.();}};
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
test('pauses and resumes the countdown with the remaining time', () => {
    const p = page();
    const toggle = p.elements['landing-toggle'];
    assert.equal(toggle.textContent, 'Pause');

    p.advance(5000);
    p.events['landing-toggle:click']();
    p.advance(60000);
    assert.deepEqual(p.redirects, []);
    assert.equal(toggle.textContent, 'Resume');
    assert.equal(p.elements['landing-countdown'].hidden, true);
    assert.match(p.elements['landing-status'].textContent, /paused/);

    p.events['landing-toggle:click']();
    assert.equal(toggle.textContent, 'Pause');
    assert.equal(p.elements['landing-countdown'].hidden, false);
    assert.equal(p.elements['landing-status'].textContent, '');
    assert.equal(p.elements['landing-seconds'].textContent, '10');
    p.advance(69999);
    assert.deepEqual(p.redirects, []);
    p.advance(70000);
    assert.deepEqual(p.redirects, [p.elements['client-login'].href]);
});

test('leaving the page pauses automatic navigation', () => {
    const p = page();
    p.events.pagehide();
    p.advance(16000);
    assert.deepEqual(p.redirects, []);
    assert.equal(p.elements['landing-toggle'].textContent, 'Resume');
});

test('returning after an automatic redirect leaves the chooser paused', () => {
    const p = page();
    p.advance(15000);
    p.events.pagehide();
    p.events.pageshow({persisted: true});
    assert.equal(p.elements['landing-toggle'].textContent, 'Resume');
    assert.equal(p.elements['landing-toggle'].disabled, false);
    p.events['landing-toggle:click']();
    assert.equal(p.elements['landing-seconds'].textContent, '15');
});
