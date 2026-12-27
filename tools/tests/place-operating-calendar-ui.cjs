'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const {JSDOM}=require('jsdom');
const script=fs.readFileSync('js/place-report-seasons.js','utf8');
const scopeScript=fs.readFileSync('js/place-season-scope.js','utf8');
for (const name of ['season-map.php','season-content.php']) {
    const source=fs.readFileSync('partials/place/'+name,'utf8');
    for (const match of source.matchAll(/__DIR__\s*\.\s*'\/([^']+\.php)'/g)) {
        assert.ok(fs.existsSync('partials/place/'+match[1]),'Shared Place partial must resolve: '+match[1]);
    }
}
const fragment=(year,selected='')=>`<div data-place-operating-calendar data-calendar-year="${year}"><section id="operating-calendar"><a data-calendar-year-link aria-label="Previous calendar year" href="/place.php?slug=hastings&calendar_year=${year-1}#operating-calendar">Previous</a><strong>${year}</strong><a data-calendar-year-link aria-label="Next calendar year" href="/place.php?slug=hastings&calendar_year=${year+1}#operating-calendar">Next</a><a data-calendar-season-link href="/place.php?slug=hastings&calendar_year=${year}&season=22&season_date=${year}-05-01#operating-calendar">Peak Season</a><a data-calendar-season-link href="/place.php?slug=hastings&calendar_year=${year}#operating-calendar">Normal report</a><span data-selected>${selected}</span></section></div>`;
const seasonal=(year,value)=>`<div data-place-season-map>Map ${value}</div><div data-place-season-content>${fragment(year,value)}<div id="report">Report ${value}</div></div>`;
const dom=new JSDOM(`<main><div id="unchanged">Weather and gallery</div>${seasonal(2026,'normal')}</main>`,{url:'https://llamascout.com/place.php?slug=hastings&site=3',runScripts:'outside-only'});
const w=dom.window,d=w.document;
const original=d.querySelector('#unchanged');
let requests=0,seasonRequests=0,slow;
w.fetch=async url=>{
    if (url.searchParams.get('fragment')==='season') {
        seasonRequests++;
        assert.equal(url.pathname,'/place.php');
        assert.equal(url.searchParams.get('slug'),'hastings');
        assert.equal(url.searchParams.get('site'),'9');
        const year=Number(url.searchParams.get('calendar_year'));
        const value=url.searchParams.get('season')?'peak':'normal';
        if (slow && value==='peak') await slow;
        return {ok:true,json:async()=>({ok:true,slug:'hastings',html:seasonal(year,value)})};
    }
    requests++;
    assert.equal(url.pathname,'/api/place-operating-calendar.php');
    assert.equal(url.searchParams.get('slug'),'hastings');
    assert.equal(url.searchParams.get('site'),'3');
    return {ok:true,json:async()=>({ok:true,html:fragment(Number(url.searchParams.get('calendar_year')))})};
};
w.eval(scopeScript);
w.eval(script);
const click=node=>node.dispatchEvent(new w.MouseEvent('click',{button:0,bubbles:true,cancelable:true}));
const settle=()=>new Promise(resolve=>setTimeout(resolve,10));
(async()=>{
    const firstReport=d.querySelector('#report');
    click(d.querySelector('[aria-label="Next calendar year"]'));
    await settle();
    assert.equal(requests,1);
    assert.equal(d.querySelector('[data-place-operating-calendar]').dataset.calendarYear,'2027');
    assert.strictEqual(d.querySelector('#report'),firstReport,'Year switch leaves report alone');
    assert.equal(new w.URL(w.location.href).searchParams.get('site'),'3');
    assert.equal(new w.URL(w.location.href).searchParams.get('calendar_year'),'2027');
    click(d.querySelector('[aria-label="Previous calendar year"]'));
    await settle();
    assert.equal(requests,1,'Visited year is cached');
    const next=new w.URL(w.location.href); next.searchParams.set('site','9'); w.history.replaceState(null,'',next);
    const originalScope=w.LlamaScoutSeasonScope.current;
    let oldEvents=0;
    originalScope.listen(w,'test-change',()=>oldEvents++);
    click(d.querySelector('[data-calendar-season-link]'));
    await settle();
    assert.equal(seasonRequests,1);
    assert.equal(d.querySelector('#report').textContent,'Report peak');
    assert.equal(d.querySelector('[data-place-season-map]').textContent,'Map peak');
    assert.strictEqual(d.querySelector('#unchanged'),original,'Weather/gallery unchanged');
    assert.equal(new w.URL(w.location.href).searchParams.get('site'),'9');
    assert.equal(new w.URL(w.location.href).searchParams.get('season_date'),'2026-05-01');
    assert.equal(originalScope.signal.aborted,true);
    w.dispatchEvent(new w.Event('test-change'));
    assert.equal(oldEvents,0,'Retired listeners cannot update the new report');
    click(d.querySelectorAll('[data-calendar-season-link]')[1]);
    await settle();
    assert.equal(d.querySelector('#report').textContent,'Report normal');
    assert.equal(new w.URL(w.location.href).searchParams.has('season'),false);
    let release;
    slow=new Promise(r=>release=r);
    click(d.querySelector('[data-calendar-season-link]'));
    click(d.querySelectorAll('[data-calendar-season-link]')[1]);
    await settle();
    release(); await settle();
    assert.equal(d.querySelector('#report').textContent,'Report normal','Stale response cannot replace the current selection');
    assert.equal(d.querySelector('[aria-busy]'),null);
    dom.window.close();
    console.log('PASS: responsive years and seasons, preserved Site and stable sections, stale response protection');
})().catch(e=>{console.error(e);process.exitCode=1;});
