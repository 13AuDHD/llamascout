(() => {
    'use strict';
    const root=document.getElementById('dispersed-road-editor');
    const data=document.getElementById('road-editor-data');
    if (!root||!data) return;
    if(typeof L==='undefined'||!window.LlamaDispersedRoads){
        root.querySelector('[data-road-status]').textContent='Map scripts could not load. Reload this page to enable drawing.';
        return;
    }
    const initial=JSON.parse(data.textContent);
    let sections=initial.sections;
    let draft=null,dirty=false,active=Number.isInteger(initial.selected_section)&&initial.selected_section>=0&&initial.selected_section<sections.length?initial.selected_section:-1,searching=false,splitIndex=-1;
    const roadUI=window.LlamaDispersedRoads;
    if(!roadUI)return;
    const today=initial.today,placeClosed=Boolean(initial.place_closed),seasonId=initial.active_season_ids??[initial.current_season_id||0],placeOpen=Boolean(initial.place_open),placeFacts=initial.place_facts??{};
    const placeSeasons=initial.seasons||[],questions=initial.questions||[];
    const $=s=>root.querySelector(s);
    const status=$('[data-road-status]');
    const labels={unknown:'Camping not verified',scouted:'Reported open camping',excluded:'Not a camping section'};
     const displayStatus=s=>roadUI.status(s,today,placeClosed,seasonId,placeOpen);
    const map=L.map('road-editor-map').setView([Number(root.dataset.latitude),Number(root.dataset.longitude)],14);
    const street=L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',{maxZoom:20,attribution:'&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap contributors</a>'}).addTo(map);
    const satellite=L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',{maxZoom:20,attribution:'Tiles &copy; Esri and contributors'});
    // Official surface-management display includes private/unknown parcels.
    // This tile layer is visual context, not a legal decision or clipping input.
    const land=L.tileLayer('https://gis.blm.gov/natl/rest/services/lands/BLM_Natl_SMA_Cached_with_PriUnk/MapServer/tile/{z}/{y}/{x}',{opacity:.45,maxNativeZoom:17,maxZoom:20,attribution:'Surface management: Bureau of Land Management'});
    L.control.layers({Street:street,Satellite:satellite},{'Surface management (BLM / USFS / other)':land}).addTo(map);
    land.addTo(map);
    L.marker(map.getCenter()).addTo(map).bindTooltip('Saved Place pin');
    map.attributionControl.addAttribution('Road mapping: OpenStreetMap contributors');
    initial.sites.forEach(s=>{
        const lat=Number(s.latitude),lng=Number(s.longitude);
        if (!Number.isFinite(lat)||!Number.isFinite(lng)||(!lat&&!lng)) return;
        const label=document.createElement('span');label.textContent='Site '+String(s.site_code??'');
        L.circleMarker([lat,lng],{radius:5,color:'#d78218',fillOpacity:1}).bindTooltip(label).addTo(map);
    });
    const lines=L.layerGroup().addTo(map),candidates=L.layerGroup().addTo(map),draftLayer=L.layerGroup().addTo(map),vertices=L.layerGroup().addTo(map);
    const latlngs=coords=>coords.map(p=>[p[1],p[0]]);
    const setStatus=s=>{status.textContent=s;};
    const changed=()=>{dirty=true;sync();};
    function sync(){
        const drawing=draft!==null;
        root.classList.toggle('is-road-drawing',drawing);
        $('[data-road-new]').disabled=drawing||splitIndex!==-1;
        $('[data-road-land-all]').disabled=drawing||splitIndex!==-1||!sections.length;
        $('[data-road-land-apply]').disabled=$('[data-road-land-all]').disabled||!$('[data-road-land-all]').value;
        for(const selector of ['[data-road-finish]','[data-road-undo]','[data-road-cancel]'])$(selector).hidden=!drawing;
        $('[data-road-clear-candidates]').disabled=searching||drawing||splitIndex!==-1;
        $('[data-road-split-cancel]').hidden=splitIndex===-1;
        $('[data-road-finish]').disabled=!draft||draft.length<2;
        $('[data-road-undo]').disabled=!draft||draft.length===0;
        $('[data-road-cancel]').disabled=draft===null;
        $('[data-road-save]').disabled=!dirty||draft!==null||splitIndex!==-1;
        const auto=$('[data-auto-road-import]');if(auto)auto.disabled=dirty||draft!==null||searching||splitIndex!==-1;
        root.querySelectorAll('[data-road-find]').forEach(button=>{button.disabled=searching||draft!==null||splitIndex!==-1;});
    }
    function renderDraft(){
        draftLayer.clearLayers();
        if (draft?.length) {
            L.polyline(latlngs(draft),{color:'#2f9a52',weight:5,dashArray:'6 4'}).addTo(draftLayer);
            L.circleMarker(latlngs(draft).at(-1),{radius:4,color:'#2f9a52'}).addTo(draftLayer);
        }
        sync();
    }
    function render(){
        lines.clearLayers();vertices.clearLayers();
        const list=$('[data-road-sections]');list.replaceChildren();
        sections.forEach((s,i)=>{
            const coords=latlngs(s.geometry.coordinates);
            const shown=displayStatus(s);
            const line=roadUI.addCorridor(L,map,lines,coords,shown,i===active);
            const tooltip=document.createElement('span');tooltip.textContent=roadUI.description(s,i,today,placeClosed,seasonId,placeOpen,placeFacts);line.bindTooltip(tooltip);
            line.on('click',event=>{
                if(draft!==null)return;
                if(splitIndex!==-1){
                    if(splitIndex!==i){setStatus('Tap the selected road section to split it.');return;}
                    const parts=roadUI.split(s.geometry.coordinates,[event.latlng.lng,event.latlng.lat]);
                    const total=sections.reduce((n,r)=>n+r.geometry.coordinates.length,0);
                    if(!parts||sections.length>=100||total-s.geometry.coordinates.length+parts[0].length+parts[1].length>20000){setStatus('Choose a point inside the section, away from its endpoints, within the section limit.');return;}
                    sections.splice(i,1,...parts.map(coordinates=>({...s,closure:s.closure?{...s.closure}:undefined,geometry:{type:'LineString',coordinates}})));
                    splitIndex=-1;active=i+1;changed();render();setStatus('Section split. Set the camping status or closure independently for each part.');return;
                }
                active=i;render();
            });
            const row=document.createElement('div');row.className='dispersed-road-section-card';row.classList.toggle('is-selected',i===active);
            const select=document.createElement('select');select.setAttribute('aria-label','Section '+(i+1)+' camping status');
            Object.entries(labels).forEach(([value,label])=>{const o=document.createElement('option');o.value=value;o.textContent=label;select.append(o);});
            select.value=s.status;select.onchange=()=>{s.status=select.value;changed();render();};
            const button=document.createElement('button');button.type='button';button.textContent='Edit '+roadUI.name(s,i);button.className='dispersed-road-section-title';button.setAttribute('aria-expanded',String(i===active));
            button.onclick=()=>{active=active===i?-1:i;if(active===i)map.fitBounds(L.latLngBounds(coords),{padding:[25,25],maxZoom:17});render();};
            const split=document.createElement('button');split.type='button';split.textContent='Split here';split.disabled=draft!==null||splitIndex!==-1;
            split.onclick=()=>{active=i;splitIndex=i;render();setStatus('Tap the selected road at the point where camping starts, ends, or a closure begins.');};
            const remove=document.createElement('button');remove.type='button';remove.textContent='Remove';remove.disabled=splitIndex!==-1||draft!==null;remove.onclick=()=>{sections.splice(i,1);active=-1;changed();render();};
            const land=document.createElement('span');land.textContent=roadUI.landLabel(s,placeFacts);
            select.disabled=splitIndex!==-1||draft!==null;
            button.disabled=splitIndex!==-1||draft!==null;
            const summary=document.createElement('span');summary.className='dispersed-road-section-summary';summary.textContent=roadUI.accessRows(s,placeFacts).map(r=>r.value).join(' · ')||'Vehicle access not recorded';
            row.append(button,select,land,summary,split,remove);list.append(row);
            if(i===active){
                const settings=document.createElement('div');settings.className='dispersed-road-section-fields mapped-area-editor-card';
                const field=(name,input)=>{const label=document.createElement('label');const caption=document.createElement('span');caption.textContent=name;label.append(caption,input);settings.append(label);};
                const heading=document.createElement('h2');heading.textContent='Edit '+roadUI.name(s,i);settings.append(heading);
                const sectionName=document.createElement('input');sectionName.type='text';sectionName.maxLength=120;sectionName.value=s.label||'';sectionName.placeholder=s.road_name||'e.g. Main road or East spur';
                sectionName.disabled=splitIndex!==-1||draft!==null;
                sectionName.oninput=()=>{s.label=sectionName.value;button.textContent='Edit '+roadUI.name(s,i);heading.textContent='Edit '+roadUI.name(s,i);changed();};
                field('Section name',sectionName);
                const manager=document.createElement('select');
                for(const [value,label] of Object.entries({automatic:'Automatic lookup only',blm:'BLM land',usfs:'USFS land',private_unknown:'Private / not suitable for camping'})){
                    const o=document.createElement('option');o.value=value;o.textContent=label;manager.append(o);
                }
                manager.value=s.reported_land||'automatic';manager.disabled=splitIndex!==-1||draft!==null;
                manager.onchange=()=>{if(manager.value==='automatic')delete s.reported_land;else s.reported_land=manager.value;changed();render();};
                field('Land management',manager);
                for(const [key,label,options] of [
                    ['clearance','Vehicle clearance',{unknown:'Not provided',standard:'Standard clearance suitable',recommended:'High clearance recommended',required:'High clearance required'}],
                    ['drive','Drive type',{unknown:'Not provided',two_wheel:'2WD suitable',recommended:'4WD recommended',required:'4WD required'}]
                ]){
                    const input=document.createElement('select');
                    Object.entries(options).forEach(([value,label])=>{const o=document.createElement('option');o.value=value;o.textContent=label;input.append(o);});
                    input.value=s[key]||'unknown';input.disabled=splitIndex!==-1||draft!==null;
                    input.onchange=()=>{s[key]=input.value;changed();render();};
                    field(label,input);
                }
                const questionsHeading=document.createElement('h2');questionsHeading.textContent='Road conditions & vehicle access';settings.append(questionsHeading);
                const answerValue=value=>typeof value==='boolean'?(value?'1':'0'):String(value??'');
                function condition(rule){
                    if(Array.isArray(rule.any))return rule.any.some(condition);
                    if(Array.isArray(rule.all))return rule.all.every(condition);
                    const value=s.answers?.[rule.field];
                    const expected=Array.isArray(rule.value)?rule.value.map(answerValue):[answerValue(rule.value)];
                    const actual=Array.isArray(value)?value.map(answerValue):[answerValue(value)];
                    if(rule.operator==='in'||rule.operator==='equals')return actual.some(x=>expected.includes(x));
                    if(rule.operator==='not_equals'||rule.operator==='not_in')return !actual.some(x=>expected.includes(x));
                    return true;
                }
                for(const q of questions){
                    if(!(q.applicable_if||[]).every(condition))continue;
                    if(q.type==='multiselect'){
                        const group=document.createElement('fieldset');const legend=document.createElement('legend');legend.textContent=q.label;group.append(legend);
                        const selected=Array.isArray(s.answers?.[q.key])?s.answers[q.key]:[];
                        for(const [value,label] of Object.entries(q.options)){
                            const row=document.createElement('label');const box=document.createElement('input');box.type='checkbox';box.checked=selected.includes(value);box.disabled=splitIndex!==-1||draft!==null;
                            box.onchange=()=>{let values=new Set(s.answers?.[q.key]||[]);if(box.checked){if(value==='none'||value==='unknown')values.clear();else{values.delete('none');values.delete('unknown');}values.add(value);}else values.delete(value);s.answers={...s.answers,[q.key]:[...values]};changed();render();};
                            const caption=document.createElement('span');caption.textContent=label;row.append(box,caption);group.append(row);
                        }
                        settings.append(group);continue;
                    }
                    const input=document.createElement('select');
                    for(const [value,label] of [['','Not provided'],...Object.entries(q.options)]){
                        const o=document.createElement('option');o.value=value;o.textContent=label;input.append(o);
                    }
                    input.value=answerValue(s.answers?.[q.key]);input.disabled=splitIndex!==-1||draft!==null;
                    input.onchange=()=>{s.answers={...s.answers};if(input.value==='')delete s.answers[q.key];else s.answers[q.key]=input.value;changed();render();};field(q.label,input);
                }
                const seasonHeading=document.createElement('h2');seasonHeading.textContent='Rates & Closures · Place seasons';settings.append(seasonHeading);
                const seasonNote=document.createElement('p');seasonNote.textContent=placeSeasons.length?'Select the existing Place seasons when this section is closed. Dates and recurrence follow Manage Seasons. Whole-Place closures still apply.':'No Place seasons yet. Create seasons in Rates & Closures, then return to select them here.';settings.append(seasonNote);
                const selectedIds=new Set(s.closed_season_ids||[]);
                for(const season of placeSeasons){
                    const label=document.createElement('label');label.className='dispersed-road-season-choice';
                    const box=document.createElement('input');box.type='checkbox';box.checked=season.closed||selectedIds.has(season.id);box.disabled=season.closed||splitIndex!==-1||draft!==null;
                    const text=document.createElement('span');text.textContent=season.name+' · '+season.range+(season.closed?' (entire Place closed)':'')+(seasonId.includes(season.id)?' · Current':'');
                    box.onchange=()=>{const ids=new Set(s.closed_season_ids||[]);if(box.checked)ids.add(season.id);else ids.delete(season.id);s.closed_season_ids=[...ids];changed();render();};
                    label.append(box,text);settings.append(label);
                }
                const staleIds=[...selectedIds].filter(id=>!placeSeasons.some(season=>season.id===id));
                if(staleIds.length){const note=document.createElement('p');note.textContent='An archived season is no longer active.';settings.append(note);
                    const clear=document.createElement('button');clear.type='button';clear.textContent='Remove archived season links';clear.disabled=splitIndex!==-1||draft!==null;clear.onclick=()=>{s.closed_season_ids=(s.closed_season_ids||[]).filter(id=>!staleIds.includes(id));changed();render();};settings.append(clear);}
                const closure=document.createElement('select');
                const closureOptions={none:'No additional closure',temporary:'Temporary closure',permanent:'Permanent closure'};
                // Previously saved independent seasonal closures are preserved
                // until explicitly replaced with a linked Place season.
                if(s.closure?.status==='seasonal')closureOptions[s.closure.repeat_annually?'annual':'seasonal']='Existing independent seasonal closure';
                Object.entries(closureOptions).forEach(([value,label])=>{const o=document.createElement('option');o.value=value;o.textContent=label;closure.append(o);});
                closure.value=s.closure?.repeat_annually?'annual':s.closure?.status||'none';closure.disabled=splitIndex!==-1||draft!==null;
                closure.onchange=()=>{
                    const old=s.closure||{},reason=old.reason||'';
                    if(closure.value==='none')delete s.closure;
                    else if(closure.value==='annual')s.closure={status:'seasonal',repeat_annually:true,start_mmdd:old.start_mmdd||old.closure_began?.slice(5)||'',reopen_mmdd:old.reopen_mmdd||old.expected_reopening?.slice(5)||'',reason};
                    else s.closure={status:closure.value,closure_began:old.closure_began||null,expected_reopening:closure.value==='permanent'?null:old.expected_reopening||null,reason};
                    changed();render();
                };
                field('Additional closure',closure);
                if(s.closure){
                    if(s.closure.repeat_annually){
                        const months=['January','February','March','April','May','June','July','August','September','October','November','December'];
                        const days=[31,29,31,30,31,30,31,31,30,31,30,31];
                        for(const [key,name] of [['start_mmdd','Closes every year'],['reopen_mmdd','Reopens every year']]){
                            const wrap=document.createElement('div');
                            const heading=document.createElement('span');heading.textContent=name;wrap.append(heading);
                            const month=document.createElement('select'),day=document.createElement('select');
                            month.setAttribute('aria-label',name+' month');day.setAttribute('aria-label',name+' day');
                            const option=(target,value,text)=>{const o=document.createElement('option');o.value=value;o.textContent=text;target.append(o);};
                            option(month,'','Month');months.forEach((m,i)=>option(month,String(i+1).padStart(2,'0'),m));
                            const stored=s.closure[key]||'';
                            month.value=stored.slice(0,2);
                            option(day,'','Day');
                            const count=days[Number(month.value)-1]||31;
                            for(let n=1;n<=count;n++)option(day,String(n).padStart(2,'0'),String(n));
                            day.value=stored.slice(3,5);
                            month.disabled=day.disabled=splitIndex!==-1||draft!==null;
                            const update=()=>{s.closure[key]=month.value+'-'+day.value;changed();render();};
                            month.onchange=()=>{if(Number(day.value)>(days[Number(month.value)-1]||31))day.value='';update();};
                            day.onchange=update;
                            wrap.append(month,day);settings.append(wrap);
                        }
                    } else for(const [key,name] of [['closure_began','Closure begins'],['expected_reopening','Expected reopening']]){
                        if(key==='expected_reopening'&&s.closure.status==='permanent')continue;
                        const input=document.createElement('input');input.type='date';input.value=s.closure[key]||'';input.disabled=splitIndex!==-1||draft!==null;
                        input.onchange=()=>{s.closure[key]=input.value||null;changed();render();};field(name,input);
                    }
                    const reason=document.createElement('input');reason.type='text';reason.maxLength=500;reason.value=s.closure.reason||'';reason.disabled=splitIndex!==-1||draft!==null;
                    reason.oninput=()=>{s.closure.reason=reason.value;changed();};field('Closure reason',reason);
                    const note=document.createElement('small');note.textContent=s.closure.repeat_annually?'Repeats each year. The reopening day is open; winter closures can span New Year. February 29 takes effect March 1 in non-leap years.':'Blank start means closed now. Blank reopening means no scheduled end. A dated closure applies only to this section.';settings.append(note);
                }
                row.append(settings);
            }
            if(i===active&&draft===null&&splitIndex===-1&&s.geometry.coordinates.length<=500){
                s.geometry.coordinates.forEach((p,j)=>{
                    const marker=L.marker([p[1],p[0]],{draggable:true,icon:L.divIcon({className:'',html:'<span style="display:block;width:10px;height:10px;background:white;border:2px solid #2f9a52;border-radius:50%"></span>',iconSize:[14,14]})}).addTo(vertices);
                    marker.on('dragend',()=>{const q=marker.getLatLng();s.geometry.coordinates[j]=[q.lng,q.lat];delete s.land;changed();render();});
                });
            }
        });
        sync();
    }
    function append(coords,source='manual',roadId='',roadName='',sectionStatus='scouted',routeKey=''){
        if(sections.length>=100||coords.length<2||coords.length>10000||sections.reduce((n,s)=>n+s.geometry.coordinates.length,0)+coords.length>20000){setStatus('Road section exceeds the supported point or section limit.');return false;}
        const section={status:sectionStatus,geometry:{type:'LineString',coordinates:coords},source,road_id:roadId,road_name:roadName};
        if(routeKey) section.route_key=routeKey;
        sections.push(section);
        active=sections.length-1;changed();render();return true;
    }
    $('[data-road-land-all]').onchange=sync;
    $('[data-road-land-apply]').onclick=()=>{
        const value=$('[data-road-land-all]').value;
        if(!value||draft!==null||splitIndex!==-1)return;
        for(const section of sections){if(value==='automatic')delete section.reported_land;else section.reported_land=value;}
        changed();render();setStatus('Land management set for all sections. Save road sections to keep the changes.');
    };
    $('[data-road-split-cancel]').onclick=()=>{splitIndex=-1;render();setStatus('Split canceled.');};
    $('[data-road-new]').onclick=()=>{draft=[];active=-1;render();renderDraft();setStatus('Click along the road. Finish section before starting another.');};
    map.on('click',event=>{
        if(draft===null||draft.length>=10000)return;
        const point=[event.latlng.lng,event.latlng.lat].map(n=>Math.round(n*1e7)/1e7);
        const previous=draft.at(-1);
        if(previous&&previous[0]===point[0]&&previous[1]===point[1])return;
        draft.push(point);renderDraft();
        setStatus(draft.length+' points. '+(draft.length<2?'Tap another point along the road.':'Keep tapping along the road, then tap Finish section.'));
    });
    $('[data-road-undo]').onclick=()=>{draft?.pop();renderDraft();};
    $('[data-road-cancel]').onclick=()=>{draft=null;renderDraft();render();setStatus('Drawing canceled.');};
    $('[data-road-finish]').onclick=()=>{
        if(!draft||draft.length<2)return;
        const coords=draft;draft=null;renderDraft();
        if(append(coords))setStatus('Section added. Save road sections when finished.');
        else {draft=coords;renderDraft();}
    };
    $('[data-road-clear-candidates]').onclick=()=>{candidates.clearLayers();};
    root.querySelectorAll('[data-road-find]').forEach(button=>{button.onclick=async()=>{
        const isBlm=button.dataset.roadProvider==='blm';
        const agency=isBlm?'BLM':'USFS';
        const endpoint=isBlm?'https://gis.blm.gov/arcgis/rest/services/transportation/BLM_Natl_GTLF_Public_Display/MapServer/0/query':'https://apps.fs.usda.gov/arcx/rest/services/EDW/EDW_RoadBasic_01/MapServer/0/query';
        if(map.getZoom()<13){setStatus('Zoom in to find nearby Forest Service road sections.');return;}
        const b=map.getBounds();
        if(b.getEast()-b.getWest()>.15||b.getNorth()-b.getSouth()>.15){setStatus('Zoom in to search a smaller road area.');return;}
        searching=true;sync();candidates.clearLayers();setStatus('Searching '+agency+' road data…');
        const params=new URLSearchParams({where:'1=1',geometry:[b.getWest(),b.getSouth(),b.getEast(),b.getNorth()].join(','),geometryType:'esriGeometryEnvelope',inSR:'4326',outSR:'4326',spatialRel:'esriSpatialRelIntersects',outFields:isBlm?'ROUTE_PLAN_ID,ROUTE_PRMRY_NM,GlobalID':'id,name,rte_cn',returnGeometry:'true',resultRecordCount:'201',f:'geojson'});
        try {
            const response=await fetch(endpoint+'?'+params,{signal:AbortSignal.timeout(15000)});
            if(!response.ok)throw Error('Road service unavailable');
            const result=await response.json();
            if(result.error||!Array.isArray(result.features)||result.exceededTransferLimit||result.properties?.exceededTransferLimit||result.features.length>200)throw Error('Road search incomplete; zoom in and retry');
            let count=0;
            for(const feature of result.features){
                const g=feature.geometry;
                const parts=g?.type==='LineString'?[g.coordinates]:g?.type==='MultiLineString'?g.coordinates:[];
                for(const coords of parts){
                    if(!Array.isArray(coords)||coords.length<2||coords.length>10000||!coords.every(p=>Array.isArray(p)&&p.length===2&&p.every(Number.isFinite)))continue;
                    const attrs=Object.fromEntries(Object.entries(feature.properties||{}).map(([k,v])=>[k.toLowerCase(),v]));
                    const id=String((isBlm?attrs.route_plan_id:attrs.id)??'').slice(0,100),name=String((isBlm?attrs.route_prmry_nm:attrs.name)??'').slice(0,200);
                    const rawKey=String((isBlm?attrs.globalid:attrs.rte_cn)??'');
                    const routeKey=/^[A-Za-z0-9{}_.-]{1,80}$/.test(rawKey)?rawKey:'';
                    const layer=L.polyline(latlngs(coords),{color:'#3b82f6',weight:5,dashArray:'6 4',bubblingMouseEvents:false}).addTo(candidates);
                    const label=document.createElement('span');label.textContent=[id,name].filter(Boolean).join(' · ')||agency+' road section';
                    layer.bindTooltip(label);
                    layer.on('click',()=>{if(draft!==null||splitIndex!==-1)return;if(append(coords,isBlm?'blm_reference':'usfs_reference',id,name,'unknown',routeKey)){candidates.removeLayer(layer);setStatus('Reference section added as unverified.');}});
                    count++;
                }
            }
            map.attributionControl.addAttribution('Road reference: '+agency);
            setStatus(count?count+' reference sections found. Tap the road section to add it.':'No usable '+agency+' road geometry found in this view.');
        }catch(error){setStatus('Road reference unavailable or incomplete. Zoom in, retry, or draw manually.');}
        finally{searching=false;sync();}
    };});
    $('[data-road-form]').onsubmit=event=>{
        if(draft!==null||splitIndex!==-1||!dirty){event.preventDefault();return;}
        for(const s of sections){
            const c=s.closure;
            if(c?.repeat_annually){
                const valid=value=>/^(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])$/.test(value||'')&&Number(value.slice(3))<=[31,29,31,30,31,30,31,31,30,31,30,31][Number(value.slice(0,2))-1];
                if(!valid(c.start_mmdd)||!valid(c.reopen_mmdd)||c.start_mmdd===c.reopen_mmdd){event.preventDefault();setStatus('Choose different valid annual closure and reopening dates.');return;}
            }else if(c?.closure_began&&c.expected_reopening&&c.expected_reopening<=c.closure_began){event.preventDefault();setStatus('Reopening must be after the closure begins.');return;}
        }
        $('[name="sections"]').value=JSON.stringify(sections);dirty=false;
    };
    window.addEventListener('beforeunload',event=>{if(dirty||draft!==null){event.preventDefault();event.returnValue='';}});
    render();setStatus('Tap Draw section to trace an unmapped road, or Find USFS roads / Find BLM roads to select existing road geometry.');
    if(root.dataset.unsaved==='1'){dirty=true;sync();}if(sections.length)map.fitBounds(L.latLngBounds(active>=0?latlngs(sections[active].geometry.coordinates):sections.flatMap(s=>latlngs(s.geometry.coordinates))),{padding:[25,25],maxZoom:17});
})();
