const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync('js/privacy.js', 'utf8');
const id = 'G-WLNCML3NT6';

function start(choice, pathname = '/place.php', hostname = 'llamascout.com') {
    let cookie = choice ? 'llamaScoutPrivacy=' + choice : '';
    const scripts = [], events = [];
    let reloads = 0;
    const fake = { setAttribute(){}, querySelector: () => ({addEventListener(){}}), remove(){} };
    const document = {
        get cookie(){return cookie;}, set cookie(v){cookie=v;},
        referrer:'https://example.org/private?email=secret@example.org',
        title:'Private campsite title',
        body:{appendChild(){}}, head:{appendChild(s){scripts.push(s);}},
        createElement(tag){return tag === 'script' ? {} : {...fake};},
        getElementById(){return null;}
    };
    const window = {
        location:{hostname,pathname,href:'https://' + hostname + pathname + '?slug=private&lat=1&token=abc',
            reload(){reloads++;}},
        dispatchEvent(e){events.push(e);}
    };
    const context = vm.createContext({document,window,URL,CustomEvent:class{constructor(n,v){this.name=n;this.detail=v.detail;}}});
    vm.runInContext(source,context);
    return {window,scripts,events,context,get reloads(){return reloads;},get cookie(){return cookie;}};
}
const undecided = start();
assert.equal(undecided.scripts.length,0);
vm.runInContext('loadLlamaAnalytics()',undecided.context);
assert.equal(undecided.scripts.length,0);
const rejected = start('analytics-rejected');
assert.equal(rejected.scripts.length,0);
vm.runInContext('allowLlamaAnalytics()', rejected.context);
assert.equal(rejected.scripts.length,1);
const allowed = start('analytics-allowed');
assert.equal(allowed.scripts.length,1);
assert.ok(allowed.scripts[0].src.endsWith(id));
assert.equal(allowed.scripts[0].referrerPolicy,'no-referrer');
const calls=Array.from(allowed.window.dataLayer, args => Array.from(args));
const config=calls.find(c=>c[0]==='config');
assert.equal(config[2].send_page_view,false);
assert.equal(config[2].allow_google_signals,false);
assert.equal(config[2].allow_ad_personalization_signals,false);
assert.equal(config[2].page_location,'https://llamascout.com/place.php');
assert.equal(config[2].page_title,'Llama Scout | Place');
assert.equal(config[2].page_referrer,'https://example.org/');
assert.equal(calls.filter(c=>c[0]==='event'&&c[1]==='page_view').length,1);
assert.ok(!JSON.stringify(calls).includes('secret@example.org'));
assert.ok(!JSON.stringify(calls).includes('token=abc'));
assert.ok(!JSON.stringify(calls).includes('Private campsite title'));
assert.equal(start('analytics-allowed','/checkout.php').scripts.length,0);
assert.equal(start('analytics-allowed','/admin/places.php').scripts.length,0);
assert.equal(start('analytics-allowed','/go/6qawpp').scripts.length,0);
assert.equal(start('analytics-allowed','/profile.php').scripts.length,0);
assert.equal(start('analytics-allowed','/map.php','account.llamascout.com').scripts.length,0);
const guide=start('analytics-allowed','/field-guides/some-guide');
assert.equal(guide.scripts.length,1);
assert.ok(JSON.stringify(guide.window.dataLayer).includes('field-guide.php'));
vm.runInContext('rejectLlamaAnalytics()',allowed.context);
assert.equal(allowed.window['ga-disable-'+id],true);
assert.ok(allowed.cookie.includes('analytics-rejected'));
assert.equal(allowed.reloads,1);
console.log('GA4: opt-in only, sanitized page categories, no account/payment tracking, withdrawal verified.');
