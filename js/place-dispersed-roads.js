(() => {
    const initialize = () => {
    'use strict';
    const data=document.getElementById('place-dispersed-road-data');
    const map=window.LlamaScoutMap?.map;
    if(!data||!map||typeof L==='undefined')return;
    const {sections,today,place_closed:placeClosed,current_season_id,active_season_ids,place_open:placeOpen,place_facts:placeFacts={}}=JSON.parse(data.textContent);
    const seasonId=active_season_ids??[current_season_id];
    const roadUI=window.LlamaDispersedRoads;
    if(!roadUI)return;
     const bounds=L.latLngBounds([]);
    for(const [i,s] of sections.entries()){
        const coords=s.geometry.coordinates.map(p=>[p[1],p[0]]);
        const shown=roadUI.status(s,today,placeClosed,seasonId,placeOpen);
        const line=roadUI.addCorridor(L,map,map,coords,shown);
        line.bindPopup(roadUI.popupCard(document,s,i,today,placeClosed,seasonId,null,placeOpen,placeFacts),roadUI.popupOptions(true,map));
        coords.forEach(p=>bounds.extend(p));
        if(s.source==='usfs_reference')map.attributionControl.addAttribution('Road reference: U.S. Forest Service');
        if(s.source==='blm_reference')map.attributionControl.addAttribution('Road reference: Bureau of Land Management');
        if(s.land)map.attributionControl.addAttribution('Surface management: Bureau of Land Management');
    }
    if(bounds.isValid())map.fitBounds(bounds,{padding:[20,20],maxZoom:16});
    };
    window.LlamaScoutSeasonScope?.register?.('place-dispersed-roads.js', initialize);
    initialize();
})();
