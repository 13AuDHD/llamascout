(() => {
    'use strict';

    // One vocabulary for public, editor and legend markers. Only fixed,
    // allowlisted geometry and asset paths are ever interpolated into SVG.
    const colors = Object.freeze({
        place: '#27834d', scout: '#075437', site: '#d78218',
        attached: '#9765cb', resource: '#147f83',
        featured: '#226cd4', closed: '#be292e', paid: '#237a4b', affiliate: '#a47b09',
    });
    const placeSymbols = Object.freeze({
        'dispersed-camping': 'trees', 'developed-campground': 'tent',
        'rv-park-resort': 'rv', 'camping-area': 'tent',
        'membership-host': 'host', 'private-property': 'host', 'fairgrounds': 'fair',
        'rest-area': 'rest', 'public-parking': 'parking', 'retail-parking': 'parking',
        'restaurant-parking': 'parking', 'casino-parking': 'parking',
        'medical-office-parking': 'parking', 'hospital-parking': 'parking',
        'church-parking': 'parking', 'street-parking': 'parking', 'other-parking': 'parking',
        'vehicle-pulloff': 'pulloff', 'travel-center': 'truck', 'truck-stop': 'truck',
    });
    const glyphs = Object.freeze({
        trees: '<path d="M3 17L9 4l6 13H3Zm11 0L19 7l5 10H14ZM9 17v5m10-5v5"/>',
        tent: '<path d="M2 21L13 4l11 17H2Zm11-17v17m-5 0 5-8 5 8"/>',
        rv: '<path d="M2 5h16l6 7v8H2V5Zm16 0v7h6M6 9h8v5H6Z"/><circle cx="7" cy="21" r="2.5"/><circle cx="20" cy="21" r="2.5"/>',
        truck: '<path d="M2 5h14v14H2Zm14 5h5l3 4v5h-8"/><circle cx="6" cy="20" r="2.5"/><circle cx="20" cy="20" r="2.5"/>',
        parking: '<path d="M9 22V4h7a5.5 5.5 0 0 1 0 11H9"/>',
        pulloff: '<path d="M5 23V3m7 0v5m0 15v-5c0-5 4-8 9-8h3m-4-4 4 4-4 4"/>',
        host: '<path d="M2 12 13 3l11 9M5 10v12h16V10M10 22v-8h6v8"/>',
        fair: '<image class="llama-marker-service-icon" x="0" y="0" width="26" height="26" href="/assets/icons/ferris-wheel.svg"/>',
        rest: '<path d="M3 7h15v8a5 5 0 0 1-5 5H8a5 5 0 0 1-5-5V7Zm15 2h3a3 3 0 0 1 0 6h-3M2 23h21"/>',
        generic: '<circle cx="13" cy="13" r="4" fill="white" stroke="none"/>',
    });
    const services = Object.freeze({
        potable_water: 'at-water-tap', water_fill: 'at-water-tap',
        dump_station: 'dump-station', toilet: 'at-toilet', shower: 'at-shower-facilities',
        trash: 'trash', recycling: 'trash', ev_charging: 'charging-pile', propane: 'propane',
        firewood: 'at-fire-wood', laundry: 'wash-machine', pool: 'swimming', fuel: 'gas-station',
        air: 'at-strong-wind', ice: 'snowflake', groceries: 'basket', other: 'map-pin',
    });
    const resourceTypes = Object.freeze({
        convenience_store: 'groceries', water_station: 'water_fill', dump_station: 'dump_station',
        restroom_facility: 'toilet', shower_facility: 'shower', laundry: 'laundry', pool: 'pool',
        propane_fill: 'propane', ev_charging: 'ev_charging', fuel_station: 'fuel',
        waste_disposal: 'trash', other: 'other',
    });
    const own = (object, key) => Object.prototype.hasOwnProperty.call(object, key);
    const key = value => String(value ?? '').trim().toLowerCase();
    const truthy = value => value === true || value === 1 || value === '1';
    const placeSymbol = type => own(placeSymbols, key(type)) ? placeSymbols[key(type)] : 'generic';
    const resourceService = (resource, preferred) => {
        for (const candidate of [preferred, resource?.marker_service_type, resource?.service_type,
            resource?.services?.[0]?.service_type, resourceTypes[key(resource?.resource_type)]]) {
            if (own(services, key(candidate))) return key(candidate);
        }
        return 'other';
    };
    const badgeGlyph = Object.freeze({
        closed: '<path d="M-3-3 3 3M3-3-3 3" stroke="white" stroke-width="1.8" stroke-linecap="round"/>',
        seasonal: '<rect x="-4" y="-3" width="8" height="7" rx="1" fill="none" stroke="white" stroke-width="1.2"/><path d="M-4-1h8M-2-5v3M2-5v3" stroke="white" stroke-width="1.2"/>',
        featured: '<path d="M0-5 1.5-1.5 5-1.5 2.5 1 3.5 4.5 0 2.5-3.5 4.5-2.5 1-5-1.5-1.5-1.5Z" fill="white"/>',
        saved: '<path d="M-3-4h6v8L0 2-3 4Z" fill="white"/>',
        affiliate: '<g transform="translate(-5 -5) scale(.416667)" fill="none" stroke="white" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="m2 12 4-7 4 2m12 5-4-7-5 2-5 5a2 2 0 0 0 3 3l3-3 6 5m-16-3 6 6a2 2 0 0 0 3 0l7-5m-6 0 3 3m-6-1 3 3"/></g>',
        paid: '<text x="0" y="3.4" text-anchor="middle" font-size="10" font-weight="bold" fill="white">$</text>',
        mixed: '<text x="0" y="2.3" text-anchor="middle" font-size="6.5" font-weight="bold" fill="white">$/F</text>',
    });
    function partnerArtwork(place) {
        const partner = place?.map_partner;
        if (key(place?.type) === 'dispersed-camping' || truthy(place?.is_closed)
            || !truthy(partner?.show_map_markers) || !(Number(partner?.id) > 0)) return '';
        const icon = String(partner?.marker_icon ?? '');
        return /^[a-z0-9][a-z0-9-]{0,79}$/.test(icon) ? '/assets/icons/' + icon + '.svg' : '';
    }
    function status(place) {
        const closed = truthy(place?.is_closed);
        const featured = key(place?.status) === 'featured' || truthy(place?.is_featured);
        // The saved flag is viewer-specific and comes from the authorized map projection.
        const saved = truthy(place?.is_saved);
        const affiliate = key(place?.map_partner?.relationship) === 'affiliate';
        const fee = key(place?.camping_fee_status);
        return {
            outline: closed ? '#ef4444' : featured || saved ? '#4294ff' : '#fff',
            left: closed ? (key(place?.operating_status) === 'seasonal' ? 'seasonal' : 'closed') : '',
            right: [saved && 'saved', featured && 'featured', affiliate && 'affiliate',
                (fee === 'paid' || fee === 'mixed') && fee].filter(Boolean).slice(0, 2),
        };
    }
    function siteRecord(site) {
        const verified = truthy(site?.is_closed) || truthy(site?.place_verified_closed);
        const scheduled = key(site?.seasonal_operating_status) === 'closed';
        return {
            is_closed: verified || scheduled,
            operating_status: verified ? (key(site?.operating_status) || 'temporary')
                : scheduled ? 'seasonal' : 'open',
        };
    }
    function statusLabels(place) {
        const state = status(place);
        const labels = [];
        if (state.left) labels.push(state.left === 'seasonal' ? 'Seasonally closed' : 'Closed');
        if (truthy(place?.is_saved)) labels.push('Saved');
        if (key(place?.status) === 'featured' || truthy(place?.is_featured)) labels.push('Featured');
        if (key(place?.map_partner?.relationship) === 'affiliate') labels.push('Affiliate');
        const fee = key(place?.camping_fee_status);
        if (fee === 'paid') labels.push('Paid camping');
        if (fee === 'mixed') labels.push('Free and paid camping');
        return labels;
    }
    function badge(name, x, y) {
        const color = ['closed','seasonal'].includes(name) ? colors.closed
            : ['featured','saved'].includes(name) ? colors.featured
            : name === 'affiliate' ? colors.affiliate : colors.paid;
        return '<g transform="translate('+x+' '+y+')"><circle r="6.5" fill="'+color+
            '" stroke="white" stroke-width="1"/>'+badgeGlyph[name]+'</g>';
    }
    function statusIcon(name) {
        if (!own(badgeGlyph, name)) return '';
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16" aria-hidden="true">'+badge(name,8,8)+'</svg>';
    }
    const pin = 'M24 3C14 3 6 11 6 21C6 32 24 45 24 45S42 32 42 21C42 11 34 3 24 3Z';
    // The silhouette is the approved favicon outline, not an invented llama.
    // Reuse the original artwork unchanged and add the status stroke separately.
    const scoutOutline = "M6070 11703 c-946 -53 -1894 -429 -2622 -1039 -115 -95 -351 -328 -462 -454 -575 -652 -945 -1465 -1077 -2365 -26 -175 -36 -580 -20 -771 71 -855 448 -1667 1359 -2929 481 -666 1173 -1521 1732 -2140 184 -203 641 -666 852 -862 320 -298 351 -322 400 -310 31 8 196 158 548 498 588 569 1161 1195 1745 1909 81 99 275 342 390 490 44 57 118 151 164 209 159 202 456 611 618 851 611 904 845 1423 944 2090 26 175 36 545 20 742 -35 424 -157 915 -327 1316 -151 355 -398 781 -602 1037 -31 39 -72 90 -91 115 -134 171 -374 418 -577 591 -560 480 -1211 792 -1975 948 -299 61 -715 91 -1019 74z";
    function scoutArtwork(outline, stroke) {
        return '<svg x="4" y="1" width="40" height="44" viewBox="150 65 950 1135" preserveAspectRatio="xMidYMid meet" overflow="visible">'
            + '<image href="/favicon.svg" width="1254" height="1254"/>'
            + '<path d="'+scoutOutline+'" transform="translate(0 1254) scale(.1 -.1)" fill="none" stroke="'+outline+'" stroke-width="'+stroke+'" vector-effect="non-scaling-stroke" stroke-linejoin="round"/>'
            + '</svg>';
    }
    function svg(kind, record = {}, preferred) {
        const isPlace = kind === 'place';
        const isSite = kind === 'site';
        const attached = kind === 'attached';
        const s = isPlace || isSite ? status(record) : {outline:'#fff',left:'',right:[]};
        const color = isPlace ? (key(record.type) === 'dispersed-camping' ? colors.scout : colors.place)
            : isSite ? colors.site : attached ? colors.attached : colors.resource;
        const shape = isSite ? '<circle cx="24" cy="24" r="15"'
            : attached ? '<rect x="5" y="5" width="38" height="38" rx="9"'
            : '<path d="'+pin+'"';
        const stroke = s.outline === '#fff' ? 2 : 3;
        const partner = isPlace ? partnerArtwork(record) : '';
        const center = isSite ? '' : partner
            ? '<image x="11" y="8" width="26" height="26" href="'+partner+'"/>'
            : isPlace
            ? '<g transform="translate(11 8)" stroke="white" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round">'+glyphs[placeSymbol(record.type)]+'</g>'
            : '<image class="llama-marker-service-icon" x="13" y="'+(attached?13:10)+'" width="22" height="22" href="/assets/icons/'+services[resourceService(record, preferred)]+'.svg"/>';
        const artwork = isPlace && key(record.type) === 'dispersed-camping'
            ? scoutArtwork(s.outline, stroke)
            : shape+' fill="'+color+'" stroke="'+s.outline+'" stroke-width="'+stroke+'"/>'+center;
        return '<svg class="llama-marker-svg" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48" width="100%" height="100%" aria-hidden="true" focusable="false">'
            +artwork+(s.left?badge(s.left,isSite?10:7,isSite?11:8):'')
            +s.right.map((name,i)=>badge(name,41,8+i*14)).join('')+'</svg>';
    }
    function icon(leaflet, kind, record = {}, options = {}) {
        const size = kind === 'place' ? 48 : kind === 'resource' ? 36 : kind === 'attached' ? 26 : status(record).left ? 32 : 24;
        const pinShape = kind === 'place' || kind === 'resource';
        const sharedHost = ['admin.llamascout.com','account.llamascout.com'].includes(window.location?.hostname) ? 'https://llamascout.com' : '';
        return leaflet.divIcon({
            className: options.className || 'llama-marker-shell',
            html: svg(kind, record, options.service).replaceAll('href="/', 'href="'+sharedHost+'/'),
            iconSize: [size,size],
            iconAnchor: [size/2,pinShape ? size*45/48 : size/2],
            popupAnchor: [0,pinShape ? -size*40/48 : -size/2],
        });
    }
    function featureIcon(leaflet, feature, place = {}, options = {}) {
        const type = key(feature?.feature_type);
        if (type === 'place_boundary') return icon(leaflet,'place',place,options);
        if (type === 'camping_site') return icon(leaflet,'site',siteRecord(feature),options);
        const resource = {
            resource_type: feature?.resource_type || feature?.metadata?.resource_type,
            marker_service_type: feature?.marker_service_type || feature?.service_type || feature?.metadata?.service_type || feature?.facility_kind || feature?.metadata?.facility_kind,
        };
        return icon(leaflet,'attached',resource,options);
    }
    window.LlamaScoutMarkers = Object.freeze({colors, placeSymbols, services, placeSymbol, resourceService, status, statusLabels, siteRecord, partnerArtwork, statusIcon, svg, icon, featureIcon});
})();
