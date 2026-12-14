<?php
declare(strict_types=1);
require_once __DIR__.'/place-dispersed-roads.php';

/** Exact line-edge intersections in the local lon/lat plane. No sampling
 * of just the endpoints, no simplification of parcel holes. */
function llama_road_land_cross(array $a,array $b): float {return $a[0]*$b[1]-$a[1]*$b[0];}
function llama_road_land_cuts(array $a,array $b,array $c,array $d): array {
    $r=[$b[0]-$a[0],$b[1]-$a[1]];$s=[$d[0]-$c[0],$d[1]-$c[1]];$q=[$c[0]-$a[0],$c[1]-$a[1]];
    $den=llama_road_land_cross($r,$s);
    if(abs($den)<1e-16){
        if(abs(llama_road_land_cross($q,$r))>1e-13)return [];
        $len=$r[0]*$r[0]+$r[1]*$r[1];if($len===0.0)return [];
        $t0=($q[0]*$r[0]+$q[1]*$r[1])/$len;
        $t1=$t0+($s[0]*$r[0]+$s[1]*$r[1])/$len;
        return array_values(array_filter([$t0,$t1],static fn($t)=>$t>0&&$t<1));
    }
    $t=llama_road_land_cross($q,$s)/$den;$u=llama_road_land_cross($q,$r)/$den;
    return $t>0&&$t<1&&$u>=-1e-9&&$u<=1+1e-9?[$t]:[];
}
/** Return 0 outside, 1 inside, 2 on edge. */
function llama_road_land_ring(array $p,array $ring): int {
    $inside=false;
    for($i=1;$i<count($ring);$i++){
        $a=$ring[$i-1];$b=$ring[$i];
        $r=[$b[0]-$a[0],$b[1]-$a[1]];$q=[$p[0]-$a[0],$p[1]-$a[1]];
        if(abs(llama_road_land_cross($r,$q))<1e-13&&$p[0]>=min($a[0],$b[0])-1e-9&&$p[0]<=max($a[0],$b[0])+1e-9&&$p[1]>=min($a[1],$b[1])-1e-9&&$p[1]<=max($a[1],$b[1])+1e-9)return 2;
        if(($a[1]>$p[1])!==($b[1]>$p[1])&&$p[0]<($b[0]-$a[0])*($p[1]-$a[1])/($b[1]-$a[1])+$a[0])$inside=!$inside;
    }
    return $inside?1:0;
}
function llama_road_land_at(array $p,array $polygons): string {
    $found=[];$edge=false;
    foreach($polygons as $poly){
        $outer=llama_road_land_ring($p,$poly['rings'][0]);if(!$outer)continue;
        if($outer===2){$edge=true;continue;}
        $inside=true;
        foreach(array_slice($poly['rings'],1) as $hole){$h=llama_road_land_ring($p,$hole);if($h){if($h===2)$edge=true;$inside=false;break;}}
        if($inside)$found[$poly['land']]=true;
    }
    if(isset($found['private_unknown']))return 'private_unknown';
    if($edge||count($found)!==1)return 'unverified';
    return array_key_first($found);
}
function llama_road_land_polygons(array $response,string $land): ?array {
    if(($response['type']??'')!=='FeatureCollection'||!is_array($response['features']??null)||isset($response['error'])||!empty($response['exceededTransferLimit'])||!empty($response['properties']['exceededTransferLimit'])||count($response['features'])>=500)return null;
    $out=[];$vertices=0;
    foreach($response['features'] as $f){
        $g=$f['geometry']??[];$parts=match($g['type']??''){'Polygon'=>[$g['coordinates']??null],'MultiPolygon'=>$g['coordinates']??null,default=>null};
        if(!is_array($parts)||!$parts)return null;
        foreach($parts as $rings){
            if(!is_array($rings)||!array_is_list($rings)||!$rings)return null;
            foreach($rings as $ring){
                if(!is_array($ring)||!array_is_list($ring)||count($ring)<4||$ring[0]!=$ring[count($ring)-1])return null;
                foreach($ring as $p){if(!is_array($p)||count($p)!==2||!is_numeric($p[0])||!is_numeric($p[1])||!is_finite((float)$p[0])||!is_finite((float)$p[1])||abs($p[0])>180||abs($p[1])>90||++$vertices>100000)return null;}
            }
            $out[]=['land'=>$land,'rings'=>$rings];
        }
    }
    return $out;
}
function llama_road_land_split(array $sections,array $polygons): array {
    $edges=0;foreach($polygons as $p)foreach($p['rings'] as $ring)$edges+=count($ring)-1;
    $segments=array_sum(array_map(static fn($s)=>count($s['geometry']['coordinates'])-1,$sections));
    if($edges*$segments>2500000)throw new RuntimeException('Land intersection exceeds work limit.');
    $out=[];
    foreach($sections as $section){
        $coords=$section['geometry']['coordinates'];$current=null;
        for($i=1;$i<count($coords);$i++){
            $a=$coords[$i-1];$b=$coords[$i];$cuts=[0.0,1.0];
            foreach($polygons as $p)foreach($p['rings'] as $ring)for($j=1;$j<count($ring);$j++)array_push($cuts,...llama_road_land_cuts($a,$b,$ring[$j-1],$ring[$j]));
            sort($cuts,SORT_NUMERIC);
            $point=static fn($t)=>[round($a[0]+($b[0]-$a[0])*$t,7),round($a[1]+($b[1]-$a[1])*$t,7)];
            for($k=1;$k<count($cuts);$k++){
                if($cuts[$k]-$cuts[$k-1]<1e-10)continue;
                $start=$point($cuts[$k-1]);$end=$point($cuts[$k]);if($start===$end)continue;
                $classification=llama_road_land_at($point(($cuts[$k]+$cuts[$k-1])/2),$polygons);
                if($current!==null&&$current['land']===$classification&&end($current['geometry']['coordinates'])===$start)$current['geometry']['coordinates'][]=$end;
                else{
                    if($current!==null)$out[]=$current;
                    $current=$section;$current['land']=$classification;$current['geometry']['coordinates']=[$start,$end];
                }
            }
        }
        if($current!==null)$out[]=$current;
    }
    return llama_dispersed_road_validate($out);
}
function llama_road_land_query(int $layer,array $bounds): ?array {
    if(!function_exists('curl_init')||!in_array($layer,[22,24,31],true))return null;
    $url='https://gis.blm.gov/arcgis/rest/services/lands/BLM_Natl_SMA_LimitedScale/MapServer/'.$layer.'/query';
    $params=['where'=>'1=1','geometry'=>implode(',',$bounds),'geometryType'=>'esriGeometryEnvelope','inSR'=>'4326','spatialRel'=>'esriSpatialRelIntersects','outSR'=>'4326','outFields'=>'OBJECTID','returnGeometry'=>'true','resultRecordCount'=>'500','f'=>'geojson'];
    $c=curl_init($url);if($c===false)return null;$body='';
    curl_setopt_array($c,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>http_build_query($params),CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>6,CURLOPT_ENCODING=>'',CURLOPT_WRITEFUNCTION=>static function($h,string $chunk)use(&$body):int{if(strlen($body)+strlen($chunk)>4000000)return 0;$body.=$chunk;return strlen($chunk);}]);
    $ok=curl_exec($c);$status=(int)curl_getinfo($c,CURLINFO_RESPONSE_CODE);curl_close($c);
    if($ok===false||$status!==200)return null;$json=json_decode($body,true);return is_array($json)?$json:null;
}
/** Land classifications are always recomputed server-side, never trusted
 * from the browser. Failure retains all original lines, without green land claims. */
function llama_road_land_apply(array $sections,?callable $query=null): array {
    $sections=llama_dispersed_road_validate($sections);if(!$sections)return [];
    foreach($sections as &$s){$s['land']='unverified';}unset($s);
    $all=[];foreach($sections as $s)array_push($all,...$s['geometry']['coordinates']);
    $xs=array_column($all,0);$ys=array_column($all,1);$bounds=[min($xs)-.0001,min($ys)-.0001,max($xs)+.0001,max($ys)+.0001];
    if($bounds[2]-$bounds[0]>.5||$bounds[3]-$bounds[1]>.5||$bounds[0]<-180||$bounds[2]>180)return $sections;
    if($query===null&&defined('LLAMA_OSM_PLACE_LOOKUP_OFFLINE')&&LLAMA_OSM_PLACE_LOOKUP_OFFLINE)return $sections;
    $query=$query??'llama_road_land_query';$polygons=[];
    try{
        foreach([22=>'blm',24=>'usfs',31=>'private_unknown'] as $layer=>$type){
            $response=$query($layer,$bounds);if(!is_array($response))return $sections;
            $part=llama_road_land_polygons($response,$type);if($part===null)return $sections;
            array_push($polygons,...$part);
        }
        return llama_road_land_split($sections,$polygons);
    }catch(Throwable $e){if(function_exists('llama_log_caught_exception'))llama_log_caught_exception($e,'place.road.land_intersection');return $sections;}
}

/** Metadata-only edits keep the server's previous parcel result. Never
 * accept an automated land classification supplied by the browser.
 * New or changed lines still receive the normal parcel intersection. */
function llama_road_land_editor_save(array $sections,array $previous,?callable $query=null): array {
    $sections=llama_dispersed_road_validate($sections);
    $known=[];
    foreach($previous as $section){
        $key=json_encode($section['geometry'],JSON_THROW_ON_ERROR);
        $land=$section['land']??'unverified';
        if(isset($known[$key])&&$known[$key]!==$land)$land='private_unknown';
        $known[$key]=$land;
    }
    $out=[];
    foreach($sections as $section){
        $key=json_encode($section['geometry'],JSON_THROW_ON_ERROR);
        unset($section['land']);
        if(isset($known[$key])){
            $section['land']=$known[$key];
            $out[]=$section;
        }else{
            // Collect unmatched geometry for one bounded provider lookup.
            $out[]=null;
        }
    }
    $changed=[];
    foreach($out as $i=>$section)if($section===null){$section=$sections[$i];unset($section['land']);$changed[$i]=$section;}
    if(!$changed)return llama_dispersed_road_validate($out);
    // Recheck all lines together so private parcels split all affected roads.
    // If coverage fails, retain previous exact-geometry classifications.
    $fresh=llama_road_land_apply($sections,$query);
    if(count($fresh)===count($sections)&&!array_filter($fresh,static fn($s)=>($s['land']??'unverified')!=='unverified')){
        foreach($out as $i=>$section)if($section!==null)$fresh[$i]['land']=$section['land'];
    }
    return llama_dispersed_road_validate($fresh);
}
