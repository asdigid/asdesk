const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const modulePath = path.resolve(__dirname, '../../server-agent/global_service_proxy.py');
const markup = fs.readFileSync(modulePath, 'utf8').match(/return r'''(<script id="asdig-space-title">[^]*?<\/script>)'''/)[1];
const script = markup.replace(/^<script[^>]*>/, '').replace(/<\/script>$/, '');

function page(initial, base = 'Mail | SOGo') {
    let observer;
    let defaultTitle = base;
    const node = {
        getAttribute: name => name === 'sg-default' ? defaultTitle : null,
        setAttribute(name, value) { assert.equal(name, 'sg-default'); defaultTitle = value; },
    };
    const document = {
        title: initial,
        querySelector(selector) { assert.equal(selector, 'head > title'); return node; },
    };
    vm.runInNewContext(script, {
        document,
        MutationObserver: class {
            constructor(callback) { observer = callback; }
            observe(target, options) {
                assert.equal(target, node);
                assert.equal(options.subtree, true);
                assert.equal(options.characterData, true);
            }
        },
    });
    return {document, update: () => observer(), base: () => defaultTitle};
}

test('brands login and dynamic inbox, calendar and contacts titles', () => {
    const view = page('SOGo');
    assert.equal(view.document.title, 'ASDIG Space');
    assert.equal(view.base(), 'Mail | ASDIG Space');
    for (const [before, after] of [
        ['(8) Inbox | Mail | SOGo', '(8) Inbox | Mail | ASDIG Space'],
        ['Calendar | SOGo', 'Calendar | ASDIG Space'],
        ['Contacts | SOGo', 'Contacts | ASDIG Space'],
        ['SOGo | Mail | SOGo', 'SOGo | Mail | ASDIG Space'],
    ]) {
        view.document.title = before;
        view.update();
        assert.equal(view.document.title, after);
        view.update();
        assert.equal(view.document.title, after);
    }
});

test('leaves unrelated titles unchanged and does not read message documents', () => {
    for (const title of ['ASDIG Space', 'SOGo discussion | Mail', 'Inbox | Mail | MySOGo']) {
        const view = page(title, null);
        assert.equal(view.document.title, title);
        assert.equal(view.base(), null);
    }
});

test('injected script avoids NGINX variable interpolation and quoted-string breaks', () => {
    assert.equal(script.includes('$'), false);
    assert.equal(script.includes("'"), false);
});

function faviconPage(existing) {
    const source = fs.readFileSync(modulePath, 'utf8');
    const svg = source.match(/svg = '([^']+)'/)[1];
    const uri = 'data:image/svg+xml;base64,' + Buffer.from(svg).toString('base64');
    const markup = source.match(/return '(<script id="asdig-space-favicon">[^]*?<\/script>)'/)[1].replace("' + icon + '", uri);
    const code = markup.replace(/^<script[^>]*>/, '').replace(/<\/script>$/, '');
    const icons = existing ? [{href: '/SOGo.woa/favicon.ico', type: 'image/x-icon'}] : [];
    vm.runInNewContext(code, {document: {
        querySelectorAll(selector) { assert.equal(selector, 'head link[rel~=icon]'); return icons.slice(); },
        createElement(tag) { assert.equal(tag, 'link'); return {}; },
        head: {appendChild(icon) { icons.push(icon); }},
    }});
    return {icons, uri, code};
}

test('replaces existing SOGo favicon with the panel blue A mark', () => {
    const {icons, uri, code} = faviconPage(true);
    assert.equal(icons.length, 1);
    assert.equal(icons[0].href, uri);
    assert.equal(icons[0].type, 'image/svg+xml');
    const svg = Buffer.from(uri.split(',')[1], 'base64').toString();
    assert.match(svg, /fill="#2453e9"/);
    assert.match(svg, />A<\/text>/);
    assert.equal(code.includes('$'), false);
    assert.equal(code.includes("'"), false);
});

test('adds a favicon link when the page has none', () => {
    const {icons, uri} = faviconPage(false);
    assert.equal(icons.length, 1);
    assert.equal(icons[0].rel, 'icon');
    assert.equal(icons[0].href, uri);
});
