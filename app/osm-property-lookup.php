<?php
declare(strict_types=1);
require_once __DIR__.'/osm-resource-browser.php';
require_once __DIR__.'/osm-place-boundary.php';

const LLAMA_OSM_PROPERTY_LOOKUP_BATCH=12;

/** Provider failure is distinct from database contention or invalid local data. */
final class LlamaOsmPropertyUnavailable extends RuntimeException {}

/** Only mapped properties, never operator-name or radius guesses. */
function llama_osm_property_lookup_kind(array $t): ?string {
    foreach (['disused','abandoned','construction','demolished'] as $key) if (($t[$key]??'')==='yes') return null;
    $tourism=$t['tourism']??''; $amenity=$t['amenity']??''; $landuse=$t['landuse']??''; $building=$t['building']??'';
    if (in_array($tourism,['camp_site','caravan_site'],true)) return 'campground';
    if (in_array($tourism,['theme_park','zoo','resort'],true)) return $tourism;
    if (($t['leisure']??'')==='water_park') return 'water_park';
    if ($landuse==='military') return 'military';
    if (in_array($amenity,['university','college'],true)||$landuse==='university') return 'campus';
    if (in_array($amenity,['school','kindergarten'],true)||$landuse==='school') return 'school';
    if (($t['shop']??'')==='mall') return 'mall';
    if ($amenity==='hospital'||($t['healthcare']??'')==='hospital') return 'hospital';
    if (($t['leisure']??'')==='stadium') return 'stadium';
    return ['university'=>'campus','college'=>'campus','school'=>'school','kindergarten'=>'school','mall'=>'mall','hospital'=>'hospital','stadium'=>'stadium'][$building]??null;
}

/** Separate each exact location with markers so an enclosing area for one
 * point cannot accidentally be assigned to another point in the batch.
 * The Overpass area index supplies containment, not proximity. */
function llama_osm_property_lookup_query(array $points): string {
    if (!$points || count($points)>LLAMA_OSM_PROPERTY_LOOKUP_BATCH) throw new InvalidArgumentException('Invalid property lookup batch.');
    $query='[out:json][timeout:6];';
    $filters=[
        'tourism'=>'camp_site|caravan_site|theme_park|zoo|resort',
        'amenity'=>'university|college|school|kindergarten|hospital',
        'landuse'=>'university|school|military',
        'building'=>'university|college|school|kindergarten|mall|hospital|stadium',
        'shop'=>'mall','healthcare'=>'hospital','leisure'=>'stadium|water_park',
    ];
    foreach (array_values($points) as $i=>$p) {
        if (!llama_resource_coordinates_valid($p['latitude']??null,$p['longitude']??null)) throw new InvalidArgumentException('Invalid source coordinates.');
        $query.='is_in('.number_format((float)$p['latitude'],7,'.','').','.number_format((float)$p['longitude'],7,'.','').')->.inside;';
        $query.='(';
        foreach ($filters as $key=>$values) $query.='area.inside["'.$key.'"~"^('.$values.')$"];';
        $query.=')->.properties;';
        if (count($points)>1) $query.='make lookup_marker ::id='.($i+1).', phase="start";out tags;';
        $query.='(way(pivot.properties);rel(pivot.properties););out tags;';
        if (count($points)>1) $query.='make lookup_marker ::id='.($i+1).', phase="end";out tags;';
    }
    return $query;
}

/** Require complete start/end markers for every point, including empty
 * results. A malformed/partial response must never become a negative cache. */
function llama_osm_property_lookup_parse(array $response,int $count): array {
    if (!llama_osm_boundary_response_usable($response) || !empty($response['remark'])) throw new RuntimeException('Incomplete property lookup response.');
    // Single-point fallback needs no synthetic markers. Wrap a complete
    // ordinary Overpass response for the common parser.
    if ($count===1 && !array_filter($response['elements'],static fn($e)=>($e['type']??'')==='lookup_marker')) {
        $response['elements']=array_merge([['type'=>'lookup_marker','id'=>1,'tags'=>['phase'=>'start']]],$response['elements'],[['type'=>'lookup_marker','id'=>1,'tags'=>['phase'=>'end']]]);
    }
    $results=[];$current=null;$matches=[];
    $priority=['campground'=>0,'military'=>1,'theme_park'=>2,'water_park'=>2,'zoo'=>2,'resort'=>3,'school'=>4,'campus'=>4,'mall'=>5,'hospital'=>5,'stadium'=>5];
    foreach ($response['elements'] as $e) {
        if (($e['type']??'')==='lookup_marker') {
            $index=(int)($e['id']??0)-1;
            if (($e['tags']['phase']??'')==='start' && $current===null && $index===count($results) && $index<$count) {
                $current=$index;$matches=[];continue;
            }
            if (($e['tags']['phase']??'')!=='end' || $current===null || $index!==$current) throw new RuntimeException('Property lookup markers did not match.');
            usort($matches,static fn($a,$b)=>[$priority[$a['llama:context:kind']],$a['llama:context:id']]<=>[$priority[$b['llama:context:kind']],$b['llama:context:id']]);
            $results[]=$matches[0]??[];$current=null;continue;
        }
        if ($current===null || !in_array($e['type']??'',['way','relation'],true) || !preg_match('/^[1-9][0-9]{0,19}$/D',(string)($e['id']??''))) throw new RuntimeException('Unexpected property lookup element.');
        $tags=$e['tags']??[];$kind=llama_osm_property_lookup_kind($tags);
        if (!$kind) continue;
        $match=['llama:context:id'=>$e['type'].'/'.$e['id'],'llama:context:kind'=>$kind,'llama:context:name'=>mb_substr((string)($tags['name']??$tags['official_name']??''),0,255)];
        foreach (['access','fee'] as $key) if (!empty($tags[$key])) $match['llama:context:'.$key]=mb_substr((string)$tags[$key],0,255);
        $matches[]=$match;
    }
    if ($current!==null || count($results)!==$count) throw new RuntimeException('Property lookup response ended early.');
    return $results;
}

function llama_osm_property_lookup_fetch(array $points,int $attempt=0): array {
    $query=http_build_query(['data'=>llama_osm_property_lookup_query($points)],'','&',PHP_QUERY_RFC3986);
    // One bounded request per step, never sequential endpoint timeouts.
    $endpoints=llama_osm_boundary_endpoints($points[0]);
    $endpoint=$endpoints[$attempt%count($endpoints)];
    $result=llama_osm_boundary_http($endpoint,$query,9);
    try {
        return llama_osm_property_lookup_parse($result['response']??[],count($points));
    } catch (RuntimeException $e) {
        throw new LlamaOsmPropertyUnavailable('Property lookup unavailable: '.(($result['detail']??'')==='OK'?$e->getMessage():($result['detail']??$e->getMessage())));
    }
}

/** Work on saved reference data only. Store checked locations in the same
 * address_tags JSON used by both publication and reconciliation. An empty
 * result means no mapped property found, NOT confirmed public access. */
function llama_osm_property_lookup_step(PDO $db,string $region,bool $existingOnly=false,?callable $fetch=null,int $attempt=0): array {
    if (!isset(llama_osm_resource_states()[$region])) throw new InvalidArgumentException('Select a state.');
    $hash=substr(hash('sha256',(string)$db->query('SELECT DATABASE()')->fetchColumn()),0,32);
    $locks=[];
    try {
        foreach (['llama-osm-local-','llama-osm-writes-'] as $prefix) {
            $q=$db->prepare('SELECT GET_LOCK(?,0)');$q->execute([$prefix.$hash]);
            if ((int)$q->fetchColumn()!==1) throw new LlamaOsmBrowserRetry('Another state operation is active.');
            $locks[]=$prefix.$hash;
        }
        $job=$db->prepare('SELECT status,snapshot_date,import_mode FROM osm_resource_import_jobs WHERE region=?');
        $job->execute([$region]);$job=$job->fetch(PDO::FETCH_ASSOC);
        if (!$existingOnly && (!$job || $job['status']!=='complete')) throw new RuntimeException('Finish the state download first.');
        if (!$existingOnly && $job['import_mode']==='full') return ['done'=>true,'checked'=>0,'matched'=>0];
        $attempt=max(0,min(8,$attempt));
        $limit=$attempt>0?1:LLAMA_OSM_PROPERTY_LOOKUP_BATCH;
        $sql=<<<'SQL'
SELECT s.latitude,s.longitude,s.snapshot_date
FROM osm_nearest_services s
WHERE s.region=?
AND s.service_type IN ('potable_water','water_fill','bottle_refill','toilet','shower','laundry','dump_station','trash','public_trash')
AND JSON_EXTRACT(COALESCE(s.address_tags,'{}'),'$."llama:context:id"') IS NULL
AND JSON_EXTRACT(COALESCE(s.address_tags,'{}'),'$."llama:context:checked"') IS NULL
SQL;
        $params=[$region];
        if ($existingOnly) {
            $sql.=" AND EXISTS (SELECT 1 FROM osm_resource_publications p JOIN resources r ON r.id=p.resource_id
                WHERE p.region=s.region AND p.osm_type=s.osm_type AND p.osm_id=s.osm_id AND p.disposition='published'
                AND r.is_active=1 AND r.parent_place_id IS NULL)";
        } else {
            $sql.=" AND s.osm_type='node' AND s.snapshot_date=? AND (s.service_type NOT IN ('potable_water','trash') OR EXISTS
                (SELECT 1 FROM osm_resource_publications p WHERE p.osm_type=s.osm_type AND p.osm_id=s.osm_id AND p.disposition='published'))";
            $params[]=$job['snapshot_date'];
        }
        $q=$db->prepare($sql.' GROUP BY s.latitude,s.longitude,s.snapshot_date ORDER BY s.latitude,s.longitude,s.snapshot_date LIMIT '.$limit);
        $q->execute($params);$points=$q->fetchAll(PDO::FETCH_ASSOC);
        if (!$points) return ['done'=>true,'checked'=>0,'matched'=>0];
        try {
            $results=$fetch!==null?$fetch($points):llama_osm_property_lookup_fetch($points,$attempt);
        } catch (LlamaOsmPropertyUnavailable $e) {
            // Do not mark any location checked. A later run retries the same
            // unresolved rows, while local reconciliation can proceed now.
            if ($existingOnly && $attempt>=1) return ['done'=>true,'deferred'=>true,'checked'=>0,'matched'=>0,'message'=>$e->getMessage()];
            $retry=new LlamaOsmBrowserRetry($e->getMessage());
            $retry->retryAfter=30;
            throw $retry;
        }
        if (count($results)!==count($points)) throw new RuntimeException('Property lookup returned incomplete results.');
        $db->beginTransaction();
        $read=$db->prepare('SELECT osm_type,osm_id,service_type,address_tags FROM osm_nearest_services WHERE region=? AND latitude=? AND longitude=? AND snapshot_date=? FOR UPDATE');
        $write=$db->prepare('UPDATE osm_nearest_services SET address_tags=? WHERE region=? AND osm_type=? AND osm_id=? AND service_type=? AND snapshot_date=?');
        $matched=0;
        foreach ($points as $i=>$point) {
            $context=$results[$i];
            if (!is_array($context)) throw new RuntimeException('Invalid property result.');
            if ($context) $matched++;
            $read->execute([$region,$point['latitude'],$point['longitude'],$point['snapshot_date']]);
            foreach ($read->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $tags=json_decode((string)($row['address_tags']??''),true)?:[];
                if (!empty($tags['llama:context:id']) || !empty($tags['llama:context:checked'])) continue;
                $tags=array_replace($tags,$context,['llama:context:checked'=>gmdate('Y-m-d')]);
                $write->execute([json_encode($tags,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE),$region,$row['osm_type'],$row['osm_id'],$row['service_type'],$point['snapshot_date']]);
            }
        }
        $db->commit();
        return ['done'=>false,'checked'=>count($points),'matched'=>$matched];
    } finally {
        if ($db->inTransaction()) $db->rollBack();
        foreach (array_reverse($locks) as $name) $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
    }
}
