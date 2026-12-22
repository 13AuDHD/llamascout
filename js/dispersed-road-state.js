/* Shared presentation and non-destructive split geometry for road Places. */
(function(root,factory){
    const api=factory();
    if(typeof module==='object'&&module.exports)module.exports=api;
    else root.LlamaDispersedRoads=api;
})(typeof globalThis!=='undefined'?globalThis:this,function(){
    'use strict';
    const colors={unknown:'#78818b',open:'#2f9a52',closed:'#b84b41'};
    function closureActive(c,today){
        if(!c||!['temporary','seasonal','permanent'].includes(c.status))return false;
        if(c.status==='seasonal'&&c.repeat_annually===true){
            const start=c.start_mmdd,end=c.reopen_mmdd,day=today.slice(5,10);
            if(!start||!end||start===end)return false;
            // Reopening day is exclusive. A winter closure spans New Year's.
            return start<end?day>=start&&day<end:day>=start||day<end;
        }
        return (!c.closure_began||c.closure_began<=today)&&(!c.expected_reopening||today<c.expected_reopening);
    }
    function seasonClosed(s,seasonId){
        return (Array.isArray(seasonId)?seasonId:[seasonId]).some(id=>Number(id)>0&&(s.closed_season_ids||[]).includes(Number(id)));
    }
    function effectiveLand(s){
        const automatic=s.land||'unverified',reported=s.reported_land;
        if(automatic==='private_unknown'||reported==='private_unknown')return 'private_unknown';
        if(['usfs','blm'].includes(automatic)){
            return reported&&reported!==automatic?'unverified':automatic;
        }
        return ['usfs','blm'].includes(reported)?reported:'unverified';
    }
    function landLabel(s,placeFacts={}){
        const effective=effectiveLand(s);
        if(effective==='private_unknown')return 'Private/unsuitable: avoid camping';
        if(effective==='unverified'&&s.reported_land)return 'Conflicting land information';
        if(effective==='unverified')return placeFacts.land_manager?placeFacts.land_manager+' (Place manager; segment unverified)':'Land unverified';
        return effective==='blm'?'BLM':'USFS';
    }
    function status(s,today,placeClosed=false,seasonId=0,placeOpen=false){
        if(placeClosed||closureActive(s.closure,today)||seasonClosed(s,seasonId))return 'closed';
        return placeOpen?'open':'unknown';
    }
    function label(s,today,placeClosed=false,seasonId=0,placeOpen=false){
        const shown=status(s,today,placeClosed,seasonId,placeOpen);
        if(placeClosed)return 'Road schedule or Place closure';
        if(closureActive(s.closure,today))return 'Closed'+(s.closure?.reason?': '+s.closure.reason:'');
        if(seasonClosed(s,seasonId))return 'Closed during current Place season';
        return shown==='open'?'Road scheduled open':'Road status unknown';
    }
    function campingLabel(s){
        if(effectiveLand(s)==='private_unknown')return 'Private or unsuitable land; do not camp here';
        if(s.status==='excluded')return 'Not a camping section';
        if(effectiveLand(s)==='unverified'||s.status!=='scouted')return 'Camping permission unverified';
        return 'Reported open camping; verify current rules';
    }
    function name(s,index){
        return s.label||s.road_name||(s.road_id?'Road '+s.road_id:'Section '+(index+1));
    }
    function access(s){
        const clearance={standard:'Standard clearance',recommended:'High clearance recommended',required:'High clearance required'};
        const drive={two_wheel:'2WD suitable',recommended:'4WD recommended',required:'4WD required'};
        return [clearance[s.clearance],drive[s.drive]].filter(Boolean);
    }
    function accessRows(s,placeFacts={}){
        const rows=[];
        for(const [key,title] of [['clearance','Clearance'],['drive','Drive type']]){
            const own=access({[key]:s[key]})[0];
            const value=own?s[key]:placeFacts[key];
            const label=access({[key]:value})[0];
            if(label)rows.push({title,value:label+(own?'':' (Place report)'),restricted:value==='recommended'||value==='required',inherited:!own,compact:label,compactTitle:key==='clearance'?'High clearance':'4WD',compactAdvice:value==='required'?'Required':value==='recommended'?'Recommended':'Not required'});
        }
        return rows;
    }
    function description(s,index,today,placeClosed=false,seasonId=0,placeOpen=false,placeFacts={}){
        return [name(s,index),label(s,today,placeClosed,seasonId,placeOpen),landLabel(s,placeFacts),campingLabel(s),...accessRows(s,placeFacts).map(r=>r.value)].join(' · ');
    }
    /** Shared compact map card content. Keep closure and access semantics
     * separate; all locally entered text is assigned as textContent. */
    function popupCard(doc,s,index,today,placeClosed=false,seasonId=0,editLink=null,placeOpen=false,placeFacts={}){
        const shown=status(s,today,placeClosed,seasonId,placeOpen);
        const card=doc.createElement('div');card.className='road-map-popup-card';
        const add=(parent,tag,cls,value)=>{
            const node=doc.createElement(tag);node.className=cls;
            if(value!==undefined)node.textContent=value;
            parent.append(node);return node;
        };
        add(card,'strong','road-map-popup-title',name(s,index));
        add(card,'span','road-map-popup-status is-'+shown,({open:'Road scheduled open',closed:'Road closed',unknown:'Road status unknown'})[shown]);
        if(shown==='closed'){
            const detail=label(s,today,placeClosed,seasonId,placeOpen);
            if(detail!=='Closed')add(card,'div','road-map-popup-detail',detail);
        }
        const facts=add(card,'dl','road-map-popup-facts');
        const row=(title,value,warning=false)=>{
            const item=add(facts,'div','road-map-popup-row');
            add(item,'dt','',title);
            add(item,'dd',warning?'is-restricted':'',value);
        };
        const landInherited=effectiveLand(s)==='unverified'&&!s.reported_land&&Boolean(placeFacts.land_manager);
        const land=landInherited?placeFacts.land_manager+'*':landLabel(s);
        row('Land manager',land);
        const camping=campingLabel(s);
        row('Camping',camping==='Camping permission unverified'?'Unverified':camping==='Reported open camping; verify current rules'?'Reported open':camping,effectiveLand(s)==='unverified'||effectiveLand(s)==='private_unknown'||s.status!=='scouted');
        const vehicle=accessRows(s,placeFacts);
        for(const item of vehicle)row(item.compactTitle,item.compactAdvice+(item.inherited?'*':''),item.restricted);
        if(!vehicle.length)row('Vehicle access','Not recorded');
        add(card,'small','road-map-popup-note',landInherited||vehicle.some(item=>item.inherited)?'* Place report; verify locally.':'Check current conditions and rules.');
        if(editLink)card.append(editLink);
        return card;
    }
    function popupOptions(publicMap=false,map=null){
        const width=Math.max(160,Math.min(300,(map?.getSize?.().x??336)-36));
        return {className:'road-map-popup-shell',maxWidth:width,minWidth:Math.min(240,width),autoPanPaddingTopLeft:[12,publicMap?76:16],autoPanPaddingBottomRight:[12,16]};
    }
    // Project a clicked point onto the nearest actual segment, inserting
    // exactly one shared endpoint. Preserve all original vertices in order.
    function split(coords,point){
        if(!Array.isArray(coords)||coords.length<2||!Array.isArray(point)||point.length!==2||!point.every(Number.isFinite))return null;
        const scale=Math.max(.01,Math.cos(point[1]*Math.PI/180));
        let best=null;
        for(let i=1;i<coords.length;i++){
            const a=coords[i-1],b=coords[i];
            const dx=(b[0]-a[0])*scale,dy=b[1]-a[1],den=dx*dx+dy*dy;
            if(!den)continue;
            const t=Math.max(0,Math.min(1,((point[0]-a[0])*scale*dx+(point[1]-a[1])*dy)/den));
            const q=[a[0]+(b[0]-a[0])*t,a[1]+(b[1]-a[1])*t];
            const distance=Math.hypot((q[0]-point[0])*scale,q[1]-point[1]);
            if(!best||distance<best.distance)best={i,q,distance};
        }
        if(!best)return null;
        const round=p=>p.map(n=>Math.round(n*1e7)/1e7);
        const q=round(best.q),i=best.i;
        const equal=(a,b)=>a[0]===b[0]&&a[1]===b[1];
        const before=coords.slice(0,i).map(round),after=coords.slice(i).map(round);
        if(!equal(before.at(-1),q))before.push(q);
        if(!equal(after[0],q))after.unshift(q);
        if(before.length<2||after.length<2)return null;
        return [before,after];
    }
    /** Offset only the rendered edges in projected screen pixels.
     * Saved coordinates always remain the actual road centerline.
     * Bounded miters avoid spikes at sharp bends and switchbacks. */
    function corridorEdges(points,gap){
        const clean=[];
        for(const p of points){
            if(!Number.isFinite(p.x)||!Number.isFinite(p.y))continue;
            const previous=clean.at(-1);
            if(!previous||Math.hypot(p.x-previous.x,p.y-previous.y)>1e-6)clean.push(p);
        }
        if(clean.length<2)return [[],[]];
        const normals=clean.slice(1).map((p,i)=>{
            const dx=p.x-clean[i].x,dy=p.y-clean[i].y,len=Math.hypot(dx,dy);
            return {x:-dy/len,y:dx/len};
        });
        return [1,-1].map(side=>clean.flatMap((p,i)=>{
            const a=normals[i-1]||normals[0],b=normals[i]||normals.at(-1);
            const x=a.x+b.x,y=a.y+b.y,len=Math.hypot(x,y);
            const offset=(n,d)=>({x:p.x+n.x*d*side,y:p.y+n.y*d*side});
            if(len<1e-5)return [offset(a,gap),offset(b,gap)];
            const n={x:x/len,y:y/len},dot=n.x*b.x+n.y*b.y;
            if(dot<.5)return [offset(a,gap),offset(b,gap)];
            return [offset(n,gap/dot)];
        }));
    }
    /** Layered feathered edges leave the real basemap visible between them.
     * A transparent center hit target preserves tap, popup and split behavior.
     * Recalculate at the final zoom; remove listeners with the layer. */
    function addCorridor(L,map,parent,coords,shown,selected=false){
        const color=colors[shown]||colors.unknown;
        const group=L.layerGroup();
        const bands=[];
        // Draw the softer outer bands first; no opaque fill or center stroke.
        for(const [weight,opacity] of [[12,.10],[8,.22],[3.5,.88]]){
            for(let side=0;side<2;side++){
                const line=L.polyline([],{color,weight:weight+(selected?2:0),opacity:Math.min(1,opacity*(selected?1.25:1)),interactive:false,lineCap:'round',lineJoin:'round',smoothFactor:0});
                group.addLayer(line);bands.push({line,side});
            }
        }
        const hit=L.polyline(coords,{weight:selected?34:30,opacity:0,interactive:true,bubblingMouseEvents:false,lineCap:'round',lineJoin:'round',smoothFactor:0});
        group.addLayer(hit);
        const update=()=>{
            const zoom=map.getZoom();
            const gap=(zoom<12?6:8)+(selected?2:0);
            const projected=coords.map(p=>map.project(L.latLng(p),zoom));
            const edges=corridorEdges(projected,gap).map(edge=>edge.map(p=>map.unproject(L.point(p.x,p.y),zoom)));
            for(const {line,side} of bands)line.setLatLngs(edges[side]);
        };
        group.on('add',()=>{update();map.on('zoomend',update);});
        group.on('remove',()=>map.off('zoomend',update));
        group.addTo(parent);
        return hit;
    }
    return {colors,status,label,split,closureActive,name,access,accessRows,description,corridorEdges,addCorridor,effectiveLand,landLabel,campingLabel,popupCard,popupOptions};
});
