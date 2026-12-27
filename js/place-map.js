(() => {
    const initialize = () => {
    'use strict';
    const scope = window.LlamaScoutSeasonScope?.current;
    const listen = (target, ...args) => scope ? scope.listen(target, ...args) : target.addEventListener(...args);
    const observe = callback => scope ? scope.observe(callback) : new MutationObserver(callback);
    const requestFetch = (...args) => scope ? scope.fetch(...args) : window.fetch(...args);

    const mapElement =
        document.getElementById(
            'llama-map'
        );

    if (
        !mapElement
        || typeof L === 'undefined'
    ) {
        return;
    }

    const mapCard =
        mapElement.closest(
            '.map-card'
        );

    const latitude =
        Number(
            mapElement.dataset
                .placeLatitude
        );

    const longitude =
        Number(
            mapElement.dataset
                .placeLongitude
        );

    const placeName =
        String(
            mapElement.dataset
                .placeName
            || 'Place'
        ).trim();

    const maxZoom =
        Math.max(
            1,
            Math.min(
                20,
                Number(
                    mapElement.dataset
                        .placeMaxZoom
                    || 20
                )
            )
        );

    const hasLayerAccess =
        mapCard?.dataset
            .mapMember === '1';

    const hasExactCoordinates =
        mapElement.dataset
            .placeExact === '1';

    const scopedPlaceAccess =
        mapCard?.dataset
            .mapScoped === '1';

    const mappedAreasApi =
        String(
            mapCard?.dataset
                .placeMapFeaturesApi
            || ''
        ).trim();

    if (
        !Number.isFinite(latitude)
        || !Number.isFinite(longitude)
    ) {
        return;
    }

    const initialZoom =
        Math.min(
            15,
            maxZoom
        );

    const map =
        L.map(
            mapElement,
            {
                maxZoom,
                zoomControl: false,
                // Avoid fractional tile transforms and Safari tile seams.
                zoomSnap: 1,
                zoomAnimation: false,
                fadeAnimation: false,
                markerZoomAnimation: false
            }
        ).setView(
            [
                latitude,
                longitude
            ],
            initialZoom
        );

    // OSM-derived Scout overlays remain visible independently of the basemap.
    // Register the data credit on the map, not on a replaceable tile layer.
    const osmDataCredit = '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap contributors</a>';
    map.attributionControl.addAttribution(osmDataCredit);

    // Number labels are scoped to this Place map and its already-authorized
    // Site layers. Keep overview zoom clean; never synthesize a Site number.
    const siteNumberMinZoom = 18;
    const syncSiteNumberZoom = () => {
        mapElement.classList.toggle('show-site-numbers', map.getZoom() >= siteNumberMinZoom);
    };
    map.on('zoomend', syncSiteNumberZoom);
    syncSiteNumberZoom();

    const bindSiteNumber = (marker, code) => {
        const number = String(code ?? '').trim();
        if (!number) return;
        const label = document.createElement('span');
        label.textContent = number;
        const iconHeight = marker.options.icon?.options?.iconSize?.[1] || 32;
        marker.bindTooltip(label, {
            permanent: true, direction: 'bottom',
            offset: L.point(0, Math.ceil(iconHeight / 2) + 2),
            className: 'place-map-site-number',
            interactive: false, opacity: 1,
        });
    };

    window.LlamaScoutMap =
        Object.freeze({
            map,
            mapElement,
            bindSiteNumber
        });

    L.control.zoom({
        position: 'bottomright'
    }).addTo(map);

    if (
        scopedPlaceAccess
        && longitude > -178.5
        && longitude < 178.5
    ) {
        map.setMaxBounds(
            L.latLngBounds(
                [
                    latitude - 1.25,
                    longitude - 1.25
                ],
                [
                    latitude + 1.25,
                    longitude + 1.25
                ]
            )
        );

        map.options.maxBoundsViscosity =
            0.82;
    }

    const tileSources = {
        public: {
            url:
                'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',

            options: {
                maxNativeZoom: 19,
                maxZoom: 20,

                attribution:
                    osmDataCredit
            }
        },

        light: {
            url:
                String(
                    mapCard?.dataset
                        .mapLightTile
                    || ''
                ),

            options: {
                maxNativeZoom: 20,
                maxZoom: 20,

                attribution:
                    '&copy; <a href="https://www.geoapify.com/">Geoapify</a>'
            }
        },

        street: {
            url:
                'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',

            options: {
                maxNativeZoom: 19,
                maxZoom: 20,

                attribution:
                    osmDataCredit
            }
        },

        terrain: {
            url:
                'https://server.arcgisonline.com/ArcGIS/rest/services/World_Topo_Map/MapServer/tile/{z}/{y}/{x}',

            options: {
                maxNativeZoom: 19,
                maxZoom: 20,

                attribution:
                    'Tiles &copy; Esri and contributors'
            }
        },

        topo: {
            url:
                'https://{s}.tile.opentopomap.org/{z}/{x}/{y}.png',

            options: {
                maxNativeZoom: 17,
                maxZoom: 20,

                attribution:
                    'Elevation data: SRTM | Map style &copy; <a href="https://opentopomap.org">OpenTopoMap</a>'
            }
        },

        dark: {
            url:
                String(
                    mapCard?.dataset
                        .mapDarkTile
                    || ''
                ),

            options: {
                maxNativeZoom: 20,
                maxZoom: 20,

                attribution:
                    '&copy; <a href="https://www.geoapify.com/">Geoapify</a>'
            }
        },

        satellite: {
            url:
                'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',

            options: {
                maxNativeZoom: 19,
                maxZoom: 20,

                attribution:
                    'Tiles &copy; Esri and imagery contributors'
            }
        }
    };

    const preferences = window.LlamaMapPreferences;
    let styleStorage = null;
    try { styleStorage = window.localStorage; } catch (_) { /* browser blocked storage */ }
    const availableStyles = Array.from(
        mapCard?.querySelectorAll('[data-map-layer]') ?? [], button => button.dataset.mapLayer
    );
    const readMapStyle = () => preferences.readLayer(styleStorage, availableStyles);
    let selectedLayer = readMapStyle();
    let activeTileLayer = null;

    const getStoredTheme = () => {
        try {
            return (
                localStorage.getItem(
                    'llama-theme'
                )
                || 'system'
            );
        } catch (error) {
            return 'system';
        }
    };

    const systemPrefersDark =
        () =>
            window.matchMedia?.(
                '(prefers-color-scheme: dark)'
            ).matches === true;

    const resolvedTheme = () => {
        const stored =
            getStoredTheme();

        if (
            stored === 'dark'
            || stored === 'light'
        ) {
            return stored;
        }

        const documentTheme =
            document.documentElement
                .dataset.theme;

        if (
            documentTheme === 'dark'
            || documentTheme === 'light'
        ) {
            return documentTheme;
        }

        return systemPrefersDark()
            ? 'dark'
            : 'light';
    };

    const layerKeyForSelection =
        (selection) => {
            if (!hasLayerAccess) {
                return 'public';
            }

            if (
                selection === 'auto'
            ) {
                const automatic =
                    resolvedTheme()
                    === 'dark'
                        ? 'dark'
                        : 'light';

                return tileSources[
                    automatic
                ]?.url
                    ? automatic
                    : 'street';
            }

            if (
                (
                    selection === 'light'
                    || selection === 'dark'
                )
                && !tileSources[
                    selection
                ]?.url
            ) {
                return 'street';
            }

            return tileSources[
                selection
            ]
                ? selection
                : 'street';
        };

    const setActiveLayerButton = () => {
        mapCard
            ?.querySelectorAll(
                '[data-map-layer]'
            )
            .forEach((button) => {
                const active =
                    button.dataset
                        .mapLayer
                    === selectedLayer;

                button.classList
                    .toggle(
                        'is-active',
                        active
                    );

                button.setAttribute(
                    'aria-pressed',
                    active
                        ? 'true'
                        : 'false'
                );
            });
    };

    const applyTileLayer = () => {
        const key =
            layerKeyForSelection(
                selectedLayer
            );

        const source =
            tileSources[key];

        if (
            !source
            || !source.url
        ) {
            return;
        }

        if (activeTileLayer) {
            map.removeLayer(
                activeTileLayer
            );
        }

        activeTileLayer =
            L.tileLayer(
                source.url,
                {
                    ...source.options,
                    maxZoom,
                    // Render stable tiles after zooming, rather than
                    // rescaling tiles during the animation on iPad Safari.
                    updateWhenZooming: false,
                    updateWhenIdle: true,
                    keepBuffer: 3
                }
            );

        activeTileLayer
            .addTo(map);

        setActiveLayerButton();
    };

    applyTileLayer();

    mapCard
        ?.querySelectorAll(
            '[data-map-layer]'
        )
        .forEach((button) => {
            button.addEventListener(
                'click',
                () => {
                    if (!hasLayerAccess) {
                        return;
                    }

                    selectedLayer =
                        button.dataset
                            .mapLayer
                        || 'auto';

                    preferences.saveLayer(styleStorage, selectedLayer);
                    applyTileLayer();
                }
            );
        });

    listen(window, 'pageshow', (event) => {
        if (!event.persisted) return;
        const rememberedLayer = readMapStyle();
        if (rememberedLayer !== selectedLayer) {
            selectedLayer = rememberedLayer;
            applyTileLayer();
        }
    });

    const themeObserver =
        observe(
            () => {
                if (
                    hasLayerAccess
                    && selectedLayer
                        === 'auto'
                ) {
                    applyTileLayer();
                }
            }
        );

    themeObserver.observe(
        document.documentElement,
        {
            attributes: true,

            attributeFilter: [
                'data-theme'
            ]
        }
    );

    const colorSchemeQuery =
        window.matchMedia?.(
            '(prefers-color-scheme: dark)'
        );

    const handleSystemThemeChange =
        () => {
            if (
                hasLayerAccess
                && selectedLayer
                    === 'auto'
                && getStoredTheme()
                    === 'system'
            ) {
                applyTileLayer();
            }
        };

    scope?.cleanup(() => { colorSchemeQuery?.removeEventListener?.('change', handleSystemThemeChange); colorSchemeQuery?.removeListener?.(handleSystemThemeChange); });

    if (
        colorSchemeQuery
            ?.addEventListener
    ) {
        colorSchemeQuery
            .addEventListener(
                'change',
                handleSystemThemeChange
            );

    } else if (
        colorSchemeQuery
            ?.addListener
    ) {
        colorSchemeQuery
            .addListener(
                handleSystemThemeChange
            );
    }

    let markerRecord = {};
    try {
        markerRecord = JSON.parse(mapElement.dataset.placeMarker || '{}');
    } catch (_) { /* Invalid marker metadata falls back to the generic Place pin. */ }
    const marker = L.marker([latitude, longitude], {
        icon: window.LlamaScoutMarkers.icon(L, 'place', markerRecord, {
            className: 'place-map-marker-shell',
        })
    });

    const popup =
        document.createElement(
            'div'
        );

    popup.className =
        'place-map-popup';

    const strong =
        document.createElement(
            'strong'
        );

    strong.textContent =
        placeName;

    const detail =
        document.createElement(
            'span'
        );

    detail.textContent = ['Stored Place location', ...window.LlamaScoutMarkers.statusLabels(markerRecord)].join(' · ');

    popup.append(
        strong,
        detail
    );

    marker.bindPopup(
        popup
    );

    marker.addTo(
        map
    );

    marker.setZIndexOffset(
        1000
    );


    /* =====================================================
       MAPPED AREAS
       ===================================================== */

    const featureTypeLabels = {
        place_boundary:
            'Place boundary',

        camping_area:
            'Camping area',

        parking_area:
            'Parking area',

        facility_area:
            'Resource',

        camping_site:
            'Individual campsite'
    };

    const areaUseLabels = {
        developed_campground:
            'Developed campground',

        designated_camping:
            'Designated camping area',

        dispersed_camping:
            'Dispersed camping area',

        general_parking:
            'General parking',

        overnight_vehicle_parking:
            'Overnight vehicle parking'
    };

    const feeStatusLabels = {
        free: 'Free',
        paid: 'Paid',
        varies: 'Cost varies',
        unknown: 'Cost unknown'
    };

    const overnightStatusLabels = {
        allowed: 'Overnight vehicle stay allowed',
        prohibited: 'Overnight vehicle stay not allowed',
        varies: 'Overnight rules vary',
        unknown: 'Overnight status unknown'
    };

    const siteTypeLabels = {
        rv_site: 'RV site',
        tent_site: 'Tent site',
        mixed_site: 'Mixed-use campsite',
        vehicle_site: 'Vehicle campsite',
        group_site: 'Group site',
        equestrian_site: 'Equestrian',
        picnic_site: 'Picnic site',
        other: 'Other'
    };

    const siteParkingStyleLabels = {
        pull_through: 'Pull-through',
        back_in: 'Back-in',
        pull_in: 'Pull-in',
        parallel: 'Parallel',
        other: 'Other',
        unknown: 'Parking style unknown'
    };

    const siteHookupLabels = {
        full: 'Full hookups',
        electric_water: 'Electric + water',
        electric_only: 'Electric only',
        water_only: 'Water only',
        none: 'No hookups',
        varies: 'Hookups vary',
        unknown: 'Hookups unknown'
    };

    const siteAccessibleLabels = {
        yes: 'Accessible site',
        no: 'Not marked accessible',
        unknown: 'Accessibility unknown'
    };

    const rateTypeLabels = {
        standard: 'Standard',
        weekday: 'Weekday',
        weekend: 'Weekend',
        holiday: 'Holiday',
        seasonal: 'Seasonal'
    };

    const formatCurrency = (
        amount,
        currency = 'USD'
    ) => {
        const value =
            Number(amount);

        if (!Number.isFinite(value)) {
            return '';
        }

        try {
            return new Intl.NumberFormat(
                undefined,
                {
                    style: 'currency',
                    currency:
                        String(
                            currency
                            || 'USD'
                        ),
                    maximumFractionDigits:
                        Number.isInteger(value)
                            ? 0
                            : 2
                }
            ).format(value);

        } catch (error) {
            return `$${value.toFixed(
                Number.isInteger(value)
                    ? 0
                    : 2
            )}`;
        }
    };

    const formatSeason = (
        start,
        end
    ) => {
        const a =
            String(start || '').trim();

        const b =
            String(end || '').trim();

        if (a === '' || b === '') {
            return '';
        }

        return `${a}–${b}`;
    };

    const mappedAreaGroups = new Map();
    let mappedAreaAllBounds = null;

    const featureClass =
        (featureType) => {
            const normalized =
                String(
                    featureType
                    || ''
                )
                    .toLowerCase()
                    .replace(
                        /[^a-z0-9_-]+/g,
                        '-'
                    )
                    .replace(
                        /_/g,
                        '-'
                    );

            return [
                'place-map-feature',
                `place-map-feature--${normalized}`
            ].join(' ');
        };

    const createFeaturePopup =
        (feature) => {
            if (feature.linkedFacilityTemplate) {
                return feature.linkedFacilityTemplate.content.firstElementChild.cloneNode(true);
            }
            const wrapper =
                document.createElement(
                    'div'
                );

            wrapper.className =
                'place-map-feature-popup';

            wrapper.dataset.mapFeatureId =
                String(
                    feature.id
                    || ''
                );

            wrapper.dataset.mapFeatureType =
                String(
                    feature.feature_type
                    || ''
                );

            const siteDetails =
                feature.site_details
                || {};

            const isCampingSite =
                feature.feature_type
                === 'camping_site';

            const siteCode =
                String(
                    siteDetails.site_code
                    || ''
                ).trim();

            const title =
                document.createElement(
                    'strong'
                );

            title.textContent =
                String(
                    feature.label
                    || (
                        isCampingSite
                        && siteCode !== ''
                            ? `Site ${siteCode}`
                            : featureTypeLabels[
                                feature.feature_type
                            ]
                    )
                    || 'Mapped area'
                );

            const type =
                document.createElement(
                    'span'
                );

            const siteType =
                siteTypeLabels[
                    siteDetails.site_type
                ] || '';

            type.textContent =
                [
                    featureTypeLabels[
                        feature.feature_type
                    ]
                    || 'Mapped area',
                    siteType
                ]
                    .filter(Boolean)
                    .join(' · ');

            wrapper.append(
                title,
                type
            );
            if (feature.feature_type === 'facility_area' && feature.facility_kind) {
                const kind = document.createElement('span');
                kind.textContent = String(feature.facility_kind_label || 'Resource');
                wrapper.append(kind);
            }

            const meta =
                document.createElement(
                    'div'
                );

            meta.className =
                'place-map-popup-meta';

            const appendMeta =
                (label) => {
                    const text =
                        String(
                            label
                            || ''
                        ).trim();

                    if (text === '') {
                        return;
                    }

                    const row =
                        document.createElement(
                            'span'
                        );

                    row.textContent =
                        text;

                    meta.append(
                        row
                    );
                };

            const details =
                feature.area_details
                || {};

            if (isCampingSite) {
                const parentLabel =
                    String(
                        siteDetails
                            .parent_area_label
                        || ''
                    ).trim();

                if (parentLabel !== '') {
                    appendMeta(
                        `Inside ${parentLabel}`
                    );
                }

                const siteClassName =
                    String(
                        siteDetails
                            .site_class_name
                        || ''
                    ).trim();

                if (siteClassName !== '') {
                    appendMeta(
                        `Pricing class: ${siteClassName}`
                    );
                }

                appendMeta(
                    siteParkingStyleLabels[
                        siteDetails
                            .parking_style
                    ] || ''
                );

                appendMeta(
                    siteHookupLabels[
                        siteDetails
                            .hookup_status
                    ] || ''
                );

                appendMeta(
                    siteAccessibleLabels[
                        siteDetails
                            .accessible_status
                    ] || ''
                );

            } else {
                appendMeta(
                    areaUseLabels[
                        details.area_use
                    ] || ''
                );

                appendMeta(
                    feeStatusLabels[
                        details.fee_status
                    ] || ''
                );

                appendMeta(
                    overnightStatusLabels[
                        details
                            .overnight_status
                    ] || ''
                );

                const siteClasses =
                    Array.isArray(
                        feature.site_classes
                    )
                        ? feature.site_classes
                        : [];

                if (siteClasses.length > 0) {
                    appendMeta(
                        `${siteClasses.length} site pricing class${siteClasses.length === 1 ? '' : 'es'}`
                    );
                }
            }

            if (meta.childElementCount > 0) {
                wrapper.append(
                    meta
                );
            }

            if (feature.pricing_summary) {
                const price = document.createElement('span');
                price.className = 'place-map-popup-rate-summary';
                price.textContent = feature.pricing_summary;
                wrapper.append(price);
            }

            const ownRateSummary =
                feature
                    .effective_rate_summary
                || feature.rate_summary
                || {};

            const rateSummary =
                Number(
                    ownRateSummary.count
                    || 0
                ) > 0
                    ? ownRateSummary
                    : (
                        feature
                            .site_class_rate_summary
                        || ownRateSummary
                    );

            const rateCount =
                Number(
                    rateSummary.count
                    || 0
                );

            const minRate =
                Number(
                    rateSummary.minimum
                );

            const maxRate =
                Number(
                    rateSummary.maximum
                );

            if (
                rateCount > 0
                && Number.isFinite(minRate)
            ) {
                const summary =
                    document.createElement(
                        'span'
                    );

                summary.className =
                    'place-map-popup-rate-summary';

                if (
                    Number.isFinite(maxRate)
                    && Math.abs(
                        maxRate - minRate
                    ) > 0.004
                ) {
                    summary.textContent =
                        `${formatCurrency(
                            minRate
                        )}–${formatCurrency(
                            maxRate
                        )} / night`;
                } else {
                    summary.textContent =
                        `${formatCurrency(
                            minRate
                        )} / night`;
                }

                wrapper.append(
                    summary
                );
            }

            const effectiveRates =
                Array.isArray(
                    feature.effective_rates
                )
                    ? feature.effective_rates
                    : [];

            if (effectiveRates.length > 0) {
                const localRateTypes =
                    new Set(
                        (
                            Array.isArray(
                                feature.rates
                            )
                                ? feature.rates
                                : []
                        )
                            .map(
                                (rate) =>
                                    String(
                                        rate.rate_type
                                        || ''
                                    )
                            )
                    );

                const rateList =
                    document.createElement(
                        'div'
                    );

                rateList.className =
                    'place-map-popup-rate-list';

                effectiveRates
                    .slice(0, 8)
                    .forEach(
                        (rate) => {
                            const row =
                                document.createElement(
                                    'div'
                                );

                            row.className =
                                'place-map-popup-rate';

                            const label =
                                document.createElement(
                                    'span'
                                );

                            const customLabel =
                                String(
                                    rate.label
                                    || ''
                                ).trim();

                            const rateType =
                                String(
                                    rate.rate_type
                                    || ''
                                );

                            label.textContent =
                                customLabel
                                || rateTypeLabels[
                                    rateType
                                ]
                                || 'Rate';

                            const amount =
                                document.createElement(
                                    'strong'
                                );

                            amount.textContent =
                                `${formatCurrency(
                                    rate.amount,
                                    rate.currency
                                )}/night`;

                            row.append(
                                label,
                                amount
                            );

                            const notes = [];

                            const season =
                                formatSeason(
                                    rate.season_start,
                                    rate.season_end
                                );

                            if (season !== '') {
                                notes.push(
                                    season
                                );
                            }

                            if (isCampingSite) {
                                const source =
                                    String(
                                        rate.inheritance_source
                                        || ''
                                    );

                                const sourceLabel =
                                    String(
                                        rate.inheritance_label
                                        || ''
                                    ).trim();

                                if (
                                    source === 'site_class'
                                ) {
                                    notes.push(
                                        sourceLabel !== ''
                                            ? `${sourceLabel} rate`
                                            : 'Pricing-class rate'
                                    );

                                } else if (
                                    source === 'camping_area'
                                ) {
                                    notes.push(
                                        'Campground rate'
                                    );

                                } else if (
                                    source === ''
                                    && !localRateTypes
                                        .has(rateType)
                                ) {
                                    notes.push(
                                        'Inherited rate'
                                    );
                                }
                            }

                            const rateNotes =
                                String(
                                    rate.notes
                                    || ''
                                ).trim();

                            if (rateNotes !== '') {
                                notes.push(
                                    rateNotes
                                );
                            }

                            if (notes.length > 0) {
                                const small =
                                    document.createElement(
                                        'small'
                                    );

                                small.textContent =
                                    notes.join(' · ');

                                row.append(
                                    small
                                );
                            }

                            rateList.append(
                                row
                            );
                        }
                    );

                wrapper.append(
                    rateList
                );
            }

            return wrapper;
        };

    const syncMappedAreaControls =
        (features) => {
            const legend =
                mapCard
                    ?.querySelector(
                        '[data-place-map-area-legend]'
                    );

            if (!legend) {
                return;
            }

            const types =
                new Set(
                    features.map(
                        (feature) =>
                            String(
                                feature.feature_type
                                || ''
                            )
                    )
                );

            let visibleCount = 0;

            legend
                .querySelectorAll(
                    '[data-map-feature-toggle]'
                )
                .forEach((button) => {
                    const type =
                        String(
                            button.dataset
                                .mapFeatureToggle
                            || ''
                        );

                    const visible =
                        types.has(type);

                    button.hidden =
                        !visible;

                    if (visible) {
                        button.setAttribute(
                            'aria-pressed',
                            'true'
                        );

                        visibleCount++;
                    }
                });

            const fitButton =
                legend.querySelector(
                    '[data-fit-mapped-areas]'
                );

            if (fitButton) {
                fitButton.hidden =
                    visibleCount === 0;
            }

            legend.hidden =
                visibleCount === 0;
        };

    const fitMappedAreas = () => {
        if (
            !mappedAreaAllBounds
            || !mappedAreaAllBounds.isValid()
        ) {
            return;
        }

        map.fitBounds(
            mappedAreaAllBounds,
            {
                padding:
                    [36, 36],

                maxZoom:
                    Math.min(
                        18,
                        maxZoom
                    )
            }
        );
    };

    const setMappedAreaTypeVisible =
        (
            type,
            visible
        ) => {
            const group =
                mappedAreaGroups.get(
                    type
                );

            if (!group) {
                return;
            }

            if (visible) {
                if (!map.hasLayer(group)) {
                    group.addTo(map);
                }
            } else if (map.hasLayer(group)) {
                map.removeLayer(group);
            }

            const button =
                mapCard
                    ?.querySelector(
                        `[data-map-feature-toggle="${CSS.escape(type)}"]`
                    );

            if (button) {
                button.setAttribute(
                    'aria-pressed',
                    visible
                        ? 'true'
                        : 'false'
                );
            }

        };

    mapCard
        ?.querySelectorAll(
            '[data-map-feature-toggle]'
        )
        .forEach((button) => {
            button.addEventListener(
                'click',
                () => {
                    const type =
                        String(
                            button.dataset
                                .mapFeatureToggle
                            || ''
                        );

                    const visible =
                        button.getAttribute(
                            'aria-pressed'
                        ) !== 'true';

                    setMappedAreaTypeVisible(
                        type,
                        visible
                    );
                }
            );
        });

    mapCard
        ?.querySelector(
            '[data-fit-mapped-areas]'
        )
        ?.addEventListener(
            'click',
            fitMappedAreas
        );

    const loadMappedAreas =
        async () => {
            if (!hasExactCoordinates) return;

            // Linked Facility markers are projected from the authorized
            // Place's canonical Resource records, not duplicated map features.
            const linked = Array.from(mapCard?.querySelectorAll('template[data-linked-facility-point]') || [])
                .filter(template => template.dataset.latitude !== '' && template.dataset.longitude !== ''
                    && Number.isFinite(Number(template.dataset.latitude))
                    && Number.isFinite(Number(template.dataset.longitude)))
                .map(template => ({
                    id: 'resource:' + template.dataset.facilityId,
                    feature_type: 'facility_area',
                    label: template.dataset.name,
                    geometry: {type: 'Point', coordinates: [
                        Number(template.dataset.longitude), Number(template.dataset.latitude)
                    ]},
                    resource_type: template.dataset.resourceType,
                    marker_service_type: template.dataset.markerService,
                    linkedFacilityTemplate: template
                }));
            let legacy = [];
            if (mappedAreasApi !== '') {
                try {
                    const url = new URL(mappedAreasApi, window.location.href);
                    const params = new URLSearchParams(window.location.search);
                    const season = params.get('season');
                    const date = params.get('season_date');
                    if (date && /^\d{4}-\d{2}-\d{2}$/.test(date)) url.searchParams.set('season_date', date);
                    if (season && /^\d+$/.test(season)) url.searchParams.set('season', season);
                    const response = await requestFetch(url, {credentials: 'same-origin', headers: {Accept: 'application/json'}});
                    if (response.ok) {
                        const payload = await response.json();
                        if (scope?.signal.aborted) return;
                        if (payload?.ok === true && Array.isArray(payload.features)) legacy = payload.features;
                    }
                } catch (error) {
                    if (scope?.signal.aborted) return;
                    console.error('Llama Scout mapped area request error:', error);
                }
            }

            try {
                const features = [...legacy, ...linked].filter(feature =>
                    feature && feature.geometry
                    && feature.feature_type !== 'camping_area'
                    && feature.feature_type !== 'parking_area');

                syncMappedAreaControls(
                    features
                );

                if (
                    features.length === 0
                ) {
                    return;
                }

                mappedAreaAllBounds =
                    L.latLngBounds([]);

                features.forEach(
                    (feature) => {
                        const type =
                            String(
                                feature.feature_type
                                || ''
                            );

                        if (
                            !mappedAreaGroups.has(
                                type
                            )
                        ) {
                            mappedAreaGroups.set(
                                type,
                                L.featureGroup()
                            );
                        }

                        const group =
                            mappedAreaGroups.get(
                                type
                            );

                        const layer =
                            L.geoJSON(
                                feature.geometry,
                                {
                                    pointToLayer: (_, latlng) => L.marker(latlng, {
                                        icon: window.LlamaScoutMarkers.featureIcon(L, feature, markerRecord),
                                        title: String(feature.label || ''),
                                    }),
                                    style: {
                                        className:
                                            featureClass(
                                                type
                                            )
                                    },

                                    onEachFeature:
                                        (
                                            geoFeature,
                                            featureLayer
                                        ) => {
                                            if (type === 'camping_site' && featureLayer instanceof L.Marker) {
                                                bindSiteNumber(featureLayer, feature.site_details?.site_code);
                                            }
                                            featureLayer
                                                .bindPopup(
                                                    createFeaturePopup(
                                                        feature
                                                    )
                                                );
                                        }
                                }
                            );

                        layer.addTo(
                            group
                        );

                        const bounds =
                            layer.getBounds();

                        if (
                            bounds.isValid()
                        ) {
                            mappedAreaAllBounds
                                .extend(bounds);
                        }
                    }
                );

                mappedAreaGroups
                    .forEach(
                        (group) => {
                            group.addTo(map);
                        }
                    );

                if (!scope?.restoringView) fitMappedAreas();

            } catch (error) {
                console.error(
                    'Llama Scout mapped area error:',
                    error
                );
            }
        };

    loadMappedAreas();


    window.requestAnimationFrame(
        () => {
            map.invalidateSize(
                false
            );
        }
    );
    };
    window.LlamaScoutSeasonScope?.register?.('place-map.js', initialize);
    initialize();
})();
