(() => {
    'use strict';
    const q = (selector) => document.querySelector(selector);
    const search = q('[data-report-target-search]');
    const scope = q('[data-report-target-scope]');
    const source = q('[data-report-target-source]');
    const id = q('[data-report-target-id]');
    const status = q('[data-report-target-status]');
    const placeFields = q('[data-place-update-place-fields]');
    const scopedFields = q('[data-place-update-scoped-fields]');
    const questions = q('[data-scoped-report-questions]');
    const queueInput = q('[data-scoped-answers-json]');
    const notice = q('[data-scoped-field-notice]');
    const bulkConfirmation = q('[data-confirm-all-sites]');
    const submitLabel = q('[data-update-submit-label]');
    const normalSubmitLabel = submitLabel?.textContent;
    const bulkCountInput = document.createElement('input');
    bulkCountInput.type = 'hidden';
    bulkCountInput.name = 'all_sites_count';
    const bulkTargetsInput = document.createElement('input');
    bulkTargetsInput.type = 'hidden';
    bulkTargetsInput.name = 'all_sites_targets';
    let bulkCount = 0;
    const siteIdentityPanel = q('[data-place-update-site-identity]');
    const siteIdentityOutput = q('[data-site-identity-json]');
    const identityControls = {
        name: q('[data-site-identity-name]'),
        type: q('[data-site-identity-type]'),
        coordinates: q('[data-site-identity-coordinates]')
    };
    const targetData = q('#place-update-report-target-data');
    const fieldData = q('#place-update-scoped-fields-data');
    const initialData = q('#place-update-report-initial-data');
    if (![search, scope, source, id, status, placeFields, scopedFields, questions, queueInput, targetData, fieldData].every(Boolean)) return;

    let targets, fields, initial;
    try {
        targets = JSON.parse(targetData.textContent);
        fields = JSON.parse(fieldData.textContent);
        initial = initialData
            ? JSON.parse(initialData.textContent || '{}')
            : {};
    } catch (_) { return; }

    // PHP renders the native select, grouping Place, Facilities, and Sites.
    // There must be no second search control or dynamic replacement.
    const labels = new Map(
        targets.map(t => [`${t.scope}:${t.source}:${t.id}`, t])
    );
    const place = targets.find(t => t.scope === 'place');
    if (!place) return;

    const initialTarget =
        targets.find(target =>
            target.scope === String(initial.scope || 'place')
            && target.source === String(initial.source || 'place')
            && Number(target.id) === Number(initial.id || place.id)
        ) || place;

    search.value = `${initialTarget.scope}:${initialTarget.source}:${initialTarget.id}`;
    if (initial.locked === true) search.disabled = true;

    const form = search.closest('form');
    form?.append(bulkCountInput, bulkTargetsInput);
    const shell = form?.closest('[data-contribution-tabs]');
    const picker = shell?.querySelector('[data-contribution-picker]');
    const targetPanel = search.closest('.place-update-report-target');
    const targetLabel = q('[data-contribution-target-label]');
    const photoTitle = q('[data-contribution-photo-title]');
    const photoButton = q('[data-contribution-photo-button]');
    const scopedTarget = target => target.scope !== 'place';
    const hasScopedTargets = targets.some(scopedTarget);
    const lastByScope = {
        site: targets.find(t => t.scope === 'site'),
        area: targets.find(t => t.scope === 'area')
    };
    if (scopedTarget(initialTarget)) lastByScope[initialTarget.scope] = initialTarget;

    function showMode(mode) {
        if (targetPanel) targetPanel.hidden = mode === 'place' || !hasScopedTargets;
        if (targetLabel) targetLabel.textContent = mode === 'area' ? 'Resource to update' : 'Site to update';
        if (photoTitle) photoTitle.textContent = mode === 'site' ? 'Site photos' : mode === 'area' ? 'Resource photos' : 'Place photos';

        for (const option of search.options) {
            const targetScope = labels.get(option.value)?.scope;
            option.hidden = targetScope !== mode;
            option.disabled = targetScope !== mode;
        }
        const target = mode === 'area' || mode === 'site' ? lastByScope[mode] : place;
        if (!target) return;
        search.value = `${target.scope}:${target.source}:${target.id}`;
        update();
        if (mode === 'site' || mode === 'area') scopedFields.open = true;
    }

    if (picker && initial.locked !== true) {
        const siteButton = picker.querySelector('[data-contribution-mode="site"]');
        const areaButton = picker.querySelector('[data-contribution-mode="area"]');
        if (siteButton) siteButton.disabled = !lastByScope.site;
        if (areaButton) areaButton.disabled = !lastByScope.area;
        // The Resource editor is a separate form. Never carry a Place/Site
        // draft or staged photos into it.
        const resourceLink = picker.querySelector('[data-update-resource-navigation]');
        let edited = false;
        form?.addEventListener('input', () => { edited = true; });
        form?.addEventListener('change', event => { if (event.target !== search) edited = true; });
        resourceLink?.addEventListener('click', event => {
            const stagedPhotos = form?.querySelector('[name="photos_json"]')?.value || '[]';
            if ((edited || stagedPhotos.trim() !== '[]') && !window.confirm('Switch to Resources? Unsaved Place or Site answers and staged photos will not carry over.')) {
                event.preventDefault();
            }
        });
        shell.addEventListener('llama:contribution-mode', event => showMode(event.detail.mode));
    }

    if (photoButton) {
        photoButton.hidden = false;
        photoButton.addEventListener('click', () => q('[data-photo-uploader] [data-photo-files]')?.click());
    }

    // Only user-changed answers belong to a draft. Prefilled Site facts are
    // not submitted unless the contributor explicitly changes them.
    // Switching Sites must never carry over
    // values from a different Site, even while answers remain unsent.
    const initialTargetKey =
        `${initialTarget.scope}:${initialTarget.source}:${initialTarget.id}`;
    const draftsByTarget = new Map();
    const initialAnswers = new Map(
        Object.entries(
            initial.answers && typeof initial.answers === 'object'
                ? initial.answers
                : {}
        ).map(([key, value]) => [key, value])
    );

    if (initialAnswers.size > 0) {
        draftsByTarget.set(initialTargetKey, new Map(initialAnswers));
    }

    let values = new Map();
    let identityCurrent = {};
    const identityDrafts = new Map();
    if (initial.site_identity && typeof initial.site_identity === 'object') {
        identityDrafts.set(initialTargetKey, {...initial.site_identity});
    }
    const identityFields = ['name', 'type', 'coordinates'];

    function identityChanges() {
        if (scope.value !== 'site' || !identityCurrent.label) return {};
        const changed = {};
        for (const key of identityFields) {
            const control = identityControls[key];
            if (!control || control.disabled) continue;
            const next = control.value.trim();
            if (next !== String(identityCurrent[key] || '').trim()) {
                changed[key] = next;
            }
        }
        return changed;
    }

    function syncSiteIdentity() {
        if (!siteIdentityOutput) return 0;
        const changes = identityChanges();
        if (scope.value === 'site') {
            identityDrafts.set(activeTarget, changes);
        }
        siteIdentityOutput.value = Object.keys(changes).length > 0
            ? JSON.stringify(changes) : '';
        updateNotice();
        return Object.keys(changes).length;
    }

    function showSiteIdentity(target) {
        if (!siteIdentityPanel) return;
        const active = Boolean(target && target.scope === 'site' && target.source !== 'all_sites');
        siteIdentityPanel.hidden = !active;
        if (!active) {
            if (siteIdentityOutput) siteIdentityOutput.value = '';
            return;
        }
        siteIdentityPanel.open = true;
        const draft = identityDrafts.get(activeTarget) || {};
        // The async context may not have arrived yet. Never overwrite a
        // saved draft with empty inputs during a Site switch.
        if (!identityCurrent.label) {
            for (const control of Object.values(identityControls)) {
                if (control) {
                    control.disabled = true;
                    control.value = '';
                }
            }
            if (siteIdentityOutput) siteIdentityOutput.value = '';
            return;
        }
        for (const oldOption of identityControls.type?.querySelectorAll('[data-site-existing-type]') || []) {
            oldOption.remove();
        }
        for (const key of identityFields) {
            const control = identityControls[key];
            if (!control) continue;
            const editable = key === 'coordinates'
                ? identityCurrent.editable_coordinates !== false
                : key === 'type' ? Boolean(identityCurrent.editable_type)
                : true;
            control.disabled = !identityCurrent.label || !editable;
            const known = String(identityCurrent[key] ?? '');
            if (key === 'name') control.placeholder = String(identityCurrent.label || 'Site name');
            if (key === 'type' && known && ![...control.options].some(o => o.value === known)) {
                const option = new Option(`Recorded: ${known}`, known);
                option.dataset.siteExistingType = '1';
                control.add(option);
            }
            control.value = Object.prototype.hasOwnProperty.call(draft, key)
                ? draft[key] : known;
        }
        syncSiteIdentity();
    }
    // Every control type is validated by the same canonical PHP parser.
    const supported = new Set(['tri', 'permission', 'rating', 'select', 'text', 'textarea', 'number', 'date', 'url', 'checkbox', 'multiselect', 'email', 'time', 'month_day']);

    // The Place form was rendered by the canonical PHP field renderer.
    // Capture its field elements before the Place section is hidden. These
    // are the ONLY source for scoped control markup, including labels,
    // options, help text and validation attributes.
    const sharedFieldTemplates = new Map();
    const library = placeFields.querySelector('[data-scoped-field-templates]');
    const wrappers = [...(library || placeFields).querySelectorAll('[data-report-field]')];
    const named = [...(library || placeFields).querySelectorAll('input[name], select[name], textarea[name]')];
    for (const f of fields) {
        const direct = wrappers.find(el => el.dataset.reportField === f.key);
        const control = named.find(el => (el.name === f.key || el.name === `${f.key}[]`));
        const wrapper = direct || control?.closest('.contribution-field, .contribution-check');
        if (wrapper) sharedFieldTemplates.set(f.key, wrapper.cloneNode(true));
    }
    const absentTemplates = new Set();
    const unknown = '__LLAMA_UNKNOWN__';
    let activeTarget = '';
    let context = {direct: {}, inherited: {}};
    let contextReady = false;
    let loadSequence = 0;
    const definitions = new Map(fields.map(field => [field.key, field]));

    function eligible(f) {
        if (f.derived || f.location || f.excluded
            || !f.scopes.includes(scope.value) || !supported.has(f.type)) return false;
        if (source.value === 'all_sites' && ['site_number','site_loop','visited_at'].includes(f.key)) return false;
        // The same verified feature-type restriction is applied in PHP
        // moderation. Never display camping/parking Area questions on a
        // Facility marker, or vice versa.
        if (Array.isArray(f.area_feature_types)) {
            const t = labels.get(search.value);
            if (t?.scope !== 'area'
                || !f.area_feature_types.includes(String(t.feature_type || ''))) {
                return false;
            }
        }
        // Type-specific facility observations are only available for their
        // server-provided Area kind, never for other Areas or Sites.
        if (Array.isArray(f.facility_kinds) && f.facility_kinds.length) {
            const t = labels.get(search.value);
            return t?.scope === 'area'
                && t.feature_type === 'facility_area'
                && f.facility_kinds.includes(String(t.facility_kind || ''));
        }
        return true;
    }

    function make(tag, className, text) {
        const el = document.createElement(tag);
        if (className) el.className = className;
        if (text !== undefined) el.textContent = text;
        return el;
    }

    function optionValues(f) {
        if (f.type === 'tri') return {'1': 'Yes', '0': 'No'};
        if (f.type === 'permission') return {'1': 'Yes', '0': 'No', '2': 'Permit', '3': 'Conditional'};
        if (f.type === 'rating') return Object.fromEntries(Array.from({length: 6 - Number(f.rating_min ?? 1)}, (_, i) => { const n = String(i + Number(f.rating_min ?? 1)); return [n,n]; }));
        if (f.type === 'select') return f.options || {};
        return null;
    }

    // Native PHP radio groups are multiple inputs; all other supported
    // controls have a single editable input/select/textarea.
    function scopedControls(card) {
        return [...card.querySelectorAll('input:not([type="hidden"]), select, textarea')];
    }

    function scopedValue(card, f) {
        const controls = scopedControls(card);
        if (f.type === 'multiselect') {
            if (card.querySelector('[data-report-multiselect-unknown]')?.checked) return unknown;
            return controls.filter(el => el.type === 'checkbox' && el.checked
                && !el.matches('[data-report-multiselect-unknown]')).map(el => el.value);
        }
        if (f.type === 'checkbox') return controls.find(el => el.type === 'checkbox')?.checked ? '1' : '0';
        if (card.querySelector('[data-season-picker]')) {
            const month = card.querySelector('[data-season-month]')?.value;
            const day = card.querySelector('[data-season-day]')?.value;
            return month && day ? `${month}-${day}` : '';
        }
        const radio = controls.find(el => el.type === 'radio');
        if (radio) return controls.find(el => el.type === 'radio' && el.checked)?.value || '';
        return controls[0]?.value?.trim() || '';
    }

    function setScopedValue(card, f, value) {
        const precise = card.querySelector('[data-precise-control]');
        if (precise && window.LlamaPreciseInput) {
            window.LlamaPreciseInput.set(precise, value ?? '');
            return;
        }
        const controls = scopedControls(card);
        if (f.type === 'multiselect') {
            for (const control of controls) {
                control.checked = control.matches('[data-report-multiselect-unknown]')
                    ? value === unknown : Array.isArray(value) && value.map(String).includes(control.value);
            }
            return;
        }
        if (f.type === 'checkbox') {
            const control = controls.find(el => el.type === 'checkbox');
            if (control) control.checked = value === '1' || value === 1 || value === true;
            return;
        }
        if (card.querySelector('[data-season-picker]')) {
            const parts = String(value || '').split('-');
            card.querySelector('[data-season-month]').value = parts[0] || '';
            card.querySelector('[data-season-day]').value = parts[1] || '';
            return;
        }
        const radios = controls.filter(el => el.type === 'radio');
        if (radios.length) {
            for (const radio of radios) radio.checked = radio.value === String(value);
            return;
        }
        const control = controls[0];
        if (!control) return;
        if (control.tagName === 'SELECT') {
            for (const option of control.querySelectorAll('[data-scoped-recorded-option]')) option.remove();
            if (value && ![...control.options].some(option => option.value === String(value))) {
                const numericFeet = f.key.endsWith('_feet') && /^-?\d+(?:\.\d+)?$/.test(String(value));
                const option = new Option(numericFeet ? `${Number(value)} ft` : `Recorded: ${value}`, String(value));
                option.dataset.scopedRecordedOption = '1';
                control.append(option);
            }
        }
        control.value = value ?? '';
    }

    function render() {
        questions.replaceChildren();
        absentTemplates.clear();
        const sections = new Map();
        const targetId = activeTarget.replace(/[^a-zA-Z0-9_-]/g, '-');

        // Registry controls eligible fields, scopes and order. PHP-rendered
        // field markup supplies labels, options, help and input semantics.
        for (const f of fields.filter(eligible)) {
            // Mirror the approved Site presentation for Site Update
            // without changing Place/Area storage or scope assignments.
            const siteRule = scope.value === 'site'
                && f.approved_group === 'rules_public';
            const sectionKey = siteRule ? 'site' : (f.layout_section || 'legacy_review');
            const groupKey = siteRule ? 'rules_public' : (f.layout_group || 'review');
            const sectionLabel = siteRule ? 'Site'
                : (f.layout_section_label || 'Legacy Review');
            const groupLabel = siteRule ? 'Rules and Restrictions'
                : (f.layout_group_label || 'Questions for Review');
            let sectionState = sections.get(sectionKey);

            if (!sectionState) {
                // Site details already owns the top-level section. Avoid
                // another nested Site heading and its extra indentation.
                const body = sectionKey === 'site' && scope.value === 'site'
                    ? questions : make('div', 'contribution-section-body');
                if (body !== questions) {
                    const section = make('details', 'contribution-section');
                    section.dataset.scopedMainSection = sectionKey;
                    section.open = true;
                    section.append(make('summary', '', sectionLabel));
                    section.append(body);
                    questions.append(section);
                }
                sectionState = {element: body, groups: new Map()};
                sections.set(sectionKey, sectionState);
            }

            let grid = sectionState.groups.get(groupKey);
            if (!grid) {
                const group = make('details', 'contribution-section');
                group.dataset.scopedSubsection = groupKey;
                group.open = groupKey === 'site_info' || groupKey === 'rules_public';
                group.append(make('summary', '', groupLabel));
                const body = make('div', 'contribution-section-body');
                grid = make('div', 'contribution-grid');
                body.append(grid);
                group.append(body);
                sectionState.element.append(group);
                sectionState.groups.set(groupKey, grid);
            }

            const template = sharedFieldTemplates.get(f.key);
            if (!template) {
                // No synthetic replacement. A missing canonical PHP field is
                // a coverage defect to fix, not a reason to invent another UI.
                absentTemplates.add(f.key);
                const warning = make('p', 'place-report-answer-context',
                    `${f.label}: shared field markup missing. This question cannot be reported until the shared form is corrected.`);
                grid.append(warning);
                continue;
            }

            const card = template.cloneNode(true);
            card.dataset.scopedQuestion = f.key;

            // The Place form can show its own current-answer references.
            // A cloned Area/Site control must show only the selected target's
            // reference context, never the parent Place's reference note.
            for (const reference of card.querySelectorAll('[data-place-report-reference]')) {
                reference.remove();
            }

            // Scoped submissions use scoped_answers_json exclusively.
            // Never send cloned Place fields as extra POST parameters.
            for (const el of card.querySelectorAll('[name]')) el.removeAttribute('name');
            for (const el of card.querySelectorAll('[required]')) el.removeAttribute('required');
            for (const el of card.querySelectorAll('input[type="hidden"]')) el.remove();
            for (const el of card.querySelectorAll('[data-location-field]')) el.removeAttribute('data-location-field');

            // Canonical helpers have IDs used by aria-controls; make cloned
            // IDs unique across the Place form, Areas, and Sites.
            for (const el of card.querySelectorAll('[id]')) {
                const oldId = el.id;
                const newId = `scoped-${targetId}-${oldId}`;
                el.id = newId;
                for (const target of card.querySelectorAll('[aria-controls]')) {
                    if (target.getAttribute('aria-controls') === oldId) {
                        target.setAttribute('aria-controls', newId);
                    }
                }
                for (const toggle of card.querySelectorAll('[data-place-report-help-toggle]')) {
                    if (toggle.dataset.placeReportHelpToggle === oldId) {
                        toggle.dataset.placeReportHelpToggle = newId;
                    }
                }
            }

            // Help icons are wired at initial page load in the Place form.
            // Cloned Area/Site fields are created later, so bind the same
            // expandable helper behavior to each scoped clone.
            for (const toggle of card.querySelectorAll('[data-place-report-help-toggle]')) {
                const panelId = toggle.dataset.placeReportHelpToggle || '';
                const panel = [...card.querySelectorAll('[id]')]
                    .find(element => element.id === panelId);
                if (!panel) continue;
                const toggleHelp = event => {
                    if (event.type === 'keydown' && !['Enter', ' '].includes(event.key)) return;
                    event.preventDefault();
                    event.stopPropagation();
                    const opening = !panel.classList.contains('is-open');
                    for (const other of questions.querySelectorAll('[data-place-report-help-panel].is-open')) {
                        other.classList.remove('is-open');
                    }
                    panel.classList.toggle('is-open', opening);
                    toggle.setAttribute('aria-expanded', opening ? 'true' : 'false');
                    toggle.closest('.place-report-field-help')?.classList.toggle(
                        'is-align-right', toggle.getBoundingClientRect().left > window.innerWidth / 2
                    );
                };
                toggle.addEventListener('click', toggleHelp);
                toggle.addEventListener('keydown', toggleHelp);
            }

            const controls = scopedControls(card);
            if (!controls.length) {
                absentTemplates.add(f.key);
                grid.append(make('p', 'place-report-answer-context',
                    `${f.label}: shared control unavailable for this target.`));
                continue;
            }
            for (const control of controls) {
                control.disabled = false;
                control.setAttribute('autocomplete', 'off');
                if (['radio','checkbox'].includes(control.type)) control.checked = false;
                else control.value = '';
            }

            // An intentionally answered question is sent as this report's
            // observation, even when it confirms the current reference value.
            const controlTargetKey = activeTarget;
            const changed = event => {
                if (controlTargetKey !== activeTarget) return;
                if (event?.target?.type === 'radio' && event.target.checked) {
                    for (const other of scopedControls(card)) {
                        if (other.type === 'radio' && other !== event.target) other.checked = false;
                    }
                }
                if (f.type === 'multiselect' && event?.target?.type === 'checkbox') {
                    if (event.target.matches('[data-report-multiselect-unknown]') && event.target.checked) {
                        for (const option of card.querySelectorAll('[data-place-report-multiselect-option] input')) option.checked = false;
                    } else if (!event.target.matches('[data-report-multiselect-unknown]')) {
                        const unknownOption = card.querySelector('[data-report-multiselect-unknown]');
                        if (unknownOption) unknownOption.checked = false;
                    }
                }
                const value = scopedValue(card, f);
                const reference = currentReference(f);
                const unchangedFact = f.prefill_fact && reference
                    && equalRecordedValue(f, value, reference.value);
                if (value !== '' && !unchangedFact) values.set(f.key, value);
                else values.delete(f.key);
                draftsByTarget.set(activeTarget, new Map(values));
                sync();
                applyDependencies();
            };
            for (const control of controls) {
                control.addEventListener('change', changed);
                if (control.type !== 'radio') control.addEventListener('input', changed);
            }
            for (const clear of card.querySelectorAll('[data-place-report-clear]')) {
                clear.addEventListener('click', event => {
                    event.preventDefault();
                    for (const radio of scopedControls(card)) {
                        if (radio.type === 'radio') radio.checked = false;
                    }
                    changed();
                    showExisting();
                });
            }

            grid.append(card);
        }

        if (scope.value === 'site') {
            // The shared registry preserves the question order within each
            // group. Move only the Update rules section after Site & Capacity.
            const groups = [...questions.children];
            const rules = groups.find(group => group.dataset.scopedSubsection === 'rules_public');
            const capacity = groups.find(group => group.dataset.scopedSubsection === 'selection_type');
            const fees = groups.find(group => group.dataset.scopedSubsection === 'reservations_pricing');
            if (rules && capacity) capacity.after(rules);
            else if (rules && fees) fees.before(rules);
        }
        showExisting();
        applyDependencies();
        if (absentTemplates.size) {
            status.textContent = `Shared form is missing ${absentTemplates.size} field template(s). Reporting for those fields is unavailable.`;
        }
    }

    function normalizedControlValue(f, value) {
        if (Array.isArray(value)) return value.map(String);
        if (value === null || value === undefined || value === '') return '';
        if (value === true) return '1';
        if (value === false) return '0';

        const raw = String(value);
        const options = optionValues(f);
        if (!options || raw === unknown) return raw;
        if (Object.prototype.hasOwnProperty.call(options, raw)) return raw;

        // RIDB numeric measurements may arrive as decimal strings (48.00).
        // Normalize the stored representation, not its precision, before
        // comparing it with our option keys. Do not round fractional feet.
        if (
            f.type === 'select'
            && /^-?\d+(?:\.\d+)?$/.test(raw.trim())
            && Object.keys(options).some(key => /^-?\d+(?:\.\d+)?$/.test(key))
        ) {
            const normalized = String(Number(raw));
            if (Object.prototype.hasOwnProperty.call(options, normalized)) {
                return normalized;
            }
            return normalized;
        }

        // Some published values use the displayed option label instead of
        // the canonical stored option key. Map only exact label matches.
        const match = Object.entries(options).find(
            ([, label]) => String(label).trim().toLowerCase() === raw.trim().toLowerCase()
        );
        return match ? match[0] : raw;
    }

    function currentReference(f) {
        if (Object.prototype.hasOwnProperty.call(context.direct, f.key)) {
            return {
                value: context.direct[f.key],
                from: `Recorded for this ${scope.value === 'area' ? 'Resource' : 'Site'}`
            };
        }

        if (Object.prototype.hasOwnProperty.call(context.inherited, f.key)) {
            return {
                value: context.inherited[f.key]?.value,
                from: `From ${context.inherited[f.key]?.from || 'parent'}`
            };
        }

        return null;
    }

    function equalRecordedValue(field, candidate, recorded) {
        const a = normalizedControlValue(field, candidate);
        const b = normalizedControlValue(field, recorded);
        if (Array.isArray(a) || Array.isArray(b)) {
            if (!Array.isArray(a) || !Array.isArray(b)) return false;
            const left = a.map(String).sort();
            const right = b.map(String).sort();
            return left.length === right.length
                && left.every((item, index) => item === right[index]);
        }
        return String(a ?? '') === String(b ?? '');
    }

    function showExisting() {
        for (const f of fields.filter(eligible)) {
            const card = [...questions.querySelectorAll('[data-scoped-question]')]
                .find(el => el.dataset.scopedQuestion === f.key);
            if (!card) continue;
            const reference = currentReference(f);
            const displayValue = values.has(f.key)
                ? normalizedControlValue(f, values.get(f.key))
                : (f.prefill_fact && reference
                    ? normalizedControlValue(f, reference.value) : '');

            // Displayed facts are not observations; only deliberate changes
            // belong in the draft. Visit-specific answers remain fresh.
            setScopedValue(card, f, displayValue);
        }
    }

    async function loadContext(target) {
        const sequence = ++loadSequence;
        contextReady = false;
        if (form) form.dataset.scoutScopedReady = '0';
        context = {direct: {}, inherited: {}};
        showExisting();

        const url = new URL(location.href);
        url.searchParams.set('scoped_report_context', '1');
        url.searchParams.set('scope', target.scope);
        url.searchParams.set('source', target.source);
        url.searchParams.set('target_id', String(target.id));

        try {
            const response = await fetch(url.toString(), {
                credentials: 'same-origin',
                cache: 'no-store'
            });

            if (!response.ok) throw new Error('Context unavailable');

            const data = await response.json();

            if (sequence !== loadSequence) return;

            context = {
                direct: data.direct || {},
                inherited: data.inherited || {}
            };
            contextReady = true;
            identityCurrent = data.site_identity || {};
            if (target.source === 'all_sites') {
                bulkCount = Number(data.site_count || 0);
                bulkCountInput.value = String(bulkCount);
                bulkTargetsInput.value = JSON.stringify(data.site_targets || []);
                status.textContent = `Editing ${bulkCount} Sites. Only changed answers will be applied; mixed answers start blank.`;
            }
            showSiteIdentity(target);

            showExisting();
            applyDependencies();
            if (form) {
                form.dataset.scoutScopedReady = '1';
                form.dispatchEvent(new Event('llama:place-update-context-ready'));
            }
        } catch (_) {
            if (sequence === loadSequence) {
                status.textContent = 'Existing answers could not be loaded. Please retry before submitting.';
                contextReady = false;
                context = {direct: {}, inherited: {}};
                identityCurrent = {};
                showSiteIdentity(target);
                applyDependencies();
            }
        }
    }

    // Evaluate canonical rules against effective target answers plus this
    // target's draft. The full registry supplies read-only parent definitions.
    function applicabilityValue(key) {
        const field = definitions.get(key);
        if (!field) return undefined;
        if (values.has(key) && eligible(field)) {
            return normalizedControlValue(field, values.get(key));
        }
        const reference = currentReference(field);
        return reference ? normalizedControlValue(field, reference.value) : undefined;
    }

    function ruleMatches(rule, visited) {
        const operator = rule.operator || 'equals';
        if (operator === 'any' || operator === 'all') {
            const nested = Array.isArray(rule.rules) ? rule.rules : [];
            return nested.length > 0 && (operator === 'any'
                ? nested.some(item => ruleMatches(item, visited))
                : nested.every(item => ruleMatches(item, visited)));
        }
        const key = String(rule.field || '');
        const parent = definitions.get(key);
        if (!parent || (key !== 'type' && !applicable(parent, visited))) return false;
        const value = applicabilityValue(key);
        const actual = Array.isArray(value) ? value.map(String) : [String(value ?? '')];
        const expected = Array.isArray(rule.value) ? rule.value.map(String) : [String(rule.value ?? '')];
        const truthy = actual.some(v => !['', '0', 'false', '__llama_unknown__', '__llama_unanswered__'].includes(v.toLowerCase()));
        switch (operator) {
            case 'equals': return actual.includes(expected[0]);
            case 'not_equals': return !actual.includes(expected[0]);
            case 'in': return actual.some(v => expected.includes(v));
            case 'not_in': return actual.every(v => !expected.includes(v));
            case 'truthy': return truthy;
            case 'falsy': return !truthy;
            case 'answered':
                if (value === undefined || value === '__LLAMA_UNANSWERED__') return false;
                if (value === unknown) return true;
                if (parent.type === 'checkbox') return actual.includes('1');
                if (Array.isArray(value)) return true;
                return String(value ?? '').trim().length >= Math.max(1, Number(parent.min_characters || 0));
            default: return false;
        }
    }

    function applicable(field, visited = new Set()) {
        if (!field || field.derived || visited.has(field.key)) return false;
        const next = new Set(visited);
        next.add(field.key);
        return (field.applicable_if || []).every(rule => ruleMatches(rule, next));
    }

    function applyDependencies() {
        for (const f of fields.filter(eligible)) {
            const card = [...questions.querySelectorAll('[data-scoped-question]')]
                .find(el => el.dataset.scopedQuestion === f.key);
            if (!card) continue;
            const allowed = contextReady && applicable(f);
            card.hidden = !allowed;
            card.classList.toggle('is-applicability-hidden', !allowed);
            for (const input of scopedControls(card)) input.disabled = !allowed;
        }

        // The Place and Site submissions are independent. An unapproved
        // change to Place WiFi must not masquerade as a published fact.
        const wifiCard = questions.querySelector('[data-scoped-question="site_wifi_rating"]');
        if (wifiCard && contextReady) {
            const group = wifiCard.closest('[data-scoped-subsection]');
            group?.querySelector('[data-wifi-context-note]')?.remove();
            const draftWifi = placeFields.querySelector('[data-report-field="amenity_wifi"] input[type="radio"]:checked');
            if (wifiCard.hidden && draftWifi?.value === '1'
                && String(applicabilityValue('type') || '') !== 'dispersed-camping') {
                const note = make('p','place-report-answer-context',
                    'Save the Place WiFi availability as Yes first. Once that correction is approved, the Site WiFi rating will be available.');
                note.dataset.wifiContextNote = '';
                group?.querySelector('.contribution-section-body')?.append(note);
            }
        }
        // Do not leave empty headings for inapplicable question groups.
        for (const group of [...questions.querySelectorAll('[data-scoped-subsection], [data-scoped-main-section]')].reverse()) {
            group.hidden = ![...group.querySelectorAll('[data-scoped-question]')].some(card => !card.hidden)
                && !group.querySelector('.place-report-answer-context');
        }
        sync();
    }

    function sync() {
        const entries = [];

        for (const f of fields.filter(eligible)) {
            if (!values.has(f.key)) continue;

            const card = [...questions.querySelectorAll('[data-scoped-question]')]
                .find(el => el.dataset.scopedQuestion === f.key);

            if (card && !card.hidden) {
                entries.push({
                    key: f.key,
                    value: values.get(f.key)
                });
            }
        }

        queueInput.value = JSON.stringify(entries);

        updateNotice();
    }

    function updateNotice() {
        if (!notice) return;
        notice.hidden = scope.value === 'place';
        if (notice.hidden) { notice.textContent = ''; return; }
        const count = JSON.parse(queueInput.value || '[]').length;
        const identityCount = scope.value === 'site' && source.value !== 'all_sites'
            ? Object.keys(identityChanges()).length : 0;
        const total = count + identityCount;
        if (count > 50) {
            notice.textContent = 'Maximum 50 answers per update.';
        } else if (source.value === 'all_sites') {
            notice.textContent = `${count} answer${count === 1 ? '' : 's'} to save to ${bulkCount} Site${bulkCount === 1 ? '' : 's'}.`;
        } else {
            notice.textContent = `${total} answer${total === 1 ? '' : 's'} ready for review.`;
        }
    }

    for (const control of Object.values(identityControls)) {
        control?.addEventListener('input', syncSiteIdentity);
        control?.addEventListener('change', syncSiteIdentity);
    }

    function update() {
        const t = labels.get(search.value);

        if (!t) {
            status.textContent = 'Choose a reporting target.';
            scope.value = '';
            source.value = '';
            id.value = '';
            return;
        }

        const targetKey = `${t.scope}:${t.source}:${t.id}`;

        if (
            initial.locked === true
            && activeTarget !== ''
            && targetKey !== activeTarget
        ) {
            search.value = `${initialTarget.scope}:${initialTarget.source}:${initialTarget.id}`;
            return;
        }

        const switched = targetKey !== activeTarget;

        // Capture unsent changes for the departing Site or Area, then load
        // only the draft belonging to the new target. This also handles
        // switching back to an earlier Site without losing its draft.
        if (switched && activeTarget !== '') {
            draftsByTarget.set(activeTarget, new Map(values));
            if (scope.value === 'site') syncSiteIdentity();
        }

        activeTarget = targetKey;
        scope.value = t.scope;
        if (form) form.dataset.scoutTargetScope = t.scope;
        source.value = t.source;
        id.value = String(t.id);

        const scoped = t.scope !== 'place';
        const bulk = t.source === 'all_sites';
        if (bulkConfirmation) bulkConfirmation.value = '';
        if (switched) {
            bulkCount = 0;
            bulkCountInput.value = '';
            bulkTargetsInput.value = '';
        }
        if (submitLabel) submitLabel.textContent = bulk ? 'Save All Sites' : normalSubmitLabel;
        for (const panel of form?.querySelectorAll('.place-update-observation-section, [data-update-evidence-section]') || []) {
            panel.hidden = bulk;
            for (const control of panel.querySelectorAll('input,select,textarea,button')) control.disabled = bulk;
        }

        const photoUploader = form?.querySelector('[data-photo-dynamic-cap]');
        if (photoUploader && Number.isInteger(t.photo_remaining)) {
            photoUploader.dataset.photoMax = String(t.photo_remaining);
            photoUploader.dispatchEvent(new CustomEvent('llama:photo-capacity-changed'));
        }

        placeFields.hidden = scoped;
        scopedFields.hidden = !scoped;
        if (switched) {
            identityCurrent = {};
        }
        showSiteIdentity(t);

        for (const card of placeFields.querySelectorAll('[data-report-field]')) {
            const field = fields.find(f => f.key === card.dataset.reportField);
            // Scope is independent of canonical applicability; do not unhide
            // a conditional question when returning to Entire Place.
            if (scoped || (field && !field.scopes.includes('place'))) card.hidden = true;
        }
        for (const input of placeFields.querySelectorAll('input, select, textarea, button')) {
            if (input.closest('[data-scoped-field-templates]')) { input.disabled = true; continue; }
            const card = input.closest('[data-report-field]');
            const field = card ? fields.find(f => f.key === card.dataset.reportField) : null;
            input.disabled = scoped || Boolean(field && !field.scopes.includes('place'));
        }

        const scopedHeading = scopedFields.querySelector('[data-contribution-scoped-title]');
        if (scopedHeading) {
            scopedHeading.textContent = t.scope === 'area' ? 'Resource details' : 'Site details';
        }

        if (switched) {
            values = new Map(draftsByTarget.get(targetKey) || []);
            queueInput.value = '[]';

            if (scoped) {
                // Clear the previous target's reference context before
                // rendering. The asynchronous response may not have arrived yet.
                contextReady = false;
                context = {direct: {}, inherited: {}};
                render();
                loadContext(t);
            } else {
                ++loadSequence;
                contextReady = false;
                context = {direct: {}, inherited: {}};
                questions.replaceChildren();
            }
        }

        status.textContent = scoped
            ? (
                initial.locked === true
                    ? 'Revise the requested Resource or Site answers below. The reporting target cannot be changed for this revision.'
                    : `Reporting: ${t.label}`
            )
            : 'Reporting: Entire Place';
        if (scoped && absentTemplates.size) {
            status.textContent = `${absentTemplates.size} shared question control(s) could not be loaded. Submit is disabled until they are corrected.`;
        }
        updateNotice();
        form?.dispatchEvent(new Event('llama:place-update-target-changed'));
    }

    search.addEventListener('change', () => {
        const target = labels.get(search.value);
        // Safari may still expose a hidden native option. Never permit
        // selecting the Place record from within the Site picker.
        if (!target || (scope.value !== 'place' && target.scope !== scope.value)) {
            search.value = activeTarget;
            return;
        }
        if (scopedTarget(target)) lastByScope[target.scope] = target;
        update();
    });

    form?.addEventListener('submit', event => {
        const t = labels.get(search.value);

        if (!t) {
            event.preventDefault();
            status.textContent = 'Choose a reporting target.';
            return;
        }

        if (t.scope !== 'place') {
            if (!contextReady) {
                event.preventDefault();
                status.textContent = 'Wait for the selected target details to load or select the target again.';
                return;
            }
            if (absentTemplates.size) {
                event.preventDefault();
                status.textContent = 'The shared form has missing controls. Please reload or report the missing fields before submitting.';
                return;
            }
            sync();

            const count = JSON.parse(queueInput.value).length;
            const identityCount = t.scope === 'site' && t.source !== 'all_sites' ? syncSiteIdentity() : 0;
            if (t.source === 'all_sites' && count > 0 && count <= 50) {
                const photos = form?.querySelector('[name="photos_json"]')?.value || '[]';
                if (!bulkCount || (photos.trim() !== '[]' && photos.trim() !== '')) {
                    event.preventDefault();
                    status.textContent = 'Bulk editing cannot include individual Site photos. Remove the photos or select one Site.';
                    return;
                }
                if (!window.confirm(`Save these answers to all ${bulkCount} Sites? Existing differing answers will be replaced. This is an administrative edit and will publish immediately.`)) {
                    event.preventDefault();
                    return;
                }
                if (bulkConfirmation) bulkConfirmation.value = '1';
            }

            if (count + identityCount === 0 || count > 50) {
                event.preventDefault();
                scopedFields.open = true;
                status.textContent = count > 50
                    ? 'Submit no more than 50 answers at once.'
                    : 'Answer at least one question or change a Site detail before submitting.';
            }
        }
    });

    // Keep the canonical Site controls available as templates for the Site tab.
    // The Place tab displays only Place and Getting There sections.
    const siteSection = placeFields.querySelector('[data-report-main-section="site"]');
    if (siteSection) siteSection.setAttribute('data-contribution-inactive', '');

    showMode(scopedTarget(initialTarget) ? initialTarget.scope : 'place');
})();
