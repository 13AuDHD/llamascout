(() => {
    'use strict';
    const data=document.getElementById('place-dispersed-road-data');
    const map=window.LlamaScoutMap?.map;
    if(!data||!map||typeof L==='undefined')return;
    const sections=JSON.parse(data.textContent);
    const colors={unknown:'#78818b',scouted:'#2f9a52',excluded:'#b84b41'};
    const labels={unknown:'Camping not verified',scouted:'Reported camping section; check current rules and closures',excluded:'Do not camp here'};
    const bounds=L.latLngBounds([]);
    for(const s of sections){
        const coords=s.geometry.coordinates.map(p=>[p[1],p[0]]);
        if(s.status==='scouted')L.polyline(coords,{color:colors.scouted,weight:12,opacity:.22,interactive:false}).addTo(map);
        const line=L.polyline(coords,{color:colors[s.status],weight:4,dashArray:s.status==='unknown'?'7 5':null}).addTo(map);
        const node=document.createElement('span');node.textContent=labels[s.status];line.bindPopup(node);
        coords.forEach(p=>bounds.extend(p));
        if(s.source==='usfs_reference')map.attributionControl.addAttribution('Road reference: U.S. Forest Service');
    }
    if(bounds.isValid())map.fitBounds(bounds,{padding:[20,20],maxZoom:16});
})();
