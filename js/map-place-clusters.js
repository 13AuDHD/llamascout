/* Place clustering operates exclusively on the authorized, filtered map rows. */
(() => {
    'use strict';
    const STATE_MAX_ZOOM = 5;
    const REGION_MAX_ZOOM = 8;
    const DETAIL_LIMIT = 400;
    const CARD_LIMIT = 60;
    const stateCodes = Object.freeze(Object.fromEntries(
        ('AL:Alabama|AK:Alaska|AZ:Arizona|AR:Arkansas|CA:California|CO:Colorado|CT:Connecticut|DE:Delaware|DC:District of Columbia|FL:Florida|GA:Georgia|HI:Hawaii|ID:Idaho|IL:Illinois|IN:Indiana|IA:Iowa|KS:Kansas|KY:Kentucky|LA:Louisiana|ME:Maine|MD:Maryland|MA:Massachusetts|MI:Michigan|MN:Minnesota|MS:Mississippi|MO:Missouri|MT:Montana|NE:Nebraska|NV:Nevada|NH:New Hampshire|NJ:New Jersey|NM:New Mexico|NY:New York|NC:North Carolina|ND:North Dakota|OH:Ohio|OK:Oklahoma|OR:Oregon|PA:Pennsylvania|RI:Rhode Island|SC:South Carolina|SD:South Dakota|TN:Tennessee|TX:Texas|UT:Utah|VT:Vermont|VA:Virginia|WA:Washington|WV:West Virginia|WI:Wisconsin|WY:Wyoming|PR:Puerto Rico|VI:US Virgin Islands|GU:Guam|AS:American Samoa|MP:Northern Mariana Islands')
            .split('|').flatMap(pair => {
                const [code,name] = pair.split(':');
                return [[code.toLowerCase(),code],[name.toLowerCase(),code]];
            })
    ));
    const stateCode = value => {
        const key = String(value ?? '').trim().toLowerCase();
        return Object.hasOwn(stateCodes,key) ? stateCodes[key] : '';
    };
    function uniquePlaces(rows) {
        const seen = new Set();
        return rows.filter(place => {
            const id = Number(place?.id);
            if (!Number.isSafeInteger(id) || id <= 0 || seen.has(id)) return false;
            seen.add(id);
            return true;
        });
    }
    function unwrapNear(lng, reference) {
        return reference + ((((lng-reference)+180)%360+360)%360)-180;
    }
    function coordinates(place) {
        if (!place || [place.latitude,place.longitude].some(v => v == null || String(v).trim() === '')) return null;
        const lat = Number(place.latitude), lng = Number(place.longitude);
        return Number.isFinite(lat) && Number.isFinite(lng) && Math.abs(lat)<=90 && Math.abs(lng)<=180
            && (lat !== 0 || lng !== 0) ? [lat,lng] : null;
    }
    function within(point, bounds) {
        if (!point || !bounds) return false;
        const [south,west,north,east] = bounds;
        const lng = unwrapNear(point[1],(west+east)/2);
        return point[0]>=south && point[0]<=north && lng>=west && lng<=east;
    }
    // Stable world-pixel cells are independent of viewport/pan.
    function cell(point,zoom,pixels) {
        const scale = 256 * 2**zoom;
        const lat = Math.max(-85.051129,Math.min(85.051129,point[0]))*Math.PI/180;
        const x = (point[1]+180)/360*scale;
        const y = (1-Math.asinh(Math.tan(lat))/Math.PI)/2*scale;
        return Math.floor(x/pixels)+':'+Math.floor(y/pixels);
    }
    function groupEntries(entries,zoom,stateMode,pixels) {
        const groups = new Map();
        for (const entry of entries) {
            const state = stateCode(entry.place.state);
            const key = stateMode && state ? 'state:'+state : 'grid:'+cell(entry.point,zoom,pixels);
            if (!groups.has(key)) groups.set(key,{key,state:stateMode?state:'',entries:[]});
            groups.get(key).entries.push(entry);
        }
        return [...groups.values()].map(group => {
            const ref = group.entries[0].point[1];
            let south=90,north=-90,west=Infinity,east=-Infinity,latSum=0,lngSum=0;
            for (const {point:[lat,lng]} of group.entries) {
                const x=unwrapNear(lng,ref);
                south=Math.min(south,lat); north=Math.max(north,lat);
                west=Math.min(west,x); east=Math.max(east,x);
                latSum+=lat; lngSum+=x;
            }
            const count=group.entries.length;
            return {...group,count,center:[latSum/count,unwrapNear(lngSum/count,0)],
                bounds:[south,west,north,east]};
        });
    }
    function plan(rows,zoom,paddedBounds) {
        const z=Math.floor(zoom);
        const entries=uniquePlaces(rows).map(place=>({place,point:coordinates(place)})).filter(entry=>entry.point);
        if (z<=STATE_MAX_ZOOM) return {mode:'states',clusters:groupEntries(entries,STATE_MAX_ZOOM,true,96),pins:[]};
        if (z<=REGION_MAX_ZOOM) return {mode:'regions',clusters:groupEntries(entries,z,false,96),pins:[]};
        const local=entries.filter(entry=>within(entry.point,paddedBounds));
        if (local.length>DETAIL_LIMIT && z<20) {
            const groups=groupEntries(local,z,false,56);
            return {mode:'dense',clusters:groups.filter(g=>g.count>1),pins:groups.filter(g=>g.count===1).map(g=>g.entries[0])};
        }
        return {mode:'pins',clusters:[],pins:local};
    }
    function nextZoom(mode,zoom) {
        if (mode==='states') return STATE_MAX_ZOOM+1;
        if (mode==='regions') return REGION_MAX_ZOOM+1;
        return Math.min(20,Math.floor(zoom)+2);
    }
    const api=Object.freeze({STATE_MAX_ZOOM,REGION_MAX_ZOOM,DETAIL_LIMIT,CARD_LIMIT,stateCode,uniquePlaces,coordinates,unwrapNear,within,plan,nextZoom});
    if (typeof module!=='undefined' && module.exports) module.exports=api;
    else window.LlamaPlaceClusters=api;
})();
