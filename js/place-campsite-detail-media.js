(() => {
    const initialize = () => {
    'use strict';
    const scope = window.LlamaScoutSeasonScope?.current;
    const listen = (target, ...args) => scope ? scope.listen(target, ...args) : target.addEventListener(...args);
    const observe = callback => scope ? scope.observe(callback) : new MutationObserver(callback);
    const requestFetch = (...args) => scope ? scope.fetch(...args) : window.fetch(...args);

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

    if (!slug) {
        return;
    }

    const cache =
        new Map();

    let activeId = '';

    const clean = (value) =>
        String(
            value ?? ''
        ).trim();

    const escapeHtml = (value) => {
        const node =
            document.createElement(
                'div'
            );

        node.textContent =
            value ?? '';

        return node.innerHTML;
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
            && letters
                === letters.toUpperCase()
        ) {
            return text
                .toLowerCase()
                .replace(
                    /\b[a-z]/g,
                    (letter) =>
                        letter.toUpperCase()
                )
                .replace(/\bRv\b/g, 'RV')
                .replace(/\bUsfs\b/g, 'USFS')
                .replace(/\bRidb\b/g, 'RIDB');
        }

        return text;
    };

    const yesNo = (value) => {
        if (
            value === true
            || value === 1
        ) {
            return 'Yes';
        }

        if (
            value === false
            || value === 0
        ) {
            return 'No';
        }

        const text =
            clean(value)
                .toLowerCase();

        if (
            [
                'yes',
                'y',
                'true',
                '1',
            ].includes(text)
        ) {
            return 'Yes';
        }

        if (
            [
                'no',
                'n',
                'false',
                '0',
            ].includes(text)
        ) {
            return 'No';
        }

        return smartCase(
            value
        );
    };

    const featureRows = (
        site,
        key
    ) => {
        const features =
            Array.isArray(
                site?.features
            )
                ? site.features
                : [];

        return features.filter(
            (feature) =>
                clean(
                    feature.feature_key
                ) === key
        );
    };

    const firstFeature = (
        site,
        key
    ) => {
        const row =
            featureRows(
                site,
                key
            )[0];

        return clean(
            row?.feature_value
        );
    };

    const equipmentMaximumLength = (
        site,
        rows
    ) => {
        const direct =
            Number(
                site?.max_vehicle_length_ft
            );

        if (
            Number.isFinite(direct)
            && direct > 0
        ) {
            return direct;
        }

        let maximum = 0;

        rows.forEach((row) => {
            const qualifier =
                clean(
                    row?.qualifier
                );

            const match =
                qualifier.match(
                    /(\d+(?:\.\d+)?)\s*ft/i
                );

            if (!match) {
                return;
            }

            const value =
                Number(
                    match[1]
                );

            if (
                Number.isFinite(value)
                && value > maximum
            ) {
                maximum = value;
            }
        });

        return maximum > 0
            ? maximum
            : null;
    };

    // RIDB equipment is displayed inside the existing canonical
    // "Allowed Camping Setups" Site question, not in a second section.
    // Preserve Recreation.gov's specific wording rather than guessing
    // which broader Llama Scout multiselect options it implies.
    const equipmentNames = (site) =>
        Array.from(new Set(
            featureRows(site, 'permitted_equipment')
                .map(row => smartCase(row.feature_value))
                .filter(Boolean)
        ));

    const showEquipmentInScoutReport = (siteId, site) => {
        const current = mount.querySelector('[data-campsite-detail-id]');
        if (!current || clean(current.dataset.campsiteDetailId) !== clean(siteId)) {
            return;
        }
        const card = document.querySelector(
            '.scout-report [data-campsite-report-field="site_allowed_setups"]'
        );
        if (!card || card.hidden || card.classList.contains('is-access-locked')) {
            return;
        }

        // An approved Scout Report answer (including explicit Unknown) wins.
        // RIDB is display fallback only; it must never overwrite that answer.
        const strong = card.querySelector('.scout-report-value-content strong');
        if (!strong || (
            !card.classList.contains('is-unanswered')
            && clean(strong.textContent).toLowerCase() !== 'not provided'
        )) {
            return;
        }
        const names = equipmentNames(site);
        if (!names.length) return;

        const pills = document.createElement('span');
        pills.className = 'place-campsite-equipment-pills';
        for (const name of names) {
            const pill = document.createElement('span');
            pill.className = 'place-campsite-equipment-pill';
            pill.textContent = name;
            pills.append(pill);
        }
        strong.replaceChildren(pills);
        card.classList.remove('is-unanswered');

        const content = card.querySelector('.scout-report-value-content');
        let source = card.querySelector('.scout-report-answer-source');
        if (!source && content) {
            source = document.createElement('small');
            source.className = 'scout-report-answer-source';
            content.append(source);
        }
        if (source) {
            source.textContent = 'Recreation.gov / RIDB';
            source.hidden = false;
        }
    };

    const galleryMarkup = (
        images,
        canOpenPhotos = false
    ) => {
        if (
            !Array.isArray(images)
            || !images.length
        ) {
            return '';
        }

        const items =
            images
                .map((image) => {
                    const src =
                        clean(
                            image.src
                        );

                    if (!src) {
                        return '';
                    }

                    const alt =
                        clean(
                            image.alt_text
                        )
                        || 'Campsite photo';

                    const caption =
                        clean(
                            image.caption
                        );

                    const credit =
                        clean(
                            image.source_credit
                        );

                    const sourceUrl =
                        clean(
                            image.source_url
                        )
                        || src;

                    const imageMarkup =
                        canOpenPhotos
                            ? `
                                <a
                                    href="${escapeHtml(sourceUrl)}"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    data-photo-caption="${escapeHtml(caption)}"
                                    data-photo-credit="${escapeHtml(credit)}"
                                >
                                    <img
                                        src="${escapeHtml(src)}"
                                        alt="${escapeHtml(alt)}"
                                        loading="lazy"
                                    >
                                </a>
                            `
                            : `
                                <div class="place-campsite-gallery-preview">
                                    <img
                                        src="${escapeHtml(src)}"
                                        alt="${escapeHtml(alt)}"
                                        loading="lazy"
                                    >
                                </div>
                            `;

                    return `
                        <figure class="place-campsite-gallery-item${canOpenPhotos ? '' : ' is-preview'}">
                            ${imageMarkup}

                            ${
                                caption || credit
                                    ? `
                                        <figcaption>
                                            ${
                                                caption
                                                    ? `<span>${escapeHtml(caption)}</span>`
                                                    : ''
                                            }

                                            ${
                                                credit
                                                    ? `<small>Credit: ${escapeHtml(credit)}</small>`
                                                    : ''
                                            }
                                        </figcaption>
                                    `
                                    : ''
                            }
                        </figure>
                    `;
                })
                .filter(Boolean)
                .join('');

        if (!items) {
            return '';
        }

        return `
            <section class="place-campsite-rich-section">
                <div class="place-campsite-rich-heading">
                    <h4>Site photos</h4>

                    <span>
                        ${images.length.toLocaleString()}
                        ${
                            images.length === 1
                                ? 'photo'
                                : 'photos'
                        }
                    </span>
                </div>

                <div class="place-campsite-gallery${canOpenPhotos ? '' : ' is-preview'}">
                    ${items}
                </div>

                ${
                    canOpenPhotos
                        ? ''
                        : '<p class="place-campsite-photo-access-note">Sign in with a free account to enlarge and browse these Site photos.</p>'
                }
            </section>
        `;
    };

    const polishCoreDetail = (
        detail
    ) => {
        detail
            .querySelectorAll(
                '.place-campsite-card'
            )
            .forEach((card) => {
                const label =
                    clean(
                        card
                            .querySelector('span')
                            ?.textContent
                    );

                const valueNode =
                    card.querySelector(
                        'strong'
                    );

                const value =
                    clean(
                        valueNode?.textContent
                    );

                if (
                    label.toLowerCase()
                    === 'total sites'
                ) {
                    card.remove();
                    return;
                }

                if (
                    valueNode
                    && /^no\s+ft$/i.test(value)
                ) {
                    valueNode.textContent =
                        'No';
                }
            });

        detail
            .querySelectorAll(
                '.place-campsite-card-section'
            )
            .forEach((section) => {
                if (
                    !section.querySelector(
                        '.place-campsite-card'
                    )
                ) {
                    section.remove();
                }
            });
    };

    const render = (
        detail,
        payload
    ) => {
        detail
            .querySelectorAll(
                '[data-campsite-rich-detail]'
            )
            .forEach(
                (node) =>
                    node.remove()
            );

        polishCoreDetail(
            detail
        );

        const gallery =
            galleryMarkup(
                payload.images,
                payload.photo_access?.can_open === true
            );

        showEquipmentInScoutReport(
            detail.dataset.campsiteDetailId,
            payload.site
        );

        // Site facts, including permitted equipment, belong in the
        // canonical Scout Report. This upper detail contains photos only.
        const markup = gallery;

        if (!markup) {
            return;
        }

        const wrapper =
            document.createElement(
                'div'
            );

        wrapper.dataset
            .campsiteRichDetail =
            '1';

        wrapper.className =
            'place-campsite-rich-detail';

        wrapper.innerHTML =
            markup;

        const grid =
            detail.querySelector(
                '.place-campsite-detail-grid'
            );

        if (grid) {
            detail.insertBefore(
                wrapper,
                grid
            );

            /*
             * Canonical campsite facts belong in the Scout Report below.
             * Keep this upper area only for Site photos and original
             * permitted-equipment records. Other official facts belong to
             * the single canonical Scout Report below.
             */
            grid.remove();
        } else {
            detail.appendChild(
                wrapper
            );
        }
    };

    const load = async (
        campsiteId
    ) => {
        if (!campsiteId) {
            return;
        }

        const detail =
            mount.querySelector(
                `[data-campsite-detail-id="${CSS.escape(campsiteId)}"]`
            );

        if (!detail) {
            return;
        }

        if (
            cache.has(
                campsiteId
            )
        ) {
            render(
                detail,
                cache.get(
                    campsiteId
                )
            );

            return;
        }

        const loading = document.createElement('p');
            loading.className = 'place-campsite-photo-loading';
            loading.textContent = 'Loading Site photos…';
            loading.setAttribute('role', 'status');

        detail.appendChild(loading);

        try {
            const params = new URLSearchParams(window.location.search);
            const query = new URLSearchParams({slug,site:campsiteId});
            for (const key of ['season', 'season_date']) if (params.has(key)) query.set(key, params.get(key));
            const response =
                await requestFetch(
                    `/api/place-campsite-detail.php?${query}`,
                    {
                        cache: 'no-store',
                        credentials: 'same-origin'
                    }
                );

            if (!response.ok) {
                return;
            }

            const payload =
                await response.json();

            if (scope?.signal.aborted || !payload.ok) {
                return;
            }

            cache.set(
                campsiteId,
                payload
            );

            const currentDetail =
                mount.querySelector(
                    `[data-campsite-detail-id="${CSS.escape(campsiteId)}"]`
                );

            if (currentDetail) {
                render(
                    currentDetail,
                    payload
                );
            }

        } catch (error) {
            console.error(
                'Llama Scout campsite detail error:',
                error
            );

        } finally {
            loading.remove();
        }

    };

    // The Scout Report and the Site-media request can finish in either
    // order. Reapply the same imported fallback only after the canonical
    // answer renderer has finished, and only for the currently selected Site.
    listen(window, 'llama:site-report-updated', (event) => {
        if (event.detail?.scope !== 'site') return;
        const siteId = clean(event.detail?.siteId);
        if (!siteId || !cache.has(siteId)) return;
        showEquipmentInScoutReport(siteId, cache.get(siteId).site);
    });

    const refresh = () => {
        const detail =
            mount.querySelector(
                '[data-campsite-detail-id]'
            );

        if (!detail) {
            return;
        }

        const campsiteId =
            clean(
                detail.dataset
                    .campsiteDetailId
            );

        if (!campsiteId) {
            return;
        }

        if (
            campsiteId === activeId
            && detail.querySelector(
                '[data-campsite-rich-detail], .place-campsite-photo-loading'
            )
        ) {
            return;
        }

        activeId =
            campsiteId;

        load(
            campsiteId
        );
    };

    const observer =
        observe(
            refresh
        );

    observer.observe(
        mount,
        {
            childList: true,
            subtree: true
        }
    );

    mount.addEventListener(
        'click',
        (event) => {
            const button =
                event.target.closest(
                    '[data-campsite-id]'
                );

            if (!button) {
                return;
            }

            window.setTimeout(
                refresh,
                0
            );
        }
    );

    refresh();
    };
    window.LlamaScoutSeasonScope?.register?.('place-campsite-detail-media.js', initialize);
    initialize();
})();
