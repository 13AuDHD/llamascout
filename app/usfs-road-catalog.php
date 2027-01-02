<?php
declare(strict_types=1);

require_once __DIR__.'/universal-import-road.php';
require_once __DIR__.'/osm-resource-import.php';

const LLAMA_USFS_CATALOG_FILTER="symbol IN ('1','2','3','4','11','12') AND system LIKE 'NFSR%' AND jurisdiction LIKE 'FS -%'";

function llama_usfs_catalog_state_geometry(string $state,float $offset=0.001,?callable $fetch=null): array {
    $name=llama_osm_resource_states()[$state]??null;
    if (!$name || !in_array($offset,[0.001,0.003,0.01],true)) throw new InvalidArgumentException('Choose a state.');
    $url='https://tigerweb.geo.census.gov/arcgis/rest/services/TIGERweb/State_County/MapServer/0/query?'.http_build_query([
        'f'=>'json','where'=>"NAME='".str_replace("'","''",$name)."'",
        'outFields'=>'NAME','returnGeometry'=>'true','outSR'=>4326,'maxAllowableOffset'=>$offset,
    ],'','&',PHP_QUERY_RFC3986);
    $response=($fetch??'llama_import_source_fetch')($url);
    $data=json_decode($response['body'],true,512,JSON_THROW_ON_ERROR);
    $feature=$data['features'][0]??null;
    $g=$feature['geometry']??null;
    if (isset($data['error'])||count($data['features']??[])!==1||($feature['attributes']['NAME']??'')!==$name
        ||!is_array($g['rings']??null)||!$g['rings']) throw new RuntimeException('Official state boundary unavailable.');
    $vertices=0;
    foreach ($g['rings'] as $ring) {
        if (!is_array($ring)||count($ring)<4||($vertices+=count($ring))>100000) throw new RuntimeException('State boundary is too complex.');
        foreach ($ring as $point) if (!is_array($point)||count($point)<2||!llama_road_import_point($point[1],$point[0])) throw new RuntimeException('State boundary is invalid.');
    }
    return ['rings'=>$g['rings'],'spatialReference'=>['wkid'=>4326]];
}

function llama_usfs_catalog_route_key(string $key): bool {
    return (bool)preg_match('/^[A-Za-z0-9{}_.\-]{1,80}$/D',$key);
}

/** The scope list is independent of the first catalog batch. */
function llama_usfs_catalog_scopes(array $geometry,?callable $query=null): array {
    $params=['f'=>'json','where'=>LLAMA_USFS_CATALOG_FILTER,'geometry'=>json_encode($geometry,JSON_THROW_ON_ERROR),
        'geometryType'=>'esriGeometryPolygon','inSR'=>4326,'spatialRel'=>'esriSpatialRelIntersects',
        'outFields'=>'forestname,districtname','returnGeometry'=>'false','returnDistinctValues'=>'true','orderByFields'=>'forestname,districtname'];
    $data=$query?$query($params):llama_road_import_query($params,true);
    if (!$data||isset($data['error'])||!empty($data['exceededTransferLimit'])||!is_array($data['features']??null))
        throw new RuntimeException('Forest and district filters unavailable.');
    $scopes=[];
    foreach ($data['features'] as $f) {
        $a=array_change_key_case((array)($f['attributes']??[]),CASE_LOWER);
        $forest=trim((string)($a['forestname']??''));$district=trim((string)($a['districtname']??''));
        if ($forest===''||strlen($forest)>150||strlen($district)>150) continue;
        $scopes[hash('sha256',$forest.'|')]=['forest'=>$forest,'district'=>''];
        if ($district!=='') $scopes[hash('sha256',$forest.'|'.$district)]=['forest'=>$forest,'district'=>$district];
    }
    uasort($scopes,static fn($a,$b)=>strcasecmp($a['forest'],$b['forest'])?:strcasecmp($a['district'],$b['district']));
    return $scopes;
}

function llama_usfs_catalog_search_filter(string $road,array $scope=[]): string {
    $literal=static fn(string $v)=>"'".str_replace("'","''",$v)."'";
    $parts=[];
    if (!empty($scope['forest'])) $parts[]='forestname='.$literal($scope['forest']);
    if (!empty($scope['district'])) $parts[]='districtname='.$literal($scope['district']);
    $road=trim($road);
    if ($road!=='') {
        if (strlen($road)>80||!preg_match('/^[\p{L}\p{N} .\'\-]+$/uD',$road))
            throw new InvalidArgumentException('Use a road name or number without wildcards.');
        $road=mb_strtoupper(trim(preg_replace('/^(?:FR|FSR|NFSR|FOREST (?:SERVICE )?ROAD)\s+/i','',$road)??$road));
        if (preg_match('/^[0-9][A-Z0-9.\-]*$/D',$road)) {
            $parts[]='UPPER(id) LIKE '.$literal($road.'%');
        } else {
            $abbrev=preg_replace('/\bCREEK\b/u','CRK',$road)??$road;
            $terms=array_unique([$road,$abbrev]);
            $parts[]='('.implode(' OR ',array_map(static fn($v)=>'UPPER(name) LIKE '.$literal('%'.$v.'%'),$terms)).')';
        }
    }
    return $parts?' AND '.implode(' AND ',$parts):'';
}

/** ArcGIS spatial group queries may ignore resultOffset/resultRecordCount.
 * Keyset pagination by the stable route identity works without missing or
 * repeating the same road across source batches. */
function llama_usfs_catalog_batch(array $geometry,string $after='',?callable $query=null,string $road='',array $scope=[]): array {
    if ($after!==''&&!llama_usfs_catalog_route_key($after)) throw new InvalidArgumentException('Invalid road catalog cursor.');
    $where=LLAMA_USFS_CATALOG_FILTER." AND rte_cn IS NOT NULL".llama_usfs_catalog_search_filter($road,$scope);
    if ($after!=='') $where.=" AND rte_cn > '".$after."'";
    $params=['f'=>'json','where'=>$where,'geometry'=>json_encode($geometry,JSON_THROW_ON_ERROR),
        'geometryType'=>'esriGeometryPolygon','inSR'=>4326,'spatialRel'=>'esriSpatialRelIntersects','returnGeometry'=>'false',
        'groupByFieldsForStatistics'=>'rte_cn','outStatistics'=>json_encode([
            ['statisticType'=>'min','onStatisticField'=>'id','outStatisticFieldName'=>'roadid'],
            ['statisticType'=>'min','onStatisticField'=>'name','outStatisticFieldName'=>'roadname'],
            ['statisticType'=>'min','onStatisticField'=>'forestname','outStatisticFieldName'=>'forest'],
            ['statisticType'=>'min','onStatisticField'=>'districtname','outStatisticFieldName'=>'district'],
        ],JSON_THROW_ON_ERROR),'orderByFields'=>'rte_cn','resultRecordCount'=>2000];
    $data=$query?$query($params):llama_road_import_query($params,true);
    if (!$data||isset($data['error'])||!is_array($data['features']??null)||count($data['features'])>2000)
        throw new RuntimeException('USFS road catalog unavailable. Retry; no roads have been changed.');
    $rows=[];$last=$after;
    foreach ($data['features'] as $feature) {
        $a=array_change_key_case((array)($feature['attributes']??[]),CASE_LOWER);
        $key=(string)($a['rte_cn']??'');
        if (!llama_usfs_catalog_route_key($key)||($last!==''&&strcmp($key,$last)<=0)) throw new RuntimeException('Road catalog response is incomplete or unordered.');
        $last=$key;$rows[]=['key'=>$key,'id'=>trim((string)($a['roadid']??'')),'name'=>trim((string)($a['roadname']??'')),
            'forest'=>trim((string)($a['forest']??'')),'district'=>trim((string)($a['district']??''))];
    }
    $more=!empty($data['exceededTransferLimit']);
    if ($more&&!$rows) throw new RuntimeException('USFS catalog did not advance. Retry.');
    return ['rows'=>$rows,'next'=>$more?$last:''];
}

/** Retry complex coastlines with a coarser Census outline rather than
 * reporting a failed geometry request as an empty catalog. */
function llama_usfs_catalog_start(string $state,?callable $fetch=null,?callable $query=null): array {
    foreach ([0.001,0.003,0.01] as $offset) {
        try {
            $geometry=llama_usfs_catalog_state_geometry($state,$offset,$fetch);
            $batch=llama_usfs_catalog_batch($geometry,'',$query);
            return ['geometry'=>$geometry,'offset'=>$offset,'batch'=>$batch];
        } catch (RuntimeException|JsonException $e) { $last=$e; }
    }
    throw new RuntimeException('State road catalog could not be loaded. Retry rather than treating it as empty.',0,$last??null);
}

function llama_usfs_catalog_inside(array $point,array $geometry): bool {
    $inside=false;
    foreach ($geometry['rings'] as $ring) {
        $hit=false;
        for ($i=0,$j=count($ring)-1;$i<count($ring);$j=$i++) {
            [$xi,$yi]=$ring[$i];[$xj,$yj]=$ring[$j];
            if (($yi>$point[1])!==($yj>$point[1])&&$point[0]<($xj-$xi)*($point[1]-$yi)/($yj-$yi)+$xi) $hit=!$hit;
        }
        if ($hit) $inside=!$inside;
    }
    return $inside;
}

function llama_usfs_catalog_source_url(string $key): string {
    if (!llama_usfs_catalog_route_key($key)) throw new InvalidArgumentException('Invalid official route.');
    return 'https://apps.fs.usda.gov/arcx/rest/services/EDW/EDW_MVUM_01/MapServer/1/query?'.http_build_query(
        ['where'=>"rte_cn='".$key."'",'outFields'=>'*','returnGeometry'=>'false','f'=>'pjson'],'','&',PHP_QUERY_RFC3986);
}

/** Use the selected official route identity directly; no name/proximity search.
 * Motorized geometry and vehicle dates reference the same source key. */
function llama_usfs_catalog_plan(string $state,array $row,array $geometry,?callable $query=null): array {
    $key=(string)($row['key']??'');$stateName=llama_osm_resource_states()[$state]??null;
    if (!$stateName||!llama_usfs_catalog_route_key($key)) throw new InvalidArgumentException('Choose a listed road.');
    $query??=static fn($params)=>llama_road_import_query($params,true);
    $where="rte_cn='".$key."' AND ".LLAMA_USFS_CATALOG_FILTER;
    $response=$query(['where'=>$where,'outFields'=>'rte_cn,id,name','outSR'=>4326,'returnGeometry'=>'true','f'=>'geojson','resultRecordCount'=>401]);
    $groups=llama_road_import_groups($response);
    if (!$groups||count($groups)!==1||!isset($groups[$key])||!empty($groups[$key]['invalid']))
        throw new RuntimeException('Complete official road geometry unavailable. It was not imported.');
    $sections=llama_dispersed_road_validate($groups[$key]['sections']);
    $vertices=[];$pin=null;
    foreach ($sections as $section) foreach ($section['geometry']['coordinates'] as $p) {
        $vertices[]=$p;
        if ($pin===null&&llama_usfs_catalog_inside($p,$geometry)) $pin=$p;
    }
    if (!$pin) throw new RuntimeException('No road vertex inside the selected state. Check the boundary and choose another state.');
    $xs=array_column($vertices,0);$ys=array_column($vertices,1);
    $bounds=[min($ys)-.002,min($xs)-.002,max($ys)+.002,max($xs)+.002];
    // The schedule planner checks full coverage, mileage and all vehicle classes.
    $access=$query(['where'=>"rte_cn='".$key."'",'outFields'=>'*','returnGeometry'=>'false','f'=>'json','resultRecordCount'=>101]);
    $mvum=llama_mvum_plan($sections,$access);
    $details=[];
    if ($access&&!isset($access['error'])&&empty($access['exceededTransferLimit'])&&count($access['features']??[])<=100) {
        foreach ($access['features']??[] as $f) {
            $a=array_change_key_case((array)($f['attributes']??[]),CASE_LOWER);
            if ((string)($a['rte_cn']??'')!==$key) {$details=[];break;}
            $vehicles=[];
            foreach (llama_mvum_vehicle_classes() as $field=>$label) $vehicles[$label]=[
                'status'=>trim((string)($a[$field]??'')),'dates'=>trim((string)($a[$field.'_datesopen']??''))];
            $details[]=['start'=>(string)($a['bmp']??''),'end'=>(string)($a['emp']??''),'vehicles'=>$vehicles];
        }
    }
    $roadId=trim((string)($sections[0]['road_id']??$row['id']));
    $roadName=trim((string)($sections[0]['road_name']??$row['name']));
    $label=$roadName!==''?mb_convert_case($roadName,MB_CASE_TITLE,'UTF-8'):'Forest Road '.$roadId;
    if ($roadId!==''&&$roadName!=='') $label.=' (FR '.$roadId.')';
    $name=$label.' Dispersed Camping';
    return ['name'=>$name,'route_key'=>$key,'sections'=>$sections,'sites'=>[],'site_error'=>'',
        'latitude'=>$pin[1],'longitude'=>$pin[0],'bounds'=>$bounds,'mvum'=>$mvum,'access_details'=>$details,
        'catalog_mvum'=>true,'state'=>$stateName,'row'=>$row];
}

/** A numbered parent and its explicitly suffixed routes, not a loose prefix. */
function llama_usfs_catalog_family_member(string $parent, string $candidate): bool {
    return preg_match('/^[0-9]+$/D',$parent) && $candidate!==$parent
        && preg_match('/^'.preg_quote($parent,'/').'(?:[.\\-][A-Z0-9]+|[A-Z][A-Z0-9]*)$/iD',trim($candidate));
}
function llama_usfs_catalog_family_candidates(array $root,array $rows): array {
    $result=[];
    if (!preg_match('/^[0-9]+$/D',(string)($root['id']??'')) || empty($root['forest']) || empty($root['district'])) return [];
    foreach ($rows as $row) {
        if (($row['key']??'')===($root['key']??'') || !llama_usfs_catalog_route_key((string)($row['key']??''))) continue;
        if (($row['forest']??'')!==$root['forest'] || ($row['district']??'')!==$root['district']) continue;
        if (llama_usfs_catalog_family_member((string)$root['id'],(string)($row['id']??''))) $result[$row['key']]=$row;
    }
    uasort($result,static fn($x,$y)=>strnatcasecmp($x['id'],$y['id'])?:strcmp($x['key'],$y['key']));
    return $result;
}
/** An endpoint near another route is a suggested connection, not a new
 * geometry segment. Test both directions; crossings alone do not qualify. */
function llama_usfs_catalog_route_gap(array $a,array $b): float {
    $distance=INF;
    foreach ([[$a,$b],[$b,$a]] as [$from,$to]) foreach ($from as $section) {
        $points=$section['geometry']['coordinates'];
        foreach ([$points[0],$points[count($points)-1]] as $point)
            foreach ($to as $target) $distance=min($distance,llama_road_import_distance($point,$target['geometry']['coordinates']));
    }
    return $distance;
}
/** Transitive connection through a genuinely connected spur is allowed.
 * Same-family isolated components remain visible as held candidates. */
function llama_usfs_catalog_connected_family(string $root,array $groups,float $tolerance=15.0): array {
    if (empty($groups[$root]['sections'])||!empty($groups[$root]['invalid'])) throw new RuntimeException('Parent road geometry is unavailable.');
    $connected=[$root=>['via'=>null,'gap'=>0.0]];
    $queue=[$root];$valid=[];
    foreach ($groups as $key=>$group) if (!empty($group['sections'])&&empty($group['invalid'])) $valid[$key]=$group['sections'];
    while ($queue) {
        $key=array_shift($queue);
        foreach ($valid as $other=>$sections) {
            if (isset($connected[$other])) continue;
            $distance=llama_usfs_catalog_route_gap($valid[$key],$sections);
            if ($distance<=$tolerance) {$connected[$other]=['via'=>$key,'gap'=>$distance];$queue[]=$other;}
        }
    }
    return $connected;
}
function llama_usfs_catalog_group_source_url(array $keys): string {
    if (!$keys||count($keys)>21) throw new InvalidArgumentException('Invalid road family.');
    foreach ($keys as $key) if (!llama_usfs_catalog_route_key((string)$key)) throw new InvalidArgumentException('Invalid road identity.');
    $where="rte_cn IN ('".implode("','",$keys)."')";
    return 'https://apps.fs.usda.gov/arcx/rest/services/EDW/EDW_MVUM_01/MapServer/1/query?'.http_build_query(
        ['where'=>$where,'outFields'=>'*','returnGeometry'=>'false','f'=>'pjson'],'','&',PHP_QUERY_RFC3986);
}
/** Aggregate only facts corroborated on every connected route. A Place-wide
 * calendar is permitted only if all constituent route calendars agree. */
function llama_usfs_catalog_group_mvum(array $plans,string $root,array $keys): array {
    foreach ($plans as $plan) if (empty($plan['mvum']['answers'])) return [];
    $first=$plans[$root]['mvum'];
    $answers=$first['answers'];
    unset($answers['road'],$answers['dispersed_road_length'],$answers['dispersed_road_seasonal_restrictions']);
    foreach ($plans as $plan) foreach ($answers as $key=>$value)
        if (($plan['mvum']['answers'][$key]??null)!==$value) unset($answers[$key]);
    if (isset($first['answers']['road'])) $answers['road']=$first['answers']['road'];
    $lengths=[];$notes=[];$season=$first['season']??null;
    $uniform=$season!==null;
    foreach ($plans as $plan) {
        $m=$plan['mvum'];$a=$m['answers'];
        if (isset($a['dispersed_road_length'])) $lengths[]=(float)$a['dispersed_road_length'];
        if (isset($a['dispersed_road_seasonal_restrictions'])) $notes[]='FR '.$plan['row']['id'].': '.$a['dispersed_road_seasonal_restrictions'];
        if (!$m['season']||!$season||$m['season']['start_mmdd']!==$season['start_mmdd']||$m['season']['end_mmdd']!==$season['end_mmdd']) $uniform=false;
    }
    if (count($lengths)===count($plans)) $answers['dispersed_road_length']=(string)round(array_sum($lengths),3);
    $note=implode(' ',$notes);
    if (count($notes)===count($plans)&&strlen($note)<=3000) $answers['dispersed_road_seasonal_restrictions']=$note;
    $url=llama_usfs_catalog_group_source_url($keys);
    if (!$uniform) $season=null;
    else $season['source_url']=$url;
    return ['answers'=>$answers,'season'=>$season,'source_url'=>$url,'route_key'=>$root];
}
/** Fetch same-scope candidates independently of the displayed source batch,
 * then review the complete official geometries as one connected network. */
function llama_usfs_catalog_family_plan(string $state,array $row,array $stateGeometry,?callable $query=null,?array $candidateRows=null): array {
    $query??=static fn($params)=>llama_road_import_query($params,true);
    if (!preg_match('/^[0-9]+$/D',(string)($row['id']??''))||empty($row['forest'])||empty($row['district'])) throw new InvalidArgumentException('Choose a numbered parent road with an identified forest and ranger district.');
    $root=(string)$row['key'];
    if (!llama_usfs_catalog_route_key($root)) throw new InvalidArgumentException('Invalid official route.');
    if ($candidateRows===null) {
        $batch=llama_usfs_catalog_batch($stateGeometry,'',$query,(string)$row['id'],['forest'=>$row['forest'],'district'=>$row['district']]);
        if ($batch['next']!=='') throw new RuntimeException('Too many matching roads to verify a family safely.');
        $candidateRows=$batch['rows'];
    }
    $candidates=llama_usfs_catalog_family_candidates($row,$candidateRows);
    if (count($candidates)>20) throw new RuntimeException('More than 20 possible branches. Review a smaller group.');
    $family=[$root=>$row]+$candidates;
    $keys=array_map('strval',array_keys($family));
    $where="rte_cn IN ('".implode("','",$keys)."') AND ".LLAMA_USFS_CATALOG_FILTER;
    $geo=$query(['where'=>$where,'outFields'=>'rte_cn,id,name,forestname,districtname','outSR'=>4326,'returnGeometry'=>'true','f'=>'geojson','resultRecordCount'=>401]);
    $groups=llama_road_import_groups($geo);
    if (!$groups) throw new RuntimeException('Complete road family geometry unavailable. No roads were imported.');
    $features=[];
    foreach ($geo['features'] as $feature) {
        $props=array_change_key_case((array)($feature['properties']??[]),CASE_LOWER);$key=(string)($props['rte_cn']??'');
        if (!isset($family[$key])) throw new RuntimeException('Unexpected official route in family response.');
        // Do not auto-group a route carrying another jurisdiction or district.
        if (trim((string)($props['forestname']??''))!==$row['forest'] || trim((string)($props['districtname']??''))!==$row['district']) $groups[$key]['invalid']=true;
        $features[$key][]=$feature;
    }
    $connected=llama_usfs_catalog_connected_family($root,$groups);
    $included=[];$held=[];
    foreach ($family as $key=>$member) {
        if (isset($connected[$key])) $included[$key]=$member+['via'=>$connected[$key]['via'],'gap'=>$connected[$key]['gap']];
        else $held[$key]=$member+['reason'=>empty($groups[$key]['sections'])||!empty($groups[$key]['invalid'])?'Geometry or district not verified':'No verified connection to the selected road family'];
    }
    $keys=array_map('strval',array_keys($included));
    // Retrieve access rows for the included source identities only. Preserve
    // the original exact per-route planner, without treating dates as uniform.
    $access=$query(['where'=>"rte_cn IN ('".implode("','",$keys)."')",'outFields'=>'*','returnGeometry'=>'false','f'=>'json','resultRecordCount'=>401]);
    $accessByKey=[];
    if (is_array($access)&&!isset($access['error'])&&empty($access['exceededTransferLimit'])&&count($access['features']??[])<=400) {
        foreach ($access['features']??[] as $feature) {
            $props=array_change_key_case((array)($feature['attributes']??[]),CASE_LOWER);$key=(string)($props['rte_cn']??'');
            if (isset($included[$key])) $accessByKey[$key][]=$feature;
        }
    }
    $plans=[];$sections=[];$details=[];$points=[];
    foreach ($included as $key=>$member) {
        $p=llama_usfs_catalog_plan($state,$member,$stateGeometry,static function($params)use($key,$features,$accessByKey) {
            return ($params['f']??'')==='geojson'?['type'=>'FeatureCollection','features'=>$features[$key]]:['features'=>$accessByKey[$key]??[]];
        });
        $plans[$key]=$p;
        foreach($p['sections'] as $section){$sections[]=$section;array_push($points,...$section['geometry']['coordinates']);}
        foreach($p['access_details'] as $d) $details[]=$d+['road'=>$member['id']];
        $included[$key]['miles']=llama_mvum_route_miles($p['sections']);
    }
    $plan=$plans[$root];
    $plan['sections']=llama_dispersed_road_validate($sections);
    $xs=array_column($points,0);$ys=array_column($points,1);
    $plan['bounds']=[min($ys)-.002,min($xs)-.002,max($ys)+.002,max($xs)+.002];
    $plan['route_keys']=$keys;
    $plan['family_included']=$included;
    $plan['family_held']=$held;
    $plan['access_details']=$details;
    $plan['mvum']=count($plans)>1?llama_usfs_catalog_group_mvum($plans,$root,$keys):$plan['mvum'];
    return $plan;
}
