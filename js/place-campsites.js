(() => {
    const initialize = () => {
    'use strict';
    const scope = window.LlamaScoutSeasonScope?.current;
    const listen = (target, ...args) => scope ? scope.listen(target, ...args) : target.addEventListener(...args);
    const requestFetch = (...args) => scope ? scope.fetch(...args) : window.fetch(...args);

    // V3 report context: Place, Area and Site are separate record levels.
    // Reuse the existing explorer/browser selection events; no second selector.
    const report = document.querySelector('.scout-report');
    let refreshReportSections = () => {};
    let restorePlaceScope = () => {};
    if (report) {
        const sections =
            Array.from(
                report.querySelectorAll(
                    '.scout-report-section[data-report-page]:not([data-report-warnings])'
                )
            );

        const scopedItems =
            Array.from(
                report.querySelectorAll(
                    '.scout-report-item'
                )
            );

        const initialItemHidden =
            new Map(
                scopedItems.map(
                    (item) => [
                        item,
                        item.hidden,
                    ]
                )
            );

        const scopesFor =
            (element) =>
                String(
                    element?.dataset
                        ?.reportScopes
                    || ''
                )
                    .split(/\s+/)
                    .map((value) => value.trim())
                    .filter(Boolean);

        const restoreItemVisibility = (scope) => {
            for (const item of scopedItems) {
                // The parent Place has its own applicability. A Site detail
                // response has already evaluated Site dependencies and must
                // not lose that result during a selection event.
                if (scope === 'place') {
                    item.classList.remove('is-applicability-hidden');
                }
                item.hidden = initialItemHidden.get(item) ?? false;
            }

            report
                .querySelectorAll(
                    '.scout-report-grid, .scout-report-subsection'
                )
                .forEach(
                    (element) => {
                        if (!element.closest('[data-report-warnings]')) element.hidden = false;
                    }
                );
        };

        const areaContext = report.querySelector('[data-area-report-context]');
        const areaContextName = report.querySelector('[data-area-report-name]');
        const areaContextStatus = report.querySelector('[data-area-report-status]');
        const placeCompleteness = report.querySelector('.scout-report-completeness');
        const compareLink = report.querySelector('.scout-report-history-link');

        // Reconcile ancestor visibility after the async response has set
        // each card's own applicability. Never reset its loaded state here.
        refreshReportSections = (scope) => {
            for (const section of sections) {
                const allowed = scope === 'area'
                    ? scopesFor(section).includes('area')
                    : section.dataset.reportPage === scope;
                if (!allowed) { section.hidden = true; continue; }
                const items = section.querySelectorAll('.scout-report-item');
                const visibleCard = container => !!container.querySelector('.scout-report-item:not([hidden])');
                section.querySelectorAll('.scout-report-subsection, .scout-report-grid')
                    .forEach(container => { container.hidden = !visibleCard(container); });
                section.hidden = items.length > 0 && !visibleCard(section);
            }
        };
        const showReportScope = (scope) => {
            report.dataset.activeReportScope = scope;
            const isArea = scope === 'area';
            if (areaContext) areaContext.hidden = !isArea;
            if (scope !== 'site') {
                const status = report.querySelector('[data-site-report-status]');
                if (status) status.hidden = true;
            }
            if (placeCompleteness) {
                const currentSiteCompletion = scope === 'site' && placeCompleteness.dataset.completionScope === 'site';
                placeCompleteness.hidden = scope !== 'place' && !currentSiteCompletion;
            }
            if (compareLink) compareLink.hidden = isArea;

            restoreItemVisibility(scope);
            // Quick Warnings has its own async renderer. A generic empty
            // report section must not reveal its heading or hide its grid.
            if (scope !== 'site') {
                const warnings = report.querySelector('[data-report-warnings]');
                if (warnings) warnings.hidden = true;
            }

            // Every target shows only its own canonical questions.
            // No inventory-review mode may expose Place cards in an Area.
            // The Area may share a report section with the Place or Site,
            // but it never inherits their UI cards just because of layout.
            for (const section of sections) {
                const sectionScopes = scopesFor(section);
                const page = String(section.dataset.reportPage || '');

                // Place and Site retain their approved page ordering.
                // Area selects any section that contains Area-owned fields.
                const allowedSection = scope === 'area'
                    ? sectionScopes.includes('area')
                    : page === scope;
                section.hidden = !allowedSection;
                if (!allowedSection) {
                    // Also hide each card explicitly. Some card display rules
                    // override the native hidden attribute in legacy layouts.
                    section.querySelectorAll('.scout-report-item')
                        .forEach((item) => { item.hidden = true; });
                    continue;
                }

                const items = Array.from(
                    section.querySelectorAll('.scout-report-item')
                );
                for (const item of items) {
                    const itemScopes = scopesFor(item);
                    // Non-question cards (e.g. official contact links)
                    // belong to the Place overview only.
                    const allowedItem = scope === 'area'
                        ? item.dataset.reportOwner === 'area'
                        : itemScopes.length
                            ? itemScopes.includes(scope)
                            : scope === 'place';
                    item.hidden = !allowedItem
                        || (scope === 'place' && Boolean(initialItemHidden.get(item)))
                        || item.classList.contains('is-applicability-hidden');
                }

                section.querySelectorAll(
                    '.scout-report-subsection, .scout-report-grid'
                ).forEach((container) => {
                    container.hidden = !container.querySelector(
                        '.scout-report-item:not([hidden])'
                    );
                });
                // A group without any fields for the selected target
                // must not render an empty section heading.
                if (items.length) {
                    section.hidden = !section.querySelector(
                        '.scout-report-item:not([hidden])'
                    );
                }
            }
        };

        restorePlaceScope = () => showReportScope('place');
        const initialParams = new URLSearchParams(window.location.search);
        const initialArea = initialParams.get('area') || '';
        const initialSite = initialParams.get('site') || '';

        showReportScope(
            /^[1-9]\d*$/.test(initialArea)
                ? 'area'
                : /^[1-9]\d*$/.test(initialSite)
                    ? 'site'
                    : 'place'
        );

        listen(window,
            'llama:explorer-selection',
            (event) => {
                const kind =
                    String(
                        event.detail?.kind
                        || 'place'
                    );

                const scope = kind === 'place' ? 'place'
                    : (kind === 'area' || kind === 'parking' ? 'area' : 'site');
                showReportScope(scope);
                if (scope === 'area') {
                    const id = String(event.detail?.id || '');
                    const row = Array.from(document.querySelectorAll('[data-stay-area-id]'))
                        .find((candidate) => candidate.dataset.stayAreaId === id);
                    if (areaContextName) {
                        areaContextName.textContent = row?.dataset.stayAreaName || 'Selected Resource';
                    }
                    if (areaContextStatus) {
                        areaContextStatus.textContent = 'Loading this Resource’s Scout Report...';
                    }
                }
            }
        );

        listen(window,
            'llama:explorer-browser-site-selected',
            () => {
                showReportScope('site');
            }
        );
    }

    const mount =
        document.querySelector(
            '[data-place-campsites-mount]'
        );

    if (!mount) {
        return;
    }

    const slug =
        String(
            mount.dataset.placeSlug
            || ''
        ).trim();

    // Keep the existing Compare Reports link in sync with Site selection.
    const historyLink = document.querySelector('.scout-report-history-link');
    const placeHistoryUrl = historyLink?.getAttribute('href') || '';
    const syncHistoryLink = (siteId = '') => {
        if (!historyLink || !placeHistoryUrl) return;
        const url = new URL(placeHistoryUrl, window.location.origin);
        if (/^\\d+$/.test(String(siteId)) && Number(siteId) > 0) {
            url.searchParams.set('site', String(siteId));
        } else {
            url.searchParams.delete('site');
        }
        historyLink.href = url.pathname + url.search;
    };

    // Other map/explorer controls can switch back to the Place without
    // calling the campsite browser's clearSelection method.
    listen(window, 'llama:explorer-selection', (event) => {
        const kind = String(event.detail?.kind || 'place');
        if (kind === 'place' || kind === 'area') {
            syncHistoryLink();
        } else {
            const siteId = event.detail?.id ?? event.detail?.siteId;
            if (siteId != null) syncHistoryLink(String(siteId));
        }
    });


    if (!slug) {
        return;
    }

    /*
     * Issue #41: everyone uses the same Site browser. This flag controls
     * whether selecting a Site may request Complete Access report data.
     * The catalog endpoint remains responsible for field-level disclosure.
     */
    const hasCompleteAccess =
        mount.dataset.completeAccess === '1';

    // Public season selection is a viewing preference, never proof of
    // availability or a bypass for Complete Access permissions.
    const seasonParams = new URLSearchParams(window.location.search);
    const seasonId = seasonParams.get('season') || '';
    const seasonDate = seasonParams.get('season_date') || '';
    const seasonQuery = /^(0|[1-9][0-9]*)$/.test(seasonId)
        ? `&season=${encodeURIComponent(seasonId)}` + (/^\d{4}-\d{2}-\d{2}$/.test(seasonDate) ? `&season_date=${encodeURIComponent(seasonDate)}` : '')
        : '';

    const escapeHtml = (value) => {
        const node =
            document.createElement(
                'div'
            );

        node.textContent =
            value ?? '';

        return node.innerHTML;
    };

    const addSiteCardPhoto = (button, value) => {
        const raw = String(value || '').trim();
        if (!raw || raw.startsWith('//')) return;
        let url;
        try {
            url = new URL(raw, window.location.origin);
            if (url.protocol !== 'https:'
                && !(url.protocol === 'http:' && url.origin === window.location.origin)) return;
        } catch (_) {
            return;
        }
        const image = document.createElement('img');
        image.className = 'place-campsite-row-photo';
        image.alt = '';
        image.loading = 'lazy';
        image.decoding = 'async';
        image.addEventListener('load', () => {
            button.classList.add('has-site-photo');
        }, { once: true });
        image.addEventListener('error', () => {
            image.remove();
            button.classList.remove('has-site-photo');
        }, { once: true });
        button.appendChild(image);
        image.src = url.href;
    };

    const cellSignal = (value) => {
        if (!hasCompleteAccess) return '';
        const rating = Number(value);
        const known = (typeof value === 'number' || (typeof value === 'string' && value.trim() !== ''))
            && Number.isFinite(rating) && rating >= 0 && rating <= 5;
        const label = !known ? 'Cell service not reported' : rating === 0 ? 'No cell service'
            : (rating <= 1 ? 'Limited or unreliable cell service: ' : 'Overall cell service: ') + rating.toFixed(1) + ' of 5';
        const bars = Array.from({length:5}, (_,i) => {
            const fill = known ? Math.max(0, Math.min(1, rating - i)) * 100 : 0;
            return '<span class="cell-bar" style="--cell-fill:' + fill.toFixed(2) + '%" aria-hidden="true"></span>';
        }).join('');
        return '<span class="place-campsite-cell-signal' + (known && rating <= 1 ? ' is-none' : '') + '" title="' + escapeHtml(label) + '" role="img" aria-label="' + escapeHtml(label) + '">' + bars + (!known ? '<span aria-hidden="true">?</span>' : '') + '</span>';
    };

    const clean = (value) =>
        String(
            value ?? ''
        )
            .replace(/\s+/g, ' ')
            .trim();

    const updateTargetContributionPrompts =
        (scope = 'place', pending = false) => {
            document
                .querySelectorAll(
                    '[data-report-target-section]'
                )
                .forEach(
                    (reportSection) => {
                        const prompt =
                            reportSection.querySelector(
                                '[data-target-report-prompt]'
                            );

                        if (!prompt) {
                            return;
                        }

                        reportSection
                            .querySelectorAll(
                                '.scout-report-contribution-prompt:not([data-target-report-prompt])'
                            )
                            .forEach(
                                (originalPrompt) => {
                                    originalPrompt.hidden =
                                        true;
                                }
                            );

                        // Only visible, authorized cards for this target
                        // contribute to a missing-detail prompt. Fixed Place
                        // counts must never follow a Site or Facility.
                        if (pending || (scope !== 'place' && !hasCompleteAccess)) {
                            prompt.hidden = true;
                            return;
                        }
                        const cards = [...reportSection.querySelectorAll('[data-campsite-report-field]')]
                            .filter(card => !card.hidden
                                && card.dataset.reportDerived !== '1'
                                && !card.classList.contains('is-applicability-hidden')
                                && !card.classList.contains('is-access-locked')
                                && (card.dataset.reportScopes || '').split(/\s+/).includes(scope)
                                && (scope !== 'area' || card.dataset.reportOwner === 'area'));
                        const fixedMissing = scope === 'place' ? Number(reportSection.dataset.reportFixedMissing || 0) : 0;
                        const fixedApplicable = scope === 'place' ? Number(reportSection.dataset.reportFixedApplicable || 0) : 0;
                        const applicableCount = fixedApplicable + cards.length;
                        const missingCount = fixedMissing + cards.filter(card => card.classList.contains('is-unanswered')).length;

                        if (missingCount < 1) {
                            prompt.hidden =
                                true;

                            return;
                        }

                        const empty =
                            applicableCount > 0
                            && missingCount
                                >= applicableCount;

                        prompt.classList.toggle(
                            'is-empty',
                            empty
                        );

                        prompt.classList.toggle(
                            'is-partial',
                            !empty
                        );

                        const heading =
                            prompt.querySelector(
                                'strong'
                            );

                        const copy =
                            prompt.querySelector(
                                'p'
                            );

                        const sectionLabel =
                            String(
                                reportSection.dataset
                                    .reportSectionLabel
                                || 'this section'
                            );

                        if (heading) {
                            heading.textContent =
                                empty
                                    ? 'Be the first to add this'
                                    : 'Know something we are missing?';
                        }

                        if (copy) {
                            copy.textContent =
                                empty
                                    ? `No one has reported ${sectionLabel.toLowerCase()} information here yet.`
                                    : `${missingCount} applicable detail${missingCount === 1 ? '' : 's'} in this section ${missingCount === 1 ? 'has' : 'have'} not been reported yet.`;
                        }

                        prompt.hidden =
                            false;
                    }
                );
        };

    const number = (value) => {
        const parsed =
            Number(value);

        return Number.isFinite(parsed)
            ? parsed
            : null;
    };

    const feet = (value) => {
        const parsed =
            number(value);

        if (
            parsed === null
            || parsed <= 0
        ) {
            return '';
        }

        const text =
            Number.isInteger(parsed)
                ? String(parsed)
                : parsed
                    .toFixed(1)
                    .replace(/\.0$/, '');

        return `${text} ft`;
    };

    const yesNo = (value) => {
        if (
            value === null
            || value === undefined
            || value === ''
        ) {
            return '';
        }

        const normalized =
            clean(value)
                .toLowerCase();

        if (
            value === true
            || value === 1
            || [
                '1',
                'yes',
                'y',
                'true',
                'available',
                'allowed'
            ].includes(normalized)
        ) {
            return 'Yes';
        }

        if (
            value === false
            || value === 0
            || [
                '0',
                'no',
                'n',
                'false',
                'none',
                'not available',
                'not allowed'
            ].includes(normalized)
        ) {
            return 'No';
        }

        return clean(value);
    };

    // Both icons use explicit Site hookup answers, never pricing defaults
    // or the presence of communal drinking water elsewhere in the Place.
    const siteUtilityIcons = site => {
        const icon = (kind, value, label, shape) => {
            const answer = yesNo(value);
            const state = answer === 'Yes' ? 'available' : answer === 'No' ? 'unavailable' : 'unknown';
            const description = label + ': ' + (state === 'unknown' ? 'Not reported' : state === 'available' ? 'Available' : 'Not available');
            return `<span class="place-campsite-utility is-${kind} is-${state}" role="img" aria-label="${description}" title="${description}">
                <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">${shape}${state === 'unavailable' ? '<path class="place-campsite-utility-strike" d="M3 3l18 18"/>' : ''}</svg>
            </span>`;
        };
        return '<span class="place-campsite-utilities">'
            + icon('electric',site.electric_hookup,'Electric hookup','<path d="M13 2 4 14h7l-1 8 10-12h-8l1-8Z"/>')
            + icon('water',site.water_hookup,'Water hookup','<path d="M3 10h12a5 5 0 0 1 5 5v2h-5v-2H3M3 8v9M9 10V5M5 5h8M18 20v2"/>')
            + '</span>';
    };

    const smartCase = (value) => {
        const text =
            clean(value);

        if (!text) {
            return '';
        }

        const letters =
            text.replace(
                /[^A-Za-z]/g,
                ''
            );

        if (
            letters
            && letters === letters.toUpperCase()
        ) {
            return text
                .toLowerCase()
                .replace(
                    /\b[a-z]/g,
                    (letter) =>
                        letter.toUpperCase()
                )
                .replace(/\bRv\b/g, 'RV')
                .replace(/\bAda\b/g, 'ADA')
                .replace(/\bUs\b/g, 'US');
        }

        return text;
    };

    const siteTypeLabel = (value) => {
        const labels = {
            rv_site: 'RV site',
            tent_site: 'Tent site',
            mixed_site: 'Tent / RV',
            equestrian_site: 'Equestrian',
            picnic_site: 'Picnic site',
            vehicle_site: 'Vehicle site',
            group_site: 'Group site',
            other: 'Other'
        };

        return labels[value]             || smartCase(
                clean(value)
                    .replaceAll('_', ' ')
            );
    };

    const parkingLabel = (value) => {
        const labels = {
            pull_through: 'Pull-through',
            back_in: 'Back-in',
            pull_in: 'Pull-in',
            parallel: 'Parallel',
            other: 'Other',
            unknown: 'Unknown'
        };

        return labels[value]
            || smartCase(
                clean(value)
                    .replaceAll('_', ' ')
            );
    };

    const hookupLabel = (value) => {
        const labels = {
            full: 'Full hookups',
            electric_water: 'Electric + water',
            electric_only: 'Electric only',
            water_only: 'Water only',
            none: 'No hookups',
            varies: 'Varies',
            unknown: 'Unknown'
        };

        return labels[value]
            || smartCase(
                clean(value)
                    .replaceAll('_', ' ')
            );
    };

    const siteFeatureValues = (
        site,
        key
    ) => {
        const features =
            Array.isArray(site.features)
                ? site.features
                : [];

        return features
            .filter(
                (feature) =>
                    clean(
                        feature.feature_key
                    ) === key
            )
            .map(
                (feature) =>
                    smartCase(
                        yesNo(
                            feature.feature_value
                        )
                    )
            )
            .filter(Boolean);
    };

    const siteFeature = (
        site,
        key
    ) =>
        siteFeatureValues(
            site,
            key
        )[0] || '';

    const accessibleLabel = (value) => {
        const status =
            clean(value)
                .toLowerCase();

        if (status === 'yes') {
            return 'Yes';
        }

        if (status === 'no') {
            return 'No';
        }

        if (status === 'unknown') {
            return 'Unknown';
        }

        return yesNo(value);
    };

    const closureStatus = (site) => {
        if (site?.is_closed !== true) {
            if (site?.place_verified_closed === true) {
                return 'Place closed (verified)';
            }
            return site?.seasonal_operating_status === 'closed'
                ? 'Normally closed this season'
                : '';
        }

        const status =
            String(
                site.operating_status
                || ''
            ).toLowerCase();

        return {
            temporary: 'Temporarily closed',
            seasonal: 'Seasonally closed',
            permanent: 'Permanently closed'
        }[status]
            || 'Closed';
    };

    const closureDetails = (site) => {
        const status =
            closureStatus(site);

        if (!status) {
            return '';
        }

        const reason =
            site?.is_closed === true
                ? clean(site.closure_reason || '').replaceAll('_', ' ')
                : '';

        const reopening =
            site?.is_closed === true
                ? clean(site.expected_reopening || '')
                : '';

        const verified =
            site?.is_closed === true
                ? clean(site.closure_verified_at || '')
                : '';

        return `
            <aside
                class="place-campsite-closure-notice"
                role="status"
            >
                <strong>
                    🚫 ${escapeHtml(status)}
                </strong>

                ${
                    reason
                    && reason !== 'unknown'
                        ? `<span>Reason: ${escapeHtml(smartCase(reason))}</span>`
                        : ''
                }

                ${
                    reopening
                        ? `<span>Expected reopening: ${escapeHtml(reopening)}</span>`
                        : ''
                }

                ${
                    verified
                        ? `<small>Verified: ${escapeHtml(verified)}</small>`
                        : ''
                }
            </aside>
        `;
    };

    // The selected Site name already appears in the horizontal selector.
    // Keep closure details, but do not repeat the Site number above photos.
    // Keep the detail mount for the independent photo/equipment renderer.
    // Only the redundant selected-site heading is removed.
    const occupancyPill = (site) => site.occupancy_status === 'possibly_occupied'
        ? '<span class="place-campsite-status-badge is-possibly-occupied" title="Anonymous active check-in; the Site may be occupied." aria-label="Checked in; Site may be occupied">Checked in</span>'
        : '';
    const renderReservationRequirements = site => {
        const rows = Array.isArray(site?.reservation_requirements) ? site.reservation_requirements : [];
        if (!rows.length) return '';
        const line = (label, values) => Array.isArray(values) && values.length
            ? '<small>' + label + ': ' + escapeHtml(values.join(', ')) + '</small>' : '';
        const source = value => {
            try {
                const url = new URL(value);
                return ['https:', 'http:'].includes(url.protocol)
                    ? '<a href="' + escapeHtml(url.href) + '" target="_blank" rel="noopener noreferrer">Official source</a>' : '';
            } catch (_) { return ''; }
        };
        const dateLabel = value => {
            const date = new Date(value + 'T12:00:00');
            return Number.isNaN(date.getTime()) ? '' : date.toLocaleDateString('en-US',{month:'short',day:'numeric',year:'numeric'});
        };
        const extra = rule => {
            const holidays = Array.isArray(rule.holidays) ? rule.holidays : [];
            const start = rule.effective_from ? dateLabel(rule.effective_from) : '';
            const end = rule.effective_through ? dateLabel(rule.effective_through) : '';
            const link = rule.source_url ? source(rule.source_url) : '';
            if (!holidays.length && !start && !end && !link) return '';
            return '<details><summary>' + (holidays.length ? 'Applicable holidays and details' : 'Rule details') + '</summary>'
                + (holidays.length ? '<p>' + escapeHtml(holidays.join(', ')) + '</p>' : '')
                + (start ? '<small>Starts ' + escapeHtml(start) + '</small>' : '')
                + (end ? '<small>Through ' + escapeHtml(end) + '</small>' : '') + link + '</details>';
        };
        return '<details class="scout-reservation-requirements"><summary><strong>Site reservation requirements</strong></summary>'
            + '<div class="scout-reservation-requirements-body">'
            + rows.map(rule => '<div class="scout-reservation-rule"><strong>' + escapeHtml(rule.name)
                + '</strong>' + (rule.scope === 'Site-specific' ? '<small>Applies to this site</small>' : '') + '<p>' + escapeHtml(rule.description) + '</p>'
                + line('Applies during', rule.seasons) + line('Applies instead of', rule.replaces)
                + extra(rule) + '</div>').join('')
            + '<p class="pricing-caption">Confirm requirements with the reservation provider.</p></div></details>';
    };
    const renderFeeDetails = site => {
        const fees=Array.isArray(site?.fee_details?.fees)?site.fee_details.fees:[];
        const discounts=Array.isArray(site?.fee_details?.discounts)?site.fee_details.discounts:[];
        if(!fees.length&&!discounts.length) return '';
        const source=value=>{
            try {const url=new URL(value);return ['https:','http:'].includes(url.protocol)?'<a href="'+escapeHtml(url.href)+'" target="_blank" rel="noopener noreferrer">Official source</a>':'';}
            catch (_) {return '';}
        };
        const group=(label,rows)=>rows.length?'<h4>'+label+'</h4>'+rows.map(row=>
            '<div class="scout-reservation-rule"><strong>'+escapeHtml(row.name)+'</strong><p>'+escapeHtml(row.amount_label)+'</p>'
            +'<small>'+escapeHtml(row.scope)+' · '+escapeHtml(row.status)+'</small>'
            +(Array.isArray(row.details)?row.details.map(detail=>'<small>'+escapeHtml(detail)+'</small>').join(''):'')
            +(row.condition?'<p>'+escapeHtml(row.condition)+'</p>':'')
            +(row.notes?'<p>'+escapeHtml(row.notes)+'</p>':'')
            +(row.source_url?source(row.source_url):'')
            +(row.verified_on?'<small>Verified '+escapeHtml(row.verified_on)+'</small>':'')+'</div>').join(''):'';
        return '<details class="scout-reservation-requirements"><summary><strong>Site additional fees and discounts</strong></summary><div class="scout-reservation-requirements-body">'
            +group('Additional fees',fees)+group('Potential discounts',discounts)
            +'<p class="pricing-caption">For the selected season or normal report. Unreported charges are not free. Discounts require eligibility; confirm with the provider.</p></div></details>';
    };

    // The authorized report supplies the capability; no guess from catalog
    // labels, today's closure, selected report season or check-in state.
    const renderStayEstimate = site => {
        if (site?.stay_estimate_available !== true) return '';
        return '<details class="scout-reservation-requirements site-stay-estimate"><summary><strong>Estimate stay cost</strong></summary>'
            + '<div class="scout-reservation-requirements-body"><p class="pricing-caption">Based on published rates for your dates. Not a booking or live availability check.</p>'
            + '<form data-stay-estimate-form><div class="site-stay-estimate-fields">'
            + '<label>Arrival<input name="arrival" type="date" required></label>'
            + '<label>Departure<input name="departure" type="date" required></label>'
            + '<label>People<input name="people" type="number" min="1" max="100000" step="1" value="1" required></label>'
            + '<label>Vehicles<input name="vehicles" type="number" min="1" max="1000" step="1" value="1" required></label>'
            + '<label class="site-stay-estimate-unit">Rate type<select name="unit">'
            + '<option value="night">Nightly rate</option><option value="week">Weekly package (if published)</option>'
            + '<option value="month">Monthly package (if published)</option><option value="stay">Whole-stay package (if published)</option></select></label>'
            + '</div><button type="submit" class="button" data-stay-estimate-submit>Calculate estimate</button></form>'
            + '<div data-stay-estimate-result aria-live="polite" aria-atomic="true"></div></div></details>';
    };

    const estimateMoney = amount => typeof amount === 'number' && Number.isFinite(amount)
        ? new Intl.NumberFormat('en-US', {style:'currency', currency:'USD'}).format(amount) : 'Amount not reported';

    const renderStayEstimateResult = estimate => {
        const rows = key => Array.isArray(estimate[key]) ? estimate[key] : [];
        const moneyRows = (label, entries) => entries.length
            ? '<h4>' + label + '</h4><ul class="site-stay-estimate-lines">' + entries.map(row =>
                '<li><span>' + escapeHtml(row.name) + '</span><strong>' + escapeHtml(estimateMoney(row.amount)) + '</strong></li>').join('') + '</ul>' : '';
        const textRows = (label, entries) => entries.length
            ? '<h4>' + label + '</h4><ul class="site-stay-estimate-notes">' + entries.map(row =>
                '<li>' + escapeHtml(row) + '</li>').join('') + '</ul>' : '';
        const lines = rows('lines');
        const deposits = rows('deposits').map(row => ({
            ...row, name: String(row.name ?? '') + (row.refundability === 'refundable' ? ' (refundable)' : ' (refundability unconfirmed)'),
        }));
        return '<div class="site-stay-estimate-output">'
            + '<p><strong>' + escapeHtml(estimate.nights) + ' night(s)</strong></p>'
            + (lines.length
                ? '<div class="site-stay-estimate-subtotal"><span>Known subtotal (not a final total)</span><strong>' + escapeHtml(estimateMoney(estimate.known_subtotal)) + '</strong></div>'
                : '<p><strong>No calculable charges reported.</strong> This does not mean the stay is free.</p>')
            + (estimate.lodging_complete === true ? '' : '<p>Camping cost is not fully known.</p>')
            + textRows('Reported restrictions', rows('restrictions'))
            + moneyRows('Documented charges', lines)
            + moneyRows('Deposits (not included in subtotal)', deposits)
            + textRows('Charges to confirm', rows('unresolved').map(row => String(row.name ?? '') + ': ' + String(row.reason ?? '')))
            + textRows('Potential discounts (not applied)', rows('potential_discounts').map(row => {
                const amount = row.basis === 'percent' && typeof row.amount === 'number'
                    ? String(row.amount) + '%' : estimateMoney(row.amount) + (row.basis === 'night' ? ' per night' : row.basis === 'stay' ? ' per stay' : '');
                return String(row.name ?? '') + ': ' + amount + (row.condition ? '. ' + row.condition : '')
                    + (row.covers_stay === false ? '. Reported on ' + String(row.reported_nights) + ' of ' + String(estimate.nights) + ' nights; confirm which dates qualify.' : '');
            }))
            + textRows('Important notes', rows('warnings')) + '</div>';
    };

    // One explicit request at a time; changing inputs or Site invalidates
    // the old result even if fetch completes after its abort.
    const bindStayEstimate = (container, placeSlug, siteId) => {
        const form = container?.querySelector('[data-stay-estimate-form]');
        if (!form) return () => {};
        const result = container.querySelector('[data-stay-estimate-result]');
        const button = form.querySelector('[data-stay-estimate-submit]');
        let controller = null;
        let version = 0;
        const cancel = () => {
            ++version;
            controller?.abort();
            controller = null;
            button.disabled = false;
            result.replaceChildren();
            result.removeAttribute('aria-busy');
        };
        form.addEventListener('input', cancel);
        form.addEventListener('change', cancel);
        form.addEventListener('submit', async event => {
            event.preventDefault();
            cancel();
            if (!form.reportValidity()) return;
            const fields = new FormData(form);
            const arrival = String(fields.get('arrival') ?? '');
            const departure = String(fields.get('departure') ?? '');
            const nights = (Date.parse(departure) - Date.parse(arrival)) / 86400000;
            if (!Number.isInteger(nights) || nights < 1 || nights > 366) {
                result.textContent = 'Select a stay of 1 to 366 nights.';
                return;
            }
            const token = version;
            controller = new AbortController();
            button.disabled = true;
            result.setAttribute('aria-busy', 'true');
            result.textContent = 'Calculating estimate…';
            const query = new URLSearchParams({
                slug: placeSlug, site: String(siteId), mode: 'estimate', arrival, departure,
                people: String(fields.get('people')), vehicles: String(fields.get('vehicles')), unit: String(fields.get('unit')),
            });
            const current = () => version === token && form.isConnected;
            try {
                const response = await fetch('/api/place-campsite-detail.php?' + query.toString(),
                    {cache:'no-store', credentials:'same-origin', signal:controller.signal});
                const payload = await response.json();
                if (!current()) return;
                if (!response.ok || !payload.ok || !payload.estimate) {
                    result.textContent = typeof payload.error === 'string' ? payload.error : 'Unable to calculate this stay. Try again.';
                    return;
                }
                result.innerHTML = renderStayEstimateResult(payload.estimate);
            } catch (error) {
                if (current()) result.textContent = 'Unable to calculate this stay. Try again.';
            } finally {
                if (current()) {
                    controller = null;
                    button.disabled = false;
                    result.removeAttribute('aria-busy');
                }
            }
        });
        return cancel;
    };

    const renderSiteDetail = (site, resolved = null, canViewRequirements = false) => `
        <article
            class="place-campsite-detail"
            data-campsite-detail-id="${escapeHtml(site.feature_id)}"
        >
            ${closureDetails(site)}
            ${!site.is_closed && !site.place_verified_closed && site.seasonal_operating_status !== 'closed' ? occupancyPill(site) : ''}
            <div data-site-reservation-requirements>${canViewRequirements ? renderReservationRequirements(resolved) : ''}</div>
            <div data-site-fee-details>${canViewRequirements ? renderFeeDetails(resolved) : ''}</div>
            <div data-site-stay-estimate>${canViewRequirements ? renderStayEstimate(resolved) : ''}</div>
            ${!site.is_closed && !site.place_verified_closed && site.seasonal_operating_status === 'open'
                ? '<aside class="place-campsite-seasonal-open" role="status">Normally open during this season. Check current conditions before traveling.</aside>'
                : ''}
        </article>
    `;

    const siteMatchesFilter = (
        site,
        filter
    ) => {
        if (filter === 'all') {
            return true;
        }

        if (filter === 'accessible') {
            return clean(
                site.accessible_status
            ) === 'yes';
        }

        if (filter === 'electric' || filter === 'nonelectric') {
            // The server supplies the effective electrical answer. A known
            // No must take precedence over a stale raw hookup summary.
            const explicit = yesNo(site.electric_hookup);
            const summary = clean(site.hookup_status);
            const power = explicit === 'Yes' ? true : explicit === 'No' ? false
                : ['full','electric_water','electric_only'].includes(summary) ? true
                : ['none','water_only'].includes(summary) ? false : null;
            return filter === 'electric' ? power === true : power === false;
        }

        if (filter === 'tent') {
            return [
                'tent_site',
                'mixed_site'
            ].includes(
                clean(site.site_type)
            );
        }

        if (filter === 'rv') {
            return [
                'rv_site',
                'mixed_site',
                'vehicle_site'
            ].includes(
                clean(site.site_type)
            );
        }

        return true;
    };

    const siteReportValues = (
        site
    ) => {
        const values = {};

        const mergeReportValues = (
            source
        ) => {
            if (
                !source
                || typeof source !== 'object'
                || Array.isArray(source)
            ) {
                return;
            }

            Object.entries(
                source
            ).forEach(
                ([
                    key,
                    value
                ]) => {
                    const text =
                        clean(value);

                    if (text !== '') {
                        values[key] =
                            text;
                    }
                }
            );
        };

        mergeReportValues(
            site.report_inherited_values
        );

        const set = (
            key,
            value
        ) => {
            const text =
                clean(value);

            if (text !== '') {
                values[key] =
                    text;
            }
        };

        set(
            'site_accessible',
            accessibleLabel(
                site.accessible_status
            )
        );

        if (
            number(site.max_vehicles)
            !== null
        ) {
            set(
                'vehicle_capacity',
                site.max_vehicles
            );
        }

        set(
            'parking_surface',
            smartCase(
                site.driveway_surface
            )
        );

        if (
            number(site.max_people)
            !== null
        ) {
            set(
                'max_people',
                site.max_people
            );
        }

        set(
            'overhead_clearance_feet',
            feet(
                site.overhead_clearance_ft
            )
        );

        set(
            'parking_length_feet',
            feet(
                site.driveway_length_ft
            )
        );

        set(
            'parking_grade',
            smartCase(
                site.driveway_grade
            )
        );

        set(
            'site_length_feet',
            feet(
                site.site_length_ft
            )
        );

        set(
            'site_width_feet',
            feet(
                site.site_width_ft
            )
        );

        set(
            'tent_pad',
            yesNo(
                site.tent_pad
            )
        );

        set(
            'tent_pad_length_feet',
            feet(
                site.tent_pad_length_ft
            )
        );

        set(
            'tent_pad_width_feet',
            feet(
                site.tent_pad_width_ft
            )
        );

        set(
            'double_driveway',
            yesNo(
                siteFeature(
                    site,
                    'double_driveway'
                )
            )
        );

        const hikeIn =
            siteFeature(
                site,
                'hike_in_distance'
            );

        if (hikeIn !== '') {
            set(
                'hike_in_distance_feet',
                /\bft\b/i.test(hikeIn)
                    ? hikeIn
                    : `${hikeIn} ft`
            );
        }

        set(
            'site_rating',
            siteFeature(
                site,
                'site_rating'
            )
        );

        set(
            'condition_rating',
            siteFeature(
                site,
                'condition_rating'
            )
        );

        set(
            'location_rating',
            siteFeature(
                site,
                'location_rating'
            )
        );

        set(
            'capacity_size_rating',
            siteFeature(
                site,
                'capacity_size_rating'
            )
        );

        const hookupStatus =
            clean(
                site.hookup_status
            );

        if (
            hookupStatus !== ''
            && hookupStatus
                !== 'unknown'
        ) {
            set(
                'site_hookups_available',
                hookupStatus
                    === 'none'
                    ? 'No'
                    : 'Yes'
            );
        }

        set(
            'hookup_electric',
            yesNo(
                site.electric_hookup
            )
        );

        set(
            'hookup_electric_service',
            smartCase(
                site.electric_service
            )
        );

        set(
            'hookup_water',
            yesNo(
                site.water_hookup
            )
        );

        set(
            'hookup_sewer',
            yesNo(
                site.sewer_hookup
            )
        );

        const siteType =
            clean(
                site.site_type
            );

        if (
            siteType === 'tent_site'
            || siteType === 'mixed_site'
            || yesNo(
                site.tent_pad
            ) === 'Yes'
        ) {
            set(
                'tent_camping_suitable',
                'Yes'
            );
        }

        if (
            [
                'rv_site',
                'mixed_site',
                'vehicle_site'
            ].includes(
                siteType
            )
        ) {
            set(
                'rv_suitable',
                'Yes'
            );
        }

        const parkingStyle =
            clean(
                site.parking_style
            );

        if (
            parkingStyle !== ''
            && parkingStyle
                !== 'unknown'
        ) {
            set(
                'pull_through',
                parkingStyle
                    === 'pull_through'
                    ? 'Yes'
                    : 'No'
            );

            set(
                'back_in',
                parkingStyle
                    === 'back_in'
                    ? 'Yes'
                    : 'No'
            );
        }

        mergeReportValues(
            site.report_override_values
        );

        // The canonical model lists unanswered keys as well as answers.
        // Clear any legacy-column fallback for those questions before
        // overlaying the final published values. A stale legacy column
        // must never turn a canonical "Not provided" into a false answer.
        if (site.report_answer_states && typeof site.report_answer_states === 'object') {
            Object.entries(site.report_answer_states).forEach(([key, state]) => {
                if (state === 'unanswered') {
                    delete values[key];
                }
            });
        }

        mergeReportValues(
            site.report_effective_values
        );

        // Presentation-only casing for RIDB's often-uppercase use labels.
        // Keep the raw imported answer and provenance unchanged.
        if (values.site_type_of_use) {
            values.site_type_of_use = smartCase(values.site_type_of_use);
        }

        // The selected Site identifier is the first Scout Report answer.
        // Use the catalog's displayed name, not an optional report field.
        if (!values.site_number) set('site_number', smartCase(site.display_name));

        return values;
    };

    const activityMount = document.querySelector('[data-community-activity-mount]');
    const originalPlaceActivity = activityMount?.innerHTML ?? '';
    const updateCommunityActivity = (site) => {
        if (!activityMount) return;
        if (!site) {
            activityMount.innerHTML = originalPlaceActivity;
            activityMount.hidden = false;
            return;
        }
        // Server-rendered, escaped HTML from the authorized Site endpoint only.
        // Loading, locked and Resource views never retain the previous target.
        activityMount.replaceChildren();
        activityMount.hidden = site.report_target_scope === 'area' || !hasCompleteAccess;
        if (activityMount.hidden) return;
        if (site.report_pending) {
            const status = document.createElement('p');
            status.textContent = 'Loading Community Activity…';
            activityMount.append(status);
        } else if (typeof site.community_activity_html === 'string') {
            activityMount.innerHTML = site.community_activity_html;
        } else {
            activityMount.hidden = true;
        }
    };
    const updateScoutReport = (
        site
    ) => {
        if (scope?.signal.aborted) return;
        updateCommunityActivity(site);
        // Areas have no campsite baseline. Their displayed answers must
        // come exclusively from the verified canonical Area target model.
        const values = site.report_target_scope === 'area'
            ? (site.report_effective_values || {})
            : siteReportValues(site);

        const publicReportKeys =
            new Set(
                Array.isArray(
                    site.public_report_keys
                )
                    ? site.public_report_keys
                        .map(clean)
                        .filter(Boolean)
                    : []
            );

        // Only the authorized Site detail endpoint can evaluate member-only
        // child dependencies. Catalog previews must not revive those cards.
        const targetScope = site.report_target_scope === 'area' ? 'area' : 'site';
        const hasSiteApplicability = Array.isArray(site.report_inapplicable_keys);
        const inapplicable = new Set(hasSiteApplicability
            ? site.report_inapplicable_keys.map(clean)
            : []);


        document
            .querySelectorAll(
                '[data-campsite-report-field]'
            )
            .forEach(
                (card) => {
                    const key =
                        clean(
                            card.dataset
                                .campsiteReportField
                        );

                    // A loaded Site must not reveal Area-only cards (or
                    // vice versa), even though both share the renderer.
                    const cardScopes = String(card.dataset.reportScopes || '')
                        .split(/\s+/).filter(Boolean);
                    if ((cardScopes.length && !cardScopes.includes(targetScope))
                        || (targetScope === 'area' && card.dataset.reportOwner !== 'area')) {
                        card.hidden = true;
                        return;
                    }

                    const conditional = card.dataset.campsiteReportConditional === '1';
                    const compoundKey = card.dataset.reportCompoundQuestion;
                    const compound = compoundKey ? site.report_compound_cards?.[compoundKey] : null;
                    // Only the server's whitelisted official dimension summaries
                    // may be displayed before a full authorized report exists.
                    const publicCompound = !hasCompleteAccess && !hasSiteApplicability
                        && compound && (compound.keys || []).some(componentKey => publicReportKeys.has(componentKey));
                    if (site.report_pending === true || inapplicable.has(key)
                        || (conditional && !hasSiteApplicability && !publicCompound)
                        || (compoundKey && (!compound || (!hasSiteApplicability && !publicCompound)))) {
                        card.hidden = true;
                        card.classList.add('is-applicability-hidden');
                        return;
                    }
                    card.classList.remove('is-applicability-hidden');
                    // These child cards are initially hidden on the Place
                    // page. After loading their own Site/Area answer, they
                    // become visible only if the selected scope allows them.
                    card.hidden = false;

                    const isStructurallyLocked =
                        card.dataset
                            .reportAccessLocked
                        === '1';

                    const hasPublicOverride =
                        !hasCompleteAccess
                        && (compound ? publicCompound : publicReportKeys.has(key));

                    const value = compound ? compound.value :
                        Object.prototype.hasOwnProperty.call(
                            values,
                            key
                        )
                            ? values[key]
                            : '';

                    // Reconciliation mode keeps unreported Site questions
                    // visible rather than removing them from the report.
                    const isUnanswered = compound ? compound.state === 'unanswered' : value === '';
                    const displayValue = compound ? compound.value : (isUnanswered
                        ? 'Not provided'
                        : value);

                    const ratingStrong =
                        card.querySelector(
                            '.scout-rating-content strong'
                        );

                    const valueStrong =
                        card.querySelector(
                            '.scout-report-value-content strong'
                        );

                    const strong =
                        ratingStrong
                        || valueStrong;

                    if (!strong) {
                        return;
                    }

                    if (
                        isStructurallyLocked
                        && !card._llamaLockedValueMarkup
                    ) {
                        card._llamaLockedValueMarkup =
                            strong.innerHTML;
                    }

                    if (
                        isStructurallyLocked
                        && !hasPublicOverride
                    ) {
                        strong.innerHTML =
                            card._llamaLockedValueMarkup
                            || 'Full Member';

                        card.classList.add(
                            'is-access-locked'
                        );

                        card.classList.remove(
                            'is-unanswered',
                            'is-explicit-unknown'
                        );

                        const existingSource =
                            card.querySelector(
                                '.scout-report-answer-source'
                            );

                        if (existingSource) {
                            existingSource.textContent =
                                '';

                            existingSource.hidden =
                                true;
                        }

                        return;
                    }

                    if (
                        isStructurallyLocked
                        && hasPublicOverride
                    ) {
                        card.classList.remove(
                            'is-access-locked'
                        );
                    }

                    const isUnknown = compound ? compound.state === 'unknown' :
                        clean(value)
                            .toLowerCase()
                        === 'unknown';

                    const fieldType =
                        clean(
                            card.dataset
                                .campsiteReportType
                        );

                    if (
                        fieldType === 'url'
                        && /^https?:\/\//i.test(
                            value
                        )
                    ) {
                        let link =
                            strong.querySelector(
                                'a'
                            );

                        if (!link) {
                            link =
                                document.createElement(
                                    'a'
                                );

                            link.target =
                                '_blank';

                            link.rel =
                                'noopener noreferrer';

                            strong.replaceChildren(
                                link
                            );
                        }

                        link.href =
                            value;

                        link.textContent =
                            value;
                    } else {
                        strong.textContent =
                            displayValue;
                    }

                    // Refresh attribution with each selected Site. Never
                    // leave the previous Site's contributor on a new card.
                    let sourceLine = card.querySelector(
                        '.scout-report-answer-source'
                    );
                    const source =
                        site.report_answer_sources?.[key]
                        || site.public_report_sources?.[key];
                    if (compound) {
                        // Only sources used by the selected target's summary.
                        const labels = [...new Set((compound.keys || []).map(componentKey => {
                            const item = site.report_answer_sources?.[componentKey]
                                || (publicCompound ? site.public_report_sources?.[componentKey] : null);
                            return item ? [clean(item.dateLabel),clean(item.label)].filter(Boolean).join(' · ') : '';
                        }).filter(Boolean))];
                        card.querySelectorAll('.scout-report-answer-source').forEach(line => line.remove());
                        if (labels.length) {
                            sourceLine = document.createElement('small');
                            sourceLine.className = 'scout-report-answer-source';
                            sourceLine.textContent = labels.join(' · ');
                            card.querySelector('.scout-report-value-content')?.append(sourceLine);
                        }
                    } else if (source && !isUnanswered) {
                        if (!sourceLine) {
                            sourceLine = document.createElement('small');
                            sourceLine.className = 'scout-report-answer-source';
                            const valueContent = card.querySelector(
                                '.scout-report-value-content, .scout-rating-content'
                            );
                            valueContent?.append(sourceLine);
                        }
                        const dateLabel = clean(source.dateLabel);
                        const sourceLabel = clean(source.label);
                        if (sourceLine) {
                            sourceLine.textContent = [
                                dateLabel,
                                sourceLabel
                            ].filter(Boolean).join(' · ');
                            sourceLine.hidden = !sourceLine.textContent;
                        }
                    } else if (sourceLine) {
                        sourceLine.textContent = '';
                        sourceLine.hidden = true;
                    }

                    card.hidden =
                        false;

                    card.classList.toggle(
                        'is-unanswered',
                        isUnanswered
                    );

                    card.classList.toggle(
                        'is-explicit-unknown',
                        isUnknown
                    );

                    if (ratingStrong) {
                        const ratingMatch =
                            String(value)
                                .match(
                                    /^([0-5](?:\.\d+)?)(?:\/5)?$/
                                );

                        const rating =
                            ratingMatch
                                ? Number(
                                    ratingMatch[1]
                                )
                                : 0;

                        card
                            .querySelectorAll(
                                '.scout-rating-dot'
                            )
                            .forEach(
                                (
                                    dot,
                                    index
                                ) => {
                                    const fill = Math.min(1, Math.max(0, rating - index));
                                    dot.classList.toggle('is-filled', fill === 1);
                                    if (fill > 0 && fill < 1) dot.style.setProperty('--scout-rating-fill', (fill * 100) + '%');
                                    else dot.style.removeProperty('--scout-rating-fill');
                                }
                            );

                        const dots =
                            card.querySelector(
                                '.scout-rating-dots'
                            );

                        if (dots) {
                            dots.setAttribute(
                                'aria-label',
                                ratingMatch
                                    ? `${rating} out of 5`
                                    : displayValue
                            );
                        }
                    }
                }
            );


        refreshReportSections(targetScope);
        updateTargetContributionPrompts(targetScope, site.report_pending === true);

        if (targetScope === 'area' && site.report_pending !== true) {
            const areaStatus = document.querySelector('[data-area-report-status]');
            if (areaStatus) {
                const applicable = Array.from(
                    document.querySelectorAll('.scout-report-item[data-report-owner="area"]')
                ).filter((card) => !card.hidden);
                const addressed = applicable.filter((card) => !card.classList.contains('is-unanswered'));
                areaStatus.textContent = `${addressed.length} of ${applicable.length} Resource questions addressed.`;
            }
        }

        const completion = document.querySelector('.scout-report-completeness');
        const completionText = completion?.querySelector('span');
        if (completion && targetScope === 'site' && completionText) {
            const summary = site.report_completion;
            completion.hidden = !(hasCompleteAccess && summary && site.report_pending !== true);
            completion.dataset.completionScope = completion.hidden ? '' : 'site';
            if (!completion.hidden) {
                completionText.textContent = `Site question completeness ${summary.percent}% · ${summary.answered} / ${summary.total}`;
            }
        }

        const siteStatus = document.querySelector('[data-site-report-status]');
        if (siteStatus) {
            siteStatus.hidden = targetScope !== 'site' || site.report_pending !== true;
            if (!siteStatus.hidden) siteStatus.textContent = 'Loading this Site’s Scout Report…';
        }
        const warningState = {
            warnings:
                site.report_pending === true ? {} : (site.report_warnings || {}),
            target:
                targetScope === 'area' ? 'Resource' : 'Site',
        };

        window.LlamaScoutReportWarningsState =
            warningState;

        window.dispatchEvent(
            new CustomEvent(
                'llama:report-warnings-change',
                {
                    detail:
                        warningState,
                }
            )
        );

        // Site media may have loaded before these canonical answers.
        // Notify the existing media renderer, which can then show RIDB
        // permitted equipment inside the unanswered Site question only.
        window.dispatchEvent(new CustomEvent('llama:site-report-updated', {
            detail: {
                scope: targetScope,
                siteId: String(site.feature_id ?? site.id ?? ''),
            },
        }));
    };

    /*
     * Area uses the same canonical Scout Report cards as Place and Site.
     * The Area endpoint verifies Place ownership and Complete Access before
     * returning the selected Area's approved published answers.
     */
    const originalPlaceCards = new Map(
        Array.from(document.querySelectorAll('.scout-report-item')).map((card) => {
            const valueContent = card.querySelector(
                '.scout-report-value-content, .scout-rating-content'
            );
            return [card, {
                className: card.className,
                hidden: card.hidden,
                content: valueContent,
                markup: valueContent?.innerHTML ?? '',
                compoundMarkup: card.dataset.reportCompoundQuestion ? card.innerHTML : null,
            }];
        })
    );
    const initialCompletionText = document.querySelector('.scout-report-completeness span')?.textContent;
    const restorePlaceAnswers = () => {
        const completion = document.querySelector('.scout-report-completeness span');
        if (completion && initialCompletionText !== undefined) {
            completion.textContent = initialCompletionText;
            delete completion.parentElement.dataset.completionScope;
        }
        for (const [card, saved] of originalPlaceCards) {
            card.className = saved.className;
            card.hidden = saved.hidden;
            if (saved.compoundMarkup !== null) card.innerHTML = saved.compoundMarkup;
            else if (saved.content) saved.content.innerHTML = saved.markup;
        }
        restorePlaceScope();
        updateCommunityActivity(null);
        updateTargetContributionPrompts();
    };
    let areaReportRequest = 0;
    listen(window, 'llama:explorer-selection', (event) => {
        const token = ++areaReportRequest;
        const kind = String(event.detail?.kind || 'place');
        if (kind === 'place') {
            window.LlamaScoutCampsiteBrowser?.clearSelection();
            restorePlaceAnswers();
            return;
        }
        if (kind !== 'area' && kind !== 'parking') return;
        // Invalidate any in-flight Site report when changing to a Facility.
        window.LlamaScoutCampsiteBrowser?.clearSelection();

        const areaId = Number(
            event.detail?.id ?? event.detail?.featureId ?? event.detail?.areaId
        );
        // Never carry the Place's (or a previous Area's) answers onto the
        // newly selected Area while its report is loading.
        updateScoutReport({
            report_target_scope: 'area',
            report_pending: true,
            report_effective_values: {},
            report_answer_states: {},
            report_answer_sources: {},
            report_inapplicable_keys: [],
        });
        if (!Number.isSafeInteger(areaId) || areaId < 1 || !hasCompleteAccess) {
            const status = document.querySelector('[data-area-report-status]');
            if (status) status.textContent = 'Resource Scout Report answers require Complete Access.';
            return;
        }

        requestFetch(
            `/api/place-area-report.php?slug=${encodeURIComponent(slug)}&area=${encodeURIComponent(areaId)}${seasonQuery}`,
            { cache: 'no-store', credentials: 'same-origin' }
        )
            .then((response) => {
                if (!response.ok) throw new Error('Area report unavailable');
                return response.json();
            })
            .then((payload) => {
                if (scope?.signal.aborted || token !== areaReportRequest) return;
                if (!payload.ok || !payload.area) {
                    throw new Error('Invalid Area report');
                }
                updateScoutReport(payload.area);
            })
            .catch((error) => {
                if (!scope?.signal.aborted && token === areaReportRequest) {
                    console.error('Llama Scout Area report error:', error);
                    const status = document.querySelector('[data-area-report-status]');
                    if (status) status.textContent = 'The Resource report could not be loaded. Place answers are not shown instead.';
                }
            });
    });

    // Issue #41: the old public-only Site renderer was removed. The shared
    // browser below receives either the narrow public catalog or the Complete
    // Access catalog from the server and renders the same structure for both.

    function recreationNight(site, item, day, fresh) {
        const prices = new Set(item.rates.filter(([from,to]) => from <= day && day <= to).map(r => r[2]));
        const cents = [...prices][0];
        const price = prices.size === 1
            ? (cents / 100).toLocaleString('en-US', {style:'currency',currency:'USD',minimumFractionDigits:0}) + '/' + item.unit
            : 'N/A';
        let status = fresh ? (item.calendar[day] || 'N/A') : 'N/A';
        if (item.unavailable && status !== 'Closed') status = 'Unavailable';
        if (day === item.today) {
            if (site.is_closed || site.place_verified_closed) status = 'Closed';
            else if (site.occupancy_status === 'possibly_occupied') status = 'Checked in';
        }
        return {price, status};
    }

    const renderBrowser = (
        payload
    ) => {
        const sites =
            Array.isArray(
                payload.sites
            )
                ? payload.sites
                : [];

        const siteDetails = new Map();
        let selectionRequest = 0;
        let stopEstimate = () => {};

        const browser =
            payload.browser
            || {};

        if (
            !browser.show_site_layer
            || sites.length === 0
        ) {
            mount.remove();
            window.LlamaScoutSiteCatalogCount = 0;
            window.dispatchEvent(new CustomEvent('llama:explorer-browser-ready', {
                detail: { selectedSite: '', count: 0 },
            }));
            return;
        }

        window.LlamaScoutSiteCatalogCount = sites.length;
        const initialSelection = new URLSearchParams(window.location.search);
        let selectedId = (initialSelection.has('resource') || /^[1-9]\d*$/.test(initialSelection.get('area') || ''))
            ? ''
            : String(initialSelection.get('site') || '');

        // A Place starts on its own overview. Only explicit Site links
        // restore a selected Site when the browser first loads.
        if (!sites.some((site) => String(site.feature_id) === selectedId)) {
            selectedId = '';
        }

        mount.innerHTML = `
            <section
                class="place-section place-campsites"
                aria-labelledby="place-campsites-heading"
                data-place-campsites
            >
                <div class="place-campsites-heading">
                    <div>
                        <p class="eyebrow">
                            Sites
                        </p>

                        <h2 id="place-campsites-heading">
                            Choose a Site
                        </h2>

                        <p>
                            Choose a Site to view its details in the Scout Report below.
                        </p>
                    </div>

                    <strong class="place-campsites-count">
                        ${sites.length.toLocaleString()}
                        ${sites.length === 1 ? 'Site' : 'Sites'}
                    </strong>
                </div>

                <div class="place-campsites-tools">
                    <label class="place-campsites-search">
                        <span>
                            Find a Site
                        </span>

                        <input
                            type="search"
                            placeholder="Site number or name"
                            autocomplete="off"
                            data-campsite-search
                        >
                    </label>

                    <div
                        class="place-campsites-filters"
                        role="group"
                        aria-label="Filter Sites"
                    >
                        <button
                            type="button"
                            class="is-active"
                            data-campsite-filter="all"
                        >
                            All
                        </button>

                        <button
                            type="button"
                            data-campsite-filter="electric"
                        >
                            Electric
                        </button>

                        <button
                            type="button"
                            data-campsite-filter="nonelectric"
                        >
                            Nonelectric
                        </button>

                        <button
                            type="button"
                            data-campsite-filter="tent"
                        >
                            Tent
                        </button>

                        <button
                            type="button"
                            data-campsite-filter="rv"
                        >
                            RV
                        </button>

                        <button
                            type="button"
                            data-campsite-filter="accessible"
                        >
                            Accessible
                        </button>
                    </div>
                </div>

                <div
                    class="place-campsites-list"
                    data-campsite-list
                    aria-label="Sites"
                ></div>

                <div
                    data-campsite-selected-detail
                ></div>
            </section>
        `;

        const list =
            mount.querySelector(
                '[data-campsite-list]'
            );

        const search =
            mount.querySelector(
                '[data-campsite-search]'
            );

        const filters =
            Array.from(
                mount.querySelectorAll(
                    '[data-campsite-filter]'
                )
            );

        let activeFilter =
            'all';

        const selectSite = (
            featureId,
            updateUrl = true
        ) => {
            const site =
                sites.find(
                    (candidate) =>
                        String(
                            candidate
                                .feature_id
                        ) === String(
                            featureId
                        )
                );

            if (!site) {
                return;
            }

            selectedId =
                String(
                    site.feature_id
                );

            stopEstimate();
            const request = ++selectionRequest;
            const resolved = siteDetails.get(selectedId);

            // The catalog deliberately contains no full Scout Report.
            // Never overwrite it with incomplete catalog answers.
            if (!hasCompleteAccess) {
                /*
                 * The public catalog already contains the approved Site facts.
                 * Feed those into public canonical cards only; locked cards are
                 * protected by updateScoutReport() and remain untouched.
                 */
                updateScoutReport(site);
            } else if (resolved) {
                updateScoutReport(resolved);
            } else {
                // Clear the previous Site while its replacement loads.
                updateScoutReport({
                    display_name: site.display_name,
                    report_pending: true,
                    report_warnings: {},
                });
                const activeId = selectedId;
                requestFetch(
                    `/api/place-campsite-detail.php?slug=${encodeURIComponent(slug)}&site=${encodeURIComponent(activeId)}&mode=report${seasonQuery}`,
                    { cache: 'no-store', credentials: 'same-origin' }
                )
                    .then((response) => {
                        if (!response.ok) {
                            throw new Error('Unable to load Site details');
                        }
                        return response.json();
                    })
                    .then((payload) => {
                        if (!payload.ok || !payload.site) {
                            throw new Error('Site details unavailable');
                        }
                        siteDetails.set(activeId, payload.site);
                        if (!scope?.signal.aborted && selectionRequest === request && selectedId === activeId) {
                            updateScoutReport(payload.site);
                            const requirements = mount.querySelector('[data-site-reservation-requirements]');
                            if (requirements) requirements.innerHTML = renderReservationRequirements(payload.site);
                            const feeDetails=mount.querySelector('[data-site-fee-details]');
                            if (feeDetails) feeDetails.innerHTML=renderFeeDetails(payload.site);
                            const estimator = mount.querySelector('[data-site-stay-estimate]');
                            if (estimator) {
                                stopEstimate();
                                estimator.innerHTML = renderStayEstimate(payload.site);
                                stopEstimate = bindStayEstimate(estimator, slug, activeId);
                            }
                            const selectedRow = sites.find(
                                (candidate) => String(candidate.feature_id) === activeId
                            );
                            if (selectedRow) {
                                selectedRow.summary = payload.site.summary || selectedRow.summary;
                            }
                        }
                    })
                    .catch((error) => {
                        console.error('Llama Scout Site detail error:', error);
                        if (!scope?.signal.aborted && selectionRequest === request && selectedId === activeId) {
                            const status = document.querySelector('[data-site-report-status]');
                            if (status) {
                                status.textContent = 'This Site report could not be loaded. Select the Site again to retry.';
                                status.hidden = false;
                            }
                            if (activityMount) {
                                activityMount.replaceChildren();
                                activityMount.hidden = true;
                            }
                        }
                    });
            }

            const detailMount =
                mount.querySelector(
                    '[data-campsite-selected-detail]'
                );

            if (detailMount) {
                detailMount.innerHTML =
                    renderSiteDetail(
                        site, resolved, hasCompleteAccess
                    );
                stopEstimate = bindStayEstimate(detailMount, slug, selectedId);
            }

            mount
                .querySelectorAll(
                    '[data-campsite-id]'
                )
                .forEach(
                    (row) => {
                        const active =
                            row.dataset
                                .campsiteId
                            === selectedId;

                        row.classList.toggle(
                            'is-selected',
                            active
                        );

                        row.setAttribute(
                            'aria-current',
                            active
                                ? 'true'
                                : 'false'
                        );
                    }
                );

            const selectedButton =
                mount.querySelector(
                    `[data-campsite-id="${CSS.escape(selectedId)}"]`
                );

            if (selectedButton) {
                const track = selectedButton.closest('[data-campsite-list]');
                if (track) {
                    const target = selectedButton.offsetLeft - track.offsetLeft
                        - Math.max(0, (track.clientWidth - selectedButton.offsetWidth) / 2);
                    track.scrollTo({
                        left: Math.max(0, target),
                        behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches
                            ? 'instant' : 'smooth',
                    });
                }
            }

            if (updateUrl) {
                const url = new URL(window.location.href);
                url.searchParams.set('site', selectedId);
                window.history.replaceState({}, '', url);
            }

            syncHistoryLink(selectedId);

            window.dispatchEvent(new CustomEvent('llama:explorer-browser-site-selected', {
                detail: { id: selectedId },
            }));
        };

        const clearSiteSelection = () => {
            stopEstimate();
            selectedId = '';
            syncHistoryLink();
            // An old Site request must not overwrite Place answers on completion.
            selectionRequest++;
            const detail = mount.querySelector('[data-campsite-selected-detail]');
            if (detail) detail.replaceChildren();
            mount.querySelectorAll('[data-campsite-id].is-selected').forEach((row) => {
                row.classList.remove('is-selected');
                row.setAttribute('aria-current', 'false');
            });
        };

        window.LlamaScoutCampsiteBrowser = Object.freeze({
            selectSite: (id) => selectSite(id, true),
            clearSelection: clearSiteSelection,
            selectedSite: () => selectedId,
        });

        const syncSelectionClasses = () => {
            mount
                .querySelectorAll(
                    '[data-campsite-id]'
                )
                .forEach(
                    (row) => {
                        const active =
                            row.dataset
                                .campsiteId
                            === selectedId;

                        row.classList.toggle(
                            'is-selected',
                            active
                        );

                        row.setAttribute(
                            'aria-current',
                            active
                                ? 'true'
                                : 'false'
                        );
                    }
                );
        };

        // This date controls only the provider preview, never the report or price estimator.
        const inventory = payload.recreation || {};
        const first = Object.values(inventory)[0];
        if (first || payload.recreation_linked) {
            const panel = document.createElement('details');
            panel.className = 'place-campsites-inventory';
            panel.innerHTML = '<summary>Recreation.gov · Rates & availability</summary>'
                + '<label>Date <input type="date"></label> <button type="button">Refresh</button>'
                + '<p role="status"></p><div style="max-height:20rem;overflow:auto">'
                + '<table style="width:100%;text-align:left"><thead><tr><th>Site</th><th>Base</th>'
                + '<th>Availability</th></tr></thead><tbody></tbody></table></div>';
            list.before(panel);
            const picker = panel.querySelector('input');
            const message = panel.querySelector('p');
            const refresh = panel.querySelector('button');
            const setDates = item => {
                picker.disabled = !item;
                if (!item) return;
                picker.min = item.today;
                if (!picker.value || picker.value < item.today) picker.value = item.today;
                const last = new Date(item.today + 'T00:00:00Z');
                last.setUTCMonth(last.getUTCMonth() + 13, 0);
                picker.max = last.toISOString().slice(0, 10);
            };
            setDates(first);
            let sequence = 0;
            let current = payload;
            const draw = () => {
                const date = picker.value;
                const body = panel.querySelector('tbody');
                body.replaceChildren();
                if (picker.disabled) {
                    message.textContent = 'Recreation.gov data is pending or unavailable. Check back later.';
                    return;
                }
                if (!date || !picker.validity.valid) {
                    message.textContent = 'Choose a date in range.';
                    return;
                }
                const stamps = [];
                let available = 0;
                let unknown = 0;
                for (const site of current.sites) {
                    const item = current.recreation?.[site.id];
                    if (!item) { unknown++; continue; }
                    const stamp = item.checked[date.slice(0,7)];
                    const fresh = stamp && Math.abs(Date.now()/1000 - stamp) < 1800;
                    if (fresh) stamps.push(stamp);
                    const view = recreationNight(site, item, date, fresh);
                    if (view.status === 'Available') available++;
                    if (view.status === 'N/A') unknown++;
                    const row = body.insertRow();
                    const link = document.createElement('a');
                    link.href = 'https://www.recreation.gov/camping/campsites/' + encodeURIComponent(item.source);
                    link.textContent = site.display_name || site.site_code || site.site_name || 'View Site';
                    row.insertCell().append(link);
                    row.insertCell().textContent = view.price;
                    row.insertCell().textContent = view.status;
                }
                const updated = stamps.length
                    ? 'Checked ' + new Date(Math.min(...stamps)*1000).toLocaleTimeString([], {hour:'numeric',minute:'2-digit'})
                    : 'Calendar pending or unavailable';
                message.textContent = (stamps.length ? available + ' available · ' : '')
                    + unknown + ' unknown · ' + updated + ' · Base rates as of '
                    + new Date((Object.values(current.recreation || {})[0]?.rates_at || first.rates_at)*1000).toLocaleDateString() + ' · Select a Site to verify.';
            };
            const sync = async () => {
                const request = ++sequence;
                draw();
                refresh.disabled = false;
                if (!picker.disabled && (!picker.value || !picker.validity.valid)) return;
                refresh.disabled = true;
                try {
                    const response = await requestFetch('/api/place-campsites.php?mode=catalog&slug='
                        + encodeURIComponent(slug) + seasonQuery + '&inventory_month=' + picker.value.slice(0,7),
                        {cache:'no-store',credentials:'same-origin'});
                    if (!response.ok) throw new Error();
                    const next = await response.json();
                    if (!next.ok || !Array.isArray(next.sites)) throw new Error();
                    if (request === sequence) {
                        current = next;
                        setDates(Object.values(next.recreation || {})[0]);
                        draw();
                    }
                } catch {
                    if (request === sequence) {
                        panel.querySelector('tbody').replaceChildren();
                        message.textContent = 'Refresh failed. Try again.';
                    }
                } finally {
                    if (request === sequence) refresh.disabled = false;
                }
            };
            picker.addEventListener('change', sync);
            refresh.addEventListener('click', sync);
            let timer;
            scope?.cleanup(() => { clearInterval(timer); sequence++; });
            panel.addEventListener('toggle', () => {
                clearInterval(timer);
                if (panel.open) {
                    sync();
                    timer = setInterval(() => {
                        if (!panel.isConnected) clearInterval(timer);
                        else if (!document.hidden) sync();
                    }, 90000);
                } else sequence++;
            });
        }

        const renderList = () => {
            const query =
                clean(
                    search.value
                ).toLowerCase();

            const visible =
                sites.filter(
                    (site) => {
                        if (
                            !siteMatchesFilter(
                                site,
                                activeFilter
                            )
                        ) {
                            return false;
                        }

                        if (!query) {
                            return true;
                        }

                        const haystack = [
                            site.display_name,
                            site.site_code,
                            site.site_name,
                            siteTypeLabel(
                                site.site_type
                            ),
                            parkingLabel(
                                site.parking_style
                            ),
                            hookupLabel(
                                site.hookup_status
                             )
                        ]
                            .map(clean)
                            .join(' ')
                            .toLowerCase();

                        return haystack.includes(
                            query
                        );
                    }
                );

            if (
                visible.length
                === 0
            ) {
                list.innerHTML = `
                    <div class="place-campsites-empty">
                        No Sites match those filters.
                    </div>
                `;

                return;
            }

            list.innerHTML =
                visible
                    .map(
                        (site) => {
                            let summary =
                                Array.isArray(
                                    site.summary
                                )
                                    ? site.summary
                                        .map(clean)
                                        .filter(Boolean)
                                    : [];

                            if (!summary.length) {
                                summary = [
                                    siteTypeLabel(site.site_type),
                                    parkingLabel(site.parking_style),
                                    hookupLabel(site.hookup_status),
                                    clean(site.accessible_status).toLowerCase() === 'yes'
                                        ? 'Accessible'
                                        : '',
                                    yesNo(site.electric_hookup) === 'Yes'
                                        ? 'Electric hookup'
                                        : '',
                                ]
                                    .map(clean)
                                    .filter((value) =>
                                        value
                                        && value.toLowerCase() !== 'unknown'
                                    );
                            }

                            const isSelected =
                                String(
                                    site.feature_id
                                ) === selectedId;

                            return `
                                <button
                                    type="button"
                                    class="place-campsite-row${isSelected ? ' is-selected' : ''}${closureStatus(site) ? ' is-closed' : ''}"
                                    data-campsite-id="${escapeHtml(site.feature_id)}"
                                    aria-current="${isSelected ? 'true' : 'false'}"
                                >
                                    <span class="place-campsite-row-heading">
                                    <span class="place-campsite-row-name">
                                        ${escapeHtml(
                                            smartCase(
                                                site.display_name
                                            )
                                        )}
                                    </span>

                                    ${cellSignal(site.cell_rating)}
                                    </span>

                                    <span class="place-campsite-row-badges">
                                        <span class="place-campsite-status-pills">
                                        ${closureStatus(site)
                                            ? '<span class="place-campsite-closed-badge">🚫 Closed</span>'
                                            : site.reservation_method === 'first_come'
                                                ? '<span class="place-campsite-status-badge is-first-come" title="First-come, first-served. Not a vacancy guarantee.">FCFS</span>'
                                                : site.reservation_method === 'reservation_required'
                                                    ? '<span class="place-campsite-status-badge is-reservable" title="Reservations are required; current availability is not confirmed.">Reservation required</span>'
                                                    : site.reservation_method === 'reservation_optional'
                                                        ? '<span class="place-campsite-status-badge is-reservable" title="Reservations are optional; current availability is not confirmed.">Reservation optional</span>'
                                                        : site.reservation_method === 'reservable'
                                                            ? '<span class="place-campsite-status-badge is-reservable" title="This Site can normally be reserved; current availability is not confirmed.">Reservable</span>'
                                                            : ''}
                                        ${occupancyPill(site)}
                                        ${site.accessible_pill === true
                                            ? '<span class="place-campsite-status-badge is-accessible">Accessible</span>'
                                            : ''}
                                        </span>
                                        ${siteUtilityIcons(site)}
                                    </span>

                                    <span class="place-campsite-row-summary">
                                        ${summary
                                            .slice(
                                                0,
                                                3
                                            )
                                            .map(
                                                (part) =>
                                                    `<span>${escapeHtml(part)}</span>`
                                            )
                                            .join(
                                                '<img width="10" height="10" src="/assets/icons/separator-dot.svg" alt="" aria-hidden="true">'
                                            )}
                                    </span>
                                </button>
                            `;
                        }
                    )
                    .join('');

            const visibleById = new Map(visible.map(site => [String(site.feature_id), site]));
            list
                .querySelectorAll(
                    '[data-campsite-id]'
                )
                .forEach(
                    (button) => {
                        if (hasCompleteAccess) addSiteCardPhoto(button, visibleById.get(button.dataset.campsiteId)?.hero_image);
                        button.addEventListener(
                            'click',
                            () => {
                                selectSite(
                                    button.dataset
                                        .campsiteId
                                );
                            }
                        );
                    }
                );

            // Filters only change visible options, never the active report.
            syncSelectionClasses();
        };

        search.addEventListener(
            'input',
            renderList
        );

        filters.forEach(
            (button) => {
                button.addEventListener(
                    'click',
                    () => {
                        activeFilter =
                            button.dataset
                                .campsiteFilter
                            || 'all';

                        filters.forEach(
                            (candidate) =>
                                candidate
                                    .classList
                                    .toggle(
                                        'is-active',
                                        candidate
                                            === button
                                    )
                        );

                        renderList();
                    }
                );
            }
        );

        renderList();

        syncHistoryLink(selectedId);
        if (selectedId !== '') {
            selectSite(selectedId, false);
        }
        window.dispatchEvent(new CustomEvent('llama:explorer-browser-ready', {
            detail: { selectedSite: selectedId, count: sites.length },
        }));
    };

    const showLoading = () => {
        mount.innerHTML = `
            <section class="place-section place-campsites" aria-labelledby="place-campsites-heading" data-place-campsites>
                <div class="place-campsites-heading">
                    <div>
                        <p class="eyebrow">Sites</p>
                        <h2 id="place-campsites-heading">Choose a Site</h2>
                    </div>
                </div>
                <div class="place-campsites-empty" role="status" aria-live="polite">
                    Loading Sites…
                </div>
            </section>
        `;
    };

    const showLoadError = () => {
        mount.innerHTML = `
            <section class="place-section place-campsites" aria-labelledby="place-campsites-heading" data-place-campsites>
                <div class="place-campsites-heading">
                    <div>
                        <p class="eyebrow">Sites</p>
                        <h2 id="place-campsites-heading">Choose a Site</h2>
                    </div>
                </div>
                <div class="place-campsites-empty" role="alert">
                    Sites couldn't be loaded right now.
                    <button type="button" data-campsites-retry>Try again</button>
                </div>
            </section>
        `;
        mount.querySelector('[data-campsites-retry]')?.addEventListener('click', load);
    };

    const load = async () => {
        showLoading();

        try {
            const response =
                await requestFetch(
                    `/api/place-campsites.php?slug=${encodeURIComponent(slug)}&mode=catalog${seasonQuery}`,
                    {
                        cache:
                            'no-store',
                        credentials:
                            'same-origin'
                    }
                );

            if (!response.ok) {
                showLoadError();
                return;
            }

            const payload =
                await response.json();

            if (!payload.ok) {
                showLoadError();
                return;
            }

            if (!scope?.signal.aborted) renderBrowser(payload);

        } catch (error) {
            if (scope?.signal.aborted) return;
            console.error(
                'Llama Scout Site browser error:',
                error
            );

            showLoadError();
        }
    };

    load();
    };
    window.LlamaScoutSeasonScope?.register?.('place-campsites.js', initialize);
    initialize();
})();
