/* Shared presentation and non-destructive split geometry for road Places. */
(function(root,factory){
    const api=factory();
    if(typeof module==='object'&&module.exports)module.exports=api;
    else root.LlamaDispersedRoads=api;
})(typeof globalThis!=='undefined'?globalThis:this,function(){
    'use strict';
    const colors={unknown:'#78818b',scouted:'#2f9a52',closed:'#b84b41'};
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
        return Number(seasonId)>0&&(s.closed_season_ids||[]).includes(Number(seasonId));
    }
    function status(s,today,placeClosed=false,seasonId=0){
        if(placeClosed||closureActive(s.closure,today)||seasonClosed(s,seasonId))return 'closed';
        return s.status==='scouted'&&['usfs','blm'].includes(s.land)?'scouted':'unknown';
    }
    function label(s,today,placeClosed=false,seasonId=0){
        const shown=status(s,today,placeClosed,seasonId);
        if(placeClosed)return 'Place closed';
        if(closureActive(s.closure,today))return 'Closed'+(s.closure?.reason?': '+s.closure.reason:'');
        if(seasonClosed(s,seasonId))return 'Closed during current Place season';
        if(shown==='scouted')return 'Reported open camping; check current rules';
        if(s.land==='private_unknown')return 'Private or unknown land; do not camp here';
        if(s.status==='excluded')return 'Not a camping section';
        return 'Camping unverified; avoid camping here';
    }
    function name(s,index){
        return s.label||s.road_name||(s.road_id?'Road '+s.road_id:'Section '+(index+1));
    }
    function access(s){
        const clearance={standard:'Standard clearance',recommended:'High clearance recommended',required:'High clearance required'};
        const drive={two_wheel:'2WD suitable',recommended:'4WD recommended',required:'4WD required'};
        return [clearance[s.clearance],drive[s.drive]].filter(Boolean);
    }
    function description(s,index,today,placeClosed=false,seasonId=0){
        return [name(s,index),label(s,today,placeClosed,seasonId),...access(s)].join(' · ');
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
    return {colors,status,label,split,closureActive,name,access,description};
});
