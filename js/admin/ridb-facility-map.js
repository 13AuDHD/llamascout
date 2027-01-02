(() => {
    'use strict';

    const root = document.querySelector('[data-ridb-facility-map]');
    if (!root) return;
    const canvas = root.querySelector('[data-ridb-map-canvas]');
    const status = root.querySelector('[data-editor-status]');
    const buttons = root.querySelectorAll('[data-map-style]');
    if (!canvas) return;

    const latitude = Number(canvas.dataset.latitude);
    const longitude = Number(canvas.dataset.longitude);
    const leaflet = window.L;
    const createMapStyles = window.LlamaPlaceMapEditor?.createMapStyles;
    if (!canvas.dataset.latitude || !canvas.dataset.longitude
        || !Number.isFinite(latitude) || !Number.isFinite(longitude)
        || Math.abs(latitude) > 90 || Math.abs(longitude) > 180
        || (latitude === 0 && longitude === 0)
        || !leaflet || typeof createMapStyles !== 'function') {
        if (status) status.textContent = 'Facility map unavailable. See the RIDB coordinates above.';
        return;
    }

    // The inspection map is read-only and never makes a RIDB or database request.
    try {
        const point = [latitude, longitude];
        const map = leaflet.map(canvas, {
            zoomControl: true,
            maxZoom: 20,
            scrollWheelZoom: false
        }).setView(point, 16);
        createMapStyles({editor: root, map, leaflet, initialStyle: 'street'});
        const name = canvas.dataset.name || 'RIDB facility';
        leaflet.marker(point, {title: name, alt: name, draggable: false}).addTo(map);
        const geometries = JSON.parse(canvas.dataset.boundaryPreview || '[]');
        if (Array.isArray(geometries) && geometries.length) {
            const outline = leaflet.geoJSON({type:'FeatureCollection',features:geometries.map(geometry=>({type:'Feature',geometry,properties:{}}))},
                {style:{color:'#27874b',weight:2,fillOpacity:0.12,dashArray:'5 5'},interactive:false}).addTo(map);
            if (outline.getBounds().isValid()) map.fitBounds(outline.getBounds().extend(point),{padding:[14,14],maxZoom:17});
        }
        buttons.forEach(button => { button.disabled = false; });
    } catch (error) {
        if (status) status.textContent = 'Facility map unavailable. See the RIDB coordinates above.';
    }
})();
