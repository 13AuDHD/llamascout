(() => {
    'use strict';

    const form =
        document.getElementById(
            'place-report'
        );

    if (!form) {
        return;
    }

    const button =
        form.querySelector(
            '[data-place-report-admin-save]'
        );

    if (!button) {
        return;
    }

    /*
     * This file is the single owner of Admin Place Report saving.
     * The report is intentionally allowed to submit without browser
     * constraint validation because server-side validation is authoritative
     * and hidden/off-screen fields must not block an Admin background save.
     */
    form.noValidate = true;

    let busy = false;
    let resetTimer = 0;

    const originalHtml =
        button.innerHTML;

    const contributionTabs = form.closest('[data-contribution-tabs]');
    const activeReportMode = () =>
        contributionTabs?.querySelector('[data-contribution-mode][aria-pressed="true"]')
            ?.dataset.contributionMode
            || (form.querySelector('[data-admin-campsite-selector]')?.value ? 'site' : 'place');
    const reportTargetLabel = () => {
        const mode = activeReportMode();
        return mode === 'site' ? 'Site' : (mode === 'facility' ? 'Facility' : 'Place');
    };
    const refreshSaveLabel = () => {
        const label = button.querySelector('[data-admin-save-report-label]');
        if (label) label.textContent = 'Save ' + reportTargetLabel() + ' Report';
    };
    contributionTabs?.addEventListener('llama:contribution-mode', refreshSaveLabel);
    refreshSaveLabel();

    const saveBar =
        button.closest(
            '.admin-place-report-savebar'
        );

    const reportShell =
        form.closest(
            '.admin-place-report-shell'
        );

    const reportHeader =
        reportShell?.querySelector(
            '.admin-place-report-header'
        );

    let showInapplicable =
        false;

    let applicabilityToggle =
        null;

    let applicabilityNotice =
        null;

    const syncModeratorApplicability =
        () => {
            form.querySelectorAll('[data-admin-applicability-override="1"]:not(.is-applicability-hidden)')
                .forEach(wrapper => delete wrapper.dataset.adminApplicabilityOverride);
            const hiddenFields =
                Array.from(
                    form.querySelectorAll(
                        '.contribution-field.is-applicability-hidden:not(.is-force-hidden), .contribution-check.is-applicability-hidden:not(.is-force-hidden)'
                    )
                );

            if (showInapplicable) {
                hiddenFields.forEach(
                    (wrapper) => {
                        wrapper.hidden =
                            false;

                        wrapper.dataset.adminApplicabilityOverride =
                            '1';
                    }
                );
            } else {
                form
                    .querySelectorAll(
                        '[data-admin-applicability-override="1"]'
                    )
                    .forEach(
                        (wrapper) => {
                            wrapper.hidden = wrapper.classList.contains('is-applicability-hidden')
                                || wrapper.classList.contains('is-force-hidden');

                            delete wrapper.dataset
                                .adminApplicabilityOverride;
                        }
                    );
            }

            if (applicabilityToggle) {
                applicabilityToggle.setAttribute(
                    'aria-pressed',
                    showInapplicable
                        ? 'true'
                        : 'false'
                );

                applicabilityToggle.textContent =
                    showInapplicable
                        ? 'Hide normally inapplicable questions'
                        : 'Show normally inapplicable questions';
            }

            if (applicabilityNotice) {
                applicabilityNotice.hidden =
                    !showInapplicable;
            }
        };

    if (reportHeader) {
        applicabilityToggle =
            document.createElement(
                'button'
            );

        applicabilityToggle.type =
            'button';

        applicabilityToggle.className =
            'admin-button is-muted';

        applicabilityToggle.setAttribute(
            'aria-pressed',
            'false'
        );

        applicabilityToggle.textContent =
            'Show normally inapplicable questions';

        applicabilityNotice =
            document.createElement(
                'span'
            );

        applicabilityNotice.className =
            'admin-place-muted';

        applicabilityNotice.hidden =
            true;

        applicabilityNotice.textContent =
            'Admin override is active. Normally inapplicable questions are visible and can be edited, but they still do not count toward completion.';

        applicabilityToggle.addEventListener(
            'click',
            () => {
                showInapplicable =
                    !showInapplicable;

                syncModeratorApplicability();
            }
        );

        reportHeader.append(
            applicabilityToggle,
            applicabilityNotice
        );

        form.addEventListener(
            'input',
            () => {
                if (!showInapplicable) {
                    return;
                }

                queueMicrotask(
                    syncModeratorApplicability
                );
            }
        );

        form.addEventListener(
            'change',
            () => {
                if (!showInapplicable) {
                    return;
                }

                queueMicrotask(
                    syncModeratorApplicability
                );
            }
        );
    }

    let status =
        form.querySelector(
            '[data-place-report-recovery-status]'
        );

    if (!status && saveBar) {
        status =
            document.createElement(
                'span'
            );

        status.setAttribute(
            'data-place-report-direct-save-status',
            '1'
        );

        status.setAttribute(
            'role',
            'status'
        );

        status.setAttribute(
            'aria-live',
            'polite'
        );

        status.className =
            'admin-place-report-save-status';

        saveBar.classList.add(
            'has-save-status'
        );

        saveBar.appendChild(
            status
        );
    }

    const setStatus = (
        message,
        isError = false
    ) => {
        if (!status) {
            return;
        }

        status.textContent =
            message;

        status.classList.toggle(
            'is-error',
            isError
        );
    };

    const resetButton = () => {
        window.clearTimeout(
            resetTimer
        );

        button.disabled =
            false;

        button.classList.remove(
            'is-saving',
            'is-saved',
            'is-error'
        );

        button.innerHTML =
            originalHtml;
        refreshSaveLabel();
    };

    const setButtonState = (
        state
    ) => {
        window.clearTimeout(
            resetTimer
        );

        button.classList.remove(
            'is-saving',
            'is-saved',
            'is-error'
        );

        if (state === 'saving') {
            button.disabled = true;

            button.classList.add(
                'is-saving'
            );

            button.innerHTML = `
                <span
                    class="admin-place-save-spinner"
                    aria-hidden="true"
                ></span>
                Saving...
            `;

            return;
        }

        if (state === 'saved') {
            button.disabled = false;

            button.classList.add(
                'is-saved'
            );

            button.innerHTML =
                'Saved';

            resetTimer =
                window.setTimeout(
                    resetButton,
                    2400
                );

            return;
        }

        if (state === 'error') {
            button.disabled = false;

            button.classList.add(
                'is-error'
            );

            button.innerHTML =
                'Not saved';

            resetTimer =
                window.setTimeout(
                    resetButton,
                    5000
                );
        }
    };

    const clearRecoveryCopies = () => {
        const placeId =
            String(
                form.querySelector(
                    '[name="place_id"]'
                )?.value
                || ''
            ).trim();

        if (placeId === '') {
            return;
        }
        const initialSiteId = form.dataset.adminSiteReportId;
        const recoverySuffix = initialSiteId ? `:${placeId}:site-${initialSiteId}` : `:${placeId}`;

        try {
            const remove = [];

            for (
                let i = 0;
                i < localStorage.length;
                i++
            ) {
                const key =
                    localStorage.key(i);

                if (
                    typeof key === 'string'
                    && key.startsWith(
                        'llama:place-report-recovery:admin:'
                    )
                    && key.endsWith(
                        recoverySuffix
                    )
                ) {
                    remove.push(key);
                }
            }

            remove.forEach(
                (key) =>
                    localStorage.removeItem(
                        key
                    )
            );
        } catch (_) {
        }
    };

    const stagedPhotoCount = () => {
        const raw =
            form.querySelector(
                '[name="photos_json"]'
            )?.value
            || '[]';

        try {
            const parsed =
                JSON.parse(raw);

            return Array.isArray(parsed)
                ? parsed.length
                : 0;
        } catch (_) {
            return 0;
        }
    };

    const syncPhotoUploader = () => {
        form.dispatchEvent(
            new CustomEvent(
                'llama:photo-uploader-sync'
            )
        );
    };


    const photoUploader =
        form.querySelector(
            '[data-photo-uploader]'
        );

    const photoContext =
        String(
            photoUploader?.dataset.photoContext
            || 'admin-place'
        );

    const campsiteConfigNode =
        form.querySelector(
            '[data-admin-place-campsites]'
        );

    let campsiteConfig = {
        sites: [],
        site_field_keys: [],
        place_field_keys: [],
        unknown_token: '__LLAMA_UNKNOWN__',
        unanswered_token: '__LLAMA_UNANSWERED__'
    };

    if (campsiteConfigNode) {
        try {
            campsiteConfig = {
                ...campsiteConfig,
                ...JSON.parse(
                    campsiteConfigNode.textContent
                    || '{}'
                )
            };
        } catch (_) {
            // Leave the Site editor unavailable if its page data is invalid.
        }
    }

    const campsiteSites =
        Array.isArray(campsiteConfig.sites)
            ? campsiteConfig.sites
            : [];

    const areaConfigNode =
        form.querySelector(
            '[data-admin-place-areas]'
        );

    let areaCatalog = {
        areas: []
    };

    if (areaConfigNode) {
        try {
            areaCatalog =
                JSON.parse(
                    areaConfigNode.textContent
                    || '{}'
                );
        } catch (_) {
            areaCatalog = {
                areas: []
            };
        }
    }

    const campsiteAreas =
        Array.isArray(areaCatalog.areas)
            ? areaCatalog.areas
            : [];

    const areaByScopeId =
        new Map(
            campsiteAreas
                .map(
                    (area) => [
                        Number(
                            area.scope_id
                            || 0
                        ),
                        area
                    ]
                )
                .filter(
                    ([id]) =>
                        id > 0
                )
        );

    const campsiteFieldKeys =
        Array.isArray(campsiteConfig.site_field_keys)
            ? campsiteConfig.site_field_keys
            : [];

    const placeSiteFieldKeys =
        Array.isArray(campsiteConfig.place_field_keys)
            ? campsiteConfig.place_field_keys
            : [];

    const placeSiteFieldLookup =
        new Set(placeSiteFieldKeys);

    // Place-layout policies that are also Site-eligible must use their
    // dedicated Site-only controls. The parent Place input for each key is
    // never edited, cleared or read as a Site override.
    const siteSharedFieldKeys =
        Array.isArray(campsiteConfig.site_shared_field_keys)
            ? campsiteConfig.site_shared_field_keys : [];
    const siteSharedFieldLookup = new Set(siteSharedFieldKeys);
    const siteSharedPanel = form.querySelector('[data-admin-site-shared-questions]');
    const placeSharedAnswers =
        campsiteConfig.place_shared_answers
        && typeof campsiteConfig.place_shared_answers === 'object'
            ? campsiteConfig.place_shared_answers : {};

    const showSiteSharedControls = (mode) => {
        if (!siteSharedPanel) return;
        const active = mode === 'site' && Boolean(form.querySelector('[data-admin-campsite-selector]')?.value);
        siteSharedPanel.hidden = !active;
        siteSharedPanel.disabled = !active;
    };
    contributionTabs?.addEventListener('llama:contribution-mode', event =>
        showSiteSharedControls(String(event.detail?.mode || ''))
    );
    showSiteSharedControls(activeReportMode());
    form.addEventListener('llama:campsite-selected', () => showSiteSharedControls(activeReportMode()));

    const campsiteUnknown =
        String(
            campsiteConfig.unknown_token
            || '__LLAMA_UNKNOWN__'
        );

    const campsiteUnanswered =
        String(
            campsiteConfig.unanswered_token
            || '__LLAMA_UNANSWERED__'
        );

    let campsiteDirty = false;
    // Site Location is independent metadata; it still participates in the
    // existing unsaved-Site-switch warning and the atomic Save Site action.
    form.addEventListener('llama:admin-site-location-dirty', () => {
        if (activeCampsiteId !== '') campsiteDirty = true;
    });
    let activeCampsiteId = '';

    let siteAnswersField =
        form.querySelector(
            '[name="admin_site_answers_json"]'
        );

    if (!siteAnswersField) {
        siteAnswersField =
            document.createElement(
                'input'
            );

        siteAnswersField.type =
            'hidden';

        siteAnswersField.name =
            'admin_site_answers_json';

        form.appendChild(
            siteAnswersField
        );
    }

    let pendingSiteChanges =
        null;

    const bulkTouched = new Set();
    const overwritePanel = form.querySelector('[data-admin-overwrite-site-panel]');
    const overwriteToggle = form.querySelector('[data-admin-overwrite-site-answers]');
    let editingAllSites = false; // True for either explicit bulk mode.
    let activeBulkMode = '';
    const multipleSiteIds = new Set();
    const multiplePanel = form.querySelector('[data-admin-multiple-sites]');
    const multipleChoices = Array.from(multiplePanel?.querySelectorAll('[data-admin-multiple-site]') || []);
    const multipleCount = multiplePanel?.querySelector('[data-admin-multiple-count]');
    const isBulkMode = mode => mode === 'all-sites' || mode === 'multiple-sites';
    const bulkTargetSites = () => activeBulkMode === 'multiple-sites'
        ? campsiteSites.filter(site => multipleSiteIds.has(String(site.id)))
        : campsiteSites;
    const syncMultiplePicker = () => {
        if (!multiplePanel) return;
        multiplePanel.hidden = activeBulkMode !== 'multiple-sites';
        multipleChoices.forEach(choice => {
            choice.setAttribute('aria-pressed', String(multipleSiteIds.has(choice.dataset.adminMultipleSite)));
        });
        if (multipleCount) multipleCount.textContent = multipleSiteIds.size + ' selected';
    };
    const clearBulkConsensusNotes = () => {
        form.querySelectorAll('[data-admin-bulk-mixed-note], [data-admin-bulk-summary]')
            .forEach(note => note.remove());
    };

    const resetBulk = () => {
        bulkTouched.clear();
        clearBulkConsensusNotes();
        if (overwriteToggle) overwriteToggle.checked = false;
        if (overwritePanel) overwritePanel.hidden = !editingAllSites;
        syncMultiplePicker();
    };

    const controlNameFor = (key) => siteSharedFieldLookup.has(key)
        ? `admin_site_${key}` : key;
    const unknownNameFor = (key) => siteSharedFieldLookup.has(key)
        ? `admin_site__report_unknown[${key}]` : `_report_unknown[${key}]`;
    const controlsFor = (key) => {
        const root = siteSharedFieldLookup.has(key) && siteSharedPanel
            ? siteSharedPanel : form;
        const name = controlNameFor(key);
        return Array.from(root.querySelectorAll(
            `[name="${name}"], [name="${name}[]"], [name="${unknownNameFor(key)}"]`
        ));
    };

    const campsiteSelect = form.querySelector('[data-admin-campsite-selector]');

    const selectedCampsite =
        () => {
            const selected =
                String(
                    campsiteSelect?.value
                    || ''
                ).trim();

            if (selected === '') {
                return null;
            }

            return (
                campsiteSites.find(
                    (site) =>
                        String(
                            site.id
                            || ''
                        ) === selected
                )
                || null
            );
        };

    const importedSelectLabel = (
        key,
        value
    ) => {
        const stringValue =
            String(value).trim();

        if (stringValue === '') {
            return '';
        }

        const numericValue =
            Number(stringValue);

        const isNumeric =
            Number.isFinite(numericValue);

        const formattedNumber =
            isNumeric
                ? numericValue.toLocaleString(
                    undefined,
                    {
                        maximumFractionDigits: 2
                    }
                )
                : stringValue;

        if (key === 'max_people' && isNumeric) {
            return `${formattedNumber} ${numericValue === 1 ? 'person' : 'people'}`;
        }

        if (key === 'vehicle_capacity' && isNumeric) {
            return `${formattedNumber} ${numericValue === 1 ? 'vehicle' : 'vehicles'}`;
        }

        if (
            key.endsWith('_feet')
            && isNumeric
        ) {
            return `${formattedNumber} ft`;
        }

        return stringValue;
    };

    const ensureSelectValue = (
        select,
        key,
        value
    ) => {
        const stringValue =
            String(value);
        if (key === 'site_type_of_use') {
            select.querySelector('[data-previous-site-use]')?.remove();
        }

        const found =
            Array.from(select.options)
                .some(
                    option =>
                        option.value === stringValue
                );

        if (!found && stringValue !== '') {
            const option =
                document.createElement(
                    'option'
                );

            option.value = stringValue;
            option.textContent =
                importedSelectLabel(
                    key,
                    stringValue
                );
            if (key === 'site_type_of_use') {
                option.dataset.previousSiteUse = '1';
                option.textContent += ' (previous entry)';
            }
            select.appendChild(option);
        }

        select.value = stringValue;
    };

    const setSiteFieldValue = (
        key,
        value
    ) => {
        const controls =
            controlsFor(key);

        if (controls.length === 0) {
            return;
        }

        const choices = controls.filter(control => control.name === `${controlNameFor(key)}[]`);
        if (choices.length) {
            const selected = Array.isArray(value) ? value : [];
            choices.forEach(control => {
                control.checked = selected.includes(control.value);
            });
            const unknown = controls.find(control => control.name === unknownNameFor(key));
            if (unknown) unknown.checked = value === campsiteUnknown;
            return;
        }

        const stringValue =
            value === null
            || value === undefined
                ? ''
                : (typeof value === 'boolean' ? (value ? '1' : '0') : String(value));

        const radioControls =
            controls.filter(
                control =>
                    control.type === 'radio'
            );

        if (radioControls.length > 0) {
            radioControls.forEach(control => {
                control.checked =
                    control.value === stringValue;
            });

            const hidden =
                controls.find(
                    control =>
                        control.type === 'hidden'
                );

            if (hidden) {
                hidden.value =
                    campsiteUnanswered;
            }

            return;
        }

        const control =
            controls.find(
                item =>
                    item.type !== 'hidden'
            )
            || controls[0];

        if (control.tagName === 'SELECT') {
            ensureSelectValue(
                control,
                key,
                stringValue
            );
        } else if (control.type === 'checkbox') {
            control.checked =
                stringValue === '1'
                || stringValue.toLowerCase() === 'true';
        } else {
            control.value = stringValue;
        }
    };

    const clearSiteFields = () => {
        campsiteFieldKeys.forEach(key => {
            setSiteFieldValue(
                key,
                ''
            );
        });
    };

    const currentCampsiteFormValues = (onlyKey = null) => {
        const values = {};

        (onlyKey === null ? campsiteFieldKeys : [onlyKey]).forEach(key => {
            const controls =
                controlsFor(key);

            if (controls.length === 0) {
                return;
            }

            const choices = controls.filter(control => control.name === `${controlNameFor(key)}[]`);
            if (choices.length) {
                const unknown = controls.find(control => control.name === unknownNameFor(key));
                values[key] = unknown?.checked
                    ? campsiteUnknown
                    : choices.filter(control => control.checked).map(control => control.value);
                return;
            }

            const radios =
                controls.filter(
                    control =>
                        control.type === 'radio'
                );

            if (radios.length > 0) {
                const checked =
                    radios.find(
                        control =>
                            control.checked
                    );

                if (checked) {
                    values[key] =
                        checked.value;
                }

                return;
            }

            const control =
                controls.find(
                    item =>
                        item.type !== 'hidden'
                )
                || controls[0];

            if (control.type === 'checkbox') {
                values[key] =
                    control.checked
                        ? '1'
                        : '0';
                return;
            }

            values[key] =
                control.value;
        });

        return values;
    };

    const currentPlaceSiteSectionValues = () => {
        const values =
            currentCampsiteFormValues();

        return Object.fromEntries(
            Object.entries(values)
                .filter(
                    ([key]) =>
                        placeSiteFieldLookup.has(key)
                )
        );
    };

    let placeSiteSectionValues =
        currentPlaceSiteSectionValues();

    let placeSiteDirty = false;

    const rememberSavedPlaceSiteSection = () => {
        placeSiteSectionValues =
            currentPlaceSiteSectionValues();

        placeSiteDirty = false;
    };

    const valuesEqual =
        (left, right) => {
            if (Array.isArray(left) && Array.isArray(right)) {
                return JSON.stringify([...left].sort()) === JSON.stringify([...right].sort());
            }
            // Boolean answers from the catalog are rendered as radio values
            // "1"/"0". Compare those representations without turning an
            // unchanged inherited answer into a Site-owned override.
            const normalize = value => typeof value === 'boolean'
                ? (value ? '1' : '0')
                : value;
            return normalize(left) === normalize(right);
        };

    const siteAreaOverrides =
        (site) => {
            const areaId =
                Number(
                    site?.parent_area_id
                    || 0
                );

            if (areaId < 1) {
                return {};
            }

            const area =
                areaByScopeId.get(
                    areaId
                );

            return (
                area?.form_values
                && typeof area.form_values === 'object'
                    ? area.form_values
                    : {}
            );
        };

    const siteBaseValues =
        (site) => {
            const values = {};

            campsiteFieldKeys.forEach(key => {
                if (placeSiteFieldLookup.has(key)
                    && Object.prototype.hasOwnProperty.call(placeSiteSectionValues, key)) {
                    values[key] = placeSiteSectionValues[key];
                } else if (siteSharedFieldLookup.has(key)
                    && Object.prototype.hasOwnProperty.call(placeSharedAnswers, key)) {
                    values[key] = placeSharedAnswers[key];
                }
            });

            const areaValues =
                siteAreaOverrides(
                    site
                );

            Object.entries(
                areaValues
            ).forEach(
                ([key, value]) => {
                    if (
                        (placeSiteFieldLookup.has(key) || siteSharedFieldLookup.has(key))
                        && campsiteFieldKeys.includes(key)
                    ) {
                        values[key] = value;
                    }
                }
            );

            const imported =
                site?.imported_values
                && typeof site.imported_values === 'object'
                    ? site.imported_values
                    : {};

            Object.entries(
                imported
            ).forEach(
                ([key, value]) => {
                    if (
                        campsiteFieldKeys.includes(
                            key
                        )
                    ) {
                        values[key] =
                            value;
                    }
                }
            );

            return values;
        };

    const siteOverrideValues =
        (site) =>
            (
                site?.override_values
                && typeof site.override_values === 'object'
                    ? site.override_values
                    : {}
            );

    const siteEffectiveValues =
        (site) => ({
            ...siteBaseValues(
                site
            ),
            ...siteOverrideValues(
                site
            ),
        });

    // A selected Site's effective dependencies are not the parent Place's
    // editable controls. The nearest recorded Area answers and Site controls
    // take precedence; a recorded No/Unknown must never fall back to Yes.
    // Bulk editing uses the visible consensus or pending edit, never a
    // hidden parent Place control. Mixed/unanswered parents remain unanswered.
    form.llamaAdminSiteContextValue = key => {
        if (activeReportMode() !== 'site' || (!activeCampsiteId && !editingAllSites)) return undefined;
        if (campsiteFieldKeys.includes(key) && controlsFor(key).length) {
            const values = currentCampsiteFormValues(key);
            return Object.prototype.hasOwnProperty.call(values, key) ? values[key] : '';
        }
        const site = editingAllSites ? null : selectedCampsite();
        const areaValues = site ? siteAreaOverrides(site) : {};
        if (Object.prototype.hasOwnProperty.call(areaValues, key)) return areaValues[key];
        const parent = campsiteConfig.place_context;
        if (parent && Object.prototype.hasOwnProperty.call(parent, key)) return parent[key];
        // Older cached pages/test fixtures may lack context; ordinary
        // non-Site controls retain their previous evaluation behavior.
        return undefined;
    };

    const siteFieldNormallyHidden = key => {
        const wrapper = controlsFor(key)[0]?.closest('[data-report-field], [data-report-compound-question]');
        return Boolean(wrapper?.classList.contains('is-applicability-hidden')
            && wrapper.dataset.adminApplicabilityOverride !== '1');
    };

    // A bulk editing value is not an answer of its own. It is a projection
    // of the current effective answer on EVERY Site, including imported,
    // inherited and locally overridden answers. An unanswered Site differs
    // from one with an explicit No or Unknown.
    const comparableSiteValue = (value) => {
        if (value === null || value === undefined
            || value === '' || value === campsiteUnanswered) {
            return 'unanswered';
        }
        if (Array.isArray(value)) {
            return 'list:' + JSON.stringify(value.map(String).sort());
        }
        if (typeof value === 'boolean') {
            return value ? 'value:1' : 'value:0';
        }
        return 'value:' + String(value);
    };

    const sharedSiteAnswers = (sites = campsiteSites) => {
        const common = {};
        const mixed = new Set();
        if (!sites.length) {
            return {common, mixed};
        }
        const allValues = sites.map(siteEffectiveValues);
        campsiteFieldKeys.forEach(key => {
            const firstValue = Object.prototype.hasOwnProperty.call(allValues[0], key)
                ? allValues[0][key] : undefined;
            const reference = comparableSiteValue(firstValue);
            const identical = allValues.every(values =>
                comparableSiteValue(Object.prototype.hasOwnProperty.call(values, key)
                    ? values[key] : undefined) === reference
            );
            if (!identical) {
                mixed.add(key);
            } else if (reference !== 'unanswered'
                && reference !== 'list:[]') {
                common[key] = firstValue;
            }
        });
        return {common, mixed};
    };

    const showMixedSiteNote = (key) => {
        const container = controlsFor(key)[0]?.closest('[data-report-field]');
        if (!container) return;
        const note = document.createElement('small');
        note.className = 'place-report-answer-context';
        note.dataset.adminBulkMixedNote = key;
        note.textContent = 'Mixed across Sites. Select an answer to change it.';
        container.appendChild(note);
    };

    // Apply the exact same fill-unanswered/overwrite rule used by PHP to
    // the browser snapshot only AFTER the transaction succeeded. Recomputing
    // consensus immediately then matches what a fresh server load will show.
    const rememberSavedBulkAnswers = (answers, receipt, siteIds) => {
        // The server must acknowledge every intended Site and return actual
        // stored overrides. Never paint the requested values as saved.
        if (!receipt || !Array.isArray(receipt.site_results)
            || receipt.site_results.length !== siteIds.length
            || new Set(receipt.site_results.map(row => row.id)).size !== siteIds.length
            || receipt.site_results.some(row => !siteIds.includes(row.id)
                || !row.overrides || typeof row.overrides !== 'object')) {
            throw new Error('Bulk Site save could not be verified. Reload before trying again.');
        }
        receipt.site_results.forEach(row => {
            const site = campsiteSites.find(item => String(item.id) === row.id);
            if (!site) return;
            const overrides = {...siteOverrideValues(site)};
            Object.keys(answers).forEach(key => delete overrides[key]);
            Object.entries(row.overrides).forEach(([key,value]) => { overrides[key]=value; });
            site.override_values=overrides;
            site.form_values=siteEffectiveValues(site);
        });
    };

    const siteChanges =
        (
            site,
            current
        ) => {
            const result = {};
            const base =
                siteBaseValues(
                    site
                );
            const overrides =
                siteOverrideValues(
                    site
                );

            campsiteFieldKeys.forEach(
                (key) => {
                    const controls = controlsFor(key);
                    if (!controls.length || siteFieldNormallyHidden(key)) {
                        return;
                    }
                    const unanswered = controls.some(control => control.name === `${controlNameFor(key)}[]`) ? [] : '';

                    const baseValue =
                        Object.prototype.hasOwnProperty.call(
                            base,
                            key
                        )
                            ? base[key]
                            : unanswered;

                    const hasOverride =
                        Object.prototype.hasOwnProperty.call(
                            overrides,
                            key
                        );

                    const beforeEffective =
                        hasOverride
                            ? overrides[key]
                            : baseValue;

                    const value =
                        Object.prototype.hasOwnProperty.call(
                            current,
                            key
                        )
                            ? current[key]
                            : unanswered;

                    if (
                        valuesEqual(
                            beforeEffective,
                            value
                        )
                    ) {
                        return;
                    }

                    if (
                        hasOverride
                        && valuesEqual(
                            baseValue,
                            value
                        )
                    ) {
                        result[key] =
                            campsiteUnanswered;
                        return;
                    }

                    if (
                        !hasOverride
                        && valuesEqual(
                            baseValue,
                            value
                        )
                    ) {
                        return;
                    }

                    result[key] =
                        value;
                }
            );

            return result;
        };

    const rememberSavedCampsite = () => {
        if (activeCampsiteId === '') {
            return;
        }

        const site =
            campsiteSites.find(
                item =>
                    String(item.id) ===
                    activeCampsiteId
            );

        if (!site) {
            return;
        }

        const overrides = {
            ...siteOverrideValues(
                site
            )
        };

        Object.entries(
            pendingSiteChanges
            || {}
        ).forEach(
            ([key, value]) => {
                if (
                    value === ''
                    || value === campsiteUnanswered
                ) {
                    delete overrides[key];
                } else {
                    overrides[key] =
                        value;
                }
            }
        );

        site.override_values =
            overrides;

        site.form_values =
            siteEffectiveValues(
                site
            );

        pendingSiteChanges =
            null;

        siteAnswersField.value =
            '';
    };


    const loadPlaceSiteSection = () => {
        clearSiteFields();

        Object.entries(
            placeSiteSectionValues
        ).forEach(
            ([key, value]) => {
                if (
                    placeSiteFieldLookup.has(key)
                ) {
                    setSiteFieldValue(
                        key,
                        value
                    );
                }
            }
        );

        activeCampsiteId = '';
        activeBulkMode = '';
        editingAllSites = false;
        resetBulk();
        campsiteDirty = false;
        placeSiteDirty = false;

        form.dispatchEvent(
            new CustomEvent(
                'llama:campsite-selected',
                {
                    detail: {
                        campsiteId: '',
                        label:
                            'Place',
                        scope:
                            'place',
                    },
                }
            )
        );
    };

    const loadAllSitesSection = () => {
        // Reuse the bulk editor without loading Place values or emitting
        // an intermediate Place event for every selection change.
        activeCampsiteId = '';
        activeBulkMode = campsiteSelect?.value === 'multiple-sites' ? 'multiple-sites' : 'all-sites';
        editingAllSites = true;
        campsiteDirty = false;
        placeSiteDirty = false;
        resetBulk();
        const sites = bulkTargetSites();
        clearSiteFields();
        const {common, mixed} = sharedSiteAnswers(sites);
        Object.entries(common).forEach(([key, value]) => setSiteFieldValue(key, value));
        mixed.forEach(showMixedSiteNote);

        const sitePicker = campsiteSelect?.closest('[data-admin-site-picker]');
        if (sitePicker) {
            const summary = document.createElement('small');
            summary.className = 'place-report-answer-context';
            summary.dataset.adminBulkSummary = '1';
            summary.textContent = sites.length
                ? 'Common answers are prefilled from ' + (activeBulkMode === 'all-sites' ? 'all ' : '') + sites.length + ' Sites. Mixed answers are left blank. Only changed answers are saved.'
                : 'Select one or more Sites below before editing and saving.';
            sitePicker.appendChild(summary);
        }

        form.dispatchEvent(new CustomEvent('llama:campsite-selected', {
            detail: {campsiteId: '', label: activeBulkMode === 'multiple-sites' ? 'Multiple sites' : 'All Sites', scope: activeBulkMode}
        }));
    };

    const changeMultipleSelection = next => {
        if (busy || activeBulkMode !== 'multiple-sites') return;
        if (bulkTouched.size && !window.confirm('Discard unsaved Site changes before changing the selection?')) return;
        multipleSiteIds.clear();
        next.forEach(id => multipleSiteIds.add(id));
        loadAllSitesSection();
    };
    multipleChoices.forEach(choice => choice.addEventListener('click', () => {
        const id = choice.dataset.adminMultipleSite;
        const next = new Set(multipleSiteIds);
        if (next.has(id)) next.delete(id); else next.add(id);
        changeMultipleSelection(next);
    }));
    multiplePanel?.querySelector('[data-admin-multiple-all]')?.addEventListener('click', () =>
        changeMultipleSelection(multipleChoices.map(choice => choice.dataset.adminMultipleSite))
    );
    multiplePanel?.querySelector('[data-admin-multiple-clear]')?.addEventListener('click', () =>
        changeMultipleSelection([])
    );

    const loadCampsite = (
        siteId
    ) => {
        if (isBulkMode(String(siteId))) {
            loadAllSitesSection();
            return;
        }
        const site =
            campsiteSites.find(
                item =>
                    String(item.id) ===
                    String(siteId)
            );

        if (!site) {
            loadPlaceSiteSection();
            return;
        }

        clearSiteFields();

        const values =
            siteEffectiveValues(
                site
            );

        Object.entries(values)
            .forEach(
                ([key, value]) => {
                    if (
                        campsiteFieldKeys.includes(key)
                    ) {
                        setSiteFieldValue(
                            key,
                            value
                        );
                    }
                }
            );

        activeBulkMode = '';
        editingAllSites = false;
        resetBulk();
        activeCampsiteId =
            String(site.id);
        const siteSection = campsiteSelect.closest('[data-report-main-section="site"]');
        if (siteSection) siteSection.open = true;
        campsiteDirty = false;
        placeSiteDirty = false;
        // Programmatically populating fields doesn't emit input/change events.
        // Notify the section-completion view after every Site switch.
        form.dispatchEvent(new CustomEvent('llama:campsite-selected', {
            detail: {
                campsiteId: activeCampsiteId,
                label: String(site.label || `Site ${site.id}`)
            }
        }));
    };

    campsiteFieldKeys.forEach(key => {
        controlsFor(key).forEach(control => {
            control.addEventListener(
                'change',
                () => {
                    if (editingAllSites) {
                        bulkTouched.add(key);
                        form.querySelectorAll('[data-admin-bulk-mixed-note]')
                            .forEach(note => {
                                if (note.dataset.adminBulkMixedNote === key) note.remove();
                            });
                        return;
                    }
                    if (activeCampsiteId !== '') {
                        campsiteDirty = true;
                        return;
                    }

                    if (
                        placeSiteFieldLookup.has(key)
                    ) {
                        placeSiteDirty = true;
                    }
                }
            );
        });
    });

    campsiteFieldKeys.forEach(key => {
        controlsFor(key).forEach(control => {
            control.addEventListener('input', () => {
                if (editingAllSites) {
                    bulkTouched.add(key);
                    form.querySelectorAll('[data-admin-bulk-mixed-note]')
                        .forEach(note => {
                            if (note.dataset.adminBulkMixedNote === key) note.remove();
                        });
                }
            });
        });
    });

    if (campsiteSelect) {
        campsiteSelect.addEventListener(
            'change',
            () => {
                const next =
                    campsiteSelect.value;

                if (busy) {
                    campsiteSelect.value = activeBulkMode || activeCampsiteId;
                    return;
                }
                if (editingAllSites && bulkTouched.size > 0 && next !== activeBulkMode
                    && !window.confirm('Discard unsaved bulk Site changes?')) {
                    campsiteSelect.value = activeBulkMode;
                    return;
                }

                if (
                    activeCampsiteId === ''
                    && placeSiteDirty
                    && next !== ''
                    && !window.confirm(
                        'Switch to a Site and discard unsaved Place Site-section changes?'
                    )
                ) {
                    campsiteSelect.value = '';
                    return;
                }

                if (
                    campsiteDirty
                    && activeCampsiteId !== ''
                    && next !== activeCampsiteId
                    && !window.confirm(
                        'Switch Sites and discard unsaved changes to the current Site?'
                    )
                ) {
                    campsiteSelect.value =
                        activeCampsiteId;
                    return;
                }
                if (
                    activeCampsiteId === ''
                    && next !== ''
                ) {
                    placeSiteDirty = false;
                }

                loadCampsite(next);
            }
        );

        // The server selects a Site only when an explicit, valid Site link was opened.
        loadCampsite(campsiteSelect.value);
    }

    form.addEventListener(
        'llama:admin-place-report-save-starting',
        () => {
            siteAnswersField.value =
                '';

            pendingSiteChanges =
                null;

            if (
                activeCampsiteId === ''
            ) {
                return;
            }

            const site =
                campsiteSites.find(
                    (item) =>
                        String(
                            item.id
                            || ''
                        ) === activeCampsiteId
                );

            if (!site) {
                return;
            }

            pendingSiteChanges =
                siteChanges(
                    site,
                    currentCampsiteFormValues()
                );

            siteAnswersField.value =
                JSON.stringify(
                    pendingSiteChanges
                );
        }
    );

    form.addEventListener('llama:campsite-selected', () => {
        if (showInapplicable) queueMicrotask(syncModeratorApplicability);
    });
    contributionTabs?.addEventListener('llama:contribution-mode', () => {
        form.dispatchEvent(new CustomEvent('llama:admin-site-context-changed'));
        if (showInapplicable) queueMicrotask(syncModeratorApplicability);
    });

    // Browser alert/confirm dialogs may be suppressed when returning to a
    // backgrounded mobile tab. Keep the bulk review and receipt in the page.
    let bulkReview = null;
    const closeBulkReview = () => {
        if (!bulkReview) return;
        bulkReview.remove();
        bulkReview = null;
    };
    const showBulkReview = (payload, message) => {
        closeBulkReview();
        const panel = document.createElement('section');
        panel.className = 'admin-bulk-save-review';
        panel.dataset.adminBulkSaveReview = '1';
        panel.setAttribute('aria-label', 'Review bulk Site changes');
        const details = document.createElement('pre');
        details.textContent = message;
        const actions = document.createElement('div');
        actions.className = 'admin-bulk-save-review-actions';
        const cancel = document.createElement('button');
        cancel.type = 'button';
        cancel.className = 'admin-button is-muted';
        cancel.textContent = 'Cancel';
        cancel.dataset.adminBulkSaveCancel = '1';
        const apply = document.createElement('button');
        apply.type = 'button';
        apply.className = 'admin-button';
        apply.textContent = 'Apply changes';
        apply.dataset.adminBulkSaveConfirm = '1';
        actions.append(cancel, apply);
        panel.append(details, actions);
        (saveBar || form).appendChild(panel);
        bulkReview = panel;
        cancel.addEventListener('click', () => {
            closeBulkReview();
            setStatus('Bulk Site changes not saved.');
            button.focus();
        });
        apply.addEventListener('click', () => {
            closeBulkReview();
            // Recompute selection, answers and overwrite mode before sending;
            // if anything changed, show a fresh review, never submit stale intent.
            save(payload);
        });
        setStatus('Review the Site changes below, then select Apply changes.');
        apply.focus();
    };
    const invalidateBulkReview = () => {
        if (!bulkReview) return;
        closeBulkReview();
        setStatus('Site changes updated. Select Save Site Report to review again.');
    };
    form.addEventListener('input', invalidateBulkReview);
    form.addEventListener('change', invalidateBulkReview);
    form.addEventListener('llama:campsite-selected', invalidateBulkReview);
    contributionTabs?.addEventListener('llama:contribution-mode', invalidateBulkReview);

    const save = async (approvedPayload = '') => {
        if (busy) return;
        let bulkPayload = '';
        let bulkReceiptMessage = '';
        closeBulkReview();
        if (editingAllSites && activeReportMode() === 'site') {
            const sites = bulkTargetSites();
            if (!sites.length) {
                setStatus('Select at least one Site before saving.', true);
                return;
            }
            const values = currentCampsiteFormValues();
            const answers = {};
            bulkTouched.forEach(key => {
                if (!campsiteFieldKeys.includes(key)) return;
                const value = values[key];
                if (value !== undefined && value !== '' && value !== campsiteUnanswered
                    && (!Array.isArray(value) || value.length > 0)) {
                    answers[key] = value;
                }
            });
            const keys = Object.keys(answers);
            if (!keys.length) {
                setStatus('No Site answers were changed for bulk editing.', true);
                return;
            }
            const mode = overwriteToggle?.checked ? 'OVERWRITE existing answers' : 'fill unanswered fields only';
            const preview = keys.map(key => `${key}: ${String(answers[key])}`).join('\n');
            bulkPayload = JSON.stringify({answers, overwrite: Boolean(overwriteToggle?.checked),
                site_ids: sites.map(site => String(site.id))});
            if (approvedPayload !== bulkPayload) {
                showBulkReview(bulkPayload, `Apply ${keys.length} answer(s) to up to ${sites.length} Sites?\nMode: ${mode}\n\n${preview}\n\nThis action updates individual Site records. If any intended write does not apply to its Site, the entire batch is rejected.`);
                return;
            }
        }
        if (busy || (approvedPayload && !bulkPayload)) {
            return;
        }

        const beforeSave = new CustomEvent('llama:admin-place-report-before-save', {
            bubbles: true, cancelable: true,
            detail: {mode: activeReportMode()}
        });
        form.dispatchEvent(beforeSave);
        if (beforeSave.defaultPrevented) {
            return; // The Site GPS validator owns its field-level message.
        }

        busy = true;

        syncPhotoUploader();

        form.dispatchEvent(
            new CustomEvent(
                'llama:admin-place-report-save-starting',
                {detail: {bulkSiteFields: bulkPayload ? campsiteFieldKeys : []}}
            )
        );

        const expectedPhotos =
            stagedPhotoCount();

        setButtonState(
            'saving'
        );

        setStatus(
            expectedPhotos > 0
                ? `Saving ${reportTargetLabel()} Report and ${expectedPhotos} photo${expectedPhotos === 1 ? '' : 's'}...`
                : `Saving ${reportTargetLabel()} Report to the database...`
        );

        const controller =
            new AbortController();

        const timeout =
            window.setTimeout(
                () => controller.abort(),
                45000
            );

        try {
            let saveData = new FormData(form);
            // The Site selector can retain its previous value after changing
            // back to the Place tab. Do not save hidden Site answers or route
            // a Place-only save through that stale Site target.
            const mode = activeReportMode();
            saveData.set('admin_report_mode', mode);
            // Never trust a lingering hidden input to enable the override.
            // Bulk saves always use normal applicability, even if toggled on.
            saveData.delete('admin_applicability_override');
            if (showInapplicable && !bulkPayload && (mode === 'place' || mode === 'site')) {
                saveData.set('admin_applicability_override', '1');
            }
            if (mode === 'place' && !showInapplicable) {
                form.querySelectorAll('[data-report-field].is-applicability-hidden, [data-report-compound-question].is-applicability-hidden')
                    .forEach(wrapper => {
                        for (const control of wrapper.querySelectorAll('[name]')) {
                            if (control.name) saveData.delete(control.name);
                        }
                    });
            }
            if (mode !== 'facility') {
                // An old Area payload must not be saved while editing Place
                // or Site, even if the selector keeps a previous value.
                saveData.delete('selected_area_id');
                saveData.delete('admin_area_answers_json');
                for (const name of ['facility_name', 'facility_kind', 'facility_notes',
                    'facility_coordinates', 'facility_coordinates_changed']) saveData.delete(name);
            }
            if (mode !== 'site') {
                // Site coordinates only belong to the explicitly selected Site.
                saveData.delete('admin_site_coordinates_changed');
                saveData.delete('site_coordinates');
            }
            if (mode !== 'site' && !bulkPayload) {
                saveData.delete('selected_campsite_id');
                saveData.delete('admin_site_answers_json');
            }
            if (bulkPayload) {
                saveData.delete('selected_campsite_id');
                // Send the actual bulk intent before the questionnaire's
                // many controls, and omit unrelated answer inputs entirely.
                const compact = new FormData();
                compact.set('admin_report_mode', 'site');
                compact.set('admin_bulk_site_answers_json', bulkPayload);
                for (const [name,value] of saveData.entries()) {
                    if (['csrf_token','place_id','place_admin_action','_rating_scale_version',
                        'photo_stage_token','photos_json','admin_photo_owner','admin_photo_gallery_json',
                        'remove_existing_photo_ids','remove_existing_photo_ids[]',
                        'remove_existing_photos','remove_existing_photos[]'].includes(name)) {
                        compact.append(name,value);
                    }
                }
                saveData=compact;
            }

            // Site-only answers need an individual Site or the bulk payload.
            if (!selectedCampsite()) {
                campsiteFieldKeys.forEach(key => {
                    if (!placeSiteFieldLookup.has(key)) {
                        saveData.delete(key);
                        saveData.delete(`${key}[]`);
                    }
                });
            }

            const response =
                await fetch(
                    // A named form input can shadow the native action property.
                    // Read the attribute rather than accidentally fetching an HTMLInputElement.
                    form.getAttribute('action')
                        ? new URL(form.getAttribute('action'), document.baseURI).href
                        : window.location.href,
                    {
                        method: 'POST',
                        body:
                            saveData,
                        credentials:
                            'same-origin',
                        cache:
                            'no-store',
                        redirect:
                            'follow',
                        headers: {
                            Accept:
                                'application/json',
                            'X-Llama-Admin-Save':
                                'place-report',
                        },
                        signal:
                            controller.signal,
                    }
                );

            const raw =
                await response.text();

            let payload = null;

            try {
                payload =
                    JSON.parse(raw);
            } catch (_) {
                throw new Error(
                    'The server returned an unexpected response while saving.'
                );
            }

            if (
                !response.ok
                || payload?.success !== true
            ) {
                const reference =
                    payload?.reference
                        ? ` Error reference: ${payload.reference}`
                        : '';

                throw new Error(
                    (
                        payload?.message
                        || `Server returned HTTP ${response.status}.`
                    )
                    + reference
                );
            }

            const photosAdded =
                Number(
                    payload.photos_added
                    || 0
                );

            if (
                expectedPhotos > 0
                && photosAdded
                    !== expectedPhotos
            ) {
                throw new Error(
                    `The Place Report saved, but only ${photosAdded} of ${expectedPhotos} staged photos were attached.`
                );
            }

            const csrfToken =
                form.querySelector(
                    'input[name="csrf_token"]'
                );

            if (
                csrfToken
                && typeof payload.csrf_token
                    === 'string'
                && payload.csrf_token !== ''
            ) {
                csrfToken.value =
                    payload.csrf_token;
            }

            if (bulkPayload) {
                const applied = JSON.parse(bulkPayload);
                rememberSavedBulkAnswers(applied.answers, payload.bulk_receipt, applied.site_ids);
                loadAllSitesSection();
                const receipt=payload.bulk_receipt;
                bulkReceiptMessage = `Bulk update: ${receipt.sites} Sites updated, ${receipt.answers} answers saved. ${receipt.already_matching} already matched; ${receipt.protected} protected answers left unchanged.`;
            }
            clearRecoveryCopies();

            if (activeCampsiteId === '') {
                if (!bulkPayload) rememberSavedPlaceSiteSection();
            } else {
                rememberSavedCampsite();
                campsiteDirty = false;
            }

            form.dispatchEvent(new CustomEvent('llama:campsite-saved', {
                detail: {
                    campsiteId:
                        activeCampsiteId,
                    scope:
                        activeCampsiteId === ''
                            ? 'place'
                            : 'site',
                }
            }));

            form.dispatchEvent(
                new CustomEvent(
                    'llama:photo-uploader-committed',
                    {
                        detail: {
                            context:
                                photoContext,
                            count:
                                photosAdded,
                            total:
                                Number(
                                    payload.photo_total
                                    || 0
                                ),
                        },
                    }
                )
            );

            // The gallery editor shares the same successful database
            // transaction. Reconcile its order, captions and Hero state from
            // the committed server response without reloading other fields.
            form.dispatchEvent(new CustomEvent('llama:photo-gallery-saved', {
                detail: {
                    target: String(payload.gallery_target || ''),
                    gallery: Array.isArray(payload.gallery) ? payload.gallery : []
                }
            }));

            setButtonState(
                'saved'
            );

            const savedAt =
                new Date()
                    .toLocaleTimeString(
                        [],
                        {
                            hour:
                                'numeric',
                            minute:
                                '2-digit',
                        }
                    );

            setStatus(
                photosAdded > 0
                    ? `Saved to the database at ${savedAt}. ${photosAdded} photo${photosAdded === 1 ? '' : 's'} attached to this ${reportTargetLabel()}.`
                    : `Saved to the database at ${savedAt}.` + (bulkReceiptMessage ? ' ' + bulkReceiptMessage : '')
            );

            window.dispatchEvent(
                new CustomEvent(
                    'llama:admin-place-report-saved',
                    {
                        detail: {
                            placeId:
                                form.querySelector(
                                    '[name="place_id"]'
                                )?.value
                                || '',
                            photosAdded,
                            photoTotal:
                                Number(
                                    payload.photo_total
                                    || 0
                                ),
                        },
                    }
                )
            );

        } catch (error) {
            const message =
                error?.name
                    === 'AbortError'
                    ? 'Not saved. The server did not respond within 45 seconds. Your browser backup and staged photos are still intact.'
                    : (
                        error?.message
                        || 'Not saved. Your browser backup and staged photos are still intact.'
                    );

            setButtonState(
                'error'
            );

            setStatus(
                message,
                true
            );

        } finally {
            window.clearTimeout(
                timeout
            );

            busy = false;
        }
    };

    /*
     * This is the only live Admin save handler. Capture phase remains
     * intentional so a stale cached copy of an older shared script
     * cannot compete with the authoritative save path.
     */
    button.addEventListener(
        'click',
        (event) => {
            event.preventDefault();
            event.stopImmediatePropagation();

            save();
        },
        true
    );

    /*
     * Also own keyboard-based form submission.
     */
    form.addEventListener(
        'submit',
        (event) => {
            event.preventDefault();
            event.stopImmediatePropagation();

            save();
        },
        true
    );

    /*
     * Safari can restore the page from its back-forward cache while the
     * button still looks busy. The dedicated saver owns that UI state too.
     */
    window.addEventListener(
        'pageshow',
        (event) => {
            if (!event.persisted) {
                return;
            }

            busy = false;
            closeBulkReview();
            resetButton();
        }
    );

})();
