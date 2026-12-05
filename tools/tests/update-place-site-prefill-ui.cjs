'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {JSDOM} = require('jsdom');

const root = path.resolve(__dirname, '../..');
const script = fs.readFileSync(path.join(root, 'js/place-update-report-target.js'), 'utf8');

const targets = [
    {scope:'place',source:'place',id:1,label:'Entire Place'},
    {scope:'site',source:'campsite_record',id:10,label:'Rocky Camp Site'},
    {scope:'site',source:'campsite_record',id:11,label:'Pine Camp Site'},
    {scope:'area',source:'map_feature',id:20,label:'Shower House'},
    {scope:'site',source:'all_sites',id:1,label:'All Sites (Admin / Owner)'},
];
const field = (key, group, type, label = key) => ({
    key, label, layout_section:'site', layout_group:group,
    layout_section_label:'Site', layout_group_label:group,
    scopes:['site'], type, options:type === 'select'
        ? {gravel:'Gravel', dirt:'Dirt', one:'One', two:'Two', three:'Three'} : {},
    prefill_fact:['site_number','parking_surface','overnight_camping_allowed','pets_allowed','dogs_required_to_be_leashed'].includes(key),
    derived:false, location:false, excluded:false
});
const fields = [
    {...field('type','information_location','select','Place type'), scopes:['place'],
        options:{'developed-campground':'Developed Campground','public-parking':'Public Parking'}},
    {...field('amenity_wifi','shared_amenities','tri','Shared WiFi'), scopes:['place','area'],
        applicable_if:[{field:'type',operator:'in',value:['developed-campground']}]},
    {...field('site_wifi_rating','connectivity_services','select','Site WiFi'),
        applicable_if:[{field:'type',operator:'in',value:['developed-campground']},
            {field:'amenity_wifi',operator:'equals',value:'1'}]},
    {...field('dogs_required_to_be_leashed','place_rules','tri','Leash required'), approved_group:'rules_public',
        applicable_if:[{field:'pets_allowed',operator:'equals',value:'1'}]},
    field('site_number','selection_type','text','Site number'),
    field('max_people','selection_type','text','Max People'),
    field('reservation_required','reservations_pricing','tri','Reservation required'),
    field('parking_surface','parking_maneuvering','select','Parking surface'),
    {...field('overnight_camping_allowed','place_rules','select','Overnight stay permitted?'),
        approved_group:'rules_public', layout_section:'place', layout_section_label:'Place', scopes:['place','site'],
        options:{'1':'Yes','0':'No'}},
    {...field('pets_allowed','place_rules','tri','Pets Allowed'),
        approved_group:'rules_public', layout_section:'place', layout_section_label:'Place', scopes:['place','site']},
    field('daytime_noise','sensory_environment','select','Daytime noise'),
    field('connectivity_verizon','connectivity_services','select','Verizon signal'),
    field('experience_summary','experience_recommendations','textarea','Experience'),
    field('scout_note_1','site_photos','textarea','Scout note'),
];

const escape = text => JSON.stringify(text).replace(/</g, '\\u003c');
const editable = fields.map(f => {
    const input = f.type === 'select'
        ? '<select name="' + f.key + '"><option value=""></option>'
            + Object.entries(f.options).map(([k,v]) => '<option value="' + k + '">' + v + '</option>').join('')
            + '</select>'
        : f.type === 'tri'
            ? '<label><input type="radio" name="' + f.key + '" value="1">Yes</label>'
                + '<label><input type="radio" name="' + f.key + '" value="0">No</label>'
                + '<label><input type="radio" name="' + f.key + '" value="__LLAMA_UNKNOWN__">?</label>'
        : f.type === 'textarea'
            ? '<textarea name="' + f.key + '"></textarea>'
            : '<input name="' + f.key + '" type="text">';
    return '<div class="contribution-field" data-report-field="' + f.key + '">' + input + '</div>';
}).join('');

const html = [
    '<!doctype html><html><body>',
    '<div data-contribution-tabs>',
    '<nav data-contribution-picker>',
    '<button data-contribution-mode="place" type="button">Place</button>',
    '<button data-contribution-mode="site" type="button">Site</button>',
    '<a data-update-resource-navigation href="https://account.llamascout.com/update-place.php?slug=test&amp;mode=resource">Resource</a>',
    '</nav>',
    '<form class="place-update-form">',
    '<section class="place-update-report-target">',
    '<label data-contribution-target-label></label>',
    '<select data-report-target-search>',
    ...targets.map(t => '<option value="' + t.scope + ':' + t.source + ':' + t.id
        + '">' + t.label + '</option>'),
    '</select>',
    '</section>',
    '<input data-report-target-scope name="report_target_scope" value="place">',
    '<input data-report-target-source name="report_target_source" value="place">',
    '<input data-report-target-id name="report_target_id" value="1">',
    '<p data-report-target-status></p>',
    '<input data-confirm-all-sites name="confirm_all_sites">',
    '<div class="add-place-submit-bar"><span data-scoped-field-notice hidden></span>',
    '<button type="submit"><span data-update-submit-label>Submit Update</span></button></div>',
    '<section data-update-evidence-section><input name="photo_dummy"></section>',
    '<div data-place-update-place-fields>' + editable + '</div>',
    '<details data-place-update-scoped-fields hidden>',
    '<summary data-contribution-scoped-title></summary>',
    '<div class="contribution-section-body">',
    '<details data-place-update-site-identity hidden>',
    '<input data-site-identity-name><select data-site-identity-type>',
    '<option value=""></option><option value="tent_site">Tent</option><option value="rv_site">RV</option>',
    '</select><input data-site-identity-coordinates>',
    '<input type="hidden" name="site_identity_json" data-site-identity-json value="">',
    '</details>',
    '<div data-scoped-report-questions></div>',
    '<input data-scoped-answers-json name="scoped_answers_json" value="">',
    '</div></details>',
    '</form>',
    '<script id="place-update-report-target-data" type="application/json">' + escape(targets) + '</script>',
    '<script id="place-update-scoped-fields-data" type="application/json">' + escape(fields) + '</script>',
    '<script id="place-update-report-initial-data" type="application/json">',
    escape({scope:'place',source:'place',id:1,answers:{}}),
    '</script>',
    '</div></body></html>',
].join('');

(async () => {
    const dom = new JSDOM(html, {
        url:'https://account.llamascout.com/update-place.php?slug=test',
        runScripts:'outside-only'
    });
    const w = dom.window;
    const d = w.document;
    const seen = [];
    w.fetch = async url => {
        const params = new URL(url).searchParams;
        const id = Number(params.get('target_id'));
        seen.push(id);
        if (params.get('source')==='all_sites') return {ok:true,json:async()=>({
            direct:{type:'developed-campground',amenity_wifi:'1',pets_allowed:'1'},
            inherited:{},site_identity:{},site_count:2,site_targets:['campsite_record:10','campsite_record:11']
        })};
        return {
            ok: true,
            json: async () => id === 10 ? {
                direct:{
                    site_number:'14', parking_surface:'gravel',
                    daytime_noise:'two', connectivity_verizon:'three',
                    experience_summary:'Old review', scout_note_1:'Old tip'
                },
                inherited:{
                    type:{value:'developed-campground',from:'Place'},
                    amenity_wifi:{value:'1',from:'Place'},
                    overnight_camping_allowed:{value:'1',from:'Place'},
                    pets_allowed:{value:'1',from:'Place'}
                },
                site_identity:{
                    name:'Rocky Camp', label:'Rocky Camp Site', type:'tent_site',
                    coordinates:'37.2522200, -107.2192000',
                    editable_coordinates:true, editable_type:true
                }
            } : {
                direct:{
                    site_number:'15', parking_surface:'dirt',
                    daytime_noise:'one', connectivity_verizon:'two'
                },
                inherited:{
                    type:{value:'developed-campground',from:'Place'},
                    amenity_wifi:{value:'0',from:'Resource'},
                    overnight_camping_allowed:{value:'0',from:'Place'},
                    pets_allowed:{value:'0',from:'Place'}
                },
                site_identity:{
                    name:'Pine Camp', label:'Pine Camp Site', type:'rv_site',
                    coordinates:'37.3000000, -107.3000000',
                    editable_coordinates:true, editable_type:true
                }
            }
        };
    };
    let navigationWarnings=0;
    w.confirm=()=>{navigationWarnings++;return false;};
    w.eval(script);
    const resourceLink=d.querySelector('[data-update-resource-navigation]');
    assert.ok(resourceLink.href.endsWith('&mode=resource'),'Real Resource tab is a separate navigation link.');
    assert.equal(resourceLink.hasAttribute('disabled'),false,'Resource navigation must not depend on legacy Area availability.');
    const flush = async () => { await Promise.resolve(); await new Promise(resolve=>setTimeout(resolve, 20)); };
    const get = key => d.querySelector('[data-scoped-question="' + key + '"]');
    const value = key => get(key)?.querySelector('input, select, textarea')?.value;
    const selected = d.querySelector('[data-report-target-search]');
    const form = d.querySelector('.place-update-form');
    const report = d.querySelector('[data-scoped-answers-json]');
    const identity = d.querySelector('[data-site-identity-json]');
    const name = d.querySelector('[data-site-identity-name]');
    const coordinates = d.querySelector('[data-site-identity-coordinates]');

    d.querySelector('[data-contribution-mode="site"]').dispatchEvent(
        new w.Event('click',{bubbles:true}));
    // The actual report tab shell emits this event.
    d.querySelector('[data-contribution-tabs]').dispatchEvent(
        new w.CustomEvent('llama:contribution-mode', {detail:{mode:'site'}}));
    await flush();
    assert.deepEqual(seen,[10]);
    assert.equal(form.dataset.scoutTargetScope,'site','Guided update accent follows exact Site scope');
    assert.equal(value('site_number'),'14', 'Site number carries forward.');
    assert.equal(value('parking_surface'),'gravel','Site surface carries forward.');
    assert.equal(value('overnight_camping_allowed'),'1',
        'Inherited Place policy is displayed.');
    assert.ok(get('overnight_camping_allowed').closest('details[data-scoped-subsection]'),
        'Questions are inside independent collapsible sections.');
    assert.equal(d.querySelector('[data-scoped-main-section="site"]'),null,
        'Site details must not contain a redundant nested Site section.');
    const identityPanel=d.querySelector('[data-place-update-site-identity]');
    const questionPanel=d.querySelector('[data-scoped-report-questions]');
    assert.equal(identityPanel.parentElement,questionPanel.parentElement,'Identity is nested in Site details.');
    assert.equal(identityPanel.nextElementSibling,questionPanel,'Identity precedes all Site questions.');
    const groupOrder=[...questionPanel.children].map(el=>el.dataset.scopedSubsection);
    assert.ok(groupOrder.indexOf('selection_type')>=0 && groupOrder.indexOf('rules_public')===groupOrder.indexOf('selection_type')+1
        && groupOrder.indexOf('rules_public')<groupOrder.indexOf('reservations_pricing'),
        'Site & Capacity precedes Rules & Restrictions, then Fees & Reservations.');
    const reviewCount=d.querySelector('[data-scoped-field-notice]');
    assert.equal(reviewCount.nextElementSibling.type,'submit','Answer count belongs directly above Submit Update.');
    assert.equal(reviewCount.textContent,'0 answers ready for review.');
    assert.equal(selected.querySelector('option[value="place:place:1"]').disabled,true,
        'Safari cannot select Entire Place from the Site picker.');
    selected.value='place:place:1';
    selected.dispatchEvent(new w.Event('change',{bubbles:true}));
    assert.equal(selected.value,'site:campsite_record:10','Reject even a forced Place selection inside Site mode.');
    const selectedPet = () => get('pets_allowed').querySelector('input[type="radio"]:checked')?.value;
    assert.equal(selectedPet(),'1','Inherited Pets Allowed displays Yes.');
    assert.equal(get('site_wifi_rating').hidden,false,'Inherited WiFi Yes reveals Site WiFi');
    assert.equal(get('dogs_required_to_be_leashed').hidden,false,'Inherited Pets Yes reveals leash question');
    assert.equal(value('daytime_noise'),'','Daytime ratings must start fresh.');
    assert.equal(value('connectivity_verizon'),'','Connectivity must start fresh.');
    assert.equal(value('experience_summary'),'','Personal experience must start fresh.');
    assert.equal(value('scout_note_1'),'','Visit notes must start fresh.');
    assert.equal(name.value,'Rocky Camp');
    assert.equal(coordinates.value,'37.2522200, -107.2192000');
    assert.deepEqual(JSON.parse(report.value),[],
        'Prefilled physical Site facts must not be submitted until edited.');
    assert.equal(identity.value,'', 'Displayed identity must not submit without edits.');
    const noise = get('daytime_noise').querySelector('select');
    noise.value='two';
    noise.dispatchEvent(new w.Event('change',{bubbles:true}));
    assert.deepEqual(JSON.parse(report.value),[{key:'daytime_noise',value:'two'}], 'A fresh observation can confirm a previous rating.');
    assert.equal(reviewCount.textContent,'1 answer ready for review.');
    noise.value='';
    noise.dispatchEvent(new w.Event('change',{bubbles:true}));
    assert.equal(d.querySelector('[data-scoped-existing]'),null,
        'Do not show redundant Previous report or Current Answer notes anywhere.');

    // A changed policy is submitted, but restoring its recorded value
    // removes it from the proposal; inherited facts do not count as answers.
    const overnight = get('overnight_camping_allowed').querySelector('select');
    overnight.value = '0';
    overnight.dispatchEvent(new w.Event('change',{bubbles:true}));
    assert.deepEqual(JSON.parse(report.value),[
        {key:'overnight_camping_allowed',value:'0'}
    ]);
    overnight.value = '1';
    overnight.dispatchEvent(new w.Event('change',{bubbles:true}));
    assert.deepEqual(JSON.parse(report.value),[],
        'Restoring an inherited fact must not create a Site override.');
    overnight.value = '';
    overnight.dispatchEvent(new w.Event('change',{bubbles:true}));
    const petNo = [...get('pets_allowed').querySelectorAll('input[type="radio"]')]
        .find(input=>input.value==='0');
    petNo.checked = true;
    petNo.dispatchEvent(new w.Event('change',{bubbles:true}));
    assert.deepEqual(JSON.parse(report.value),[{key:'pets_allowed',value:'0'}],
        'Changing Yes to No must submit one clear policy correction.');
    assert.equal(get('dogs_required_to_be_leashed').hidden,true,'Draft parent No hides leash question');
    const petYes = [...get('pets_allowed').querySelectorAll('input[type="radio"]')]
        .find(input=>input.value==='1');
    petYes.checked = true;
    petYes.dispatchEvent(new w.Event('change',{bubbles:true}));
    assert.deepEqual(JSON.parse(report.value),[],
        'Restoring an inherited fact is not a new observation.');
    assert.equal(get('dogs_required_to_be_leashed').hidden,false,'Restored parent Yes reveals leash question');
    const leash = get('dogs_required_to_be_leashed').querySelector('input[value="1"]');
    leash.checked = true;
    leash.dispatchEvent(new w.Event('change',{bubbles:true}));
    petNo.checked = true;
    petNo.dispatchEvent(new w.Event('change',{bubbles:true}));
    assert.deepEqual(JSON.parse(report.value),[{key:'pets_allowed',value:'0'}], 'Hidden child draft must not submit');
    petYes.checked = true;
    petYes.dispatchEvent(new w.Event('change',{bubbles:true}));
    assert.deepEqual(JSON.parse(report.value),[{key:'dogs_required_to_be_leashed',value:'1'}], 'Restored parent reveals retained child draft');
    get('dogs_required_to_be_leashed').querySelector('input[value="1"]').checked = false;
    leash.dispatchEvent(new w.Event('change',{bubbles:true}));
    petYes.checked = false;
    petYes.dispatchEvent(new w.Event('change',{bubbles:true}));

    const number = get('site_number').querySelector('input');
    number.value = '14B';
    number.dispatchEvent(new w.Event('input',{bubbles:true}));
    name.value = 'Rocky Camp East';
    name.dispatchEvent(new w.Event('input',{bubbles:true}));
    assert.deepEqual(JSON.parse(report.value),[{key:'site_number',value:'14B'}]);
    assert.deepEqual(JSON.parse(identity.value),{name:'Rocky Camp East'});
    assert.equal(reviewCount.textContent,'2 answers ready for review.','The single count includes Site identity corrections.');
    const switchResource = new w.MouseEvent('click',{bubbles:true,cancelable:true});
    resourceLink.dispatchEvent(switchResource);
    assert.equal(navigationWarnings,1,'Switching with a Site draft must warn before navigation.');
    assert.ok(switchResource.defaultPrevented,'Cancel keeps the exact Site draft in place.');
    assert.deepEqual(JSON.parse(report.value),[{key:'site_number',value:'14B'}]);

    selected.value='site:campsite_record:11';
    selected.dispatchEvent(new w.Event('change',{bubbles:true}));
    await flush();
    assert.equal(value('site_number'),'15','Different Site loads its own facts.');
    assert.equal(value('parking_surface'),'dirt');
    assert.equal(name.value,'Pine Camp', 'Different Site must load its own identity.');
    assert.equal(value('daytime_noise'),'');
    assert.equal(value('overnight_camping_allowed'),'0');
    assert.equal(selectedPet(),'0');
    assert.equal(get('site_wifi_rating').hidden,true,'Other target inherited No hides Site WiFi');
    assert.equal(get('dogs_required_to_be_leashed').hidden,true,'Other target Pets No hides leash');
    assert.deepEqual(JSON.parse(report.value),[], 'One Site draft must not leak to another.');
    assert.equal(identity.value,'');

    selected.value='site:campsite_record:10';
    selected.dispatchEvent(new w.Event('change',{bubbles:true}));
    await flush();
    assert.equal(value('site_number'),'14B','Returning must restore first Site draft.');
    assert.equal(value('overnight_camping_allowed'),'1');
    assert.equal(selectedPet(),'1');
    assert.equal(name.value,'Rocky Camp East','Identity correction draft must survive Site switch.');
    assert.deepEqual(JSON.parse(identity.value),{name:'Rocky Camp East'});

    selected.value='site:all_sites:1';
    selected.dispatchEvent(new w.Event('change',{bubbles:true}));
    await flush();
    assert.equal(d.querySelector('[data-report-target-scope]').value,'site');
    assert.equal(d.querySelector('[data-report-target-source]').value,'all_sites');
    assert.equal(form.dataset.scoutTargetScope,'site','Bulk Site edits retain Site accent');
    assert.equal(d.querySelector('[data-place-update-place-fields]').hidden,true);
    assert.equal(d.querySelector('[data-place-update-site-identity]').hidden,true);
    assert.equal(d.querySelector('[data-update-evidence-section]').hidden,true);
    assert.equal(get('site_number'),null,'Bulk editing must not expose individual Site identity.');
    assert.equal(value('parking_surface'),'','Mixed Site surfaces must remain blank.');
    assert.equal(get('site_wifi_rating').hidden,false);
    assert.equal(d.querySelector('[data-update-submit-label]').textContent,'Save All Sites');
    assert.equal(reviewCount.textContent,'0 answers to save to 2 Sites.');
    assert.equal(d.querySelector('[name="all_sites_count"]').value,'2');
    const bulkSurface=get('parking_surface').querySelector('select');
    bulkSurface.value='gravel';
    bulkSurface.dispatchEvent(new w.Event('change',{bubbles:true}));
    assert.deepEqual(JSON.parse(report.value),[{key:'parking_surface',value:'gravel'}]);
    assert.equal(reviewCount.textContent,'1 answer to save to 2 Sites.');
    const cancelBulk=new w.Event('submit',{cancelable:true,bubbles:true});
    form.dispatchEvent(cancelBulk);
    assert.equal(cancelBulk.defaultPrevented,true,'Admin must explicitly confirm the direct bulk save.');
    w.confirm=()=>true;
    const acceptBulk=new w.Event('submit',{cancelable:true,bubbles:true});
    form.dispatchEvent(acceptBulk);
    assert.equal(acceptBulk.defaultPrevented,false);
    assert.equal(d.querySelector('[name="confirm_all_sites"]').value,'1');
    selected.value='site:campsite_record:10';
    selected.dispatchEvent(new w.Event('change',{bubbles:true}));
    await flush();
    assert.equal(value('site_number'),'14B','Bulk editing must not contaminate individual Site drafts.');
    assert.equal(d.querySelector('[name="confirm_all_sites"]').value,'');
    dom.window.close();
    console.log('PASS: Site factual prefill, fresh observations, collapsible groups, GPS editable, Site drafts isolated.');
})().catch(err => {console.error(err);process.exitCode=1;});
