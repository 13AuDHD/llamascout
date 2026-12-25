(() => {
    'use strict';

    const editor =
        document.querySelector(
            '[data-mapped-area-editor]'
        );

    const mapElement =
        document.getElementById(
            'mapped-area-editor-map'
        );

    const modules =
        window.LlamaPlaceMapEditor
        || {};

    if (
        !editor
        || !mapElement
        || typeof L === 'undefined'
    ) {
        return;
    }

    const requiredFactories = [
        'createFeatureState',
        'createGeometryEditor',
        'createGps',
        'createMapStyles'
    ];

    const missingFactory =
        requiredFactories.find(
            (name) =>
                typeof modules[name]
                !== 'function'
        );

    if (missingFactory) {
        throw new Error(
            `Mapped-area editor module is missing: ${missingFactory}`
        );
    }

    const slug =
        String(
            editor.dataset.placeSlug
            || ''
        );

    const csrfToken =
        String(
            editor.dataset.csrfToken
            || ''
        );

    const placeName =
        String(
            editor.dataset.placeName
            || 'Place'
        );

    const modeButtons =
        Array.from(
            editor.querySelectorAll(
                '[data-map-mode-button]'
            )
        );

    const polygonEditor =
        editor.querySelector(
            '[data-polygon-editor]'
        );

    const sitePointPanel =
        editor.querySelector(
            '[data-site-point-panel]'
        );
    const facilityPanel = editor.querySelector('[data-facility-panel]');
    const facilityName = editor.querySelector('[data-facility-name]');
    const facilityKind = editor.querySelector('[data-facility-kind]');
    const facilityLat = editor.querySelector('[data-facility-latitude]');
    const facilityLng = editor.querySelector('[data-facility-longitude]');
    const facilityPickButton = editor.querySelector('[data-facility-pick]');
    const facilitySaveButton = editor.querySelector('[data-facility-save]');
    const facilityNewButton = editor.querySelector('[data-facility-new]');
    const canEditBoundaries = editor.dataset.canEditBoundaries === '1';
    const facilityStatus = editor.querySelector('[data-facility-status]');
    let facilityPicking = false;
    let facilityPreview = null;
    const facilityMode = () => editorMode === 'area'
        && areaFeatureType?.value === 'facility_area';

    const shapeTools =
        editor.querySelector(
            '[data-shape-tools]'
        );

    const areaTypeField =
        editor.querySelector(
            '[data-area-type-field]'
        );

    const areaFeatureType =
        editor.querySelector(
            '[data-area-feature-type]'
        );

    const placeBoundaryNote =
        editor.querySelector(
            '[data-place-boundary-note]'
        );

    const objectKind =
        editor.querySelector(
            '[data-object-kind]'
        );

    const objectExplanation =
        editor.querySelector(
            '[data-object-explanation]'
        );

    const siteTarget =
        editor.querySelector(
            '[data-site-point-target]'
        );

    const siteNameField =
        editor.querySelector(
            '[data-site-point-new-name]'
        );

    const siteName =
        editor.querySelector(
            '[data-site-point-name]'
        );

    const siteLatitude =
        editor.querySelector(
            '[data-site-point-latitude]'
        );

    const siteLongitude =
        editor.querySelector(
            '[data-site-point-longitude]'
        );

    const sitePointStatus =
        editor.querySelector(
            '[data-site-point-status]'
        );

    const sitePickButton =
        editor.querySelector(
            '[data-site-map-pick]'
        );

    const saveSitePointButton =
        editor.querySelector(
            '[data-save-site-point]'
        );

    const discardSitePointButton =
        editor.querySelector(
            '[data-discard-site-point]'
        );

    const deleteSiteButton =
        editor.querySelector(
            '[data-delete-site]'
        );

    let editorMode =
        'place';

    let sitePicking =
        false;

    let sitePreviewMarker =
        null;

    let siteLayers =
        [];

    let canDeleteSite = false;

    const latitude =
        Number(
            editor.dataset.placeLatitude
        );

    const longitude =
        Number(
            editor.dataset.placeLongitude
        );

    const featureType =
        editor.querySelector(
            '[data-feature-type]'
        );

    const featureLabel =
        editor.querySelector(
            '[data-feature-label]'
        );

    const areaDetails =
        editor.querySelector(
            '[data-area-details]'
        );

    const areaUse =
        editor.querySelector(
            '[data-area-use]'
        );

    const feeStatus =
        editor.querySelector(
            '[data-fee-status]'
        );

    const overnightStatus =
        editor.querySelector(
            '[data-overnight-status]'
        );

    const overnightStatusField =
        editor.querySelector(
            '[data-overnight-status-field]'
        );

    const areaDetailsNote =
        editor.querySelector(
            '[data-area-details-note]'
        );

    const featureList =
        editor.querySelector(
            '[data-feature-list]'
        );

    const featureSummary =
        editor.querySelector(
            '[data-feature-summary]'
        );

    const summaryPoints =
        editor.querySelector(
            '[data-summary-points]'
        );

    const summarySource =
        editor.querySelector(
            '[data-summary-source]'
        );

    const summaryAccuracy =
        editor.querySelector(
            '[data-summary-accuracy]'
        );

    const summaryUpdated =
        editor.querySelector(
            '[data-summary-updated]'
        );

    const fitAllAreasButton =
        editor.querySelector(
            '[data-fit-all-areas]'
        );

    const status =
        editor.querySelector(
            '[data-editor-status]'
        );

    const help =
        editor.querySelector(
            '[data-editor-help]'
        );

    const pointCount =
        editor.querySelector(
            '[data-point-count]'
        );

    const newButton =
        editor.querySelector(
            '[data-new-feature]'
        );

    const drawButton =
        editor.querySelector(
            '[data-start-drawing]'
        );

    const finishButton =
        editor.querySelector(
            '[data-finish-drawing]'
        );

    const undoButton =
        editor.querySelector(
            '[data-undo-point]'
        );

    const saveButton =
        editor.querySelector(
            '[data-save-feature]'
        );

    const deleteButton =
        editor.querySelector(
            '[data-delete-feature]'
        );

    const unsavedState =
        editor.querySelector(
            '[data-unsaved-state]'
        );

    const selectedPointPanel =
        editor.querySelector(
            '[data-selected-point]'
        );

    const selectedPointNumber =
        editor.querySelector(
            '[data-selected-point-number]'
        );

    const selectedPointLatitude =
        editor.querySelector(
            '[data-selected-point-latitude]'
        );

    const selectedPointLongitude =
        editor.querySelector(
            '[data-selected-point-longitude]'
        );

    const selectedPointSource =
        editor.querySelector(
            '[data-selected-point-source]'
        );

    const removePointButton =
        editor.querySelector(
            '[data-remove-point]'
        );

    const useGpsPointButton =
        editor.querySelector(
            '[data-use-gps-point]'
        );

    const moveAreaButton =
        editor.querySelector(
            '[data-move-area]'
        );

    const revertFeatureButton =
        editor.querySelector(
            '[data-revert-feature]'
        );

    const siteParent =
        editor.querySelector(
            '[data-site-parent]'
        );

    const siteClass =
        editor.querySelector(
            '[data-site-class]'
        );

    const apiUrl =
        `/api/place-map-features.php?slug=${encodeURIComponent(slug)}`;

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
            [
                latitude,
                longitude
            ],
            18
        );

    L.control.zoom({
        position:
            'bottomright'
    }).addTo(
        map
    );

    // Initialize the basemap before geometry/report modules. A failure in
    // those modules must not leave the entire map as an empty grey box.
    modules.createMapStyles({
        editor,
        map,
        leaflet: L
    });

    const sharedMarkers = window.LlamaScoutMarkers;
    const placeRecord = {type:editor.dataset.placeType};
    const placeMarker = L.marker([latitude,longitude], {
        icon:sharedMarkers.icon(L,'place',placeRecord),
        interactive:false,keyboard:false,zIndexOffset:-100
    }).addTo(map);

    // Read-only line stays visible in every editing mode and never consumes taps.
    let roadReferenceLayer = null;
    const setRoadReference = (lines) => {
        if (roadReferenceLayer) map.removeLayer(roadReferenceLayer);
        roadReferenceLayer = null;
        if (!lines.length) return;
        roadReferenceLayer = L.geoJSON(lines, {
            interactive: false,
            style: {color:'#38bdf8',weight:5,opacity:0.95,interactive:false}
        }).addTo(map);
    };
    const roadReferenceBounds = () => {
        const bounds = roadReferenceLayer?.getBounds();
        return bounds?.isValid() ? [bounds.getSouthWest(),bounds.getNorthEast()] : [];
    };

    // Place pin edits are isolated from polygon, Site and Resource drafts.
    const placePinEdit = editor.querySelector('[data-place-pin-edit]');
    const placePinSave = editor.querySelector('[data-place-pin-save]');
    const placePinCancel = editor.querySelector('[data-place-pin-cancel]');
    const placePinPanel = editor.querySelector('[data-place-pin-panel]');
    const placePinCoordinates = editor.querySelector('[data-place-pin-coordinates]');
    const placePinStatus = editor.querySelector('[data-place-pin-status]');
    const selectionCard = editor.querySelector('.mapped-area-editor-unified-card');
    let placePinEditing = false;
    let placePinBusy = false;
    let placePinPreview = null;
    let savedPlacePoint = placeMarker.getLatLng();
    const samePlacePoint = (a,b) => Math.abs(a.lat-b.lat) < 0.00000005 && Math.abs(a.lng-b.lng) < 0.00000005;
    const syncPlacePin = () => {
        const point = placePinPreview?.getLatLng();
        if (placePinCoordinates && point) placePinCoordinates.textContent = point.lat.toFixed(7) + ', ' + point.lng.toFixed(7);
        if (placePinSave) placePinSave.disabled = placePinBusy || !point || samePlacePoint(point,savedPlacePoint);
    };
    const setPlacePin = point => {
        const lat = Number(point.lat);
        const lng = ((Number(point.lng) + 180) % 360 + 360) % 360 - 180;
        if (!placePinPreview || !Number.isFinite(lat) || Math.abs(lat)>90 || !Number.isFinite(lng)) return;
        placePinPreview.setLatLng([lat,lng]);
        syncPlacePin();
    };
    const closePlacePin = () => {
        if (placePinPreview) map.removeLayer(placePinPreview);
        placePinPreview = null;
        placeMarker.setLatLng(savedPlacePoint).addTo(map);
        placePinEditing = false;
        editor.removeAttribute('data-place-pin-editing');
        if (selectionCard) selectionCard.inert = false;
        if (placePinPanel) placePinPanel.hidden = true;
        if (placePinEdit) placePinEdit.hidden = editorMode !== 'place';
        if (placePinSave) placePinSave.hidden = true;
        if (placePinCancel) placePinCancel.hidden = true;
    };
    const featureStyles = {
        place_boundary: {
            color:
                '#22c55e',

            fillColor:
                '#22c55e'
        },

        camping_area: {
            color:
                '#9765cb',

            fillColor:
                '#9765cb'
        },

        parking_area: {
            color:
                '#9765cb',

            fillColor:
                '#9765cb'
        },
        facility_area: { color: '#9765cb', fillColor: '#9765cb' },

        camping_site: {
            color:
                '#d97706',

            fillColor:
                '#d97706'
        }
    };

    const areaUseOptions = {
        camping_area: [
            [
                '',
                'Not specified'
            ],
            [
                'developed_campground',
                'Developed campground'
            ],
            [
                'designated_camping',
                'Designated camping area'
            ],
            [
                'dispersed_camping',
                'Dispersed camping area'
            ]
        ],

        parking_area: [
            [
                '',
                'Not specified'
            ],
            [
                'general_parking',
                'General parking'
            ],
            [
                'overnight_vehicle_parking',
                'Overnight vehicle parking'
            ]
        ]
    };

    const areaUseLabels =
        Object.fromEntries(
            Object.values(
                areaUseOptions
            )
                .flat()
                .filter(
                    ([value]) =>
                        value !== ''
                )
        );

    const feeStatusLabels = {
        free:
            'Free',

        paid:
            'Paid',

        varies:
            'Varies',

        unknown:
            'Unknown'
    };

    const overnightStatusLabels = {
        allowed:
            'Overnight allowed',

        prohibited:
            'Overnight not allowed',

        varies:
            'Overnight varies',

        unknown:
            'Overnight unknown'
    };

    let features = [];
    let campsites = [];
    let selectedFeatureId = 0;
    let dirty = false;
    const osmBoundaryButton=editor.querySelector('[data-import-osm-boundary]');
    const osmBoundaryStatus=editor.querySelector('[data-osm-boundary-status]');
    const showBoundaryButton=editor.querySelector('[data-show-saved-boundary]');
    const savedPlaceBoundaries=()=>features.filter(f=>f.feature_type==='place_boundary' && f.geometry?.type==='Polygon' && Array.isArray(f.geometry.coordinates) && f.geometry.coordinates[0]?.length>=4);
    const setOsmBoundaryStatus=(message,isError=false)=>{
        if (!osmBoundaryStatus) return;
        osmBoundaryStatus.hidden=!message;
        osmBoundaryStatus.textContent=message;
        osmBoundaryStatus.classList.toggle('is-error',isError);
    };
    let osmBoundaryBusy=false, osmBoundaryLoaded=false;
    const syncOsmBoundaryButton=()=>{
        if (!osmBoundaryButton) return;
        const saved=savedPlaceBoundaries();
        const existing=features.some(f=>f.feature_type==='place_boundary');
        const availability=editor.querySelector('[data-osm-boundary-availability]');
        const message=!osmBoundaryLoaded?'Waiting for saved boundaries to load.'
            :saved.length?'A boundary is already saved. Import will not overwrite it. Use Show saved boundary to locate it.'
            :existing?'A boundary record exists but its outline is unavailable. Import will not overwrite it.'
            :osmBoundaryBusy?'Searching for the mapped campground outline.'
            :dirty||placePinEditing?'Save or discard your current changes first.'
            :editorMode!=='place'?'Switch to the Place tab to import its boundary.'
            :'Find a mapped campground outline first; generate an editable estimate only if none is found.';
        osmBoundaryButton.hidden=false;
        osmBoundaryButton.disabled=!osmBoundaryLoaded || existing || osmBoundaryBusy || dirty || placePinEditing || editorMode!=='place';
        osmBoundaryButton.textContent=osmBoundaryBusy?'Searching for boundary…':'Find Boundary';
        if (availability) availability.textContent=message;
        if (showBoundaryButton) showBoundaryButton.hidden=!osmBoundaryLoaded || !saved.length;
    };
    let existingLayers = [];

    let siteFields = null;
    let pricing = null;
    let geometry = null;
    let gps = null;
    let featureState = null;

    const setStatus =
        (
            message = '',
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

    const setHelp =
        (message) => {
            if (help) {
                help.textContent =
                    message;
            }
        };

    const setDirty =
        (value = true) => {
            dirty =
                value === true;
            syncOsmBoundaryButton();

            if (unsavedState) {
                unsavedState.hidden =
                    !dirty;
            }

            if (revertFeatureButton) {
                revertFeatureButton.disabled =
                    !dirty;
            }
        };

    const formatUpdatedAt =
        (value) => {
            const text =
                String(
                    value
                    || ''
                ).trim();

            if (text === '') {
                return '--';
            }

            const normalized =
                text.includes('T')
                    ? text
                    : text.replace(
                        ' ',
                        'T'
                    ) + 'Z';

            const date =
                new Date(
                    normalized
                );

            if (
                Number.isNaN(
                    date.getTime()
                )
            ) {
                return text;
            }

            return new Intl.DateTimeFormat(
                undefined,
                {
                    year:
                        'numeric',

                    month:
                        'short',

                    day:
                        'numeric'
                }
            ).format(
                date
            );
        };

    const syncFeatureSummary =
        () => {
            if (
                !featureSummary
                || !geometry
            ) {
                return;
            }

            const currentFeature =
                features.find(
                    (feature) =>
                        Number(feature.id)
                        === selectedFeatureId
                )
                || null;

            const points =
                geometry.getPoints();

            const vertexMetadata =
                geometry.getVertexMetadata();

            const hasGeometry =
                points.length > 0;

            featureSummary.hidden =
                !hasGeometry
                && !currentFeature;

            if (
                !hasGeometry
                && !currentFeature
            ) {
                return;
            }

            if (summaryPoints) {
                summaryPoints.textContent =
                    String(
                        points.length
                    );
            }

            const gpsVertices =
                vertexMetadata.filter(
                    (metadata) =>
                        metadata?.source
                        === 'gps'
                );

            const adjustedGps =
                gpsVertices.some(
                    (metadata) =>
                        metadata?.adjusted
                        === true
                );

            let sourceLabel =
                'Manual';

            if (
                gpsVertices.length > 0
                && gpsVertices.length
                    === vertexMetadata.length
                && !adjustedGps
            ) {
                sourceLabel =
                    'GPS';

            } else if (
                gpsVertices.length > 0
            ) {
                sourceLabel =
                    'Mixed';
            }

            if (summarySource) {
                summarySource.textContent =
                    sourceLabel;
            }

            const accuracies =
                gpsVertices
                    .map(
                        (metadata) =>
                            Number(
                                metadata
                                    ?.accuracy_m
                            )
                    )
                    .filter(
                        (value) =>
                            Number.isFinite(
                                value
                            )
                            && value >= 0
                    );

            if (summaryAccuracy) {
                if (
                    accuracies.length
                    === 0
                ) {
                    summaryAccuracy.textContent =
                        '--';

                } else {
                    const average =
                        accuracies.reduce(
                            (
                                total,
                                value
                            ) =>
                                total
                                + value,
                            0
                        )
                        / accuracies.length;

                    summaryAccuracy.textContent =
                        `±${Math.round(average)} m avg`;
                }
            }

            if (summaryUpdated) {
                summaryUpdated.textContent =
                    currentFeature
                        ? formatUpdatedAt(
                            currentFeature
                                .updated_at
                        )
                        : 'Not saved';
            }
        };

    const syncAreaDetailFields =
        (
            details = {}
        ) => {
            const type =
                featureType?.value
                || 'camping_area';

            const supported =
                type === 'camping_area'
                || type === 'parking_area';

            if (areaDetails) {
                areaDetails.hidden =
                    !supported;
            }

            if (!supported) {
                if (areaUse) {
                    areaUse.replaceChildren();

                    const option =
                        document.createElement(
                            'option'
                        );

                    option.value =
                        '';

                    option.textContent =
                        'Not specified';

                    areaUse.append(
                        option
                    );

                    areaUse.value =
                        '';
                }

                if (feeStatus) {
                    feeStatus.value =
                        '';
                }

                if (overnightStatus) {
                    overnightStatus.value =
                        '';
                }

                if (overnightStatusField) {
                    overnightStatusField.hidden =
                        true;
                }

                return;
            }

            if (areaUse) {
                const desired =
                    String(
                        details.area_use
                        || ''
                    );

                areaUse.replaceChildren();

                (
                    areaUseOptions[type]
                    || []
                ).forEach(
                    ([
                        value,
                        label
                    ]) => {
                        const option =
                            document.createElement(
                                'option'
                            );

                        option.value =
                            value;

                        option.textContent =
                            label;

                        areaUse.append(
                            option
                        );
                    }
                );

                areaUse.value =
                    areaUse.querySelector(
                        `option[value="${CSS.escape(desired)}"]`
                    )
                        ? desired
                        : '';
            }

            if (feeStatus) {
                const desired =
                    String(
                        details.fee_status
                        || ''
                    );

                feeStatus.value =
                    feeStatus.querySelector(
                        `option[value="${CSS.escape(desired)}"]`
                    )
                        ? desired
                        : '';
            }

            const parking =
                type === 'parking_area';

            if (overnightStatusField) {
                overnightStatusField.hidden =
                    !parking;
            }

            if (overnightStatus) {
                const desired =
                    parking
                        ? String(
                            details
                                .overnight_status
                            || ''
                        )
                        : '';

                overnightStatus.value =
                    overnightStatus.querySelector(
                        `option[value="${CSS.escape(desired)}"]`
                    )
                        ? desired
                        : '';
            }

            if (areaDetailsNote) {
                areaDetailsNote.textContent =
                    type === 'parking_area'
                        ? 'Use Overnight vehicle parking for ordinary parking spaces where sleeping in the vehicle is permitted. Local rules and posted signage still control.'
                        : 'Use Developed campground for managed RV or tent sites. Set campsite prices in the Place rate card.';
            }
        };

    const areaDetailsPayload =
        () => {
            const currentFeature =
                features.find(
                    (feature) =>
                        Number(feature.id)
                        === selectedFeatureId
                )
                || null;

            return {
                area_use:
                    areaUse?.value
                    || '',

                // Pricing/cost controls were intentionally removed from this
                // editor. Preserve any existing cost-status metadata verbatim.
                fee_status:
                    feeStatus?.value
                    || String(
                        currentFeature
                            ?.area_details
                            ?.fee_status
                        || ''
                    ),

                overnight_status:
                    featureType?.value
                    === 'parking_area'
                        ? (
                            overnightStatus?.value
                            || ''
                        )
                        : ''
            };
        };

    const currentSite =
        () => {
            const id =
                Number(
                    siteTarget?.value
                    || 0
                );

            return campsites.find(
                (site) =>
                    Number(site.id)
                    === id
            )
            || null;
        };

    const siteHasSavedPoint = (site) =>
        site
        && site.latitude !== null && site.latitude !== ''
        && site.longitude !== null && site.longitude !== ''
        && Number.isFinite(Number(site.latitude))
        && Number.isFinite(Number(site.longitude))
        && !(Number(site.latitude) === 0 && Number(site.longitude) === 0);

    const renameControls=editor.querySelector('[data-site-rename-controls]');
    const renameCode=editor.querySelector('[data-site-rename-code]');
    const renameSave=editor.querySelector('[data-site-rename-save]');
    let renamingSite=false;
    const syncRenameButton=()=>{
        const site=currentSite();
        if(!renameControls||!renameSave)return;
        renameControls.hidden=!(editorMode==='site'&&canDeleteSite&&site);
        const changed=site&&(String(siteName?.value||'').trim()!==String(site.site_name||'')||String(renameCode?.value||'').trim()!==String(site.site_code||''));
        renameSave.disabled=renamingSite||!!sitePreviewMarker||!changed||!(siteName?.value.trim()||renameCode?.value.trim());
    };
    siteName?.addEventListener('input',syncRenameButton);
    renameCode?.addEventListener('input',syncRenameButton);
    const removeSiteOutlineButton=editor.querySelector('[data-remove-site-outline]');
    let removingSiteOutline=false;
    const syncSiteOutlineButton=()=>{
        if(!removeSiteOutlineButton)return;
        const site=currentSite();
        const outline=features.find(f=>Number(f.id)===Number(site?.map_feature_id)&&f.feature_type==='camping_site'&&f.geometry?.type==='Polygon');
        removeSiteOutlineButton.hidden=!(editorMode==='site'&&canDeleteSite&&siteHasSavedPoint(site)&&outline);
        removeSiteOutlineButton.disabled=removingSiteOutline||!!sitePreviewMarker;
    };
    const syncDeleteSiteButton = () => {
        syncSiteOutlineButton();
        syncRenameButton();
        if (!deleteSiteButton) return;
        deleteSiteButton.hidden = !(
            editorMode === 'site'
            && canDeleteSite
            && currentSite() !== null
        );
    };

    const clearSitePreview =
        () => {
            if (sitePreviewMarker) {
                map.removeLayer(
                    sitePreviewMarker
                );

                sitePreviewMarker =
                    null;
            }
            if (discardSitePointButton) {
                discardSitePointButton.hidden = true;
            }
            syncDeleteSiteButton();
        };

    const setSitePoint =
        (
            lat,
            lng,
            pan = false
        ) => {
            const nextLat =
                Number(lat);

            const nextLng =
                Number(lng);

            if (
                !Number.isFinite(nextLat)
                || !Number.isFinite(nextLng)
            ) {
                return;
            }

            if (siteLatitude) {
                siteLatitude.value =
                    nextLat.toFixed(7);
            }

            if (siteLongitude) {
                siteLongitude.value =
                    nextLng.toFixed(7);
            }

            clearSitePreview();

            // A selected existing Site already has a saved marker on the map.
            // Only draw an additional preview if the coordinates have changed.
            const savedSite = currentSite();
            const savedLat = savedSite?.latitude;
            const savedLng = savedSite?.longitude;
            const sameAsSaved = siteHasSavedPoint(savedSite)
                && Math.abs(Number(savedLat) - nextLat) < 0.00000005
                && Math.abs(Number(savedLng) - nextLng) < 0.00000005;

            if (sameAsSaved) {
                if (saveSitePointButton) saveSitePointButton.disabled = true;
                syncDeleteSiteButton();
                if (pan) {
                    map.setView([nextLat, nextLng], Math.max(17, map.getZoom()));
                }
                return;
            }

            sitePreviewMarker = L.marker([nextLat,nextLng], {
                icon:sharedMarkers.icon(L,'site',{}, {className:'llama-marker-shell is-map-preview'}),
                interactive:false,keyboard:false
            }).addTo(map);

            if (pan) {
                map.setView(
                    [nextLat, nextLng],
                    Math.max(
                        17,
                        map.getZoom()
                    )
                );
            }

            if (saveSitePointButton) {
                saveSitePointButton.disabled =
                    false;
            }
            if (discardSitePointButton) {
                discardSitePointButton.hidden = false;
            }
            syncDeleteSiteButton();
        };

    const discardSitePoint = () => {
        // Discard only the editable preview; saved pins remain intentionally.
        syncSiteTarget();
        renderExistingLayers();
        setStatus(siteHasSavedPoint(currentSite())
            ? 'Temporary point discarded. The saved Site location remains unchanged.'
            : 'Unsaved Site pin discarded.');
    };

    const syncSiteTarget =
        () => {
            const creating =
                !siteTarget
                || siteTarget.value
                    === 'new';

            if (siteNameField) {
                siteNameField.hidden = !creating&&!canDeleteSite;
            }

            if (siteName) {
                siteName.disabled = !creating&&!canDeleteSite;
                siteName.value = creating?'':String(currentSite()?.site_name||'');
            }

            if(renameCode)renameCode.value=creating?'':String(currentSite()?.site_code||'');
            clearSitePreview();

            if (creating) {
                if (siteLatitude) {
                    siteLatitude.value =
                        '';
                }

                if (siteLongitude) {
                    siteLongitude.value =
                        '';
                }

                if (sitePointStatus) {
                    sitePointStatus.textContent =
                        'Name the new Site, then place its exact point on the map or use Device GPS.';
                }

                if (saveSitePointButton) {
                    saveSitePointButton.disabled =
                        true;
                }
                syncDeleteSiteButton();

                return;
            }

            const site =
                currentSite();

            if (
                siteHasSavedPoint(site)
            ) {
                setSitePoint(
                    Number(site.latitude),
                    Number(site.longitude),
                    true
                );

                if (sitePointStatus) {
                    sitePointStatus.textContent =
                        `${String(site.display_name || site.site_name || `Site #${site.id}`)} (Site #${site.id}) has a saved map pin. Move it to correct its GPS or choose Delete Site to permanently remove the Site.`;
                }
            } else {
                if (siteLatitude) {
                    siteLatitude.value =
                        '';
                }

                if (siteLongitude) {
                    siteLongitude.value =
                        '';
                }

                if (sitePointStatus) {
                    sitePointStatus.textContent =
                        'This Site has no exact point yet. Place it on the map or choose Delete Site to remove it.';
                }

                if (saveSitePointButton) {
                    saveSitePointButton.disabled =
                        true;
                }
            }
            syncDeleteSiteButton();
        };

    const syncSiteOptions =
        (
            selectedId = null
        ) => {
            if (!siteTarget) {
                return;
            }

            const desired =
                selectedId === null
                    ? siteTarget.value
                    : String(
                        selectedId
                    );

            siteTarget.replaceChildren();

            const createOption =
                document.createElement(
                    'option'
                );

            createOption.value =
                'new';

            createOption.textContent =
                'New Site';

            siteTarget.append(
                createOption
            );

            campsites.forEach(
                (site) => {
                    const option =
                        document.createElement(
                            'option'
                        );

                    option.value =
                        String(
                            site.id
                        );

                    option.textContent =
                        String(
                            site.display_name
                            || site.site_code
                            || site.site_name
                            || `Site ${site.id}`
                        );

                    siteTarget.append(
                        option
                    );
                }
            );

            siteTarget.value =
                Array.from(
                    siteTarget.options
                ).some(
                    (option) =>
                        option.value
                        === desired
                )
                    ? desired
                    : 'new';

            syncSiteTarget();
        };

    const resourcePanel = editor.querySelector('[data-resource-point-panel]');
    const resourceTarget = editor.querySelector('[data-resource-point-target]');
    const resourceName = editor.querySelector('[data-resource-point-name]');
    const resourceType = editor.querySelector('[data-resource-point-type]');
    const resourceService = editor.querySelector('[data-resource-point-service]');
    const resourceLat = editor.querySelector('[data-resource-point-latitude]');
    const resourceLng = editor.querySelector('[data-resource-point-longitude]');
    const resourcePick = editor.querySelector('[data-resource-map-pick]');
    const resourceSave = editor.querySelector('[data-resource-point-save]');
    const resourceRemove = editor.querySelector('[data-resource-point-remove]');
    const resourceDiscard = editor.querySelector('[data-resource-point-discard]');
    const resourceNew = editor.querySelector('[data-resource-point-new]');
    const resourceStatus = editor.querySelector('[data-resource-point-status]');
    const resourceManage = editor.querySelector('[data-resource-manage-link]');
    const resourceDetach = editor.querySelector('[data-resource-detach]');
    const nearbyPanel = editor.querySelector('[data-nearby-resources]');
    const nearbyToggle = editor.querySelector('[data-nearby-toggle]');
    const nearbyStatus = editor.querySelector('[data-nearby-status]');
    const nearbySelection = editor.querySelector('[data-nearby-selection]');
    const nearbyCount = editor.querySelector('[data-nearby-selection-count]');
    const nearbyList = editor.querySelector('[data-nearby-selected-list]');
    const nearbyAttach = editor.querySelector('[data-nearby-attach-selected]');
    const nearbyClear = editor.querySelector('[data-nearby-clear]');
    let canManageNearby = false, nearbyRows = [], nearbyLayers = [], nearbyTimer, nearbyVersion = 0;
    let nearbyController = null, nearbyBusy = false;
    const selectedNearby = new Map();
    let resourcePoints = [], resourceLayers = [], resourcePreview = null;
    let resourcePicking = false, canEditResourcePins = false, resourceBusy = false;
    const currentResource = () => resourcePoints.find(row => String(row.id) === resourceTarget?.value);
    const resourceMode = () => editorMode === 'resource';
    const clearResourcePreview = () => {
        if (resourcePreview) map.removeLayer(resourcePreview);
        resourcePreview = null;
        resourcePicking = false;
        resourcePick?.classList.remove('is-active');
    };
    const syncResourceButtons = () => {
        const active = resourceMode(), row = currentResource();
        if (resourcePanel) resourcePanel.hidden = !active;
        if (resourcePick) { resourcePick.hidden = !active || !canEditResourcePins; resourcePick.disabled = resourceBusy; }
        if (resourceSave) { resourceSave.hidden = !active || !canEditResourcePins; resourceSave.disabled = resourceBusy || !dirty; }
        if (resourceRemove) { resourceRemove.hidden = !active || !canEditResourcePins || !row?.has_coordinates; resourceRemove.disabled = resourceBusy; }
        if (resourceDiscard) { resourceDiscard.hidden = !active || !dirty; resourceDiscard.disabled = resourceBusy; }
        if (resourceTarget) resourceTarget.disabled = resourceBusy;
        if (resourceDetach) {
            resourceDetach.hidden = !active || !row || !canManageNearby;
            resourceDetach.disabled = resourceBusy || nearbyBusy || dirty;
        }
        for (const field of [resourceName,resourceType,resourceService,resourceLat,resourceLng]) {
            if (field) field.disabled = resourceBusy || !canEditResourcePins;
        }
    };
    const syncResourceTarget = (id = resourceTarget?.value || 'new') => {
        if (!resourceTarget) return;
        clearResourcePreview();
        resourceTarget.replaceChildren(new Option('New Resource', 'new'));
        for (const row of resourcePoints) {
            resourceTarget.add(new Option(row.name + (row.has_coordinates ? '' : ' (unmapped)'), String(row.id)));
        }
        resourceTarget.value = resourcePoints.some(row => String(row.id) === String(id)) ? String(id) : 'new';
        resourceTarget.dataset.previous = resourceTarget.value;
        const row = currentResource();
        if (resourceNew) resourceNew.hidden = !!row;
        resourceName.value = '';
        resourceType.value = '';
        resourceService.value = '';
        resourceLat.value = row?.has_coordinates ? Number(row.latitude).toFixed(7) : '';
        resourceLng.value = row?.has_coordinates ? Number(row.longitude).toFixed(7) : '';
        if (resourceManage) {
            resourceManage.hidden = !row || (!canManageNearby && !editor.querySelector('[data-map-admin-return]'));
            if (row) resourceManage.href = 'https://admin.llamascout.com/resources.php?id=' + encodeURIComponent(row.id);
        }
        if (resourceStatus) resourceStatus.textContent = row?.has_coordinates
            ? 'Drag the pin or choose another location, then save.'
            : 'Place a pin on the map or enter coordinates.';
        setDirty(false);
        syncResourceButtons();
    };
    const setResourcePoint = (lat, lng, pan = false) => {
        if (!canEditResourcePins || resourceBusy) return;
        if (!Number.isFinite(lat) || !Number.isFinite(lng) || Math.abs(lat)>90 || Math.abs(lng)>180 || (lat===0 && lng===0)) {
            setStatus('Enter valid Resource GPS coordinates.', true);
            return;
        }
        resourceLat.value = lat.toFixed(7);
        resourceLng.value = lng.toFixed(7);
        clearResourcePreview();
        // A draggable preview is distinct from the saved record's marker.
        resourcePreview = L.marker([lat,lng], {
            draggable:true, icon:sharedMarkers.icon(L,'attached',currentResource() || {
                resource_type:resourceType.value,service_type:resourceService.value
            },{className:'llama-marker-shell is-map-preview'}), zIndexOffset:1000
        }).addTo(map);
        resourcePreview.on('dragend', () => {
            const point=resourcePreview.getLatLng();
            resourceLat.value=point.lat.toFixed(7);
            resourceLng.value=point.lng.toFixed(7);
            setDirty(true);
            syncResourceButtons();
        });
        if (pan) map.setView([lat,lng],Math.max(17,map.getZoom()));
        setDirty(true);
        syncResourceButtons();
        renderExistingLayers();
        resourceStatus.textContent = 'Pin selected. Drag to adjust, then save.';
    };
    const renderResourceLayers = () => {
        resourceLayers.forEach(layer => map.removeLayer(layer));
        resourceLayers = [];
        for (const row of resourcePoints) {
            if (!row.has_coordinates || (resourceMode() && resourcePreview && currentResource()?.id === row.id)) continue;
            const selected = resourceMode() && currentResource()?.id === row.id;
            const marker = L.marker([row.latitude,row.longitude], {
                icon:sharedMarkers.icon(L,'attached',row,{className:'llama-marker-shell'+(selected?' is-map-selected':'')}),
                bubblingMouseEvents:false, zIndexOffset:selected?500:0
            }).addTo(map);
            marker.bindTooltip(String(row.name));
            marker.on('click', (event) => {
                if (handlePointPlacement(event)) return;
                if (resourceBusy || (dirty && !window.confirm('Discard the unsaved map changes?'))) return;
                setDirty(false);
                setMode('resource',{resourceId:row.id});
            });
            resourceLayers.push(marker);
        }
    };


    // The nearby layer is deliberately independent of fit-all and of the
    // attached Resource list. Panning cannot expand the Place geometry.
    const clearNearbyLayers = () => {
        nearbyLayers.forEach(layer => map.removeLayer(layer));
        nearbyLayers = [];
    };
    const refreshNearbySelection = () => {
        if (!nearbySelection) return;
        nearbySelection.hidden = selectedNearby.size === 0;
        nearbyCount.textContent = selectedNearby.size + ' selected';
        nearbyAttach.disabled = nearbyBusy || !selectedNearby.size;
        nearbyClear.disabled = nearbyBusy;
        nearbyList.replaceChildren();
        for (const row of selectedNearby.values()) {
            const line = document.createElement('div');
            const name = document.createElement('span');
            name.textContent = row.name;
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.textContent = 'Remove';
            remove.disabled = nearbyBusy;
            remove.addEventListener('click', () => {
                selectedNearby.delete(row.id);
                refreshNearbySelection();
            });
            line.append(name,remove);
            nearbyList.append(line);
        }
    };
    const similarResource = row => resourcePoints.some(other => {
        if (!other.has_coordinates) return false;
        const sameService = row.marker_service_type && other.marker_service_type
            ? row.marker_service_type === other.marker_service_type
            : row.resource_type === other.resource_type;
        const lngDistance = Math.abs(row.longitude-other.longitude);
        return sameService && Math.abs(row.latitude-other.latitude)<0.001
            && Math.min(lngDistance,360-lngDistance)<0.001;
    });
    // Saved GeoJSON polygons use longitude,latitude. This is an advisory label,
    // never an automatic ownership decision. No drawn boundary = no claim.
    const boundaryLabel = row => {
        const polygon = features.find(feature => feature.feature_type === 'place_boundary'
            && feature.geometry?.type === 'Polygon')?.geometry?.coordinates;
        if (!Array.isArray(polygon) || !polygon.length) return 'No saved Place boundary';
        const contains = ring => {
            let inside = false;
            const x = row.longitude, y = row.latitude;
            const relative = lon => ((lon-x+540)%360)-180;
            for (let i=0,j=ring.length-1;i<ring.length;j=i++) {
                const xi=relative(ring[i][0]), yi=ring[i][1];
                const xj=relative(ring[j][0]), yj=ring[j][1];
                if ((yi>y)!==(yj>y) && 0<(xj-xi)*(y-yi)/(yj-yi)+xi) inside=!inside;
            }
            return inside;
        };
        return contains(polygon[0]) && !polygon.slice(1).some(contains)
            ? 'Inside saved Place boundary' : 'Outside saved Place boundary';
    };
    const addNearbySelection = row => {
        if (selectedNearby.size>=20 && !selectedNearby.has(row.id)) {
            nearbyStatus.textContent = 'Attach or clear the current 20 selections first.';
            return;
        }
        selectedNearby.set(row.id,row);
        refreshNearbySelection();
        map.closePopup?.();
    };
    const makeNearbyPopup = row => {
        const root = document.createElement('div');
        root.className='mapped-area-nearby-popup';
        const name=document.createElement('strong');
        name.textContent=row.name;
        const source=document.createElement('span');
        source.textContent='Standalone Resource · '+(row.source_provider || 'Llama Scout');
        const position=document.createElement('span');
        position.textContent=boundaryLabel(row);
        root.append(name,source,position);
        if (similarResource(row)) {
            const warning=document.createElement('span');
            warning.textContent='A similar Place Resource is nearby. Review before attaching.';
            warning.className='mapped-area-nearby-warning';
            root.append(warning);
        }
        const button=(label,handler) => {
            const el=document.createElement('button');
            el.type='button';el.textContent=label;el.disabled=nearbyBusy || resourceBusy;
            el.addEventListener('click',handler);
            root.append(el);
        };
        button('Attach to '+placeName,()=>changeNearby('attach_resources',[row]));
        button(selectedNearby.has(row.id)?'Already selected':'Select for batch',()=>addNearbySelection(row));
        const link=document.createElement('a');
        link.href='https://admin.llamascout.com/resources.php?id='+encodeURIComponent(row.id);
        link.textContent='Edit Resource details';
        link.target='_blank';link.rel='noopener';
        root.append(link);
        button('Archive Resource',()=>changeNearby('archive_nearby_resource',[row]));
        return root;
    };
    const renderNearbyLayers = () => {
        clearNearbyLayers();
        if (!canManageNearby || !nearbyToggle?.checked) return;
        for (const row of nearbyRows) {
            if (resourcePoints.some(attached => attached.id===row.id)) continue;
            const marker=L.marker([row.latitude,row.longitude],{
                icon:sharedMarkers.icon(L,'resource',row),
                bubblingMouseEvents:false
            }).addTo(map);
            marker.on('click', (event) => {
                if (handlePointPlacement(event)) return;
                if (nearbyBusy || resourceBusy || placePinEditing) return;
                // Keep the popup independent of viewport marker refreshes, including auto-pan.
                L.popup().setLatLng(marker.getLatLng()).setContent(makeNearbyPopup(row)).openOn(map);
            });
            nearbyLayers.push(marker);
        }
    };
    const cancelNearbyLookup = () => {
        clearTimeout(nearbyTimer);
        nearbyVersion++;
        nearbyController?.abort();
        nearbyController=null;
    };
    const scheduleNearbyLookup = () => {
        cancelNearbyLookup();
        if (!canManageNearby || !nearbyToggle?.checked) {
            clearNearbyLayers();
            return;
        }
        const version=nearbyVersion;
        nearbyTimer=setTimeout(async () => {
            const b=map.getBounds(), zoom=map.getZoom();
            if (zoom<13 || b.getEast()-b.getWest()>.25 || b.getNorth()-b.getSouth()>.25) {
                nearbyRows=[];clearNearbyLayers();
                nearbyStatus.textContent='Zoom in to see nearby Resources.';
                return;
            }
            const query=new URLSearchParams({slug,nearby_resources:'1',zoom:String(zoom),
                south:String(b.getSouth()),north:String(b.getNorth()),west:String(b.getWest()),east:String(b.getEast())});
            nearbyController=new AbortController();
            nearbyStatus.textContent='Loading nearby Resources…';
            try {
                const response=await fetch('/api/place-map-features.php?'+query,{
                    credentials:'same-origin',headers:{Accept:'application/json'},signal:nearbyController.signal
                });
                const data=await response.json();
                if (version!==nearbyVersion) return;
                if (!response.ok || !data.ok) throw new Error(data.error || 'Nearby Resources could not be loaded.');
                nearbyRows=Array.isArray(data.resources)?data.resources:[];
                renderNearbyLayers();
                nearbyStatus.textContent=data.zoom_required?'Zoom in to see nearby Resources.'
                    :data.truncated?'Showing 100 Resources. Zoom in for more.'
                    :nearbyRows.length+' nearby Resources';
            } catch(error) {
                if (version!==nearbyVersion || error.name==='AbortError') return;
                nearbyRows=[];clearNearbyLayers();
                nearbyStatus.textContent=error.message || 'Nearby Resources could not be loaded.';
            }
        },250);
    };
    const changeNearby = async (action,rows) => {
        if (!canManageNearby || nearbyBusy || resourceBusy || placePinEditing || !rows.length) return;
        if (dirty) {
            nearbyStatus.textContent='Save or discard the current map changes first.';
            return;
        }
        const attach=action==='attach_resources';
        const detach=action==='detach_resource';
        const names=rows.length===1?rows[0].name:rows.length+' selected Resources';
        const warning=attach && rows.some(similarResource)
            ? '\nA similar Place Resource is nearby. Check for duplicates before proceeding.' : '';
        if (!window.confirm((attach?'Attach '+names+' to '+placeName+'?'
            :detach?'Detach '+names+' from '+placeName+'? It will become standalone.'
            :'Archive '+names+'? Its photos and reports will be retained.')+warning)) return;
        nearbyBusy=true;
        refreshNearbySelection();syncResourceButtons();
        map.closePopup?.();
        cancelNearbyLookup();
        try {
            const data=await request(attach?{action,resource_ids:rows.map(row=>row.id)}
                :{action,resource_id:rows[0].id});
            const results=Array.isArray(data.results)?data.results:[];
            const succeeded=results.filter(result=>result.ok).map(result=>result.id);
            const failed=results.filter(result=>!result.ok);
            resourcePoints=Array.isArray(data.resource_points)?data.resource_points:resourcePoints;
            for (const id of succeeded) selectedNearby.delete(id);
            nearbyRows=nearbyRows.filter(row=>!succeeded.includes(row.id));
            if (detach && succeeded.length && resourceMode()) setMode('resource',{resourceId:'new'});
            if (attach && succeeded.length===1 && rows.length===1) setMode('resource',{resourceId:succeeded[0]});
            else if (resourceMode()) syncResourceTarget();
            renderExistingLayers();
            renderNearbyLayers();
            setStatus(failed.length
                ? succeeded.length+' attached; '+failed.length+' not attached: '+failed.map(result=>result.error).join(' ')
                :attach?succeeded.length+' Resource(s) attached.':detach?'Resource detached.':'Resource archived.',
                failed.length>0);
            scheduleNearbyLookup();
        } catch(error) {
            setStatus(error.message || 'Resource change failed.',true);
        } finally {
            nearbyBusy=false;refreshNearbySelection();syncResourceButtons();
        }
    };

    const clearFacilityPreview = () => {
        if (facilityPreview) map.removeLayer(facilityPreview);
        facilityPreview = null;
    };
    const setFacilityPoint = (lat, lng, pan = false) => {
        if (!Number.isFinite(lat) || !Number.isFinite(lng)
            || lat < -90 || lat > 90 || lng < -180 || lng > 180
            || (lat === 0 && lng === 0)) {
            setStatus('Enter a valid Area GPS point.', true);
            return;
        }
        facilityLat.value = lat.toFixed(7);
        facilityLng.value = lng.toFixed(7);
        clearFacilityPreview();
        facilityPreview = L.marker([lat, lng], {
            icon:sharedMarkers.icon(L,'attached',{service_type:facilityKind?.value},{className:'llama-marker-shell is-map-preview'}),
            interactive:false,keyboard:false,zIndexOffset:1000
        }).addTo(map);
        if (pan) map.setView([lat, lng], Math.max(17, map.getZoom()));
        setDirty(true);
        facilityStatus.textContent = 'Point selected. Save when ready.';
    };
    const syncFacilityControls = () => {
        const facility = facilityMode();
        if (facilityPanel) facilityPanel.hidden = !facility;
        if (polygonEditor) polygonEditor.hidden = editorMode === 'site' || facility;
        if (shapeTools) shapeTools.hidden = editorMode === 'site' || facility;
        for (const btn of [drawButton, finishButton, undoButton, saveButton, newButton]) {
            if (btn) btn.hidden = editorMode === 'site' || facility;
        }
        if (facilitySaveButton) facilitySaveButton.hidden = !facility;
        if (!canEditBoundaries && !facility) {
            for (const btn of [drawButton, finishButton, undoButton, saveButton, deleteButton, newButton]) {
                if (btn) btn.hidden = true;
            }
        }
        if (!facility) {
            facilityPicking = false;
            clearFacilityPreview();
        }
        if (facility) {
            geometry?.clearGeometry();
            setHelp('Tap Place Area point on map, or enter GPS coordinates.');
        }
    };
    const setMode =
        (
            mode,
            options = {}
        ) => {
            const nextMode =
                ['place', 'area', 'site', 'resource']
                    .includes(mode)
                    ? mode
                    : 'place';

            if (osmBoundaryBusy || placePinEditing || (resourceBusy && nextMode !== editorMode)) return;
            if (resourceMode() && nextMode !== 'resource') clearResourcePreview();
            editorMode =
                nextMode;

            editor.dataset.mapMode =
                nextMode;
            syncOsmBoundaryButton();
            if (placePinEdit) placePinEdit.hidden = nextMode !== 'place';

            modeButtons.forEach(
                (button) => {
                    const active =
                        button.dataset.mapModeButton
                        === nextMode;

                    button.classList.toggle(
                        'is-active',
                        active
                    );

                    button.setAttribute(
                        'aria-pressed',
                        active
                            ? 'true'
                            : 'false'
                    );
                }
            );

            if (resourceMode()) {
                geometry?.clearGeometry();
                clearSitePreview();
                clearFacilityPreview();
                selectedFeatureId = 0;
                for (const el of [polygonEditor,sitePointPanel,facilityPanel,shapeTools,drawButton,finishButton,undoButton,saveButton,deleteButton,newButton,sitePickButton,saveSitePointButton,discardSitePointButton,deleteSiteButton,facilitySaveButton]) {
                    if (el) el.hidden = true;
                }
                sitePicking = false;
                facilityPicking = false;
                syncResourceTarget(options.resourceId ?? resourceTarget?.value ?? 'new');
                const row = currentResource();
                if (row?.has_coordinates && canEditResourcePins) {
                    setResourcePoint(row.latitude,row.longitude);
                    setDirty(false);
                }
                syncResourceButtons();
                setHelp('Choose a Resource, place or drag its purple pin, then save.');
                renderExistingLayers();
                return;
            }
            syncResourceButtons();
            const siteMode =
                nextMode === 'site';

            if (polygonEditor) {
                polygonEditor.hidden =
                    siteMode;
            }

            if (sitePointPanel) {
                sitePointPanel.hidden =
                    !siteMode;
            }
            syncFacilityControls();

            if (shapeTools) {
                shapeTools.hidden =
                    siteMode;
            }

            if (sitePickButton) {
                sitePickButton.hidden =
                    !siteMode;
            }

            if (drawButton) {
                drawButton.hidden =
                    siteMode;
            }

            if (finishButton) {
                finishButton.hidden =
                    siteMode;
            }

            if (undoButton) {
                undoButton.hidden =
                    siteMode;
            }

            if (saveButton) {
                saveButton.hidden =
                    siteMode;
            }

            if (saveSitePointButton) {
                saveSitePointButton.hidden =
                    !siteMode;
            }
            if (discardSitePointButton) {
                discardSitePointButton.hidden =
                    !siteMode || !sitePreviewMarker;
            }
            syncDeleteSiteButton();

            if (deleteButton) {
                deleteButton.hidden =
                    siteMode;
            }

            if (newButton) {
                newButton.hidden =
                    siteMode;
            }

            if (areaTypeField) {
                areaTypeField.hidden =
                    nextMode !== 'area';
            }

            if (placeBoundaryNote) {
                placeBoundaryNote.hidden =
                    nextMode !== 'place';
            }

            if (objectKind) {
                objectKind.textContent =
                    nextMode === 'place'
                        ? 'Place'
                        : 'Area';
            }

            if (objectExplanation) {
                objectExplanation.textContent =
                    nextMode === 'place'
                        ? 'The green boundary represents this Place.'
                        : 'Areas organize sections inside the Place, such as a campground loop or parking area.';
            }

            if (siteMode) {
                geometry?.clearGeometry();
                selectedFeatureId =
                    0;

                sitePicking =
                    false;

                sitePickButton?.classList
                    .remove(
                        'is-active'
                    );

                syncSiteOptions(
                    options.siteId
                    ?? null
                );

                setHelp(
                    'Select a Site, then place its exact point on the map or use Device GPS.'
                );

                renderExistingLayers();

                return;
            }

            clearSitePreview();

            featureType.value =
                nextMode === 'place'
                    ? 'place_boundary'
                    : (
                        areaFeatureType?.value
                        || 'camping_area'
                    );

            syncAreaDetailFields(
                options.areaDetails
                || {}
            );

            if (
                nextMode === 'place'
                && !options.keepLabel
                && featureLabel
            ) {
                featureLabel.value =
                    placeName;
            }

            setHelp(
                nextMode === 'place'
                    ? 'Draw the Place boundary on the map, or use Device GPS to collect its points.'
                    : 'Draw the Area boundary inside the Place, or use Device GPS to collect its points.'
            );

            if (!facilityMode()) geometry?.renderEditableShape();
            syncFacilityControls();
            renderExistingLayers();
        };

    const clearExistingLayers =
        () => {
            existingLayers.forEach(
                (layer) => {
                    map.removeLayer(
                        layer
                    );
                }
            );

            existingLayers =
                [];
        };

    const renderExistingLayers =
        () => {
            clearExistingLayers();

            features.forEach(
                (feature) => {
                    if (
                        Number(feature.id)
                        === selectedFeatureId
                        && (feature.feature_type!=='place_boundary' || (editorMode==='place' && geometry?.getShapeLayer()))
                    ) {
                        return;
                    }

                    // An Area can exist before its map point or boundary.
                    // Show it in the record list, but never create fake
                    // Leaflet geometry or an invented map marker.
                    if (!feature.geometry) {
                        return;
                    }

                    const style =
                        featureStyles[
                            feature.feature_type
                        ]
                        || featureStyles
                            .camping_area;

                    const layer =
                        L.geoJSON(
                            feature.geometry,
                            {
                                pointToLayer: (_, latlng) => L.marker(latlng, {
                                    icon:sharedMarkers.featureIcon(L,feature,placeRecord),
                                    bubblingMouseEvents:false
                                }),
                                style: {
                                    color:
                                        style.color,

                                    weight:
                                        feature.feature_type==='place_boundary'?3:2,

                                    opacity:
                                        feature.feature_type==='place_boundary'?1:.78,

                                    fillColor:
                                        style.fillColor,

                                    fillOpacity:
                                        .13
                                }
                            }
                        ).addTo(
                            map
                        );

                    if (feature.feature_type === 'facility_area') {
                        layer.bindTooltip(String(feature.label || 'Resource Area'));
                    }
                    layer.on(
                        'click',
                        (event) => {
                            if (handlePointPlacement(event)) return;
                            if (resourceBusy) return;
                            featureState
                                ?.chooseFeature(
                                    Number(
                                        feature.id
                                    )
                                );
                        }
                    );

                    existingLayers.push(
                        layer
                    );
                }
            );

            siteLayers.forEach(
                (layer) => {
                    map.removeLayer(
                        layer
                    );
                }
            );

            siteLayers =
                [];
            renderResourceLayers();
            if (fitAllAreasButton && resourcePoints.some(row=>row.has_coordinates)) fitAllAreasButton.disabled = false;

            campsites.forEach(
                (site) => {
                    const lat =
                        Number(
                            site.latitude
                        );

                    const lng =
                        Number(
                            site.longitude
                        );

                    if (!siteHasSavedPoint(site)) {
                        return;
                    }

                    const selected = editorMode === 'site'
                        && Number(siteTarget?.value || 0) === Number(site.id);

                    const marker = L.marker([lat,lng], {
                        icon:sharedMarkers.icon(L,'site',sharedMarkers.siteRecord(site), {
                            className:'llama-marker-shell'+(selected?' is-map-selected':'')
                        }),
                        bubblingMouseEvents:false,zIndexOffset:selected?500:0
                    }).addTo(map);

                    marker.bindTooltip(
                        String(
                            site.display_name
                            || site.site_code
                            || site.site_name
                            || `Site ${site.id}`
                        ),
                        {
                            direction:
                                'top'
                        }
                    );

                    marker.on(
                        'click',
                        (event) => {
                            if (handlePointPlacement(event)) return;
                            if (resourceBusy) return;
                            if (
                                dirty
                                && !window.confirm(
                                    'Discard the unsaved map changes?'
                                )
                            ) {
                                return;
                            }

                            setDirty(
                                false
                            );

                            setMode(
                                'site',
                                {
                                    siteId:
                                        Number(
                                            site.id
                                        )
                                }
                            );
                        }
                    );

                    siteLayers.push(
                        marker
                    );
                }
            );
        };

    /*
     * The unified editor no longer creates Site polygons or edits pricing.
     * Site locations use canonical campsite coordinates, while pricing remains
     * owned by the pricing/reporting workflows.
     */
    siteFields = null;
    pricing = null;

    geometry =
        modules.createGeometryEditor({
            editor,
            map,
            mapElement,
            leaflet:
                L,
            featureType,
            drawButton,
            finishButton,
            undoButton,
            saveButton,
            deleteButton,
            moveAreaButton,
            revertFeatureButton,
            pointCount,
            selectedPointPanel,
            selectedPointNumber,
            selectedPointLatitude,
            selectedPointLongitude,
            selectedPointSource,
            removePointButton,
            useGpsPointButton,

            getFeatures:
                () =>
                    features,

            getSelectedFeatureId:
                () =>
                    selectedFeatureId,

            getDirty:
                () =>
                    dirty,

            getGpsPosition:
                () =>
                    gps
                        ?.getGpsPosition()
                    || null,

            getFeatureStyle:
                (type) =>
                    featureStyles[type]
                    || featureStyles
                        .camping_area,

            setDirty,
            setStatus,
            setHelp,

            selectFeature:
                (id) =>
                    featureState
                        ?.selectFeature(
                            id
                        ),

            resetEditor:
                (keepStatus) =>
                    featureState
                        ?.resetEditor(
                            keepStatus
                        ),

            onSummaryChanged:
                syncFeatureSummary
        });

    gps =
        modules.createGps({
            editor,
            map,
            leaflet:
                L,
            setStatus,

            syncSelectedPointPanel:
                () =>
                    geometry
                        .syncSelectedPointPanel(),

            addGpsPoint:
                (position) => {
                    if (
                        editorMode === 'site'
                    ) {
                        setSitePoint(
                            position.lat,
                            position.lng,
                            true
                        );

                        if (sitePointStatus) {
                            sitePointStatus.textContent =
                                position.accuracy === null
                                    ? 'Device GPS point captured.'
                                    : `Device GPS point captured at ±${Math.round(position.accuracy)} m accuracy.`;
                        }

                        return;
                    }

                    if (resourceMode()) {
                        setResourcePoint(position.lat,position.lng,true);
                        return;
                    }
                    if (facilityMode()) {
                        setFacilityPoint(position.lat, position.lng, true);
                        return;
                    }
                    geometry.addGpsPoint(position);
                }
        });

    featureState =
        modules.createFeatureState({
            map,
            leaflet:
                L,
            featureType,
            featureLabel,
            featureList,
            fitAllAreasButton,
            drawButton,
            finishButton,
            undoButton,
            saveButton,
            deleteButton,
            moveAreaButton,

            getAdditionalPoints: () => [...roadReferenceBounds(), ...[...resourcePoints,...campsites].filter(row => row.latitude !== null && row.longitude !== null && Number.isFinite(Number(row.latitude)) && Number.isFinite(Number(row.longitude)) && (Number(row.latitude)!==0 || Number(row.longitude)!==0)).map(row=>[Number(row.latitude),Number(row.longitude)])],
            getFeatures:
                () =>
                    features,

            getSelectedFeatureId:
                () =>
                    selectedFeatureId,

            setSelectedFeatureId:
                (value) => {
                    selectedFeatureId =
                        Number(value)
                        || 0;
                },

            getDirty:
                () =>
                    dirty,

            setDirty,
            syncAreaDetailFields,
            syncSiteFields:
                () => {},
            syncSiteClasses:
                () => {},
            syncRates:
                () => {},
            clearSiteClasses:
                () => {},
            clearRates:
                () => {},

            setGeometry:
                (
                    points,
                    metadata
                ) =>
                    geometry
                        .setGeometry(
                            points,
                            metadata
                        ),

            clearGeometry:
                () =>
                    geometry
                        .clearGeometry(),

            getShapeLayer:
                () =>
                    geometry
                        .getShapeLayer(),

            syncFeatureSummary,
            setHelp,
            setStatus,
            renderExistingLayers,
            areaUseLabels,
            feeStatusLabels,
            overnightStatusLabels,

            getSiteDetailLabels:
                () => [],

            rateMoney:
                () => '',

            onFeatureSelected:
                (feature) => {
                    const type =
                        String(
                            feature?.feature_type
                            || ''
                        );

                    if (
                        type === 'place_boundary'
                    ) {
                        setMode(
                            'place',
                            {
                                keepLabel:
                                    true
                            }
                        );

                        return;
                    }

                    if (
                        type === 'camping_area'
                        || type === 'parking_area'
                        || type === 'facility_area'
                    ) {
                        if (areaFeatureType) {
                            areaFeatureType.value =
                                type;
                        }

                        setMode(
                            'area',
                            {
                                keepLabel:
                                    true,

                                areaDetails:
                                    feature?.area_details
                                    || {}
                            }
                        );
                        if (type === 'facility_area') {
                            // Unmapped facilities already have a saved name
                            // and kind. Preserve both when mapping later.
                            if (facilityName) facilityName.value = String(feature.label || '');
                            if (facilityKind) facilityKind.value = String(feature.metadata?.facility_kind || '');
                            if (feature.geometry?.type === 'Point') {
                                const [lng, lat] = feature.geometry.coordinates || [];
                                if (Number.isFinite(Number(lat)) && Number.isFinite(Number(lng))) {
                                    setFacilityPoint(Number(lat), Number(lng));
                                    setDirty(false);
                                }
                            }
                        }
                    }
                },

            onEditorReset:
                () => {
                    if (
                        editorMode !== 'site'
                    ) {
                        setMode(
                            editorMode
                        );
                    }
                }
        });

    const request =
        async (payload) => {
            const response =
                await fetch(
                    '/api/place-map-features.php',
                    {
                        method:
                            'POST',

                        credentials:
                            'same-origin',

                        headers: {
                            'Content-Type':
                                'application/json',

                            Accept:
                                'application/json'
                        },

                        body:
                            JSON.stringify({
                                slug,
                                csrf_token:
                                    csrfToken,
                                ...payload
                            })
                    }
                );

            const data =
                await response
                    .json()
                    .catch(
                        () => null
                    );

            if (
                !response.ok
                || !data
                || data.ok !== true
            ) {
                throw new Error(
                    data?.error
                    || 'The mapped area request failed.'
                );
            }

            return data;
        };

    const applyApiState =
        (data) => {
            // Partial mutation responses must not clear unrelated records.
            if (Array.isArray(data.road_reference)) setRoadReference(data.road_reference);
            if (Array.isArray(data.features)) features = data.features;
            if (Array.isArray(data.campsites)) campsites = data.campsites;

            if (Array.isArray(data.resource_points)) resourcePoints = data.resource_points;
            if (typeof data.can_edit_resource_pins === 'boolean') canEditResourcePins = data.can_edit_resource_pins;
            if (typeof data.can_manage_nearby_resources === 'boolean') {
                canManageNearby = data.can_manage_nearby_resources && !!nearbyPanel;
                if (nearbyPanel) nearbyPanel.hidden = !canManageNearby;
                scheduleNearbyLookup();
            }
            if (typeof data.can_delete_site === 'boolean') {
                canDeleteSite = data.can_delete_site;
            }
            syncDeleteSiteButton();
            if (Array.isArray(data.features)) osmBoundaryLoaded=true;
            syncOsmBoundaryButton();
        };

    const writeResourcePoint = async (clear = false) => {
        if (!resourceMode() || !canEditResourcePins || resourceBusy) return;
        const row = currentResource();
        if (clear && (!row?.has_coordinates || !window.confirm('Remove this Resource pin? The Resource, photos and reports will remain.'))) return;
        if (!clear && (!resourceLat.value.trim() || !resourceLng.value.trim())) {
            setStatus('Choose the Resource location first.',true); return;
        }
        if (!clear && !row && (!resourceName.value.trim() || !resourceType.value || !resourceService.value)) {
            setStatus('Enter the Resource name, type and Service.',true); return;
        }
        resourceBusy = true;
        syncResourceButtons();
        try {
            const data = await request({
                action:clear?'clear_resource_point':'save_resource_point',
                resource_id:row?.id || 0, expected_latitude:row?.latitude ?? null, expected_longitude:row?.longitude ?? null,
                latitude:resourceLat.value.trim(),longitude:resourceLng.value.trim(),
                name:resourceName.value.trim(),resource_type:resourceType.value,service_type:resourceService.value
            });
            resourcePoints = data.resource_points;
            syncResourceTarget(data.resource_id);
            const saved = currentResource();
            if (!clear && saved?.has_coordinates) {
                resourceBusy = false;
                setResourcePoint(saved.latitude,saved.longitude);
                setDirty(false);
            }
            renderExistingLayers();
            setStatus(clear?'Resource pin removed. Resource information retained.':'Resource point saved.');
        } catch (error) {
            setStatus(error.message || 'The Resource location could not be saved.',true);
        } finally {
            resourceBusy=false;
            syncResourceButtons();
        }
    };
    const saveFacilityPoint = async () => {
        if (!facilityMode()) return;
        const label = String(facilityName?.value || '').trim();
        const kind = String(facilityKind?.value || '').trim();
        const latText = String(facilityLat?.value || '').trim();
        const lngText = String(facilityLng?.value || '').trim();
        const lat = Number(latText), lng = Number(lngText);
        if (!kind) {
            setStatus('Choose the type of facility first.', true);
            facilityKind?.focus();
            return;
        }
        if (!label) {
            setStatus('Name this facility Area first.', true);
            facilityName?.focus();
            return;
        }
        if (!latText || !lngText || !Number.isFinite(lat) || !Number.isFinite(lng)
            || lat < -90 || lat > 90 || lng < -180 || lng > 180
            || (lat === 0 && lng === 0)) {
            setStatus('Choose valid Area coordinates.', true);
            return;
        }
        facilitySaveButton.disabled = true;
        setStatus('Saving Area point...');
        try {
            const result = await request({
                action: 'save',
                feature_id: selectedFeatureId,
                feature_type: 'facility_area',
                label,
                geometry: {type: 'Point', coordinates: [lng, lat]},
                area_details: {},
                metadata: { facility_kind: kind },
                source_type: 'manual'
            });
            applyApiState(result);
            clearFacilityPreview();
            const savedId = Number(result.feature_id || 0);
            featureState.resetEditor(true);
            if (savedId) featureState.selectFeature(savedId);
            setDirty(false);
            setStatus('Resource Area point saved.');
        } catch (error) {
            setStatus(error.message || 'Area point could not be saved.', true);
        } finally {
            facilitySaveButton.disabled = false;
        }
    };

    const saveFeature =
        async () => {
            if (osmBoundaryBusy) return;
            const geometryPayload =
                geometry
                    .geometryPayload();

            if (!geometryPayload) {
                setStatus(
                    'Draw at least three points first.',
                    true
                );

                return;
            }

            if (saveButton) {
                saveButton.disabled =
                    true;
            }

            setStatus(
                editorMode === 'place'
                    ? 'Saving Place boundary...'
                    : 'Saving Area...'
            );

            try {
                const source =
                    geometry
                        .sourcePayload();

                const data =
                    await request({
                        action:
                            'save',

                        feature_id:
                            selectedFeatureId,

                        // A Place perimeter must never silently become an
                        // Area because the hidden feature type is unset.
                        feature_type:
                            editorMode === 'place'
                                ? 'place_boundary'
                                : (
                                    areaFeatureType?.value === 'parking_area'
                                        ? 'parking_area'
                                        : 'camping_area'
                                ),

                        label:
                            featureLabel?.value
                            || '',

                        area_details:
                            areaDetailsPayload(),

                        geometry:
                            geometryPayload,

                        ...source
                    });

                applyApiState(
                    data
                );

                const savedId =
                    Number(
                        data.feature_id
                        || 0
                    );

                featureState
                    .resetEditor(
                        true
                    );

                if (savedId > 0) {
                    featureState
                        .selectFeature(
                            savedId
                        );
                }

                setStatus(
                    editorMode === 'place'
                        ? 'Place boundary saved.'
                        : 'Area saved.'
                );

            } catch (error) {
                if (saveButton) {
                    saveButton.disabled =
                        false;
                }

                setStatus(
                    error.message
                    || 'The mapped area could not be saved.',
                    true
                );
            }
        };

    const adminReturn = editor.querySelector('[data-map-admin-return]');
    const linkToSiteReport = (siteId) => {
        if (!adminReturn || siteId < 1) return;
        const url = new URL(adminReturn.href);
        url.searchParams.set('site_id', String(siteId));
        url.hash = 'admin-site-report';
        adminReturn.href = url.toString();
        adminReturn.textContent = 'Edit Site report';
    };

    const saveSitePoint =
        async () => {
            const latText =
                String(
                    siteLatitude?.value
                    || ''
                ).trim();

            const lngText =
                String(
                    siteLongitude?.value
                    || ''
                ).trim();

            const lat =
                Number(
                    latText
                );

            const lng =
                Number(
                    lngText
                );

            if (
                latText === ''
                || lngText === ''
                || !Number.isFinite(lat)
                || !Number.isFinite(lng)
            ) {
                setStatus(
                    'Place the Site point first.',
                    true
                );

                return;
            }

            const targetValue =
                String(
                    siteTarget?.value
                    || 'new'
                );

            const creating =
                targetValue === 'new';

            const nextName =
                String(
                    siteName?.value
                    || ''
                ).trim();

            if (
                creating
                && nextName === ''
            ) {
                setStatus(
                    'Enter a name for the new Site.',
                    true
                );

                siteName?.focus();

                return;
            }

            saveSitePointButton.disabled =
                true;

            setStatus(
                'Saving Site point...'
            );

            try {
                const data =
                    await request({
                        action:
                            'save_site_point',

                        site_id:
                            creating
                                ? 0
                                : Number(
                                    targetValue
                                ),

                        site_name:
                            creating
                                ? nextName
                                : '',

                        latitude:
                            latText,

                        longitude:
                            lngText
                    });

                applyApiState(
                    data
                );

                const savedId =
                    Number(
                        data.site_id
                        || 0
                    );
                linkToSiteReport(savedId);

                syncSiteOptions(
                    savedId > 0
                        ? savedId
                        : null
                );

                renderExistingLayers();

                setStatus(
                    'Site point saved.'
                );

                if (sitePointStatus) {
                    sitePointStatus.textContent =
                        'This Site now has an exact map location.';
                }

            } catch (error) {
                saveSitePointButton.disabled =
                    false;

                setStatus(
                    error.message
                    || 'The Site point could not be saved.',
                    true
                );
            }
        };

    renameSave?.addEventListener('click',async()=>{
        const site=currentSite();
        if(!site||!canDeleteSite||renamingSite||sitePreviewMarker)return;
        const name=String(siteName?.value||'').trim(),code=String(renameCode?.value||'').trim();
        if(!name&&!code)return;
        renamingSite=true;syncRenameButton();
        try{
            const data=await request({action:'rename_site',site_id:Number(site.id),site_name:name,site_code:code});
            applyApiState(data);
            // Refresh the renamed option without discarding another Site's draft.
            const saved=campsites.find(row=>Number(row.id)===Number(site.id));
            const option=Array.from(siteTarget?.options||[]).find(row=>Number(row.value)===Number(site.id));
            if(option&&saved)option.textContent=String(saved.display_name||saved.site_code||saved.site_name||'Site '+saved.id);
            if(editorMode==='site'&&Number(currentSite()?.id)===Number(site.id)&&!sitePreviewMarker&&String(siteName?.value||'').trim()===name&&String(renameCode?.value||'').trim()===code)syncSiteOptions(site.id);
            renderExistingLayers();
            setStatus('Site name saved.');
        }catch(error){setStatus(error.message||'Could not save Site name.',true);}
        finally{renamingSite=false;syncRenameButton();}
    });

    const removeSiteOutline=async()=>{
        const site=currentSite();
        if(!canDeleteSite||!siteHasSavedPoint(site)||!site.map_feature_id||removingSiteOutline||sitePreviewMarker)return;
        const outline=features.find(f=>Number(f.id)===Number(site.map_feature_id)&&f.feature_type==='camping_site'&&f.geometry?.type==='Polygon');
        if(!outline)return;
        if(!window.confirm('Remove the old outline for '+String(site.display_name||site.site_name||'this Site')+'? The Site, its GPS pin, photos and reports will remain.'))return;
        removingSiteOutline=true;syncSiteOutlineButton();
        if(deleteSiteButton)deleteSiteButton.disabled=true;
        setStatus('Removing legacy Site outline…');
        try{
            const data=await request({action:'remove_site_outline',site_id:Number(site.id),feature_id:Number(outline.id)});
            applyApiState(data);
            geometry?.clearGeometry();
            selectedFeatureId=0;
            featureState.resetEditor(true);
            setMode('site',{siteId:Number(site.id)});
            setStatus('Site outline removed. The original Site and GPS pin are unchanged.');
        }catch(error){setStatus(error.message||'The Site outline could not be removed.',true);}
        finally{removingSiteOutline=false;if(deleteSiteButton)deleteSiteButton.disabled=false;syncDeleteSiteButton();}
    };
    removeSiteOutlineButton?.addEventListener('click',removeSiteOutline);

    const deleteSitePermanently = async () => {
        const site = currentSite();
        if (!canDeleteSite || !site || !deleteSiteButton || removingSiteOutline) return;

        const id = Number(site.id);
        const name = String(site.display_name || site.site_name || 'Site');
        const required = `DELETE SITE ${id}`;
        const answer = window.prompt(
            `PERMANENTLY delete "${name}" (Site #${id})?\n\n`
            + 'This deletes the Site record, its reports, photos, and associated data. '
            + 'It cannot be undone. The parent Place and other Sites will remain.\n\n'
            + `Type ${required} to confirm:`
        );
        if (answer === null) return;
        if (answer.trim() !== required) {
            setStatus('Site deletion canceled. Confirmation did not match.', true);
            return;
        }

        deleteSiteButton.disabled = true;
        setStatus(`Deleting "${name}" and its Site data...`);
        try {
            const data = await request({
                action: 'delete_site',
                site_id: id,
                confirmation: required
            });
            clearSitePreview();
            applyApiState(data);
            syncSiteOptions('new');
            renderExistingLayers();
            if (adminReturn) {
                const url = new URL(adminReturn.href);
                url.searchParams.delete('site_id');
                adminReturn.href = url.toString();
                adminReturn.textContent = 'Return to Place report';
            }
            setStatus(`Site "${name}" (#${id}) permanently deleted.`);
        } catch (error) {
            setStatus(error.message || 'Site deletion failed. No Site data was deleted.', true);
        } finally {
            deleteSiteButton.disabled = false;
            syncDeleteSiteButton();
        }
    };

    const deleteFeature =
        async () => {
            if (
                selectedFeatureId
                < 1
            ) {
                return;
            }

            if (
                !window.confirm(
                    'Delete this mapped area?'
                )
            ) {
                return;
            }

            if (deleteButton) {
                deleteButton.disabled =
                    true;
            }

            setStatus(
                'Deleting mapped area...'
            );

            try {
                const data =
                    await request({
                        action:
                            'delete',

                        feature_id:
                            selectedFeatureId
                    });

                applyApiState(
                    data
                );
                syncSiteOptions();

                featureState
                    .resetEditor(
                        true
                    );

                setStatus(
                    'Mapped area deleted.'
                );

            } catch (error) {
                if (deleteButton) {
                    deleteButton.disabled =
                        false;
                }

                setStatus(
                    error.message
                    || 'The mapped area could not be deleted.',
                    true
                );
            }
        };

    const requestedSiteId = Number(new URLSearchParams(window.location.search).get('site_id'));
    const requestedFeatureId =
        Math.max(
            0,
            Number.parseInt(
                new URLSearchParams(
                    window.location.search
                ).get(
                    'feature'
                )
                || '0',
                10
            )
            || 0
        );

    const loadFeatures =
        async () => {
            setStatus(
                'Loading map records...'
            );

            try {
                const response =
                    await fetch(
                        apiUrl,
                        {
                            credentials:
                                'same-origin',

                            headers: {
                                Accept:
                                    'application/json'
                            }
                        }
                    );

                const data =
                    await response
                        .json();

                if (
                    !response.ok
                    || data.ok !== true
                ) {
                    throw new Error(
                        data.error
                        || 'Map records could not be loaded.'
                    );
                }

                applyApiState(
                    data
                );
                if (placePinEdit) placePinEdit.disabled = false;

                syncSiteOptions();

                featureState
                    .resetEditor(
                        true
                    );

                if (campsites.some(site => Number(site.id) === requestedSiteId)) {
                    setMode('site', {siteId: requestedSiteId});
                    linkToSiteReport(requestedSiteId);
                    setStatus('Site location loaded.');
                    return;
                }

                const requestedFeature =
                    requestedFeatureId > 0
                        ? features.find(
                            (feature) =>
                                Number(
                                    feature.id
                                )
                                === requestedFeatureId
                        )
                        : null;

                if (requestedFeature) {
                    featureState
                        .selectFeature(
                            requestedFeatureId
                        );

                    setStatus(
                        'Map record loaded.'
                    );

                    return;
                }

                const placeBoundary =
                    features.find(
                        (feature) =>
                            feature.feature_type
                            === 'place_boundary'
                    )
                    || null;

                if (placeBoundary) {
                    featureState
                        .selectFeature(
                            Number(
                                placeBoundary.id
                            )
                        );
                } else {
                    setMode(
                        'place'
                    );
                }

                featureState
                    .fitAllAreas();

                setStatus('');

            } catch (error) {
                setStatus(
                    error.message
                    || 'Map records could not be loaded.',
                    true
                );
            }
        };

    // Map objects receive clicks before the map itself. An armed pin tool
    // must consume that click before a saved boundary or marker changes modes.
    const handlePointPlacement = (event) => {
        if (osmBoundaryBusy) {
            L.DomEvent.stopPropagation(event);
            return true;
        }
        if (placePinEditing) {
            L.DomEvent.stopPropagation(event);
            if (!placePinBusy) setPlacePin(event.latlng);
            return true;
        }
        if (editorMode === 'site' && sitePicking) {
            L.DomEvent.stopPropagation(event);
            sitePicking = false;
            sitePickButton?.classList.remove('is-active');
            setSitePoint(event.latlng.lat, event.latlng.lng);

            if (sitePointStatus) {
                sitePointStatus.textContent =
                    'Site point selected. Save the Site point when it is correct.';
            }
            return true;
        }

        if (resourceMode() && resourcePicking) {
            L.DomEvent.stopPropagation(event);
            setResourcePoint(event.latlng.lat, event.latlng.lng);
            return true;
        }

        if (facilityMode() && facilityPicking) {
            L.DomEvent.stopPropagation(event);
            facilityPicking = false;
            facilityPickButton?.classList.remove('is-active');
            setFacilityPoint(event.latlng.lat, event.latlng.lng);
            return true;
        }

        return false;
    };

    map.on(
        'click',
        (event) => {
            if (handlePointPlacement(event)) return;
            if (editorMode === 'site' || resourceMode() || facilityMode()) return;
            geometry.addManualPoint(event.latlng);
        }
    );

    placePinEdit?.addEventListener('click', () => {
        if (osmBoundaryBusy || editor.dataset.canEditPlacePin !== '1' || editorMode !== 'place' || placePinEditing || resourceBusy) return;
        if (dirty || drawButton?.disabled) {
            setStatus('Save or discard the current boundary changes before moving the Place pin.',true);
            return;
        }
        placePinEditing = true;
        editor.setAttribute('data-place-pin-editing','1');
        if (selectionCard) selectionCard.inert = true;
        map.removeLayer(placeMarker);
        placePinPreview = L.marker(savedPlacePoint, {
            icon:sharedMarkers.icon(L,'place',placeRecord), draggable:true, zIndexOffset:1000
        }).addTo(map);
        placePinPreview.getElement()?.classList.add('is-place-pin-preview');
        placePinPreview.on('dragend', () => setPlacePin(placePinPreview.getLatLng()));
        placePinPreview.on('click', event => L.DomEvent.stopPropagation(event));
        placePinEdit.hidden = true;
        placePinSave.hidden = false;
        placePinCancel.hidden = false;
        placePinPanel.hidden = false;
        placePinStatus.textContent = '';
        syncPlacePin();
    });
    placePinCancel?.addEventListener('click', () => {
        if (!placePinBusy) closePlacePin();
    });
    placePinSave?.addEventListener('click', async () => {
        if (!placePinEditing || placePinBusy || !placePinPreview || placePinSave.disabled) return;
        const point = placePinPreview.getLatLng();
        placePinBusy = true;
        placePinCancel.disabled = true;
        placePinPreview.dragging.disable();
        syncPlacePin();
        placePinStatus.textContent = 'Saving Place coordinates…';
        try {
            const data = await request({
                action:'save_place_point', latitude:point.lat.toFixed(7), longitude:point.lng.toFixed(7),
                expected_latitude:savedPlacePoint.lat, expected_longitude:savedPlacePoint.lng
            });
            savedPlacePoint = L.latLng(data.latitude,data.longitude);
            editor.dataset.placeLatitude = String(data.latitude);
            editor.dataset.placeLongitude = String(data.longitude);
            closePlacePin();
            setStatus('Place pin saved. Place coordinates updated.');
        } catch (error) {
            placePinStatus.textContent = error.message || 'The Place pin could not be saved.';
        } finally {
            placePinBusy = false;
            placePinCancel.disabled = false;
            placePinPreview?.dragging.enable();
            syncPlacePin();
        }
    });

    showBoundaryButton?.addEventListener('click',()=>{
        const saved=savedPlaceBoundaries();
        if (!saved.length) return;
        // Fit only the saved outline, not the Place pin, Sites or nearby Resources.
        const bounds=L.latLngBounds([]);
        for (const feature of saved) bounds.extend(L.geoJSON(feature.geometry).getBounds());
        if (!bounds.isValid()) {
            setOsmBoundaryStatus('The saved outline cannot be displayed. Existing geometry was not changed.',true);
            return;
        }
        renderExistingLayers();
        map.fitBounds(bounds,{padding:[35,35],maxZoom:20});
        setOsmBoundaryStatus('Showing saved Place boundary ('+saved.map(f=>'#'+f.id).join(', ')+').');
    });

    osmBoundaryButton?.addEventListener('click',async ()=>{
        if (osmBoundaryBusy || dirty || placePinEditing || !osmBoundaryLoaded || editorMode!=='place' || features.some(f=>f.feature_type==='place_boundary')) return;
        osmBoundaryBusy=true;
        const drawWasDisabled=drawButton?.disabled;
        const pinWasDisabled=placePinEdit?.disabled;
        if (drawButton) drawButton.disabled=true;
        if (placePinEdit) placePinEdit.disabled=true;
        syncOsmBoundaryButton();
        setOsmBoundaryStatus('Checking published campground boundaries…');
        try {
            const data=await request({action:'import_osm_boundary'});
            applyApiState(data);
            osmBoundaryBusy=false;
            if (['imported','existing_boundary'].includes(data.boundary_state) && !dirty) {
                const boundary=features.find(f=>f.feature_type==='place_boundary');
                if (boundary) {
                    featureState.resetEditor(true);
                    featureState.selectFeature(Number(boundary.id));
                    featureState.fitAllAreas();
                }
            }
            renderExistingLayers();
            const success=['imported','existing_boundary'].includes(data.boundary_state);
            const visibleBoundary=features.some(f=>f.feature_type==='place_boundary');
            setOsmBoundaryStatus(success && !visibleBoundary
                ? 'The server reported a saved boundary, but the editor did not receive it. Reload to verify.'
                : (data.message || 'No boundary import result was returned.'), !success || !visibleBoundary);
        } catch(error) {
            setOsmBoundaryStatus((error.message||'Boundary lookup could not be completed.')+' Reload the editor to check whether a boundary was saved.',true);
        } finally {
            osmBoundaryBusy=false;
            if (drawButton && !features.some(f=>f.feature_type==='place_boundary')) drawButton.disabled=!!drawWasDisabled;
            if (placePinEdit) placePinEdit.disabled=!!pinWasDisabled;
            syncOsmBoundaryButton();
        }
    });

    saveButton
        ?.addEventListener(
            'click',
            saveFeature
        );

    saveSitePointButton
        ?.addEventListener(
            'click',
            saveSitePoint
        );

    discardSitePointButton
        ?.addEventListener(
            'click',
            discardSitePoint
        );

    deleteSiteButton
        ?.addEventListener(
            'click',
            deleteSitePermanently
        );
    if (nearbyPanel) {
        map.on('moveend',scheduleNearbyLookup);
        nearbyToggle?.addEventListener('change',()=>{
            if (!nearbyToggle.checked) {
                selectedNearby.clear();refreshNearbySelection();
                map.closePopup?.();
                nearbyStatus.textContent='Nearby Resources hidden.';
            }
            scheduleNearbyLookup();
        });
        nearbyAttach?.addEventListener('click',()=>changeNearby('attach_resources',[...selectedNearby.values()]));
        nearbyClear?.addEventListener('click',()=>{selectedNearby.clear();refreshNearbySelection();});
        resourceDetach?.addEventListener('click',()=>{
            const row=currentResource();
            if (row) changeNearby('detach_resource',[row]);
        });
    }
    resourceTarget?.addEventListener('change', () => {
        // The old selection is retained independently of the select's change event.
        if (dirty && !window.confirm('Discard unsaved Resource changes?')) {
            resourceTarget.value = resourceTarget.dataset.previous || 'new';
            return;
        }
        syncResourceTarget(resourceTarget.value);
        const row = currentResource();
        if (row?.has_coordinates && canEditResourcePins) {
            setResourcePoint(row.latitude,row.longitude);
            setDirty(false);
        }
        syncResourceButtons();
        renderExistingLayers();
    });
    resourcePick?.addEventListener('click', () => {
        if (!canEditResourcePins || resourceBusy) return;
        resourcePicking = !resourcePicking;
        resourcePick.classList.toggle('is-active',resourcePicking);
        resourceStatus.textContent = resourcePicking?'Tap the Resource location on the map.':'Point placement canceled.';
    });
    resourceSave?.addEventListener('click', () => writeResourcePoint());
    resourceRemove?.addEventListener('click', () => writeResourcePoint(true));
    resourceDiscard?.addEventListener('click', () => setMode('resource',{resourceId:currentResource()?.id || 'new'}));
    for (const field of [resourceLat,resourceLng]) field?.addEventListener('change', () => {
        setDirty(true);
        syncResourceButtons();
        if (resourceLat.value.trim() && resourceLng.value.trim()) setResourcePoint(Number(resourceLat.value),Number(resourceLng.value));
    });
    for (const field of [resourceName,resourceType,resourceService]) field?.addEventListener('input', () => {
        setDirty(true);syncResourceButtons();
        if (resourcePreview && !currentResource()) resourcePreview.setIcon(sharedMarkers.icon(L,'attached',{
            resource_type:resourceType.value,service_type:resourceService.value
        },{className:'llama-marker-shell is-map-preview'}));
    });
    facilitySaveButton?.addEventListener('click', saveFacilityPoint);
    facilityNewButton?.addEventListener('click', () => {
        if (dirty && !window.confirm('Discard unsaved facility changes?')) return;
        clearFacilityPreview();
        facilityPicking = false;
        featureState.resetEditor(true);
        if (areaFeatureType) areaFeatureType.value = 'facility_area';
        setMode('area');
        if (facilityName) facilityName.value = '';
        if (facilityKind) facilityKind.value = '';
        if (facilityLat) facilityLat.value = '';
        if (facilityLng) facilityLng.value = '';
        setDirty(false);
        facilityStatus.textContent = 'New facility. Choose a point and give it a name.';
    });
    facilityPickButton?.addEventListener('click', () => {
        if (!facilityMode()) return;
        facilityPicking = !facilityPicking;
        facilityPickButton.classList.toggle('is-active', facilityPicking);
        facilityStatus.textContent = facilityPicking
            ? 'Tap the facility location on the map.'
            : 'Point placement canceled.';
    });
    for (const field of [facilityLat, facilityLng]) {
        field?.addEventListener('change', () => {
            if (String(facilityLat?.value || '').trim() && String(facilityLng?.value || '').trim()) {
                setFacilityPoint(Number(facilityLat.value), Number(facilityLng.value));
            }
        });
    }
    facilityName?.addEventListener('input', () => setDirty(true));
    facilityKind?.addEventListener('change', () => setDirty(true));

    deleteButton
        ?.addEventListener(
            'click',
            deleteFeature
        );

    newButton
        ?.addEventListener(
            'click',
            () => {
                if (
                    dirty
                    && !window.confirm(
                        'Discard the unsaved map changes?'
                    )
                ) {
                    return;
                }

                featureState
                    .resetEditor();

                setMode(
                    editorMode
                );
            }
        );

    modeButtons.forEach(
        (button) => {
            button.addEventListener(
                'click',
                () => {
                    if (resourceBusy) return;
                    const nextMode =
                        String(
                            button.dataset
                                .mapModeButton
                            || ''
                        );

                    if (
                        nextMode === editorMode
                    ) {
                        return;
                    }

                    if (
                        dirty
                        && !window.confirm(
                            'Discard the unsaved map changes?'
                        )
                    ) {
                        return;
                    }

                    setDirty(
                        false
                    );

                    if (
                        nextMode === 'site'
                    ) {
                        setMode(
                            'site'
                        );

                        return;
                    }

                    if (nextMode === 'resource') {
                        setMode('resource',{resourceId:resourceTarget?.dataset.previous || resourcePoints[0]?.id || 'new'});
                        return;
                    }
                    featureState
                        .resetEditor(
                            true
                        );

                    setMode(
                        nextMode
                    );

                    if (nextMode === 'area') {
                        // Match Site selection: opening Areas chooses an
                        // existing Area rather than leaving the editor on a
                        // generic Place or an empty selection.
                        const firstArea = features.find(item =>
                            ['camping_area', 'parking_area', 'facility_area']
                                .includes(String(item.feature_type || '')));
                        if (firstArea) {
                            featureState.selectFeature(Number(firstArea.id));
                        }
                    }
                }
            );
        }
    );

    areaFeatureType
        ?.addEventListener(
            'change',
            () => {
                if (
                    editorMode !== 'area'
                ) {
                    return;
                }

                featureType.value =
                    areaFeatureType.value;

                syncAreaDetailFields();
                setDirty(
                    true
                );

                syncFacilityControls();
                if (!facilityMode()) geometry.renderEditableShape();
                featureState.renderFeatureList();
            }
        );

    sitePickButton
        ?.addEventListener(
            'click',
            () => {
                if (
                    editorMode !== 'site'
                ) {
                    return;
                }

                sitePicking =
                    !sitePicking;

                sitePickButton.classList
                    .toggle(
                        'is-active',
                        sitePicking
                    );

                if (sitePointStatus) {
                    sitePointStatus.textContent =
                        sitePicking
                            ? 'Tap the exact Site location on the map.'
                            : 'Site pin placement canceled.';
                }
            }
        );

    siteTarget
        ?.addEventListener(
            'change',
            () => {
                syncSiteTarget();
                renderExistingLayers();
            }
        );

    const previewTypedSitePoint =
        () => {
            const lat =
                Number(
                    siteLatitude?.value
                );

            const lng =
                Number(
                    siteLongitude?.value
                );

            if (
                String(
                    siteLatitude?.value
                    || ''
                ).trim() !== ''
                && String(
                    siteLongitude?.value
                    || ''
                ).trim() !== ''
                && Number.isFinite(lat)
                && Number.isFinite(lng)
            ) {
                setSitePoint(
                    lat,
                    lng
                );
            }
        };

    siteLatitude
        ?.addEventListener(
            'change',
            previewTypedSitePoint
        );

    siteLongitude
        ?.addEventListener(
            'change',
            previewTypedSitePoint
        );

    [
        areaUse,
        overnightStatus
    ].forEach(
        (control) => {
            control
                ?.addEventListener(
                    'change',
                    () => {
                        setDirty(
                            true
                        );

                        featureState
                            .renderFeatureList();
                    }
                );
        }
    );

    featureLabel
        ?.addEventListener(
            'input',
            () => {
                setDirty(
                    true
                );
            }
        );

    window.addEventListener(
        'beforeunload',
        (event) => {
            if (!dirty && !placePinEditing) {
                return;
            }

            event.preventDefault();
            event.returnValue =
                '';
        }
    );

    window.requestAnimationFrame(
        () => {
            map.invalidateSize(
                false
            );
        }
    );

    loadFeatures();
})();
