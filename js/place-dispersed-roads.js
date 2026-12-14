(() => {
    'use strict';
    const data=document.getElementById('place-dispersed-road-data');
    const map=window.LlamaScoutMap?.map;
    if(!data||!map||typeof L==='undefined')return;
    const {sections,today,place_closed:placeClosed,current_season_id:seasonId}=JSON.parse(data.textContent);
    const roadUI=window.LlamaDispersedRoads;
    if(!roadUI)return;
    const colors=roadUI.colors;
    const bounds=L.latLngBounds([]);
    for(const [i,s] of sections.entries()){
        const coords=s.geometry.coordinates.map(p=>[p[1],p[0]]);
        const shown=roadUI.status(s,today,placeClosed,seasonId);
        if(shown==='scouted')L.polyline(coords,{color:colors.scouted,weight:12,opacity:.22,interactive:false}).addTo(map);
        const line=L.polyline(coords,{color:colors[shown],weight:4,dashArray:shown==='unknown'?'7 5':null}).addTo(map);
        const node=document.createElement('span');node.textContent=roadUI.description(s,i,today,placeClosed,seasonId);line.bindPopup(node);
        coords.forEach(p=>bounds.extend(p));
        if(s.source==='usfs_reference')map.attributionControl.addAttribution('Road reference: U.S. Forest Service');
        if(s.source==='blm_reference')map.attributionControl.addAttribution('Road reference: Bureau of Land Management');
        if(s.land)map.attributionControl.addAttribution('Surface management: Bureau of Land Management');
    }
    if(bounds.isValid())map.fitBounds(bounds,{padding:[20,20],maxZoom:16});
})();
