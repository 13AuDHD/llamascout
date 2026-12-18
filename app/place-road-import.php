<?php
declare(strict_types=1);
require_once __DIR__.'/place-dispersed-roads.php';

/** Match explicit dispersed facility names, not arbitrary campground names or descriptive text. */
function llama_road_import_hint(string $name): ?array {
    $name=trim($name);
    if (!preg_match('/^(.+?)\s+dispersed\s+(?:camping|campgrounds?|campsites?|camp\s+sites?)\s*$/iu',$name,$m)) return null;
    $stem=trim($m[1]);
    // Accept the number alone or a prefixed number within the road name,
    // e.g. Mount Elbert Road (FR 125.B). Never substitute a different branch.
    $number='[0-9]+[A-Z0-9.\\-]*';
    if (preg_match('/^('.$number.')$/iD',$stem,$id))
        return ['id'=>llama_road_import_id($id[1]),'name'=>''];
    if (preg_match_all('/(?:^|[\\s(])(?:FR|FSR|NFSR|FS|Forest\\s+(?:Service\\s+)?Road)\\s*[-# ]*('.$number.')(?=$|[\\s)])/i',$stem,$ids)===1)
        return ['id'=>llama_road_import_id($ids[1][0]),'name'=>''];
    $normalized=llama_road_import_name($stem);
    return strlen($normalized)>=4?['id'=>'','name'=>$normalized]:null;
}
function llama_road_import_id(string $id): string {
    // A dot/hyphen immediately before a letter suffix is presentation only.
    // Keep numeric components such as 125.1B distinct from 125.B.
    return preg_replace('/[.\\-](?=[A-Z])/', '', strtoupper(trim($id)))??'';
}
function llama_road_import_name(string $name): string {
    $name=preg_replace('/\s+(?:road|rd\.?|forest\s+road)\s*$/iu','',trim($name))??'';
    $name=preg_replace('/^mt\.?\s+/iu','Mount ',$name)??$name;
    return preg_replace('/[^\p{L}\p{N}]+/u','',mb_strtolower($name))??'';
}
function llama_road_import_point($lat,$lon): ?array {
    if (!is_numeric($lat)||!is_numeric($lon)) return null;
    $lat=(float)$lat;$lon=(float)$lon;
    return is_finite($lat)&&is_finite($lon)&&abs($lat)<=85&&abs($lon)<=180&&($lat!=0||$lon!=0)?[$lon,$lat]:null;
}
function llama_road_import_distance(array $point,array $coords): float {
    $best=INF;$scale=111195*cos(deg2rad($point[1]));
    for($i=1;$i<count($coords);$i++){
        $a=[($coords[$i-1][0]-$point[0])*$scale,($coords[$i-1][1]-$point[1])*111195];
        $b=[($coords[$i][0]-$point[0])*$scale,($coords[$i][1]-$point[1])*111195];
        $dx=$b[0]-$a[0];$dy=$b[1]-$a[1];$den=$dx*$dx+$dy*$dy;
        $t=$den>0?max(0,min(1,-($a[0]*$dx+$a[1]*$dy)/$den)):0;
        $best=min($best,hypot($a[0]+$t*$dx,$a[1]+$t*$dy));
    }
    return $best;
}
function llama_road_import_query(array $params, bool $mvum=false): ?array {
    if (!function_exists('curl_init')) return null;
    $params+=['outFields'=>'rte_cn,id,name','outSR'=>'4326','returnGeometry'=>'true','resultRecordCount'=>'401','f'=>'geojson'];
    $url=$mvum?'https://apps.fs.usda.gov/arcx/rest/services/EDW/EDW_MVUM_01/MapServer/1/query':'https://apps.fs.usda.gov/arcx/rest/services/EDW/EDW_RoadBasic_01/MapServer/0/query';
    $curl=curl_init($url);if($curl===false)return null;
    $body='';
    curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>http_build_query($params,'','&',PHP_QUERY_RFC3986),CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>10,CURLOPT_ENCODING=>'',CURLOPT_HTTPHEADER=>['Content-Type: application/x-www-form-urlencoded','Accept: application/json','User-Agent: LlamaScout/1.0 (https://llamascout.com)'],
        CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$body):int{if(strlen($body)+strlen($chunk)>4000000)return 0;$body.=$chunk;return strlen($chunk);}]);
    $ok=curl_exec($curl);$status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);curl_close($curl);
    if($ok===false||$status!==200)return null;
    $value=json_decode($body,true);
    return is_array($value)?$value:null;
}
/** Preserve every component of a source feature, never join disjoint lines. */
function llama_road_import_groups(?array $response): ?array {
    if (!$response||isset($response['error'])||!empty($response['exceededTransferLimit'])||!empty($response['properties']['exceededTransferLimit'])||($response['type']??'')!=='FeatureCollection'||!is_array($response['features']??null)||!array_is_list($response['features'])||count($response['features'])>400) return null;
    $groups=[];$total=0;
    foreach($response['features'] as $f){
        $p=array_change_key_case((array)($f['properties']??[]),CASE_LOWER);
        $key=trim((string)($p['rte_cn']??''));
        if(!preg_match('/^[A-Za-z0-9{}_.\-]{1,80}$/D',$key))continue;
        $g=$f['geometry']??[];
        $parts=match($g['type']??''){'LineString'=>[$g['coordinates']??null],'MultiLineString'=>$g['coordinates']??null,default=>null};
        if(!is_array($parts)||!array_is_list($parts)||!$parts){$groups[$key]['invalid']=true;continue;}
        foreach($parts as $coords){
            if(!is_array($coords)||!array_is_list($coords)||count($coords)<2||count($coords)>10000)return null;
            if(($total+=count($coords))>200000)return null;
            try{$section=llama_dispersed_road_validate([['status'=>'unknown','geometry'=>['type'=>'LineString','coordinates'=>$coords],'source'=>'usfs_reference','road_id'=>(string)($p['id']??''),'road_name'=>(string)($p['name']??''),'route_key'=>$key]])[0];}
            catch(InvalidArgumentException $e){$groups[$key]['invalid']=true;continue;}
            $groups[$key]['sections'][]=$section;
        }
    }
    return $groups;
}
function llama_road_import_plan(array $place,array $sites,callable $query): array {
    $hint=llama_road_import_hint((string)($place['name']??''));
    if($hint===null)return ['state'=>'road_no_match'];
    $points=[];
    foreach($sites as $site){$p=llama_road_import_point($site['latitude']??null,$site['longitude']??null);if($p!==null)$points[implode(',',$p)]=$p;}
    $points=array_values($points);
    if(count($points)>5000)return ['state'=>'road_no_match'];
    if($points){
        $xs=array_column($points,0);sort($xs,SORT_NUMERIC);$ys=array_column($points,1);sort($ys,SORT_NUMERIC);$i=(int)floor(count($points)/2);$center=[$xs[$i],$ys[$i]];
    }else{$center=llama_road_import_point($place['latitude']??null,$place['longitude']??null);}
    if($center===null)return ['state'=>'road_no_match'];
    [$lon,$lat]=$center;$dy=0.045;$dx=$dy/max(.1,cos(deg2rad($lat)));
    if($lon-$dx<-180||$lon+$dx>180)return ['state'=>'road_no_match'];
    $response=$query(['where'=>'1=1','geometry'=>implode(',',[$lon-$dx,$lat-$dy,$lon+$dx,$lat+$dy]),'geometryType'=>'esriGeometryEnvelope','inSR'=>'4326','spatialRel'=>'esriSpatialRelIntersects']);
    $groups=llama_road_import_groups($response);if($groups===null)return ['state'=>'road_unavailable'];
    $matches=[];$work=0;
    foreach($groups as $key=>$group){
        if(!empty($group['invalid']))continue;
        $named=false;$near=0;
        foreach($group['sections']??[] as $s){
            if($hint['id']!==''?llama_road_import_id($s['road_id'])===$hint['id']:llama_road_import_name($s['road_name'])===$hint['name'])$named=true;
        }
        if(!$named)continue;
        foreach($group['sections']??[] as $s) $work+=count($s['geometry']['coordinates'])*max(1,count($points));
        if($work>2000000)return ['state'=>'road_no_match'];
        foreach($points?:[$center] as $point){
            foreach($group['sections']??[] as $s){if(llama_road_import_distance($point,$s['geometry']['coordinates'])<=($points?500:1000)){++$near;break;}}
        }
        if($near>count($points?:[$center])/2)$matches[]=(string)$key;
    }
    if(count($matches)!==1)return ['state'=>$matches?'road_ambiguous':'road_no_match'];
    $key=$matches[0];
    // The opaque route key is validated above and not taken from user input.
    $whole=llama_road_import_groups($query(['where'=>"rte_cn = '".$key."'"]));
    if($whole===null||count($whole)!==1||!isset($whole[$key])||!empty($whole[$key]['invalid']))return ['state'=>'road_unavailable'];
    $sections=$whole[$key]['sections']??[];
    try{$sections=llama_dispersed_road_validate($sections);}catch(InvalidArgumentException $e){return ['state'=>'road_no_match'];}
    if(!$sections||array_sum(array_map(static fn($s)=>count($s['geometry']['coordinates']),$sections))*max(1,count($points))>2000000)return ['state'=>'road_no_match'];
    // Avoid auto-importing a huge route that extends far beyond the known
    // campground. This is a geometry limit, not a camping-permission radius.
    foreach($sections as $s)foreach($s['geometry']['coordinates'] as $p){
        if(hypot(($p[0]-$lon)*111195*cos(deg2rad($lat)),($p[1]-$lat)*111195)>25000)return ['state'=>'road_no_match'];
    }
    // Recheck proximity against the full route response.
    $near=0;foreach($points?:[$center] as $p)foreach($sections as $s){if(llama_road_import_distance($p,$s['geometry']['coordinates'])<=($points?500:1000)){++$near;break;}}
    if($near<=count($points?:[$center])/2)return ['state'=>'road_no_match'];
    return ['state'=>'road_matched','sections'=>$sections,'route_key'=>$key];
}
function llama_road_import_missing(PDO $db,int $placeId,int $actor,?callable $query=null): array {
    if($actor<1||$placeId<1||$db->inTransaction())return ['state'=>'road_unavailable'];
    try{
        if(!llama_dispersed_road_ready($db))return ['state'=>'road_schema_missing'];
        $read=$db->prepare('SELECT id,name,type,status,latitude,longitude FROM places WHERE id=?');$read->execute([$placeId]);$place=$read->fetch(PDO::FETCH_ASSOC);
        if(!$place||$place['type']!=='dispersed-camping'||!in_array($place['status'],['active','featured'],true))return ['state'=>'not_applicable'];
        $record=llama_dispersed_road_read($db,$placeId);
        if($record['sections']||$record['revision']!==hash('sha256','[]'))return ['state'=>'road_existing'];
        // Respect previously authored camping-area polygons as well.
        $existing=$db->prepare("SELECT id FROM place_map_features WHERE place_id=? AND feature_type='place_boundary' AND is_active=1 LIMIT 1");
        $existing->execute([$placeId]);if($existing->fetchColumn()!==false)return ['state'=>'existing_boundary'];
        $sites=llama_osm_boundary_site_points($db,$placeId);
        if($query===null&&defined('LLAMA_OSM_PLACE_LOOKUP_OFFLINE')&&LLAMA_OSM_PLACE_LOOKUP_OFFLINE)return ['state'=>'road_unavailable'];
        $plan=llama_road_import_plan($place,$sites,$query??'llama_road_import_query');
        if($plan['state']!=='road_matched')return $plan;
        $guard=static function()use($db,$read,$existing,$placeId,$place,$sites):void{
            $read->execute([$placeId]);$current=$read->fetch(PDO::FETCH_ASSOC);
            $existing->execute([$placeId]);$hasBoundary=$existing->fetchColumn()!==false;$existing->closeCursor();
            if($place!==$current||$hasBoundary||$sites!==llama_osm_boundary_site_points($db,$placeId))throw new RuntimeException('Place or Site coordinates changed during road lookup.');
        };
        require_once __DIR__.'/place-road-land.php';
        $sections=llama_road_land_apply($plan['sections'],$query!==null?static fn()=>null:null);
        require_once __DIR__.'/place-road-mvum.php';
        $mvum=$query===null?llama_mvum_lookup($plan['sections']):[];
        $db->beginTransaction();
        try {
            llama_dispersed_road_write_locked($db,$placeId,$actor,$sections,$record['revision'],$guard);
            llama_mvum_apply($db,$placeId,$actor,$mvum);
            $db->commit();
        } catch(Throwable $e) {if ($db->inTransaction()) $db->rollBack();throw $e;}
        return ['state'=>'road_imported','section_count'=>count($sections),'route_key'=>$plan['route_key']];
    }catch(Throwable $e){if(function_exists('llama_log_caught_exception'))llama_log_caught_exception($e,'place.road.auto_import',['place_id'=>$placeId]);return ['state'=>'road_unavailable'];}
}

