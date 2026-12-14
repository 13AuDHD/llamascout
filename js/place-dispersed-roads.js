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
        const shown=s.land==='private_unknown'||s.status==='excluded'?'excluded':s.status==='scouted'&&['usfs','blm'].includes(s.land)?'scouted':'unknown';
        if(shown==='scouted')L.polyline(coords,{color:colors.scouted,weight:12,opacity:.22,interactive:false}).addTo(map);
        const line=L.polyline(coords,{color:colors[shown],weight:4,dashArray:shown==='unknown'?'7 5':null}).addTo(map);
        const node=document.createElement('span');node.textContent=s.land==='private_unknown'?'Private or unknown surface management: excluded':labels[shown];line.bindPopup(node);
        coords.forEach(p=>bounds.extend(p));
        if(s.source==='usfs_reference')map.attributionControl.addAttribution('Road reference: U.S. Forest Service');
        if(s.source==='blm_reference')map.attributionControl.addAttribution('Road reference: Bureau of Land Management');
        if(s.land)map.attributionControl.addAttribution('Surface management: Bureau of Land Management');
    }
    if(bounds.isValid())map.fitBounds(bounds,{padding:[20,20],maxZoom:16});
})();
