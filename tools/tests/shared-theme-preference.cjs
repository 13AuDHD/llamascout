const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const root = path.join(__dirname, '../..');
const themeCode = fs.readFileSync(path.join(root, 'js/theme-preference.js'), 'utf8');
const panelCode = fs.readFileSync(path.join(root, 'js/accessibility.js'), 'utf8');
let shared = '';
let cookieWrite = '';
const map = seed => new Map(seed || []);
const roots = ['llamascout.com', 'account.llamascout.com'];
function open(host, values, blocked = false) {
    const listeners = {};
    const window = {
        location: {hostname: host},
        localStorage: {
            getItem: k => { if (blocked) throw Error('blocked'); return values.get(k) ?? null; },
            setItem: (k, v) => { if (blocked) throw Error('blocked'); values.set(k, v); },
            removeItem: k => values.delete(k)
        },
        addEventListener: (event, fn) => (listeners[event] ||= []).push(fn)
    };
    const controls = new Map();
    const document = {
        documentElement: {dataset: {}},
        get cookie() { return roots.includes(host) ? shared : ''; },
        set cookie(v) { assert(roots.includes(host)); cookieWrite = v; shared = v.split(';')[0]; },
        getElementById(id) {
            if (!controls.has(id)) controls.set(id, {value: '', checked: false,
                addEventListener(event, fn) { this[event] = fn; }});
            return controls.get(id);
        },
        addEventListener() {}
    };
    const ctx = {window, document, localStorage: window.localStorage};
    vm.runInNewContext(themeCode, ctx);
    vm.runInNewContext(panelCode, ctx);
    return {document, window, controls, restore() { for (const fn of listeners.pageshow) fn({persisted:true}); }};
}
const publicStorage = map([['llama-theme', 'light']]);
const accountStorage = map([['llama-theme', 'dark']]);
const pub = open('llamascout.com', publicStorage);
assert.equal(shared, 'llama-theme=light', 'Migrate a local public preference');
assert.equal(pub.document.documentElement.dataset.theme, 'light');
assert.match(cookieWrite, /Domain=llamascout\.com; Path=\/;.*SameSite=Lax; Secure/);
const acc = open('account.llamascout.com', accountStorage);
assert.equal(acc.document.documentElement.dataset.theme, 'light');
assert.equal(acc.controls.get('theme-select').value, 'light');
assert.equal(accountStorage.get('llama-theme'), 'light');
acc.controls.get('theme-select').value = 'dark';
acc.controls.get('theme-select').change();
assert.equal(shared, 'llama-theme=dark');
pub.restore();
assert.equal(pub.document.documentElement.dataset.theme, 'dark');
assert.equal(pub.controls.get('theme-select').value, 'dark');
assert.equal(publicStorage.get('llama-theme'), 'dark');
acc.controls.get('accessibility-reset').click();
assert.equal(shared, 'llama-theme=system');
pub.restore();
assert.equal(pub.document.documentElement.dataset.theme, undefined);
assert.equal(pub.controls.get('theme-select').value, 'system');
assert.equal(open('account.llamascout.com', map(), true).controls.get('theme-select').value, 'system', 'Cookie works when local storage is blocked');
open('admin.llamascout.com', map([['llama-theme', 'dark']]));
assert.equal(shared, 'llama-theme=system', 'Do not overwrite the public preference from Basecamp');
const header = fs.readFileSync(path.join(root,'partials/header.php'),'utf8');
for (const asset of ['keyline-wordmark-green.svg', 'keyline-wordmark-white.svg']) {
    assert(header.includes("$siteUrl . '/images/brand/" + asset + "'"));
}
assert(header.includes("llama_header_pin_asset_url($siteUrl, $activeHeaderPin)"));
assert(header.includes("$siteUrl . '/js/theme-preference.js?v='"));
console.log('PASS: public/account theme, reset, back/forward cache, fallback, and canonical logo URLs.');
