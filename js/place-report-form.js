(() => {
'use strict';

const forms = [
...document.querySelectorAll(
'.place-report-form'
),
];

if (!forms.length) {
return;
}

const TAXONOMY_OTHER_VALUES =
new Set([
'Other',
'other',
]);

const TAXONOMY_BASE_MANAGERS = [
'U.S. Forest Service',
'Bureau of Land Management',
'National Park Service',
'U.S. Fish and Wildlife Service',
'U.S. Army Corps of Engineers',
'Bureau of Reclamation',
'Tennessee Valley Authority',
'State government',
'County / regional government',
'City / municipal government',
'Special district / public authority',
'Public utility / power authority',
'Tribal government',
'Land trust / conservation organization',
'Private landowner / business',
'Other',
];

const TAXONOMY_NATIONAL_MANAGERS = {
'National Forest': ['U.S. Forest Service'],
'National Grassland': ['U.S. Forest Service'],
'BLM Land': ['Bureau of Land Management'],
'National Conservation Area': ['Bureau of Land Management','National Park Service','Other'],
'National Park': ['National Park Service'],
'National Preserve / Reserve': ['National Park Service','Other'],
'National Monument': ['National Park Service','Bureau of Land Management','U.S. Forest Service','U.S. Fish and Wildlife Service','Other'],
'National Recreation Area': ['National Park Service','U.S. Forest Service','Bureau of Reclamation','U.S. Army Corps of Engineers','Other'],
'National Seashore / Lakeshore': ['National Park Service'],
'National River / Scenic Riverway': ['National Park Service','U.S. Forest Service','Bureau of Land Management','Other'],
'National Wildlife Refuge': ['U.S. Fish and Wildlife Service'],
'Federal Water Project / Recreation Land': ['U.S. Army Corps of Engineers','Bureau of Reclamation','Tennessee Valley Authority','Other'],
'County / Regional Park': ['County / regional government','Other'],
'City / Municipal Land': ['City / municipal government','Other'],
'Public Utility / Reservoir Land': ['Public utility / power authority','Bureau of Reclamation','U.S. Army Corps of Engineers','Other'],
'Public Parking / Civic Property': ['City / municipal government','County / regional government','State government','Other'],
'Rest Area / Transportation Facility': ['State government','County / regional government','Other'],
'Roadside / Highway Right-of-Way': ['State government','County / regional government','City / municipal government','Other'],
'Tribal Land': ['Tribal government','Other'],
'Land Trust / Conservation Preserve': ['Land trust / conservation organization','Other'],
'Membership / Hosted Property': ['Harvest Hosts','Boondockers Welcome','Other'],
'Travel Center / Truck Stop Property': ["Love's Travel Stops",'Pilot / Flying J','TA / Petro','Maverik',"Buc-ee's",'Other'],
'Retail / Commercial Property': ['Walmart','Home Depot',"Lowe's","Cabela's / Bass Pro Shops",'Camping World','Private landowner / business','Other'],
'Restaurant Property': ['Cracker Barrel','Private landowner / business','Other'],
'Medical / Healthcare Property': ['Private landowner / business','City / municipal government','County / regional government','State government','Other'],
'Religious / Community Property': ['Private landowner / business','Other'],
'Casino / Gaming Property': ['Private landowner / business','Tribal government','Other'],
'Private Land': ['Private landowner / business','Other'],
'Fairgrounds / Event Property': ['County / regional government','City / municipal government','State government','Private landowner / business','Other'],
};

const TAXONOMY_STATE_MANAGERS = {
Colorado: {
'State Park': ['Colorado Parks & Wildlife'],
'State Recreation Area': ['Colorado Parks & Wildlife','Other'],
'Wildlife Management / Game Lands': ['Colorado Parks & Wildlife'],
'State Trust Land': ['Colorado State Land Board'],
},
Florida: {
'Water Management District': ['South Florida Water Management District','Southwest Florida Water Management District','St. Johns River Water Management District','Suwannee River Water Management District','Northwest Florida Water Management District'],
'State Park': ['Florida State Parks'],
'Wildlife Management / Game Lands': ['Florida Fish and Wildlife Conservation Commission','Other'],
},
Arizona: {
'State Park': ['Arizona State Parks & Trails'],
'Wildlife Management / Game Lands': ['Arizona Game and Fish Department'],
'State Trust Land': ['Arizona State Land Department'],
},
Utah: {
'State Park': ['Utah Division of State Parks'],
'Wildlife Management / Game Lands': ['Utah Division of Wildlife Resources'],
'State Trust Land': ['Utah Trust Lands Administration'],
},
Nevada: {
'State Park': ['Nevada State Parks'],
'Wildlife Management / Game Lands': ['Nevada Department of Wildlife'],
},
'New Mexico': {
'State Park': ['New Mexico State Parks'],
'Wildlife Management / Game Lands': ['New Mexico Department of Game and Fish'],
'State Trust Land': ['New Mexico State Land Office'],
},
Wyoming: {
'State Park': ['Wyoming State Parks, Historic Sites & Trails'],
'Wildlife Management / Game Lands': ['Wyoming Game and Fish Department'],
},
Montana: {
'State Park': ['Montana Fish, Wildlife & Parks'],
'Wildlife Management / Game Lands': ['Montana Fish, Wildlife & Parks'],
},
Idaho: {
'State Park': ['Idaho Parks and Recreation'],
'Wildlife Management / Game Lands': ['Idaho Department of Fish and Game'],
'State Trust Land': ['Idaho Department of Lands'],
},
Oregon: {
'State Park': ['Oregon Parks and Recreation Department'],
'Wildlife Management / Game Lands': ['Oregon Department of Fish and Wildlife'],
},
Washington: {
'State Park': ['Washington State Parks'],
'Wildlife Management / Game Lands': ['Washington Department of Fish and Wildlife'],
'State Trust Land': ['Washington Department of Natural Resources'],
},
California: {
'State Park': ['California State Parks'],
'Wildlife Management / Game Lands': ['California Department of Fish and Wildlife'],
},
Texas: {
'State Park': ['Texas Parks and Wildlife Department'],
'Wildlife Management / Game Lands': ['Texas Parks and Wildlife Department'],
},
'South Dakota': {
'State Park': ['South Dakota Game, Fish and Parks'],
'Wildlife Management / Game Lands': ['South Dakota Game, Fish and Parks'],
},
};

const TAXONOMY_PLACE_TYPE_MANAGERS = {
'travel-center': ["Love's Travel Stops",'Pilot / Flying J','TA / Petro','Maverik',"Buc-ee's",'Other'],
'truck-stop': ["Love's Travel Stops",'Pilot / Flying J','TA / Petro','Maverik',"Buc-ee's",'Other'],
'retail-parking': ['Walmart','Home Depot',"Lowe's","Cabela's / Bass Pro Shops",'Camping World','Other'],
'restaurant-parking': ['Cracker Barrel','Other'],
'membership-host': ['Harvest Hosts','Boondockers Welcome','Other'],
};

const setupTaxonomy = (form) => {
const state =
form.querySelector(
'select[name="state"]'
);

const placeType =
form.querySelector(
'select[name="type"]'
);

const landType =
form.querySelector(
'select[name="land_type"]'
);

const manager =
form.querySelector(
'select[name="land_manager"]'
);

if (!landType || !manager) {
return;
}

const originalManager =
String(manager.value || '');

const makeOtherInput = (
select,
label
) => {
if (!select) {
return null;
}

const wrapper =
select.closest(
'.contribution-field'
)
|| select.parentElement;

if (!wrapper) {
return null;
}

const input =
document.createElement(
'input'
);

input.type = 'text';
input.autocomplete = 'off';
input.placeholder = label;
input.hidden = true;
input.dataset.taxonomyOtherInput =
select.name;

select.insertAdjacentElement(
'afterend',
input
);

const sync = () => {
const isOther =
TAXONOMY_OTHER_VALUES.has(
String(
select.value
|| ''
)
);

input.hidden = !isOther;
input.required = isOther;

if (!isOther) {
input.value = '';
}
};

select.addEventListener(
'change',
sync
);

sync();

return input;
};

const typeOther =
makeOtherInput(
placeType,
'Describe this Place type'
);

const landTypeOther =
makeOtherInput(
landType,
'Enter the property / land type'
);

const managerOther =
makeOtherInput(
manager,
'Enter the manager, operator, owner, business, or membership program'
);

const setOptions = (
select,
values,
current
) => {
const unknown =
[
...select.options,
].find(
(option) =>
option.textContent
?.includes(
'Unknown / could not determine'
)
);

select.innerHTML = '';

const blank =
new Option(
'Select...',
''
);

select.add(blank);

if (unknown) {
select.add(
new Option(
unknown.textContent,
unknown.value
)
);
}

const unique = [
...new Set(values),
];

unique.forEach((value) => {
select.add(
new Option(
value,
value
)
);
});

if (
current
&& ![
...select.options,
].some(
(option) =>
option.value
=== current
)
) {
const previous =
new Option(
current
+ ' (previous entry)',
current
);

select.add(previous);
}

select.value =
current || '';
};

const managerChoices = () => {
const selectedState =
String(
state?.value
|| ''
);

const selectedLandType =
String(
landType.value
|| ''
);

const selectedPlaceType =
String(
placeType?.value
|| ''
);

const values = [];

const add = (items) => {
(
Array.isArray(items)
? items
: []
).forEach((item) => {
if (!values.includes(item)) {
values.push(item);
}
});
};

add(
TAXONOMY_STATE_MANAGERS[
selectedState
]?.[
selectedLandType
]
);

add(
TAXONOMY_NATIONAL_MANAGERS[
selectedLandType
]
);

add(
TAXONOMY_PLACE_TYPE_MANAGERS[
selectedPlaceType
]
);

if (!values.length) {
add(TAXONOMY_BASE_MANAGERS);
} else if (
!values.includes('Other')
) {
values.push('Other');
}

return values;
};

const syncManager = (
preserve = true
) => {
const current =
preserve
? String(
manager.value
|| ''
)
: '';

setOptions(
manager,
managerChoices(),
current
);

manager.dispatchEvent(
new Event(
'change',
{
bubbles: false,
}
)
);
};

state?.addEventListener(
'change',
() => syncManager(false)
);

placeType?.addEventListener(
'change',
() => syncManager(false)
);

landType.addEventListener(
'change',
() => syncManager(false)
);

syncManager(true);

if (
originalManager
&& manager.value === ''
) {
manager.value =
originalManager;
}

form.addEventListener(
'submit',
() => {
const applyOther = (
select,
input
) => {
if (
!select
|| !input
|| !TAXONOMY_OTHER_VALUES.has(
String(
select.value
|| ''
)
)
) {
return;
}

const custom =
String(
input.value
|| ''
).trim();

if (!custom) {
return;
}

let stored = custom;

if (
select.name === 'type'
) {
stored =
'Other: ' + custom;
}

const option =
new Option(
stored,
stored,
true,
true
);

select.add(option);
select.value = stored;
};

applyOther(
placeType,
typeOther
);

applyOther(
landType,
landTypeOther
);

applyOther(
manager,
managerOther
);
},
{
capture: true,
}
);
};

/*
 * =========================================================
 * SHARED PLACE REPORT SCHEMA BEHAVIOR
 *
 * Contextual applicability controls whether a question is visible.
 * Completion eligibility is separate: optional notes may remain
 * visible without contributing to the completion denominator.
 * =========================================================
 */

const normalizedCharacterCount = (value) => {
const normalized =
String(value ?? '')
.trim()
.replace(/\s+/gu, ' ');

return Array.from(normalized).length;
};

const readPlaceReportConfig = (form) => {
const configNode =
form.querySelector(
'[data-place-report-schema-config]'
)
?? form.querySelector(
'[data-place-report-completion-config]'
);

if (!configNode) {
return null;
}

try {
const config =
JSON.parse(
configNode.textContent || '{}'
);

return Array.isArray(config.fields)
? config
: null;
} catch (_) {
return null;
}
};

const completionFieldValue = (
form,
fieldKey
) => {
const siteContext = form.llamaAdminSiteContextValue?.(fieldKey);
if (siteContext !== undefined) return siteContext;
const unknownControl = form.querySelector(`[name="${CSS.escape('_report_unknown[' + fieldKey + ']')}"]`);
if (unknownControl?.checked) return '__LLAMA_UNKNOWN__';
const arrayControls = [
...form.querySelectorAll(
`[name="${CSS.escape(fieldKey + '[]')}"]`
),
];

if (arrayControls.length) {
const first =
arrayControls[0];

if (
first instanceof HTMLSelectElement
&& first.multiple
) {
return [
...first.selectedOptions,
].map(
(option) => String(option.value)
);
}

const checkboxes =
arrayControls.filter(
(control) =>
control instanceof HTMLInputElement
&& control.type === 'checkbox'
);

if (checkboxes.length) {
return checkboxes
.filter(
(control) => control.checked
)
.map(
(control) => String(control.value)
);
}
}

const controls = [
...form.querySelectorAll(
`[name="${CSS.escape(fieldKey)}"]`
),
];

if (!controls.length) {
try {
return JSON.parse(form.dataset.reportContext || '{}')[fieldKey] ?? '';
} catch (_) {
return '';
}
}

const radios =
controls.filter(
(control) =>
control instanceof HTMLInputElement
&& control.type === 'radio'
);

if (radios.length) {
return (
radios.find(
(control) => control.checked
)?.value
?? controls.find(
(control) =>
control instanceof HTMLInputElement
&& control.type === 'hidden'
)?.value
?? ''
);
}

const checkboxes =
controls.filter(
(control) =>
control instanceof HTMLInputElement
&& control.type === 'checkbox'
);

if (checkboxes.length) {
return checkboxes.some(
(control) => control.checked
)
? '1'
: '';
}

const first = controls[0];

if (
first instanceof HTMLSelectElement
&& first.multiple
) {
return [
...first.selectedOptions,
].map(
(option) => String(option.value)
);
}

return 'value' in first
? String(first.value ?? '')
: '';
};

const completionValueAnswered = (
value,
field,
config
) => {
if (
value === config.unanswered_token
|| value === null
|| value === undefined
) {
return false;
}

if (
value === config.unknown_token || value === 'unknown'
) {
return false;
}

if (Array.isArray(value)) {
return value.some(
(item) =>
String(item ?? '').trim() !== '' && item !== 'unknown'
);
}

if (
String(field.type || '')
=== 'checkbox'
) {
return value === '1'
|| value === 1
|| value === true;
}

const minimum =
Math.max(
0,
Number(field.min_characters || 0)
);

if (minimum > 0) {
return normalizedCharacterCount(value)
>= minimum;
}

return String(value).trim() !== '';
};

const completionRuleMatches = (
form,
rule,
config,
visited = new Set()
) => {
if (
!rule
|| typeof rule !== 'object'
) {
return false;
}

const operator =
String(
rule.operator || 'equals'
);

if (
operator === 'any'
|| operator === 'all'
) {
const nestedRules =
Array.isArray(rule.rules)
? rule.rules.filter(
(nested) =>
nested
&& typeof nested === 'object'
)
: [];

if (!nestedRules.length) {
return false;
}

return operator === 'any'
? nestedRules.some(
(nested) =>
completionRuleMatches(
form,
nested,
config,
visited
)
)
: nestedRules.every(
(nested) =>
completionRuleMatches(
form,
nested,
config,
visited
)
);
}

const fieldKey =
String(rule.field || '');

if (!fieldKey) {
return false;
}

if (fieldKey !== 'type') {
const dependency = Array.isArray(config.fields)
? config.fields.find((item) => String(item.key) === fieldKey)
: null;

// An absent parent cannot activate a follow-up, including through a
// stale "No" answer or a negative match. Type is an external Place context.
if (!dependency || !fieldContextuallyApplicable(form, dependency, config, visited)) {
return false;
}
}

const actual =
completionFieldValue(
form,
fieldKey
);

const expected =
rule.value;

if (operator === 'answered') {
const dependency =
config.fields.find(
(field) =>
String(field.key) === fieldKey
);

return dependency
? (
fieldContextuallyApplicable(
form,
dependency,
config,
visited
)
&& completionValueAnswered(
actual,
dependency,
config
)
)
: String(actual).trim() !== '';
}

const falseValues = [
'',
'0',
'false',
String(
config.unanswered_token || ''
).toLowerCase(),
String(
config.unknown_token || ''
).toLowerCase(),
];

const actualValues =
Array.isArray(actual)
? actual.map(
(value) => String(value)
)
: [String(actual ?? '')];

const actualTruthy =
actualValues.length > 0
&& actualValues.some(
(value) =>
!falseValues.includes(
String(value).toLowerCase()
)
);

if (operator === 'truthy') {
return actualTruthy;
}

if (operator === 'falsy') {
return !actualTruthy;
}

const expectedValues =
Array.isArray(expected)
? expected.map(String)
: [String(expected ?? '')];

if (operator === 'equals') {
return actualValues.includes(
expectedValues[0]
);
}

if (operator === 'not_equals') {
return !actualValues.includes(
expectedValues[0]
);
}

if (operator === 'in') {
return actualValues.some(
(value) =>
expectedValues.includes(value)
);
}

if (operator === 'not_in') {
return actualValues.every(
(value) =>
!expectedValues.includes(value)
);
}

return false;
};

const fieldContextuallyApplicable = (
form,
field,
config,
visited = new Set()
) => {
if (!field || field.derived) return false;
const key = String(field.key || '');
if (!key || visited.has(key)) return false;

const next = new Set(visited);
next.add(key);
return (Array.isArray(field.applicable_if) ? field.applicable_if : [])
.every(rule => completionRuleMatches(form, rule, config, next));
};

const fieldCountsTowardCompletion = (
form,
field,
config
) =>
fieldContextuallyApplicable(
form,
field,
config
)
&& field.counts_toward_completion
!== false;

const syncApplicabilityVisibility = (
form,
config,
siteOnlyKeys,
adminWritableSiteKeys = null
) => {
const reviewNode = form.querySelector('[data-place-report-schema-config]');
const showAllForReview = reviewNode?.dataset.inventoryReview === '1';
const sitePicker = form.querySelector('[data-admin-campsite-selector]');
const editingSites = Boolean(sitePicker?.value);
const fields = new Map(config.fields.map(field => [String(field.key), field]));
const placeUpdate = config.mode === 'update-report' && !!form.querySelector('[data-place-update-place-fields]');
const placeActive = !placeUpdate || (form.querySelector('[name="report_target_scope"]')?.value || 'place') === 'place';
const scopeAllows = (key, wrapper) => {
if (placeUpdate) return placeActive && (fields.get(String(key))?.report_scopes || []).includes('place');
// The Site panel is shared markup, not permission to write every field.
// Use exactly the server's Site writer inventory for selected/bulk Sites.
if (adminWritableSiteKeys && wrapper?.closest('[data-report-main-section="site"], [data-admin-site-shared-questions]')) {
    return editingSites ? adminWritableSiteKeys.has(key) : !siteOnlyKeys.has(key);
}
return editingSites || !siteOnlyKeys.has(key);
};
const syncUpdateControls = (wrapper, allowed) => {
if (!placeUpdate || !wrapper.closest('[data-place-update-place-fields]')) return;
for (const control of wrapper.querySelectorAll('input, select, textarea, button')) {
if (!allowed) {
if (!control.disabled) control.dataset.updateApplicabilityDisabled = '1';
control.disabled = true;
} else if (control.dataset.updateApplicabilityDisabled === '1') {
control.disabled = false;
delete control.dataset.updateApplicabilityDisabled;
}
}
};
const applicable = key => {
const field = fields.get(String(key));
return !!field && (showAllForReview
? !field.derived
: fieldContextuallyApplicable(form, field, config));
};

// Use canonical question keys, not input names: radio controls include
// hidden sentinels and compound controls can contain multiple components.
form.querySelectorAll('[data-report-field]').forEach(wrapper => {
// Admin's independent Site policy controls are scoped to the selected Site.
// Never evaluate their dependencies against the parent Place's inputs.
if (wrapper.closest('[data-scoped-report-questions], [data-scoped-field-templates]')) return;
const sitePolicy = wrapper.closest('[data-admin-site-shared-questions]');
if (sitePolicy && !editingSites) return;
// Area-only question visibility belongs to the verified Area selector.
// Do not reset it when a Place/Site dependency or unrelated select changes.
if (wrapper.matches('[data-area-question]')) return;
const key = wrapper.dataset.reportField;
const inScope = scopeAllows(key, wrapper);
const allowed = applicable(key);
wrapper.hidden = !inScope || !allowed;
wrapper.classList.toggle('is-force-hidden', !inScope);
wrapper.classList.toggle('is-applicability-hidden', !allowed);
if (allowed) delete wrapper.dataset.placeReportApplicabilityHidden;
else wrapper.dataset.placeReportApplicabilityHidden = '1';
syncUpdateControls(wrapper, inScope && allowed);
});

// A compound question remains visible if ANY of its actual components
// is applicable. Never hide it just because its first control is not.
form.querySelectorAll('[data-report-compound-question]').forEach(wrapper => {
if (wrapper.closest('[data-scoped-report-questions], [data-scoped-field-templates]')) return;
const controls = [...wrapper.querySelectorAll('input[name], select[name], textarea[name]')];
const keys = new Set(controls.map(control => String(control.name).replace(/\\[\\]$/, '')));
const scopedKeys = [...keys].filter(key => scopeAllows(key, wrapper));
const allowed = scopedKeys.some(applicable);
wrapper.hidden = !allowed;
wrapper.classList.toggle('is-force-hidden', !scopedKeys.length);
wrapper.classList.toggle('is-applicability-hidden', !allowed);
syncUpdateControls(wrapper, allowed);
});

// Hide empty question groups, but preserve coordinates, photos, and other
// non-question workflow controls regardless of the selected target.
const sections = [...form.querySelectorAll('.contribution-section')].reverse();
sections.forEach(section => {
if (section.closest('[data-place-update-scoped-fields]')) return;
const wrappers = [...section.querySelectorAll('[data-report-field], [data-report-compound-question]')];
if (!wrappers.length) return;
const standalone = section.querySelector(
'.add-place-coordinate-field, .add-place-locate-panel, .add-place-photo-upload, [data-place-report-photos], [data-admin-site-picker], [data-site-parent-picker], [name="site_name"]'
);
const allowed = !!standalone || wrappers.some(wrapper => !wrapper.hidden);
section.hidden = !allowed;
section.classList.toggle('is-applicability-hidden', !allowed);
});
};

const setupNarrativeCounters = (
form,
config
) => {
config.fields.forEach((field) => {
const minimum =
Math.max(
0,
Number(field.min_characters || 0)
);

if (minimum < 1) {
return;
}

const input =
form.querySelector(
`textarea[name="${CSS.escape(String(field.key))}"], input[name="${CSS.escape(String(field.key))}"]`
);

if (!input) {
return;
}

let counter =
input.parentElement
?.querySelector(
`[data-place-report-character-counter="${CSS.escape(String(field.key))}"]`
);

if (!counter) {
counter =
document.createElement(
'small'
);

counter.dataset.placeReportCharacterCounter =
String(field.key);

counter.className =
'place-report-character-counter';

input.insertAdjacentElement(
'afterend',
counter
);
}

const update = () => {
const count =
normalizedCharacterCount(
input.value
);

const met =
count >= minimum;

counter.textContent =
count.toLocaleString()
+ ' / '
+ minimum.toLocaleString()
+ ' characters';

counter.dataset.minimumMet =
met ? '1' : '0';
};

input.addEventListener(
'input',
update
);

update();
});
};

const setupFieldHelp = (form) => {
const toggles = [
...form.querySelectorAll(
'[data-place-report-help-toggle]'
),
];

if (!toggles.length) {
return;
}

const entries =
toggles
.map((toggle) => {
const panelId =
String(
toggle.getAttribute(
'data-place-report-help-toggle'
)
|| ''
);

const panel =
panelId !== ''
? form.querySelector(
'#' + CSS.escape(panelId)
)
: null;

return panel
? {
toggle,
panel,
}
: null;
})
.filter(Boolean);

const isOpen = (entry) =>
entry.panel.classList.contains(
'is-open'
);

const syncExpanded = (entry) => {
entry.toggle.setAttribute(
'aria-expanded',
isOpen(entry)
? 'true'
: 'false'
);
};

const closeEntry = (entry) => {
entry.panel.classList.remove(
'is-open'
);

syncExpanded(entry);
};

const closeOthers = (current) => {
entries.forEach((entry) => {
if (entry !== current) {
closeEntry(entry);
}
});
};

const openEntry = (entry) => {
closeOthers(entry);

const bounds =
entry.toggle.getBoundingClientRect();

const openRight =
bounds.left > window.innerWidth / 2;

entry.toggle
.closest(
'.place-report-field-help'
)
?.classList.toggle(
'is-align-right',
openRight
);

entry.panel.classList.add(
'is-open'
);

syncExpanded(entry);
};

const toggleEntry = (entry) => {
if (isOpen(entry)) {
closeEntry(entry);
} else {
openEntry(entry);
}
};

entries.forEach((entry) => {
entry.toggle.addEventListener(
'click',
(event) => {
event.preventDefault();
event.stopPropagation();

toggleEntry(entry);
}
);

entry.toggle.addEventListener(
'keydown',
(event) => {
if (
event.key !== 'Enter'
&& event.key !== ' '
) {
return;
}

event.preventDefault();
event.stopPropagation();

toggleEntry(entry);
}
);

syncExpanded(entry);
});

document.addEventListener(
'click',
(event) => {
if (
event.target instanceof Element
&& event.target.closest(
'.place-report-field-help'
)
) {
return;
}

entries.forEach(
closeEntry
);
}
);

document.addEventListener(
'keydown',
(event) => {
if (event.key !== 'Escape') {
return;
}

entries.forEach(
closeEntry
);
}
);
};

const setupMultiselectControls = (form) => {
form
.querySelectorAll(
'[data-place-report-multiselect]'
)
.forEach((control) => {
const search =
control.querySelector(
'[data-place-report-multiselect-search]'
);

const options = [
...control.querySelectorAll(
'[data-place-report-multiselect-option]'
),
];

const summary =
control.querySelector(
'[data-place-report-multiselect-summary]'
);

const defaultSummary =
String(
summary?.dataset.defaultSummary
|| 'Choose options'
);

const syncSummary = () => {
const selected =
options.filter(
(option) =>
option.querySelector(
'input[type="checkbox"]'
)?.checked
);

if (summary) {
summary.textContent =
selected.length > 0
? selected.length.toLocaleString()
+ ' selected'
: defaultSummary;
}
};

const filterOptions = () => {
const needle =
String(
search?.value || ''
)
.trim()
.toLowerCase();

options.forEach((option) => {
const label =
String(
option.dataset.searchText
|| option.textContent
|| ''
)
.toLowerCase();

option.hidden =
needle !== ''
&& !label.includes(needle);
});
};

search?.addEventListener(
'input',
filterOptions
);

control.addEventListener('change', event => {
const namedChoice = control.querySelector('input[name$="[]"]');
if (namedChoice && !control.closest('[data-admin-site-shared-questions]')) {
const key = namedChoice.name.slice(0, -2);
let touched = [...form.querySelectorAll('input[type="hidden"]')].find(el => el.name === `_report_touched[${key}]`);
if (!touched) { touched = document.createElement('input'); touched.type = 'hidden'; touched.name = `_report_touched[${key}]`; form.append(touched); }
touched.value = '1';
}
const unknownOption = control.querySelector('[data-report-multiselect-unknown]');
const exclusiveOptions = [
...control.querySelectorAll('[data-report-multiselect-exclusive]')
];

if (event.target === unknownOption && unknownOption?.checked) {
for (const option of options) {
const checkbox = option.querySelector('input[type="checkbox"]');
if (checkbox) checkbox.checked = false;
}
return;
}

if (event.target !== unknownOption && event.target.type === 'checkbox') {
if (unknownOption) unknownOption.checked = false;

if (event.target.matches('[data-report-multiselect-exclusive]') && event.target.checked) {
for (const option of options) {
const checkbox = option.querySelector('input[type="checkbox"]');
if (checkbox && checkbox !== event.target) checkbox.checked = false;
}
} else if (event.target.checked) {
for (const exclusive of exclusiveOptions) {
exclusive.checked = false;
}
}
}
});
control.addEventListener(
'change',
syncSummary
);

syncSummary();
});
};

const setupUpdateReportTouchedFields = (
form,
config
) => {
if (
!config
|| config.mode !== 'update-report'
) {
return;
}

const touched =
new Set(
Array.isArray(config.initial_answer_keys)
? config.initial_answer_keys.map(
(key) => String(key)
)
: []
);

const ensureMarker = (key) => {
const normalized =
String(key || '').trim();

if (!normalized) {
return;
}

touched.add(normalized);

let marker =
form.querySelector(
`[data-report-touched-marker="${CSS.escape(normalized)}"]`
);

if (!marker) {
marker =
document.createElement(
'input'
);

marker.type =
'hidden';

marker.name =
`_report_touched[${normalized}]`;

marker.value =
'1';

marker.dataset.reportTouchedMarker =
normalized;

form.append(marker);
}
};

const fieldKeysForTarget = (target) => {
if (!(target instanceof Element)) {
return [];
}

const field =
target.closest(
'[data-report-field]'
);

if (
field
&& field.dataset.reportField
) {
return [
String(
field.dataset.reportField
),
];
}

if (
target.matches(
'[data-coordinate-input], [data-location-field="latitude"], [data-location-field="longitude"]'
)
) {
return [
'latitude',
'longitude',
];
}

return [];
};

const markTouched = (event) => {
const selectedScope =
form.querySelector(
'[name="report_target_scope"]'
);

if (
selectedScope
&& String(selectedScope.value || 'place') !== 'place'
) {
return;
}

fieldKeysForTarget(
event.target
).forEach(
ensureMarker
);
};

form.addEventListener(
'input',
markTouched,
true
);

form.addEventListener(
'change',
markTouched,
true
);

for (const key of touched) {
ensureMarker(
key
);
}
};

const setupSharedPlaceReportBehavior = (
form
) => {
setupFieldHelp(
form
);
const config =
readPlaceReportConfig(form);

if (!config) {
return null;
}

setupNarrativeCounters(
form,
config
);

setupMultiselectControls(
form
);

const siteOnlyKeys = new Set();
let adminWritableSiteKeys = null;
const adminSiteConfig = form.querySelector('[data-admin-place-campsites]');
if (adminSiteConfig) {
try {
const {site_field_keys = [], place_field_keys = [], site_shared_field_keys = []} = JSON.parse(adminSiteConfig.textContent);
// A shared policy has two namespaced controls. Its ordinary Place
// control must not be hidden as though it were a Site-only question.
const placeKeys = new Set([...place_field_keys, ...site_shared_field_keys]);
adminWritableSiteKeys = new Set(site_field_keys);
site_field_keys.forEach(key => {
if (!placeKeys.has(key)) siteOnlyKeys.add(key);
});
} catch (_) {
// A missing Site catalog leaves the shared question visibility rules in place.
}
}

const sync = () => {
// Populate the existing permission control rather than requiring a
// second answer. Do not overwrite a recorded No/Permit/Conditional.
const use=String(completionFieldValue(form,'site_type_of_use')||'').toUpperCase().replace(/[^A-Z]+/g,' ').trim();
const limit=String(completionFieldValue(form,'stay_limit_days')||'');
const inferred=['OVERNIGHT','OVERNIGHT ONLY','DAY USE AND OVERNIGHT','DAY USE OVERNIGHT','OVERNIGHT AND DAY USE'].includes(use)?'1':
    ['DAY USE','DAY USE ONLY','DAY ONLY'].includes(use)?'0':
    /^[1-9][0-9]*(?: nights?)?$/.test(limit)&&!['MANAGEMENT','MANAGEMENT USE'].includes(use)?'1':'';
for (const control of form.querySelectorAll('select[name="overnight_camping_allowed"]')) {
    if (control.closest('[data-scoped-field-templates], [data-scoped-report-questions]')) continue;
    const editingSite=Boolean(form.querySelector('[data-admin-campsite-selector]')?.value);
    const siteControl=Boolean(control.closest('[data-admin-site-shared-questions], [data-report-main-section="site"]'));
    if (editingSite&&!siteControl || !editingSite&&control.closest('[data-admin-site-shared-questions]')) continue;
    if (control.dataset.overnightDefault && control.value!==control.dataset.overnightDefault) delete control.dataset.overnightDefault;
    if (inferred && (!['0','1','2','3'].includes(control.value)||control.dataset.overnightDefault)) {
        control.value=inferred;control.dataset.overnightDefault=inferred;
    } else if (!inferred&&control.dataset.overnightDefault) {
        control.value='';delete control.dataset.overnightDefault;
    }
}
syncApplicabilityVisibility(
form,
config,
siteOnlyKeys,
adminWritableSiteKeys
);
};

form.addEventListener(
'input',
sync
);

form.addEventListener(
'change',
sync
);
form.addEventListener('llama:place-update-target-changed', sync);

if (adminSiteConfig) {
form.addEventListener('llama:campsite-selected', sync);
form.addEventListener('llama:admin-site-context-changed', sync);
}

sync();

return config;
};

/*
 * =========================================================
 * LIVE PLACE REPORT COMPLETION
 * =========================================================
 */

const completionPhotoCount = (form) => {
let staged = 0;

try {
const parsed =
JSON.parse(
String(
form.querySelector(
'[name="photos_json"]'
)?.value
|| '[]'
)
);

if (Array.isArray(parsed)) {
staged =
parsed.filter(
(photo) =>
photo
&& typeof photo === 'object'
).length;
}
} catch (_) {
staged = 0;
}

let existing = 0;

form
.querySelectorAll(
'.add-place-existing-photo'
)
.forEach((photo) => {
const remove =
photo.querySelector(
'input[name="remove_existing_photos[]"]'
);

if (!remove?.checked) {
existing++;
}
});

return staged + existing;
};

const setupLiveCompletion = (
form,
sharedConfig = null
) => {
const box =
form.querySelector(
'[data-place-report-completion]'
);

if (!box) {
return;
}

const config =
sharedConfig
?? readPlaceReportConfig(form);

if (
!config
|| !Array.isArray(config.fields)
) {
return;
}

const percentNode =
box.querySelector(
'[data-place-report-completion-percent]'
);

const countNode =
box.querySelector(
'[data-place-report-completion-count]'
);

const minimumNode =
box.querySelector(
'[data-place-report-minimum-status]'
);

const panel =
form.querySelector(
'[data-place-report-missing-panel]'
);

const listNode =
form.querySelector(
'[data-place-report-missing-list]'
);

const toggle =
form.querySelector(
'[data-place-report-missing-toggle]'
);

let missingPanelOpened = false;

const hasMeaningfulProgress = () => {
if (completionPhotoCount(form) > 0) {
return true;
}

return config.fields.some((field) => {
const key =
String(field.key || '');

if (
!key
|| key === 'name'
|| !fieldContextuallyApplicable(
form,
field,
config
)
) {
return false;
}

const value =
completionFieldValue(
form,
key
);

if (Array.isArray(value)) {
return value.some(
(item) =>
String(item ?? '').trim() !== ''
);
}

const normalized =
String(value ?? '').trim();

return (
normalized !== ''
&& normalized
!== String(
config.unanswered_token || ''
)
);
});
};

const setMissingPanelOpen = (open) => {
missingPanelOpened =
Boolean(open);

if (panel) {
panel.hidden =
!missingPanelOpened;

panel.classList.toggle(
'is-force-hidden',
!missingPanelOpened
);
}

if (toggle) {
toggle.setAttribute(
'aria-expanded',
missingPanelOpened
? 'true'
: 'false'
);

toggle.textContent =
missingPanelOpened
? 'Hide missing'
: 'Show missing';
}
};

const setMissingToggleAvailable = (
available
) => {
if (!toggle) {
return;
}

toggle.hidden =
!available;

toggle.classList.toggle(
'is-force-hidden',
!available
);
};

const calculate = () => {
const items = new Map();

config.fields.forEach((field) => {
if (
!fieldCountsTowardCompletion(
form,
field,
config
)
) {
return;
}

const group =
String(
field.completion_group || ''
).trim();

const itemKey =
group
? 'group:' + group
: 'field:' + String(field.key);

if (!items.has(itemKey)) {
items.set(
itemKey,
{
key: itemKey,
label:
group
? group
.replace(/_/g, ' ')
.replace(
/\b\w/g,
(character) =>
character.toUpperCase()
)
: String(
field.label || field.key
),
answered: false,
fields: [],
details: [],
}
);
}

const item =
items.get(itemKey);

item.fields.push(
String(field.key)
);

const value =
completionFieldValue(
form,
String(field.key)
);

const answered =
completionValueAnswered(
value,
field,
config
);

if (answered) {
item.answered = true;
}

const minimum =
Math.max(
0,
Number(field.min_characters || 0)
);

if (
minimum > 0
&& !answered
) {
item.details.push(
normalizedCharacterCount(value)
.toLocaleString()
+ ' / '
+ minimum.toLocaleString()
+ ' characters'
);
}
});

items.set(
'evidence:photo',
{
key: 'evidence:photo',
label:
String(
config.photo_item?.label
|| '1 current photo'
),
answered:
completionPhotoCount(form) > 0,
fields: [],
details: [],
}
);

const rows = [
...items.values(),
];

const answered =
rows.filter(
(item) => item.answered
).length;

const total =
rows.length;

const percent =
total > 0
? Math.round(
100 * answered / total
)
: 0;

return {
answered,
total,
percent,
missing:
rows.filter(
(item) => !item.answered
),
};
};

const render = () => {
const summary =
calculate();

if (percentNode) {
percentNode.textContent =
summary.percent + '%';
}

const meaningfulProgress =
hasMeaningfulProgress();

if (countNode) {
countNode.textContent =
meaningfulProgress
? (
summary.answered.toLocaleString()
+ ' of '
+ summary.total.toLocaleString()
+ ' applicable completion items addressed.'
)
: 'Start filling out the report to track completion.';
}

if (minimumNode) {
const name =
String(
form.querySelector(
'[name="name"]'
)?.value
|| ''
).trim();

const type =
String(
form.querySelector(
'[name="type"]'
)?.value
|| ''
).trim();

const visitedAt =
String(
form.querySelector(
'[name="visited_at"]'
)?.value
|| ''
).trim();

const description =
String(
form.querySelector(
'[name="description"]'
)?.value
|| ''
).trim();

const latitude =
String(
form.querySelector(
'[name="latitude"]'
)?.value
|| ''
).trim();

const longitude =
String(
form.querySelector(
'[name="longitude"]'
)?.value
|| ''
).trim();

const hasPhoto =
completionPhotoCount(form) > 0;

const missing = [];

if (name === '') {
missing.push(
'name'
);
}

if (type === '') {
missing.push(
'place type'
);
}

if (visitedAt === '') {
missing.push(
'date visited'
);
}

const visitStayControl = form.querySelector('[name="visit_length_of_stay"][required]');
if (visitStayControl && !visitStayControl.value) missing.push('length of stay');

if (description === '') {
missing.push(
'description'
);
}

if (
latitude === ''
|| longitude === ''
) {
missing.push(
'exact location'
);
}

if (!hasPhoto) {
missing.push(
'1 current photo'
);
}

if (!missing.length) {
minimumNode.textContent =
'Minimum requirements met.';
} else {
minimumNode.textContent =
'Minimum to submit: '
+ missing.join(', ')
+ '.';
}
}

const canShowMissing =
meaningfulProgress
&& summary.missing.length > 0;

setMissingToggleAvailable(
canShowMissing
);

if (!canShowMissing) {
setMissingPanelOpen(false);
} else {
setMissingPanelOpen(
missingPanelOpened
);
}

if (listNode) {
listNode.replaceChildren();

if (!summary.missing.length) {
const done =
document.createElement(
'span'
);

done.textContent =
'Nothing. Every applicable completion item is addressed.';

listNode.appendChild(done);
} else {
const list =
document.createElement(
'ul'
);

summary.missing.forEach(
(item) => {
const li =
document.createElement(
'li'
);

li.textContent =
item.label
+ (
item.details.length
? ' - '
+ item.details.join(', ')
: ''
);

list.appendChild(li);
}
);

listNode.appendChild(list);
}
}

box.dataset.completionPercent =
String(summary.percent);
box.dataset.completionAnswered =
String(summary.answered);
box.dataset.completionTotal =
String(summary.total);
};

toggle?.addEventListener(
'click',
() => {
if (!panel) {
return;
}

setMissingPanelOpen(
!missingPanelOpened
);
}
);

form.addEventListener(
'input',
render
);

form.addEventListener(
'change',
render
);

form.addEventListener(
'llama:photo-staging-changed',
render
);

render();
};

forms.forEach((form) => {
setupTaxonomy(form);
const placeReportConfig =
setupSharedPlaceReportBehavior(form);
setupUpdateReportTouchedFields(
form,
placeReportConfig
);
setupLiveCompletion(
form,
placeReportConfig
);
form
.querySelectorAll(
'[data-place-report-clear]'
)
.forEach((button) => {
button.addEventListener(
'click',
() => {
const name =
button.getAttribute(
'data-place-report-clear'
);

if (!name) {
return;
}

const radios = form
.querySelectorAll(
`input[type="radio"][name="${CSS.escape(name)}"]`
);
radios.forEach(
(radio) => {
radio.checked =
false;
}
);

// Notify field listeners too (including the admin shared-facilities save bridge).
// A change dispatched only on the form does not mark that field as edited.
(radios[0] || form).dispatchEvent(
new Event(
'change',
{
bubbles:
true,
}
)
);
}
);
});

const noAmenities =
form.querySelector(
'[data-place-report-no-amenities]'
);

const amenities = [
...form.querySelectorAll(
'[data-place-report-amenity]'
),
];

if (noAmenities) {
noAmenities.addEventListener(
'change',
() => {
if (
!noAmenities.checked
) {
return;
}

amenities.forEach(
(input) => {
input.checked =
false;
}
);
}
);

amenities.forEach(
(input) => {
input.addEventListener(
'change',
() => {
if (
input.checked
&& noAmenities
.checked
) {
noAmenities.checked =
false;
}
}
);
}
);
}

if (
!window.LlamaPlaceReportForm
|| typeof window.LlamaPlaceReportForm
.setupRecovery !== 'function'
) {
throw new Error(
'Place Report recovery module is not loaded.'
);
}

window.LlamaPlaceReportForm
.setupRecovery(form);
});
})();


// Guided Add Place presentation is deliberately separate from answer logic.
// Standalone Add Site uses the same presentation adapter.
// The original form remains the source of truth (including draft recovery,
// native validation, applicability, compound questions and photo staging).
(() => {
    const setup = form => {
        const nav = form.querySelector('[data-scout-card-navigation]');
        if (!nav) return;
        const toggle = nav.querySelector('[data-scout-card-toggle]');
        const controls = form.querySelector('[data-scout-card-controls]');
        const heading = nav.querySelector('[data-scout-card-heading]');
        const progress = nav.querySelector('[data-scout-card-progress]');
        const meter = nav.querySelector('[data-scout-card-meter]');
        const progressWrap = nav.querySelector('[data-scout-card-progress-wrap]');
        const back = controls?.querySelector('[data-scout-card-back]');
        const next = controls?.querySelector('[data-scout-card-next]');
        const gestureHelp = controls?.querySelector('[data-scout-card-gesture-help]');
        if (![toggle, controls, heading, progress, meter, progressWrap, back, next, gestureHelp].every(Boolean)) return;
        const isUpdate = form.id === 'update-place-main-form';
        let startKeys = new Set();
        try { startKeys = new Set(JSON.parse(form.dataset.scoutStartFields || '[]')); } catch (_) {}
        let pendingStart = isUpdate && startKeys.size > 0;
        const preferenceName = 'llama_questionnaire_view';
        const savedPreference = () => {
            try {
                const value = document.cookie.split('; ').find(pair => pair.startsWith(preferenceName + '='))?.split('=')[1];
                return value === 'cards' || value === 'full' ? value : null;
            } catch (_) { return null; }
        };
        const savePreference = enabled => {
            try {
                const domain = /(^|\.)llamascout\.com$/.test(location.hostname) ? '; Domain=llamascout.com' : '';
                document.cookie = preferenceName + '=' + (enabled ? 'cards' : 'full') + '; Path=/; Max-Age=31536000; SameSite=Lax' + domain + (location.protocol === 'https:' ? '; Secure' : '');
            } catch (_) {}
        };
        const save = form.querySelector('button[name="save_for_later"]');
        // Move the original control and live status, not a proxy or clone.
        // Their existing click listener, form association and draft state survive.
        const saveStatus = form.querySelector('[data-draft-save-status]');
        // Keep the existing submit control accessible from any Add Site card.
        // Its native required-field validation still applies.
        const visitSubmit = !isUpdate && form.querySelector('[data-scout-card-group="Visit Details"]')
            ? form.querySelector('button[name="submit_for_review"]') : null;
        const movable = [save, saveStatus, visitSubmit].filter(Boolean).map(node => {
            const anchor = document.createComment('guided draft control original position');
            node.before(anchor);
            return {node, anchor};
        });
        const gestureHome = gestureHelp.parentElement;
        const gestureAnchor = document.createComment('guided swipe hint original position');
        gestureHelp.before(gestureAnchor);
        const restoreGesture = () => {
            if (gestureHelp.parentElement !== gestureHome) gestureAnchor.after(gestureHelp);
        };
        const sectionSelector = 'details[data-report-main-section], details[data-report-subsection], details[data-contribution-place-photo-panel], details[data-site-location-section], details[data-place-update-scoped-fields], details[data-scoped-main-section], details[data-scoped-subsection], details[data-place-update-site-identity], details.place-update-observation-section';
        // Discover every canonical question wrapper, including wrappers
        // nested inside a layout container. Do not require a direct grid
        // child. Keep compound questions and workflow panels together.
        const cardSelector = '[data-scout-card-step], [data-report-field], [data-report-compound-question], [data-scout-card-group], [data-contribution-place-photo-panel], [data-site-location-section]';
        const discoverCandidates = () => [...form.querySelectorAll(cardSelector)].filter(node =>
            !node.parentElement?.closest(cardSelector)
            && !node.closest('template, [data-scoped-field-templates]'));
        let sections = [...form.querySelectorAll(sectionSelector)];
        let candidates = discoverCandidates();
        const isApplicable = node => {
            for (let current = node; current && current !== form; current = current.parentElement) {
                if (current.hidden || current.classList.contains('is-applicability-hidden') || current.classList.contains('is-force-hidden') || (isUpdate && current.hasAttribute('data-contribution-inactive'))) return false;
            }
            return true;
        };
        // Location helper, coordinates and feedback form one related card.
        let all = [];
        const collectCards = () => {
            const groups = new Map();
            const cards = [];
            for (const node of candidates) {
            const group = node.dataset.scoutCardGroup;
            if (group && groups.has(group)) { groups.get(group).nodes.push(node); continue; }
            const label = node.dataset.scoutCardStep || group
                || (node.hasAttribute('data-site-location-section') ? 'Location' : '')
                || (node.hasAttribute('data-contribution-place-photo-panel') ? 'Photos' : '')
                || node.querySelector('.place-report-field-label > span:first-child, .place-report-field-label')?.textContent.trim()
                || 'Scout Report question';
            const card = {nodes:[node], label, key:node.dataset.scoutCardKey || node.dataset.reportField || (node.hasAttribute('data-site-location-section') ? 'site_location' : '')};
            cards.push(card);
            if (group) groups.set(group, card);
            }
            return cards;
        };
        all = collectCards();
        if (!all.length) return;
        // Read the existing accordion labels, never the changing completion
        // percentages or a second, hard-coded copy of the questionnaire.
        const sectionLabel = section => {
            const summary = section?.querySelector(':scope > summary');
            if (!summary) return '';
            const label = summary.querySelector(':scope > span:not([data-section-completion-percent])');
            const copy = (label || summary).cloneNode(true);
            copy.querySelectorAll('[data-section-completion-percent], svg, small').forEach(node => node.remove());
            return copy.textContent.trim();
        };
        const contextFor = (node, card) => {
            const main = node.closest('[data-report-main-section], [data-scoped-main-section], [data-place-update-scoped-fields]');
            const subsection = node.closest('[data-report-subsection], [data-site-location-section], [data-scoped-subsection]');
            const labels = [sectionLabel(main), sectionLabel(subsection)].filter(Boolean);
            // Location, Photos and Review already have their own visible
            // headings. Avoid repeating the identical heading as context.
            const visibleQuestionHeading = !card.key || card.key === 'site_location';
            return [...new Set(labels)].filter(label => !visibleQuestionHeading || label !== card.label).join(' / ');
        };
        const sectionContext = document.createElement('p');
        sectionContext.className = 'scout-card-section-context';
        sectionContext.dataset.scoutCardContext = '';
        sectionContext.id = form.id + '-card-section-context';
        sectionContext.hidden = true;
        heading.before(sectionContext);
        // Place cards must follow the actual full questionnaire order.
        // Place type remains in Basic, even though earlier questions may
        // become applicable after the Scout chooses it.
        const isPlace = form.id === 'add-place-main-form';
        const priority = ['site_parent', 'site_name', 'site_location'];
        const typeControl = isPlace ? form.querySelector('select[name="type"]') : null;
        const needsType = card => Boolean(typeControl && card?.key === 'type' &&
            (!typeControl.value || typeControl.selectedOptions[0]?.disabled));
        const typeHint = document.createElement('p');
        typeHint.className = 'scout-card-section-context';
        typeHint.textContent = 'Choose the Place type to determine which questions apply.';
        typeHint.hidden = true;
        heading.after(typeHint);
        // Build dependency order from the same browser schema that drives
        // visibility. A child located earlier in the full layout must not
        // be skipped before its parent can be answered.
        const config = (() => {
            try { return JSON.parse(form.querySelector('[data-place-report-schema-config]')?.textContent || '{}'); }
            catch (_) { return {}; }
        })();
        const fieldConfig = new Map((config.fields || []).map(field => [String(field.key), field]));
        const dependencies = (rules, keys = new Set()) => {
            for (const rule of Array.isArray(rules) ? rules : []) {
                if (!rule || typeof rule !== 'object') continue;
                if (rule.field) keys.add(String(rule.field));
                dependencies(rule.rules || rule.any || rule.all, keys);
            }
            return keys;
        };
        const keysFor = card => [...new Set(card.nodes.flatMap(node => [
            node.dataset.reportField,
            ...[...node.querySelectorAll('[data-report-field]')].map(child => child.dataset.reportField),
        ]).filter(Boolean))];
        const orderCards = cards => {
            if (isPlace || isUpdate) return cards;
            const first = priority.map(key => cards.find(card => card.key === key)).filter(Boolean);
            const ordered = [...first, ...cards.filter(card => !first.includes(card))];
            const owners = new Map();
            for (const card of ordered) for (const key of keysFor(card)) owners.set(key, card);
            const done = new Set(), visiting = new Set(), result = [];
            const visit = card => {
                if (done.has(card) || visiting.has(card)) return;
                visiting.add(card);
                for (const key of keysFor(card)) {
                    for (const parent of dependencies(fieldConfig.get(key)?.applicable_if)) {
                        const owner = owners.get(parent);
                        if (owner && owner !== card) visit(owner);
                    }
                }
                visiting.delete(card);
                done.add(card);
                result.push(card);
            };
            ordered.forEach(visit);
            return result;
        };
        all = orderCards(all);
        let active = false, selected = null, openStates = new Map(), drag = null, suppressClick = false;
        const seenNodes = new WeakSet();
        let resumeNode = null;
        const revisitHint = document.createElement('p');
        revisitHint.className = 'scout-card-section-context';
        revisitHint.textContent = 'Additional question based on your answers.';
        revisitHint.hidden = true;
        typeHint.after(revisitHint);
        // Card presentation is phone-width only. A saved phone preference
        // must never override the full questionnaire on tablet or desktop.
        const mobileQuery = '(max-width: 700px)';
        const mobileViewport = typeof window.matchMedia === 'function'
            ? window.matchMedia(mobileQuery) : null;
        const prefersCards = () => mobileViewport ? mobileViewport.matches : window.innerWidth <= 700;
        let phoneCards = savedPreference() !== 'full';
        const choiceViews = new Map();
        const removeChoices = () => {
            for (const [select, view] of choiceViews) {
                select.classList.remove('is-scout-choice-source');
                view.group.remove();
            }
            choiceViews.clear();
        };
        const syncChoices = nodes => {
            const selects = nodes.flatMap(node => [...node.querySelectorAll('select:not([data-precise-mode])')]).filter(isApplicable);
            for (const [select, view] of choiceViews) {
                if (!selects.includes(select)) {
                    select.classList.remove('is-scout-choice-source');
                    view.group.remove();
                    choiceViews.delete(select);
                }
            }
            for (const select of selects) {
                let view = choiceViews.get(select);
                const label = select.getAttribute('aria-label') || selected.label;
                if (!view) {
                    const group = document.createElement('div');
                    group.className = 'scout-card-options';
                    group.setAttribute('role', 'group');
                    group.setAttribute('aria-label', label);
                    select.after(group);
                    select.classList.add('is-scout-choice-source');
                    view = {group, signature:'', buttons:[]};
                    choiceViews.set(select, view);
                }
                const options = [...select.options].filter(option => !option.hidden);
                const signature = JSON.stringify(options.map(option => [option.value, option.textContent, option.disabled]));
                if (signature !== view.signature || options.length !== view.buttons.length
                    || options.some((option, index) => option !== view.buttons[index]?.option)) {
                    view.signature = signature;
                    view.group.replaceChildren();
                    if (select.hasAttribute('aria-label') && label !== selected.label) {
                        const title = document.createElement('span');
                        title.className = 'scout-card-options-title';
                        title.textContent = label;
                        view.group.append(title);
                    }
                    view.buttons = options.map(option => {
                        const button = document.createElement('button');
                        button.type = 'button';
                        button.className = 'scout-card-choice';
                        button.textContent = option.value === '' ? 'Unanswered' : option.textContent.trim();
                        button.addEventListener('click', event => {
                            event.preventDefault();
                            if (!active || !button.isConnected || !selected?.nodes.some(node => node.contains(button)) || select.disabled || option.disabled) return;
                            if (select.multiple) option.selected = !option.selected;
                            else select.value = option.value;
                            select.dispatchEvent(new Event('input', {bubbles:true}));
                            select.dispatchEvent(new Event('change', {bubbles:true}));
                        });
                        view.group.append(button);
                        return {button, option};
                    });
                }
                for (const {button, option} of view.buttons) {
                    button.disabled = select.disabled || option.disabled;
                    button.setAttribute('aria-pressed', String(option.selected));
                }
            }
        };
        const refreshInventory = () => {
            const latest = discoverCandidates();
            const latestSections = [...form.querySelectorAll(sectionSelector)];
            if (latest.length === candidates.length && latest.every((node, index) => node === candidates[index])
                && latestSections.length === sections.length && latestSections.every((node, index) => node === sections[index])) return;
            const anchor = selected?.nodes[0];
            for (const node of [...sections, ...candidates]) node.classList.remove('is-scout-card-offstage');
            for (const section of latestSections) {
                if (active && !openStates.has(section)) openStates.set(section, section.open);
            }
            candidates = latest;
            sections = latestSections;
            all = orderCards(collectCards());
            selected = all.find(card => card.nodes.includes(anchor)) || null;
        };
        const visible = () => all.filter(card => card.nodes.some(isApplicable));
        const requestedCard = () => visible().find(card => keysFor(card).some(key => startKeys.has(key)));
        const openCardInFull = card => {
            const node = card?.nodes.find(isApplicable);
            if (!node) return;
            for (let parent = node; parent && parent !== form; parent = parent.parentElement) {
                if (parent.tagName === 'DETAILS') parent.open = true;
            }
            node.scrollIntoView?.({block:'start'});
        };
        const focusRequestedSection = () => {
            if (!pendingStart) return;
            refreshInventory();
            // Scoped applicability depends on the selected Site's async context.
            if (form.querySelector('[data-report-target-scope]')?.value !== 'place'
                && form.dataset.scoutScopedReady !== '1') return;
            const card = requestedCard();
            if (!card) return;
            pendingStart = false;
            selected = card;
            if (active) render(true);
            else openCardInFull(card);
        };
        const clearPresentation = () => {
            for (const node of [...sections, ...candidates]) node.classList.remove('is-scout-card-offstage');
        };
        const render = (focus = false) => {
            if (!active) return;
            refreshInventory();
            const cards = visible();
            if (!cards.length) { setMode(false); return; }
            if (!cards.includes(selected)) {
                const old = all.indexOf(selected);
                selected = cards.find(card => all.indexOf(card) >= old) || cards.at(-1);
            }
            if (!isUpdate && selected.nodes.some(node => node.dataset.scoutCardStep === 'Review and submit')) {
                const missed = cards.slice(0, cards.indexOf(selected)).find(card =>
                    card.nodes.some(node => isApplicable(node) && !seenNodes.has(node)));
                if (missed) {
                    if (isPlace) resumeNode = selected.nodes[0];
                    selected = missed;
                }
            }
            const index = cards.indexOf(selected);
            const onstage = selected.nodes.filter(isApplicable);
            for (const node of onstage) seenNodes.add(node);
            for (const node of candidates) node.classList.toggle('is-scout-card-offstage', !onstage.includes(node));
            for (const section of sections) {
                const keep = onstage.some(node => section === node || section.contains(node));
                section.classList.toggle('is-scout-card-offstage', !keep);
                if (keep) section.open = true;
            }
            heading.textContent = selected.label;
            heading.classList.toggle('is-scout-heading-hidden', Boolean(selected.key) && !['site_location','visit_details'].includes(selected.key));
            const context = contextFor(onstage[0], selected);
            if (sectionContext.textContent !== context) sectionContext.textContent = context;
            // The shared hidden-attribute observer also watches this node.
            // Only mutate visibility when it actually changes.
            if (sectionContext.hidden !== !context) sectionContext.hidden = !context;
            if (context) heading.setAttribute('aria-describedby', sectionContext.id);
            else heading.removeAttribute('aria-describedby');
            const percent = cards.length > 1 ? Math.round(100 * index / (cards.length - 1)) : 100;
            meter.value = percent;
            progress.textContent = percent + '%';
            syncChoices(onstage);
            back.disabled = index === 0;
            const resumeIndex = resumeNode ? cards.findIndex(card => card.nodes.includes(resumeNode)) : -1;
            const revisiting = resumeIndex >= 0 && index < resumeIndex;
            if (revisitHint.hidden !== !revisiting) revisitHint.hidden = !revisiting;
            const typeRequired = needsType(selected);
            if (typeHint.hidden !== !typeRequired) typeHint.hidden = !typeRequired;
            next.disabled = typeRequired || (index === cards.length - 1 && (isUpdate || !cards.slice(0, index).some(card =>
                card.nodes.some(node => isApplicable(node) && !seenNodes.has(node)))));
            // Put the single swipe hint beside the last applicable Clear
            // control, without moving or duplicating any canonical answers.
            const clear = onstage.flatMap(node => [...node.querySelectorAll('[data-place-report-clear]')])
                .filter(button => isApplicable(button) && !button.disabled).at(-1);
            const clearRow = clear?.closest('.add-place-radio-row');
            if (clearRow) {
                if (gestureHelp.parentElement !== clearRow) clear.before(gestureHelp);
            } else {
                restoreGesture();
            }
            if (focus) heading.focus();
        };
        const setMode = (enabled, focus = true) => {
            resetDrag();
            suppressClick = false;
            active = enabled;
            toggle.setAttribute('aria-pressed', String(active));
            toggle.textContent = active ? 'Full questionnaire' : 'Card view';
            controls.hidden = !active;
            progressWrap.hidden = !active;
            heading.hidden = !active;
            form.classList.toggle('is-scout-card-view', active);
            if (active) {
                openStates = new Map(sections.map(section => [section, section.open]));
                // Keep keyboard order aligned with the visible navigation/action rows.
                next.after(...[save, visitSubmit].filter(Boolean));
                if (saveStatus) controls.append(saveStatus);
                render(focus);
            } else {
                restoreGesture();
                for (const {node, anchor} of movable) anchor.after(node);
                clearPresentation();
                removeChoices();
                for (const [section, open] of openStates) section.open = open;
                progress.textContent = '';
                sectionContext.hidden = true;
                typeHint.hidden = true;
                revisitHint.hidden = true;
                resumeNode = null;
                sectionContext.textContent = '';
                heading.removeAttribute('aria-describedby');
                if (isUpdate && focus && selected) openCardInFull(selected);
                else if (focus) toggle.focus();
            }
        };
        const step = direction => {
            // Reconcile immediately before navigation, after canonical
            // change handlers and any asynchronous parent-context update.
            const before = selected?.nodes[0];
            render();
            if (!active || (before && !selected?.nodes.includes(before))) return;
            if (direction > 0 && needsType(selected)) return;
            const cards = visible();
            const index = cards.indexOf(selected);
            // Newly applicable earlier cards (e.g. after an async lookup)
            // must not be lost simply because the Scout passed their slot.
            const unseen = card => card.nodes.some(node => isApplicable(node) && !seenNodes.has(node));
            let target;
            if (isUpdate) {
                target = cards[index + direction];
            } else if (isPlace && direction > 0) {
                const resumeIndex = resumeNode ? cards.findIndex(card => card.nodes.includes(resumeNode)) : -1;
                if (resumeIndex > index) {
                    // Only revisit newly applicable earlier cards. Do not
                    // make the Scout repeat the rest of the previous section.
                    target = cards.slice(0, resumeIndex).find(unseen);
                    if (!target) {
                        target = cards[resumeIndex + 1] || cards[resumeIndex];
                        resumeNode = null;
                    }
                } else {
                    resumeNode = null;
                    const missed = cards.slice(0, index).find(unseen);
                    if (missed) {
                        resumeNode = selected.nodes[0];
                        target = missed;
                    } else target = cards[index + 1];
                }
            } else {
                if (direction < 0) resumeNode = null;
                const missed = direction > 0 ? cards.slice(0, index).find(unseen) : null;
                target = missed || cards[index + direction];
            }
            if (target) { selected = target; render(true); }
        };
        // Drag the whole card, not a separate gesture pad. Native vertical
        // scrolling and text editing stay available; an answer tap never navigates.
        const resetDrag = () => {
            drag = null;
            form.classList.remove('is-scout-card-dragging');
            form.style.removeProperty('--scout-card-drag-x');
            form.style.removeProperty('--scout-card-drag-angle');
        };
        toggle.addEventListener('click', () => {
            if (!prefersCards()) return;
            pendingStart = false;
            if (isUpdate && !active) {
                refreshInventory();
                const focused = document.activeElement;
                selected = all.find(card => card.nodes.some(node => node.contains(focused))) || selected;
            }
            // Returning from full mode after changing Place type can expose
            // new questions before the final review. Start a normal walk,
            // rather than creating a return-pass that skips all seen cards.
            if (!active && isPlace && !isUpdate) {
                refreshInventory();
                const cards = visible();
                if (selected?.nodes.some(node => node.dataset.scoutCardStep === 'Review and submit')
                    && cards.some(card => card.nodes.some(node => isApplicable(node) && !seenNodes.has(node)))) {
                    selected = cards[0];
                    resumeNode = null;
                }
            }
            phoneCards = !active;
            savePreference(phoneCards);
            setMode(phoneCards);
        });
        back.addEventListener('click', () => { pendingStart = false; step(-1); });
        next.addEventListener('click', () => { pendingStart = false; step(1); });
        form.addEventListener('pointerdown', event => {
            if (drag) return;
            suppressClick = false;
            if (!active || event.isPrimary === false || event.button !== 0) return;
            // Let editable controls, links, and action buttons use native gestures.
            if (event.target.closest('textarea, select, input:not([type="radio"]):not([type="checkbox"]), a, button:not(.scout-card-choice), [contenteditable="true"]')) return;
            drag = {id:event.pointerId, x:event.clientX, y:event.clientY, axis:null};
        });
        form.addEventListener('pointermove', event => {
            if (!drag || drag.id !== event.pointerId) return;
            const dx = event.clientX - drag.x, dy = event.clientY - drag.y;
            if (!drag.axis) {
                if (Math.max(Math.abs(dx), Math.abs(dy)) < 10) return;
                drag.axis = Math.abs(dx) > Math.abs(dy) * 1.2 ? 'x' : 'y';
                if (drag.axis === 'x') {
                    form.classList.add('is-scout-card-dragging');
                    form.setPointerCapture?.(event.pointerId);
                }
            }
            if (drag.axis !== 'x') return;
            const limit = Math.max(80, form.clientWidth * .75);
            const offset = Math.max(-limit, Math.min(limit, dx));
            form.style.setProperty('--scout-card-drag-x', offset + 'px');
            form.style.setProperty('--scout-card-drag-angle', Math.max(-7, Math.min(7, offset / 30)) + 'deg');
        });
        form.addEventListener('pointerup', event => {
            if (!drag || drag.id !== event.pointerId) return;
            const dx = event.clientX - drag.x, dy = event.clientY - drag.y;
            const horizontal = drag.axis === 'x';
            const vertical = drag.axis === 'y';
            resetDrag();
            if (horizontal || vertical) suppressClick = true;
            if (horizontal && Math.abs(dx) >= 55 && Math.abs(dx) > Math.abs(dy) * 1.2) {
                step(dx < 0 ? 1 : -1);
            }
        });
        form.addEventListener('pointercancel', event => {
            if (drag?.id === event.pointerId) resetDrag();
        });
        form.addEventListener('lostpointercapture', event => {
            if (event.target === form && drag?.id === event.pointerId) resetDrag();
        });
        form.addEventListener('click', event => {
            // A drag originating on a choice label/button must not toggle it.
            if (!suppressClick || event.detail === 0) return;
            suppressClick = false;
            event.preventDefault();
            event.stopImmediatePropagation();
        }, true);
        // Shared listeners run first. React to asynchronous canonical hidden
        // changes as well, without observing our own presentation classes.
        form.addEventListener('input', () => render());
        form.addEventListener('change', () => render());
        const observer = new MutationObserver(records => {
            if (!active) return;
            // Ignore our own option buttons and heading text; detect newly
            // inserted/removed canonical wrappers and applicability changes.
            const changed = records.some(record => {
                if (record.type === 'attributes') {
                    if (record.attributeName === 'data-report-context') return record.target === form;
                    if (record.attributeName === 'class') {
                        const flags = value => String(value || '').split(/\s+/).filter(name =>
                            name === 'is-applicability-hidden' || name === 'is-force-hidden').sort().join(' ');
                        return flags(record.oldValue) !== flags(record.target.className);
                    }
                    return record.target.matches(cardSelector + ', ' + sectionSelector)
                        || !!record.target.querySelector(cardSelector);
                }
                return [...record.addedNodes, ...record.removedNodes].some(node => node.nodeType === 1
                    && (node.matches(cardSelector + ', ' + sectionSelector) || node.querySelector(cardSelector + ', ' + sectionSelector)));
            });
            if (changed) render();
        });
        observer.observe(form, {subtree:true, childList:true, attributes:true, attributeOldValue:true,
            attributeFilter:['hidden','class','data-report-context']});
        form.addEventListener('llama:admin-site-context-changed', () => render());
        form.addEventListener('llama:place-update-target-changed', () => { render(); focusRequestedSection(); });
        form.addEventListener('llama:place-update-context-ready', focusRequestedSection);
        // Taxonomy and recurring season controls can replace options without
        // changing the original field identity.
        const optionObserver = new MutationObserver(() => { if (active) render(); });
        for (const select of form.querySelectorAll('select')) {
            optionObserver.observe(select, {subtree:true, childList:true, attributes:true,
                attributeFilter:['disabled','selected','value','label']});
        }
        const openVisitCard = () => {
            if (!active) return false;
            refreshInventory();
            const visit = visible().find(card => card.key === 'visit_details');
            if (!visit) return false;
            selected = visit;
            render(true);
            return true;
        };
        // On an explicit Submit, prioritize visit metadata before native
        // validation of other cards. Never intercept Continue Later.
        const visitTrigger = isUpdate ? form.querySelector('[data-update-visit-submit]') : visitSubmit;
        visitTrigger?.addEventListener('click', event => {
            if (!active) return;
            const missing = [...form.querySelectorAll('[data-scout-card-group="Visit Details"] [required]')]
                .some(control => !control.disabled && !control.validity.valid);
            if (missing && openVisitCard()) event.preventDefault();
        });
        // Keep browser validation focusable even when another card is showing.
        form.addEventListener('invalid', event => {
            if (!active) {
                if (event.target.closest('[data-scout-card-group="Visit Details"]')) {
                    for (let node = event.target.parentElement; node && node !== form; node = node.parentElement) {
                        if (node.tagName === 'DETAILS') node.open = true;
                    }
                }
                return;
            }
            if (event.target.closest('[data-scout-card-group="Visit Details"]') && openVisitCard()) {
                event.preventDefault();
                return;
            }
            phoneCards = false;
            setMode(false, false);
            for (let node = event.target.parentElement; node && node !== form; node = node.parentElement) {
                if (node.tagName === 'DETAILS') node.open = true;
            }
        }, true);
        const updateViewportMode = () => {
            const phone = prefersCards();
            const enabled = phone && phoneCards;
            if (nav.hidden !== !phone) nav.hidden = !phone;
            if (enabled !== active) {
                setMode(enabled, false);
                if (!enabled && isUpdate && selected) openCardInFull(selected);
            }
        };
        nav.hidden = !prefersCards();
        setMode(prefersCards() && phoneCards, false);
        focusRequestedSection();
        if (mobileViewport?.addEventListener) {
            mobileViewport.addEventListener('change', updateViewportMode);
        } else if (mobileViewport?.addListener) {
            mobileViewport.addListener(updateViewportMode);
        } else {
            window.addEventListener('resize', updateViewportMode);
        }
    };
    const init = () => {
        for (const id of ['add-place-main-form', 'add-site-main-form', 'update-place-main-form']) {
            const form = document.getElementById(id);
            if (form) setup(form);
        }
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, {once:true});
    else init();
})();
