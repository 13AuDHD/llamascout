/* Browser-local map preferences. No location requests or network storage. */
(() => {
    'use strict';
    const layerKey = 'llama-map-layer-v1';
    const layers = new Set(['auto', 'street', 'terrain', 'topo', 'light', 'dark', 'satellite']);
    const viewKey = 'llama-map-view-v1';
    const filtersKey = 'llama-map-resource-filters-v1';
    const groups = Object.freeze({
        water: ['water_fill'],
        bottle_refill: ['bottle_refill'],
        dump_station: ['dump_station'],
        shower: ['shower'],
        laundry: ['laundry'],
        pool: ['pool'],
        propane: ['propane'],
        toilet: ['toilet'],
        trash: ['trash'],
        fuel: ['fuel'],
        groceries: ['groceries'],
        ev_charging: ['ev_charging'],
        firewood: ['firewood'],
        other: ['other', 'recycling', 'air', 'ice']
    });
    const placeGroups = Object.freeze({
        scout: {label:'Scout Select', type:'dispersed-camping', types:['dispersed-camping']},
        campgrounds: {label:'Campgrounds', type:'developed-campground', types:['developed-campground','camping-area']},
        rv: {label:'RV parks', type:'rv-park-resort', types:['rv-park-resort']},
        parking: {label:'Parking', type:'public-parking', types:['public-parking','retail-parking','restaurant-parking','casino-parking','medical-office-parking','hospital-parking','church-parking','street-parking','other-parking']},
        pull_off: {label:'Pull-offs', type:'vehicle-pulloff', types:['vehicle-pulloff']},
        truck_stop: {label:'Truck stops', type:'truck-stop', types:['travel-center','truck-stop']},
        rest_area: {label:'Rest areas', type:'rest-area', types:['rest-area']},
        hosted: {label:'Hosted', type:'membership-host', types:['membership-host']},
        private: {label:'Private property', type:'private-property', types:['private-property']},
        fairgrounds: {label:'Fairgrounds', type:'fairgrounds', types:['fairgrounds']},
        other: {label:'Other Places', type:'', types:[]},
    });
    // Status facets are OR within a facet, AND between nonempty facets.
    // Empty individual facets impose no restriction; no selected statuses hides all Places.
    const statusGroups = Object.freeze({
        open:{label:'Open / not closed', facet:'closure', record:{}},
        closed:{label:'Closed', facet:'closure', record:{is_closed:true}},
        seasonal:{label:'Seasonally closed', facet:'closure', record:{is_closed:true,operating_status:'seasonal'}},
        featured:{label:'Featured', facet:'highlight', record:{is_featured:true}},
        affiliate:{label:'Affiliate', facet:'highlight', record:{map_partner:{relationship:'affiliate'}}},
        standard:{label:'Not highlighted', facet:'highlight', record:{}},
        paid:{label:'Paid camping', facet:'fee', record:{camping_fee_status:'paid'}},
        mixed:{label:'Mixed fees', facet:'fee', record:{camping_fee_status:'mixed'}},
        free:{label:'Free camping', facet:'fee', record:{}},
        unknown:{label:'Fee unknown', facet:'fee', record:{}},
    });
    const placeKey = 'llama-map-place-filters-v1';
    const statusKey = 'llama-map-status-filters-v1';
    function cleanSelection(value, catalog) {
        return Array.isArray(value)
            ? [...new Set(value.filter(k => typeof k === 'string' && Object.hasOwn(catalog,k)))]
            : Object.keys(catalog);
    }
    function placeGroup(place) {
        const type = String(place?.type ?? '').trim().toLowerCase();
        return Object.keys(placeGroups).find(k => placeGroups[k].types.includes(type)) || 'other';
    }
    function matchesPlaceGroup(place, selected) {
        return cleanSelection(selected,placeGroups).includes(placeGroup(place));
    }
    function matchesStatus(place, selected) {
        const keys = cleanSelection(selected,statusGroups);
        if (!keys.length) return false;
        const yes = value => value === true || value === 1 || value === '1';
        const closed = yes(place?.is_closed);
        const closure = !closed ? 'open' : place?.operating_status === 'seasonal' ? 'seasonal' : 'closed';
        const highlights = [];
        if (yes(place?.is_featured) || String(place?.status ?? '').toLowerCase() === 'featured') highlights.push('featured');
        if (place?.map_partner?.relationship === 'affiliate') highlights.push('affiliate');
        if (!highlights.length) highlights.push('standard');
        const fee = ['paid','mixed','free'].includes(place?.camping_fee_status) ? place.camping_fee_status : 'unknown';
        return Object.entries({closure:[closure],highlight:highlights,fee:[fee]}).every(([facet,values]) => {
            const allowed = keys.filter(k => statusGroups[k].facet === facet);
            return !allowed.length || values.some(value => allowed.includes(value));
        });
    }
    function read(storage, key) {
        try { return JSON.parse(storage.getItem(key)); } catch (_) { return null; }
    }
    function write(storage, key, value) {
        try { storage.setItem(key, JSON.stringify(value)); } catch (_) { /* storage unavailable */ }
    }
    function validView(value) {
        return !!value && Number.isFinite(value.lat) && Math.abs(value.lat) <= 85.051129
            && Number.isFinite(value.lng) && Math.abs(value.lng) <= 180
            && Number.isFinite(value.zoom) && value.zoom >= 0 && value.zoom <= 20;
    }
    function cleanFilters(value) {
        return Array.isArray(value)
            ? [...new Set(value.filter(key => typeof key === 'string' && Object.hasOwn(groups, key)))]
            : [];
    }
    function serviceTypes(filters) {
        return new Set(cleanFilters(filters).flatMap(key => groups[key]));
    }
    function matchingService(resource, filters) {
        const enabled = serviceTypes(filters);
        const services = Array.isArray(resource?.services)
            ? resource.services.map(service => service?.service_type).filter(Boolean) : [];
        // The marker's configured service wins if selected; otherwise use
        // one actually enabled service, never create a second marker.
        const primary = resource?.marker_service_type;
        if (enabled.has(primary) && services.includes(primary)) return primary;
        return services.find(type => enabled.has(type)) || null;
    }
    const api = Object.freeze({
        groups, placeGroups, statusGroups, placeGroup, matchesPlaceGroup, matchesStatus,
        readPlaceFilters(storage) { return cleanSelection(read(storage,placeKey),placeGroups); },
        savePlaceFilters(storage,value) { write(storage,placeKey,cleanSelection(value,placeGroups)); },
        readStatusFilters(storage) { return cleanSelection(read(storage,statusKey),statusGroups); },
        saveStatusFilters(storage,value) { write(storage,statusKey,cleanSelection(value,statusGroups)); },
        readLayer(storage, available, fallback = 'auto') {
            const layer = read(storage, layerKey);
            return layers.has(layer) && (!available || available.includes(layer))
                ? layer : fallback;
        },
        saveLayer(storage, layer) {
            if (layers.has(layer)) write(storage, layerKey, layer);
        },
        readView(storage) {
            const view = read(storage, viewKey);
            return validView(view) ? view : null;
        },
        saveView(storage, value) {
            if (!value || !Number.isFinite(value.lng)) return;
            // Preserve valid coordinates exactly; wrap only world-copy longitudes.
            const lng = value.lng >= -180 && value.lng <= 180
                ? value.lng : ((value.lng + 180) % 360 + 360) % 360 - 180;
            const normalized = {...value, lng};
            if (validView(normalized)) write(storage, viewKey, normalized);
        },
        // An absent preference means first visit; a saved [] means Hide All.
        readFilters(storage) {
            const stored = read(storage, filtersKey);
            return Array.isArray(stored) ? cleanFilters(stored) : Object.keys(groups);
        },
        initialView(saved, approximate) {
            if (validView(saved)) return saved;
            const local = {lat: approximate?.lat, lng: approximate?.lng, zoom: 10};
            if (validView(local) && (local.lat !== 0 || local.lng !== 0)) return local;
            // Unknown location: show a neutral overview, never pretend Durango is nearby.
            return {lat: 39.5, lng: -98.35, zoom: 4};
        },
        saveFilters(storage, value) { write(storage, filtersKey, cleanFilters(value)); },
        matchingService,
        serviceTypes
    });
    if (typeof module !== 'undefined' && module.exports) module.exports = api;
    else window.LlamaMapPreferences = api;
})();
