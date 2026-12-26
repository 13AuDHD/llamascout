(() => {
    'use strict';

    const mapElement = document.getElementById('llama-map');

    if (!mapElement || typeof L === 'undefined') {
        return;
    }

    const mapCard = mapElement.closest('.map-card');
    const initialMemberAccess = mapCard?.dataset.mapMember === '1';

    const controls = {
        search: document.getElementById('map-search'),
        saved: document.getElementById('map-saved-toggle'),
        toggle: document.getElementById('map-filter-toggle'),
        panel: document.getElementById('map-filter-panel'),
        count: document.getElementById('map-filter-count'),
        clear: document.getElementById('map-clear'),
        fit: document.getElementById('map-fit-results'),
        status: document.getElementById('map-status'),
        results: document.getElementById('place-results'),
        placeSummary: document.getElementById('place-results-summary'),
        placeSection: document.getElementById('place-results-section'),
        resourceResults: document.getElementById('resource-results'),
        resourceSection: document.getElementById('resource-results-section'),
        empty: document.getElementById('map-empty'),
        layerControl: document.getElementById('map-layer-control'),

        state: document.getElementById('filter-state'),
        county: document.getElementById('filter-county'),
        city: document.getElementById('filter-city'),
        type: document.getElementById('filter-type'),
        landManager: document.getElementById('filter-land-manager'),
        landType: document.getElementById('filter-land-type'),
        elevationMax: document.getElementById('filter-elevation-max'),
        amenity: document.getElementById('filter-amenity')
    };

    // Closure filters are opt-in. Closed locations remain visible by default.
    const openOnlyFilter = document.createElement('label');
    openOnlyFilter.className = 'map-open-only-filter';
    openOnlyFilter.innerHTML = `
        <span>Show Open Places Only</span>
        <input type="checkbox" role="switch" aria-label="Show Open Places Only">
        <span class="map-open-only-track" aria-hidden="true"></span>
    `;
    const openOnlySwitch = openOnlyFilter.querySelector('input');
    controls.panel?.appendChild(openOnlyFilter);

    const isClosedPlace = (place) =>
        place?.is_closed === true || place?.is_closed === 1 ||
        place?.is_closed === '1';

    const amenityLabels = {
        toilets: 'Toilets',
        potable_water: 'Potable water',
        trash: 'Trash',
        fire_ring: 'Fire ring',
        picnic_table: 'Picnic table',
        bear_box: 'Bear box',
        showers: 'Showers',
        electricity: 'Electricity',
        dump_station: 'Dump station'
    };

    const savedRequested = new URLSearchParams(window.location.search).get('saved') === '1';
    let savedOnly = !!controls.saved && savedRequested;
    let normalView = null;
    const isSavedPlace = place => place?.is_saved === true;
    controls.saved?.setAttribute('aria-pressed', String(savedOnly));

    let places = [];
    let filteredPlaces = [];
    let visiblePlaces = [];
    let resources = [];
    let filteredResources = [];
    let visibleResources = [];
    let markers = [];
    let markerByPlace = new Map();
    let placeClusterMarkers = new Map();
    let placeMode = 'pins';
    let markerByResource = new Map();
    let memberMapAccess = initialMemberAccess;
    let activeTileLayer = null;
    let searchRenderTimer = null;
    let userLocationMarker = null;

    const MAP_MAX_ZOOM = 20;
    const preferences = window.LlamaMapPreferences;
    const placeClusters = window.LlamaPlaceClusters;
    let storage = null;
    try { storage = window.localStorage; } catch (_) { /* browser blocked storage */ }
    let selectedLayer = preferences.readLayer(storage);
    const savedView = preferences.readView(storage);
    const initialView = preferences.initialView(savedView, {
        lat: Number(mapElement.dataset.mapInitialLat),
        lng: Number(mapElement.dataset.mapInitialLng)
    });
    let resourceFilters = preferences.readFilters(storage);
    let placeFilters = preferences.readPlaceFilters(storage);
    let statusFilters = preferences.readStatusFilters(storage);
    const layerToolbar = document.querySelector('[data-map-layer-toolbar]');
    let activeLayerGroup = null;
    const layerCatalogs = {places: preferences.placeGroups, resources: preferences.groups, status: preferences.statusGroups};
    const selectedLayerFilters = group => group === 'places' ? placeFilters : group === 'status' ? statusFilters : resourceFilters;
    function syncOpenOnly() {
        if (openOnlySwitch) openOnlySwitch.checked = statusFilters.includes('open')
            && !statusFilters.includes('closed') && !statusFilters.includes('seasonal');
    }
    syncOpenOnly();
    const filterButtons = [...document.querySelectorAll('[data-resource-filter]')];
    const showAllResources = document.querySelector('[data-resource-show-all]');
    const hideAllResources = document.querySelector('[data-resource-hide-all]');
    let resourceClusters = [];
    let resourceMode = 'hidden';
    let resourceTruncated = false;
    let resourceCount = 0;
    let resourceRequest = null;
    let resourceRequestId = 0;
    let resourceTimer = null;
    let resourceStatus = '';
    let clusterMarkers = [];
    let placesLoaded = false;
    let viewTouched = false;

    const map = L.map(mapElement, {
        maxZoom: MAP_MAX_ZOOM,
        zoomControl: false
    }).setView([initialView.lat, initialView.lng], initialView.zoom);

    // OSM-derived Scout overlays remain visible independently of the basemap.
    // Register the data credit on the map, not on a replaceable tile layer.
    const osmDataCredit = '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap contributors</a>';
    map.attributionControl.addAttribution(osmDataCredit);

    function rememberView() {
        if (savedOnly) return; // Do not overwrite the normal exploration viewport.
        const center = map.getCenter();
        preferences.saveView(storage, {lat: center.lat, lng: center.lng, zoom: map.getZoom()});
    }
    map.on('moveend', () => {
        viewTouched = true;
        rememberView();
    });
    window.addEventListener('pagehide', () => {
        if (viewTouched || savedView || initialView.zoom === 10) rememberView();
    });

    window.LlamaScoutMap = Object.freeze({
        map,
        mapElement
    });

    /*
     * Keep the map controls together above the floating display panel.
     * The locate control is added after zoom so Leaflet stacks it above
     * the zoom buttons in a bottom-positioned control corner.
     */
    L.control.zoom({
        position: 'bottomright'
    }).addTo(map);

    const locateControl = L.control({
        position: 'bottomright'
    });

    locateControl.onAdd = () => {
        const container = L.DomUtil.create(
            'div',
            'map-locate-control'
        );

        const button = L.DomUtil.create(
            'button',
            'map-locate-button',
            container
        );

        button.type = 'button';
        button.title = 'Show my location';
        button.setAttribute('aria-label', 'Show my location');
        button.innerHTML =
            '<span class="map-locate-icon" aria-hidden="true"></span>';

        const status = L.DomUtil.create(
            'span',
            'visually-hidden',
            container
        );

        status.setAttribute('role', 'status');
        status.setAttribute('aria-live', 'polite');

        L.DomEvent.disableClickPropagation(container);
        L.DomEvent.disableScrollPropagation(container);

        L.DomEvent.on(button, 'click', () => {
            if (!navigator.geolocation) {
                status.textContent =
                    'Location is not available in this browser.';
                button.classList.add('is-error');
                return;
            }

            button.classList.remove('is-error');
            button.classList.add('is-locating');
            button.setAttribute('aria-busy', 'true');
            status.textContent = 'Finding your location.';

            navigator.geolocation.getCurrentPosition(
                (position) => {
                    const latitude =
                        Number(position.coords.latitude);
                    const longitude =
                        Number(position.coords.longitude);

                    button.classList.remove('is-locating');
                    button.removeAttribute('aria-busy');

                    if (
                        !Number.isFinite(latitude) ||
                        !Number.isFinite(longitude)
                    ) {
                        button.classList.add('is-error');
                        status.textContent =
                            'Your location could not be determined.';
                        return;
                    }

                    const coordinates = [latitude, longitude];

                    if (userLocationMarker) {
                        userLocationMarker.setLatLng(coordinates);
                    } else {
                        userLocationMarker = L.marker(
                            coordinates,
                            {
                                icon: L.divIcon({
                                    className: 'map-user-location-shell',
                                    html: '<span class="map-user-location-dot"></span>',
                                    iconSize: [24, 24],
                                    iconAnchor: [12, 12]
                                }),
                                interactive: false,
                                keyboard: false
                            }
                        ).addTo(map);
                    }

                    const targetZoom = Math.min(
                        map.getMaxZoom(),
                        15
                    );

                    const reduceMotion =
                        document.documentElement.dataset.reducedMotion === 'true' ||
                        window.matchMedia?.(
                            '(prefers-reduced-motion: reduce)'
                        ).matches === true;

                    map.setView(
                        coordinates,
                        targetZoom,
                        {
                            animate: !reduceMotion
                        }
                    );

                    status.textContent = 'Your location is shown on the map.';
                },
                (error) => {
                    button.classList.remove('is-locating');
                    button.classList.add('is-error');
                    button.removeAttribute('aria-busy');

                    status.textContent =
                        error?.code === 1
                            ? 'Location permission was not granted.'
                            : 'Your location could not be determined.';
                },
                {
                    enableHighAccuracy: true,
                    timeout: 12000,
                    maximumAge: 60000
                }
            );
        });

        return container;
    };

    locateControl.addTo(map);


    const tileSources = {
        public: {
            url: 'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',
            options: {
                maxNativeZoom: 19,
                maxZoom: MAP_MAX_ZOOM,
                attribution:
                    osmDataCredit
            }
        },

        light: {
            url: '',
            options: {
                maxNativeZoom: 20,
                maxZoom: MAP_MAX_ZOOM,
                attribution:
                    '&copy; <a href="https://www.geoapify.com/">Geoapify</a>'
            }
        },

        street: {
            url: 'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',
            options: {
                maxNativeZoom: 19,
                maxZoom: MAP_MAX_ZOOM,
                attribution:
                    osmDataCredit
            }
        },

        terrain: {
            url: 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Topo_Map/MapServer/tile/{z}/{y}/{x}',
            options: {
                maxNativeZoom: 19,
                maxZoom: MAP_MAX_ZOOM,
                attribution:
                    'Tiles &copy; Esri and contributors'
            }
        },

        topo: {
            url: 'https://{s}.tile.opentopomap.org/{z}/{x}/{y}.png',
            options: {
                maxNativeZoom: 17,
                maxZoom: MAP_MAX_ZOOM,
                attribution:
                    'Elevation data: SRTM | Map style &copy; <a href="https://opentopomap.org">OpenTopoMap</a>'
            }
        },

        dark: {
            url: '',
            options: {
                maxNativeZoom: 20,
                maxZoom: MAP_MAX_ZOOM,
                attribution:
                    '&copy; <a href="https://www.geoapify.com/">Geoapify</a>'
            }
        },

        satellite: {
            url: 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',
            options: {
                maxNativeZoom: 19,
                maxZoom: MAP_MAX_ZOOM,
                attribution:
                    'Tiles &copy; Esri and imagery contributors'
            }
        }
    };


    const getStoredTheme = () => {
        try {
            return localStorage.getItem('llama-theme') || 'system';
        } catch (error) {
            return 'system';
        }
    };


    const systemPrefersDark = () =>
        window.matchMedia?.('(prefers-color-scheme: dark)').matches === true;


    const resolvedTheme = () => {
        const stored = getStoredTheme();

        if (stored === 'dark') {
            return 'dark';
        }

        if (stored === 'light') {
            return 'light';
        }

        const documentTheme = document.documentElement.dataset.theme;

        if (documentTheme === 'dark' || documentTheme === 'light') {
            return documentTheme;
        }

        return systemPrefersDark() ? 'dark' : 'light';
    };


    const layerKeyForSelection = (selection) => {
        if (!memberMapAccess) {
            return 'public';
        }

        if (selection === 'auto') {
            const automatic =
                resolvedTheme() === 'dark' ? 'dark' : 'light';

            return tileSources[automatic]?.url
                ? automatic
                : 'street';
        }

        if (
            (selection === 'light' || selection === 'dark') &&
            !tileSources[selection]?.url
        ) {
            return 'street';
        }

        return tileSources[selection] ? selection : 'street';
    };


    const setActiveLayerButton = () => {
        controls.layerControl
            ?.querySelectorAll('[data-map-layer]')
            .forEach((button) => {
                const active = button.dataset.mapLayer === selectedLayer;

                button.classList.toggle('is-active', active);
                button.setAttribute('aria-pressed', active ? 'true' : 'false');
            });
    };

    const applyTileLayer = () => {
        const key = layerKeyForSelection(selectedLayer);
        const source = tileSources[key];

        if (!source) {
            return;
        }

        if (activeTileLayer) {
            map.removeLayer(activeTileLayer);
        }

        activeTileLayer = L.tileLayer(source.url, source.options);
        activeTileLayer.addTo(map);
        setActiveLayerButton();
    };


    let contributorPlaceAccess = false;

    const syncMapAccess = (hasAccess, hasContributorAccess = false) => {
        memberMapAccess = hasAccess === true;
        contributorPlaceAccess = hasContributorAccess === true;

        map.setMaxZoom(MAP_MAX_ZOOM);


        if (controls.layerControl) {
            controls.layerControl.hidden = !memberMapAccess;
        }

        // Public access uses the public tiles without discarding an explicit preference.
        applyTileLayer();
    };


    applyTileLayer();


    controls.layerControl
        ?.querySelectorAll('[data-map-layer]')
        .forEach((button) => {
            button.addEventListener('click', () => {
                if (!memberMapAccess) {
                    return;
                }

                selectedLayer = button.dataset.mapLayer || 'auto';
                preferences.saveLayer(storage, selectedLayer);
                applyTileLayer();
            });
        });


    window.addEventListener('pageshow', (event) => {
        if (!event.persisted) return;
        const rememberedLayer = preferences.readLayer(storage);
        if (rememberedLayer !== selectedLayer) {
            selectedLayer = rememberedLayer;
            applyTileLayer();
        }
    });

    const themeObserver = new MutationObserver(() => {
        if (memberMapAccess && selectedLayer === 'auto') {
            applyTileLayer();
        }
    });

    themeObserver.observe(document.documentElement, {
        attributes: true,
        attributeFilter: ['data-theme']
    });

    const colorSchemeQuery =
        window.matchMedia?.('(prefers-color-scheme: dark)');

    const handleSystemThemeChange = () => {
        if (
            memberMapAccess &&
            selectedLayer === 'auto' &&
            getStoredTheme() === 'system'
        ) {
            applyTileLayer();
        }
    };

    if (colorSchemeQuery?.addEventListener) {
        colorSchemeQuery.addEventListener('change', handleSystemThemeChange);
    } else if (colorSchemeQuery?.addListener) {
        colorSchemeQuery.addListener(handleSystemThemeChange);
    }


    const escapeHtml = (value) => {
        const div = document.createElement('div');
        div.textContent = String(value ?? '');
        return div.innerHTML;
    };


    const normalize = (value) =>
        String(value ?? '').trim().toLowerCase();


    const formatLabel = (value) =>
        String(value ?? '')
            .replaceAll('_', ' ')
            .replaceAll('-', ' ')
            .replace(/\b\w/g, (letter) => letter.toUpperCase());


    const imageUrl = (value) => {
        const src = String(value ?? '').trim();

        if (!src) {
            return '';
        }

        if (/^https?:\/\//i.test(src)) {
            return src;
        }

        return '/' + src.replace(/^\/+/, '');
    };


    const placeUrl = (place) =>
        '/place.php?slug=' +
        encodeURIComponent(String(place.slug || ''));


    const resourceUrl = (resource) =>
        '/resource.php?slug=' +
        encodeURIComponent(String(resource?.slug || ''));


    const locationLabel = (place) =>
        [place.city, place.state].filter(Boolean).join(', ');


    const resourceLocationLabel = (resource) =>
        [
            resource.city,
            resource.state_region
        ].filter(Boolean).join(', ');


    const resourceCoordinates = (resource) => {
        const latitude = Number(resource?.latitude);
        const longitude = Number(resource?.longitude);

        if (
            !Number.isFinite(latitude)
            || !Number.isFinite(longitude)
            || latitude < -90
            || latitude > 90
            || longitude < -180
            || longitude > 180
            || (latitude === 0 && longitude === 0)
        ) {
            return null;
        }

        // Use the same world copy as the viewport, including across the dateline.
        const center = map.getCenter().lng;
        return [latitude, longitude + 360 * Math.round((center - longitude) / 360)];
    };


    const resourceTypeClass = (resource) => {
        const type =
            String(
                resource?.resource_type
                || 'other'
            )
                .trim()
                .toLowerCase()
                .replace(/[^a-z0-9_-]+/g, '-');

        return 'is-' + (type || 'other');
    };


    const resourceMarkerServiceClass = (resource) => {
        const fallbackService =
            resourceServices(resource)[0]?.service_type
            || 'other';

        const serviceType =
            String(
                preferences.matchingService(resource, resourceFilters)
                || resource?.marker_service_type
                || fallbackService
            )
                .trim()
                .toLowerCase()
                .replace(/[^a-z0-9_-]+/g, '-');

        return 'is-service-' + (serviceType || 'other');
    };

    const resourceServices = (resource) =>
        Array.isArray(resource?.services)
            ? resource.services.filter(
                (service) =>
                    service
                    && typeof service === 'object'
                    && String(
                        service.service_type_label
                        || service.service_type
                        || ''
                    ).trim() !== ''
            )
            : [];


    const resourceMatches = (resource) => {
        if (savedOnly) return false;
        if (!preferences.matchingService(resource, resourceFilters)) return false;
        return true; // Search is applied by the viewport query before its result cap.
    };


    const isFeaturedPlace = (place) =>
        String(place?.status || '').toLowerCase() === 'featured' ||
        place?.is_featured === true ||
        place?.is_featured === 1 ||
        place?.is_featured === '1';


    const campingFeeStatus = (place) => {
        const status = String(place?.camping_fee_status ?? 'unknown')
            .trim()
            .toLowerCase();

        return status === 'paid' || status === 'mixed'
            ? status
            : 'unknown';
    };


    const activePartner = (place) => {
        const partner = place?.map_partner;
        return partner && Number(partner.id) > 0 ? partner : null;
    };

    const isAffiliatePlace = (place) =>
        activePartner(place)?.relationship === 'affiliate';

    // Partner colors are installed in a stylesheet, not in element style attributes.
    const partnerStyles = document.createElement('style');
    partnerStyles.id = 'llama-map-partner-colors';
    document.head.appendChild(partnerStyles);
    const styledPartners = new Set();
    const safeColor = (value) => /^#[0-9A-Fa-f]{6}$/.test(String(value || ''))
        ? String(value) : null;

    const registerPartnerStyles = (partner) => {
        if (!partner || styledPartners.has(Number(partner.id))) return;
        const id = Number(partner.id);
        if (!Number.isSafeInteger(id) || id < 1) return;
        styledPartners.add(id);
        const primary = safeColor(partner.primary_color) || '#FBD318';
        const accent = safeColor(partner.accent_color) || '#CC2027';
        const sheet = partnerStyles.sheet;
        if (!sheet) return;
        sheet.insertRule(`.map-place-card.map-partner-${id} { --map-partner-primary: ${primary}; --map-partner-accent: ${accent}; }`, sheet.cssRules.length);
    };

    const markerIcon = (place) =>
        window.LlamaScoutMarkers.icon(L, 'place', place, {
            className: 'map-place-marker-shell',
        });


    // Null/blank coordinates must not become 0,0 through Number().
    // The server returns stored coordinates only for visible Places.
    const placeCoordinates = placeClusters.coordinates;

    const viewportBounds = (padding = 0) => {
        const bounds = map.getBounds().pad(padding);
        return [bounds.getSouth(),bounds.getWest(),bounds.getNorth(),bounds.getEast()];
    };
    const mapPoint = point => [point[0],placeClusters.unwrapNear(point[1],map.getCenter().lng)];

    const activeFilterCount = () => {
        let count = savedOnly ? 1 : 0;
        if (placeFilters.length !== Object.keys(preferences.placeGroups).length) count++;
        if (statusFilters.length !== Object.keys(preferences.statusGroups).length) count++;

        [
            controls.state,
            controls.county,
            controls.city,
            controls.type,
            controls.landManager,
            controls.landType,
            controls.elevationMax,
            controls.amenity
        ].forEach((element) => {
            if (element?.value) {
                count++;
            }
        });

        if (controls.search?.value.trim()) {
            count++;
        }

        return count;
    };


    const updateFilterCount = () => {
        const count = activeFilterCount();

        if (controls.count) {
            controls.count.textContent = String(count);
            controls.count.hidden = count === 0;
        }

        if (controls.clear) {
            controls.clear.hidden = count === 0;
        }
    };


    const uniqueSorted = (field) =>
        [...new Set(
            places
                .map((place) => String(place[field] || '').trim())
                .filter(Boolean)
        )].sort((a, b) => a.localeCompare(b));


    const populateSelect = (element, values) => {
        if (!element) {
            return;
        }

        const current = element.value;

        while (element.options.length > 1) {
            element.remove(1);
        }

        values.forEach((value) => {
            const option = document.createElement('option');
            option.value = value;
            option.textContent = formatLabel(value);
            element.appendChild(option);
        });

        if ([...element.options].some((option) => option.value === current)) {
            element.value = current;
        }
    };


    const populateFilters = () => {
        populateSelect(controls.state, uniqueSorted('state'));
        populateSelect(controls.county, uniqueSorted('county'));
        populateSelect(controls.city, uniqueSorted('city'));
        populateSelect(controls.type, uniqueSorted('type'));
        populateSelect(controls.landManager, uniqueSorted('land_manager'));
        populateSelect(controls.landType, uniqueSorted('land_type'));
    };


    const matches = (place) => {
        if (savedOnly && !isSavedPlace(place)) return false;
        if (!preferences.matchesPlaceGroup(place, placeFilters) || !preferences.matchesStatus(place, statusFilters)) return false;
        if (openOnlySwitch?.checked && isClosedPlace(place)) {
            return false;
        }
        const search = normalize(controls.search?.value);
        const selectedAmenity = controls.amenity?.value || '';
        const maxElevation = Number(controls.elevationMax?.value || 0);

        const exactFilters = [
            ['state', controls.state?.value],
            ['county', controls.county?.value],
            ['city', controls.city?.value],
            ['type', controls.type?.value],
            ['land_manager', controls.landManager?.value],
            ['land_type', controls.landType?.value]
        ];

        for (const [field, selected] of exactFilters) {
            if (selected && String(place[field] || '') !== selected) {
                return false;
            }
        }

        if (
            maxElevation > 0 &&
            Number(place.elevation_feet || 0) > maxElevation
        ) {
            return false;
        }

        if (
            selectedAmenity &&
            Number(place.amenities?.[selectedAmenity] || 0) !== 1
        ) {
            return false;
        }

        if (!search) {
            return true;
        }

        const searchable = [
            place.name,
            place.type,
            place.city,
            place.county,
            place.state,
            place.region,
            place.land_manager,
            place.land_type
        ]
            .filter(Boolean)
            .join(' ')
            .toLowerCase();

        return searchable.includes(search);
    };


    const fitVisiblePlaces = () => {
        const bounds = [
            ...filteredPlaces
                .map(placeCoordinates)
                .filter(Boolean)
                .map(mapPoint),
            ...filteredResources
                .map(resourceCoordinates)
                .filter(Boolean)
        ];

        const fitMaxZoom = 16;

        if (bounds.length > 1) {
            map.fitBounds(bounds, {
                padding: [42, 42],
                maxZoom: fitMaxZoom
            });
        } else if (bounds.length === 1) {
            map.setView(
                bounds[0],
                16
            );
        }
    };


    const popupHtml = (place) => {
        const location =
            locationLabel(place);

        const image =
            imageUrl(
                place.featured_image
            );

        return `
            <article class="map-popup map-popup-card">
                <span
                    class="map-popup-media"
                    aria-hidden="true"
                >
                    ${
                        image
                            ? `
                                <img
                                    src="${escapeHtml(image)}"
                                    alt=""
                                    loading="lazy"
                                >
                            `
                            : `
                                <span class="map-popup-fallback">
                                    <i
                                        class="llama-icon-mask"
                                        style="--llama-icon-mask:url('/assets/icons/mountain.svg')"
                                    ></i>
                                </span>
                            `
                    }
                </span>

                <span
                    class="map-popup-shade"
                    aria-hidden="true"
                ></span>

                <div class="map-popup-content">
                    <span class="map-popup-type">
                        ${escapeHtml(formatLabel(place.type))}
                    </span>

                    <strong>${escapeHtml(place.name)}</strong>
                    ${place.pricing_summary ? `<span class="map-popup-location">${escapeHtml(place.pricing_summary)}</span>` : ''}
                    ${window.LlamaScoutMarkers.statusLabels(place).length
                        ? '<span class="map-popup-location llama-marker-status-labels">' + escapeHtml(window.LlamaScoutMarkers.statusLabels(place).join(' · ')) + '</span>'
                        : ''}

                    ${
                        location
                            ? `
                                <span class="map-popup-location">
                                    <i
                                        class="llama-icon-mask"
                                        style="--llama-icon-mask:url('/assets/icons/map-pin.svg')"
                                        aria-hidden="true"
                                    ></i>
                                    ${escapeHtml(location)}
                                </span>
                            `
                            : ''
                    }

                    <a
                        class="map-popup-action"
                        href="${placeUrl(place)}"
                    >
                        View Place
                    </a>
                </div>
            </article>
        `;
    };


    const resourcePopupHtml = (resource) => {
        const location =
            resourceLocationLabel(resource);

        const services =
            resourceServices(resource)
                .slice(0, 5);

        const image =
            imageUrl(
                resource?.featured_image?.src
                || ''
            );

        return `
            <article class="map-popup map-popup-card map-resource-popup">
                <span
                    class="map-popup-media"
                    aria-hidden="true"
                >
                    ${
                        image
                            ? `
                                <img
                                    src="${escapeHtml(image)}"
                                    alt=""
                                    loading="lazy"
                                >
                            `
                            : `
                                <span class="map-popup-fallback is-resource ${resourceTypeClass(resource)} ${resourceMarkerServiceClass(resource)}">
                                    <i class="map-resource-fallback-icon"></i>
                                </span>
                            `
                    }
                </span>

                <span
                    class="map-popup-shade"
                    aria-hidden="true"
                ></span>

                <div class="map-popup-content">
                    <span class="map-popup-type">
                        Resource · ${escapeHtml(
                            resource.resource_type_label
                            || formatLabel(resource.resource_type)
                        )}
                    </span>

                    <strong>${escapeHtml(resource.name || 'Resource')}</strong>
                    ${resource.source_provider === 'OpenStreetMap' ? '<span class="map-popup-location">Imported from OpenStreetMap · ' + (resource.verified_at ? 'Verification recorded' : 'Unverified') + '</span>' : ''}
                    ${resource.access_policy === 'registered_guests' ? '<span class="map-popup-location">Registered guests only</span>' : ''}

                    ${
                        location
                            ? `
                                <span class="map-popup-location">
                                    <i
                                        class="llama-icon-mask"
                                        style="--llama-icon-mask:url('/assets/icons/map-pin.svg')"
                                        aria-hidden="true"
                                    ></i>
                                    ${escapeHtml(location)}
                                </span>
                            `
                            : ''
                    }

                    <div class="map-resource-popup-services">
                        ${services
                            .map(
                                (service) =>
                                    `<span>${escapeHtml(
                                        service.service_type_label
                                        || formatLabel(service.service_type)
                                    )}</span>`
                            )
                            .join('')}
                    </div>

                    ${
                        resource.hours_text
                            ? `
                                <span class="map-popup-hours">
                                    ${escapeHtml(resource.hours_text)}
                                </span>
                            `
                            : ''
                    }

                    ${
                        resource.slug
                            ? `
                                <a
                                    class="map-popup-action"
                                    href="${resourceUrl(resource)}"
                                >
                                    View Resource
                                </a>
                            `
                            : ''
                    }
                </div>
            </article>
        `;
    };


    const resourceMarkerIcon = (resource) =>
        window.LlamaScoutMarkers.icon(L, 'resource', resource, {
            className: 'map-resource-marker-shell',
            service: preferences.matchingService(resource, resourceFilters),
        });


    const renderResourceCard = (resource, marker) => {
        const card =
            document.createElement(
                resource.slug
                    ? 'a'
                    : 'button'
            );

        const services =
            resourceServices(resource);

        const shownServices =
            services.slice(0, 3);

        const remaining =
            Math.max(
                0,
                services.length - shownServices.length
            );

        const location =
            resourceLocationLabel(resource);

        const image =
            imageUrl(
                resource?.featured_image?.src
                || ''
            );

        if (card instanceof HTMLAnchorElement) {
            card.href =
                resourceUrl(resource);
        } else {
            card.type = 'button';
        }

        card.className =
            'map-result-card map-resource-card';

        card.setAttribute(
            'aria-label',
            resource.slug
                ? `View ${String(resource.name || 'Resource')}`
                : `Show ${String(resource.name || 'Resource')} on map`
        );

        card.innerHTML = `
            <span
                class="map-result-card-media"
                aria-hidden="true"
            >
                ${
                    image
                        ? `
                            <img
                                class="map-result-card-image"
                                src="${escapeHtml(image)}"
                                alt=""
                                loading="lazy"
                            >
                        `
                        : `
                            <span class="map-result-card-fallback is-resource ${resourceTypeClass(resource)} ${resourceMarkerServiceClass(resource)}">
                                <i class="map-resource-fallback-icon"></i>
                            </span>
                        `
                }
            </span>

            <span
                class="map-result-card-shade"
                aria-hidden="true"
            ></span>

            <span class="map-result-card-content">
                <span class="map-result-card-topline">
                    <span class="map-result-card-type">
                        Resource ·
                        ${escapeHtml(
                            resource.resource_type_label
                            || formatLabel(resource.resource_type)
                        )}
                    </span>
                </span>

                <span class="map-result-card-main">
                    <strong class="map-result-card-name">
                        ${escapeHtml(resource.name || 'Resource')}
                    </strong>
                    ${resource.source_provider === 'OpenStreetMap' ? '<span class="map-result-card-location">Imported · ' + (resource.verified_at ? 'Verification recorded' : 'Unverified') + '</span>' : ''}
                    ${resource.access_policy === 'registered_guests' ? '<span class="map-result-card-location">Registered guests only</span>' : ''}

                    ${
                        location
                            ? `
                                <span class="map-result-card-location">
                                    <i class="llama-icon-mask" style="--llama-icon-mask:url('/assets/icons/map-pin.svg')" aria-hidden="true"></i>
                                    ${escapeHtml(location)}
                                </span>
                            `
                            : ''
                    }

                    <span class="map-result-card-pills map-resource-services">
                        ${shownServices
                            .map(
                                (service) =>
                                    `<span>${escapeHtml(
                                        service.service_type_label
                                        || formatLabel(service.service_type)
                                    )}</span>`
                            )
                            .join('')}
                        ${
                            remaining > 0
                                ? `<span>+${remaining} more</span>`
                                : ''
                        }
                    </span>
                </span>
            </span>
        `;

        const focusMarker = () => {
            if (!marker) {
                return;
            }

            marker.openPopup();

            map.panTo(
                marker.getLatLng(),
                {
                    animate: true
                }
            );
        };

        if (!(card instanceof HTMLAnchorElement)) {
            card.addEventListener(
                'click',
                focusMarker
            );
        }

        card.addEventListener(
            'mouseenter',
            () => marker?.openPopup()
        );

        card.addEventListener(
            'focus',
            () => marker?.openPopup()
        );

        return card;
    };

    const resourcesInsideMap = () => {
        const bounds =
            map.getBounds();

        return filteredResources.filter(
            (resource) => {
                const coordinates =
                    resourceCoordinates(resource);

                if (!coordinates) {
                    return false;
                }

                return bounds.contains(
                    L.latLng(
                        coordinates[0],
                        coordinates[1]
                    )
                );
            }
        );
    };


    const renderAmenities = (place) => {
        const items = Object.entries(amenityLabels)
            .filter(([key]) => Number(place.amenities?.[key] || 0) === 1)
            .slice(0, 3);

        if (!items.length) {
            return '';
        }

        return `
            <div class="map-place-amenities">
                ${items
                    .map(([, label]) => `<span>${escapeHtml(label)}</span>`)
                    .join('')}
            </div>
        `;
    };


    const renderCard = (place, marker) => {
        const card =
            document.createElement('a');

        const image =
            imageUrl(
                place.featured_image
            );

        const location =
            locationLabel(place);

        const url =
            placeUrl(place);

        const featured =
            isFeaturedPlace(place);

        const partner =
            activePartner(place);

        const affiliate =
            isAffiliatePlace(place);

        const paid =
            campingFeeStatus(place) === 'paid'
            || campingFeeStatus(place) === 'mixed';

        if (partner?.use_branded_cards) {
            registerPartnerStyles(partner);
        }

        card.className =
            'map-result-card map-place-card'
            + (isClosedPlace(place) ? ' is-closed' : '')
            + (featured ? ' is-featured' : '')
            + (paid ? ' is-paid-place' : '')
            + (
                partner?.use_branded_cards
                    ? ` is-partner-branded map-partner-${Number(partner.id)}`
                    : ''
            );

        card.href = url;

        card.setAttribute(
            'aria-label',
            `View ${String(place.name || 'Place')}`
        );

        card.innerHTML = `
            <span
                class="map-result-card-media"
                aria-hidden="true"
            >
                ${
                    image
                        ? `
                            <img
                                class="map-result-card-image"
                                src="${escapeHtml(image)}"
                                alt=""
                                loading="lazy"
                            >
                        `
                        : `
                            <span class="map-result-card-fallback is-place">
                                <i
                                    class="llama-icon-mask"
                                    style="--llama-icon-mask:url('/assets/icons/mountain.svg')"
                                ></i>
                            </span>
                        `
                }
            </span>

            <span
                class="map-result-card-shade"
                aria-hidden="true"
            ></span>

            <span class="map-result-card-content">
                <span class="map-result-card-topline">
                    <span class="map-result-card-type">
                        ${escapeHtml(formatLabel(place.type))}
                    </span>

                    <span class="map-result-card-badges">
                        ${
                            isClosedPlace(place)
                                ? '<span class="map-featured-badge map-closed-badge"><span class="map-closed-badge-icon" aria-hidden="true"></span> ' + (place.operating_status === 'seasonal' ? 'Seasonally closed' : 'Closed') + '</span>'
                                : ''
                        }
                        ${
                            featured
                                ? `<span class="map-featured-badge">
                                        <span aria-hidden="true">★</span>
                                        Featured
                                   </span>`
                                : ''
                        }
                        ${isSavedPlace(place)
                            ? '<span class="map-featured-badge map-saved-badge"><span aria-hidden="true" class="map-saved-badge-icon"></span> Saved</span>'
                            : ''}
                        ${ 
                            affiliate
                                ? '<span class="map-featured-badge map-affiliate-badge">Affiliate</span>'
                                : ''
                        }
                        ${
                            paid
                                ? '<span class="map-featured-badge map-paid-badge"><span class="map-paid-symbol" aria-hidden="true">$</span> ' + (campingFeeStatus(place) === 'mixed' ? 'Mixed fees' : 'Paid') + '</span>'
                                : ''
                        }
                    </span>
                </span>

                <span class="map-result-card-main">
                    <strong class="map-result-card-name">
                        ${escapeHtml(place.name)}
                    </strong>

                    ${
                        location
                            ? `
                                <span class="map-result-card-location">
                                    <i class="llama-icon-mask" style="--llama-icon-mask:url('/assets/icons/map-pin.svg')" aria-hidden="true"></i>
                                    ${escapeHtml(location)}
                                </span>
                            `
                            : ''
                    }

                    ${place.pricing_summary ? `<span class="map-result-card-location">${escapeHtml(place.pricing_summary)}</span>` : ''}
                    <span class="map-result-card-pills">
                        ${
                            place.elevation_feet
                                ? `<span>${Number(place.elevation_feet).toLocaleString()} ft</span>`
                                : ''
                        }

                        ${
                            place.land_manager
                                ? `<span>${escapeHtml(place.land_manager)}</span>`
                                : ''
                        }
                    </span>
                </span>
            </span>
        `;

        if (marker) {
            card.addEventListener(
                'mouseenter',
                () => {
                    marker.openPopup();
                }
            );

            card.addEventListener(
                'focus',
                () => {
                    marker.openPopup();
                }
            );
        }

        return card;
    };

    const placesInsideMap = () => {
        const bounds = viewportBounds();
        return filteredPlaces.filter(place => placeClusters.within(placeCoordinates(place),bounds));
    };


    const renderViewportCards = () => {
        visiblePlaces =
            placesInsideMap();

        visibleResources =
            resourcesInsideMap();

        if (controls.results) {
            controls.results.innerHTML = '';

            visiblePlaces.slice(0,placeClusters.CARD_LIMIT).forEach((place) => {
                controls.results.appendChild(
                    renderCard(
                        place,
                        markerByPlace.get(place) || null
                    )
                );
            });
        }

        if (controls.placeSummary) {
            const grouped = placeMode !== 'pins';
            const limited = visiblePlaces.length > placeClusters.CARD_LIMIT;
            controls.placeSummary.hidden = !visiblePlaces.length || (!grouped && !limited);
            controls.placeSummary.textContent = (limited ? 'Showing ' + placeClusters.CARD_LIMIT + ' of ' + visiblePlaces.length.toLocaleString() + ' Places. ' : '')
                + (grouped ? 'Select a green numbered group to zoom in.' : 'Zoom in or narrow your filters for more specific results.');
        }

        if (controls.resourceResults) {
            controls.resourceResults.innerHTML = '';

            visibleResources.forEach(
                (resource) => {
                    controls.resourceResults.appendChild(
                        renderResourceCard(
                            resource,
                            markerByResource.get(resource)
                            || null
                        )
                    );
                }
            );
        }

        if (controls.placeSection) {
            controls.placeSection.hidden =
                visiblePlaces.length === 0;
        }

        if (controls.resourceSection) {
            controls.resourceSection.hidden =
                visibleResources.length === 0;
        }

        if (controls.status) {
            controls.status.textContent =
                savedOnly ? `${visiblePlaces.length} saved Place${visiblePlaces.length === 1 ? '' : 's'} in view${placeMode !== 'pins' ? ' · grouped' : ''}` : `${visiblePlaces.length} Place${visiblePlaces.length === 1 ? '' : 's'} in view${placeMode !== 'pins' ? ' · grouped' : ''} · ${resourceMode === 'clusters' ? resourceCount : visibleResources.length} Resources${resourceMode === 'clusters' ? ' grouped' : ' shown'}` + (resourceStatus ? ' · ' + resourceStatus : '');
        }

        const resourceNotice = layerToolbar?.querySelector('[data-map-resource-notice]');
        if (resourceNotice) {
            resourceNotice.textContent = resourceStatus;
            resourceNotice.hidden = !resourceStatus;
        }

        if (controls.empty) {
            const heading =
                controls.empty.querySelector('h3');

            const paragraph =
                controls.empty.querySelector('p');

            const visibleCount =
                visiblePlaces.length
                + visibleResources.length;

            controls.empty.hidden =
                visibleCount !== 0 || resourceMode === 'clusters' && resourceCount > 0 || !!resourceStatus;

            if (visibleCount === 0) {
                const filteredCount =
                    filteredPlaces.length
                    + filteredResources.length;

                if (filteredCount === 0) {
                    if (heading) {
                        heading.textContent =
                            savedOnly ? 'No saved Places match.' : 'No Places or Resources match.';
                    }

                    if (paragraph) {
                        paragraph.textContent =
                            savedOnly ? 'Save a Place or adjust your search and filters. Only Places you can access appear here.' : 'Try changing the search or clearing Place filters.';
                    }
                } else {
                    if (heading) {
                        heading.textContent =
                            savedOnly ? 'No saved Places in this map area.' : 'No Places or Resources in this map area.';
                    }

                    if (paragraph) {
                        paragraph.textContent =
                            'Pan the map, zoom out, or choose Fit map to bring matching results back into view.';
                    }
                }
            }
        }
    };


    function renderResourceMarkers() {
        // Resource requests do not rebuild every Place marker or close its popup.
        const previous = new Map([...markerByResource.entries()].map(([resource,marker]) => [resource.id,{resource,marker}]));
        const discarded = new Set(clusterMarkers);
        markerByResource.clear();
        clusterMarkers = [];
        filteredResources = resources.filter(resourceMatches);
        for (const resource of filteredResources) {
            const coords = resourceCoordinates(resource);
            if (!coords) continue;
            const prior = previous.get(resource.id);
            let marker;
            if (prior && JSON.stringify(prior.resource) === JSON.stringify(resource)) {
                // Keep the same marker and popup when it is still in view.
                marker = prior.marker;
                // A service filter can change the symbol without changing the Resource row.
                const nextIcon = resourceMarkerIcon(resource);
                if (marker.options.icon.options.html !== nextIcon.options.html) marker.setIcon(nextIcon);
                const position = marker.getLatLng();
                if (position.lat !== coords[0] || position.lng !== coords[1]) marker.setLatLng(coords);
                previous.delete(resource.id);
            } else {
                marker = L.marker(coords,{icon:resourceMarkerIcon(resource)});
                marker.bindPopup(resourcePopupHtml(resource));
                marker.addTo(map);
                markers.push(marker);
            }
            markerByResource.set(resource,marker);
        }
        for (const {marker} of previous.values()) discarded.add(marker);
        discarded.forEach(marker => map.removeLayer(marker));
        markers = markers.filter(marker => !discarded.has(marker));

        for (const cluster of savedOnly ? [] : resourceClusters) {
            const coords = resourceCoordinates(cluster);
            if (!coords || !Number.isSafeInteger(cluster.count) || cluster.count < 1) continue;
            const marker = L.marker(coords, {
                icon: L.divIcon({
                    className:'map-resource-marker-shell',
                    html:'<span class="map-resource-cluster">' + cluster.count.toLocaleString() + '</span>',
                    iconSize:[42,42], iconAnchor:[21,21]
                }),
                title: cluster.count + ' Resources; zoom in',
                keyboard:true
            }).addTo(map);
            marker.on('click', () => map.setView(coords, Math.min(10,map.getZoom()+2)));
            clusterMarkers.push(marker);
            markers.push(marker);
        }
    }

    function zoomToPlaceCluster(cluster, mode) {
        const minimum = placeClusters.nextZoom(mode,map.getZoom());
        const [south,west,north,east] = cluster.bounds;
        const center = mapPoint(cluster.center);
        const shift = 360 * Math.round((center[1] - (west+east)/2)/360);
        if (south === north && west === east) {
            map.setView(center,minimum,{animate:false});
            return;
        }
        const maxZoom = mode === 'states' ? placeClusters.REGION_MAX_ZOOM
            : mode === 'regions' ? 15 : 20;
        map.fitBounds([[south,west+shift],[north,east+shift]],{padding:[44,44],maxZoom,animate:false});
        if (map.getZoom()<minimum) map.setView(center,minimum,{animate:false});
    }

    function renderPlaceMarkers() {
        const padded = viewportBounds(.2);
        const plan = placeClusters.plan(filteredPlaces,map.getZoom(),padded);
        placeMode = plan.mode;

        // Keep individual markers/popups stable while panning within a local view.
        const wantedPins = new Set(plan.pins.map(entry=>entry.place));
        for (const [place,marker] of markerByPlace) {
            if (!wantedPins.has(place)) {
                map.removeLayer(marker);
                markerByPlace.delete(place);
            }
        }
        for (const {place,point} of plan.pins) {
            const coords = mapPoint(point);
            const prior = markerByPlace.get(place);
            if (prior) {
                const previous = prior.getLatLng();
                if (previous.lat !== coords[0] || previous.lng !== coords[1]) prior.setLatLng(coords);
                continue;
            }
            const marker = L.marker(coords,{icon:markerIcon(place)});
            marker.bindPopup(popupHtml(place));
            marker.addTo(map);
            markerByPlace.set(place,marker);
        }

        // State groups are complete; regional groups use stable world-pixel cells.
        // Only instantiate regional clusters near the viewport, not across the country.
        const wantedClusters = new Set();
        for (const cluster of plan.clusters) {
            if (plan.mode !== 'states' && !placeClusters.within(cluster.center,padded)
                && !cluster.entries.some(entry=>placeClusters.within(entry.point,padded))) continue;
            const coords = mapPoint(cluster.center);
            const signature = JSON.stringify([plan.mode,cluster.count,coords,cluster.bounds]);
            const key = plan.mode+':'+cluster.key;
            wantedClusters.add(key);
            const previous = placeClusterMarkers.get(key);
            if (previous?.signature === signature) continue;
            if (previous) map.removeLayer(previous.marker);
            const count = cluster.count.toLocaleString();
            const title = cluster.state ? cluster.state+' · '+count+' Places; zoom in' : count+' Places; zoom in';
            const marker = L.marker(coords,{
                icon:L.divIcon({
                    className:'map-place-marker-shell map-place-cluster-shell',
                    html:'<span class="map-place-cluster'+(cluster.state?' is-state':'')+'">'
                        +(cluster.state?'<span class="map-place-cluster-state">'+escapeHtml(cluster.state)+'</span>':'')
                        +'<span>'+escapeHtml(count)+'</span></span>',
                    iconSize:cluster.state?[54,54]:[44,44],
                    iconAnchor:cluster.state?[27,27]:[22,22],
                }),
                title,keyboard:true,riseOnHover:true,
            }).addTo(map);
            marker.on('click',()=>zoomToPlaceCluster(cluster,plan.mode));
            placeClusterMarkers.set(key,{marker,signature});
        }
        for (const [key,entry] of placeClusterMarkers) {
            if (!wantedClusters.has(key)) {
                map.removeLayer(entry.marker);
                placeClusterMarkers.delete(key);
            }
        }
    }

    const render = (fitMap = false) => {
        filteredPlaces = places.filter(matches);
        filteredResources = resources.filter(resourceMatches);
        renderPlaceMarkers();
        renderResourceMarkers();
        updateFilterCount();
        if (fitMap) fitVisiblePlaces();
        renderViewportCards();
    };


    const clearFilters = () => {
        if (controls.search) {
            controls.search.value = '';
        }

        [
            controls.state,
            controls.county,
            controls.city,
            controls.type,
            controls.landManager,
            controls.landType,
            controls.elevationMax,
            controls.amenity
        ].forEach((element) => {
            if (element) {
                element.value = '';
            }
        });

        placeFilters = Object.keys(preferences.placeGroups);
        statusFilters = Object.keys(preferences.statusGroups);
        preferences.savePlaceFilters(storage, placeFilters);
        preferences.saveStatusFilters(storage, statusFilters);
        syncOpenOnly();
        syncLayerToolbar();
        if (savedOnly) { setSavedOnly(false); return; }
        render(true);
        scheduleResourceLoad();
    };


    const toggleFilters = () => {
        if (!controls.panel || !controls.toggle) {
            return;
        }

        const opening = controls.panel.hidden;

        controls.panel.hidden = !opening;
        controls.toggle.setAttribute(
            'aria-expanded',
            opening ? 'true' : 'false'
        );
    };


    function syncResourceButtons() {
        for (const button of filterButtons) {
            button.setAttribute('aria-pressed', resourceFilters.includes(button.dataset.resourceFilter) ? 'true' : 'false');
            button.disabled = savedOnly;
        }
        if (showAllResources) showAllResources.disabled = savedOnly || resourceFilters.length === Object.keys(preferences.groups).length;
        if (hideAllResources) hideAllResources.disabled = savedOnly || resourceFilters.length === 0;
        syncLayerToolbar();
    }

    function clearResourceResults(message = '') {
        resources = [];
        resourceClusters = [];
        resourceMode = 'hidden';
        resourceCount = 0;
        resourceTruncated = false;
        resourceStatus = message;
        renderResourceMarkers();
        renderViewportCards();
    }

    function scheduleResourceLoad(clear = true) {
        window.clearTimeout(resourceTimer);
        const requestId = ++resourceRequestId;
        resourceRequest?.abort();
        resourceRequest = null;
        if (!placesLoaded) return;
        if (savedOnly || !resourceFilters.length) { clearResourceResults(); return; }
        if (map.getZoom() < 7) { clearResourceResults('Zoom in to see Resources'); return; }
        if (clear || (map.getZoom() < 10) !== (resourceMode === 'clusters')) {
            clearResourceResults('Loading Resources…');
        } else {
            resourceStatus = 'Loading Resources…';
            renderViewportCards();
        }
        resourceTimer = window.setTimeout(() => loadEnabledResources(requestId), 200);
    }

    async function loadEnabledResources(requestId) {
        if (savedOnly || requestId !== resourceRequestId || !resourceFilters.length || map.getZoom() < 7) return;
        const bounds = map.getBounds();
        const params = new URLSearchParams({
            south: Math.max(-90,bounds.getSouth()).toFixed(7),
            north: Math.min(90,bounds.getNorth()).toFixed(7),
            west: bounds.getWest().toFixed(7),
            east: bounds.getEast().toFixed(7),
            zoom: String(map.getZoom()),
            services: [...preferences.serviceTypes(resourceFilters)].sort().join(','),
            search: String(controls.search?.value || '').trim().slice(0,120)
        });
        const controller = new AbortController();
        resourceRequest = controller;
        try {
            const response = await fetch('/api/resources.php?' + params.toString(), {
                cache:'no-store', credentials:'same-origin', signal:controller.signal,
                headers:{Accept:'application/json'}
            });
            if (!response.ok) throw new Error('Unable to load Resources.');
            const data = await response.json();
            if (requestId !== resourceRequestId || controller.signal.aborted) return;
            if (!data.ok || !Array.isArray(data.resources) || !Array.isArray(data.clusters)) throw new Error('Unexpected Resource response.');
            resources = data.resources;
            resourceClusters = data.clusters;
            resourceMode = data.mode;
            resourceCount = Number(data.count) || 0;
            resourceTruncated = data.truncated === true;
            resourceStatus = resourceTruncated ? 'Zoom in for more Resources'
                : resourceMode === 'clusters' && resourceCount ? 'Zoom in for individual Resources' : '';
            renderResourceMarkers();
            renderViewportCards();
        } catch (error) {
            if (requestId !== resourceRequestId || controller.signal.aborted) return;
            console.error('Llama Scout Resources:',error);
            clearResourceResults('Resources unavailable; move the map or toggle a filter to retry');
        } finally {
            if (resourceRequest === controller) resourceRequest = null;
        }
    }

    function setResourceFilters(next) {
        if (savedOnly) return;
        resourceFilters = next;
        preferences.saveFilters(storage, next);
        syncResourceButtons();
        scheduleResourceLoad();
    }

    // Never prompt for device location automatically, and never replace a
    // remembered map or a viewport the visitor already interacted with.
    async function locateInitially() {
        if (savedOnly || savedView || viewTouched || !navigator.permissions?.query || !navigator.geolocation) return;
        try {
            const permission = await navigator.permissions.query({name:'geolocation'});
            if (permission.state !== 'granted' || viewTouched || savedOnly) return;
            navigator.geolocation.getCurrentPosition(position => {
                if (viewTouched || savedOnly) return;
                const lat = Number(position.coords.latitude);
                const lng = Number(position.coords.longitude);
                if (Number.isFinite(lat) && Math.abs(lat) <= 85.051129 && Number.isFinite(lng) && Math.abs(lng) <= 180) {
                    map.setView([lat, lng], 10, {animate:false});
                }
            }, () => {}, {enableHighAccuracy:false, timeout:5000, maximumAge:300000});
        } catch (_) { /* keep the default map view */ }
    }

    function syncLayerToolbar() {
        if (!layerToolbar) return;
        for (const tab of layerToolbar.querySelectorAll('[data-map-filter-tab]')) {
            const group = tab.dataset.mapFilterTab;
            const count = tab.querySelector('[data-map-layer-count]');
            const enabled = group === 'resources' && savedOnly ? 0 : selectedLayerFilters(group).length;
            if (count) {
                count.textContent = String(enabled);
                count.hidden = enabled === 0;
            }
            tab.classList.toggle('has-active', enabled > 0);
        }
        const paused = layerToolbar.querySelector('[data-map-resource-paused]');
        if (paused) paused.hidden = !savedOnly;
        for (const button of layerToolbar.querySelectorAll('[data-map-layer-chip]')) {
            const [group, key] = button.dataset.mapLayerChip.split(':');
            button.setAttribute('aria-pressed', String(selectedLayerFilters(group).includes(key)));
        }
        for (const button of layerToolbar.querySelectorAll('[data-map-show-all],[data-map-hide-all]')) {
            const group = button.dataset.mapShowAll || button.dataset.mapHideAll;
            const length = selectedLayerFilters(group).length;
            button.disabled = button.hasAttribute('data-map-show-all')
                ? length === Object.keys(layerCatalogs[group]).length : length === 0;
        }
    }

    function setLayerFilters(group, next) {
        if (group === 'resources') { setResourceFilters(next); return; }
        if (group === 'places') {
            placeFilters = next;
            preferences.savePlaceFilters(storage, next);
        } else {
            statusFilters = next;
            preferences.saveStatusFilters(storage, next);
            syncOpenOnly();
        }
        syncLayerToolbar();
        // Toggling a display layer should not move the map.
        render(false);
    }

    function initLayerToolbar() {
        if (!layerToolbar) return;
        for (const group of ['places','status']) {
            const track = layerToolbar.querySelector('[data-map-filter-track="' + group + '"]');
            if (!track) continue;
            for (const [key, entry] of Object.entries(layerCatalogs[group])) {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'map-layer-chip map-display-option';
                button.dataset.mapLayerChip = group + ':' + key;
                const icon = document.createElement('span');
                icon.className = 'map-layer-chip-icon';
                icon.setAttribute('aria-hidden','true');
                // Use the exact shared marker symbols rather than a second icon catalog.
                if (group === 'status' && ['free','unknown','open','standard'].includes(key)) {
                    icon.textContent = {free:'$0',unknown:'?',open:'✓',standard:'•'}[key];
                } else {
                    icon.innerHTML = group === 'status'
                        ? window.LlamaScoutMarkers.statusIcon(key)
                        : window.LlamaScoutMarkers.svg('place', {type:entry.type});
                }
                const label = document.createElement('span');
                label.textContent = entry.label;
                button.append(icon,label);
                button.addEventListener('click', () => {
                    const current = selectedLayerFilters(group);
                    setLayerFilters(group, current.includes(key) ? current.filter(k => k !== key) : [...current,key]);
                });
                track.append(button);
            }
        }
        const tabs = [...layerToolbar.querySelectorAll('[data-map-filter-tab]')];
        const panels = [...layerToolbar.querySelectorAll('[data-map-filter-panel]')];
        const bar = layerToolbar.querySelector('.map-tools-bar');
        function positionMapControls() {
            if (!mapCard || !bar) return;
            mapCard.style.setProperty('--map-display-height', mapCard.clientHeight + 'px');
            const open = panels.find(panel => !panel.hidden);
            const offset = bar.offsetHeight + (open ? open.offsetHeight + 7 : 0) + 20;
            mapCard.style.setProperty('--map-display-controls-offset', offset + 'px');
        }
        function setOpenGroup(group) {
            activeLayerGroup = group;
            for (const tab of tabs) {
                const open = tab.dataset.mapFilterTab === group;
                tab.setAttribute('aria-expanded', String(open));
                tab.classList.toggle('is-open', open);
            }
            for (const panel of panels) panel.hidden = panel.dataset.mapFilterPanel !== group;
            positionMapControls();
        }
        for (const button of tabs) {
            button.addEventListener('click', () => {
                const group = button.dataset.mapFilterTab;
                setOpenGroup(activeLayerGroup === group ? null : group);
            });
        }
        document.addEventListener('click', event => {
            if (activeLayerGroup && !layerToolbar.contains(event.target)) setOpenGroup(null);
        });
        document.addEventListener('keydown', event => {
            if (event.key !== 'Escape' || !activeLayerGroup) return;
            const trigger = tabs.find(tab => tab.dataset.mapFilterTab === activeLayerGroup);
            setOpenGroup(null);
            trigger?.focus();
        });
        if (typeof ResizeObserver !== 'undefined') {
            const observer = new ResizeObserver(positionMapControls);
            if (mapCard) observer.observe(mapCard);
            if (bar) observer.observe(bar);
            panels.forEach(panel => observer.observe(panel));
        }
        window.addEventListener('resize', positionMapControls);
        positionMapControls();
        for (const button of layerToolbar.querySelectorAll('[data-map-show-all],[data-map-hide-all]')) {
            button.addEventListener('click', () => {
                const group = button.dataset.mapShowAll || button.dataset.mapHideAll;
                setLayerFilters(group, button.hasAttribute('data-map-show-all') ? Object.keys(layerCatalogs[group]) : []);
            });
        }
        syncLayerToolbar();
    }

    initLayerToolbar();

    filterButtons.forEach(button => button.addEventListener('click', () => {
        const key = button.dataset.resourceFilter;
        setResourceFilters(resourceFilters.includes(key) ? resourceFilters.filter(value => value !== key) : [...resourceFilters,key]);
    }));
    showAllResources?.addEventListener('click', () => setResourceFilters(Object.keys(preferences.groups)));
    hideAllResources?.addEventListener('click', () => setResourceFilters([]));
    syncResourceButtons();

    function syncSavedMode() {
        controls.saved?.setAttribute('aria-pressed', String(savedOnly));
        syncResourceButtons();
        mapCard?.classList.toggle('is-saved-only', savedOnly);
        layerToolbar?.classList.toggle('is-saved-only', savedOnly);
    }

    function setSavedOnly(enabled) {
        if (!controls.saved || !placesLoaded || savedOnly === enabled) return;
        if (enabled) {
            const center = map.getCenter();
            normalView = {lat: center.lat, lng: center.lng, zoom: map.getZoom()};
        }
        savedOnly = enabled;
        viewTouched = true;
        // Keep the URL shareable without ever including a viewer's saved IDs.
        const url = new URL(window.location.href);
        if (savedOnly) url.searchParams.set('saved', '1');
        else url.searchParams.delete('saved');
        window.history.replaceState(window.history.state, '', url);
        syncSavedMode();
        scheduleResourceLoad();
        render(savedOnly);
        if (!savedOnly && normalView) {
            map.setView([normalView.lat, normalView.lng], normalView.zoom, {animate:false});
            normalView = null;
            renderViewportCards();
        }
    }

    controls.saved?.addEventListener('click', () => setSavedOnly(!savedOnly));
    syncSavedMode();

    async function loadPlaces() {
        if (controls.status) {
            controls.status.textContent = 'Loading Places...';
        }

        try {
            const response = await fetch('/api/places.php', {
                cache: 'no-store',
                credentials: 'same-origin',
                headers: {'Accept': 'application/json'}
            });

            if (!response.ok) {
                throw new Error('Unable to load Places.');
            }

            const data =
                await response.json();

            if (!data.ok || !Array.isArray(data.places)) {
                throw new Error('Unexpected Places response.');
            }

            syncMapAccess(
                data.member_map_access === true,
                data.contributor_place_access === true
            );

            if (
                memberMapAccess &&
                data.member_tiles?.geoapify_available === true
            ) {
                tileSources.light.url =
                    String(data.member_tiles.light || '');

                tileSources.dark.url =
                    String(data.member_tiles.dark || '');

                if (selectedLayer === 'auto') {
                    applyTileLayer();
                }
            }

            places = placeClusters.uniquePlaces(data.places);
            if (data.saved_places_available !== true) {
                savedOnly = false;
                if (controls.saved) controls.saved.hidden = true;
            }
            syncSavedMode();
            if (savedOnly) {
                const center = map.getCenter();
                normalView = {lat:center.lat, lng:center.lng, zoom:map.getZoom()};
                viewTouched = true;
            }

            populateFilters();
            placesLoaded = true;
            // Loading the dataset must not fit the entire country over a
            // remembered viewport or over a pan made during the request.
            render(savedOnly);
            scheduleResourceLoad();
            locateInitially();


        } catch (error) {
            console.error('Llama Scout map:', error);

            if (controls.status) {
                controls.status.textContent =
                    'Places could not be loaded.';
            }

            if (controls.empty) {
                controls.empty.hidden = false;

                const heading = controls.empty.querySelector('h3');
                const paragraph = controls.empty.querySelector('p');

                if (heading) {
                    heading.textContent =
                        'The map could not load Places.';
                }

                if (paragraph) {
                    paragraph.textContent =
                        'Try reloading the page.';
                }
            }
        }
    }


    openOnlySwitch?.addEventListener('change', () => {
        const checked = openOnlySwitch.checked;
        const rest = statusFilters.filter(k => !['open','closed','seasonal'].includes(k));
        setLayerFilters('status', [...rest,'open',...(checked ? [] : ['closed','seasonal'])]);
    });
    controls.toggle?.addEventListener('click', toggleFilters);
    controls.clear?.addEventListener('click', clearFilters);
    controls.fit?.addEventListener('click', fitVisiblePlaces);

    controls.search?.addEventListener('input', () => {
        window.clearTimeout(searchRenderTimer);

        searchRenderTimer = window.setTimeout(
            () => {
                render(!resourceFilters.length);
                scheduleResourceLoad();
            },
            180
        );
    });

    [        controls.state,
        controls.county,
        controls.city,
        controls.type,
        controls.landManager,
        controls.landType,
        controls.elevationMax,
        controls.amenity
    ].forEach((element) => {
        element?.addEventListener('change', () => render(true));
    });

    map.on('moveend', () => {
        if (!placesLoaded) return;
        renderPlaceMarkers();
        renderViewportCards();
        scheduleResourceLoad(false);
    });

    loadPlaces();
})();
