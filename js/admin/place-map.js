(() => {
    'use strict';

    const panel =
        document.querySelector(
            '[data-admin-place-map-panel]'
        );

    const mapElement =
        panel?.querySelector(
            '[data-admin-place-map]'
        );

    const dataNode =
        panel?.querySelector(
            '[data-admin-place-map-data]'
        );

    if (
        !panel
        || !mapElement
        || !dataNode
        || typeof L === 'undefined'
    ) {
        return;
    }

    let config;

    try {
        config =
            JSON.parse(
                dataNode.textContent
                || '{}'
            );
    } catch (_) {
        return;
    }

    const place =
        config.place
        && typeof config.place === 'object'
            ? config.place
            : {};

    const features =
        Array.isArray(config.features)
            ? config.features
            : [];

    const linkedFacilities = Array.isArray(config.facilities)
        ? config.facilities : [];

    const selection =
        panel.querySelector(
            '[data-admin-place-map-selection]'
        );

    const editLink =
        panel.querySelector(
            '[data-admin-place-map-edit]'
        );

    // Leaflet needs a valid center/zoom before mapped polygons and Site
    // points are added. Otherwise a Place with saved geometry can fail
    // before its tiles or map controls finish initializing.
    const initialLatitude = Number(place.latitude);
    const initialLongitude = Number(place.longitude);
    const hasInitialLocation =
        place.latitude != null && place.longitude != null
        && String(place.latitude).trim() !== '' && String(place.longitude).trim() !== ''
        && (initialLatitude !== 0 || initialLongitude !== 0)
        && Number.isFinite(initialLatitude)
        && Number.isFinite(initialLongitude)
        && initialLatitude >= -90
        && initialLatitude <= 90
        && initialLongitude >= -180
        && initialLongitude <= 180;

    const map =
        L.map(
            mapElement,
            {
                zoomControl:
                    false,

                maxZoom:
                    20
            }
        ).setView(
            hasInitialLocation
                ? [initialLatitude, initialLongitude]
                : [0, 0],
            hasInitialLocation ? 15 : 2
        );

    L.control.zoom({
        position:
            'bottomright'
    }).addTo(
        map
    );

    const osmDataCredit = '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap contributors</a>';
    map.attributionControl.addAttribution(osmDataCredit);

    const tileSources = {
        street: {
            url:
                'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',

            options: {
                maxNativeZoom:
                    19,

                maxZoom:
                    20,

                attribution:
                    osmDataCredit
            }
        },

        terrain: {
            url:
                'https://server.arcgisonline.com/ArcGIS/rest/services/World_Topo_Map/MapServer/tile/{z}/{y}/{x}',

            options: {
                maxNativeZoom:
                    19,

                maxZoom:
                    20,

                attribution:
                    'Tiles &copy; Esri and contributors'
            }
        },

        satellite: {
            url:
                'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',

            options: {
                maxNativeZoom:
                    19,

                maxZoom:
                    20,

                attribution:
                    'Tiles &copy; Esri and imagery contributors'
            }
        }
    };

    let activeTileLayer = null;
    let mapStyle =
        'satellite';

    const applyMapStyle =
        (value) => {
            mapStyle =
                Object.hasOwn(
                    tileSources,
                    value
                )
                    ? value
                    : 'satellite';

            if (activeTileLayer) {
                map.removeLayer(
                    activeTileLayer
                );
            }

            const source =
                tileSources[
                    mapStyle
                ];

            activeTileLayer =
                L.tileLayer(
                    source.url,
                    source.options
                );

            activeTileLayer.addTo(
                map
            );

            activeTileLayer.bringToBack();

            panel
                .querySelectorAll(
                    '[data-admin-map-style]'
                )
                .forEach(
                    (button) => {
                        button
                            .classList
                            .toggle(
                                'is-active',
                                button.dataset.adminMapStyle
                                    === mapStyle
                            );
                    }
                );
        };

    panel
        .querySelectorAll(
            '[data-admin-map-style]'
        )
        .forEach(
            (button) => {
                button.addEventListener(
                    'click',
                    () => {
                        applyMapStyle(
                            button.dataset.adminMapStyle
                            || 'satellite'
                        );
                    }
                );
            }
        );

    map.createPane(
        'llama-place-boundary'
    );

    map.getPane(
        'llama-place-boundary'
    ).style.zIndex =
        '410';

    map.createPane(
        'llama-area'
    );

    map.getPane(
        'llama-area'
    ).style.zIndex =
        '420';

    map.createPane(
        'llama-site'
    );

    map.getPane(
        'llama-site'
    ).style.zIndex =
        '430';

    // Keep facility points aligned with the shared Resource/Area purple.
    const rootStyles = window.getComputedStyle?.(document.documentElement);
    const resourceColor = (
        rootStyles?.getPropertyValue('--resource-color')
        || rootStyles?.getPropertyValue('--resource_color')
        || '#9765cb'
    ).trim();

    const styleFor =
        (
            type,
            active = false
        ) => {
            const palette = {
                place_boundary:
                    '#22c55e',

                camping_area:
                    resourceColor,

                facility_area:
                    resourceColor,

                parking_area:
                    '#2563eb',

                camping_site:
                    '#d97706'
            };

            const color =
                palette[type]
                || '#64748b';

            return {
                color,
                fillColor:
                    color,

                weight:
                    active
                        ? 4
                        : 2,

                opacity:
                    active
                        ? 1
                        : .82,

                fillOpacity:
                    active
                        ? .28
                        : .13
            };
        };

    const paneFor =
        (type) => {
            if (type === 'camping_site') {
                return 'llama-site';
            }

            if (
                type === 'camping_area'
                || type === 'parking_area'
                || type === 'facility_area'
            ) {
                return 'llama-area';
            }

            return 'llama-place-boundary';
        };

    const layers =
        new Map();

    const allBounds =
        L.latLngBounds([]);
    const sharedMarkers = window.LlamaScoutMarkers;
    if (hasInitialLocation) {
        const parentPin = L.marker([initialLatitude,initialLongitude], {
            icon:sharedMarkers.icon(L,'place',place),bubblingMouseEvents:false,zIndexOffset:-100
        }).addTo(map);
        parentPin.on('click',()=>window.LlamaPlaceContext?.selectPlace());
        allBounds.extend([initialLatitude,initialLongitude]);
    }

    features.forEach(
        (feature) => {
            const featureId =
                Number(
                    feature?.id
                    || 0
                );

            const type =
                String(
                    feature?.feature_type
                    || ''
                );

            if (
                featureId < 1
                || !feature?.geometry
            ) {
                return;
            }

            const layer =
                L.geoJSON(
                    feature.geometry,
                    {
                        pane:
                            paneFor(
                                type
                            ),

                        style:
                            styleFor(
                                type,
                                false
                            ),

                        // Facility points use the same purple identity as
                        // Area polygons, not Leaflet's default blue map pin.
                        pointToLayer: (_, latLng) => L.marker(latLng, {
                            pane: paneFor(type),
                            icon: sharedMarkers.featureIcon(L,feature,place),
                            bubblingMouseEvents:false
                        }),

                        bubblingMouseEvents:
                            false
                    }
                );

            layer.addTo(
                map
            );

            layer.eachLayer(
                (child) => {
                    child.options.bubblingMouseEvents =
                        false;

                    child.on(
                        'click',
                        (event) => {
                            window.dispatchEvent(
                                new CustomEvent(
                                    'llama:map-feature-selected',
                                    {
                                        detail: {
                                            map_feature_id:
                                                featureId
                                        }
                                    }
                                )
                            );
                        }
                    );
                }
            );

            const bounds =
                layer.getBounds();

            if (bounds.isValid()) {
                allBounds.extend(
                    bounds
                );
            }

            layers.set(
                featureId,
                {
                    feature,
                    layer
                }
            );
        }
    );

    // Saved roads are independent of campground polygons and must render
    // even if a dispersed Place has no polygon feature.
    const roadUI=window.LlamaDispersedRoads;
    if(roadUI&&Array.isArray(config.roads)){
        config.roads.forEach((s,i)=>{
            const coords=s.geometry.coordinates.map(p=>[p[1],p[0]]);
            const shown=roadUI.status(s,config.road_today,Boolean(config.road_place_closed),config.road_current_season_id);
            if(shown==='scouted')L.polyline(coords,{color:roadUI.colors[shown],weight:12,opacity:.22,interactive:false}).addTo(map);
            const line=L.polyline(coords,{color:roadUI.colors[shown],weight:5,dashArray:shown==='unknown'?'7 5':null}).addTo(map);
            const popup=document.createElement('div');
            const title=document.createElement('strong');title.textContent=roadUI.name(s,i);popup.append(title);
            const detail=document.createElement('p');detail.textContent=[roadUI.label(s,config.road_today,Boolean(config.road_place_closed),config.road_current_season_id),...roadUI.access(s)].join(' · ');popup.append(detail);
            const link=document.createElement('a');const url=new URL('https://llamascout.com/place-road-editor.php');
            url.searchParams.set('slug',String(place.slug||''));url.searchParams.set('from','admin');url.searchParams.set('section',String(i+1));
            link.href=url.toString();link.textContent='Edit section';link.target='_blank';link.rel='noopener';popup.append(link);
            line.bindPopup(popup);
            coords.forEach(point=>allBounds.extend(point));
            if(s.source==='usfs_reference')map.attributionControl.addAttribution('Road reference: U.S. Forest Service');
            if(s.source==='blm_reference'||s.land)map.attributionControl.addAttribution('Road or surface management: Bureau of Land Management');
        });
    }

    // Facilities created directly with GPS appear as purple points.
    // Their map position comes from the canonical child Facility record,
    // not a duplicate map feature or a manual Edit Map step.
    for (const facility of linkedFacilities) {
        const lat = Number(facility.latitude);
        const lng = Number(facility.longitude);
        const id = Number(facility.id);
        if (!Number.isSafeInteger(id) || id < 1
            || !Number.isFinite(lat) || !Number.isFinite(lng)
            || Math.abs(lat) > 90 || Math.abs(lng) > 180) continue;

        const marker = L.marker([lat, lng], {
            pane: 'llama-area',
            icon:sharedMarkers.icon(L,'attached',facility),
            bubblingMouseEvents: false
        }).addTo(map);
        const tooltip = document.createElement('span');
        tooltip.textContent = String(facility.label || 'Resource');
        marker.bindTooltip(tooltip);
        marker.on('click', () => {
            const picker = document.querySelector('[data-admin-facility-selector]');
            if (!picker) return;
            const value = 'resource:' + id;
            if (!Array.from(picker.options).some(option => option.value === value)) return;
            picker.value = value;
            picker.dispatchEvent(new Event('change', {bubbles: true}));
        });
        allBounds.extend([lat, lng]);
    }

    const sitePins = new Map();
    for (const site of config.sites ?? []) {
        const point = [site.latitude, site.longitude];
        const pin = L.marker(point, {
            pane: paneFor('camping_site'),
            icon:sharedMarkers.icon(L,'site',sharedMarkers.siteRecord(site)),
            bubblingMouseEvents: false
        }).addTo(map);
        const tooltip = document.createElement('span');
        tooltip.textContent = site.label;
        pin.bindTooltip(tooltip);
        pin.on('click', () => window.LlamaPlaceContext?.selectSiteByValue(site.id));
        sitePins.set(site.id, pin);
        allBounds.extend(point);
    }

    let selectedFeatureId =
        0;

    const updateStyles =
        (selectedSite) => {
            layers.forEach(
                (
                    entry,
                    featureId
                ) => {
                    const type =
                        String(
                            entry.feature
                                ?.feature_type
                            || ''
                        );

                    entry.layer.setStyle(
                        styleFor(
                            type,
                            featureId
                                === selectedFeatureId
                        )
                    );
                }
            );
            for (const [id, pin] of sitePins) {
                pin.getElement()?.classList.toggle('is-map-selected',id === selectedSite);
                pin.setZIndexOffset(id === selectedSite ? 500 : 0);
            }
        };

    const fitSelection =
        (
            featureId,
            level
        ) => {
            const entry =
                layers.get(
                    featureId
                );

            if (!entry) {
                if (
                    level === 'place'
                    && allBounds.isValid()
                ) {
                    map.fitBounds(
                        allBounds,
                        {
                            padding:
                                [30, 30],

                            maxZoom:
                                19
                        }
                    );
                }

                return;
            }

            const bounds =
                entry.layer.getBounds();

            if (!bounds.isValid()) {
                return;
            }

            map.fitBounds(
                bounds,
                {
                    padding:
                        [34, 34],

                    maxZoom:
                        level === 'site'
                            ? 20
                            : 19
                }
            );
        };

    const updateSelectionLabel =
        (detail) => {
            if (!selection) {
                return;
            }

            const strong =
                selection.querySelector(
                    'strong'
                );

            const span =
                selection.querySelector(
                    'span'
                );

            if (strong) {
                strong.textContent =
                    String(
                        detail?.label
                        || place.name
                        || 'Place'
                    );
            }

            if (span) {
                const level =
                    String(
                        detail?.level
                        || 'place'
                    );

                span.textContent =
                    level === 'site'
                        ? 'Site'
                        : (
                            level === 'area'
                                ? 'Area'
                                : 'Place'
                        );
            }
        };

    const updateEditLink =
        (featureId, siteId) => {
            if (!editLink) {
                return;
            }

            const slug =
                String(
                    place.slug
                    || ''
                );

            const url =
                new URL(
                    'https://llamascout.com/place-map-editor.php'
                );

            url.searchParams.set(
                'slug',
                slug
            );
            url.searchParams.set('from', 'admin');

            if (siteId > 0) {
                url.searchParams.set('site_id', String(siteId));
            } else if (featureId > 0) {
                url.searchParams.set(
                    'feature',
                    String(
                        featureId
                    )
                );
            }

            editLink.href =
                url.toString();
        };

    window.addEventListener(
        'llama:place-context-changed',
        (event) => {
            const detail =
                event?.detail;

            if (
                !detail
                || typeof detail !== 'object'
            ) {
                return;
            }

            selectedFeatureId =
                Math.max(
                    0,
                    Number(
                        detail.map_feature_id
                        || 0
                    )
                );

            const selectedSite = detail.level === 'site' ? detail.selector_value : '';
            updateStyles(selectedSite);

            updateSelectionLabel(
                detail
            );

            updateEditLink(
                selectedFeatureId,
                detail.site_id
            );

            const pin = sitePins.get(selectedSite);
            if (pin) {
                map.setView(pin.getLatLng(), 20);
                return;
            }

            fitSelection(
                selectedFeatureId,
                String(
                    detail.level
                    || 'place'
                )
            );
        }
    );

    applyMapStyle(
        mapStyle
    );

    if (allBounds.isValid()) {
        map.fitBounds(
            allBounds,
            {
                padding:
                    [30, 30],

                maxZoom:
                    19
            }
        );
    } else {
        const latitude =
            Number(
                place.latitude
            );

        const longitude =
            Number(
                place.longitude
            );

        if (
            Number.isFinite(
                latitude
            )
            && Number.isFinite(
                longitude
            )
        ) {
            map.setView(
                [
                    latitude,
                    longitude
                ],
                18
            );
        } else {
            map.setView(
                [
                    0,
                    0
                ],
                2
            );
        }
    }

    window.requestAnimationFrame(
        () => {
            map.invalidateSize(
                false
            );
        }
    );
})();
