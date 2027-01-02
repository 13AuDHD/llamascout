<?php
declare(strict_types=1);
require_once __DIR__.'/place-road-import.php';
require_once __DIR__.'/place-road-mvum.php';
require_once __DIR__.'/osm-place-boundary.php';
require_once __DIR__.'/place-road-land.php';
require_once __DIR__.'/universal-import-place.php';
require_once __DIR__.'/site-inventory-import.php';

// One official USFS route, with nearby mapped OSM points for human review.
function llama_road_discovery_sites(array $sections,?array $response): array {
    if (!llama_osm_boundary_response_usable($response) || count($response['elements'])>250)
        throw new RuntimeException('OSM campsite lookup failed or exceeded its limit. Try a shorter road.');
    $sites=[];
    foreach ($response['elements'] as $node) {
        $tags=$node['tags']??[];
        $id=(string)($node['id']??'');
        if (($node['type']??'')!=='node' || !preg_match('/^[1-9][0-9]{0,18}$/D',$id)
            || !in_array($tags['tourism']??'',['camp_pitch','camp_site'],true)
            || in_array($tags['access']??'',['no','private'],true)) continue;
        $point=llama_road_import_point($node['lat']??null,$node['lon']??null);
        if ($point===null) continue;
        $distance=INF;
        foreach ($sections as $s) $distance=min($distance,llama_road_import_distance($point,$s['geometry']['coordinates']));
        if ($distance>150) continue;
        $sites['node-'.$id]=['id'=>$id,'code'=>'','name'=>mb_substr(trim((string)($tags['name']??$tags['ref']??'')),0,100),
            'kind'=>$tags['tourism'],'latitude'=>$point[1],'longitude'=>$point[0],'distance'=>(int)round($distance),
            'url'=>'https://www.openstreetmap.org/node/'.$id];
    }
    uasort($sites,static fn($a,$b)=>$a['distance']<=>$b['distance'] ?: strcmp($a['id'],$b['id']));
    if (count($sites)>100) throw new RuntimeException('More than 100 nearby camping points. Review a smaller road manually.');
    $number=0;foreach ($sites as &$site) $site['code']=sprintf('%02d',++$number);
    unset($site);
    return $sites;
}
function llama_road_discovery(string $road,string $name,mixed $lat,mixed $lon,?callable $roadQuery=null,?callable $osmQuery=null,?callable $mvumQuery=null): array {
    $road=trim($road);$name=trim($name);
    $point=llama_road_import_point($lat,$lon);
    if ($road==='' || mb_strlen($road)>100 || !$point || mb_strlen($name)>200)
        throw new InvalidArgumentException('Enter a road name or FR number and nearby latitude/longitude.');
    $search=llama_road_import_hint($road)!==null?$road:$road.' Dispersed Camping';
    if ($name==='') $name=$search;
    $place=['name'=>$search,'latitude'=>$point[1],'longitude'=>$point[0]];
    $match=llama_road_import_plan($place,[],$roadQuery??'llama_road_import_query');
    if ($match['state']!=='road_matched') throw new RuntimeException(match($match['state']){
        'road_ambiguous'=>'Multiple roads match. Enter the official FR number and a more precise nearby point.',
        'road_unavailable'=>'USFS road lookup unavailable. Try again later.',
        default=>'No unique USFS road within 1 km of this point. Check the official road number and coordinates.'});
    $sections=$match['sections'];$points=[];
    $mvum=$roadQuery!==null&&$mvumQuery===null?[]:llama_mvum_lookup($sections,$mvumQuery);
    foreach ($sections as $s) foreach ($s['geometry']['coordinates'] as $p) $points[]=$p;
    $xs=array_column($points,0);$ys=array_column($points,1);
    $padX=.002/max(.1,cos(deg2rad($point[1])));$box=[min($ys)-.002,min($xs)-$padX,max($ys)+.002,max($xs)+$padX];
    if ($box[1]<-180 || $box[3]>180 || $box[2]-$box[0]>.5 || $box[3]-$box[1]>.5) throw new RuntimeException('Road extent is too large for campsite discovery.');
    $bbox=implode(',',array_map(static fn($n)=>number_format($n,7,'.',''),$box));
    $query='[out:json][timeout:10];node["tourism"~"^(camp_pitch|camp_site)$"]('.$bbox.');out body 251;';
    $diagnostics=[];
    $response=$osmQuery?$osmQuery($query):llama_osm_boundary_lookup($place,null,$diagnostics,$query);
    $siteError='';
    try {$sites=llama_road_discovery_sites($sections,$response);}
    catch (RuntimeException $e) {$sites=[];$siteError=$e->getMessage();}
    // Use a real vertex nearest the supplied search point as the Place reference pin.
    $nearest=null;$distance=INF;
    foreach ($points as $p) {
        $d=hypot(($p[0]-$point[0])*cos(deg2rad($point[1])),$p[1]-$point[1]);
        if ($d<$distance) {$distance=$d;$nearest=$p;}
    }
    return ['name'=>$name,'route_key'=>$match['route_key'],'sections'=>$sections,'sites'=>$sites,'site_error'=>$siteError,
        'latitude'=>$nearest[1],'longitude'=>$nearest[0],'bounds'=>$box,'mvum'=>$mvum];
}
function llama_road_discovery_source(array $plan): array {
    $key=$plan['route_key'];
    return ['record_id'=>hash('sha256','USFS road:'.$key),
        'source_url'=>!empty($plan['catalog_mvum'])?(count($plan['route_keys']??[])>1?llama_usfs_catalog_group_source_url($plan['route_keys']):llama_usfs_catalog_source_url($key)):'https://apps.fs.usda.gov/arcx/rest/services/EDW/EDW_RoadBasic_01/MapServer/0'];
}
function llama_road_discovery_conflicts(PDO $db,array $plan): array {
    $keys=$plan['route_keys']??[$plan['route_key']];
    $linked=null;
    // All official identities in a group must pass the existing exact checks.
    foreach ($keys as $key) {
        $q=$db->prepare("SELECT p.id,p.name FROM place_external_sources s JOIN places p ON p.id=s.place_id
            WHERE s.source_provider='universal' AND s.source_external_id=? ORDER BY p.id LIMIT 1");
        $q->execute([hash('sha256','USFS road:'.$key)]);$linked=$q->fetch(PDO::FETCH_ASSOC)?:null;
        if (!$linked) {
            $q=$db->prepare("SELECT p.id,p.name FROM place_dispersed_roads r JOIN places p ON p.id=r.place_id
                WHERE JSON_CONTAINS(r.sections_json,JSON_OBJECT('route_key',?))=1 ORDER BY p.id LIMIT 1");
            $q->execute([$key]);$linked=$q->fetch(PDO::FETCH_ASSOC)?:null;
        }
        if ($linked) break;
    }
    [$south,$west,$north,$east]=$plan['bounds'];
    $q=$db->prepare("SELECT id,name,status FROM places WHERE name=? OR
        (type='dispersed-camping' AND latitude BETWEEN ? AND ? AND longitude BETWEEN ? AND ?) ORDER BY id LIMIT 51");
    $q->execute([$plan['name'],$south,$north,$west,$east]);
    $near=$q->fetchAll(PDO::FETCH_ASSOC);
    if (count($near)>50) throw new RuntimeException('Too many nearby Places; reconcile manually.');
    return ['linked'=>$linked,'near'=>$near];
}
function llama_road_discovery_selected(array $plan,array $keys): array {
    if (count($keys)>100 || count(array_unique($keys,SORT_STRING))!==count($keys)) throw new InvalidArgumentException('Invalid Site selection.');
    $out=[];$number=0;
    foreach ($plan['sites'] as &$site) $site['code']=sprintf('%02d',++$number);
    unset($site);
    foreach ($keys as $key) {
        if (!is_string($key)||!isset($plan['sites'][$key])) throw new InvalidArgumentException('Review the mapped Sites again.');
        $out[]=$plan['sites'][$key];
    }
    return $out;
}
/** Manual map pins are reviewed by Admin, never attributed to OSM. */
function llama_road_discovery_manual(array $plan,mixed $raw): array {
    if (!is_string($raw)||strlen($raw)>16000) throw new InvalidArgumentException('Invalid manual Site pins.');
    $pins=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
    if (!is_array($pins)||!array_is_list($pins)||count($pins)+count($plan['sites'])>100)
        throw new InvalidArgumentException('Review at most 100 mapped and manual Sites.');
    $out=[];$number=count($plan['sites']);
    foreach ($pins as $pin) {
        if (!is_array($pin)) throw new InvalidArgumentException('Invalid manual Site pin.');
        $point=llama_road_import_point($pin['latitude']??null,$pin['longitude']??null);
        if (!$point) throw new InvalidArgumentException('Invalid manual Site coordinates.');
        $distance=INF;
        foreach ($plan['sections'] as $section) $distance=min($distance,llama_road_import_distance($point,$section['geometry']['coordinates']));
        if ($distance>150) throw new InvalidArgumentException('Manual Sites must be within 150 m of the reviewed road.');
        foreach (array_merge(array_values($plan['sites']),$out) as $other) {
            if (hypot(($point[0]-$other['longitude'])*cos(deg2rad($point[1])), $point[1]-$other['latitude'])*111195<3)
                throw new InvalidArgumentException('A manual pin overlaps another Site. Select the existing point instead.');
        }
        $out[]=['code'=>sprintf('%02d',++$number),'latitude'=>$point[1],'longitude'=>$point[0],'url'=>null];
    }
    return $out;
}
function llama_road_discovery_publish(PDO $db,int $actor,array $plan,array $keys,bool $confirmed,bool $distinct,string $manual='[]'): array {
    if (!$confirmed || $actor<1 || $db->inTransaction() || !llama_dispersed_road_ready($db))
        throw new InvalidArgumentException('Confirm the road review and ensure the road migration is installed.');
    $sites=array_merge(llama_road_discovery_selected($plan,$keys),llama_road_discovery_manual($plan,$manual));
    // All new geometry remains unknown even when public land is mapped.
    $sections=llama_road_land_apply($plan['sections']);
    $lock=llama_nps_publication_lock($db,0);
    try {
        $db->beginTransaction();
        $conflicts=llama_road_discovery_conflicts($db,$plan);
        if ($conflicts['linked']) throw new InvalidArgumentException('This official route already belongs to Place #'.$conflicts['linked']['id'].'. Open its road editor instead.');
        if (($plan['conflicts']??null)!==$conflicts) throw new InvalidArgumentException('Possible existing Places changed. Search again.');
        if ($conflicts['near']&&!$distinct) throw new InvalidArgumentException('Review possible existing Places and confirm this road is distinct.');
        $lat=$plan['latitude'];$lon=$plan['longitude'];
        $id=llama_reviewed_external_place_insert($db,['name'=>$plan['name'],'placeType'=>'dispersed-camping',
            'source'=>llama_road_discovery_source($plan),'fields'=>['places'=>['description'=>null,'latitude'=>$lat,'longitude'=>$lon,
            'public_latitude'=>round($lat,1),'public_longitude'=>round($lon,1),'city'=>null,'state'=>$plan['state']??null]]],$actor,'universal','USFS road');
        llama_dispersed_road_write_locked($db,$id,$actor,$sections,hash('sha256','[]'));
        $mvum=llama_mvum_apply($db,$id,$actor,$plan['mvum']??[]);
        llama_site_creation_lock($db,$id);
        $added=0;$held=0;
        if ($sites) {
            $urls=array_values(array_filter(array_column($sites,'url')));$used=[];
            if ($urls) {
                $check=$db->prepare('SELECT source_url FROM place_campsite_facts WHERE source_url IN ('.implode(',',array_fill(0,count($urls),'?')).')');
                $check->execute($urls);$used=array_fill_keys($check->fetchAll(PDO::FETCH_COLUMN),true);
            }
            $new=[];
            foreach ($sites as $site) {
                if ($site['url']!==null && isset($used[$site['url']])) {++$held;continue;}
                $new[$site['code']]=$site;
            }
            if ($new) {
                $inventory=llama_site_inventory_plan($db,$id,'','','https://www.openstreetmap.org/',implode("\n",array_keys($new)));
                $result=llama_site_inventory_apply($db,$id,$actor,$inventory,'Universal Importer');
                $update=$db->prepare('UPDATE place_campsites SET latitude=?,longitude=? WHERE id=? AND place_id=?');
                $fact=$db->prepare('UPDATE place_campsite_facts SET source_url=? WHERE campsite_id=? AND source_provider=? AND source_external_id=?');
                foreach ($result['added'] as $row) {
                    $site=$new[$row['code']];
                    $update->execute([$site['latitude'],$site['longitude'],$row['id'],$id]);
                    $fact->execute([$site['url'],$row['id'],'Universal Importer',$row['source_external_id']]);
                    ++$added;
                }
                $held+=count($result['held']);
            }
        }
        admin_users_audit($db,$actor,null,'universal_import.road_created','Imported reviewed USFS route and selected mapped or manually pinned camping points.',
            ['place_id'=>$id,'route_key'=>$plan['route_key'],'route_keys'=>$plan['route_keys']??[$plan['route_key']],'sites'=>$added,'held'=>$held,'manual_pins'=>count(array_filter($sites,static fn($site)=>$site['url']===null))]);
        $db->commit();
        return ['place_id'=>$id,'sites'=>$added,'held'=>$held,'mvum'=>$mvum];
    } catch (Throwable $e) {if ($db->inTransaction()) $db->rollBack();throw $e;}
    finally {$q=$db->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lock]);}
}

