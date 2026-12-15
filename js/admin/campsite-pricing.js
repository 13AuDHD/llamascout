(() => {
    'use strict';

    const root = document.getElementById('cpr');
    if (!root) return;

    const $ = id => document.getElementById('cpr-' + id);
    const endpoint = root.dataset.cprEndpoint || '/campsite-pricing.php';
    const state = {
        place: null,
        profile: null,
        profileSaving: false,
        reportFacts: null,
        reservationRules: null,
        feePolicies: null,
        occupancyPricing: null,
        ruleSaving: false,
        reportDraft: {},
        reportPlaceId: null,
        reportSaving: false,
        sites: [],
        seasons: [],
        allSeasons: [],
        seasonVersion: null,
        calendarReady: false,
        rateGroups: [],
        groupVersion: null,
        pricingHolidays: [],
        groupPreviewSeq: 0,
        matchingCount: 0,
        matchingUnknown: 0,
        matchingFilters: {capacity: '', layout: '', utility: '', equipment: ''},
        selectedChoice: '',
        bulk: null,
        bulkIds: new Set(),
        bulkRequest: 0,
        placeClosure: null,
        site: null,
        seasonId: null,
        drafts: new Map(),
        baselines: new Map(),
        sitePayload: null,
        saving: false,
        searchTimer: null,
        searchRequest: 0,
        placeRequest: 0,
        siteRequest: 0,
    };
    const status = (text, error = false) => {
        const node = $('save-status');
        node.textContent = text;
        node.dataset.error = error ? '1' : '0';
    };
    const api = async params => {
        const url = new URL(endpoint, window.location.origin);
        for (const [key, value] of Object.entries(params)) url.searchParams.set(key, String(value));
        const response = await fetch(url, {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {Accept: 'application/json'}
        });
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error(data.error || 'Request failed');
        return data;
    };
    const titleCase = value => String(value || '')
        .replaceAll('_', ' ').replaceAll('-', ' ')
        .replace(/\b\w/g, match => match.toUpperCase());
    const money = value => {
        if (value === '' || value == null || !Number.isFinite(Number(value))) return 'Not set';
        return '$' + Number(value).toFixed(2);
    };
    const cleanAmount = raw => {
        if (raw === '') return '';
        const amount = Number(raw);
        return Number.isFinite(amount) && amount >= 0 ? amount.toFixed(2) : '';
    };
    const dateLabel = value => {
        const text = String(value || '');
        const full = /^(\d{4})-(\d{2})-(\d{2})$/.exec(text);
        if (full) {
            const date = new Date(Number(full[1]), Number(full[2]) - 1, Number(full[3]));
            return date.toLocaleDateString(undefined, {month: 'short', day: 'numeric', year: 'numeric'});
        }
        const recurring = /^(\d{2})-(\d{2})$/.exec(text);
        if (recurring) {
            const date = new Date(2000, Number(recurring[1]) - 1, Number(recurring[2]));
            return date.toLocaleDateString(undefined, {month: 'short', day: 'numeric'});
        }
        return 'Dates not set';
    };
    const formatRange = s => {
        const repeat = s.recurring !== false && s.recurring !== 0;
        const start = repeat ? s.start : s.starts_on;
        const end = repeat ? s.end : s.ends_on;
        if (!start || !end) return 'Dates not set';
        return dateLabel(start) + ' – ' + dateLabel(end) + (repeat ? ' · annually' : '');
    };
    const selected = () => state.drafts.get(String(state.seasonId)) || null;
    const rateUnit = () => state.sitePayload?.rate_unit === 'day' ? 'day' : 'night';
    const detailed = () => (state.profile?.profile?.mode || 'detailed') === 'detailed';
    const profileUnits = ['night','week','month'];
    const reportStatus = (message, error = false) => {
        $('report-status').textContent = message;
        $('report-status').dataset.error = error ? '1' : '0';
    };
    const reportChanges = () => Object.fromEntries(Object.entries(state.reportDraft).filter(
        ([key, value]) => JSON.stringify(value) !== JSON.stringify(state.reportFacts?.answers?.[key])
    ));
    const reportDirty = () => Object.keys(reportChanges()).length > 0;
    const cloneAnswers = answers => JSON.parse(JSON.stringify(answers || {}));
    const syncReportFacts = () => {
        $('report-facts').hidden = !state.place || !state.reportFacts;
        $('report-fields').disabled = !state.reportFacts || state.reportSaving || state.saving || state.profileSaving;
        $('report-save').disabled = !reportDirty() || state.reportSaving || state.saving || state.profileSaving;
        $('report-cancel').disabled = !reportDirty() || state.reportSaving;
    };
    const clearReportFacts = () => {
        state.reportFacts = null;
        state.reportDraft = {};
        state.reportPlaceId = null;
        reportStatus('');
        syncReportFacts();
    };
    const renderReportFacts = () => {
        $('report-reservations').replaceChildren();
        if (!state.reportFacts) { syncReportFacts(); return; }
        const element = (tag, text, className) => {
            const node = document.createElement(tag);
            if (text != null) node.textContent = text;
            if (className) node.className = className;
            return node;
        };
        for (const [key, field] of Object.entries(state.reportFacts.fields || {})) {
            const card = element('div', null, 'cpr-report-question');
            const label = element('strong', field.label);
            const labelId = 'cpr-report-label-' + key;
            label.id = labelId;
            card.append(label);
            if (!field.applicable) card.append(element('small', 'Currently not applicable. The Scout Report rules also apply when saving here.'));
            const answer = state.reportDraft[key] || {state:'unanswered', value:null};
            const stateSelect = element('select');
            stateSelect.setAttribute('aria-label', field.label + ' answer state');
            for (const [value, name] of [['unanswered','Not answered'], ['answered','Answered'], ['unknown','Unknown']]) {
                if (value === 'unknown' && !field.allow_unknown) continue;
                const option = element('option', name);
                option.value = value;
                stateSelect.append(option);
            }
            stateSelect.value = answer.state;
            card.append(stateSelect);
            const update = value => {
                state.reportDraft[key] = value;
                stateSelect.value = value.state;
                reportStatus('Unsaved Scout Report changes.');
                syncReportFacts();
            };
            let syncValue;
            if (field.type === 'multiselect' || ['tri','checkbox','select','permission','rating'].includes(field.type)) {
                const multi = field.type === 'multiselect';
                const options = ['tri','checkbox'].includes(field.type) ? {'1':'Yes','0':'No'} : (field.options || {});
                const pills = element('div', null, 'cpr-segments');
                pills.setAttribute('role','group');
                pills.setAttribute('aria-labelledby',labelId);
                for (const [value, name] of Object.entries(options)) {
                    const button = element('button', String(name));
                    button.type = 'button';
                    button.dataset.reportOption = value;
                    button.addEventListener('click', () => {
                        const existing = state.reportDraft[key];
                        if (multi) {
                            const values = existing?.state === 'answered' && Array.isArray(existing.value) ? [...existing.value] : [];
                            const index = values.indexOf(value);
                            if (index < 0) values.push(value); else values.splice(index, 1);
                            update({state:'answered',value:values});
                        } else {
                            update({state:'answered',value:['tri','checkbox'].includes(field.type) ? value === '1' : value});
                        }
                        syncValue();
                    });
                    pills.append(button);
                }
                syncValue = () => {
                    const value = state.reportDraft[key];
                    for (const button of pills.querySelectorAll('button')) {
                        const token = button.dataset.reportOption;
                        const current = typeof value?.value === 'boolean' ? (value.value ? '1':'0') : String(value?.value ?? '');
                        const on = value?.state === 'answered' && (multi ? Array.isArray(value.value) && value.value.includes(token) : current === token);
                        button.classList.toggle('is-selected', on);
                        button.setAttribute('aria-pressed', String(on));
                    }
                };
                card.append(pills);
                if (multi) card.append(element('small','An answered empty selection means no discounts selected; use Not answered or Unknown when appropriate.'));
            } else {
                const input = element(field.type === 'textarea' ? 'textarea' : 'input');
                if (input.tagName === 'INPUT') input.type = ['number','url','date','time','email'].includes(field.type) ? field.type : 'text';
                if (field.min != null) input.min = field.min;
                if (field.max != null) input.max = field.max;
                if (field.step != null) input.step = field.step;
                if (field.maxlength != null) input.maxLength = Number(field.maxlength);
                input.setAttribute('aria-labelledby', labelId);
                input.addEventListener('input', () => update(input.value === '' ? {state:'unanswered',value:null} :
                    {state:'answered',value:field.type === 'number' ? Number(input.value) : input.value}));
                syncValue = () => { input.value = state.reportDraft[key]?.state === 'answered' ? state.reportDraft[key].value ?? '' : ''; };
                card.append(input);
            }
            stateSelect.addEventListener('change', () => {
                const prior = state.reportDraft[key];
                const next = stateSelect.value;
                update({state:next,value:next === 'answered' ? (prior?.state === 'answered' ? prior.value : field.type === 'multiselect' ? [] : null) : null});
                syncValue();
            });
            syncValue();
            $('report-reservations').append(card);
        }
        syncReportFacts();
    };
    const acceptReportFacts = (snapshot, placeId) => {
        // Internal same-Place reloads must not erase an unrelated draft or its
        // original stale-write token. A different Place gets a fresh snapshot.
        if (String(state.reportPlaceId) === String(placeId) && reportDirty()) {
            syncReportFacts();
            return;
        }
        state.reportPlaceId = placeId;
        state.reportFacts = snapshot || null;
        state.reportDraft = cloneAnswers(snapshot?.answers);
        reportStatus('');
        renderReportFacts();
    };
    $('report-cancel').addEventListener('click', () => {
        state.reportDraft = cloneAnswers(state.reportFacts?.answers);
        reportStatus('');
        renderReportFacts();
    });
    const profileStatus = (message, error = false) => {
        $('profile-status').textContent = message;
        $('profile-status').dataset.error = error ? '1' : '0';
    };
    const readProfile = () => ({
        mode: $('profile-mode').value,
        fee_status: $('profile-fee').value || null,
        ranges: Object.fromEntries(profileUnits.map(unit => [unit, Object.fromEntries(
            ['min','max'].map(bound => {
                const value = $('profile-' + unit + '-' + bound).value;
                return [bound, value === '' ? null : Number(value)];
            })
        )])),
        notes: $('profile-notes').value.trim(),
        source_url: $('profile-url').value.trim(),
        verified_on: $('profile-verified').value,
    });
    const profileDirty = () => Boolean(state.profile?.editable &&
        JSON.stringify(readProfile()) !== JSON.stringify(state.profile.profile));
    const syncProfile = () => {
        $('profile').hidden = !state.place || !state.profile;
        $('profile-fields').disabled = !state.profile?.editable || state.profileSaving || state.reportSaving || state.saving;
        $('profile-ranges').hidden = $('profile-mode').value !== 'estimated';
        $('profile-save').disabled = !profileDirty() || state.profileSaving || state.reportSaving || state.saving;
        $('profile-cancel').disabled = !profileDirty() || state.profileSaving || state.saving;
        $('exact-rates').hidden = !detailed();
        $('rate-help').textContent = detailed() ? 'Set separate prices per ' + rateUnit() + ' for weekdays, weekends and holidays in this season.'
            : 'Exact rates are retained but inactive. Use these Site filters to edit seasonal availability.';
    };
    const renderProfile = () => {
        const p = state.profile?.profile;
        $('profile-mode').value = p?.mode || 'detailed';
        $('profile-fee').value = p?.fee_status || '';
        for (const unit of profileUnits) for (const bound of ['min','max']) {
            $('profile-' + unit + '-' + bound).value = p?.ranges?.[unit]?.[bound] ?? '';
        }
        $('profile-notes').value = p?.notes || '';
        $('profile-url').value = p?.source_url || '';
        $('profile-verified').value = p?.verified_on || '';
        profileStatus(state.profile && !state.profile.editable ? 'Existing pricing needs review before editing.' : '', Boolean(state.profile && !state.profile.editable));
        syncProfile();
    };
    $('profile-fields').addEventListener('input', () => { syncProfile(); syncSaveButton(); });
    $('profile-fields').addEventListener('change', () => { syncProfile(); syncSaveButton(); });
    $('profile-cancel').addEventListener('click', () => { renderProfile(); syncSaveButton(); });
    window.addEventListener('beforeunload', event => {
        if ((profileDirty() && !state.profileSaving) || (reportDirty() && !state.reportSaving) || (bulkDirty() && !state.saving)) { event.preventDefault(); event.returnValue = ''; }
    });
    const isMatching = () => $('site').value === 'matching';
    const isMultiple = () => $('site').value === 'multiple';
    const bulkLabels = {reservation_required:'Reservation required',reservation_optional:'Reservation optional',reservable:'Reservable (requirement not reported)',fcfs:'First-come, first-served',available:'Available (not reservable)',unavailable:'Seasonally unavailable',unknown:'Not reported'};
    const bulkRateKeys = ['weekday','weekend','holiday','vehicle'];
    const bulkRatePatch = () => Object.fromEntries(bulkRateKeys
        .map(key => [key,$('bulk-rate-' + key).value])
        .filter(([,value]) => value !== ''));
    const singleSiteSelected = () => /^\d+$/.test($('site').value);
    const dayEligible = id => (state.bulk?.day_ids || []).some(value=>String(value)===String(id));
    const rateTargetIds = () => isMultiple() ? [...state.bulkIds] : (singleSiteSelected() && (bulkEligible($('site').value) || dayEligible($('site').value)) ? [$('site').value] : []);
    const bulkDirty = (schedule = $('bulk-season').value) => Boolean(rateTargetIds(schedule).length &&
        ($('bulk-method').value || Object.keys(bulkRatePatch()).length));
    const clearBulkRates = () => { for (const key of bulkRateKeys) $('bulk-rate-' + key).value = ''; };
    const bulkMessage = (message, error = false) => {
        $('bulk-status').textContent = message;
        $('bulk-status').dataset.error = error ? '1' : '0';
    };
    const bulkEligible = id => Object.prototype.hasOwnProperty.call(state.bulk?.statuses || {}, String(id));
    let pickerSort = 'site', pickerDirection = 1, listingBusy = false;
    let pickerLoop = '', pickerPlaceId = '';
    const loopValue = site => String(site.loop || '').trim().toLowerCase();
    const pickerMatchesLoop = site => !pickerLoop || loopValue(site) === pickerLoop;
    const pickerSites = () => state.sites.filter(pickerMatchesLoop);
    const pickerEligibleIds = () => pickerSites().filter(site => bulkEligible(site.id)).map(site => String(site.id));
    const renderLoopFilter = () => {
        const select = $('loop-filter');
        const loops = new Map();
        for (const site of state.sites) {
            const key = loopValue(site);
            if (key && !loops.has(key)) loops.set(key,String(site.loop).trim());
        }
        select.replaceChildren(new Option('All loops',''));
        for (const [key,label] of [...loops].sort((a,b)=>a[1].localeCompare(b[1],undefined,{numeric:true,sensitivity:'base'}))) {
            select.append(new Option(label,key));
        }
        if (!loops.has(pickerLoop)) pickerLoop = '';
        select.value = pickerLoop;
        $('loop-filter-wrap').hidden = !loops.size;
    };
    const pickerBusy = () => state.saving || state.profileSaving || state.reportSaving || state.ruleSaving || listingBusy;
    const syncBulk = () => {
        const single = singleSiteSelected() && Boolean(state.site);
        const day = single && state.site.rate_unit === 'day';
        const visible = Boolean(state.place && (isMultiple() || single));
        $('site-picker').hidden = !state.place;
        $('bulk-panel').hidden = !visible;
        $('season-editor').hidden = !isMatching();
        $('save').hidden = !isMatching();
        $('cancel').hidden = !isMatching();
        $('bulk-rate-title').textContent = single ? 'Rates for ' + state.site.label : 'Rates for selected Sites';
        $('bulk-rate-description').textContent = day ? 'Blank fields keep existing prices. Enter 0 for free day use.' : 'Blank fields keep each Site’s existing price. Enter 0 for free camping (or no extra vehicle fee).';
        for (const key of ['weekday','weekend','holiday']) $('bulk-rate-'+key+'-unit').textContent=day?'day':'night';
        $('bulk-rate-vehicle').closest('label').hidden=day;
        const busy = pickerBusy();
        $('picker-fields').disabled = !state.place || busy;
        $('bulk-season').disabled = busy;
        $('bulk-fields').disabled = !visible || busy;
        $('bulk-method').disabled = busy || $('bulk-season').value === '0';
        $('bulk-method').closest('label').hidden = $('bulk-season').value === '0';
        const count = isMultiple() ? state.bulkIds.size : (state.site ? 1 : 0);
        $('bulk-count').textContent = count + (count === 1 ? ' Site selected' : ' Sites selected')
            + (isMultiple() ? ' (500 max per batch)' : '');
        $('bulk-multiple').setAttribute('aria-pressed', String(isMultiple()));
        const eligibleCount = pickerEligibleIds().length;
        $('bulk-all').disabled = busy || !eligibleCount || eligibleCount > 500;
        $('bulk-all').textContent = pickerLoop ? 'Select loop' : 'Select all';
        $('bulk-multiple').disabled = busy || !state.sites.length;
        $('bulk-none').disabled = busy || (!count && !isMatching());
        for (const button of $('bulk-sites').querySelectorAll('button[data-site-id]')) {
            const id = button.dataset.siteId;
            button.setAttribute('aria-pressed', String(isMultiple() ? state.bulkIds.has(id) : $('site').value === id));
            button.disabled = busy || !state.sites.find(site => String(site.id) === id)?.listed
                || (isMultiple() && !bulkEligible(id));
        }
        for (const toggle of $('bulk-sites').querySelectorAll('[data-listing-id]')) toggle.disabled = busy;
        const editable = Boolean(state.bulk?.rates_editable && detailed());
        $('bulk-rates').hidden = !editable;
        $('bulk-rate-help').hidden = editable || !state.bulk;
        for (const key of bulkRateKeys) {
            const field=$('bulk-rate-' + key);
            field.disabled = !editable || busy || (day && key==='vehicle');
            const current = single && key!=='vehicle' ? state.site.picker_rates?.[$('bulk-season').value]?.[key] : null;
            field.placeholder = current == null || current === '' ? 'Leave unchanged' : 'Current: ' + money(Number(current));
        }
        $('bulk-save').textContent = single ? 'Save Site rates' : 'Save selected Sites';
        $('bulk-save').disabled = busy || !state.bulk?.version || !rateTargetIds().length
            || (!( $('bulk-season').value !== '0' && $('bulk-method').value) && !(editable && Object.keys(bulkRatePatch()).length));
        renderOccupancyPricing();
    };
    const siteTypeLabel = type => ({
        tent_site:'Tent',rv_site:'RV',mixed_site:'Tent / RV',equestrian_site:'Equestrian',
        group_site:'Group',vehicle_site:'Vehicle',picnic_site:'Picnic',other:'Other'
    })[type] || (type && type !== 'unknown' ? titleCase(type) : 'Not reported');
    const siteUtilityLabel = site => {
        const hookup = ({full:'Full hookups',electric_water:'Electric + water',
            electric_only:'Electric',water_only:'Water only',none:'Non-electric / no hookups',varies:'Varies'})[site.hookups];
        const flag = value => value === true || value === 1 || value === '1' || value === 'yes';
        const noElectric = site.electric_hookup === false || site.electric_hookup === 0
            || site.electric_hookup === '0' || site.electric_hookup === 'no';
        const electric = flag(site.electric_hookup) || ['full','electric_water','electric_only'].includes(site.hookups);
        const known = [];
        if (electric) known.push('Electric');
        else if (noElectric) known.push('Non-electric');
        if (flag(site.water_hookup)) known.push('Water');
        if (flag(site.sewer_hookup)) known.push('Sewer');
        let label = known.length === 3 && electric && flag(site.water_hookup) && flag(site.sewer_hookup) ? 'Full hookups' : (known.join(' + ') || hookup || 'Not reported');
        if (electric && site.electric && site.electric !== 'unknown') label += ' · ' + site.electric;
        return label;
    };
    const sitePickerLabel = site => {
        // The adjacent Loop column already supplies the loop name.
        // Preserve leading zeros, letters and other meaningful Site codes.
        const number = String(site.number ?? '').trim();
        return number || String(site.name ?? '').trim() || String(site.label ?? '').trim();
    };
    const pickerPrice = (site, season) => {
        const rates = site.picker_rates?.[String(season)] || {};
        const amounts = ['weekday','weekend','holiday'].map(key => rates[key])
            .filter(value => value !== null && value !== undefined && value !== '' && Number.isFinite(Number(value)))
            .map(Number);
        if (!amounts.length) return {label:'', min:null};
        const min = Math.min(...amounts), max = Math.max(...amounts);
        return {label:money(min) + (max !== min ? '–' + money(max) : '') + '/' + site.rate_unit,min};
    };
    const pickerStatus = site => bulkLabels[(state.bulk?.picker_statuses || state.bulk?.statuses || {})[String(site.id)]]
        || (state.seasons.length && !state.bulk ? 'Not loaded' : 'Not reported');
    const pickerValue = (site,key) => ({
        listed:Number(site.listed),site:sitePickerLabel(site),loop:loopValue(site),type:siteTypeLabel(site.type),
        utilities:siteUtilityLabel(site),capacity:site.capacity || '',
        availability:pickerStatus(site),price:pickerPrice(site,$('bulk-season').value).min
    })[key];
    const comparePicker = (a,b) => {
        const left = pickerValue(a,pickerSort), right = pickerValue(b,pickerSort);
        if (left === null || left === '') return right === null || right === '' ? Number(a.id)-Number(b.id) : 1;
        if (right === null || right === '') return -1;
        const order = typeof left === 'number' && typeof right === 'number' ? left-right
            : String(left).localeCompare(String(right),undefined,{numeric:true,sensitivity:'base'});
        return order * pickerDirection || (pickerSort === 'loop'
            ? sitePickerLabel(a).localeCompare(sitePickerLabel(b),undefined,{numeric:true,sensitivity:'base'}) : 0)
            || Number(a.id)-Number(b.id);
    };
    const saveListing = async site => {
        if (pickerBusy() || !state.place) return;
        if (changesForSave().length || bulkDirty() || profileDirty() || reportDirty()) {
            bulkMessage('Save or discard unsaved changes before changing a listing.',true);
            return;
        }
        const placeBefore = {...state.place};
        const seasonBefore = $('bulk-season').value;
        const choiceBefore = $('site').value;
        const idsBefore = [...state.bulkIds];
        const next = !site.listed;
        listingBusy = true;
        syncBulk();
        try {
            const response = await fetch(endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',
                headers:{'Content-Type':'application/json',Accept:'application/json'},
                body:JSON.stringify({action:'save-listing',csrf_token:$('csrf').value,
                    place_id:placeBefore.id,site_id:site.id,listed:next,expected_listed:site.listed})});
            const data = await response.json();
            if (!response.ok || !data.success) throw new Error(data.message || 'Listing was not saved.');
            site.listed = data.listed;
            await loadPlace(placeBefore);
            if (!state.place) throw new Error('Listing saved, but reload failed. Refresh before editing.');
            if (Array.from($('bulk-season').options).some(o=>o.value===seasonBefore)) {
                $('bulk-season').value = seasonBefore;
                state.seasonId = Number(seasonBefore);
            }
            if (choiceBefore === 'multiple' || choiceBefore === 'matching'
                || state.sites.some(s=>s.listed && String(s.id)===choiceBefore)) {
                $('site').value = choiceBefore;
                await loadSelectedSite();
            }
            await loadBulk();
            if (isMultiple()) state.bulkIds = new Set(idsBefore.filter(bulkEligible));
            renderBulkSites();
            bulkMessage(next ? 'Site listed.' : 'Site unlisted.');
        } catch(error) { bulkMessage(error.message,true); }
        finally { listingBusy = false; syncBulk(); }
    };
    root.querySelectorAll('[data-picker-sort]').forEach(button => button.addEventListener('click', () => {
        const key = button.dataset.pickerSort;
        if (pickerSort === key) pickerDirection *= -1;
        else { pickerSort = key; pickerDirection = 1; }
        renderBulkSites();
    }));
    const renderBulkSites = () => {
        const list = $('bulk-sites');
        const scroll = list.scrollTop;
        list.replaceChildren();
        root.querySelectorAll('[data-picker-sort]').forEach(button => {
            const active = pickerSort === button.dataset.pickerSort;
            button.dataset.direction = active ? (pickerDirection === 1 ? 'asc' : 'desc') : '';
            button.setAttribute('aria-label',button.textContent + (active ? (pickerDirection === 1 ? ', ascending' : ', descending') : ', sort'));
        });
        if (!state.place || !state.sites.length) {
            const message = document.createElement('p');
            message.className = 'cpr-muted';
            message.textContent = 'No Sites attached to this Place.';
            list.append(message);
        } else {
            for (const site of pickerSites().sort(comparePicker)) {
                const id = String(site.id);
                const row = document.createElement('div');
                row.className = 'cpr-picker-row';
                const toggle = document.createElement('button');
                toggle.type = 'button';
                toggle.className = 'cpr-listing-toggle';
                toggle.dataset.listingId = id;
                toggle.setAttribute('role','switch');
                toggle.setAttribute('aria-checked',String(site.listed));
                toggle.setAttribute('aria-label','Listed: ' + sitePickerLabel(site) + (site.loop ? ' (' + site.loop + ')' : ''));
                toggle.addEventListener('click', () => saveListing(site));
                const button = document.createElement('button');
                button.type = 'button';
                button.dataset.siteId = id;
                button.setAttribute('aria-pressed','false');
                const values = [
                    sitePickerLabel(site), String(site.loop || '').trim(), siteTypeLabel(site.type), siteUtilityLabel(site),
                    site.capacity ? titleCase(site.capacity) : '', pickerStatus(site),
                    pickerPrice(site,$('bulk-season').value).label
                ];
                if (isMultiple() && site.rate_unit === 'day') values[5] += ' · Edit individually';
                values.forEach((value,index) => {
                    const cell = document.createElement(index === 0 ? 'strong' : 'span');
                    cell.dataset.column = ['Site','Loop','Type','Utilities','Capacity','Availability','Price'][index];
                    cell.textContent = value;
                    if (index === 0 && site.name) cell.title = site.name;
                    button.append(cell);
                });
                button.addEventListener('click', () => {
                    if (pickerBusy()) return;
                    if (!isMultiple()) { choosePickerSite(id); return; }
                    if (!bulkEligible(id)) return;
                    if (state.bulkIds.has(id)) state.bulkIds.delete(id);
                    else if (state.bulkIds.size < 500) state.bulkIds.add(id);
                    else { bulkMessage('Select no more than 500 Sites per batch.',true); return; }
                    syncBulk();
                });
                row.append(toggle,button);
                list.append(row);
            }
        }
        list.scrollTop = scroll;
        syncBulk();
    };
    const clearBulkEdits = () => {
        state.bulkIds.clear();
        $('bulk-method').value = '';
        clearBulkRates();
    };
    const clearBulk = () => {
        ++state.bulkRequest;
        state.bulk = null;
        clearBulkEdits();
        bulkMessage('');
        renderBulkSites();
    };
    const loadBulk = async () => {
        const seasonId = $('bulk-season').value;
        const request = ++state.bulkRequest;
        state.bulk = null;
        renderBulkSites();
        if (!state.place || !seasonId) { bulkMessage(''); return; }
        bulkMessage(seasonId==='0'?'Loading base rates...':'Loading seasonal Site availability...');
        try {
            const data = await api({ajax:'bulk-availability',place_id:state.place.id,season_id:seasonId});
            if (request !== state.bulkRequest) return;
            state.bulk = data.availability;
            state.bulkIds = new Set([...state.bulkIds].filter(bulkEligible));
            renderBulkSites();
            bulkMessage('');
        } catch (error) {
            if (request === state.bulkRequest) bulkMessage(error.message,true);
        }
    };
    const openBulk = () => {
        $('bulk-season').replaceChildren();
        const base = document.createElement('option');
        base.value = '0';
        base.textContent = 'Base Rates (no dates required)';
        $('bulk-season').append(base);
        for (const season of state.seasons) {
            const option = document.createElement('option');
            option.value = String(season.id);
            option.textContent = season.name + ' · ' + formatRange(season);
            $('bulk-season').append(option);
        }
        if (state.seasonId === 0 || state.seasons.some(s => String(s.id) === String(state.seasonId)))
            $('bulk-season').value = String(state.seasonId);
        state.seasonId = Number($('bulk-season').value);
        return loadBulk();
    };
    const choosePickerSite = async (choice, carry = []) => {
        if (!state.place || pickerBusy() || choice === $('site').value) return false;
        if (choice && choice !== 'multiple' && choice !== 'matching'
            && !state.sites.some(site=>site.listed && String(site.id)===choice)) return false;
        if ((changesForSave().length || bulkDirty())
            && !window.confirm('Switching Sites will discard unsaved pricing changes. Continue?')) return false;
        clearBulkEdits();
        $('site').value = choice;
        await loadSelectedSite();
        if (isMultiple()) {
            for (const id of carry) if (bulkEligible(id) && state.bulkIds.size < 500) state.bulkIds.add(String(id));
            renderBulkSites();
        }
        return true;
    };
    $('bulk-season').addEventListener('change', () => {
        const before = state.seasonId;
        if (bulkDirty(before) && !window.confirm('Changing the pricing schedule will discard unsaved rate changes. Continue?')) {
            $('bulk-season').value = String(before ?? '0');
            return;
        }
        $('bulk-method').value = '';
        clearBulkRates();
        state.seasonId = Number($('bulk-season').value);
        renderSeasons();
        renderEditor();
        loadBulk();
    });
    $('bulk-method').addEventListener('change',syncBulk);
    for (const key of bulkRateKeys) $('bulk-rate-' + key).addEventListener('input',syncBulk);
    $('bulk-multiple').addEventListener('click', async () => {
        if (isMultiple()) {
            const first = state.bulkIds.values().next().value || '';
            await choosePickerSite(first);
        } else {
            const id = $('site').value;
            await choosePickerSite('multiple', bulkEligible(id) ? [id] : []);
        }
    });
    $('loop-filter').addEventListener('change', async () => {
        const next = $('loop-filter').value;
        if (pickerBusy()) { $('loop-filter').value = pickerLoop; return; }
        if (bulkDirty() && !window.confirm('Changing loops will discard unsaved batch changes. Continue?')) {
            $('loop-filter').value = pickerLoop;
            return;
        }
        if (!isMultiple() && state.site && next && loopValue(state.site) !== next) {
            if (!await choosePickerSite('')) { $('loop-filter').value = pickerLoop; return; }
        }
        clearBulkEdits();
        pickerLoop = next;
        renderBulkSites();
    });
    $('bulk-all').addEventListener('click',async () => {
        const ids = pickerEligibleIds();
        if (!ids.length || ids.length > 500) return;
        if (!isMultiple()) {
            if (!await choosePickerSite('multiple',ids)) return;
        } else {
            state.bulkIds = new Set(ids);
            syncBulk();
        }
    });
    $('bulk-none').addEventListener('click',async () => {
        if (isMultiple()) {
            if (bulkDirty() && !window.confirm('Clear selection and discard unsaved batch changes?')) return;
            clearBulkEdits();
            syncBulk();
        } else {
            await choosePickerSite('');
        }
    });
    $('bulk-save').addEventListener('click',async () => {
        const ids = rateTargetIds();
        if (!state.place || !state.bulk?.version || !ids.length
            || state.saving || state.profileSaving || state.reportSaving) return;
        const method = $('bulk-season').value === '0' ? '' : $('bulk-method').value;
        const rates = state.bulk.rates_editable && detailed() ? bulkRatePatch() : {};
        if (!isMultiple() && dayEligible(ids[0])) delete rates.vehicle;
        if (!method && !Object.keys(rates).length) return;
        for (const key of Object.keys(rates)) {
            const field = $('bulk-rate-' + key);
            if (!field.validity.valid || !Number.isFinite(Number(rates[key]))) {
                bulkMessage('Enter valid nonnegative prices or leave fields blank.',true);
                return;
            }
        }
        if (profileDirty()) {
            bulkMessage('Save or discard pending Place pricing changes before saving selected Sites.',true);
            return;
        }
        const edits = [method ? 'availability: ' + bulkLabels[method] : '',
            Object.keys(rates).length ? 'entered prices' : ''].filter(Boolean).join(' and ');
        if (!window.confirm('Update ' + edits + ' for ' + ids.length
            + ($('bulk-season').value === '0' ? ' selected Sites as undated base rates? Blank fields and availability stay unchanged.' : ' selected Sites in this season? Blank fields and other seasons stay unchanged.'))) return;
        const placeBefore = {...state.place};
        const pickerBefore = {
            season: $('bulk-season').value,
            ids,
            choice: $('site').value,
            scroll: $('bulk-sites').scrollTop,
        };
        state.saving = true;
        $('place-search').disabled = true;
        $('site').disabled = true;
        setEditorEnabled(false);
        bulkMessage('Saving selected Sites...');
        try {
            const response = await fetch(endpoint,{
                method:'POST',credentials:'same-origin',cache:'no-store',
                headers:{'Content-Type':'application/json',Accept:'application/json'},
                body:JSON.stringify({action: 'save-bulk-availability',csrf_token:$('csrf').value,
                    place_id:state.place.id,season_id:Number($('bulk-season').value),
                    site_ids:ids.map(Number),availability:method,availability_version:state.bulk.version,
                    rates,rate_version:state.bulk.rate_version})
            });
            const data = await response.json();
            if (!response.ok || data.success !== true || !data.availability) throw new Error(data.message || 'Selected Sites were not saved.');
            // Refresh shared rate groups and other editor revisions.
            // The save has already committed; a failed reload is not a failed save.
            $('bulk-method').value = '';
            clearBulkRates();
            await loadPlace(placeBefore, pickerBefore);
            if (!state.bulk) throw new Error('Saved, but the updated Site methods could not be reloaded. Refresh before editing again.');
            const remaining = rateTargetIds().length;
            const removed = pickerBefore.ids.length - remaining;
            bulkMessage('Saved ' + data.updated + ' Sites. ' +
                (Object.keys(rates).length ? 'Entered prices updated; blank fields retained. ' : 'Pricing was not changed. ') +
                (method ? 'Seasonal availability updated. ' : 'Reservation methods unchanged. ') +
                (remaining === 1 ? '1 Site remains selected.' : remaining + ' Sites remain selected.') +
                (removed ? ' ' + removed + ' no longer eligible or in the current loop.' : '') +
                ($('bulk-season').value !== pickerBefore.season ? ' Previous season no longer available; verify the selected season.' : ''));
        } catch(error) { bulkMessage(error.message,true); }
        finally {
            state.saving = false;
            $('place-search').disabled = false;
            $('site').disabled = !state.sites.length;
            setEditorEnabled(false);
        }
    });
    const matchingId = () => 'cpr-group-'
        + (state.matchingFilters.capacity || '') + '-'
        + (state.matchingFilters.utility || 'any') + '-'
        + (state.matchingFilters.layout || 'any')
        + (state.matchingFilters.equipment ? '-' + state.matchingFilters.equipment : '');
    const matchingRule = () => state.rateGroups.find(group => group.id === matchingId());
    const updateSegments = (selector, active) => {
        root.querySelectorAll(selector).forEach(button => {
            const on = button.dataset.availability === active
                || button.dataset.capacity === active
                || button.dataset.layout === active
                || button.dataset.utility === active
                || button.dataset.equipment === active;
            button.classList.toggle('is-selected', on);
            button.setAttribute('aria-pressed', String(on));
        });
    };
    const clearResults = () => {
        $('place-results').replaceChildren();
        $('place-results').hidden = true;
        $('place-search').setAttribute('aria-expanded', 'false');
    };
    const showResults = places => {
        const results = $('place-results');
        results.replaceChildren();
        if (!places.length) {
            const p = document.createElement('p');
            p.textContent = 'No matching Places found.';
            results.append(p);
        }
        for (const place of places) {
            const item = document.createElement('button');
            item.type = 'button';
            item.setAttribute('role', 'option');
            const name = document.createElement('strong');
            name.textContent = place.name;
            const detail = document.createElement('small');
            detail.textContent = [place.city, place.state, '#' + place.id].filter(Boolean).join(' · ');
            item.append(name, detail);
            item.addEventListener('click', () => loadPlace(place));
            results.append(item);
        }
        results.hidden = false;
        $('place-search').setAttribute('aria-expanded', 'true');
    };
    const search = async query => {
        const request = ++state.searchRequest;
        try {
            const result = await api({ajax: 'search', q: query});
            if (request !== state.searchRequest) return;
            showResults(result.places);
        } catch (error) {
            if (request === state.searchRequest) {
                clearResults();
                status(error.message, true);
            }
        }
    };

    $('place-search').addEventListener('input', event => {
        const value = event.target.value.trim();
        if (state.place && value !== state.place.name) {
            if ((profileDirty() || reportDirty() || bulkDirty()) && !window.confirm('Discard unsaved pricing or Scout Report changes?')) {
                event.target.value = state.place.name;
                return;
            }
            state.place = null;
            state.profile = null;
            clearReportFacts();
            ++state.placeRequest;
            ++state.siteRequest;
            renderProfile();
            resetSiteSelection();
            state.seasons = [];
            state.allSeasons = [];
            state.seasonVersion = null;
            state.calendarReady = false;
            state.rateGroups = [];
            state.groupVersion = null;
            state.pricingHolidays = [];
            state.placeClosure = null;
        }
        window.clearTimeout(state.searchTimer);
        state.searchTimer = window.setTimeout(() => search(value), 220);
    });
    $('place-search').addEventListener('focus', () => {
        if (state.place && $('place-search').value.trim() === state.place.name) return;
        search($('place-search').value.trim());
    });
    $('place-search').addEventListener('keydown', event => {
        if (event.key === 'Escape') clearResults();
        if (event.key === 'Enter' && !$('place-results').hidden) {
            const first = $('place-results').querySelector('button');
            if (first) { event.preventDefault(); first.click(); }
        }
    });
    document.addEventListener('click', event => {
        if (!event.target.closest('.cpr-place-search-wrap')) clearResults();
    });

    const setSiteSummary = () => {
        $('rates-title').textContent = isMatching()
            ? 'Rates for matching Sites' : 'Rates for ' + (state.site?.label || 'selected Site');
    };
    const normalizedAmount = value => value == null || value === ''
        ? '' : Number(value).toFixed(2);
    const changesForSave = () => {
        const changes = [];
        for (const [id, draft] of state.drafts) {
            const before = state.baselines.get(id);
            if (!before || !/^\d+$/.test(String(id))) continue;
            const change = {season_id: Number(id)};
            if (detailed() && ['weekday', 'weekend', 'holiday'].some(
                key => normalizedAmount(draft[key]) !== normalizedAmount(before[key])
            )) {
                change.rates = {
                    weekday: draft.weekday,
                    weekend: draft.weekend,
                    holiday: draft.holiday,
                };
            }
            if (detailed() && normalizedAmount(draft.vehicle) !== normalizedAmount(before.vehicle)) {
                change.vehicle = draft.vehicle;
            }
            if (draft.availability !== before.availability
                && draft.availability !== '') {
                change.availability = draft.availability;
            }
            if (Object.keys(change).length > 1) changes.push(change);
        }
        return changes;
    };
    const syncSaveButton = () => {
        $('save').disabled = state.saving || state.profileSaving || state.reportSaving || profileDirty() || (
            isMatching()
                ? (!state.groupVersion || state.matchingCount < 1 || !state.seasonId)
                : (!state.sitePayload?.version || Boolean(state.sitePayload.rate_conflict))
        ) || changesForSave().length === 0;
    };
    const setEditorEnabled = enabled => {
        $('status-field').disabled = !enabled || state.saving || state.profileSaving;
        ['start','end'].forEach(id => {
            $(id).disabled = !enabled;
            $(id).readOnly = true;
            $(id).title = 'Use Edit Season above to change the season dates here in Campsite Pricing.';
        });
        root.querySelectorAll('[data-cpr-rate]').forEach(input => {
            const supported = ['weekday', 'weekend', 'holiday', 'vehicle'].includes(input.dataset.cprRate)
                && !(rateUnit() === 'day' && input.dataset.cprRate === 'vehicle');
            if (['vehicle','group'].includes(input.dataset.cprRate)) input.closest('.cpr-rate-row').hidden = rateUnit() === 'day';
            input.disabled = !enabled || !supported || state.saving || state.profileSaving || !detailed();
            if (!supported) {
                input.title = 'Group surcharge will be connected after the base and vehicle rates.';
            } else {
                input.removeAttribute('title');
            }
        });
        root.querySelectorAll('[data-capacity], [data-layout], [data-utility], [data-equipment]')
            .forEach(button => {
                button.disabled = !isMatching() || !state.place || state.saving;
                button.title = isMatching()
                    ? 'Select a matching filter. Tap again to include all values.'
                    : 'Site facts are read from its existing record.';
            });
        $('edit-season').disabled = !state.place || !state.seasonId || state.saving;
        $('manage-seasons').disabled = !state.place || !state.seasonVersion || state.saving;
        $('manage-holidays').disabled = !state.place || state.saving ||
            !(state.sitePayload?.version || state.groupVersion);
        root.querySelectorAll('.cpr-holiday-choice').forEach(button => {
            button.disabled = $('manage-holidays').disabled;
        });
        syncProfile();
        syncReportFacts();
        syncSaveButton();
        syncBulk();
    };
    const resetSiteSelection = () => {
        state.site = null;
        state.sitePayload = null;
        state.drafts = new Map();
        state.baselines = new Map();
        state.seasonId = null;
        state.selectedChoice = '';
        state.sites = [];
        $('bulk-season').replaceChildren();
        $('site').replaceChildren();
        const option = document.createElement('option');
        option.value = '';
        option.textContent = 'Select a Place first';
        $('site').append(option);
        $('site').disabled = true;
        clearBulk();
        $('manage-seasons').disabled = true;
        $('closure-link-wrap').hidden = true;
        state.rateGroups = [];
        state.groupVersion = null;
        state.pricingHolidays = [];
        state.matchingCount = 0;
        state.matchingFilters = {capacity: '', layout: '', utility: '', equipment: ''};
        $('matching-count').textContent = '';
        setEditorEnabled(false);
        setSiteSummary();
        renderSeasons();
        renderEditor();
    };
    const loadPlace = async (item, restoreBulk = null) => {
        if (!state.saving && !state.profileSaving && profileDirty()
            && !window.confirm('Discard unsaved Place pricing changes?')) return;
        if (String(state.reportPlaceId) !== String(item.id)) {
            if (reportDirty() && !window.confirm('Discard unsaved Scout Report changes?')) return;
            clearReportFacts();
        }
        if (restoreBulk) {
            // A committed batch is refreshing the same Place. Keep the
            // picker mounted and invalidate the previous seasonal revision.
            ++state.bulkRequest;
            state.bulk = null;
        } else {
            state.place = null;
            state.profile = null;
            state.reservationRules = null;
            state.feePolicies = null;
            renderFeePolicies();
            state.occupancyPricing = null;
            renderOccupancyPricing();
            renderReservationRules();
            renderProfile();
        }
        clearResults();
        ++state.searchRequest;
        const request = ++state.placeRequest;
        ++state.siteRequest;
        $('place-search').value = item.name;
        if (!restoreBulk) resetSiteSelection();
        status('Loading Sites and seasons for ' + item.name + '...');
        try {
            const data = await api({ajax: 'place', place_id: item.id});
            if (request !== state.placeRequest) return;
            state.place = data.place;
            state.reservationRules = data.reservation_rules || null;
            state.feePolicies = data.fee_policies || null;
            state.occupancyPricing = data.occupancy_pricing || null;
            $('closure-link').href = '/closed-places.php?place_id=' + encodeURIComponent(data.place.id);
            if ($('place-link')) $('place-link').href = '/place.php?id=' + encodeURIComponent(data.place.id);
            if ($('screenshot-import-link')) $('screenshot-import-link').href = '/research-rates-ai.php?screenshots=1&id=' + encodeURIComponent(data.place.id);
            $('closure-link-wrap').hidden = false;
            state.profile = data.pricing_profile || null;
            renderProfile();
            acceptReportFacts(data.report_facts, data.place.id);
            state.sites = data.sites || [];
            if (pickerPlaceId !== String(data.place.id)) pickerLoop = '';
            pickerPlaceId = String(data.place.id);
            renderLoopFilter();
            state.seasons = data.seasons || [];
            state.allSeasons = data.all_seasons || [];
            state.seasonVersion = data.season_version || null;
            state.calendarReady = Boolean(data.calendar_ready);
            state.rateGroups = data.rate_groups?.groups || [];
            state.groupVersion = data.rate_groups?.version || null;
            state.pricingHolidays = data.pricing_holidays || [];
            state.placeClosure = data.place_closure || null;
            renderReservationRules();
            renderFeePolicies();
            renderOccupancyPricing();
            state.site = null;
            state.drafts = new Map();
            state.seasonId = null;
             const select = $('site');
            select.replaceChildren();
            const option = document.createElement('option');
            option.value = '';
            option.textContent = state.sites.length ? 'Choose a Site' : 'No Sites attached to this Place';
            select.append(option);
            if (state.sites.length) {
                const matching = document.createElement('option');
                matching.value = 'matching';
                matching.textContent = 'Matching Sites (by type, parking, utilities)';
                select.append(matching);
                const multiple = document.createElement('option');
                multiple.value = 'multiple';
                multiple.textContent = 'Select Multiple Sites';
                select.append(multiple);
            }
            for (const site of state.sites.filter(s=>s.listed)) {
                const row = document.createElement('option');
                row.value = String(site.id);
                row.textContent = site.label;
                select.append(row);
            }
            select.disabled = !state.sites.length;
            $('manage-seasons').disabled = !state.seasonVersion;
            state.seasonId = state.seasons[0]?.id ?? 0;
            if (restoreBulk) {
                state.seasonId = restoreBulk.season==='0' ? 0 : (state.seasons.find(s=>String(s.id)===restoreBulk.season)?.id ?? state.seasonId);
                const visibleIds = new Set(pickerSites().filter(s=>s.listed).map(s=>String(s.id)));
                const choice = restoreBulk.choice ?? 'multiple';
                select.value = choice==='multiple' && state.sites.length ? 'multiple' : (visibleIds.has(choice) ? choice : '');
                state.selectedChoice = select.value;
                state.bulkIds = new Set(isMultiple() ? restoreBulk.ids.filter(id=>visibleIds.has(id)) : []);
                // Fetch the chosen season exactly once, then revalidate the
                // selection against the latest server eligibility and revision.
                await openBulk();
                if (request !== state.placeRequest) return;
                if (!isMultiple() && select.value) await loadSelectedSite();
                if (request !== state.placeRequest) return;
                $('bulk-sites').scrollTop = restoreBulk.scroll;
            } else {
                openBulk();
            }
            setSiteSummary();
            renderSeasons();
            renderEditor();
            status(state.sites.length
                ? 'Place pricing can be saved above. Select a Site to manage its seasons.'
                : 'Place pricing is available above. No individual Sites are required.');
            const url = new URL(window.location.href);
            url.searchParams.set('place_id', data.place.id);
            if (state.site && !isMultiple()) url.searchParams.set('site_id',state.site.id);
            else url.searchParams.delete('site_id');
            window.history.replaceState(null, '', url);
        } catch (error) {
            if (request !== state.placeRequest) return;
            if (restoreBulk) {
                // The write succeeded. Retain the selection but do not allow
                // another save using stale versions if the reload failed.
                state.bulk = null;
                status('Saved, but Place data could not reload. Refresh before editing again.', true);
                throw new Error('Saved, but Place data could not reload. Refresh before editing again.');
            }
            state.place = null;
            state.profile = null;
            state.reservationRules = null;
        state.feePolicies = null;
        renderFeePolicies();
            state.occupancyPricing = null;
            renderOccupancyPricing();
            renderReservationRules();
            renderProfile();
            syncReportFacts();
            resetSiteSelection();
            status(error.message, true);
        }
    };

    const loadSelectedSite = async () => {
        state.selectedChoice = $('site').value;
        const id = Number($('site').value);
        const pickerSeason = $('bulk-season').value === '0' ? 0 : (state.seasons.find(s => String(s.id) === $('bulk-season').value)?.id
            ?? state.seasons[0]?.id ?? 0);
        ++state.siteRequest;
        if (isMultiple() && state.place) {
            state.site = null;
            state.sitePayload = null;
            state.drafts = new Map();
            state.baselines = new Map();
            state.seasonId = pickerSeason;
            state.matchingCount = 0;
            $('matching-count').textContent = '';
            setSiteSummary();
            renderBulkSites();
            renderSeasons();
            renderEditor();
            if (!state.bulk && $('bulk-season').value) await loadBulk();
            const url = new URL(window.location.href);
            url.searchParams.set('place_id',state.place.id);
            url.searchParams.delete('site_id');
            window.history.replaceState(null,'',url);
            return;
        }
        clearBulkEdits();
        if (isMatching() && state.place) {
            state.site = null;
            state.sitePayload = null;
            state.drafts = new Map();
            state.baselines = new Map();
            state.seasonId = state.seasons[0]?.id ?? null;
            setSiteSummary();
            loadMatchingDrafts();
            renderSeasons();
            renderEditor();
            refreshMatchingCount();
            const url = new URL(window.location.href);
            url.searchParams.set('place_id', state.place.id);
            url.searchParams.delete('site_id');
            window.history.replaceState(null, '', url);
            return;
        }
        state.matchingCount = 0;
        $('matching-count').textContent = '';
        if (!id || !state.place) {
            state.site = null;
            state.sitePayload = null;
            state.drafts = new Map();
            state.baselines = new Map();
            state.seasonId = pickerSeason;
            setSiteSummary();
            renderBulkSites();
            renderEditor();
            renderSeasons();
            return;
        }
        state.site = state.sites.find(s => Number(s.id) === id) || null;
        if (!state.site) {
            $('site').value = '';
            state.selectedChoice = '';
            renderBulkSites();
            renderEditor();
            return;
        }
        renderBulkSites();
        setSiteSummary();
        const request = state.siteRequest;
        state.sitePayload = null;
        state.drafts = new Map();
        state.baselines = new Map();
        state.seasonId = null;
        renderEditor();
        status('Loading pricing for ' + state.site.label + '...');
        try {
            const data = await api({ajax: 'site', place_id: state.place.id, site_id: id});
            if (request !== state.siteRequest) return;
            state.sitePayload = data;
            state.drafts = new Map();
            state.baselines = new Map();
            for (const season of state.seasons) {
                const effectiveRates = data.rates_by_season?.[String(season.id)] || {};
                const values = {
                    weekday: effectiveRates.weekday ?? '',
                    weekend: effectiveRates.weekend ?? '',
                    holiday: effectiveRates.holiday ?? '',
                    vehicle: data.vehicle_by_season?.[String(season.id)] ?? '',
                    group: '',
                    availability: data.availability?.[String(season.id)] || '',
                    start: season.start,
                    end: season.end,
                    changed: false,
                };
                state.drafts.set(String(season.id), values);
                state.baselines.set(String(season.id), {...values});
            }
            state.seasonId = state.seasons.find(s => String(s.id) === $('bulk-season').value)?.id ?? pickerSeason;
            updateSegments('[data-equipment]', state.site?.type || '');
            updateSegments('[data-capacity]', state.site?.type === 'group_site' ? 'group' : '');
            updateSegments('[data-layout]', state.site?.layout || '');
            const utilities = state.site;
            const power = utilities?.electric_hookup;
            const electric = [true,1,'1','yes'].includes(power);
            const nonElectric = [false,0,'0','no'].includes(power);
            updateSegments('[data-utility]', utilities?.hookups === 'full' || utilities?.hookup_status === 'full' ? 'full'
                : (electric ? 'electric' : (nonElectric ? 'none' : '')));
            renderSeasons();
            renderEditor();
            status(data.rate_conflict
                ? 'Conflicting Site pricing rows require review before saving.'
                : (data.rate
                    ? 'Existing Site pricing loaded. Weekday, weekend, holiday and seasonal availability can be saved.'
                    : 'No Site prices yet. Set prices here and save them for this Site.'),
                Boolean(data.rate_conflict));
            const url = new URL(window.location.href);
            url.searchParams.set('site_id', id);
            window.history.replaceState(null, '', url);
        } catch (error) {
            if (request === state.siteRequest) {
                state.sitePayload = null;
                state.seasonId = null;
                state.drafts = new Map();
                state.baselines = new Map();
                renderEditor();
                status(error.message, true);
            }
        }
    };
    $('site').addEventListener('change', () => {
        if (state.selectedChoice !== $('site').value
            && (changesForSave().length || bulkDirty())
            && !window.confirm('Switching Sites will discard unsaved pricing changes. Continue?')) {
            $('site').value = state.selectedChoice;
            return;
        }
        loadSelectedSite();
    });

    // Dated entries use their actual start date. Recurring periods use the
    // current occurrence (including cross-year periods) or the next occurrence.
    // Retain the source date format for display; this is presentation only.
    const calendarEntries = (seasons, holidays, today, events = {}) => {
        const year = Number(today.slice(0, 4));
        const sortDate = (item, kind) => {
            if (kind === 'holiday' && item.calendar_event) {
                const dates = events[item.calendar_event]?.[item.calendar_observed ? 'observed' : 'actual'] || [];
                return dates.find(date => date >= today) || '9999-12-31';
            }
            const recurring = kind === 'holiday' ? Boolean(item.recurring) : item.recurring !== false && item.recurring !== 0;
            const start = recurring || kind === 'holiday' ? item.start : item.starts_on;
            const end = recurring || kind === 'holiday' ? item.end : item.ends_on;
            if (!start || !end) return '9999-12-31';
            if (!recurring) return start;
            const wraps = end < start;
            for (const y of [year - 1, year, year + 1]) {
                if (String(y + Number(wraps)) + '-' + end >= today)
                    return String(y) + '-' + start;
            }
            return '9999-12-31';
        };
        return [...seasons.map(item => ({kind:'season',item})),
            ...holidays.map(item => ({kind:'holiday',item}))]
            .map(entry => ({...entry, date:sortDate(entry.item,entry.kind)}))
            .sort((a,b) => a.date.localeCompare(b.date)
                || (a.kind === b.kind ? 0 : a.kind === 'season' ? -1 : 1)
                || String(a.item.name).localeCompare(String(b.item.name))
                || String(a.item.id).localeCompare(String(b.item.id)));
    };
    const calendarToday = () => {
        const now = new Date();
        return [now.getFullYear(),String(now.getMonth()+1).padStart(2,'0'),String(now.getDate()).padStart(2,'0')].join('-');
    };
    const calendarEventCatalog = JSON.parse($('calendar-events').dataset.events || '{}');
    const calendarHolidays = () => state.sitePayload?.holidays || state.pricingHolidays;
    const holidayDateLabel = holiday => {
        if (holiday.calendar_event) {
            const date = (calendarEventCatalog[holiday.calendar_event]?.[holiday.calendar_observed ? 'observed' : 'actual'] || []).find(d=>d>=calendarToday());
            return (date ? dateLabel(date) + ' · ' : '') + 'Repeats yearly';
        }
        return dateLabel(holiday.start) + (holiday.end === holiday.start ? '' : ' – ' + dateLabel(holiday.end)) + (holiday.recurring ? ' · annually' : '');
    };
    const makeSeasonChoice = season => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'cpr-season-choice';
        if (String(season.id) === String(state.seasonId)) button.classList.add('is-selected');
        button.setAttribute('aria-pressed', String(String(season.id) === String(state.seasonId)));
        const words = document.createElement('span');
        const name = document.createElement('strong');
        name.textContent = season.name;
        const dates = document.createElement('small');
        dates.textContent = formatRange(season);
        words.append(name, dates);
        const arrow = document.createElement('span');
        arrow.textContent = '›';
        arrow.className = 'cpr-calendar-arrow';
        arrow.setAttribute('aria-hidden', 'true');
        button.append(words, arrow);
        button.addEventListener('click', () => {
            if (pickerBusy()) return;
            if (String(season.id) !== $('bulk-season').value) {
                $('bulk-season').value = String(season.id);
                $('bulk-season').dispatchEvent(new Event('change'));
            }
        });
        return button;
    };
    const makeHolidayChoice = holiday => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'cpr-season-choice cpr-holiday-choice';
        button.disabled = $('manage-holidays').disabled;
        const words = document.createElement('span');
        const name = document.createElement('strong');
        name.textContent = holiday.name;
        const dates = document.createElement('small');
        dates.textContent = holidayDateLabel(holiday);
        const type = document.createElement('small');
        type.className = 'cpr-calendar-kind';
        type.textContent = 'Holiday';
        words.append(name, dates, type);
        const arrow = document.createElement('span');
        arrow.className = 'cpr-calendar-arrow';
        arrow.textContent = '›';
        arrow.setAttribute('aria-hidden', 'true');
        button.append(words, arrow);
        button.addEventListener('click', () => openHolidayDialog(holiday.id));
        return button;
    };
    const renderSeasons = () => {
        const list = $('seasons-list');
        list.replaceChildren();
        if (!state.place) {
            const message = document.createElement('p');
            message.className = 'cpr-muted';
            message.textContent = 'Select a Place to load its seasons and holidays.';
            list.append(message);
            return;
        }
        const legacy = state.placeClosure;
        if (legacy?.reported && (legacy.begins || legacy.ends)) {
            const note = document.createElement('p');
            note.className = 'cpr-muted';
            note.textContent = (legacy.managed_calendar
                ? 'Earlier Scout Report dates (retained for reference; Manage Seasons controls the calendar): '
                : 'Earlier Scout Report dates (confirm in Manage Seasons to publish the operating calendar): ')
                + 'closure begins ' + (legacy.begins || 'not reported')
                + '; closure ends ' + (legacy.ends || 'not reported') + '.';
            list.append(note);
        }
        const entries = calendarEntries(state.seasons, calendarHolidays(), calendarToday(), calendarEventCatalog);
        if (!entries.length) {
            const message = document.createElement('p');
            message.className = 'cpr-muted';
            message.textContent = 'No seasons or holidays yet. Use the Manage buttons above to add dates.';
            list.append(message);
            return;
        }
        for (const entry of entries) list.append(entry.kind === 'season'
            ? makeSeasonChoice(entry.item) : makeHolidayChoice(entry.item));
    };
    const renderEditor = () => {
        if (state.place && state.seasonId && String(state.seasonId) !== $('bulk-season').value
            && state.seasons.some(s => String(s.id) === String(state.seasonId))) {
            $('bulk-season').value = String(state.seasonId);
            loadBulk();
        }
        const season = state.seasons.find(s => String(s.id) === String(state.seasonId));
        const draft = selected();
        const enabled = Boolean((state.site || isMatching()) && season && draft);
        setEditorEnabled(enabled);
        $('season-title').textContent = enabled ? season.name
            : (state.seasonId===0?'Base Rates: select one or more Sites above':((state.site || isMatching()) ? 'Choose a Season' : 'Select a Site'));
        const repeating = season?.recurring !== false;
        $('start').maxLength = repeating ? 5 : 10;
        $('end').maxLength = repeating ? 5 : 10;
        $('start').placeholder = repeating ? 'MM-DD' : 'YYYY-MM-DD';
        $('end').placeholder = repeating ? 'MM-DD' : 'YYYY-MM-DD';
        $('start').value = enabled
            ? (repeating ? season.start : season.starts_on) || '' : '';
        $('end').value = enabled
            ? (repeating ? season.end : season.ends_on) || '' : '';
        ['weekday', 'weekend', 'holiday', 'vehicle', 'group'].forEach(key => {
            const input = $('rate-' + key);
            input.value = enabled && draft[key] !== '' && draft[key] != null
                ? Number(draft[key]).toFixed(2) : '';
        });
        updateSegments('[data-availability]', enabled ? draft.availability : '');
        syncProfile();
    };

    root.querySelectorAll('[data-cpr-rate]').forEach(input => {
        input.addEventListener('input', event => {
            const draft = selected();
            if (!draft) return;
            const key = event.target.dataset.cprRate;
            draft[key] = event.target.value;
            draft.changed = true;
            status('Unsaved pricing changes.');
            syncSaveButton();
        });
        input.addEventListener('blur', event => {
            if (event.target.value !== '') {
                event.target.value = cleanAmount(event.target.value);
                const draft = selected();
                if (draft) draft[event.target.dataset.cprRate] = event.target.value;
            }
            syncSaveButton();
        });
    });
    root.querySelectorAll('[data-availability]').forEach(button => {
        button.addEventListener('click', () => {
            const draft = selected();
            if (!draft) return;
            draft.availability = button.dataset.availability;
            draft.changed = true;
            updateSegments('[data-availability]', draft.availability);
            status('Unsaved seasonal availability changes.');
            syncSaveButton();
        });
    });
    // The Site fact pills reflect existing records and do not write pricing
    // selectors in this pass. Place-wide season dates stay in Place Admin.
    // Edit Place season definitions without leaving the pricing workspace.
    const seasonDialog = $('season-dialog');
    const seasonForm = $('season-form');
    const seasonChoice = $('season-choose');
    const seasonNotice = text => { $('season-status').textContent = text; };
    const seasonTypeSelect = $('season-name');
    const seasonTypeNames = Array.from(seasonTypeSelect.options, option => option.value).filter(Boolean);
    const normalizeSeasonName = name => String(name || '').trim().toLowerCase().replace(/\s+/g, ' ');

    // Use calendar arithmetic in UTC, independent of browser time zone/DST.
    const nextSeasonDay = value => {
        if (!/^\d{4}-\d{2}-\d{2}$/.test(value || '')) return '';
        const date = new Date(value + 'T00:00:00Z');
        if (!Number.isFinite(date.getTime()) || date.toISOString().slice(0,10) !== value) return '';
        date.setUTCDate(date.getUTCDate() + 1);
        return date.toISOString().slice(0,10);
    };
    const newSeasonDefaults = (seasons, calendarReady) => {
        const active = seasons.filter(s => s.active);
        const dated = active.filter(s => !s.recurring && nextSeasonDay(s.ends_on))
            .map(s => s.ends_on).sort();
        if (calendarReady && dated.length) return {repeat:false,start:nextSeasonDay(dated[dated.length-1])};
        const annual = active.filter(s => s.recurring
            && /^\d{2}-\d{2}$/.test(s.start || '') && nextSeasonDay('2000-' + s.start)
            && /^\d{2}-\d{2}$/.test(s.end || '') && nextSeasonDay('2000-' + s.end));
        if (annual.length && !dated.length) {
            const ends = annual.map(s => s.end).sort();
            const start = nextSeasonDay('2000-' + ends[ends.length-1]).slice(5);
            // A complete annual calendar or cross-year interval may already
            // cover the next date. Do not suggest an overlapping season.
            const occupied = annual.some(s => s.start <= s.end
                ? start >= s.start && start <= s.end : start >= s.start || start <= s.end);
            return {repeat:true,start:occupied?'':start};
        }
        return {repeat:!calendarReady,start:''};
    };
    const syncSeasonEndDate = (start, end, seed = false) => {
        if (start.type !== 'date') {
            end.removeAttribute('min');
            return;
        }
        if (start.value) end.min = start.value;
        else end.removeAttribute('min');
        // Native date pickers open on their populated date, not today's month.
        // Retain any already valid end; seed only blank/earlier values.
        if (seed && start.value && (!end.value || end.value < start.value)) end.value = start.value;
    };
    const setSeasonDateMode = (clear = false) => {
        const repeating = $('season-repeat').checked;
        $('season-start-label').textContent = repeating
            ? 'Starts (MM-DD)' : 'Starts (year included)';
        $('season-end-label').textContent = repeating
            ? 'Ends (MM-DD)' : 'Ends (year included)';
        for (const id of ['season-start', 'season-end']) {
            const el = $(id);
            const old = el.value;
            el.type = repeating ? 'text' : 'date';
            el.maxLength = repeating ? 5 : 10;
            el.placeholder = repeating ? '05-21' : 'YYYY-MM-DD';
            if (clear) el.value = '';
            else el.value = old;
        }
        syncSeasonEndDate($('season-start'),$('season-end'));
    };
    $('season-repeat').addEventListener('change', () => setSeasonDateMode(true));
    $('season-start').addEventListener('input', () => syncSeasonEndDate($('season-start'),$('season-end'),true));
    $('season-start').addEventListener('change', () => syncSeasonEndDate($('season-start'),$('season-end'),true));
    const fillSeasonForm = id => {
        const data = state.allSeasons.find(s => String(s.id) === String(id));
        seasonChoice.value = data ? String(data.id) : '';
        $('season-dialog-title').textContent = data ? 'Edit Season' : 'Add Season';
        const matchedType = seasonTypeNames.find(name => normalizeSeasonName(name) === normalizeSeasonName(data?.name));
        seasonTypeSelect.value = matchedType || '';
        seasonTypeSelect.options[0].textContent = data && !matchedType
            ? 'Classify existing season: ' + data.name : 'Choose a season type';
        const defaults = data ? null : newSeasonDefaults(state.allSeasons,state.calendarReady);
        $('season-repeat').checked = data ? Boolean(data.recurring) : defaults.repeat;
        setSeasonDateMode(true);
        $('season-start').value = data ? (data.recurring ? data.start : data.starts_on) || '' : defaults.start;
        $('season-end').value = data ? (data.recurring ? data.end : data.ends_on) || '' : '';
        syncSeasonEndDate($('season-start'),$('season-end'),!data);
        $('season-active').checked = data ? Boolean(data.active) : true;
        $('season-default').checked = data
            ? Boolean(data.default) : state.seasons.length === 0;
        seasonNotice(data && !matchedType
            ? 'Choose a season type for this existing record. Its dates, rates and Site assignments are retained until you change them.'
            : (state.calendarReady
                ? 'Use full calendar dates for published seasons, or Repeat annually for year-independent dates.'
                : 'Year-specific seasons require the new SQL migration. Recurring MM-DD seasons can still be edited.'));
    };
    const openSeasonDialog = (id = '') => {
        if (!state.place || !state.seasonVersion || state.saving) return;
        if (changesForSave().length) {
            status('Save or cancel your current Site prices before changing the Place seasons.', true);
            return;
        }
        seasonChoice.replaceChildren();
        const fresh = document.createElement('option');
        fresh.value = '';
        fresh.textContent = '+ New season';
        seasonChoice.append(fresh);
        for (const season of state.allSeasons) {
            const option = document.createElement('option');
            option.value = String(season.id);
            option.textContent = season.name + ' · ' + formatRange(season) + (season.active ? '' : ' (inactive)');
            seasonChoice.append(option);
        }
        fillSeasonForm(id);
        seasonDialog.showModal();
    };
    $('edit-season').addEventListener('click', () => openSeasonDialog(state.seasonId));
    $('manage-seasons').addEventListener('click', () => {
        openSeasonDialog(state.seasonId || state.allSeasons[0]?.id || '');
    });
    seasonChoice.addEventListener('change', () => fillSeasonForm(seasonChoice.value));
    $('season-cancel').addEventListener('click', () => seasonDialog.close());
    seasonForm.addEventListener('submit', async event => {
        event.preventDefault();
        if (!state.place || !state.seasonVersion || state.saving) return;
        const name = $('season-name').value.trim();
        const start = $('season-start').value.trim();
        const end = $('season-end').value.trim();
        const repeating = $('season-repeat').checked;
        const validDate = value => {
            if (repeating) {
                if (!/^\d{2}-\d{2}$/.test(value)) return false;
                const [month, day] = value.split('-').map(Number);
                const date = new Date(Date.UTC(2000, month - 1, day));
                return date.getUTCMonth() + 1 === month && date.getUTCDate() === day;
            }
            if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) return false;
            const [year, month, day] = value.split('-').map(Number);
            const date = new Date(Date.UTC(year, month - 1, day));
            return date.getUTCFullYear() === year
                && date.getUTCMonth() + 1 === month && date.getUTCDate() === day;
        };
        if (!seasonTypeNames.includes(name)) {
            seasonNotice('Choose a season type.');
            return;
        }
        if ((!repeating && (!start || !end || end < start))
            || (start === '') !== (end === '')
            || (start !== '' && (!validDate(start) || !validDate(end)))) {
            seasonNotice(repeating
                ? 'Use valid MM-DD dates for an annually repeating season.'
                : 'Enter valid start/end dates including the year, with end after start.');
            return;
        }
        if (!repeating && !state.calendarReady) {
            seasonNotice('Apply the year-specific season SQL migration before saving these dates.');
            return;
        }
        const previous = state.allSeasons.find(
            season => String(season.id) === seasonChoice.value
        );
        const season = {
            id: previous?.id || 0, name, start, end,
            recurring: repeating,
            active: $('season-active').checked,
            default: $('season-default').checked,
            sort_order: previous?.sort_order
                ?? ((Math.max(0, ...state.allSeasons.map(s => Number(s.sort_order) || 0))) + 10),
            notes: previous?.notes || '',
            source_url: previous?.source_url || '',
        };
        const placeBefore = {...state.place};
        const selectedSiteId = state.site?.id || 0;
        const previousMode = isMatching();
        const previousFilters = {...state.matchingFilters};
        state.saving = true;
        $('season-save').disabled = true;
        setEditorEnabled(Boolean(selected()));
        seasonNotice('Saving season...');
        try {
            const response = await fetch(endpoint, {
                method: 'POST',
                cache: 'no-store',
                credentials: 'same-origin',
                headers: {'Content-Type': 'application/json', Accept: 'application/json'},
                body: JSON.stringify({
                    action: 'save-season',
                    csrf_token: $('csrf').value,
                    place_id: placeBefore.id,
                    season_version: state.seasonVersion,
                    season,
                }),
            });
            const result = await response.json();
            if (!response.ok || result.success !== true) {
                throw new Error(result.message || 'Season was not saved.');
            }
            seasonDialog.close();
            await loadPlace(placeBefore);
            if (previousMode) {
                state.matchingFilters = previousFilters;
                $('site').value = 'matching';
                await loadSelectedSite();
            }
            if (!state.place || Number(state.place.id) !== Number(placeBefore.id)) {
                throw new Error('Season saved, but Place data could not be reloaded.');
            }
            if (selectedSiteId && state.sites.some(x => Number(x.id) === Number(selectedSiteId))) {
                $('site').value = String(selectedSiteId);
                await loadSelectedSite();
                if (!state.sitePayload?.version) {
                    throw new Error('Season saved. Site pricing could not reload; refresh the page.');
                }
            }
            state.seasonId = state.seasons.find(x =>
                Number(x.id) === Number(result.season_id)
            )?.id ?? state.seasonId;
            renderSeasons();
            renderEditor();
            status('Season saved. Pricing and availability can now be edited here.');
        } catch (error) {
            seasonNotice('Unable to finish: ' + String(error.message || error));
            status('Season save needs attention: ' + String(error.message || error), true);
        } finally {
            state.saving = false;
            $('season-save').disabled = false;
            setEditorEnabled(Boolean(selected()));
        }
    });

    $('cancel').addEventListener('click', () => {
        if (isMatching() && state.place) {
            loadMatchingDrafts();
            status('Unsaved matching Site changes discarded.');
            return;
        }
        if (!state.site || !state.place) {
            $('place-search').value = '';
            state.place = null;
            resetSiteSelection();
            status('No pending changes.');
            return;
        }
        loadSelectedSite().then(() => status('Unsaved edits discarded; existing Site pricing reloaded.'));
    });
    // Matching Sites is a mode of the SAME editor, not a second pricing form.
    // The existing capacity, parking, utility and price controls are reused.
    const loadMatchingDrafts = () => {
        if (!isMatching()) return;
        const previousSeason = state.seasonId;
        const rule = matchingRule();
        state.site = null;
        state.sitePayload = null;
        state.drafts = new Map();
        state.baselines = new Map();
        for (const season of state.seasons) {
            const period = rule?.seasons?.find(p =>
                Number(p.season_id) === Number(season.id));
            const extra = rule?.vehicle_seasons?.find(p =>
                Number(p.season_id) === Number(season.id));
            const values = {
                weekday: period?.price ?? '',
                weekend: period?.weekend_price ?? '',
                holiday: period?.holiday_price ?? '',
                vehicle: extra?.price ?? '',
                group: '',
                availability: '',
                start: season.start,
                end: season.end,
            };
            state.drafts.set(String(season.id), {...values});
            state.baselines.set(String(season.id), {...values});
        }
        state.seasonId = state.seasons.some(s =>
            String(s.id) === String(previousSeason))
            ? previousSeason : state.seasons[0]?.id ?? null;
        updateSegments('[data-equipment]', state.matchingFilters.equipment);
        updateSegments('[data-capacity]', state.matchingFilters.capacity);
        updateSegments('[data-layout]', state.matchingFilters.layout);
        updateSegments('[data-utility]', state.matchingFilters.utility);
        setSiteSummary();
        renderSeasons();
        renderEditor();
    };

    const refreshMatchingCount = async () => {
        const request = ++state.groupPreviewSeq;
        state.matchingCount = 0;
        state.matchingUnknown = 0;
        syncSaveButton();
        if (!state.place || !isMatching()) {
            $('matching-count').textContent = '';
            return;
        }
        $('matching-count').textContent = 'Checking matching Sites...';
        try {
            const result = await api({
                ajax: 'group-preview',
                place_id: state.place.id,
                category: state.matchingFilters.capacity,
                hookups: state.matchingFilters.utility,
                layout: state.matchingFilters.layout,
                site_type: state.matchingFilters.equipment,
            });
            if (request !== state.groupPreviewSeq || !isMatching()) return;
            state.matchingCount = Number(result.matched_count) || 0;
            state.matchingUnknown = Number(result.uncertain_count) || 0;
            $('matching-count').textContent =
                state.matchingCount + ' Sites match'
                + (state.matchingUnknown
                    ? '; ' + state.matchingUnknown + ' missing attributes' : '');
            syncSaveButton();
        } catch (error) {
            if (request !== state.groupPreviewSeq) return;
            $('matching-count').textContent = 'Match unavailable';
            status(error.message, true);
            syncSaveButton();
        }
    };

    root.querySelectorAll('[data-capacity], [data-layout], [data-utility], [data-equipment]')
        .forEach(button => {
            button.addEventListener('click', () => {
                if (!isMatching() || !state.place || state.saving) return;
                const field = button.dataset.capacity !== undefined ? 'capacity'
                    : button.dataset.layout !== undefined ? 'layout'
                    : button.dataset.equipment !== undefined ? 'equipment' : 'utility';
                const chosen = button.dataset[field];
                if (changesForSave().length && !window.confirm(
                    'Changing the matching filters will discard unsaved prices and availability. Continue?'
                )) return;
                state.matchingFilters[field] =
                    state.matchingFilters[field] === chosen ? '' : chosen;
                loadMatchingDrafts();
                refreshMatchingCount();
                status('Edit the rates below to price the matching Sites.'
                    + ' Click an availability button only if you want to change those Site statuses.');
            });
        });

    const saveMatchingRates = async changes => {
        if (!state.place || !isMatching() || state.matchingCount < 1
            || !state.groupVersion) return;
        const statuses = changes.filter(x => x.availability);
        if (statuses.length && !window.confirm(
            'Apply the selected availability status to ' + state.matchingCount
            + ' matching Sites in ' + statuses.length
            + ' season(s)? This will replace those Sites’ current seasonal statuses.'
        )) return;

        const placeBefore = {...state.place};
        const filters = {...state.matchingFilters};
        const chosenSeason = state.seasonId;
        let version = state.groupVersion;
        let completed = 0;
        state.saving = true;
        $('place-search').disabled = true;
        $('site').disabled = true;
        setEditorEnabled(Boolean(selected()));
        try {
            for (const change of changes) {
                const draft = state.drafts.get(String(change.season_id));
                if (!draft) continue;
                const rates = {};
                for (const key of ['weekday', 'weekend', 'holiday', 'vehicle']) {
                    const value = draft[key];
                    if (value !== '' && (value == null
                        || !Number.isFinite(Number(value)) || Number(value) < 0
                        || Number(value) > 999999.99)) {
                        throw new Error('Invalid ' + key + ' amount in season #' + change.season_id);
                    }
                    rates[key] = value === '' || value == null ? '' : Number(value).toFixed(2);
                }
                status('Saving matching Site rates for season ' + change.season_id + '...');
                const response = await fetch(endpoint, {
                    method: 'POST', credentials: 'same-origin',
                    cache: 'no-store',
                    headers: {'Content-Type': 'application/json', Accept: 'application/json'},
                    body: JSON.stringify({
                        action: 'save-group',
                        csrf_token: $('csrf').value,
                        place_id: placeBefore.id,
                        group_version: version,
                        group: {
                            category: filters.capacity,
                            hookups: filters.utility,
                            layout: filters.layout,
                            site_type: filters.equipment,
                            season_id: Number(change.season_id),
                            rates,
                            apply_availability: Boolean(change.availability),
                            availability: change.availability || '',
                        },
                    }),
                });
                const data = await response.json();
                if (!response.ok || data.success !== true) {
                    throw new Error(data.message || 'Matching Site rates were not saved.');
                }
                version = data.version;
                completed++;
                // The next season save uses the returned version, preventing
                // an earlier save from being mistakenly treated as a conflict.
            }
            await loadPlace(placeBefore);
            state.matchingFilters = filters;
            $('site').value = 'matching';
            await loadSelectedSite();
            state.seasonId = chosenSeason;
            renderSeasons();
            renderEditor();
            status('Saved matching Site rates for ' + completed
                + ' season(s), covering ' + state.matchingCount
                + ' Sites. Individual Site overrides remain unchanged.');
        } catch (error) {
            status('Saved ' + completed + ' season(s). '
                + 'Remaining changes were not saved: ' + String(error.message || error), true);
        } finally {
            state.saving = false;
            $('place-search').disabled = false;
            $('site').disabled = !state.sites.length;
            setEditorEnabled(Boolean(selected()));
        }
    };

    // One Place-wide holiday calendar; each Site's holiday amount remains
    // independent. This is the sole holiday date editing workflow.
    const holidayDialog = $('holiday-dialog');
    const holidayRows = $('holiday-rows');
    const holidayStatus = message => {
        $('holiday-status').textContent = message;
    };
    const namedRowsBefore = new Map();
    const namedChoices = [...$('calendar-events').querySelectorAll('[data-calendar-event]')];
    const syncNamedChoices = () => {
        const selected = new Set([...holidayRows.querySelectorAll('[data-calendar-event]')].map(row=>row.dataset.calendarEvent));
        for (const check of namedChoices) check.checked = selected.has(check.dataset.calendarEvent);
    };
    const addHolidayRow = (item = {}) => {
        const row = document.createElement('div');
        row.className = 'cpr-holiday-row';
        row.dataset.holidayId = String(item.id || '');
        if (item.calendar_event && calendarEventCatalog[item.calendar_event]) {
            const event = calendarEventCatalog[item.calendar_event];
            row.dataset.calendarEvent = item.calendar_event;
            row.classList.add('cpr-named-holiday-row');
            const words = document.createElement('span');
            const name = document.createElement('strong');
            const date = document.createElement('small');
            const label = document.createElement('label');
            const observed = document.createElement('input');
            observed.type = 'checkbox';
            observed.dataset.holidayField = 'calendar_observed';
            observed.checked = Boolean(item.calendar_observed);
            label.append(observed,document.createTextNode(' Federal observed date'));
            label.hidden = event.kind !== 'federal';
            const update = () => {
                name.textContent = event.name;
                date.textContent = holidayDateLabel({calendar_event:item.calendar_event,calendar_observed:observed.checked});
            };
            observed.addEventListener('change',update);
            update();
            words.append(name,date);
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'cpr-ghost';
            remove.textContent = 'Remove';
            remove.addEventListener('click',()=>{row.remove();syncNamedChoices();});
            row.append(words,label,remove);
            holidayRows.append(row);
            syncNamedChoices();
            return row;
        }

        const fields = [
            ['Name', 'name', 'Thanksgiving', String(item.name || '')],
            ['Start', 'start', item.recurring ? 'MM-DD' : 'YYYY-MM-DD', String(item.start || '')],
            ['End', 'end', item.recurring ? 'MM-DD' : 'YYYY-MM-DD', String(item.end || '')],
        ];
        for (const [label, key, placeholder, value] of fields) {
            const container = document.createElement('label');
            const title = document.createElement('span');
            title.textContent = label;
            const input = document.createElement('input');
            input.type = 'text';
            input.dataset.holidayField = key;
            input.maxLength = key === 'name' ? 100 : 10;
            input.placeholder = placeholder;
            input.value = value;
            container.append(title, input);
            row.append(container);
        }
        const recurring = document.createElement('label');
        recurring.className = 'cpr-holiday-recurring';
        const check = document.createElement('input');
        check.type = 'checkbox';
        check.dataset.holidayField = 'recurring';
        check.checked = Boolean(item.recurring);
        check.addEventListener('change', () => {
            row.querySelector('[data-holiday-field="start"]').placeholder =
                check.checked ? 'MM-DD' : 'YYYY-MM-DD';
            row.querySelector('[data-holiday-field="end"]').placeholder =
                check.checked ? 'MM-DD' : 'YYYY-MM-DD';
        });
        const checkLabel = document.createElement('span');
        checkLabel.textContent = 'Repeats yearly';
        recurring.append(check, checkLabel);
        row.append(recurring);
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'cpr-ghost';
        remove.textContent = 'Remove';
        remove.setAttribute('aria-label', 'Remove holiday dates');
        remove.addEventListener('click', () => row.remove());
        row.append(remove);
        holidayRows.append(row);
        return row;
    };

    const openHolidayDialog = (id = null) => {
        if (!state.place || state.saving || !(state.sitePayload?.version || state.groupVersion)) return;
        if (changesForSave().length || bulkDirty() || profileDirty() || reportDirty()) {
            status('Save or cancel unsaved changes before editing Place holiday dates.', true);
            return;
        }
        holidayRows.replaceChildren();
        namedRowsBefore.clear();
        let selectedRow = null;
        for (const entry of calendarEntries([], calendarHolidays(), calendarToday(), calendarEventCatalog)) {
            if (entry.item.calendar_event) namedRowsBefore.set(entry.item.calendar_event,entry.item);
            const row = addHolidayRow(entry.item);
            if (id !== null && String(entry.item.id) === String(id)) selectedRow = row;
        }
        syncNamedChoices();
        $('calendar-events').open = !holidayRows.childElementCount;
        holidayStatus('Use YYYY-MM-DD for specific dates, or MM-DD with Repeats yearly.');
        holidayDialog.showModal();
        if (selectedRow) selectedRow.querySelector('[data-holiday-field="name"],button')?.focus();
    };
    $('manage-holidays').addEventListener('click', () => openHolidayDialog());
    $('holiday-add').addEventListener('click', () => addHolidayRow());
    for (const check of namedChoices) check.addEventListener('change',()=>{
        const id = check.dataset.calendarEvent;
        if (check.checked) {
            if (![...holidayRows.querySelectorAll('[data-calendar-event]')].some(row=>row.dataset.calendarEvent===id))
                addHolidayRow(namedRowsBefore.get(id) || {calendar_event:id});
        } else {
            for (const row of holidayRows.querySelectorAll('[data-calendar-event]')) if (row.dataset.calendarEvent===id) {
                namedRowsBefore.set(id,{id:row.dataset.holidayId,calendar_event:id,calendar_observed:row.querySelector('[data-holiday-field="calendar_observed"]').checked});
                row.remove();
            }
        }
        syncNamedChoices();
    });
    $('holiday-cancel').addEventListener('click', () => holidayDialog.close());
    $('holiday-save').addEventListener('click', async () => {
        if (!state.place || state.saving || !(state.sitePayload?.version || state.groupVersion)) return;
        const holidaySiteId = state.sitePayload?.version && state.site ? state.site.id : 0;
        const holidayVersion = holidaySiteId ? state.sitePayload.version : state.groupVersion;
        const placeBefore = {...state.place};
        const choiceBefore = $('site').value;
        const seasonBefore = state.seasonId;
        const filtersBefore = {...state.matchingFilters};
        const holidays = [];
        for (const row of holidayRows.querySelectorAll('.cpr-holiday-row')) {
            const field = name => row.querySelector('[data-holiday-field="' + name + '"]');
            if (row.dataset.calendarEvent) {
                const id = row.dataset.calendarEvent;
                holidays.push({id:row.dataset.holidayId || '',name:calendarEventCatalog[id].name,
                    calendar_event:id,calendar_observed:field('calendar_observed').checked});
                continue;
            }
            const name = field('name').value.trim();
            const start = field('start').value.trim();
            const end = field('end').value.trim();
            const recurring = field('recurring').checked;
            const format = recurring ? /^\d{2}-\d{2}$/ : /^\d{4}-\d{2}-\d{2}$/;
            if (!name || !format.test(start) || !format.test(end)) {
                holidayStatus('Enter each holiday name and valid start/end dates.');
                return;
            }
            holidays.push({
                id: row.dataset.holidayId || '',
                name, start, end, recurring,
            });
        }
        const saveButton = $('holiday-save');
        saveButton.disabled = true;
        holidayStatus('Saving holiday dates to this Place...');
        try {
            const response = await fetch(endpoint, {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: {'Content-Type': 'application/json', Accept: 'application/json'},
                body: JSON.stringify({
                    action: 'save-holidays',
                    csrf_token: $('csrf').value,
                    place_id: state.place.id,
                    site_id: holidaySiteId,
                    version: holidayVersion,
                    holidays,
                }),
            });
            const data = await response.json();
            if (!response.ok || data.success !== true) {
                throw new Error(data.message || 'Holiday dates were not saved.');
            }
            await loadPlace(placeBefore);
            state.matchingFilters = filtersBefore;
            $('site').value = choiceBefore;
            await loadSelectedSite();
            if (state.seasons.some(season => String(season.id) === String(seasonBefore))) {
                state.seasonId = seasonBefore;
                renderSeasons();
                renderEditor();
            }
            holidayDialog.close();
            status('Saved ' + Number(data.holidays_saved) + ' holiday date period(s) for this Place.');
        } catch (error) {
            holidayStatus('Not saved: ' + String(error.message || 'Unexpected error.'));
        } finally {
            saveButton.disabled = false;
        }
    });

    $('report-save').addEventListener('click', async () => {
        if (!state.place || !state.reportFacts || !reportDirty() || state.reportSaving || state.profileSaving || state.saving) return;
        const changes = reportChanges();
        for (const [key, answer] of Object.entries(changes)) {
            if (answer.state === 'answered' && (answer.value === null || answer.value === '')) {
                reportStatus('Choose an answer for ' + state.reportFacts.fields[key].label + '.', true);
                return;
            }
        }
        state.reportSaving = true;
        $('place-search').disabled = true;
        syncProfile();
        syncSaveButton();
        syncReportFacts();
        reportStatus('Saving shared Scout Report answers...');
        try {
            const response = await fetch(endpoint, {
                method:'POST', credentials:'same-origin', cache:'no-store',
                headers:{'Content-Type':'application/json', Accept:'application/json'},
                body:JSON.stringify({action: 'save-report-facts', csrf_token: $('csrf').value,
                    place_id:state.place.id, report_version:state.reportFacts.version, changes}),
            });
            const data = await response.json();
            if (!response.ok || data.success !== true || !data.report_facts) throw new Error(data.message || 'Scout Report answers were not saved.');
            state.reportFacts = data.report_facts;
            state.reportDraft = cloneAnswers(data.report_facts.answers);
            renderReportFacts();
            reportStatus('Saved. These answers are now shared with Edit Place and the Scout Report.');
        } catch (error) {
            reportStatus(error.message, true);
        } finally {
            state.reportSaving = false;
            $('place-search').disabled = false;
            syncProfile();
            syncSaveButton();
            syncReportFacts();
        }
    });
    $('profile-save').addEventListener('click', async () => {
        if (!state.place || !state.profile?.editable || state.profileSaving || state.reportSaving || state.saving || !profileDirty()) return;
        if (changesForSave().length || bulkDirty()) {
            profileStatus('Save or cancel pending Site changes before saving Place pricing.', true);
            return;
        }
        const profile = readProfile();
        for (const unit of profileUnits) for (const bound of ['min','max']) {
            const field = $('profile-' + unit + '-' + bound);
            if (!field.validity.valid) { profileStatus('Enter valid amounts or leave them blank.', true); return; }
        }
        for (const unit of profileUnits) {
            const {min,max} = profile.ranges[unit];
            if (min !== null && max !== null && min > max) {
                profileStatus('Minimum cannot exceed maximum for ' + unit + ' pricing.', true); return;
            }
        }
        if (!$('profile-url').validity.valid) { profileStatus('Enter a valid source URL.', true); return; }
        const placeBefore = {...state.place};
        const choice = $('site').value;
        const filters = {...state.matchingFilters};
        const chosenSeason = state.seasonId;
        state.profileSaving = true;
        $('place-search').disabled = true;
        $('site').disabled = true;
        setEditorEnabled(Boolean(selected()));
        profileStatus('Saving Place pricing...');
        try {
            const response = await fetch(endpoint, {
                method: 'POST', credentials: 'same-origin', cache: 'no-store',
                headers: {'Content-Type':'application/json', Accept:'application/json'},
                body: JSON.stringify({action: 'save-profile', csrf_token: $('csrf').value,
                    place_id: placeBefore.id, profile_version: state.profile.version, profile}),
            });
            const data = await response.json();
            if (!response.ok || data.success !== true) throw new Error(data.message || 'Place pricing was not saved.');
            // Refresh all rate revision tokens after the shared document changes.
            await loadPlace(placeBefore);
            if (!state.profile) throw new Error('Saved, but could not reload. Refresh this page before editing again.');
            if (choice && Array.from($('site').options).some(option => option.value === choice)) {
                state.matchingFilters = filters;
                $('site').value = choice;
                await loadSelectedSite();
                if (chosenSeason) state.seasonId = chosenSeason;
                renderSeasons();
                renderEditor();
            }
            profileStatus('Place pricing saved.');
        } catch (error) {
            profileStatus(error.message, true);
        } finally {
            state.profileSaving = false;
            $('place-search').disabled = false;
            $('site').disabled = !state.sites.length;
            setEditorEnabled(Boolean(selected()));
        }
    });
    $('save').addEventListener('click', async () => {
        if (state.profileSaving || state.reportSaving || profileDirty()) return;
        const changes = changesForSave();
        if (isMatching()) {
            if (changes.length && !state.saving) {
                await saveMatchingRates(changes);
            }
            return;
        }
        if (!state.place || !state.site || !state.sitePayload?.version
            || !changes.length || state.saving) return;
        for (const change of changes) {
            if (!change.rates) continue;
            for (const [key, value] of Object.entries(change.rates)) {
                if (value === '') continue;
                if (!Number.isFinite(Number(value)) || Number(value) < 0
                    || Number(value) > 999999.99) {
                    status('Enter a valid ' + key + ' rate between $0 and $999,999.99.', true);
                    return;
                }
            }
        }
        state.saving = true;
        $('place-search').disabled = true;
        $('site').disabled = true;
        syncSaveButton();
        setEditorEnabled(Boolean(selected()));
        status('Saving ' + changes.length + ' season' +
            (changes.length === 1 ? '' : 's') + ' for ' + state.site.label + '...');
        try {
            const response = await fetch(endpoint, {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json'
                },
                body: JSON.stringify({
                    action: 'save',
                    csrf_token: $('csrf').value,
                    place_id: state.place.id,
                    site_id: state.site.id,
                    version: state.sitePayload.version,
                    changes,
                })
            });
            const data = await response.json();
            if (!response.ok || data.success !== true) {
                throw new Error(data.message || 'Pricing save was not confirmed.');
            }
            await loadSelectedSite();
            if (state.site && state.sitePayload) state.site.picker_rates = state.sitePayload.rates_by_season || {};
            await loadBulk();
            if (!state.sitePayload?.version) {
                throw new Error('The save completed, but the updated pricing could not be reloaded. Refresh before changing it again.');
            }
            status('Saved ' + Number(data.seasons_saved || 0) +
                ' season(s) for ' + state.site.label + '.');
        } catch (error) {
            status('Not saved: ' + String(error.message || 'Unknown error.'), true);
        } finally {
            state.saving = false;
            $('place-search').disabled = false;
            $('site').disabled = !state.sites.length;
            setEditorEnabled(Boolean(selected()));
        }
    });
    // Reservation requirements share the existing Place/Site picker and
    // calendars, but never modify the Site's rate or Scout Report answers.
    let ruleId = '', ruleSites = [];
    const ruleDialog = $('rule-dialog');
    const selectedIds = () => isMultiple() ? [...state.bulkIds].map(Number)
        : (state.site ? [Number(state.site.id)] : []);
    const fillRuleOptions = (node, items, chosen, label) => {
        node.replaceChildren();
        for (const item of items) {
            const opt = document.createElement('option');
            opt.value = String(item.id);
            opt.textContent = label(item);
            opt.selected = chosen.map(String).includes(opt.value);
            node.append(opt);
        }
    };
    const chosenOptions = node => [...node.selectedOptions].map(o => o.value);
    const ruleMessage = (message, error = false) => {
        $('rule-dialog-status').textContent = message;
        $('rule-dialog-status').dataset.error = error ? '1' : '0';
    };
    const ruleTargetLabel = ids => {
        const labels = ids.map(id => state.sites.find(s => Number(s.id) === Number(id))?.label || 'Site #' + id);
        return labels.length > 6 ? labels.slice(0,6).join(', ') + ' + ' + (labels.length-6) + ' more' : labels.join(', ');
    };
    const renderReservationRules = () => {
        const snapshot = state.reservationRules;
        $('reservation-rules').hidden = !state.place || !snapshot;
        $('rule-add').disabled = !snapshot?.editable;
        const list = $('reservation-rule-list');
        list.replaceChildren();
        if (!snapshot) return;
        if (!snapshot.editable) {
            list.textContent = 'Existing pricing needs review before reservation requirements can be edited.';
            return;
        }
        if (!snapshot.rules.length) list.textContent = 'No reservation requirements recorded.';
        snapshot.rules.forEach((rule,index) => {
            const row = document.createElement('div');
            row.className = 'cpr-season-choice';
            const words = document.createElement('span');
            const name = document.createElement('strong');
            name.textContent = rule.name;
            const description = document.createElement('small');
            description.textContent = snapshot.descriptions[index] || '';
            const scope = document.createElement('small');
            const seasons = rule.season_ids.map(id => state.allSeasons.find(s => Number(s.id) === id)?.name || 'Season #' + id);
            scope.textContent = (rule.site_ids.length ? ruleTargetLabel(rule.site_ids) : 'Entire Place')
                + ' · ' + (seasons.length ? seasons.join(', ') : 'All seasons');
            words.append(name,description,scope);
            if (rule.overrides?.length) {
                const override = document.createElement('small');
                override.textContent = 'Replaces: ' + rule.overrides.map(id => snapshot.rules.find(r => r.id === id)?.name || id).join(', ');
                words.append(override);
            }
            const edit = document.createElement('button');
            edit.type = 'button'; edit.className = 'cpr-ghost'; edit.textContent = 'Edit';
            edit.addEventListener('click', () => openReservationRule(rule));
            const remove = document.createElement('button');
            remove.type = 'button'; remove.className = 'cpr-ghost'; remove.textContent = 'Remove';
            remove.addEventListener('click', () => {
                if (!canEditReservationRule()) return;
                if (window.confirm('Remove reservation requirement "' + rule.name + '"?')) saveReservationRule({operation:'delete',id:rule.id});
            });
            row.append(words,edit,remove);
            list.append(row);
        });
    };
    const canEditReservationRule = () => {
        if (!state.place || !state.reservationRules?.editable || pickerBusy() || state.ruleSaving) return false;
        if (changesForSave().length || bulkDirty() || profileDirty() || reportDirty()) {
            $('rule-status').textContent = 'Save or discard your other changes first.';
            return false;
        }
        return true;
    };
    const syncRuleForm = () => {
        const when = $('rule-when').value;
        $('rule-weekdays').hidden = when !== 'weekdays';
        $('rule-holidays-wrap').hidden = when !== 'holiday';
        $('rule-dates').hidden = when !== 'dates';
        const conditional = when === 'holiday' && $('rule-holiday-block').value !== '';
        $('rule-holiday-block-wrap').hidden = when !== 'holiday';
        $('rule-holiday-block-help').hidden = !conditional;
        $('rule-trigger-wrap').hidden = when === 'always' || conditional;
        $('rule-together-wrap').hidden = when === 'always' || conditional;
        const fmt = $('rule-recurring').checked ? 'MM-DD' : 'YYYY-MM-DD';
        $('rule-start').placeholder = $('rule-end').placeholder = fmt;
        $('rule-start').maxLength = $('rule-end').maxLength = $('rule-recurring').checked ? 5 : 10;
        $('rule-use-selection').hidden = $('rule-scope').value !== 'selected' || !selectedIds().length;
        $('rule-site-summary').textContent = $('rule-scope').value === 'place' ? ''
            : (ruleSites.length ? ruleTargetLabel(ruleSites) : 'Select Sites using the existing Site picker first.');
    };
    const openReservationRule = rule => {
        if (!canEditReservationRule()) return;
        ruleId = rule?.id || '';
        ruleSites = rule ? [...rule.site_ids] : selectedIds();
        $('rule-name').value = rule?.name || '';
        $('rule-scope').value = ruleSites.length ? 'selected' : 'place';
        fillRuleOptions($('rule-seasons'),state.allSeasons.filter(s=>s.active || rule?.season_ids.includes(Number(s.id))),rule?.season_ids || [],s=>s.name + (s.active?'':' (archived)'));
        fillRuleOptions($('rule-holidays'),state.pricingHolidays,rule?.holiday_ids || [],h=>h.name + ' · ' + holidayDateLabel(h));
        $('rule-when').value = rule?.when || 'always';
        $('rule-trigger').value = rule?.trigger || 'any_night';
        $('rule-together').checked = Boolean(rule?.require_together);
        $('rule-holiday-block').value = rule?.holiday_block || '';
        $('rule-effective-from').value = rule?.effective_from || '';
        $('rule-effective-through').value = rule?.effective_through || '';
        for (const day of $('rule-weekdays').querySelectorAll('input')) day.checked = Boolean(rule?.weekdays.includes(Number(day.value)));
        $('rule-minimum').value = rule?.minimum_nights ?? '';
        $('rule-recurring').checked = Boolean(rule?.period?.recurring);
        $('rule-start').value = rule?.period?.start || '';
        $('rule-end').value = rule?.period?.end || '';
        fillRuleOptions($('rule-overrides'),state.reservationRules.rules.filter(r=>r.id!==ruleId),rule?.overrides || [],r=>r.name + ' · ' + (r.site_ids.length ? ruleTargetLabel(r.site_ids) : 'Entire Place'));
        $('rule-notes').value = rule?.notes || '';
        $('rule-source').value = rule?.source_url || '';
        $('rule-verified').value = rule?.verified_on || '';
        ruleMessage('');
        syncRuleForm();
        ruleDialog.showModal();
    };
    const saveReservationRule = async change => {
        if (state.ruleSaving || !state.place || !state.reservationRules?.editable) return;
        const placeBefore = {...state.place};
        const choiceBefore = $('site').value;
        const seasonBefore = state.seasonId;
        const bulkBefore = [...state.bulkIds];
        const filtersBefore = {...state.matchingFilters};
        state.ruleSaving = true;
        $('rule-save').disabled = $('rule-cancel').disabled = true;
        $('rule-add').disabled = true;
        $('place-search').disabled = true;
        syncBulk();
        let saved = false;
        try {
            const response = await fetch(endpoint,{
                method:'POST',credentials:'same-origin',cache:'no-store',
                headers:{'Content-Type':'application/json',Accept:'application/json'},
                body:JSON.stringify({action:'save-reservation-rule',csrf_token:$('csrf').value,
                    place_id:placeBefore.id,rule_version:state.reservationRules.version,change})
            });
            const data = await response.json();
            if (!response.ok || data.success !== true) throw new Error(data.message || 'Reservation requirement was not saved.');
            saved = true;
            if (ruleDialog.open) ruleDialog.close();
            await loadPlace(placeBefore);
            if (!state.place || !state.reservationRules) throw new Error('Refresh the page to reload the saved requirement.');
            state.matchingFilters = filtersBefore;
            if (state.seasons.some(s=>String(s.id)===String(seasonBefore))) {
                state.seasonId = seasonBefore;
                $('bulk-season').value = String(seasonBefore);
            }
            if (choiceBefore && [...$('site').options].some(o=>o.value===choiceBefore)) {
                $('site').value = choiceBefore;
                await loadSelectedSite();
            }
            await loadBulk();
            if (isMultiple()) {
                state.bulkIds = new Set(bulkBefore.filter(bulkEligible));
                renderBulkSites();
            }
            renderSeasons();
            renderEditor();
            $('rule-status').textContent = change.operation === 'delete' ? 'Requirement removed.' : 'Requirement saved.';
        } catch (error) {
            const message = (saved ? 'Saved, but reload failed: ' : 'Not saved: ') + error.message;
            if (ruleDialog.open) ruleMessage(message,true); else $('rule-status').textContent = message;
        } finally {
            state.ruleSaving = false;
            $('rule-save').disabled = $('rule-cancel').disabled = false;
            $('rule-add').disabled = !state.reservationRules?.editable;
            $('place-search').disabled = false;
            syncBulk();
        }
    };
    $('rule-add').addEventListener('click', () => openReservationRule(null));
    for (const id of ['rule-when','rule-scope','rule-recurring','rule-holiday-block']) $(id).addEventListener('change',syncRuleForm);
    $('rule-use-selection').addEventListener('click',()=>{ ruleSites = selectedIds(); syncRuleForm(); });
    $('rule-cancel').addEventListener('click',()=>ruleDialog.close());
    ruleDialog.addEventListener('cancel',event=>{ if(state.ruleSaving) event.preventDefault(); });
    $('rule-form').addEventListener('submit',event=>{
        event.preventDefault();
        if (state.ruleSaving) return;
        const when = $('rule-when').value;
        const sites = $('rule-scope').value === 'selected' ? ruleSites : [];
        if ($('rule-scope').value === 'selected' && !sites.length) { ruleMessage('Select Sites before adding a Site-specific rule.',true); return; }
        const holidayBlock = when === 'holiday' ? $('rule-holiday-block').value : '';
        const rule = {
            name:$('rule-name').value.trim(),site_ids:sites,
            season_ids:chosenOptions($('rule-seasons')).map(Number),when,
            trigger:when==='always'||holidayBlock?'any_night':$('rule-trigger').value,
            weekdays:when==='weekdays'?[...$('rule-weekdays').querySelectorAll('input:checked')].map(n=>Number(n.value)):[],
            holiday_ids:when==='holiday'?chosenOptions($('rule-holidays')):[],
            period:when==='dates'?{start:$('rule-start').value.trim(),end:$('rule-end').value.trim(),recurring:$('rule-recurring').checked}:null,
            require_together:Boolean(holidayBlock)||(when!=='always' && $('rule-together').checked),
            holiday_block:holidayBlock,
            effective_from:$('rule-effective-from').value,
            effective_through:$('rule-effective-through').value,
            minimum_nights:$('rule-minimum').value===''?null:Number($('rule-minimum').value),
            overrides:chosenOptions($('rule-overrides')),
            notes:$('rule-notes').value,source_url:$('rule-source').value.trim(),verified_on:$('rule-verified').value
        };
        saveReservationRule({operation:'save',id:ruleId,rule});
    });

    // Group-size schedules use the same picker, revision and save endpoint.
    const occupancyDialog = $('occupancy-dialog');
    let occupancyRow = null, occupancyIds = [], occupancyConvert = false, extendedFlat = false, occupancyRenderKey = '';
    const extendedUnits = ['week','month','stay','season'];
    const occupancyUnitLabels = {night:'night',day:'day',week:'week',month:'month',stay:'stay',season:'season'};
    const occupancyScheduleKeys = ['price','weekend_price','holiday_price'];
    const occupancyScheduleLabels = ['Base rate','Weekend rate','Holiday rate'];
    const occupancyLabel = (tag, message) => {
        const node = document.createElement(tag);
        node.textContent = message;
        return node;
    };
    const occupancyMessage = (message,error=false) => {
        $('occupancy-dialog-status').textContent=message;
        $('occupancy-dialog-status').dataset.error=error?'1':'0';
    };
    const occupancyButton = (label,action) => {
        const b=occupancyLabel('button',label);
        b.type='button'; b.className='cpr-ghost'; b.addEventListener('click',action);
        return b;
    };
    const renderOccupancyPricing = () => {
        if (!occupancyDialog) return;
        const snapshot=state.occupancyPricing;
        $('occupancy-pricing').hidden=!state.place || !snapshot;
        $('occupancy-add').disabled=!snapshot?.editable;
        if ($('extended-add')) $('extended-add').disabled=!snapshot?.editable;
        const selected=selectedIds();
        const renderKey=JSON.stringify([state.place?.id,snapshot?.version,snapshot?.editable,selected]);
        if(renderKey===occupancyRenderKey) return;
        occupancyRenderKey=renderKey;
        const list=$('occupancy-list');
        list.replaceChildren();
        const extendedList=$('extended-list');
        if (extendedList) extendedList.replaceChildren();
        if (!snapshot) return;
        if (!snapshot.editable) { list.textContent='Switch to valid Detailed pricing to edit exact rates.'; return; }
        if (extendedList) {
            for (const row of snapshot.extended || []) {
                const card=document.createElement('div'); card.className='cpr-season-choice';
                const words=document.createElement('span');
                words.append(occupancyLabel('strong',row.name),occupancyLabel('small',(row.match.site_ids.length?ruleTargetLabel(row.match.site_ids):'Entire Place')+' · '+money(row.price)+' / '+row.unit));
                card.append(words,occupancyButton('Edit',()=>openOccupancy(row,false,true)),occupancyButton('Remove',()=>{
                    if(occupancyCanEdit() && window.confirm('Remove this extended-stay rate?')) saveOccupancy({operation:'delete',id:row.id,extended_flat:true});
                }));
                extendedList.append(card);
            }
            if(!extendedList.childElementCount) extendedList.append(occupancyLabel('p','No flat extended-stay rates recorded.'));
        }
        if (!snapshot.rows.length) list.append(occupancyLabel('p','No group-size rates recorded.'));
        for (const row of snapshot.rows) {
            const card=document.createElement('div'); card.className='cpr-season-choice';
            const words=document.createElement('span');
            words.append(occupancyLabel('strong',row.name),occupancyLabel('small',ruleTargetLabel(row.match.site_ids)));
            for(const tier of row.occupancy_tiers) {
                const bounds=tier.min_people+' to '+(tier.max_people??'Site capacity');
                words.append(occupancyLabel('small',bounds+' people · '+money(tier.price)+' / '+row.unit));
            }
            card.append(words,occupancyButton('Edit',()=>openOccupancy(row)),occupancyButton('Remove',()=>{
                if (occupancyCanEdit() && window.confirm('Remove these group-size rates? Inherited rates may apply again.')) {
                    saveOccupancy({operation:'delete',id:row.id});
                }
            }));
            list.append(card);
        }
        // Explicitly offer existing flat rows for conversion. No rate is
        // converted until the user saves the complete tier schedule.
        for (const row of (snapshot.convertible || []).filter(r=>selected.length && r.match.site_ids.length===selected.length && r.match.site_ids.every(id=>selected.includes(Number(id))))) {
            const card=document.createElement('div'); card.className='cpr-season-choice';
            const words=document.createElement('span');
            words.append(occupancyLabel('strong',row.name || 'Flat rate'),occupancyLabel('small',ruleTargetLabel(row.match.site_ids)+' · Per '+row.unit));
            card.append(words,occupancyButton('Convert to group-size rates',()=>openOccupancy(row,true)));
            list.append(card);
        }
    };
    const occupancyCanEdit = () => {
        if (!state.occupancyPricing?.editable || pickerBusy()) return false;
        if (changesForSave().length || bulkDirty() || profileDirty() || reportDirty()) {
            $('occupancy-status').textContent='Save or discard your other changes first.';
            return false;
        }
        return true;
    };
    const occupancyField = (label,type,value,min,max,step) => {
        const wrap=occupancyLabel('label',label);
        const node=document.createElement('input');
        node.type=type; node.value=value??'';
        if (min!==undefined) node.min=String(min);
        if (max!==undefined) node.max=String(max);
        if (step!==undefined) node.step=String(step);
        if (type==='number') node.inputMode=step===1?'numeric':'decimal';
        wrap.append(node); return {wrap,node};
    };
    const makeOccupancySchedule = (parent,values={}) => {
        const grid=document.createElement('div'); grid.className='cpr-report-grid';
        const fields={};
        occupancyScheduleKeys.forEach((key,index)=>{
            const {wrap,node}=occupancyField(occupancyScheduleLabels[index],'number',values[key],0,999999.99,.01);
            fields[key]=node; grid.append(wrap);
        });
        parent.append(grid);
        return ()=>Object.fromEntries(occupancyScheduleKeys.map(key=>[key,fields[key].value===''?null:Number(fields[key].value)]));
    };
    const occupancyReaders=new Map();
    const occupancyTier = (value={}) => {
        const card=document.createElement('fieldset');
        const legend=occupancyLabel('legend','Group-size tier');
        const min=occupancyField('From people','number',value.min_people??1,1,100000,1);
        const max=occupancyField('Through people (blank = Site capacity)','number',value.max_people,1,100000,1);
        min.node.required=true;
        if (extendedFlat) card.append(occupancyLabel('legend','Published rate')); else card.append(legend,min.wrap,max.wrap);
        const readBase=makeOccupancySchedule(card,value);
        const extras=document.createElement('details');
        extras.append(occupancyLabel('summary','Season and holiday rates'));
        const holidayFields={};
        for(const holiday of state.pricingHolidays) {
            const {wrap,node}=occupancyField(holiday.name+' rate','number',value.holiday_prices?.[holiday.id],0,999999.99,.01);
            holidayFields[holiday.id]=node;
            extras.append(wrap);
        }
        const periods=document.createElement('div'); extras.append(periods);
        const seasonReaders=new Map();
        const addPeriod=period=>{
            const section=document.createElement('fieldset');
            const season=state.allSeasons.find(s=>Number(s.id)===Number(period.season_id));
            section.append(occupancyLabel('legend',season?.name || (period.season_id?'Season #'+period.season_id:(period.name||'Date-specific rate')+' · '+period.start+' to '+period.end)));
            const read=makeOccupancySchedule(section,period);
            const key=period.season_id!=null?'season:'+period.season_id:'dates:'+JSON.stringify([period.start,period.end,period.recurring,period.name]);
            if(seasonReaders.has(key)) return;
            seasonReaders.set(key,()=>({...period,...read()}));
            section.append(occupancyButton('Remove season rate',()=>{seasonReaders.delete(key);section.remove();}));
            periods.append(section);
        };
        for(const period of value.seasons||[]) addPeriod(period);
        const seasonSelect=document.createElement('select');
        fillRuleOptions(seasonSelect,state.allSeasons.filter(s=>s.active),[],s=>s.name);
        extras.append(seasonSelect,occupancyButton('Add season rate',()=>{
            if(seasonSelect.value) addPeriod({season_id:Number(seasonSelect.value)});
        }));
        card.append(extras);
        const read=()=>({
            min_people:Number(min.node.value),max_people:max.node.value===''?null:Number(max.node.value),...readBase(),
            holiday_prices:Object.fromEntries(Object.entries(holidayFields).filter(([,n])=>n.value!=='').map(([id,n])=>[id,Number(n.value)])),
            seasons:[...seasonReaders.values()].map(fn=>fn())
        });
        occupancyReaders.set(card,read);
        if(!extendedFlat) card.append(occupancyButton('Remove tier',()=>{occupancyReaders.delete(card);card.remove();}));
        $('occupancy-tiers').append(card);
    };
    const syncOccupancySites=()=>{
        const entire=extendedFlat && $('extended-scope')?.value==='place';
        $('occupancy-sites').textContent=entire?'Entire Place':(occupancyIds.length?ruleTargetLabel(occupancyIds):'Select Sites in the existing Site picker.');
        $('occupancy-use-selection').hidden=entire || occupancyConvert || !selectedIds().length;
    };
    const syncStayTerms=(terms=null)=>{
        if(!$('stay-terms')) return;
        const unit=$('occupancy-unit').value;
        const enabled=extendedUnits.includes(unit);
        $('stay-terms').hidden=!enabled;
        $('stay-terms').disabled=!enabled;
        if(!enabled) { $('stay-period').required=false; return; }
        const basis=$('stay-basis');
        const choices={week:['unknown','fixed_nights'],month:['unknown','fixed_nights','calendar_month'],stay:['unknown','fixed_nights','whole_stay'],season:['unknown','whole_season']}[unit];
        const labels={unknown:'Not reported',fixed_nights:'Fixed number of nights',calendar_month:'Calendar month',whole_stay:'Entire stay',whole_season:'Entire season'};
        const prior=terms?.billing_basis ?? basis.value;
        basis.replaceChildren();
        for(const value of choices) {const opt=occupancyLabel('option',labels[value]);opt.value=value;basis.append(opt);}
        basis.value=choices.includes(prior)?prior:'unknown';
        if(terms) { $('stay-period').value=terms.period_nights??''; $('stay-min').value=terms.min_nights??''; $('stay-max').value=terms.max_nights??''; }
        const fixed=basis.value==='fixed_nights';
        $('stay-period-wrap').hidden=!fixed;
        $('stay-period').required=fixed;
        $('stay-period').disabled=!fixed;
        if(fixed && unit==='week') $('stay-period').value=7;
        $('stay-period').readOnly=unit==='week';
    };
    const readStayTerms=()=>{
        if(!$('stay-terms') || !extendedUnits.includes($('occupancy-unit').value)) return undefined;
        const basis=$('stay-basis').value;
        const number=id=>$(id).value===''?null:Number($(id).value);
        return {billing_basis:basis,period_nights:basis==='fixed_nights'?number('stay-period'):null,min_nights:number('stay-min'),max_nights:number('stay-max')};
    };
    const openOccupancy=(row=null,convert=false,extended=false)=>{
        if(!occupancyCanEdit()) return;
        occupancyRow=row; occupancyConvert=convert; extendedFlat=extended;
        occupancyIds=row?[...row.match.site_ids]:selectedIds();
        if(!extended && !occupancyIds.length) { $('occupancy-status').textContent='Select at least one Site first.'; return; }
        if($('extended-scope-wrap')) { $('extended-scope-wrap').hidden=!extended; $('extended-scope').value=occupancyIds.length?'selected':'place'; }
        $('occupancy-title').textContent=extended?'Extended-stay pricing':'Group-size pricing';
        $('occupancy-add-tier').hidden=extended;
        $('occupancy-save').textContent=extended?'Save extended-stay rate':'Save group-size rates';
        if(convert && !window.confirm('Convert this flat rate to group-size tiers? Its existing schedule will be copied into the first tier. Changes take effect only when you save.')) return;
        $('occupancy-name').value=row?.name||(extended?'Extended-stay rate':'Group-size rate');
        for(const opt of $('occupancy-unit').options) opt.disabled=extended&&!extendedUnits.includes(opt.value);
        $('occupancy-unit').value=row?.unit||(extended?'week':(state.site?.rate_unit==='day'?'day':'night'));
        syncStayTerms(row?.stay_terms || {billing_basis:'unknown',period_nights:null,min_nights:null,max_nights:null});
        $('occupancy-unit').disabled=convert;
        $('occupancy-notes').value=row?.notes||'';
        $('occupancy-source').value=row?.source_url||'';
        $('occupancy-verified').value=row?.verified_on||'';
        $('occupancy-tiers').replaceChildren(); occupancyReaders.clear();
        const tiers=extended?[row||{}]:convert?[{min_people:1,max_people:null,...Object.fromEntries(['price','weekend_price','holiday_price','holiday_prices','seasons'].map(k=>[k,row[k]]))}]:row?.occupancy_tiers||[{min_people:1,max_people:null}];
        tiers.forEach(occupancyTier);
        syncOccupancySites(); occupancyMessage(''); occupancyDialog.showModal();
    };
    const saveOccupancy=async change=>{
        if (!occupancyCanEdit()) return;
        const placeBefore={...state.place},choiceBefore=$('site').value,seasonBefore=state.seasonId;
        const bulkBefore=[...state.bulkIds],filtersBefore={...state.matchingFilters};
        state.ruleSaving=true;
        $('occupancy-save').disabled=$('occupancy-cancel').disabled=true;
        $('place-search').disabled=true; syncBulk();
        let saved=false;
        try {
            const response=await fetch(endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',
                headers:{'Content-Type':'application/json',Accept:'application/json'},
                body:JSON.stringify({action:'save-occupancy-pricing',csrf_token:$('csrf').value,
                    place_id:placeBefore.id,occupancy_version:state.occupancyPricing.version,change})});
            const data=await response.json();
            if(!response.ok||data.success!==true) throw new Error(data.message||'Group-size pricing not saved.');
            saved=true;
            if(occupancyDialog.open) occupancyDialog.close();
            await loadPlace(placeBefore);
            if(!state.place||!state.occupancyPricing) throw new Error('Refresh to reload saved pricing.');
            state.matchingFilters=filtersBefore;
            if(state.seasons.some(s=>String(s.id)===String(seasonBefore))) {
                state.seasonId=seasonBefore; $('bulk-season').value=String(seasonBefore);
            }
            if(choiceBefore&&[...$('site').options].some(o=>o.value===choiceBefore)) {
                $('site').value=choiceBefore; await loadSelectedSite();
            }
            await loadBulk();
            if(isMultiple()) { state.bulkIds=new Set(bulkBefore.filter(bulkEligible)); renderBulkSites(); }
            renderSeasons(); renderEditor();
            $('occupancy-status').textContent=change.extended_flat?(change.operation==='delete'?'Extended-stay rate removed.':'Extended-stay rate saved.'):(change.operation==='delete'?'Group-size rates removed.':'Group-size rates saved.');
        } catch(error) {
            const message=(saved?'Saved, but reload failed: ':'Not saved: ')+error.message;
            if(occupancyDialog.open) occupancyMessage(message,true); else $('occupancy-status').textContent=message;
        } finally {
            state.ruleSaving=false;
            $('occupancy-save').disabled=$('occupancy-cancel').disabled=false;
            $('place-search').disabled=false; syncBulk();
        }
    };
    if(occupancyDialog) {
        $('occupancy-add').addEventListener('click',()=>openOccupancy());
        $('extended-add')?.addEventListener('click',()=>openOccupancy(null,false,true));
        $('extended-scope')?.addEventListener('change',syncOccupancySites);
        $('occupancy-unit').addEventListener('change',()=>syncStayTerms());
        $('stay-basis')?.addEventListener('change',()=>syncStayTerms());
        $('occupancy-use-selection').addEventListener('click',()=>{occupancyIds=selectedIds();syncOccupancySites();});
        $('occupancy-add-tier').addEventListener('click',()=>{
            if(occupancyReaders.size>=20) {occupancyMessage('Maximum 20 tiers.',true);return;}
            const last=[...occupancyReaders.values()].at(-1)?.();
            if(last&&last.max_people===null) {occupancyMessage('Set the previous tier maximum before adding another.',true);return;}
            occupancyTier({min_people:last?last.max_people+1:1,max_people:null}); occupancyMessage('');
        });
        $('occupancy-cancel').addEventListener('click',()=>occupancyDialog.close());
        occupancyDialog.addEventListener('cancel',event=>{if(state.ruleSaving)event.preventDefault();});
        $('occupancy-form').addEventListener('submit',event=>{
            event.preventDefault();
            const ids=extendedFlat&&$('extended-scope').value==='place'?[]:occupancyIds;
            if(!occupancyReaders.size || (!ids.length && !(extendedFlat&&$('extended-scope').value==='place'))) {occupancyMessage('Select Sites and enter a rate.',true);return;}
            const rates=[...occupancyReaders.values()].map(fn=>fn());
            saveOccupancy({operation:'save',id:occupancyRow?.id||'',convert_flat:occupancyConvert,extended_flat:extendedFlat,
                site_ids:ids,unit:$('occupancy-unit').value,name:$('occupancy-name').value.trim(),
                ...(extendedFlat?{schedule:rates[0]}:{tiers:rates}),stay_terms:readStayTerms(),notes:$('occupancy-notes').value,
                source_url:$('occupancy-source').value.trim(),verified_on:$('occupancy-verified').value});
        });
    }

    // Fee metadata never writes the canonical Scout Report amounts or rates.
    const feeDialog=$('fee-dialog');
    let feeId='', feeSites=[];
    const feeBasisLabels={unknown:'Not reported',reservation:'Per reservation',stay:'Per stay',night:'Per night',day:'Per day',week:'Per week',month:'Per month',season:'Per season',person:'Per person',person_night:'Per person / night',person_day:'Per person / day',vehicle:'Per vehicle',vehicle_night:'Per vehicle / night',vehicle_day:'Per vehicle / day',extra_vehicle_night:'Per extra vehicle / night',extra_vehicle_stay:'Per extra vehicle / stay',pass:'Per pass',kwh:'Per kilowatt-hour',gallon:'Per gallon',percent:'Percentage'};
    const feeStatusLabels={unknown:'Not reported',required:'Required',conditional:'Conditional',optional:'Optional',included:'Included in rate',not_charged:'Not charged'};
    const feeOptions=(node,options,chosen)=>{
        node.replaceChildren();
        for(const [value,label] of Object.entries(options)) {
            const opt=occupancyLabel('option',label);opt.value=value;node.append(opt);
        }
        if(Object.hasOwn(options,chosen)) node.value=chosen;
    };
    const feeMessage=(message,error=false)=>{
        $('fee-dialog-status').textContent=message;
        $('fee-dialog-status').dataset.error=error?'1':'0';
    };
    const feeCanEdit=()=>{
        if(!state.place || !state.feePolicies?.editable || pickerBusy()) return false;
        if(changesForSave().length || bulkDirty() || profileDirty() || reportDirty()) {
            $('fee-status').textContent='Save or discard your other changes first.';
            return false;
        }
        return true;
    };
    const renderFeePolicies=()=>{
        if(!feeDialog) return;
        const snapshot=state.feePolicies;
        $('fee-policies').hidden=!state.place||!snapshot;
        $('fee-add').disabled=!snapshot?.editable;
        const list=$('fee-list');list.replaceChildren();
        if(!snapshot) return;
        if(!snapshot.editable) {list.textContent='Review invalid pricing before editing fee policies.';return;}
        if(!snapshot.rows.length) list.append(occupancyLabel('p','No additional fee policies recorded.'));
        for(const row of snapshot.rows) {
            const card=document.createElement('div');card.className='cpr-season-choice';
            const words=document.createElement('span');
            const amount=row.amount_source==='report'?'Scout Report amount':row.amount_source==='vehicle_rate'?'Existing extra vehicle rate':row.amount==null?'Amount not reported':row.basis==='percent'?row.amount+'%':money(row.amount);
            words.append(occupancyLabel('strong',row.name),occupancyLabel('small',(row.site_ids.length?ruleTargetLabel(row.site_ids):'Entire Place')+' · '+feeStatusLabels[row.status]),
                occupancyLabel('small',amount+' · '+feeBasisLabels[row.basis]));
            if(row.season_ids?.length) words.append(occupancyLabel('small','Seasons: '+row.season_ids.map(id=>state.allSeasons.find(s=>Number(s.id)===id)?.name||'Season #'+id).join(', ')));
            if(row.kind==='discount') words.append(occupancyLabel('small','Discount: '+(snapshot.discount_categories[row.discount_category]||row.discount_category)+' · '+(snapshot.discount_targets[row.discount_target]||row.discount_target)));
            card.append(words,occupancyButton('Edit',()=>openFee(row)),occupancyButton('Remove',()=>{
                if(feeCanEdit() && window.confirm('Remove this fee policy? Existing Scout Report amounts and rate schedules will remain.')) saveFee({operation:'delete',id:row.id});
            }));
            list.append(card);
        }
    };
    const syncFeeFields=()=>{
        const kind=$('fee-kind').value;
        const discount=kind==='discount';
        const applicability=$('fee-applicability');
        for(const opt of applicability.options) opt.disabled=discount&&!['conditional','unknown'].includes(opt.value);
        if(discount && !['conditional','unknown'].includes(applicability.value)) applicability.value='conditional';
        const status=applicability.value;
        $('fee-discount-wrap').hidden=!discount;
        $('fee-discount-category').disabled=$('fee-discount-target').disabled=!discount;
        const field=state.feePolicies.catalog[kind]?.field;
        const sourceOptions=field?{report:'Existing Scout Report amount'}:{fixed:'Enter amount'};
        if(kind==='extra_vehicle') sourceOptions.vehicle_rate='Existing extra vehicle rate';
        const priorSource=$('fee-amount-source').value;
        feeOptions($('fee-amount-source'),sourceOptions,priorSource);
        const source=$('fee-amount-source').value;
        const allowed=Object.fromEntries(Object.entries(feeBasisLabels).filter(([key])=>{
            if(source==='vehicle_rate') return key==='extra_vehicle_night';
            if(kind==='tax') return ['unknown','percent','night','stay','person_night'].includes(key);
            if(discount) return ['unknown','percent','night','stay'].includes(key);
            if(key==='percent') return false;
            if(key==='kwh') return kind==='electricity';
            if(key==='gallon') return kind==='water';
            if(key.startsWith('extra_vehicle_')) return kind==='extra_vehicle';
            return true;
        }));
        const priorBasis=$('fee-basis').value;
        feeOptions($('fee-basis'),allowed,priorBasis);
        const basis=$('fee-basis').value;
        const show=(id,visible,control)=>{$(id).hidden=!visible;$(control).disabled=!visible;};
        const fixed=source==='fixed'&&!['included','not_charged'].includes(status);
        show('fee-amount-wrap',fixed,'fee-amount');
        $('fee-amount').step=basis==='percent'?'.0001':'.01';
        $('fee-amount').max=basis==='percent'?'100':'999999.99';
        show('fee-vehicles-wrap',kind==='extra_vehicle','fee-vehicles');
        show('fee-validity-wrap',basis==='pass','fee-validity');
        show('fee-tax-wrap',kind==='tax'&&basis==='percent','fee-tax-base');
        show('fee-refund-wrap',kind==='deposit','fee-refund');
        $('fee-condition').required=status==='conditional';
        $('fee-amount-help').textContent=source==='report'?'Edit the amount in the existing '+(kind==='reservation'?'Reservations / Scout Report':'Place or Site Scout Report')+' fields.':source==='vehicle_rate'?'Uses the existing extra-vehicle rate in Rates & Closures.':fixed?(basis==='percent'?'Enter the published percentage, not a dollar amount. Leave blank if unknown.':'USD; leave blank if the amount is not reported.'):'No additional charge is entered.';
        const selected=$('fee-scope').value==='selected';
        $('fee-sites').textContent=selected?(feeSites.length?ruleTargetLabel(feeSites):'Select Sites first using the Site picker.'):'Entire Place';
        $('fee-use-selection').hidden=!selected||!selectedIds().length;
    };
    const openFee=(row=null)=>{
        if(!feeCanEdit()) return;
        feeId=row?.id||'';feeSites=row?[...row.site_ids]:selectedIds();
        feeOptions($('fee-kind'),Object.fromEntries(Object.entries(state.feePolicies.catalog).map(([key,v])=>[key,v.label])),row?.kind||'reservation');
        $('fee-name').value=row?.name||state.feePolicies.catalog[$('fee-kind').value].label;
        $('fee-scope').value=feeSites.length?'selected':'place';
        fillRuleOptions($('fee-seasons'),state.allSeasons.filter(s=>s.active||row?.season_ids?.includes(Number(s.id))),row?.season_ids||[],s=>s.name+(s.active?'':' (archived)'));
        feeOptions($('fee-discount-category'),state.feePolicies.discount_categories,row?.discount_category||'senior');
        feeOptions($('fee-discount-target'),state.feePolicies.discount_targets,row?.discount_target||'lodging');
        $('fee-applicability').value=row?.status||'unknown';
        syncFeeFields();
        if(row) {
            $('fee-amount-source').value=row.amount_source;syncFeeFields();
            $('fee-basis').value=row.basis;syncFeeFields();
        }
        $('fee-amount').value=row?.amount??'';
        $('fee-vehicles').value=row?.included_vehicles??'';
        $('fee-validity').value=row?.valid_days??'';
        $('fee-tax-base').value=row?.tax_base||'unknown';
        $('fee-refund').value=row?.refundability||'unknown';
        $('fee-condition').value=row?.condition||'';
        $('fee-notes').value=row?.notes||'';
        $('fee-source').value=row?.source_url||'';
        $('fee-verified').value=row?.verified_on||'';
        syncFeeFields();feeMessage('');feeDialog.showModal();
    };
    const saveFee=async change=>{
        if(!feeCanEdit()) return;
        const placeBefore={...state.place},choiceBefore=$('site').value,seasonBefore=state.seasonId;
        const bulkBefore=[...state.bulkIds],filtersBefore={...state.matchingFilters};
        state.ruleSaving=true;
        $('fee-save').disabled=$('fee-cancel').disabled=$('fee-add').disabled=true;
        $('place-search').disabled=true;syncBulk();
        let saved=false;
        try {
            const response=await fetch(endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',
                headers:{'Content-Type':'application/json',Accept:'application/json'},
                body:JSON.stringify({action:'save-fee-policy',csrf_token:$('csrf').value,
                    place_id:placeBefore.id,fee_version:state.feePolicies.version,change})});
            const data=await response.json();
            if(!response.ok||data.success!==true) throw new Error(data.message||'Fee policy not saved.');
            saved=true;
            if(feeDialog.open) feeDialog.close();
            await loadPlace(placeBefore);
            if(!state.place||!state.feePolicies) throw new Error('Refresh to reload saved fees.');
            state.matchingFilters=filtersBefore;
            if(state.seasons.some(s=>String(s.id)===String(seasonBefore))) {
                state.seasonId=seasonBefore;$('bulk-season').value=String(seasonBefore);
            }
            if(choiceBefore&&[...$('site').options].some(o=>o.value===choiceBefore)) {
                $('site').value=choiceBefore;await loadSelectedSite();
            }
            await loadBulk();
            if(isMultiple()) {state.bulkIds=new Set(bulkBefore.filter(bulkEligible));renderBulkSites();}
            renderSeasons();renderEditor();
            $('fee-status').textContent=change.operation==='delete'?'Fee policy removed.':'Fee policy saved.';
        } catch(error) {
            const message=(saved?'Saved, but reload failed: ':'Not saved: ')+error.message;
            if(feeDialog.open) feeMessage(message,true);else $('fee-status').textContent=message;
        } finally {
            state.ruleSaving=false;
            $('fee-save').disabled=$('fee-cancel').disabled=false;
            $('fee-add').disabled=!state.feePolicies?.editable;
            $('place-search').disabled=false;syncBulk();
        }
    };
    if(feeDialog) {
        $('fee-add').addEventListener('click',()=>openFee());
        $('fee-kind').addEventListener('change',()=>{
            $('fee-name').value=state.feePolicies.catalog[$('fee-kind').value].label;
            $('fee-amount').value='';$('fee-vehicles').value='';$('fee-validity').value='';
            $('fee-tax-base').value='unknown';$('fee-refund').value='unknown';
            if($('fee-kind').value==='discount') $('fee-applicability').value='conditional';
            syncFeeFields();
        });
        for(const id of ['fee-scope','fee-applicability','fee-basis','fee-amount-source']) $(id).addEventListener('change',syncFeeFields);
        $('fee-use-selection').addEventListener('click',()=>{feeSites=selectedIds();syncFeeFields();});
        $('fee-cancel').addEventListener('click',()=>feeDialog.close());
        feeDialog.addEventListener('cancel',event=>{if(state.ruleSaving)event.preventDefault();});
        $('fee-form').addEventListener('submit',event=>{
            event.preventDefault();
            const ids=$('fee-scope').value==='selected'?feeSites:[];
            if($('fee-scope').value==='selected'&&!ids.length) {feeMessage('Select at least one Site.',true);return;}
            const number=id=>$(id).disabled||$(id).value===''?null:Number($(id).value);
            saveFee({operation:'save',id:feeId,policy:{
                kind:$('fee-kind').value,name:$('fee-name').value.trim(),site_ids:ids,
                season_ids:chosenOptions($('fee-seasons')).map(Number),
                discount_category:$('fee-discount-category').disabled?null:$('fee-discount-category').value,
                discount_target:$('fee-discount-target').disabled?null:$('fee-discount-target').value,
                status:$('fee-applicability').value,basis:$('fee-basis').value,amount_source:$('fee-amount-source').value,
                amount:number('fee-amount'),included_vehicles:number('fee-vehicles'),valid_days:number('fee-validity'),
                tax_base:$('fee-tax-base').disabled?'unknown':$('fee-tax-base').value,
                refundability:$('fee-refund').disabled?'unknown':$('fee-refund').value,
                condition:$('fee-condition').value,notes:$('fee-notes').value,
                source_url:$('fee-source').value.trim(),verified_on:$('fee-verified').value
            }});
        });
    }

    // Existing Admin Place links can open the new pricing editor preselected.
    const params = new URLSearchParams(window.location.search);
    const placeId = Number(params.get('place_id') || 0);
    const siteId = Number(params.get('site_id') || 0);
    if (placeId > 0) {
        api({ajax: 'search', q: String(placeId)}).then(data => {
            const place = (data.places || []).find(p => Number(p.id) === placeId);
            if (!place) return;
            return loadPlace(place).then(() => {
                if (siteId > 0 && state.sites.some(s => Number(s.id) === siteId)) {
                    $('site').value = String(siteId);
                    $('site').dispatchEvent(new Event('change'));
                }
            });
        }).catch(() => {});
    }
    renderSeasons();
    renderEditor();
})();
+Number(current).toFixed(2);
        }
        $('bulk-save').textContent = single ? 'Save Site rates' : 'Save selected Sites';
        $('bulk-save').disabled = busy || !state.bulk?.version || !rateTargetIds().length
            || (!( $('bulk-season').value !== '0' && $('bulk-method').value) && !(editable && Object.keys(bulkRatePatch()).length));
        renderOccupancyPricing();
    };
    const siteTypeLabel = type => ({
        tent_site:'Tent',rv_site:'RV',mixed_site:'Tent / RV',equestrian_site:'Equestrian',
        group_site:'Group',vehicle_site:'Vehicle',picnic_site:'Picnic',other:'Other'
    })[type] || (type && type !== 'unknown' ? titleCase(type) : 'Not reported');
    const siteUtilityLabel = site => {
        const hookup = ({full:'Full hookups',electric_water:'Electric + water',
            electric_only:'Electric',water_only:'Water only',none:'Non-electric / no hookups',varies:'Varies'})[site.hookups];
        const flag = value => value === true || value === 1 || value === '1' || value === 'yes';
        const noElectric = site.electric_hookup === false || site.electric_hookup === 0
            || site.electric_hookup === '0' || site.electric_hookup === 'no';
        const electric = flag(site.electric_hookup) || ['full','electric_water','electric_only'].includes(site.hookups);
        const known = [];
        if (electric) known.push('Electric');
        else if (noElectric) known.push('Non-electric');
        if (flag(site.water_hookup)) known.push('Water');
        if (flag(site.sewer_hookup)) known.push('Sewer');
        let label = known.length === 3 && electric && flag(site.water_hookup) && flag(site.sewer_hookup) ? 'Full hookups' : (known.join(' + ') || hookup || 'Not reported');
        if (electric && site.electric && site.electric !== 'unknown') label += ' · ' + site.electric;
        return label;
    };
    const sitePickerLabel = site => {
        // The adjacent Loop column already supplies the loop name.
        // Preserve leading zeros, letters and other meaningful Site codes.
        const number = String(site.number ?? '').trim();
        return number || String(site.name ?? '').trim() || String(site.label ?? '').trim();
    };
    const pickerPrice = (site, season) => {
        const rates = site.picker_rates?.[String(season)] || {};
        const amounts = ['weekday','weekend','holiday'].map(key => rates[key])
            .filter(value => value !== null && value !== undefined && value !== '' && Number.isFinite(Number(value)))
            .map(Number);
        if (!amounts.length) return {label:'', min:null};
        const min = Math.min(...amounts), max = Math.max(...amounts);
        return {label:money(min) + (max !== min ? '–' + money(max) : '') + '/' + site.rate_unit,min};
    };
    const pickerStatus = site => bulkLabels[(state.bulk?.picker_statuses || state.bulk?.statuses || {})[String(site.id)]]
        || (state.seasons.length && !state.bulk ? 'Not loaded' : 'Not reported');
    const pickerValue = (site,key) => ({
        listed:Number(site.listed),site:sitePickerLabel(site),loop:loopValue(site),type:siteTypeLabel(site.type),
        utilities:siteUtilityLabel(site),capacity:site.capacity || '',
        availability:pickerStatus(site),price:pickerPrice(site,$('bulk-season').value).min
    })[key];
    const comparePicker = (a,b) => {
        const left = pickerValue(a,pickerSort), right = pickerValue(b,pickerSort);
        if (left === null || left === '') return right === null || right === '' ? Number(a.id)-Number(b.id) : 1;
        if (right === null || right === '') return -1;
        const order = typeof left === 'number' && typeof right === 'number' ? left-right
            : String(left).localeCompare(String(right),undefined,{numeric:true,sensitivity:'base'});
        return order * pickerDirection || (pickerSort === 'loop'
            ? sitePickerLabel(a).localeCompare(sitePickerLabel(b),undefined,{numeric:true,sensitivity:'base'}) : 0)
            || Number(a.id)-Number(b.id);
    };
    const saveListing = async site => {
        if (pickerBusy() || !state.place) return;
        if (changesForSave().length || bulkDirty() || profileDirty() || reportDirty()) {
            bulkMessage('Save or discard unsaved changes before changing a listing.',true);
            return;
        }
        const placeBefore = {...state.place};
        const seasonBefore = $('bulk-season').value;
        const choiceBefore = $('site').value;
        const idsBefore = [...state.bulkIds];
        const next = !site.listed;
        listingBusy = true;
        syncBulk();
        try {
            const response = await fetch(endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',
                headers:{'Content-Type':'application/json',Accept:'application/json'},
                body:JSON.stringify({action:'save-listing',csrf_token:$('csrf').value,
                    place_id:placeBefore.id,site_id:site.id,listed:next,expected_listed:site.listed})});
            const data = await response.json();
            if (!response.ok || !data.success) throw new Error(data.message || 'Listing was not saved.');
            site.listed = data.listed;
            await loadPlace(placeBefore);
            if (!state.place) throw new Error('Listing saved, but reload failed. Refresh before editing.');
            if (Array.from($('bulk-season').options).some(o=>o.value===seasonBefore)) {
                $('bulk-season').value = seasonBefore;
                state.seasonId = Number(seasonBefore);
            }
            if (choiceBefore === 'multiple' || choiceBefore === 'matching'
                || state.sites.some(s=>s.listed && String(s.id)===choiceBefore)) {
                $('site').value = choiceBefore;
                await loadSelectedSite();
            }
            await loadBulk();
            if (isMultiple()) state.bulkIds = new Set(idsBefore.filter(bulkEligible));
            renderBulkSites();
            bulkMessage(next ? 'Site listed.' : 'Site unlisted.');
        } catch(error) { bulkMessage(error.message,true); }
        finally { listingBusy = false; syncBulk(); }
    };
    root.querySelectorAll('[data-picker-sort]').forEach(button => button.addEventListener('click', () => {
        const key = button.dataset.pickerSort;
        if (pickerSort === key) pickerDirection *= -1;
        else { pickerSort = key; pickerDirection = 1; }
        renderBulkSites();
    }));
    const renderBulkSites = () => {
        const list = $('bulk-sites');
        const scroll = list.scrollTop;
        list.replaceChildren();
        root.querySelectorAll('[data-picker-sort]').forEach(button => {
            const active = pickerSort === button.dataset.pickerSort;
            button.dataset.direction = active ? (pickerDirection === 1 ? 'asc' : 'desc') : '';
            button.setAttribute('aria-label',button.textContent + (active ? (pickerDirection === 1 ? ', ascending' : ', descending') : ', sort'));
        });
        if (!state.place || !state.sites.length) {
            const message = document.createElement('p');
            message.className = 'cpr-muted';
            message.textContent = 'No Sites attached to this Place.';
            list.append(message);
        } else {
            for (const site of pickerSites().sort(comparePicker)) {
                const id = String(site.id);
                const row = document.createElement('div');
                row.className = 'cpr-picker-row';
                const toggle = document.createElement('button');
                toggle.type = 'button';
                toggle.className = 'cpr-listing-toggle';
                toggle.dataset.listingId = id;
                toggle.setAttribute('role','switch');
                toggle.setAttribute('aria-checked',String(site.listed));
                toggle.setAttribute('aria-label','Listed: ' + sitePickerLabel(site) + (site.loop ? ' (' + site.loop + ')' : ''));
                toggle.addEventListener('click', () => saveListing(site));
                const button = document.createElement('button');
                button.type = 'button';
                button.dataset.siteId = id;
                button.setAttribute('aria-pressed','false');
                const values = [
                    sitePickerLabel(site), String(site.loop || '').trim(), siteTypeLabel(site.type), siteUtilityLabel(site),
                    site.capacity ? titleCase(site.capacity) : '', pickerStatus(site),
                    pickerPrice(site,$('bulk-season').value).label
                ];
                if (isMultiple() && site.rate_unit === 'day') values[5] += ' · Edit individually';
                values.forEach((value,index) => {
                    const cell = document.createElement(index === 0 ? 'strong' : 'span');
                    cell.dataset.column = ['Site','Loop','Type','Utilities','Capacity','Availability','Price'][index];
                    cell.textContent = value;
                    if (index === 0 && site.name) cell.title = site.name;
                    button.append(cell);
                });
                button.addEventListener('click', () => {
                    if (pickerBusy()) return;
                    if (!isMultiple()) { choosePickerSite(id); return; }
                    if (!bulkEligible(id)) return;
                    if (state.bulkIds.has(id)) state.bulkIds.delete(id);
                    else if (state.bulkIds.size < 500) state.bulkIds.add(id);
                    else { bulkMessage('Select no more than 500 Sites per batch.',true); return; }
                    syncBulk();
                });
                row.append(toggle,button);
                list.append(row);
            }
        }
        list.scrollTop = scroll;
        syncBulk();
    };
    const clearBulkEdits = () => {
        state.bulkIds.clear();
        $('bulk-method').value = '';
        clearBulkRates();
    };
    const clearBulk = () => {
        ++state.bulkRequest;
        state.bulk = null;
        clearBulkEdits();
        bulkMessage('');
        renderBulkSites();
    };
    const loadBulk = async () => {
        const seasonId = $('bulk-season').value;
        const request = ++state.bulkRequest;
        state.bulk = null;
        renderBulkSites();
        if (!state.place || !seasonId) { bulkMessage(''); return; }
        bulkMessage(seasonId==='0'?'Loading base rates...':'Loading seasonal Site availability...');
        try {
            const data = await api({ajax:'bulk-availability',place_id:state.place.id,season_id:seasonId});
            if (request !== state.bulkRequest) return;
            state.bulk = data.availability;
            state.bulkIds = new Set([...state.bulkIds].filter(bulkEligible));
            renderBulkSites();
            bulkMessage('');
        } catch (error) {
            if (request === state.bulkRequest) bulkMessage(error.message,true);
        }
    };
    const openBulk = () => {
        $('bulk-season').replaceChildren();
        const base = document.createElement('option');
        base.value = '0';
        base.textContent = 'Base Rates (no dates required)';
        $('bulk-season').append(base);
        for (const season of state.seasons) {
            const option = document.createElement('option');
            option.value = String(season.id);
            option.textContent = season.name + ' · ' + formatRange(season);
            $('bulk-season').append(option);
        }
        if (state.seasonId === 0 || state.seasons.some(s => String(s.id) === String(state.seasonId)))
            $('bulk-season').value = String(state.seasonId);
        state.seasonId = Number($('bulk-season').value);
        return loadBulk();
    };
    const choosePickerSite = async (choice, carry = []) => {
        if (!state.place || pickerBusy() || choice === $('site').value) return false;
        if (choice && choice !== 'multiple' && choice !== 'matching'
            && !state.sites.some(site=>site.listed && String(site.id)===choice)) return false;
        if ((changesForSave().length || bulkDirty())
            && !window.confirm('Switching Sites will discard unsaved pricing changes. Continue?')) return false;
        clearBulkEdits();
        $('site').value = choice;
        await loadSelectedSite();
        if (isMultiple()) {
            for (const id of carry) if (bulkEligible(id) && state.bulkIds.size < 500) state.bulkIds.add(String(id));
            renderBulkSites();
        }
        return true;
    };
    $('bulk-season').addEventListener('change', () => {
        const before = state.seasonId;
        if (bulkDirty(before) && !window.confirm('Changing the pricing schedule will discard unsaved rate changes. Continue?')) {
            $('bulk-season').value = String(before ?? '0');
            return;
        }
        $('bulk-method').value = '';
        clearBulkRates();
        state.seasonId = Number($('bulk-season').value);
        renderSeasons();
        renderEditor();
        loadBulk();
    });
    $('bulk-method').addEventListener('change',syncBulk);
    for (const key of bulkRateKeys) $('bulk-rate-' + key).addEventListener('input',syncBulk);
    $('bulk-multiple').addEventListener('click', async () => {
        if (isMultiple()) {
            const first = state.bulkIds.values().next().value || '';
            await choosePickerSite(first);
        } else {
            const id = $('site').value;
            await choosePickerSite('multiple', bulkEligible(id) ? [id] : []);
        }
    });
    $('loop-filter').addEventListener('change', async () => {
        const next = $('loop-filter').value;
        if (pickerBusy()) { $('loop-filter').value = pickerLoop; return; }
        if (bulkDirty() && !window.confirm('Changing loops will discard unsaved batch changes. Continue?')) {
            $('loop-filter').value = pickerLoop;
            return;
        }
        if (!isMultiple() && state.site && next && loopValue(state.site) !== next) {
            if (!await choosePickerSite('')) { $('loop-filter').value = pickerLoop; return; }
        }
        clearBulkEdits();
        pickerLoop = next;
        renderBulkSites();
    });
    $('bulk-all').addEventListener('click',async () => {
        const ids = pickerEligibleIds();
        if (!ids.length || ids.length > 500) return;
        if (!isMultiple()) {
            if (!await choosePickerSite('multiple',ids)) return;
        } else {
            state.bulkIds = new Set(ids);
            syncBulk();
        }
    });
    $('bulk-none').addEventListener('click',async () => {
        if (isMultiple()) {
            if (bulkDirty() && !window.confirm('Clear selection and discard unsaved batch changes?')) return;
            clearBulkEdits();
            syncBulk();
        } else {
            await choosePickerSite('');
        }
    });
    $('bulk-save').addEventListener('click',async () => {
        const ids = rateTargetIds();
        if (!state.place || !state.bulk?.version || !ids.length
            || state.saving || state.profileSaving || state.reportSaving) return;
        const method = $('bulk-season').value === '0' ? '' : $('bulk-method').value;
        const rates = state.bulk.rates_editable && detailed() ? bulkRatePatch() : {};
        if (!method && !Object.keys(rates).length) return;
        for (const key of Object.keys(rates)) {
            const field = $('bulk-rate-' + key);
            if (!field.validity.valid || !Number.isFinite(Number(rates[key]))) {
                bulkMessage('Enter valid nonnegative prices or leave fields blank.',true);
                return;
            }
        }
        if (profileDirty()) {
            bulkMessage('Save or discard pending Place pricing changes before saving selected Sites.',true);
            return;
        }
        const edits = [method ? 'availability: ' + bulkLabels[method] : '',
            Object.keys(rates).length ? 'entered prices' : ''].filter(Boolean).join(' and ');
        if (!window.confirm('Update ' + edits + ' for ' + ids.length
            + ($('bulk-season').value === '0' ? ' selected Sites as undated base rates? Blank fields and availability stay unchanged.' : ' selected Sites in this season? Blank fields and other seasons stay unchanged.'))) return;
        const placeBefore = {...state.place};
        const pickerBefore = {
            season: $('bulk-season').value,
            ids,
            choice: $('site').value,
            scroll: $('bulk-sites').scrollTop,
        };
        state.saving = true;
        $('place-search').disabled = true;
        $('site').disabled = true;
        setEditorEnabled(false);
        bulkMessage('Saving selected Sites...');
        try {
            const response = await fetch(endpoint,{
                method:'POST',credentials:'same-origin',cache:'no-store',
                headers:{'Content-Type':'application/json',Accept:'application/json'},
                body:JSON.stringify({action: 'save-bulk-availability',csrf_token:$('csrf').value,
                    place_id:state.place.id,season_id:Number($('bulk-season').value),
                    site_ids:ids.map(Number),availability:method,availability_version:state.bulk.version,
                    rates,rate_version:state.bulk.rate_version})
            });
            const data = await response.json();
            if (!response.ok || data.success !== true || !data.availability) throw new Error(data.message || 'Selected Sites were not saved.');
            // Refresh shared rate groups and other editor revisions.
            // The save has already committed; a failed reload is not a failed save.
            $('bulk-method').value = '';
            clearBulkRates();
            await loadPlace(placeBefore, pickerBefore);
            if (!state.bulk) throw new Error('Saved, but the updated Site methods could not be reloaded. Refresh before editing again.');
            const remaining = rateTargetIds().length;
            const removed = pickerBefore.ids.length - remaining;
            bulkMessage('Saved ' + data.updated + ' Sites. ' +
                (Object.keys(rates).length ? 'Entered prices updated; blank fields retained. ' : 'Pricing was not changed. ') +
                (method ? 'Seasonal availability updated. ' : 'Reservation methods unchanged. ') +
                (remaining === 1 ? '1 Site remains selected.' : remaining + ' Sites remain selected.') +
                (removed ? ' ' + removed + ' no longer eligible or in the current loop.' : '') +
                ($('bulk-season').value !== pickerBefore.season ? ' Previous season no longer available; verify the selected season.' : ''));
        } catch(error) { bulkMessage(error.message,true); }
        finally {
            state.saving = false;
            $('place-search').disabled = false;
            $('site').disabled = !state.sites.length;
            setEditorEnabled(false);
        }
    });
    const matchingId = () => 'cpr-group-'
        + (state.matchingFilters.capacity || '') + '-'
        + (state.matchingFilters.utility || 'any') + '-'
        + (state.matchingFilters.layout || 'any')
        + (state.matchingFilters.equipment ? '-' + state.matchingFilters.equipment : '');
    const matchingRule = () => state.rateGroups.find(group => group.id === matchingId());
    const updateSegments = (selector, active) => {
        root.querySelectorAll(selector).forEach(button => {
            const on = button.dataset.availability === active
                || button.dataset.capacity === active
                || button.dataset.layout === active
                || button.dataset.utility === active
                || button.dataset.equipment === active;
            button.classList.toggle('is-selected', on);
            button.setAttribute('aria-pressed', String(on));
        });
    };
    const clearResults = () => {
        $('place-results').replaceChildren();
        $('place-results').hidden = true;
        $('place-search').setAttribute('aria-expanded', 'false');
    };
    const showResults = places => {
        const results = $('place-results');
        results.replaceChildren();
        if (!places.length) {
            const p = document.createElement('p');
            p.textContent = 'No matching Places found.';
            results.append(p);
        }
        for (const place of places) {
            const item = document.createElement('button');
            item.type = 'button';
            item.setAttribute('role', 'option');
            const name = document.createElement('strong');
            name.textContent = place.name;
            const detail = document.createElement('small');
            detail.textContent = [place.city, place.state, '#' + place.id].filter(Boolean).join(' · ');
            item.append(name, detail);
            item.addEventListener('click', () => loadPlace(place));
            results.append(item);
        }
        results.hidden = false;
        $('place-search').setAttribute('aria-expanded', 'true');
    };
    const search = async query => {
        const request = ++state.searchRequest;
        try {
            const result = await api({ajax: 'search', q: query});
            if (request !== state.searchRequest) return;
            showResults(result.places);
        } catch (error) {
            if (request === state.searchRequest) {
                clearResults();
                status(error.message, true);
            }
        }
    };

    $('place-search').addEventListener('input', event => {
        const value = event.target.value.trim();
        if (state.place && value !== state.place.name) {
            if ((profileDirty() || reportDirty() || bulkDirty()) && !window.confirm('Discard unsaved pricing or Scout Report changes?')) {
                event.target.value = state.place.name;
                return;
            }
            state.place = null;
            state.profile = null;
            clearReportFacts();
            ++state.placeRequest;
            ++state.siteRequest;
            renderProfile();
            resetSiteSelection();
            state.seasons = [];
            state.allSeasons = [];
            state.seasonVersion = null;
            state.calendarReady = false;
            state.rateGroups = [];
            state.groupVersion = null;
            state.pricingHolidays = [];
            state.placeClosure = null;
        }
        window.clearTimeout(state.searchTimer);
        state.searchTimer = window.setTimeout(() => search(value), 220);
    });
    $('place-search').addEventListener('focus', () => {
        if (state.place && $('place-search').value.trim() === state.place.name) return;
        search($('place-search').value.trim());
    });
    $('place-search').addEventListener('keydown', event => {
        if (event.key === 'Escape') clearResults();
        if (event.key === 'Enter' && !$('place-results').hidden) {
            const first = $('place-results').querySelector('button');
            if (first) { event.preventDefault(); first.click(); }
        }
    });
    document.addEventListener('click', event => {
        if (!event.target.closest('.cpr-place-search-wrap')) clearResults();
    });

    const setSiteSummary = () => {
        $('rates-title').textContent = isMatching()
            ? 'Rates for matching Sites' : 'Rates for ' + (state.site?.label || 'selected Site');
    };
    const normalizedAmount = value => value == null || value === ''
        ? '' : Number(value).toFixed(2);
    const changesForSave = () => {
        const changes = [];
        for (const [id, draft] of state.drafts) {
            const before = state.baselines.get(id);
            if (!before || !/^\d+$/.test(String(id))) continue;
            const change = {season_id: Number(id)};
            if (detailed() && ['weekday', 'weekend', 'holiday'].some(
                key => normalizedAmount(draft[key]) !== normalizedAmount(before[key])
            )) {
                change.rates = {
                    weekday: draft.weekday,
                    weekend: draft.weekend,
                    holiday: draft.holiday,
                };
            }
            if (detailed() && normalizedAmount(draft.vehicle) !== normalizedAmount(before.vehicle)) {
                change.vehicle = draft.vehicle;
            }
            if (draft.availability !== before.availability
                && draft.availability !== '') {
                change.availability = draft.availability;
            }
            if (Object.keys(change).length > 1) changes.push(change);
        }
        return changes;
    };
    const syncSaveButton = () => {
        $('save').disabled = state.saving || state.profileSaving || state.reportSaving || profileDirty() || (
            isMatching()
                ? (!state.groupVersion || state.matchingCount < 1 || !state.seasonId)
                : (!state.sitePayload?.version || Boolean(state.sitePayload.rate_conflict))
        ) || changesForSave().length === 0;
    };
    const setEditorEnabled = enabled => {
        $('status-field').disabled = !enabled || state.saving || state.profileSaving;
        ['start','end'].forEach(id => {
            $(id).disabled = !enabled;
            $(id).readOnly = true;
            $(id).title = 'Use Edit Season above to change the season dates here in Campsite Pricing.';
        });
        root.querySelectorAll('[data-cpr-rate]').forEach(input => {
            const supported = ['weekday', 'weekend', 'holiday', 'vehicle'].includes(input.dataset.cprRate)
                && !(rateUnit() === 'day' && input.dataset.cprRate === 'vehicle');
            if (['vehicle','group'].includes(input.dataset.cprRate)) input.closest('.cpr-rate-row').hidden = rateUnit() === 'day';
            input.disabled = !enabled || !supported || state.saving || state.profileSaving || !detailed();
            if (!supported) {
                input.title = 'Group surcharge will be connected after the base and vehicle rates.';
            } else {
                input.removeAttribute('title');
            }
        });
        root.querySelectorAll('[data-capacity], [data-layout], [data-utility], [data-equipment]')
            .forEach(button => {
                button.disabled = !isMatching() || !state.place || state.saving;
                button.title = isMatching()
                    ? 'Select a matching filter. Tap again to include all values.'
                    : 'Site facts are read from its existing record.';
            });
        $('edit-season').disabled = !state.place || !state.seasonId || state.saving;
        $('manage-seasons').disabled = !state.place || !state.seasonVersion || state.saving;
        $('manage-holidays').disabled = !state.place || state.saving ||
            !(state.sitePayload?.version || state.groupVersion);
        root.querySelectorAll('.cpr-holiday-choice').forEach(button => {
            button.disabled = $('manage-holidays').disabled;
        });
        syncProfile();
        syncReportFacts();
        syncSaveButton();
        syncBulk();
    };
    const resetSiteSelection = () => {
        state.site = null;
        state.sitePayload = null;
        state.drafts = new Map();
        state.baselines = new Map();
        state.seasonId = null;
        state.selectedChoice = '';
        state.sites = [];
        $('bulk-season').replaceChildren();
        $('site').replaceChildren();
        const option = document.createElement('option');
        option.value = '';
        option.textContent = 'Select a Place first';
        $('site').append(option);
        $('site').disabled = true;
        clearBulk();
        $('manage-seasons').disabled = true;
        $('closure-link-wrap').hidden = true;
        state.rateGroups = [];
        state.groupVersion = null;
        state.pricingHolidays = [];
        state.matchingCount = 0;
        state.matchingFilters = {capacity: '', layout: '', utility: '', equipment: ''};
        $('matching-count').textContent = '';
        setEditorEnabled(false);
        setSiteSummary();
        renderSeasons();
        renderEditor();
    };
    const loadPlace = async (item, restoreBulk = null) => {
        if (!state.saving && !state.profileSaving && profileDirty()
            && !window.confirm('Discard unsaved Place pricing changes?')) return;
        if (String(state.reportPlaceId) !== String(item.id)) {
            if (reportDirty() && !window.confirm('Discard unsaved Scout Report changes?')) return;
            clearReportFacts();
        }
        if (restoreBulk) {
            // A committed batch is refreshing the same Place. Keep the
            // picker mounted and invalidate the previous seasonal revision.
            ++state.bulkRequest;
            state.bulk = null;
        } else {
            state.place = null;
            state.profile = null;
            state.reservationRules = null;
            state.feePolicies = null;
            renderFeePolicies();
            state.occupancyPricing = null;
            renderOccupancyPricing();
            renderReservationRules();
            renderProfile();
        }
        clearResults();
        ++state.searchRequest;
        const request = ++state.placeRequest;
        ++state.siteRequest;
        $('place-search').value = item.name;
        if (!restoreBulk) resetSiteSelection();
        status('Loading Sites and seasons for ' + item.name + '...');
        try {
            const data = await api({ajax: 'place', place_id: item.id});
            if (request !== state.placeRequest) return;
            state.place = data.place;
            state.reservationRules = data.reservation_rules || null;
            state.feePolicies = data.fee_policies || null;
            state.occupancyPricing = data.occupancy_pricing || null;
            $('closure-link').href = '/closed-places.php?place_id=' + encodeURIComponent(data.place.id);
            if ($('place-link')) $('place-link').href = '/place.php?id=' + encodeURIComponent(data.place.id);
            if ($('screenshot-import-link')) $('screenshot-import-link').href = '/research-rates-ai.php?screenshots=1&id=' + encodeURIComponent(data.place.id);
            $('closure-link-wrap').hidden = false;
            state.profile = data.pricing_profile || null;
            renderProfile();
            acceptReportFacts(data.report_facts, data.place.id);
            state.sites = data.sites || [];
            if (pickerPlaceId !== String(data.place.id)) pickerLoop = '';
            pickerPlaceId = String(data.place.id);
            renderLoopFilter();
            state.seasons = data.seasons || [];
            state.allSeasons = data.all_seasons || [];
            state.seasonVersion = data.season_version || null;
            state.calendarReady = Boolean(data.calendar_ready);
            state.rateGroups = data.rate_groups?.groups || [];
            state.groupVersion = data.rate_groups?.version || null;
            state.pricingHolidays = data.pricing_holidays || [];
            state.placeClosure = data.place_closure || null;
            renderReservationRules();
            renderFeePolicies();
            renderOccupancyPricing();
            state.site = null;
            state.drafts = new Map();
            state.seasonId = null;
             const select = $('site');
            select.replaceChildren();
            const option = document.createElement('option');
            option.value = '';
            option.textContent = state.sites.length ? 'Choose a Site' : 'No Sites attached to this Place';
            select.append(option);
            if (state.sites.length) {
                const matching = document.createElement('option');
                matching.value = 'matching';
                matching.textContent = 'Matching Sites (by type, parking, utilities)';
                select.append(matching);
                const multiple = document.createElement('option');
                multiple.value = 'multiple';
                multiple.textContent = 'Select Multiple Sites';
                select.append(multiple);
            }
            for (const site of state.sites.filter(s=>s.listed)) {
                const row = document.createElement('option');
                row.value = String(site.id);
                row.textContent = site.label;
                select.append(row);
            }
            select.disabled = !state.sites.length;
            $('manage-seasons').disabled = !state.seasonVersion;
            state.seasonId = state.seasons[0]?.id ?? 0;
            if (restoreBulk) {
                state.seasonId = restoreBulk.season==='0' ? 0 : (state.seasons.find(s=>String(s.id)===restoreBulk.season)?.id ?? state.seasonId);
                const visibleIds = new Set(pickerSites().filter(s=>s.listed).map(s=>String(s.id)));
                const choice = restoreBulk.choice ?? 'multiple';
                select.value = choice==='multiple' && state.sites.length ? 'multiple' : (visibleIds.has(choice) ? choice : '');
                state.selectedChoice = select.value;
                state.bulkIds = new Set(isMultiple() ? restoreBulk.ids.filter(id=>visibleIds.has(id)) : []);
                // Fetch the chosen season exactly once, then revalidate the
                // selection against the latest server eligibility and revision.
                await openBulk();
                if (request !== state.placeRequest) return;
                if (!isMultiple() && select.value) await loadSelectedSite();
                if (request !== state.placeRequest) return;
                $('bulk-sites').scrollTop = restoreBulk.scroll;
            } else {
                openBulk();
            }
            setSiteSummary();
            renderSeasons();
            renderEditor();
            status(state.sites.length
                ? 'Place pricing can be saved above. Select a Site to manage its seasons.'
                : 'Place pricing is available above. No individual Sites are required.');
            const url = new URL(window.location.href);
            url.searchParams.set('place_id', data.place.id);
            if (state.site && !isMultiple()) url.searchParams.set('site_id',state.site.id);
            else url.searchParams.delete('site_id');
            window.history.replaceState(null, '', url);
        } catch (error) {
            if (request !== state.placeRequest) return;
            if (restoreBulk) {
                // The write succeeded. Retain the selection but do not allow
                // another save using stale versions if the reload failed.
                state.bulk = null;
                status('Saved, but Place data could not reload. Refresh before editing again.', true);
                throw new Error('Saved, but Place data could not reload. Refresh before editing again.');
            }
            state.place = null;
            state.profile = null;
            state.reservationRules = null;
        state.feePolicies = null;
        renderFeePolicies();
            state.occupancyPricing = null;
            renderOccupancyPricing();
            renderReservationRules();
            renderProfile();
            syncReportFacts();
            resetSiteSelection();
            status(error.message, true);
        }
    };

    const loadSelectedSite = async () => {
        state.selectedChoice = $('site').value;
        const id = Number($('site').value);
        const pickerSeason = $('bulk-season').value === '0' ? 0 : (state.seasons.find(s => String(s.id) === $('bulk-season').value)?.id
            ?? state.seasons[0]?.id ?? 0);
        ++state.siteRequest;
        if (isMultiple() && state.place) {
            state.site = null;
            state.sitePayload = null;
            state.drafts = new Map();
            state.baselines = new Map();
            state.seasonId = pickerSeason;
            state.matchingCount = 0;
            $('matching-count').textContent = '';
            setSiteSummary();
            renderBulkSites();
            renderSeasons();
            renderEditor();
            if (!state.bulk && $('bulk-season').value) await loadBulk();
            const url = new URL(window.location.href);
            url.searchParams.set('place_id',state.place.id);
            url.searchParams.delete('site_id');
            window.history.replaceState(null,'',url);
            return;
        }
        clearBulkEdits();
        if (isMatching() && state.place) {
            state.site = null;
            state.sitePayload = null;
            state.drafts = new Map();
            state.baselines = new Map();
            state.seasonId = state.seasons[0]?.id ?? null;
            setSiteSummary();
            loadMatchingDrafts();
            renderSeasons();
            renderEditor();
            refreshMatchingCount();
            const url = new URL(window.location.href);
            url.searchParams.set('place_id', state.place.id);
            url.searchParams.delete('site_id');
            window.history.replaceState(null, '', url);
            return;
        }
        state.matchingCount = 0;
        $('matching-count').textContent = '';
        if (!id || !state.place) {
            state.site = null;
            state.sitePayload = null;
            state.drafts = new Map();
            state.baselines = new Map();
            state.seasonId = pickerSeason;
            setSiteSummary();
            renderBulkSites();
            renderEditor();
            renderSeasons();
            return;
        }
        state.site = state.sites.find(s => Number(s.id) === id) || null;
        if (!state.site) {
            $('site').value = '';
            state.selectedChoice = '';
            renderBulkSites();
            renderEditor();
            return;
        }
        renderBulkSites();
        setSiteSummary();
        const request = state.siteRequest;
        state.sitePayload = null;
        state.drafts = new Map();
        state.baselines = new Map();
        state.seasonId = null;
        renderEditor();
        status('Loading pricing for ' + state.site.label + '...');
        try {
            const data = await api({ajax: 'site', place_id: state.place.id, site_id: id});
            if (request !== state.siteRequest) return;
            state.sitePayload = data;
            state.drafts = new Map();
            state.baselines = new Map();
            for (const season of state.seasons) {
                const effectiveRates = data.rates_by_season?.[String(season.id)] || {};
                const values = {
                    weekday: effectiveRates.weekday ?? '',
                    weekend: effectiveRates.weekend ?? '',
                    holiday: effectiveRates.holiday ?? '',
                    vehicle: data.vehicle_by_season?.[String(season.id)] ?? '',
                    group: '',
                    availability: data.availability?.[String(season.id)] || '',
                    start: season.start,
                    end: season.end,
                    changed: false,
                };
                state.drafts.set(String(season.id), values);
                state.baselines.set(String(season.id), {...values});
            }
            state.seasonId = state.seasons.find(s => String(s.id) === $('bulk-season').value)?.id ?? pickerSeason;
            updateSegments('[data-equipment]', state.site?.type || '');
            updateSegments('[data-capacity]', state.site?.type === 'group_site' ? 'group' : '');
            updateSegments('[data-layout]', state.site?.layout || '');
            const utilities = state.site;
            const power = utilities?.electric_hookup;
            const electric = [true,1,'1','yes'].includes(power);
            const nonElectric = [false,0,'0','no'].includes(power);
            updateSegments('[data-utility]', utilities?.hookups === 'full' || utilities?.hookup_status === 'full' ? 'full'
                : (electric ? 'electric' : (nonElectric ? 'none' : '')));
            renderSeasons();
            renderEditor();
            status(data.rate_conflict
                ? 'Conflicting Site pricing rows require review before saving.'
                : (data.rate
                    ? 'Existing Site pricing loaded. Weekday, weekend, holiday and seasonal availability can be saved.'
                    : 'No Site prices yet. Set prices here and save them for this Site.'),
                Boolean(data.rate_conflict));
            const url = new URL(window.location.href);
            url.searchParams.set('site_id', id);
            window.history.replaceState(null, '', url);
        } catch (error) {
            if (request === state.siteRequest) {
                state.sitePayload = null;
                state.seasonId = null;
                state.drafts = new Map();
                state.baselines = new Map();
                renderEditor();
                status(error.message, true);
            }
        }
    };
    $('site').addEventListener('change', () => {
        if (state.selectedChoice !== $('site').value
            && (changesForSave().length || bulkDirty())
            && !window.confirm('Switching Sites will discard unsaved pricing changes. Continue?')) {
            $('site').value = state.selectedChoice;
            return;
        }
        loadSelectedSite();
    });

    // Dated entries use their actual start date. Recurring periods use the
    // current occurrence (including cross-year periods) or the next occurrence.
    // Retain the source date format for display; this is presentation only.
    const calendarEntries = (seasons, holidays, today, events = {}) => {
        const year = Number(today.slice(0, 4));
        const sortDate = (item, kind) => {
            if (kind === 'holiday' && item.calendar_event) {
                const dates = events[item.calendar_event]?.[item.calendar_observed ? 'observed' : 'actual'] || [];
                return dates.find(date => date >= today) || '9999-12-31';
            }
            const recurring = kind === 'holiday' ? Boolean(item.recurring) : item.recurring !== false && item.recurring !== 0;
            const start = recurring || kind === 'holiday' ? item.start : item.starts_on;
            const end = recurring || kind === 'holiday' ? item.end : item.ends_on;
            if (!start || !end) return '9999-12-31';
            if (!recurring) return start;
            const wraps = end < start;
            for (const y of [year - 1, year, year + 1]) {
                if (String(y + Number(wraps)) + '-' + end >= today)
                    return String(y) + '-' + start;
            }
            return '9999-12-31';
        };
        return [...seasons.map(item => ({kind:'season',item})),
            ...holidays.map(item => ({kind:'holiday',item}))]
            .map(entry => ({...entry, date:sortDate(entry.item,entry.kind)}))
            .sort((a,b) => a.date.localeCompare(b.date)
                || (a.kind === b.kind ? 0 : a.kind === 'season' ? -1 : 1)
                || String(a.item.name).localeCompare(String(b.item.name))
                || String(a.item.id).localeCompare(String(b.item.id)));
    };
    const calendarToday = () => {
        const now = new Date();
        return [now.getFullYear(),String(now.getMonth()+1).padStart(2,'0'),String(now.getDate()).padStart(2,'0')].join('-');
    };
    const calendarEventCatalog = JSON.parse($('calendar-events').dataset.events || '{}');
    const calendarHolidays = () => state.sitePayload?.holidays || state.pricingHolidays;
    const holidayDateLabel = holiday => {
        if (holiday.calendar_event) {
            const date = (calendarEventCatalog[holiday.calendar_event]?.[holiday.calendar_observed ? 'observed' : 'actual'] || []).find(d=>d>=calendarToday());
            return (date ? dateLabel(date) + ' · ' : '') + 'Repeats yearly';
        }
        return dateLabel(holiday.start) + (holiday.end === holiday.start ? '' : ' – ' + dateLabel(holiday.end)) + (holiday.recurring ? ' · annually' : '');
    };
    const makeSeasonChoice = season => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'cpr-season-choice';
        if (String(season.id) === String(state.seasonId)) button.classList.add('is-selected');
        button.setAttribute('aria-pressed', String(String(season.id) === String(state.seasonId)));
        const words = document.createElement('span');
        const name = document.createElement('strong');
        name.textContent = season.name;
        const dates = document.createElement('small');
        dates.textContent = formatRange(season);
        words.append(name, dates);
        const arrow = document.createElement('span');
        arrow.textContent = '›';
        arrow.className = 'cpr-calendar-arrow';
        arrow.setAttribute('aria-hidden', 'true');
        button.append(words, arrow);
        button.addEventListener('click', () => {
            if (pickerBusy()) return;
            if (String(season.id) !== $('bulk-season').value) {
                $('bulk-season').value = String(season.id);
                $('bulk-season').dispatchEvent(new Event('change'));
            }
        });
        return button;
    };
    const makeHolidayChoice = holiday => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'cpr-season-choice cpr-holiday-choice';
        button.disabled = $('manage-holidays').disabled;
        const words = document.createElement('span');
        const name = document.createElement('strong');
        name.textContent = holiday.name;
        const dates = document.createElement('small');
        dates.textContent = holidayDateLabel(holiday);
        const type = document.createElement('small');
        type.className = 'cpr-calendar-kind';
        type.textContent = 'Holiday';
        words.append(name, dates, type);
        const arrow = document.createElement('span');
        arrow.className = 'cpr-calendar-arrow';
        arrow.textContent = '›';
        arrow.setAttribute('aria-hidden', 'true');
        button.append(words, arrow);
        button.addEventListener('click', () => openHolidayDialog(holiday.id));
        return button;
    };
    const renderSeasons = () => {
        const list = $('seasons-list');
        list.replaceChildren();
        if (!state.place) {
            const message = document.createElement('p');
            message.className = 'cpr-muted';
            message.textContent = 'Select a Place to load its seasons and holidays.';
            list.append(message);
            return;
        }
        const legacy = state.placeClosure;
        if (legacy?.reported && (legacy.begins || legacy.ends)) {
            const note = document.createElement('p');
            note.className = 'cpr-muted';
            note.textContent = (legacy.managed_calendar
                ? 'Earlier Scout Report dates (retained for reference; Manage Seasons controls the calendar): '
                : 'Earlier Scout Report dates (confirm in Manage Seasons to publish the operating calendar): ')
                + 'closure begins ' + (legacy.begins || 'not reported')
                + '; closure ends ' + (legacy.ends || 'not reported') + '.';
            list.append(note);
        }
        const entries = calendarEntries(state.seasons, calendarHolidays(), calendarToday(), calendarEventCatalog);
        if (!entries.length) {
            const message = document.createElement('p');
            message.className = 'cpr-muted';
            message.textContent = 'No seasons or holidays yet. Use the Manage buttons above to add dates.';
            list.append(message);
            return;
        }
        for (const entry of entries) list.append(entry.kind === 'season'
            ? makeSeasonChoice(entry.item) : makeHolidayChoice(entry.item));
    };
    const renderEditor = () => {
        if (state.place && state.seasonId && String(state.seasonId) !== $('bulk-season').value
            && state.seasons.some(s => String(s.id) === String(state.seasonId))) {
            $('bulk-season').value = String(state.seasonId);
            loadBulk();
        }
        const season = state.seasons.find(s => String(s.id) === String(state.seasonId));
        const draft = selected();
        const enabled = Boolean((state.site || isMatching()) && season && draft);
        setEditorEnabled(enabled);
        $('season-title').textContent = enabled ? season.name
            : (state.seasonId===0?(state.site?.rate_unit==='day'?'Choose a dated season to edit day-use rates':'Base Rates: select one or more Sites above'):((state.site || isMatching()) ? 'Choose a Season' : 'Select a Site'));
        const repeating = season?.recurring !== false;
        $('start').maxLength = repeating ? 5 : 10;
        $('end').maxLength = repeating ? 5 : 10;
        $('start').placeholder = repeating ? 'MM-DD' : 'YYYY-MM-DD';
        $('end').placeholder = repeating ? 'MM-DD' : 'YYYY-MM-DD';
        $('start').value = enabled
            ? (repeating ? season.start : season.starts_on) || '' : '';
        $('end').value = enabled
            ? (repeating ? season.end : season.ends_on) || '' : '';
        ['weekday', 'weekend', 'holiday', 'vehicle', 'group'].forEach(key => {
            const input = $('rate-' + key);
            input.value = enabled && draft[key] !== '' && draft[key] != null
                ? Number(draft[key]).toFixed(2) : '';
        });
        updateSegments('[data-availability]', enabled ? draft.availability : '');
        syncProfile();
    };

    root.querySelectorAll('[data-cpr-rate]').forEach(input => {
        input.addEventListener('input', event => {
            const draft = selected();
            if (!draft) return;
            const key = event.target.dataset.cprRate;
            draft[key] = event.target.value;
            draft.changed = true;
            status('Unsaved pricing changes.');
            syncSaveButton();
        });
        input.addEventListener('blur', event => {
            if (event.target.value !== '') {
                event.target.value = cleanAmount(event.target.value);
                const draft = selected();
                if (draft) draft[event.target.dataset.cprRate] = event.target.value;
            }
            syncSaveButton();
        });
    });
    root.querySelectorAll('[data-availability]').forEach(button => {
        button.addEventListener('click', () => {
            const draft = selected();
            if (!draft) return;
            draft.availability = button.dataset.availability;
            draft.changed = true;
            updateSegments('[data-availability]', draft.availability);
            status('Unsaved seasonal availability changes.');
            syncSaveButton();
        });
    });
    // The Site fact pills reflect existing records and do not write pricing
    // selectors in this pass. Place-wide season dates stay in Place Admin.
    // Edit Place season definitions without leaving the pricing workspace.
    const seasonDialog = $('season-dialog');
    const seasonForm = $('season-form');
    const seasonChoice = $('season-choose');
    const seasonNotice = text => { $('season-status').textContent = text; };
    const seasonTypeSelect = $('season-name');
    const seasonTypeNames = Array.from(seasonTypeSelect.options, option => option.value).filter(Boolean);
    const normalizeSeasonName = name => String(name || '').trim().toLowerCase().replace(/\s+/g, ' ');

    // Use calendar arithmetic in UTC, independent of browser time zone/DST.
    const nextSeasonDay = value => {
        if (!/^\d{4}-\d{2}-\d{2}$/.test(value || '')) return '';
        const date = new Date(value + 'T00:00:00Z');
        if (!Number.isFinite(date.getTime()) || date.toISOString().slice(0,10) !== value) return '';
        date.setUTCDate(date.getUTCDate() + 1);
        return date.toISOString().slice(0,10);
    };
    const newSeasonDefaults = (seasons, calendarReady) => {
        const active = seasons.filter(s => s.active);
        const dated = active.filter(s => !s.recurring && nextSeasonDay(s.ends_on))
            .map(s => s.ends_on).sort();
        if (calendarReady && dated.length) return {repeat:false,start:nextSeasonDay(dated[dated.length-1])};
        const annual = active.filter(s => s.recurring
            && /^\d{2}-\d{2}$/.test(s.start || '') && nextSeasonDay('2000-' + s.start)
            && /^\d{2}-\d{2}$/.test(s.end || '') && nextSeasonDay('2000-' + s.end));
        if (annual.length && !dated.length) {
            const ends = annual.map(s => s.end).sort();
            const start = nextSeasonDay('2000-' + ends[ends.length-1]).slice(5);
            // A complete annual calendar or cross-year interval may already
            // cover the next date. Do not suggest an overlapping season.
            const occupied = annual.some(s => s.start <= s.end
                ? start >= s.start && start <= s.end : start >= s.start || start <= s.end);
            return {repeat:true,start:occupied?'':start};
        }
        return {repeat:!calendarReady,start:''};
    };
    const syncSeasonEndDate = (start, end, seed = false) => {
        if (start.type !== 'date') {
            end.removeAttribute('min');
            return;
        }
        if (start.value) end.min = start.value;
        else end.removeAttribute('min');
        // Native date pickers open on their populated date, not today's month.
        // Retain any already valid end; seed only blank/earlier values.
        if (seed && start.value && (!end.value || end.value < start.value)) end.value = start.value;
    };
    const setSeasonDateMode = (clear = false) => {
        const repeating = $('season-repeat').checked;
        $('season-start-label').textContent = repeating
            ? 'Starts (MM-DD)' : 'Starts (year included)';
        $('season-end-label').textContent = repeating
            ? 'Ends (MM-DD)' : 'Ends (year included)';
        for (const id of ['season-start', 'season-end']) {
            const el = $(id);
            const old = el.value;
            el.type = repeating ? 'text' : 'date';
            el.maxLength = repeating ? 5 : 10;
            el.placeholder = repeating ? '05-21' : 'YYYY-MM-DD';
            if (clear) el.value = '';
            else el.value = old;
        }
        syncSeasonEndDate($('season-start'),$('season-end'));
    };
    $('season-repeat').addEventListener('change', () => setSeasonDateMode(true));
    $('season-start').addEventListener('input', () => syncSeasonEndDate($('season-start'),$('season-end'),true));
    $('season-start').addEventListener('change', () => syncSeasonEndDate($('season-start'),$('season-end'),true));
    const fillSeasonForm = id => {
        const data = state.allSeasons.find(s => String(s.id) === String(id));
        seasonChoice.value = data ? String(data.id) : '';
        $('season-dialog-title').textContent = data ? 'Edit Season' : 'Add Season';
        const matchedType = seasonTypeNames.find(name => normalizeSeasonName(name) === normalizeSeasonName(data?.name));
        seasonTypeSelect.value = matchedType || '';
        seasonTypeSelect.options[0].textContent = data && !matchedType
            ? 'Classify existing season: ' + data.name : 'Choose a season type';
        const defaults = data ? null : newSeasonDefaults(state.allSeasons,state.calendarReady);
        $('season-repeat').checked = data ? Boolean(data.recurring) : defaults.repeat;
        setSeasonDateMode(true);
        $('season-start').value = data ? (data.recurring ? data.start : data.starts_on) || '' : defaults.start;
        $('season-end').value = data ? (data.recurring ? data.end : data.ends_on) || '' : '';
        syncSeasonEndDate($('season-start'),$('season-end'),!data);
        $('season-active').checked = data ? Boolean(data.active) : true;
        $('season-default').checked = data
            ? Boolean(data.default) : state.seasons.length === 0;
        seasonNotice(data && !matchedType
            ? 'Choose a season type for this existing record. Its dates, rates and Site assignments are retained until you change them.'
            : (state.calendarReady
                ? 'Use full calendar dates for published seasons, or Repeat annually for year-independent dates.'
                : 'Year-specific seasons require the new SQL migration. Recurring MM-DD seasons can still be edited.'));
    };
    const openSeasonDialog = (id = '') => {
        if (!state.place || !state.seasonVersion || state.saving) return;
        if (changesForSave().length) {
            status('Save or cancel your current Site prices before changing the Place seasons.', true);
            return;
        }
        seasonChoice.replaceChildren();
        const fresh = document.createElement('option');
        fresh.value = '';
        fresh.textContent = '+ New season';
        seasonChoice.append(fresh);
        for (const season of state.allSeasons) {
            const option = document.createElement('option');
            option.value = String(season.id);
            option.textContent = season.name + ' · ' + formatRange(season) + (season.active ? '' : ' (inactive)');
            seasonChoice.append(option);
        }
        fillSeasonForm(id);
        seasonDialog.showModal();
    };
    $('edit-season').addEventListener('click', () => openSeasonDialog(state.seasonId));
    $('manage-seasons').addEventListener('click', () => {
        openSeasonDialog(state.seasonId || state.allSeasons[0]?.id || '');
    });
    seasonChoice.addEventListener('change', () => fillSeasonForm(seasonChoice.value));
    $('season-cancel').addEventListener('click', () => seasonDialog.close());
    seasonForm.addEventListener('submit', async event => {
        event.preventDefault();
        if (!state.place || !state.seasonVersion || state.saving) return;
        const name = $('season-name').value.trim();
        const start = $('season-start').value.trim();
        const end = $('season-end').value.trim();
        const repeating = $('season-repeat').checked;
        const validDate = value => {
            if (repeating) {
                if (!/^\d{2}-\d{2}$/.test(value)) return false;
                const [month, day] = value.split('-').map(Number);
                const date = new Date(Date.UTC(2000, month - 1, day));
                return date.getUTCMonth() + 1 === month && date.getUTCDate() === day;
            }
            if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) return false;
            const [year, month, day] = value.split('-').map(Number);
            const date = new Date(Date.UTC(year, month - 1, day));
            return date.getUTCFullYear() === year
                && date.getUTCMonth() + 1 === month && date.getUTCDate() === day;
        };
        if (!seasonTypeNames.includes(name)) {
            seasonNotice('Choose a season type.');
            return;
        }
        if ((!repeating && (!start || !end || end < start))
            || (start === '') !== (end === '')
            || (start !== '' && (!validDate(start) || !validDate(end)))) {
            seasonNotice(repeating
                ? 'Use valid MM-DD dates for an annually repeating season.'
                : 'Enter valid start/end dates including the year, with end after start.');
            return;
        }
        if (!repeating && !state.calendarReady) {
            seasonNotice('Apply the year-specific season SQL migration before saving these dates.');
            return;
        }
        const previous = state.allSeasons.find(
            season => String(season.id) === seasonChoice.value
        );
        const season = {
            id: previous?.id || 0, name, start, end,
            recurring: repeating,
            active: $('season-active').checked,
            default: $('season-default').checked,
            sort_order: previous?.sort_order
                ?? ((Math.max(0, ...state.allSeasons.map(s => Number(s.sort_order) || 0))) + 10),
            notes: previous?.notes || '',
            source_url: previous?.source_url || '',
        };
        const placeBefore = {...state.place};
        const selectedSiteId = state.site?.id || 0;
        const previousMode = isMatching();
        const previousFilters = {...state.matchingFilters};
        state.saving = true;
        $('season-save').disabled = true;
        setEditorEnabled(Boolean(selected()));
        seasonNotice('Saving season...');
        try {
            const response = await fetch(endpoint, {
                method: 'POST',
                cache: 'no-store',
                credentials: 'same-origin',
                headers: {'Content-Type': 'application/json', Accept: 'application/json'},
                body: JSON.stringify({
                    action: 'save-season',
                    csrf_token: $('csrf').value,
                    place_id: placeBefore.id,
                    season_version: state.seasonVersion,
                    season,
                }),
            });
            const result = await response.json();
            if (!response.ok || result.success !== true) {
                throw new Error(result.message || 'Season was not saved.');
            }
            seasonDialog.close();
            await loadPlace(placeBefore);
            if (previousMode) {
                state.matchingFilters = previousFilters;
                $('site').value = 'matching';
                await loadSelectedSite();
            }
            if (!state.place || Number(state.place.id) !== Number(placeBefore.id)) {
                throw new Error('Season saved, but Place data could not be reloaded.');
            }
            if (selectedSiteId && state.sites.some(x => Number(x.id) === Number(selectedSiteId))) {
                $('site').value = String(selectedSiteId);
                await loadSelectedSite();
                if (!state.sitePayload?.version) {
                    throw new Error('Season saved. Site pricing could not reload; refresh the page.');
                }
            }
            state.seasonId = state.seasons.find(x =>
                Number(x.id) === Number(result.season_id)
            )?.id ?? state.seasonId;
            renderSeasons();
            renderEditor();
            status('Season saved. Pricing and availability can now be edited here.');
        } catch (error) {
            seasonNotice('Unable to finish: ' + String(error.message || error));
            status('Season save needs attention: ' + String(error.message || error), true);
        } finally {
            state.saving = false;
            $('season-save').disabled = false;
            setEditorEnabled(Boolean(selected()));
        }
    });

    $('cancel').addEventListener('click', () => {
        if (isMatching() && state.place) {
            loadMatchingDrafts();
            status('Unsaved matching Site changes discarded.');
            return;
        }
        if (!state.site || !state.place) {
            $('place-search').value = '';
            state.place = null;
            resetSiteSelection();
            status('No pending changes.');
            return;
        }
        loadSelectedSite().then(() => status('Unsaved edits discarded; existing Site pricing reloaded.'));
    });
    // Matching Sites is a mode of the SAME editor, not a second pricing form.
    // The existing capacity, parking, utility and price controls are reused.
    const loadMatchingDrafts = () => {
        if (!isMatching()) return;
        const previousSeason = state.seasonId;
        const rule = matchingRule();
        state.site = null;
        state.sitePayload = null;
        state.drafts = new Map();
        state.baselines = new Map();
        for (const season of state.seasons) {
            const period = rule?.seasons?.find(p =>
                Number(p.season_id) === Number(season.id));
            const extra = rule?.vehicle_seasons?.find(p =>
                Number(p.season_id) === Number(season.id));
            const values = {
                weekday: period?.price ?? '',
                weekend: period?.weekend_price ?? '',
                holiday: period?.holiday_price ?? '',
                vehicle: extra?.price ?? '',
                group: '',
                availability: '',
                start: season.start,
                end: season.end,
            };
            state.drafts.set(String(season.id), {...values});
            state.baselines.set(String(season.id), {...values});
        }
        state.seasonId = state.seasons.some(s =>
            String(s.id) === String(previousSeason))
            ? previousSeason : state.seasons[0]?.id ?? null;
        updateSegments('[data-equipment]', state.matchingFilters.equipment);
        updateSegments('[data-capacity]', state.matchingFilters.capacity);
        updateSegments('[data-layout]', state.matchingFilters.layout);
        updateSegments('[data-utility]', state.matchingFilters.utility);
        setSiteSummary();
        renderSeasons();
        renderEditor();
    };

    const refreshMatchingCount = async () => {
        const request = ++state.groupPreviewSeq;
        state.matchingCount = 0;
        state.matchingUnknown = 0;
        syncSaveButton();
        if (!state.place || !isMatching()) {
            $('matching-count').textContent = '';
            return;
        }
        $('matching-count').textContent = 'Checking matching Sites...';
        try {
            const result = await api({
                ajax: 'group-preview',
                place_id: state.place.id,
                category: state.matchingFilters.capacity,
                hookups: state.matchingFilters.utility,
                layout: state.matchingFilters.layout,
                site_type: state.matchingFilters.equipment,
            });
            if (request !== state.groupPreviewSeq || !isMatching()) return;
            state.matchingCount = Number(result.matched_count) || 0;
            state.matchingUnknown = Number(result.uncertain_count) || 0;
            $('matching-count').textContent =
                state.matchingCount + ' Sites match'
                + (state.matchingUnknown
                    ? '; ' + state.matchingUnknown + ' missing attributes' : '');
            syncSaveButton();
        } catch (error) {
            if (request !== state.groupPreviewSeq) return;
            $('matching-count').textContent = 'Match unavailable';
            status(error.message, true);
            syncSaveButton();
        }
    };

    root.querySelectorAll('[data-capacity], [data-layout], [data-utility], [data-equipment]')
        .forEach(button => {
            button.addEventListener('click', () => {
                if (!isMatching() || !state.place || state.saving) return;
                const field = button.dataset.capacity !== undefined ? 'capacity'
                    : button.dataset.layout !== undefined ? 'layout'
                    : button.dataset.equipment !== undefined ? 'equipment' : 'utility';
                const chosen = button.dataset[field];
                if (changesForSave().length && !window.confirm(
                    'Changing the matching filters will discard unsaved prices and availability. Continue?'
                )) return;
                state.matchingFilters[field] =
                    state.matchingFilters[field] === chosen ? '' : chosen;
                loadMatchingDrafts();
                refreshMatchingCount();
                status('Edit the rates below to price the matching Sites.'
                    + ' Click an availability button only if you want to change those Site statuses.');
            });
        });

    const saveMatchingRates = async changes => {
        if (!state.place || !isMatching() || state.matchingCount < 1
            || !state.groupVersion) return;
        const statuses = changes.filter(x => x.availability);
        if (statuses.length && !window.confirm(
            'Apply the selected availability status to ' + state.matchingCount
            + ' matching Sites in ' + statuses.length
            + ' season(s)? This will replace those Sites’ current seasonal statuses.'
        )) return;

        const placeBefore = {...state.place};
        const filters = {...state.matchingFilters};
        const chosenSeason = state.seasonId;
        let version = state.groupVersion;
        let completed = 0;
        state.saving = true;
        $('place-search').disabled = true;
        $('site').disabled = true;
        setEditorEnabled(Boolean(selected()));
        try {
            for (const change of changes) {
                const draft = state.drafts.get(String(change.season_id));
                if (!draft) continue;
                const rates = {};
                for (const key of ['weekday', 'weekend', 'holiday', 'vehicle']) {
                    const value = draft[key];
                    if (value !== '' && (value == null
                        || !Number.isFinite(Number(value)) || Number(value) < 0
                        || Number(value) > 999999.99)) {
                        throw new Error('Invalid ' + key + ' amount in season #' + change.season_id);
                    }
                    rates[key] = value === '' || value == null ? '' : Number(value).toFixed(2);
                }
                status('Saving matching Site rates for season ' + change.season_id + '...');
                const response = await fetch(endpoint, {
                    method: 'POST', credentials: 'same-origin',
                    cache: 'no-store',
                    headers: {'Content-Type': 'application/json', Accept: 'application/json'},
                    body: JSON.stringify({
                        action: 'save-group',
                        csrf_token: $('csrf').value,
                        place_id: placeBefore.id,
                        group_version: version,
                        group: {
                            category: filters.capacity,
                            hookups: filters.utility,
                            layout: filters.layout,
                            site_type: filters.equipment,
                            season_id: Number(change.season_id),
                            rates,
                            apply_availability: Boolean(change.availability),
                            availability: change.availability || '',
                        },
                    }),
                });
                const data = await response.json();
                if (!response.ok || data.success !== true) {
                    throw new Error(data.message || 'Matching Site rates were not saved.');
                }
                version = data.version;
                completed++;
                // The next season save uses the returned version, preventing
                // an earlier save from being mistakenly treated as a conflict.
            }
            await loadPlace(placeBefore);
            state.matchingFilters = filters;
            $('site').value = 'matching';
            await loadSelectedSite();
            state.seasonId = chosenSeason;
            renderSeasons();
            renderEditor();
            status('Saved matching Site rates for ' + completed
                + ' season(s), covering ' + state.matchingCount
                + ' Sites. Individual Site overrides remain unchanged.');
        } catch (error) {
            status('Saved ' + completed + ' season(s). '
                + 'Remaining changes were not saved: ' + String(error.message || error), true);
        } finally {
            state.saving = false;
            $('place-search').disabled = false;
            $('site').disabled = !state.sites.length;
            setEditorEnabled(Boolean(selected()));
        }
    };

    // One Place-wide holiday calendar; each Site's holiday amount remains
    // independent. This is the sole holiday date editing workflow.
    const holidayDialog = $('holiday-dialog');
    const holidayRows = $('holiday-rows');
    const holidayStatus = message => {
        $('holiday-status').textContent = message;
    };
    const namedRowsBefore = new Map();
    const namedChoices = [...$('calendar-events').querySelectorAll('[data-calendar-event]')];
    const syncNamedChoices = () => {
        const selected = new Set([...holidayRows.querySelectorAll('[data-calendar-event]')].map(row=>row.dataset.calendarEvent));
        for (const check of namedChoices) check.checked = selected.has(check.dataset.calendarEvent);
    };
    const addHolidayRow = (item = {}) => {
        const row = document.createElement('div');
        row.className = 'cpr-holiday-row';
        row.dataset.holidayId = String(item.id || '');
        if (item.calendar_event && calendarEventCatalog[item.calendar_event]) {
            const event = calendarEventCatalog[item.calendar_event];
            row.dataset.calendarEvent = item.calendar_event;
            row.classList.add('cpr-named-holiday-row');
            const words = document.createElement('span');
            const name = document.createElement('strong');
            const date = document.createElement('small');
            const label = document.createElement('label');
            const observed = document.createElement('input');
            observed.type = 'checkbox';
            observed.dataset.holidayField = 'calendar_observed';
            observed.checked = Boolean(item.calendar_observed);
            label.append(observed,document.createTextNode(' Federal observed date'));
            label.hidden = event.kind !== 'federal';
            const update = () => {
                name.textContent = event.name;
                date.textContent = holidayDateLabel({calendar_event:item.calendar_event,calendar_observed:observed.checked});
            };
            observed.addEventListener('change',update);
            update();
            words.append(name,date);
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'cpr-ghost';
            remove.textContent = 'Remove';
            remove.addEventListener('click',()=>{row.remove();syncNamedChoices();});
            row.append(words,label,remove);
            holidayRows.append(row);
            syncNamedChoices();
            return row;
        }

        const fields = [
            ['Name', 'name', 'Thanksgiving', String(item.name || '')],
            ['Start', 'start', item.recurring ? 'MM-DD' : 'YYYY-MM-DD', String(item.start || '')],
            ['End', 'end', item.recurring ? 'MM-DD' : 'YYYY-MM-DD', String(item.end || '')],
        ];
        for (const [label, key, placeholder, value] of fields) {
            const container = document.createElement('label');
            const title = document.createElement('span');
            title.textContent = label;
            const input = document.createElement('input');
            input.type = 'text';
            input.dataset.holidayField = key;
            input.maxLength = key === 'name' ? 100 : 10;
            input.placeholder = placeholder;
            input.value = value;
            container.append(title, input);
            row.append(container);
        }
        const recurring = document.createElement('label');
        recurring.className = 'cpr-holiday-recurring';
        const check = document.createElement('input');
        check.type = 'checkbox';
        check.dataset.holidayField = 'recurring';
        check.checked = Boolean(item.recurring);
        check.addEventListener('change', () => {
            row.querySelector('[data-holiday-field="start"]').placeholder =
                check.checked ? 'MM-DD' : 'YYYY-MM-DD';
            row.querySelector('[data-holiday-field="end"]').placeholder =
                check.checked ? 'MM-DD' : 'YYYY-MM-DD';
        });
        const checkLabel = document.createElement('span');
        checkLabel.textContent = 'Repeats yearly';
        recurring.append(check, checkLabel);
        row.append(recurring);
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'cpr-ghost';
        remove.textContent = 'Remove';
        remove.setAttribute('aria-label', 'Remove holiday dates');
        remove.addEventListener('click', () => row.remove());
        row.append(remove);
        holidayRows.append(row);
        return row;
    };

    const openHolidayDialog = (id = null) => {
        if (!state.place || state.saving || !(state.sitePayload?.version || state.groupVersion)) return;
        if (changesForSave().length || bulkDirty() || profileDirty() || reportDirty()) {
            status('Save or cancel unsaved changes before editing Place holiday dates.', true);
            return;
        }
        holidayRows.replaceChildren();
        namedRowsBefore.clear();
        let selectedRow = null;
        for (const entry of calendarEntries([], calendarHolidays(), calendarToday(), calendarEventCatalog)) {
            if (entry.item.calendar_event) namedRowsBefore.set(entry.item.calendar_event,entry.item);
            const row = addHolidayRow(entry.item);
            if (id !== null && String(entry.item.id) === String(id)) selectedRow = row;
        }
        syncNamedChoices();
        $('calendar-events').open = !holidayRows.childElementCount;
        holidayStatus('Use YYYY-MM-DD for specific dates, or MM-DD with Repeats yearly.');
        holidayDialog.showModal();
        if (selectedRow) selectedRow.querySelector('[data-holiday-field="name"],button')?.focus();
    };
    $('manage-holidays').addEventListener('click', () => openHolidayDialog());
    $('holiday-add').addEventListener('click', () => addHolidayRow());
    for (const check of namedChoices) check.addEventListener('change',()=>{
        const id = check.dataset.calendarEvent;
        if (check.checked) {
            if (![...holidayRows.querySelectorAll('[data-calendar-event]')].some(row=>row.dataset.calendarEvent===id))
                addHolidayRow(namedRowsBefore.get(id) || {calendar_event:id});
        } else {
            for (const row of holidayRows.querySelectorAll('[data-calendar-event]')) if (row.dataset.calendarEvent===id) {
                namedRowsBefore.set(id,{id:row.dataset.holidayId,calendar_event:id,calendar_observed:row.querySelector('[data-holiday-field="calendar_observed"]').checked});
                row.remove();
            }
        }
        syncNamedChoices();
    });
    $('holiday-cancel').addEventListener('click', () => holidayDialog.close());
    $('holiday-save').addEventListener('click', async () => {
        if (!state.place || state.saving || !(state.sitePayload?.version || state.groupVersion)) return;
        const holidaySiteId = state.sitePayload?.version && state.site ? state.site.id : 0;
        const holidayVersion = holidaySiteId ? state.sitePayload.version : state.groupVersion;
        const placeBefore = {...state.place};
        const choiceBefore = $('site').value;
        const seasonBefore = state.seasonId;
        const filtersBefore = {...state.matchingFilters};
        const holidays = [];
        for (const row of holidayRows.querySelectorAll('.cpr-holiday-row')) {
            const field = name => row.querySelector('[data-holiday-field="' + name + '"]');
            if (row.dataset.calendarEvent) {
                const id = row.dataset.calendarEvent;
                holidays.push({id:row.dataset.holidayId || '',name:calendarEventCatalog[id].name,
                    calendar_event:id,calendar_observed:field('calendar_observed').checked});
                continue;
            }
            const name = field('name').value.trim();
            const start = field('start').value.trim();
            const end = field('end').value.trim();
            const recurring = field('recurring').checked;
            const format = recurring ? /^\d{2}-\d{2}$/ : /^\d{4}-\d{2}-\d{2}$/;
            if (!name || !format.test(start) || !format.test(end)) {
                holidayStatus('Enter each holiday name and valid start/end dates.');
                return;
            }
            holidays.push({
                id: row.dataset.holidayId || '',
                name, start, end, recurring,
            });
        }
        const saveButton = $('holiday-save');
        saveButton.disabled = true;
        holidayStatus('Saving holiday dates to this Place...');
        try {
            const response = await fetch(endpoint, {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: {'Content-Type': 'application/json', Accept: 'application/json'},
                body: JSON.stringify({
                    action: 'save-holidays',
                    csrf_token: $('csrf').value,
                    place_id: state.place.id,
                    site_id: holidaySiteId,
                    version: holidayVersion,
                    holidays,
                }),
            });
            const data = await response.json();
            if (!response.ok || data.success !== true) {
                throw new Error(data.message || 'Holiday dates were not saved.');
            }
            await loadPlace(placeBefore);
            state.matchingFilters = filtersBefore;
            $('site').value = choiceBefore;
            await loadSelectedSite();
            if (state.seasons.some(season => String(season.id) === String(seasonBefore))) {
                state.seasonId = seasonBefore;
                renderSeasons();
                renderEditor();
            }
            holidayDialog.close();
            status('Saved ' + Number(data.holidays_saved) + ' holiday date period(s) for this Place.');
        } catch (error) {
            holidayStatus('Not saved: ' + String(error.message || 'Unexpected error.'));
        } finally {
            saveButton.disabled = false;
        }
    });

    $('report-save').addEventListener('click', async () => {
        if (!state.place || !state.reportFacts || !reportDirty() || state.reportSaving || state.profileSaving || state.saving) return;
        const changes = reportChanges();
        for (const [key, answer] of Object.entries(changes)) {
            if (answer.state === 'answered' && (answer.value === null || answer.value === '')) {
                reportStatus('Choose an answer for ' + state.reportFacts.fields[key].label + '.', true);
                return;
            }
        }
        state.reportSaving = true;
        $('place-search').disabled = true;
        syncProfile();
        syncSaveButton();
        syncReportFacts();
        reportStatus('Saving shared Scout Report answers...');
        try {
            const response = await fetch(endpoint, {
                method:'POST', credentials:'same-origin', cache:'no-store',
                headers:{'Content-Type':'application/json', Accept:'application/json'},
                body:JSON.stringify({action: 'save-report-facts', csrf_token: $('csrf').value,
                    place_id:state.place.id, report_version:state.reportFacts.version, changes}),
            });
            const data = await response.json();
            if (!response.ok || data.success !== true || !data.report_facts) throw new Error(data.message || 'Scout Report answers were not saved.');
            state.reportFacts = data.report_facts;
            state.reportDraft = cloneAnswers(data.report_facts.answers);
            renderReportFacts();
            reportStatus('Saved. These answers are now shared with Edit Place and the Scout Report.');
        } catch (error) {
            reportStatus(error.message, true);
        } finally {
            state.reportSaving = false;
            $('place-search').disabled = false;
            syncProfile();
            syncSaveButton();
            syncReportFacts();
        }
    });
    $('profile-save').addEventListener('click', async () => {
        if (!state.place || !state.profile?.editable || state.profileSaving || state.reportSaving || state.saving || !profileDirty()) return;
        if (changesForSave().length || bulkDirty()) {
            profileStatus('Save or cancel pending Site changes before saving Place pricing.', true);
            return;
        }
        const profile = readProfile();
        for (const unit of profileUnits) for (const bound of ['min','max']) {
            const field = $('profile-' + unit + '-' + bound);
            if (!field.validity.valid) { profileStatus('Enter valid amounts or leave them blank.', true); return; }
        }
        for (const unit of profileUnits) {
            const {min,max} = profile.ranges[unit];
            if (min !== null && max !== null && min > max) {
                profileStatus('Minimum cannot exceed maximum for ' + unit + ' pricing.', true); return;
            }
        }
        if (!$('profile-url').validity.valid) { profileStatus('Enter a valid source URL.', true); return; }
        const placeBefore = {...state.place};
        const choice = $('site').value;
        const filters = {...state.matchingFilters};
        const chosenSeason = state.seasonId;
        state.profileSaving = true;
        $('place-search').disabled = true;
        $('site').disabled = true;
        setEditorEnabled(Boolean(selected()));
        profileStatus('Saving Place pricing...');
        try {
            const response = await fetch(endpoint, {
                method: 'POST', credentials: 'same-origin', cache: 'no-store',
                headers: {'Content-Type':'application/json', Accept:'application/json'},
                body: JSON.stringify({action: 'save-profile', csrf_token: $('csrf').value,
                    place_id: placeBefore.id, profile_version: state.profile.version, profile}),
            });
            const data = await response.json();
            if (!response.ok || data.success !== true) throw new Error(data.message || 'Place pricing was not saved.');
            // Refresh all rate revision tokens after the shared document changes.
            await loadPlace(placeBefore);
            if (!state.profile) throw new Error('Saved, but could not reload. Refresh this page before editing again.');
            if (choice && Array.from($('site').options).some(option => option.value === choice)) {
                state.matchingFilters = filters;
                $('site').value = choice;
                await loadSelectedSite();
                if (chosenSeason) state.seasonId = chosenSeason;
                renderSeasons();
                renderEditor();
            }
            profileStatus('Place pricing saved.');
        } catch (error) {
            profileStatus(error.message, true);
        } finally {
            state.profileSaving = false;
            $('place-search').disabled = false;
            $('site').disabled = !state.sites.length;
            setEditorEnabled(Boolean(selected()));
        }
    });
    $('save').addEventListener('click', async () => {
        if (state.profileSaving || state.reportSaving || profileDirty()) return;
        const changes = changesForSave();
        if (isMatching()) {
            if (changes.length && !state.saving) {
                await saveMatchingRates(changes);
            }
            return;
        }
        if (!state.place || !state.site || !state.sitePayload?.version
            || !changes.length || state.saving) return;
        for (const change of changes) {
            if (!change.rates) continue;
            for (const [key, value] of Object.entries(change.rates)) {
                if (value === '') continue;
                if (!Number.isFinite(Number(value)) || Number(value) < 0
                    || Number(value) > 999999.99) {
                    status('Enter a valid ' + key + ' rate between $0 and $999,999.99.', true);
                    return;
                }
            }
        }
        state.saving = true;
        $('place-search').disabled = true;
        $('site').disabled = true;
        syncSaveButton();
        setEditorEnabled(Boolean(selected()));
        status('Saving ' + changes.length + ' season' +
            (changes.length === 1 ? '' : 's') + ' for ' + state.site.label + '...');
        try {
            const response = await fetch(endpoint, {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json'
                },
                body: JSON.stringify({
                    action: 'save',
                    csrf_token: $('csrf').value,
                    place_id: state.place.id,
                    site_id: state.site.id,
                    version: state.sitePayload.version,
                    changes,
                })
            });
            const data = await response.json();
            if (!response.ok || data.success !== true) {
                throw new Error(data.message || 'Pricing save was not confirmed.');
            }
            await loadSelectedSite();
            if (state.site && state.sitePayload) state.site.picker_rates = state.sitePayload.rates_by_season || {};
            await loadBulk();
            if (!state.sitePayload?.version) {
                throw new Error('The save completed, but the updated pricing could not be reloaded. Refresh before changing it again.');
            }
            status('Saved ' + Number(data.seasons_saved || 0) +
                ' season(s) for ' + state.site.label + '.');
        } catch (error) {
            status('Not saved: ' + String(error.message || 'Unknown error.'), true);
        } finally {
            state.saving = false;
            $('place-search').disabled = false;
            $('site').disabled = !state.sites.length;
            setEditorEnabled(Boolean(selected()));
        }
    });
    // Reservation requirements share the existing Place/Site picker and
    // calendars, but never modify the Site's rate or Scout Report answers.
    let ruleId = '', ruleSites = [];
    const ruleDialog = $('rule-dialog');
    const selectedIds = () => isMultiple() ? [...state.bulkIds].map(Number)
        : (state.site ? [Number(state.site.id)] : []);
    const fillRuleOptions = (node, items, chosen, label) => {
        node.replaceChildren();
        for (const item of items) {
            const opt = document.createElement('option');
            opt.value = String(item.id);
            opt.textContent = label(item);
            opt.selected = chosen.map(String).includes(opt.value);
            node.append(opt);
        }
    };
    const chosenOptions = node => [...node.selectedOptions].map(o => o.value);
    const ruleMessage = (message, error = false) => {
        $('rule-dialog-status').textContent = message;
        $('rule-dialog-status').dataset.error = error ? '1' : '0';
    };
    const ruleTargetLabel = ids => {
        const labels = ids.map(id => state.sites.find(s => Number(s.id) === Number(id))?.label || 'Site #' + id);
        return labels.length > 6 ? labels.slice(0,6).join(', ') + ' + ' + (labels.length-6) + ' more' : labels.join(', ');
    };
    const renderReservationRules = () => {
        const snapshot = state.reservationRules;
        $('reservation-rules').hidden = !state.place || !snapshot;
        $('rule-add').disabled = !snapshot?.editable;
        const list = $('reservation-rule-list');
        list.replaceChildren();
        if (!snapshot) return;
        if (!snapshot.editable) {
            list.textContent = 'Existing pricing needs review before reservation requirements can be edited.';
            return;
        }
        if (!snapshot.rules.length) list.textContent = 'No reservation requirements recorded.';
        snapshot.rules.forEach((rule,index) => {
            const row = document.createElement('div');
            row.className = 'cpr-season-choice';
            const words = document.createElement('span');
            const name = document.createElement('strong');
            name.textContent = rule.name;
            const description = document.createElement('small');
            description.textContent = snapshot.descriptions[index] || '';
            const scope = document.createElement('small');
            const seasons = rule.season_ids.map(id => state.allSeasons.find(s => Number(s.id) === id)?.name || 'Season #' + id);
            scope.textContent = (rule.site_ids.length ? ruleTargetLabel(rule.site_ids) : 'Entire Place')
                + ' · ' + (seasons.length ? seasons.join(', ') : 'All seasons');
            words.append(name,description,scope);
            if (rule.overrides?.length) {
                const override = document.createElement('small');
                override.textContent = 'Replaces: ' + rule.overrides.map(id => snapshot.rules.find(r => r.id === id)?.name || id).join(', ');
                words.append(override);
            }
            const edit = document.createElement('button');
            edit.type = 'button'; edit.className = 'cpr-ghost'; edit.textContent = 'Edit';
            edit.addEventListener('click', () => openReservationRule(rule));
            const remove = document.createElement('button');
            remove.type = 'button'; remove.className = 'cpr-ghost'; remove.textContent = 'Remove';
            remove.addEventListener('click', () => {
                if (!canEditReservationRule()) return;
                if (window.confirm('Remove reservation requirement "' + rule.name + '"?')) saveReservationRule({operation:'delete',id:rule.id});
            });
            row.append(words,edit,remove);
            list.append(row);
        });
    };
    const canEditReservationRule = () => {
        if (!state.place || !state.reservationRules?.editable || pickerBusy() || state.ruleSaving) return false;
        if (changesForSave().length || bulkDirty() || profileDirty() || reportDirty()) {
            $('rule-status').textContent = 'Save or discard your other changes first.';
            return false;
        }
        return true;
    };
    const syncRuleForm = () => {
        const when = $('rule-when').value;
        $('rule-weekdays').hidden = when !== 'weekdays';
        $('rule-holidays-wrap').hidden = when !== 'holiday';
        $('rule-dates').hidden = when !== 'dates';
        const conditional = when === 'holiday' && $('rule-holiday-block').value !== '';
        $('rule-holiday-block-wrap').hidden = when !== 'holiday';
        $('rule-holiday-block-help').hidden = !conditional;
        $('rule-trigger-wrap').hidden = when === 'always' || conditional;
        $('rule-together-wrap').hidden = when === 'always' || conditional;
        const fmt = $('rule-recurring').checked ? 'MM-DD' : 'YYYY-MM-DD';
        $('rule-start').placeholder = $('rule-end').placeholder = fmt;
        $('rule-start').maxLength = $('rule-end').maxLength = $('rule-recurring').checked ? 5 : 10;
        $('rule-use-selection').hidden = $('rule-scope').value !== 'selected' || !selectedIds().length;
        $('rule-site-summary').textContent = $('rule-scope').value === 'place' ? ''
            : (ruleSites.length ? ruleTargetLabel(ruleSites) : 'Select Sites using the existing Site picker first.');
    };
    const openReservationRule = rule => {
        if (!canEditReservationRule()) return;
        ruleId = rule?.id || '';
        ruleSites = rule ? [...rule.site_ids] : selectedIds();
        $('rule-name').value = rule?.name || '';
        $('rule-scope').value = ruleSites.length ? 'selected' : 'place';
        fillRuleOptions($('rule-seasons'),state.allSeasons.filter(s=>s.active || rule?.season_ids.includes(Number(s.id))),rule?.season_ids || [],s=>s.name + (s.active?'':' (archived)'));
        fillRuleOptions($('rule-holidays'),state.pricingHolidays,rule?.holiday_ids || [],h=>h.name + ' · ' + holidayDateLabel(h));
        $('rule-when').value = rule?.when || 'always';
        $('rule-trigger').value = rule?.trigger || 'any_night';
        $('rule-together').checked = Boolean(rule?.require_together);
        $('rule-holiday-block').value = rule?.holiday_block || '';
        $('rule-effective-from').value = rule?.effective_from || '';
        $('rule-effective-through').value = rule?.effective_through || '';
        for (const day of $('rule-weekdays').querySelectorAll('input')) day.checked = Boolean(rule?.weekdays.includes(Number(day.value)));
        $('rule-minimum').value = rule?.minimum_nights ?? '';
        $('rule-recurring').checked = Boolean(rule?.period?.recurring);
        $('rule-start').value = rule?.period?.start || '';
        $('rule-end').value = rule?.period?.end || '';
        fillRuleOptions($('rule-overrides'),state.reservationRules.rules.filter(r=>r.id!==ruleId),rule?.overrides || [],r=>r.name + ' · ' + (r.site_ids.length ? ruleTargetLabel(r.site_ids) : 'Entire Place'));
        $('rule-notes').value = rule?.notes || '';
        $('rule-source').value = rule?.source_url || '';
        $('rule-verified').value = rule?.verified_on || '';
        ruleMessage('');
        syncRuleForm();
        ruleDialog.showModal();
    };
    const saveReservationRule = async change => {
        if (state.ruleSaving || !state.place || !state.reservationRules?.editable) return;
        const placeBefore = {...state.place};
        const choiceBefore = $('site').value;
        const seasonBefore = state.seasonId;
        const bulkBefore = [...state.bulkIds];
        const filtersBefore = {...state.matchingFilters};
        state.ruleSaving = true;
        $('rule-save').disabled = $('rule-cancel').disabled = true;
        $('rule-add').disabled = true;
        $('place-search').disabled = true;
        syncBulk();
        let saved = false;
        try {
            const response = await fetch(endpoint,{
                method:'POST',credentials:'same-origin',cache:'no-store',
                headers:{'Content-Type':'application/json',Accept:'application/json'},
                body:JSON.stringify({action:'save-reservation-rule',csrf_token:$('csrf').value,
                    place_id:placeBefore.id,rule_version:state.reservationRules.version,change})
            });
            const data = await response.json();
            if (!response.ok || data.success !== true) throw new Error(data.message || 'Reservation requirement was not saved.');
            saved = true;
            if (ruleDialog.open) ruleDialog.close();
            await loadPlace(placeBefore);
            if (!state.place || !state.reservationRules) throw new Error('Refresh the page to reload the saved requirement.');
            state.matchingFilters = filtersBefore;
            if (state.seasons.some(s=>String(s.id)===String(seasonBefore))) {
                state.seasonId = seasonBefore;
                $('bulk-season').value = String(seasonBefore);
            }
            if (choiceBefore && [...$('site').options].some(o=>o.value===choiceBefore)) {
                $('site').value = choiceBefore;
                await loadSelectedSite();
            }
            await loadBulk();
            if (isMultiple()) {
                state.bulkIds = new Set(bulkBefore.filter(bulkEligible));
                renderBulkSites();
            }
            renderSeasons();
            renderEditor();
            $('rule-status').textContent = change.operation === 'delete' ? 'Requirement removed.' : 'Requirement saved.';
        } catch (error) {
            const message = (saved ? 'Saved, but reload failed: ' : 'Not saved: ') + error.message;
            if (ruleDialog.open) ruleMessage(message,true); else $('rule-status').textContent = message;
        } finally {
            state.ruleSaving = false;
            $('rule-save').disabled = $('rule-cancel').disabled = false;
            $('rule-add').disabled = !state.reservationRules?.editable;
            $('place-search').disabled = false;
            syncBulk();
        }
    };
    $('rule-add').addEventListener('click', () => openReservationRule(null));
    for (const id of ['rule-when','rule-scope','rule-recurring','rule-holiday-block']) $(id).addEventListener('change',syncRuleForm);
    $('rule-use-selection').addEventListener('click',()=>{ ruleSites = selectedIds(); syncRuleForm(); });
    $('rule-cancel').addEventListener('click',()=>ruleDialog.close());
    ruleDialog.addEventListener('cancel',event=>{ if(state.ruleSaving) event.preventDefault(); });
    $('rule-form').addEventListener('submit',event=>{
        event.preventDefault();
        if (state.ruleSaving) return;
        const when = $('rule-when').value;
        const sites = $('rule-scope').value === 'selected' ? ruleSites : [];
        if ($('rule-scope').value === 'selected' && !sites.length) { ruleMessage('Select Sites before adding a Site-specific rule.',true); return; }
        const holidayBlock = when === 'holiday' ? $('rule-holiday-block').value : '';
        const rule = {
            name:$('rule-name').value.trim(),site_ids:sites,
            season_ids:chosenOptions($('rule-seasons')).map(Number),when,
            trigger:when==='always'||holidayBlock?'any_night':$('rule-trigger').value,
            weekdays:when==='weekdays'?[...$('rule-weekdays').querySelectorAll('input:checked')].map(n=>Number(n.value)):[],
            holiday_ids:when==='holiday'?chosenOptions($('rule-holidays')):[],
            period:when==='dates'?{start:$('rule-start').value.trim(),end:$('rule-end').value.trim(),recurring:$('rule-recurring').checked}:null,
            require_together:Boolean(holidayBlock)||(when!=='always' && $('rule-together').checked),
            holiday_block:holidayBlock,
            effective_from:$('rule-effective-from').value,
            effective_through:$('rule-effective-through').value,
            minimum_nights:$('rule-minimum').value===''?null:Number($('rule-minimum').value),
            overrides:chosenOptions($('rule-overrides')),
            notes:$('rule-notes').value,source_url:$('rule-source').value.trim(),verified_on:$('rule-verified').value
        };
        saveReservationRule({operation:'save',id:ruleId,rule});
    });

    // Group-size schedules use the same picker, revision and save endpoint.
    const occupancyDialog = $('occupancy-dialog');
    let occupancyRow = null, occupancyIds = [], occupancyConvert = false, extendedFlat = false, occupancyRenderKey = '';
    const extendedUnits = ['week','month','stay','season'];
    const occupancyUnitLabels = {night:'night',day:'day',week:'week',month:'month',stay:'stay',season:'season'};
    const occupancyScheduleKeys = ['price','weekend_price','holiday_price'];
    const occupancyScheduleLabels = ['Base rate','Weekend rate','Holiday rate'];
    const occupancyLabel = (tag, message) => {
        const node = document.createElement(tag);
        node.textContent = message;
        return node;
    };
    const occupancyMessage = (message,error=false) => {
        $('occupancy-dialog-status').textContent=message;
        $('occupancy-dialog-status').dataset.error=error?'1':'0';
    };
    const occupancyButton = (label,action) => {
        const b=occupancyLabel('button',label);
        b.type='button'; b.className='cpr-ghost'; b.addEventListener('click',action);
        return b;
    };
    const renderOccupancyPricing = () => {
        if (!occupancyDialog) return;
        const snapshot=state.occupancyPricing;
        $('occupancy-pricing').hidden=!state.place || !snapshot;
        $('occupancy-add').disabled=!snapshot?.editable;
        if ($('extended-add')) $('extended-add').disabled=!snapshot?.editable;
        const selected=selectedIds();
        const renderKey=JSON.stringify([state.place?.id,snapshot?.version,snapshot?.editable,selected]);
        if(renderKey===occupancyRenderKey) return;
        occupancyRenderKey=renderKey;
        const list=$('occupancy-list');
        list.replaceChildren();
        const extendedList=$('extended-list');
        if (extendedList) extendedList.replaceChildren();
        if (!snapshot) return;
        if (!snapshot.editable) { list.textContent='Switch to valid Detailed pricing to edit exact rates.'; return; }
        if (extendedList) {
            for (const row of snapshot.extended || []) {
                const card=document.createElement('div'); card.className='cpr-season-choice';
                const words=document.createElement('span');
                words.append(occupancyLabel('strong',row.name),occupancyLabel('small',(row.match.site_ids.length?ruleTargetLabel(row.match.site_ids):'Entire Place')+' · '+money(row.price)+' / '+row.unit));
                card.append(words,occupancyButton('Edit',()=>openOccupancy(row,false,true)),occupancyButton('Remove',()=>{
                    if(occupancyCanEdit() && window.confirm('Remove this extended-stay rate?')) saveOccupancy({operation:'delete',id:row.id,extended_flat:true});
                }));
                extendedList.append(card);
            }
            if(!extendedList.childElementCount) extendedList.append(occupancyLabel('p','No flat extended-stay rates recorded.'));
        }
        if (!snapshot.rows.length) list.append(occupancyLabel('p','No group-size rates recorded.'));
        for (const row of snapshot.rows) {
            const card=document.createElement('div'); card.className='cpr-season-choice';
            const words=document.createElement('span');
            words.append(occupancyLabel('strong',row.name),occupancyLabel('small',ruleTargetLabel(row.match.site_ids)));
            for(const tier of row.occupancy_tiers) {
                const bounds=tier.min_people+' to '+(tier.max_people??'Site capacity');
                words.append(occupancyLabel('small',bounds+' people · '+money(tier.price)+' / '+row.unit));
            }
            card.append(words,occupancyButton('Edit',()=>openOccupancy(row)),occupancyButton('Remove',()=>{
                if (occupancyCanEdit() && window.confirm('Remove these group-size rates? Inherited rates may apply again.')) {
                    saveOccupancy({operation:'delete',id:row.id});
                }
            }));
            list.append(card);
        }
        // Explicitly offer existing flat rows for conversion. No rate is
        // converted until the user saves the complete tier schedule.
        for (const row of (snapshot.convertible || []).filter(r=>selected.length && r.match.site_ids.length===selected.length && r.match.site_ids.every(id=>selected.includes(Number(id))))) {
            const card=document.createElement('div'); card.className='cpr-season-choice';
            const words=document.createElement('span');
            words.append(occupancyLabel('strong',row.name || 'Flat rate'),occupancyLabel('small',ruleTargetLabel(row.match.site_ids)+' · Per '+row.unit));
            card.append(words,occupancyButton('Convert to group-size rates',()=>openOccupancy(row,true)));
            list.append(card);
        }
    };
    const occupancyCanEdit = () => {
        if (!state.occupancyPricing?.editable || pickerBusy()) return false;
        if (changesForSave().length || bulkDirty() || profileDirty() || reportDirty()) {
            $('occupancy-status').textContent='Save or discard your other changes first.';
            return false;
        }
        return true;
    };
    const occupancyField = (label,type,value,min,max,step) => {
        const wrap=occupancyLabel('label',label);
        const node=document.createElement('input');
        node.type=type; node.value=value??'';
        if (min!==undefined) node.min=String(min);
        if (max!==undefined) node.max=String(max);
        if (step!==undefined) node.step=String(step);
        if (type==='number') node.inputMode=step===1?'numeric':'decimal';
        wrap.append(node); return {wrap,node};
    };
    const makeOccupancySchedule = (parent,values={}) => {
        const grid=document.createElement('div'); grid.className='cpr-report-grid';
        const fields={};
        occupancyScheduleKeys.forEach((key,index)=>{
            const {wrap,node}=occupancyField(occupancyScheduleLabels[index],'number',values[key],0,999999.99,.01);
            fields[key]=node; grid.append(wrap);
        });
        parent.append(grid);
        return ()=>Object.fromEntries(occupancyScheduleKeys.map(key=>[key,fields[key].value===''?null:Number(fields[key].value)]));
    };
    const occupancyReaders=new Map();
    const occupancyTier = (value={}) => {
        const card=document.createElement('fieldset');
        const legend=occupancyLabel('legend','Group-size tier');
        const min=occupancyField('From people','number',value.min_people??1,1,100000,1);
        const max=occupancyField('Through people (blank = Site capacity)','number',value.max_people,1,100000,1);
        min.node.required=true;
        if (extendedFlat) card.append(occupancyLabel('legend','Published rate')); else card.append(legend,min.wrap,max.wrap);
        const readBase=makeOccupancySchedule(card,value);
        const extras=document.createElement('details');
        extras.append(occupancyLabel('summary','Season and holiday rates'));
        const holidayFields={};
        for(const holiday of state.pricingHolidays) {
            const {wrap,node}=occupancyField(holiday.name+' rate','number',value.holiday_prices?.[holiday.id],0,999999.99,.01);
            holidayFields[holiday.id]=node;
            extras.append(wrap);
        }
        const periods=document.createElement('div'); extras.append(periods);
        const seasonReaders=new Map();
        const addPeriod=period=>{
            const section=document.createElement('fieldset');
            const season=state.allSeasons.find(s=>Number(s.id)===Number(period.season_id));
            section.append(occupancyLabel('legend',season?.name || (period.season_id?'Season #'+period.season_id:(period.name||'Date-specific rate')+' · '+period.start+' to '+period.end)));
            const read=makeOccupancySchedule(section,period);
            const key=period.season_id!=null?'season:'+period.season_id:'dates:'+JSON.stringify([period.start,period.end,period.recurring,period.name]);
            if(seasonReaders.has(key)) return;
            seasonReaders.set(key,()=>({...period,...read()}));
            section.append(occupancyButton('Remove season rate',()=>{seasonReaders.delete(key);section.remove();}));
            periods.append(section);
        };
        for(const period of value.seasons||[]) addPeriod(period);
        const seasonSelect=document.createElement('select');
        fillRuleOptions(seasonSelect,state.allSeasons.filter(s=>s.active),[],s=>s.name);
        extras.append(seasonSelect,occupancyButton('Add season rate',()=>{
            if(seasonSelect.value) addPeriod({season_id:Number(seasonSelect.value)});
        }));
        card.append(extras);
        const read=()=>({
            min_people:Number(min.node.value),max_people:max.node.value===''?null:Number(max.node.value),...readBase(),
            holiday_prices:Object.fromEntries(Object.entries(holidayFields).filter(([,n])=>n.value!=='').map(([id,n])=>[id,Number(n.value)])),
            seasons:[...seasonReaders.values()].map(fn=>fn())
        });
        occupancyReaders.set(card,read);
        if(!extendedFlat) card.append(occupancyButton('Remove tier',()=>{occupancyReaders.delete(card);card.remove();}));
        $('occupancy-tiers').append(card);
    };
    const syncOccupancySites=()=>{
        const entire=extendedFlat && $('extended-scope')?.value==='place';
        $('occupancy-sites').textContent=entire?'Entire Place':(occupancyIds.length?ruleTargetLabel(occupancyIds):'Select Sites in the existing Site picker.');
        $('occupancy-use-selection').hidden=entire || occupancyConvert || !selectedIds().length;
    };
    const syncStayTerms=(terms=null)=>{
        if(!$('stay-terms')) return;
        const unit=$('occupancy-unit').value;
        const enabled=extendedUnits.includes(unit);
        $('stay-terms').hidden=!enabled;
        $('stay-terms').disabled=!enabled;
        if(!enabled) { $('stay-period').required=false; return; }
        const basis=$('stay-basis');
        const choices={week:['unknown','fixed_nights'],month:['unknown','fixed_nights','calendar_month'],stay:['unknown','fixed_nights','whole_stay'],season:['unknown','whole_season']}[unit];
        const labels={unknown:'Not reported',fixed_nights:'Fixed number of nights',calendar_month:'Calendar month',whole_stay:'Entire stay',whole_season:'Entire season'};
        const prior=terms?.billing_basis ?? basis.value;
        basis.replaceChildren();
        for(const value of choices) {const opt=occupancyLabel('option',labels[value]);opt.value=value;basis.append(opt);}
        basis.value=choices.includes(prior)?prior:'unknown';
        if(terms) { $('stay-period').value=terms.period_nights??''; $('stay-min').value=terms.min_nights??''; $('stay-max').value=terms.max_nights??''; }
        const fixed=basis.value==='fixed_nights';
        $('stay-period-wrap').hidden=!fixed;
        $('stay-period').required=fixed;
        $('stay-period').disabled=!fixed;
        if(fixed && unit==='week') $('stay-period').value=7;
        $('stay-period').readOnly=unit==='week';
    };
    const readStayTerms=()=>{
        if(!$('stay-terms') || !extendedUnits.includes($('occupancy-unit').value)) return undefined;
        const basis=$('stay-basis').value;
        const number=id=>$(id).value===''?null:Number($(id).value);
        return {billing_basis:basis,period_nights:basis==='fixed_nights'?number('stay-period'):null,min_nights:number('stay-min'),max_nights:number('stay-max')};
    };
    const openOccupancy=(row=null,convert=false,extended=false)=>{
        if(!occupancyCanEdit()) return;
        occupancyRow=row; occupancyConvert=convert; extendedFlat=extended;
        occupancyIds=row?[...row.match.site_ids]:selectedIds();
        if(!extended && !occupancyIds.length) { $('occupancy-status').textContent='Select at least one Site first.'; return; }
        if($('extended-scope-wrap')) { $('extended-scope-wrap').hidden=!extended; $('extended-scope').value=occupancyIds.length?'selected':'place'; }
        $('occupancy-title').textContent=extended?'Extended-stay pricing':'Group-size pricing';
        $('occupancy-add-tier').hidden=extended;
        $('occupancy-save').textContent=extended?'Save extended-stay rate':'Save group-size rates';
        if(convert && !window.confirm('Convert this flat rate to group-size tiers? Its existing schedule will be copied into the first tier. Changes take effect only when you save.')) return;
        $('occupancy-name').value=row?.name||(extended?'Extended-stay rate':'Group-size rate');
        for(const opt of $('occupancy-unit').options) opt.disabled=extended&&!extendedUnits.includes(opt.value);
        $('occupancy-unit').value=row?.unit||(extended?'week':(state.site?.rate_unit==='day'?'day':'night'));
        syncStayTerms(row?.stay_terms || {billing_basis:'unknown',period_nights:null,min_nights:null,max_nights:null});
        $('occupancy-unit').disabled=convert;
        $('occupancy-notes').value=row?.notes||'';
        $('occupancy-source').value=row?.source_url||'';
        $('occupancy-verified').value=row?.verified_on||'';
        $('occupancy-tiers').replaceChildren(); occupancyReaders.clear();
        const tiers=extended?[row||{}]:convert?[{min_people:1,max_people:null,...Object.fromEntries(['price','weekend_price','holiday_price','holiday_prices','seasons'].map(k=>[k,row[k]]))}]:row?.occupancy_tiers||[{min_people:1,max_people:null}];
        tiers.forEach(occupancyTier);
        syncOccupancySites(); occupancyMessage(''); occupancyDialog.showModal();
    };
    const saveOccupancy=async change=>{
        if (!occupancyCanEdit()) return;
        const placeBefore={...state.place},choiceBefore=$('site').value,seasonBefore=state.seasonId;
        const bulkBefore=[...state.bulkIds],filtersBefore={...state.matchingFilters};
        state.ruleSaving=true;
        $('occupancy-save').disabled=$('occupancy-cancel').disabled=true;
        $('place-search').disabled=true; syncBulk();
        let saved=false;
        try {
            const response=await fetch(endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',
                headers:{'Content-Type':'application/json',Accept:'application/json'},
                body:JSON.stringify({action:'save-occupancy-pricing',csrf_token:$('csrf').value,
                    place_id:placeBefore.id,occupancy_version:state.occupancyPricing.version,change})});
            const data=await response.json();
            if(!response.ok||data.success!==true) throw new Error(data.message||'Group-size pricing not saved.');
            saved=true;
            if(occupancyDialog.open) occupancyDialog.close();
            await loadPlace(placeBefore);
            if(!state.place||!state.occupancyPricing) throw new Error('Refresh to reload saved pricing.');
            state.matchingFilters=filtersBefore;
            if(state.seasons.some(s=>String(s.id)===String(seasonBefore))) {
                state.seasonId=seasonBefore; $('bulk-season').value=String(seasonBefore);
            }
            if(choiceBefore&&[...$('site').options].some(o=>o.value===choiceBefore)) {
                $('site').value=choiceBefore; await loadSelectedSite();
            }
            await loadBulk();
            if(isMultiple()) { state.bulkIds=new Set(bulkBefore.filter(bulkEligible)); renderBulkSites(); }
            renderSeasons(); renderEditor();
            $('occupancy-status').textContent=change.extended_flat?(change.operation==='delete'?'Extended-stay rate removed.':'Extended-stay rate saved.'):(change.operation==='delete'?'Group-size rates removed.':'Group-size rates saved.');
        } catch(error) {
            const message=(saved?'Saved, but reload failed: ':'Not saved: ')+error.message;
            if(occupancyDialog.open) occupancyMessage(message,true); else $('occupancy-status').textContent=message;
        } finally {
            state.ruleSaving=false;
            $('occupancy-save').disabled=$('occupancy-cancel').disabled=false;
            $('place-search').disabled=false; syncBulk();
        }
    };
    if(occupancyDialog) {
        $('occupancy-add').addEventListener('click',()=>openOccupancy());
        $('extended-add')?.addEventListener('click',()=>openOccupancy(null,false,true));
        $('extended-scope')?.addEventListener('change',syncOccupancySites);
        $('occupancy-unit').addEventListener('change',()=>syncStayTerms());
        $('stay-basis')?.addEventListener('change',()=>syncStayTerms());
        $('occupancy-use-selection').addEventListener('click',()=>{occupancyIds=selectedIds();syncOccupancySites();});
        $('occupancy-add-tier').addEventListener('click',()=>{
            if(occupancyReaders.size>=20) {occupancyMessage('Maximum 20 tiers.',true);return;}
            const last=[...occupancyReaders.values()].at(-1)?.();
            if(last&&last.max_people===null) {occupancyMessage('Set the previous tier maximum before adding another.',true);return;}
            occupancyTier({min_people:last?last.max_people+1:1,max_people:null}); occupancyMessage('');
        });
        $('occupancy-cancel').addEventListener('click',()=>occupancyDialog.close());
        occupancyDialog.addEventListener('cancel',event=>{if(state.ruleSaving)event.preventDefault();});
        $('occupancy-form').addEventListener('submit',event=>{
            event.preventDefault();
            const ids=extendedFlat&&$('extended-scope').value==='place'?[]:occupancyIds;
            if(!occupancyReaders.size || (!ids.length && !(extendedFlat&&$('extended-scope').value==='place'))) {occupancyMessage('Select Sites and enter a rate.',true);return;}
            const rates=[...occupancyReaders.values()].map(fn=>fn());
            saveOccupancy({operation:'save',id:occupancyRow?.id||'',convert_flat:occupancyConvert,extended_flat:extendedFlat,
                site_ids:ids,unit:$('occupancy-unit').value,name:$('occupancy-name').value.trim(),
                ...(extendedFlat?{schedule:rates[0]}:{tiers:rates}),stay_terms:readStayTerms(),notes:$('occupancy-notes').value,
                source_url:$('occupancy-source').value.trim(),verified_on:$('occupancy-verified').value});
        });
    }

    // Fee metadata never writes the canonical Scout Report amounts or rates.
    const feeDialog=$('fee-dialog');
    let feeId='', feeSites=[];
    const feeBasisLabels={unknown:'Not reported',reservation:'Per reservation',stay:'Per stay',night:'Per night',day:'Per day',week:'Per week',month:'Per month',season:'Per season',person:'Per person',person_night:'Per person / night',person_day:'Per person / day',vehicle:'Per vehicle',vehicle_night:'Per vehicle / night',vehicle_day:'Per vehicle / day',extra_vehicle_night:'Per extra vehicle / night',extra_vehicle_stay:'Per extra vehicle / stay',pass:'Per pass',kwh:'Per kilowatt-hour',gallon:'Per gallon',percent:'Percentage'};
    const feeStatusLabels={unknown:'Not reported',required:'Required',conditional:'Conditional',optional:'Optional',included:'Included in rate',not_charged:'Not charged'};
    const feeOptions=(node,options,chosen)=>{
        node.replaceChildren();
        for(const [value,label] of Object.entries(options)) {
            const opt=occupancyLabel('option',label);opt.value=value;node.append(opt);
        }
        if(Object.hasOwn(options,chosen)) node.value=chosen;
    };
    const feeMessage=(message,error=false)=>{
        $('fee-dialog-status').textContent=message;
        $('fee-dialog-status').dataset.error=error?'1':'0';
    };
    const feeCanEdit=()=>{
        if(!state.place || !state.feePolicies?.editable || pickerBusy()) return false;
        if(changesForSave().length || bulkDirty() || profileDirty() || reportDirty()) {
            $('fee-status').textContent='Save or discard your other changes first.';
            return false;
        }
        return true;
    };
    const renderFeePolicies=()=>{
        if(!feeDialog) return;
        const snapshot=state.feePolicies;
        $('fee-policies').hidden=!state.place||!snapshot;
        $('fee-add').disabled=!snapshot?.editable;
        const list=$('fee-list');list.replaceChildren();
        if(!snapshot) return;
        if(!snapshot.editable) {list.textContent='Review invalid pricing before editing fee policies.';return;}
        if(!snapshot.rows.length) list.append(occupancyLabel('p','No additional fee policies recorded.'));
        for(const row of snapshot.rows) {
            const card=document.createElement('div');card.className='cpr-season-choice';
            const words=document.createElement('span');
            const amount=row.amount_source==='report'?'Scout Report amount':row.amount_source==='vehicle_rate'?'Existing extra vehicle rate':row.amount==null?'Amount not reported':row.basis==='percent'?row.amount+'%':money(row.amount);
            words.append(occupancyLabel('strong',row.name),occupancyLabel('small',(row.site_ids.length?ruleTargetLabel(row.site_ids):'Entire Place')+' · '+feeStatusLabels[row.status]),
                occupancyLabel('small',amount+' · '+feeBasisLabels[row.basis]));
            if(row.season_ids?.length) words.append(occupancyLabel('small','Seasons: '+row.season_ids.map(id=>state.allSeasons.find(s=>Number(s.id)===id)?.name||'Season #'+id).join(', ')));
            if(row.kind==='discount') words.append(occupancyLabel('small','Discount: '+(snapshot.discount_categories[row.discount_category]||row.discount_category)+' · '+(snapshot.discount_targets[row.discount_target]||row.discount_target)));
            card.append(words,occupancyButton('Edit',()=>openFee(row)),occupancyButton('Remove',()=>{
                if(feeCanEdit() && window.confirm('Remove this fee policy? Existing Scout Report amounts and rate schedules will remain.')) saveFee({operation:'delete',id:row.id});
            }));
            list.append(card);
        }
    };
    const syncFeeFields=()=>{
        const kind=$('fee-kind').value;
        const discount=kind==='discount';
        const applicability=$('fee-applicability');
        for(const opt of applicability.options) opt.disabled=discount&&!['conditional','unknown'].includes(opt.value);
        if(discount && !['conditional','unknown'].includes(applicability.value)) applicability.value='conditional';
        const status=applicability.value;
        $('fee-discount-wrap').hidden=!discount;
        $('fee-discount-category').disabled=$('fee-discount-target').disabled=!discount;
        const field=state.feePolicies.catalog[kind]?.field;
        const sourceOptions=field?{report:'Existing Scout Report amount'}:{fixed:'Enter amount'};
        if(kind==='extra_vehicle') sourceOptions.vehicle_rate='Existing extra vehicle rate';
        const priorSource=$('fee-amount-source').value;
        feeOptions($('fee-amount-source'),sourceOptions,priorSource);
        const source=$('fee-amount-source').value;
        const allowed=Object.fromEntries(Object.entries(feeBasisLabels).filter(([key])=>{
            if(source==='vehicle_rate') return key==='extra_vehicle_night';
            if(kind==='tax') return ['unknown','percent','night','stay','person_night'].includes(key);
            if(discount) return ['unknown','percent','night','stay'].includes(key);
            if(key==='percent') return false;
            if(key==='kwh') return kind==='electricity';
            if(key==='gallon') return kind==='water';
            if(key.startsWith('extra_vehicle_')) return kind==='extra_vehicle';
            return true;
        }));
        const priorBasis=$('fee-basis').value;
        feeOptions($('fee-basis'),allowed,priorBasis);
        const basis=$('fee-basis').value;
        const show=(id,visible,control)=>{$(id).hidden=!visible;$(control).disabled=!visible;};
        const fixed=source==='fixed'&&!['included','not_charged'].includes(status);
        show('fee-amount-wrap',fixed,'fee-amount');
        $('fee-amount').step=basis==='percent'?'.0001':'.01';
        $('fee-amount').max=basis==='percent'?'100':'999999.99';
        show('fee-vehicles-wrap',kind==='extra_vehicle','fee-vehicles');
        show('fee-validity-wrap',basis==='pass','fee-validity');
        show('fee-tax-wrap',kind==='tax'&&basis==='percent','fee-tax-base');
        show('fee-refund-wrap',kind==='deposit','fee-refund');
        $('fee-condition').required=status==='conditional';
        $('fee-amount-help').textContent=source==='report'?'Edit the amount in the existing '+(kind==='reservation'?'Reservations / Scout Report':'Place or Site Scout Report')+' fields.':source==='vehicle_rate'?'Uses the existing extra-vehicle rate in Rates & Closures.':fixed?(basis==='percent'?'Enter the published percentage, not a dollar amount. Leave blank if unknown.':'USD; leave blank if the amount is not reported.'):'No additional charge is entered.';
        const selected=$('fee-scope').value==='selected';
        $('fee-sites').textContent=selected?(feeSites.length?ruleTargetLabel(feeSites):'Select Sites first using the Site picker.'):'Entire Place';
        $('fee-use-selection').hidden=!selected||!selectedIds().length;
    };
    const openFee=(row=null)=>{
        if(!feeCanEdit()) return;
        feeId=row?.id||'';feeSites=row?[...row.site_ids]:selectedIds();
        feeOptions($('fee-kind'),Object.fromEntries(Object.entries(state.feePolicies.catalog).map(([key,v])=>[key,v.label])),row?.kind||'reservation');
        $('fee-name').value=row?.name||state.feePolicies.catalog[$('fee-kind').value].label;
        $('fee-scope').value=feeSites.length?'selected':'place';
        fillRuleOptions($('fee-seasons'),state.allSeasons.filter(s=>s.active||row?.season_ids?.includes(Number(s.id))),row?.season_ids||[],s=>s.name+(s.active?'':' (archived)'));
        feeOptions($('fee-discount-category'),state.feePolicies.discount_categories,row?.discount_category||'senior');
        feeOptions($('fee-discount-target'),state.feePolicies.discount_targets,row?.discount_target||'lodging');
        $('fee-applicability').value=row?.status||'unknown';
        syncFeeFields();
        if(row) {
            $('fee-amount-source').value=row.amount_source;syncFeeFields();
            $('fee-basis').value=row.basis;syncFeeFields();
        }
        $('fee-amount').value=row?.amount??'';
        $('fee-vehicles').value=row?.included_vehicles??'';
        $('fee-validity').value=row?.valid_days??'';
        $('fee-tax-base').value=row?.tax_base||'unknown';
        $('fee-refund').value=row?.refundability||'unknown';
        $('fee-condition').value=row?.condition||'';
        $('fee-notes').value=row?.notes||'';
        $('fee-source').value=row?.source_url||'';
        $('fee-verified').value=row?.verified_on||'';
        syncFeeFields();feeMessage('');feeDialog.showModal();
    };
    const saveFee=async change=>{
        if(!feeCanEdit()) return;
        const placeBefore={...state.place},choiceBefore=$('site').value,seasonBefore=state.seasonId;
        const bulkBefore=[...state.bulkIds],filtersBefore={...state.matchingFilters};
        state.ruleSaving=true;
        $('fee-save').disabled=$('fee-cancel').disabled=$('fee-add').disabled=true;
        $('place-search').disabled=true;syncBulk();
        let saved=false;
        try {
            const response=await fetch(endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',
                headers:{'Content-Type':'application/json',Accept:'application/json'},
                body:JSON.stringify({action:'save-fee-policy',csrf_token:$('csrf').value,
                    place_id:placeBefore.id,fee_version:state.feePolicies.version,change})});
            const data=await response.json();
            if(!response.ok||data.success!==true) throw new Error(data.message||'Fee policy not saved.');
            saved=true;
            if(feeDialog.open) feeDialog.close();
            await loadPlace(placeBefore);
            if(!state.place||!state.feePolicies) throw new Error('Refresh to reload saved fees.');
            state.matchingFilters=filtersBefore;
            if(state.seasons.some(s=>String(s.id)===String(seasonBefore))) {
                state.seasonId=seasonBefore;$('bulk-season').value=String(seasonBefore);
            }
            if(choiceBefore&&[...$('site').options].some(o=>o.value===choiceBefore)) {
                $('site').value=choiceBefore;await loadSelectedSite();
            }
            await loadBulk();
            if(isMultiple()) {state.bulkIds=new Set(bulkBefore.filter(bulkEligible));renderBulkSites();}
            renderSeasons();renderEditor();
            $('fee-status').textContent=change.operation==='delete'?'Fee policy removed.':'Fee policy saved.';
        } catch(error) {
            const message=(saved?'Saved, but reload failed: ':'Not saved: ')+error.message;
            if(feeDialog.open) feeMessage(message,true);else $('fee-status').textContent=message;
        } finally {
            state.ruleSaving=false;
            $('fee-save').disabled=$('fee-cancel').disabled=false;
            $('fee-add').disabled=!state.feePolicies?.editable;
            $('place-search').disabled=false;syncBulk();
        }
    };
    if(feeDialog) {
        $('fee-add').addEventListener('click',()=>openFee());
        $('fee-kind').addEventListener('change',()=>{
            $('fee-name').value=state.feePolicies.catalog[$('fee-kind').value].label;
            $('fee-amount').value='';$('fee-vehicles').value='';$('fee-validity').value='';
            $('fee-tax-base').value='unknown';$('fee-refund').value='unknown';
            if($('fee-kind').value==='discount') $('fee-applicability').value='conditional';
            syncFeeFields();
        });
        for(const id of ['fee-scope','fee-applicability','fee-basis','fee-amount-source']) $(id).addEventListener('change',syncFeeFields);
        $('fee-use-selection').addEventListener('click',()=>{feeSites=selectedIds();syncFeeFields();});
        $('fee-cancel').addEventListener('click',()=>feeDialog.close());
        feeDialog.addEventListener('cancel',event=>{if(state.ruleSaving)event.preventDefault();});
        $('fee-form').addEventListener('submit',event=>{
            event.preventDefault();
            const ids=$('fee-scope').value==='selected'?feeSites:[];
            if($('fee-scope').value==='selected'&&!ids.length) {feeMessage('Select at least one Site.',true);return;}
            const number=id=>$(id).disabled||$(id).value===''?null:Number($(id).value);
            saveFee({operation:'save',id:feeId,policy:{
                kind:$('fee-kind').value,name:$('fee-name').value.trim(),site_ids:ids,
                season_ids:chosenOptions($('fee-seasons')).map(Number),
                discount_category:$('fee-discount-category').disabled?null:$('fee-discount-category').value,
                discount_target:$('fee-discount-target').disabled?null:$('fee-discount-target').value,
                status:$('fee-applicability').value,basis:$('fee-basis').value,amount_source:$('fee-amount-source').value,
                amount:number('fee-amount'),included_vehicles:number('fee-vehicles'),valid_days:number('fee-validity'),
                tax_base:$('fee-tax-base').disabled?'unknown':$('fee-tax-base').value,
                refundability:$('fee-refund').disabled?'unknown':$('fee-refund').value,
                condition:$('fee-condition').value,notes:$('fee-notes').value,
                source_url:$('fee-source').value.trim(),verified_on:$('fee-verified').value
            }});
        });
    }

    // Existing Admin Place links can open the new pricing editor preselected.
    const params = new URLSearchParams(window.location.search);
    const placeId = Number(params.get('place_id') || 0);
    const siteId = Number(params.get('site_id') || 0);
    if (placeId > 0) {
        api({ajax: 'search', q: String(placeId)}).then(data => {
            const place = (data.places || []).find(p => Number(p.id) === placeId);
            if (!place) return;
            return loadPlace(place).then(() => {
                if (siteId > 0 && state.sites.some(s => Number(s.id) === siteId)) {
                    $('site').value = String(siteId);
                    $('site').dispatchEvent(new Event('change'));
                }
            });
        }).catch(() => {});
    }
    renderSeasons();
    renderEditor();
})();
