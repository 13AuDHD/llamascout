(() => {
    'use strict';
    const el=document.getElementById('road-import-map'), data=document.getElementById('road-import-map-data');
    if(!el||!data||typeof L==='undefined')return;
    const plan=JSON.parse(data.textContent), sites=Object.entries(plan.sites);
    const street=L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',{maxZoom:19,attribution:'© OpenStreetMap contributors'});
    const satellite=L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',{maxZoom:20,attribution:'Tiles © Esri and contributors'});
    const map=L.map(el,{layers:[street]});
    L.control.layers({Street:street,Satellite:satellite},null,{collapsed:false}).addTo(map);
    const bounds=L.latLngBounds([]);
    for(const section of plan.sections){
        const points=section.geometry.coordinates.map(p=>[p[1],p[0]]);
        L.polyline(points,{color:'#78818b',weight:5}).addTo(map);bounds.extend(points);
    }
    map.attributionControl.addAttribution('Road reference: U.S. Forest Service');
    const form=document.getElementById('road-import-review');
    const add=document.getElementById('road-add-site'),undo=document.getElementById('road-undo-site'),status=document.getElementById('road-map-status');
    const input=document.getElementById('road-manual-sites'),list=document.getElementById('road-manual-list');
    const manual=[];let adding=false;
    function marker(lat,lng,code,selected){
        const m=L.circleMarker([lat,lng],{radius:9,color:selected?'#fff':'#222',weight:2,fillColor:'#db932c',fillOpacity:selected?1:.55}).addTo(map);
        const caption=document.createElement('span');caption.textContent=code;
        m.bindTooltip(caption,{permanent:true,direction:'right'});return m;
    }
    for(const [key,site] of sites){
        const box=form?Array.from(form.querySelectorAll('input[name="road_sites[]"]')).find(b=>b.value===key):null;
        const m=marker(site.latitude,site.longitude,site.code,box?.checked);
        bounds.extend([site.latitude,site.longitude]);
        if(box){const sync=()=>m.setStyle({color:box.checked?'#fff':'#222',fillOpacity:box.checked?1:.55});
            box.addEventListener('change',sync);m.on('click',()=>{if(!adding){box.checked=!box.checked;sync();}});}
    }
    if(bounds.isValid())map.fitBounds(bounds,{padding:[25,25],maxZoom:17});
    if(!form)return;
    function refresh(){
        input.value=JSON.stringify(manual.map(({latitude,longitude})=>({latitude,longitude})));
        list.replaceChildren();
        for(const [i,p] of manual.entries()){
            const li=document.createElement('li');li.textContent=String(sites.length+i+1).padStart(2,'0')+' · Manual Site';list.append(li);
        }
        add.disabled=sites.length+manual.length>=100;undo.disabled=!manual.length;
        add.textContent=adding?'Cancel adding Site':'Add Site on map';
        status.textContent=adding?'Tap the map within 150 m of the road to place a Site.':manual.length+' manual Sites added.';
    }
    add.onclick=()=>{adding=!adding;refresh();};
    undo.onclick=()=>{const p=manual.pop();if(p)map.removeLayer(p.marker);refresh();};
    map.on('click',e=>{if(!adding||sites.length+manual.length>=100)return;
        const {lat,lng}=e.latlng;
        const points=[...sites.map(([,s])=>s),...manual];
        if(points.some(p=>map.distance([lat,lng],[p.latitude,p.longitude])<3)){status.textContent='A Site already exists at this point.';return;}
        const code=String(sites.length+manual.length+1).padStart(2,'0');
        manual.push({latitude:lat,longitude:lng,marker:marker(lat,lng,code,true)});adding=false;refresh();
    });
    if(Array.isArray(plan.manual)){
        for(const p of plan.manual.slice(0,100-sites.length)){
            if(!p||!Number.isFinite(p.latitude)||!Number.isFinite(p.longitude)||Math.abs(p.latitude)>85||Math.abs(p.longitude)>180)continue;
            const code=String(sites.length+manual.length+1).padStart(2,'0');
            manual.push({latitude:p.latitude,longitude:p.longitude,marker:marker(p.latitude,p.longitude,code,true)});
        }
    }
    refresh();
})();
