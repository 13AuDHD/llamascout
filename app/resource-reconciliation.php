<?php
declare(strict_types=1);
require_once __DIR__.'/osm-resource-access.php';
require_once __DIR__.'/osm-resource-publication.php';

require_once __DIR__.'/research-scout-resources.php';
require_once __DIR__.'/research-scout-pilot.php';

/** Reuse the retained OSM publication and enrichment facts; no external calls. */
function llama_resource_reconcile_ready(PDO $db): bool
{
    try {
        $db->query('SELECT source_snapshot FROM osm_resource_publications LIMIT 0');
        $db->query('SELECT tags FROM osm_resource_enrichment_facts LIMIT 0');
        $db->query('SELECT parent_place_id FROM resources LIMIT 0');
        return true;
    } catch (PDOException $e) { return false; }
}

/** Reconstruct the exact earlier generated titles; never strip arbitrary
 * manually assigned names or real business names. */
function llama_resource_reconcile_legacy_names(array $r,array $baseline,array $tags): array
{
    $original=trim((string)($baseline['name']??''));
    $street=trim((string)($tags['addr:street']??''));
    $number=trim((string)($tags['addr:housenumber']??''));
    $city=trim((string)($tags['addr:city']??$tags['addr:town']??$tags['addr:village']??''));
    $out=[];
    if ($street!=='' && $number!=='' && $city!=='') $out[]=$original.' - '.$number.' '.$street.', '.$city;
    $street=$street!==''?trim($number.' '.$street):trim((string)($r['street_address']??''));
    $city=$city!==''?$city:trim((string)($r['city']??''));
    $state=trim((string)($r['state_region']??''));
    if ($street!=='' || $city!=='') $out[]=$original.' - '.implode(', ',array_filter([$street,$city,$state],static fn($v)=>$v!==''));
    return $out;
}

function llama_resource_reconcile_road(array $r,array $tags): ?string
{
    $road=trim((string)($tags['addr:street']??''));
    if ($road==='') {
        $road=trim(explode(',',(string)($r['street_address']??''),2)[0]);
        // A numbered road such as 25 Road is not a house number.
        if (preg_match('/^\d+[A-Za-z]?(?:-\d+)?(?:\s+\d+\/\d+)?\s+(.+)$/uD',$road,$m)
            && !preg_match('/^(?:road|rd\.?|street|st\.?|avenue|ave\.?|lane|ln\.?|drive|dr\.?|highway|hwy\.?|way|court|ct\.?|trail|tr\.?)$/iD',$m[1]))
            $road=trim($m[1]);
    }
    if ($road==='' || mb_strlen($road)>130 || !preg_match('/\p{L}/u',$road)
        || preg_match('/^(?:p\.?\s*o\.?\s+box|post office box)\b/i',$road)) return null;
    return $road;
}

function llama_resource_reconcile_generic_label(array $baseline,string $identity): bool
{
    foreach (['potable_water','water_fill','toilet','dump_station','shower','laundry','trash','recycling'] as $service)
        if (llama_research_resource_generic_name((string)($baseline['name']??''),$service,$identity)) return true;
    return in_array(mb_strtolower(trim((string)($baseline['name']??''))),['propane','propane fill','propane refill','propane station'],true);
}

/** Change import-generated titles, including the previous address format.
 * A real source name wins; city-only records stay for review. */
function llama_resource_reconcile_name(array $r,array $baseline,array $tags): ?string
{
    $original=trim((string)($baseline['name']??''));
    $current=trim((string)($r['name']??''));
    $identity=(string)($r['source_external_id']??'');
    if ($original==='' || !preg_match('~^(node|way|relation)/([1-9][0-9]{0,19})$~D',$identity,$m)) return null;
    $stripped=preg_replace('/ \([^()]+ '.preg_quote($m[1],'/').' '.preg_quote($m[2],'/').'\)$/i','',$current);
    $generic=llama_resource_reconcile_generic_label($baseline,$identity);
    $legacy=$generic && in_array($current,llama_resource_reconcile_legacy_names($r,$baseline,$tags),true);
    if ($stripped!==$original && !$legacy) return null;
    $name=trim((string)($tags['name']??''));
    if ($name!=='' && $name!==$current && mb_strlen($name)<=160
        && (!$generic || !llama_resource_reconcile_generic_label(['name'=>$name],$identity))) return $name;
    if (!$generic) return null;
    $road=llama_resource_reconcile_road($r,$tags);
    if ($road===null) return null;
    $title=$original.' - '.$road;
    return $title!==$current && mb_strlen($title)<=160?$title:null;
}

/** Generate stable readable suffix candidates, not source IDs. Existing
 * names are never changed merely to make room for another Resource. */
function llama_resource_reconcile_road_candidates(string $name,array $baseline,array $r,array $tags): array
{
    $label=trim((string)($baseline['name']??''));
    $road=llama_resource_reconcile_road($r,$tags);
    if ($road===null || $name!==$label.' - '.$road || !llama_resource_reconcile_generic_label($baseline,(string)$r['source_external_id'])) return [$name];
    $out=[$name];
    foreach (range('A','Z') as $letter) {
        $candidate=$label.' '.$letter.' - '.$road;
        if (mb_strlen($candidate)<=160) $out[]=$candidate;
    }
    return $out;
}

/** Only explicit positive tags on the same OSM object establish additional
 * Services. No inference from a brand, nearby object, or absence of a tag. */
function llama_resource_reconcile_services(array $tags,array $existing): array
{
    $map=['drinking_water'=>'potable_water','toilets'=>'toilet','shower'=>'shower',
        'sanitary_dump_station'=>'dump_station','fuel:propane'=>'propane','propane'=>'propane'];
    $out=[];
    foreach ($map as $tag=>$service) {
        if (strtolower(trim((string)($tags[$tag]??'')))==='yes' && !isset($existing[$service])
            && isset(llama_resource_service_types()[$service])) $out[$service]=$tag;
    }
    return $out;
}

function llama_resource_reconcile_source_valid(array $r,array $baseline,array $tags): bool
{
    if (empty($r['is_active']) || !empty($r['parent_place_id']) || !empty($r['verified_at'])
        || ($r['source_provider']??'')!=='OpenStreetMap'
        || !isset($baseline['osm_type'],$baseline['osm_id'],$baseline['latitude'],$baseline['longitude'])
        || $r['source_external_id']!==$baseline['osm_type'].'/'.$baseline['osm_id']
        || !llama_resource_coordinates_valid($r['latitude'],$r['longitude'])
        || abs((float)$r['latitude']-(float)$baseline['latitude'])>0.000001
        || abs((float)$r['longitude']-(float)$baseline['longitude'])>0.000001) return false;
    foreach (['disused','abandoned','construction','demolished'] as $key) if (($tags[$key]??'')==='yes') return false;
    return !llama_osm_access_restricted($tags)
        && ($tags['opening_hours']??'')!=='closed';
}

/** Give the operator the actual reason instead of a blanket review label. */
function llama_resource_reconcile_source_reason(?array $r,array $baseline,array $tags,string $sourceReason=''): string
{
    if (!$r || empty($r['is_active'])) return 'Resource is inactive or missing';
    if (!empty($r['parent_place_id'])) return 'Already linked to a Place';
    if (!empty($r['verified_at'])) return 'Verified Resource; automatic changes protected';
    if (($r['source_provider']??'')!=='OpenStreetMap' || !isset($baseline['osm_type'],$baseline['osm_id'])
        || ($r['source_external_id']??'')!==$baseline['osm_type'].'/'.$baseline['osm_id']) return 'Original OSM identity does not match';
    if (!isset($baseline['latitude'],$baseline['longitude']) || !llama_resource_coordinates_valid($r['latitude'],$r['longitude']))
        return 'Missing or invalid original coordinates';
    if (abs((float)$r['latitude']-(float)$baseline['latitude'])>0.000001
        || abs((float)$r['longitude']-(float)$baseline['longitude'])>0.000001) return 'Coordinates changed since import';
    if (in_array($sourceReason,['Resource identity or status changed','Resource coordinates edited since import','OSM node moved; confirm location','Source indicates changed access or closure'],true)) return $sourceReason;
    return llama_resource_reconcile_source_valid($r,$baseline,$tags)?'':'Source indicates restricted access or closure';
}

/** Reuse the exact-location address cache, without another provider request.
 * Existing address fields win; a rejected or stale result never supplies a road. */
function llama_resource_reconcile_cached_address(array $r,?array $lookup): array
{
    if (!$lookup || trim((string)($r['street_address']??''))!=='' || ($lookup['status']??'')==='pending'
        || !isset($lookup['latitude'],$lookup['longitude'],$r['latitude'],$r['longitude'])
        || abs((float)$lookup['latitude']-(float)$r['latitude'])>0.0000001
        || abs((float)$lookup['longitude']-(float)$r['longitude'])>0.0000001) return $r;
    $candidate=json_decode((string)($lookup['candidate']??''),true,32);
    if (!is_array($candidate) || ($candidate['reason']??'')==='Country or state mismatch') return $r;
    $street=trim((string)($candidate['automatic']['street_address']??''));
    if ($street==='' && ($candidate['reason']??'')==='Close building match') $street=trim((string)($candidate['fields']['street_address']??''));
    if ($street!=='' && mb_strlen($street)<=255) $r['street_address']=$street;
    return $r;
}

function llama_resource_reconcile_name_reason(array $r,array $baseline,array $tags): string
{
    $original=trim((string)($baseline['name']??''));
    $current=trim((string)($r['name']??''));
    $identity=(string)($r['source_external_id']??'');
    if ($original==='' || !preg_match('~^(node|way|relation)/([1-9][0-9]{0,19})$~D',$identity,$m)) return 'Original source name or identity missing';
    $stripped=preg_replace('/ \([^()]+ '.preg_quote($m[1],'/').' '.preg_quote($m[2],'/').'\)$/i','',$current);
    $generic=llama_resource_reconcile_generic_label($baseline,$identity);
    if ($stripped!==$original && !($generic && in_array($current,llama_resource_reconcile_legacy_names($r,$baseline,$tags),true)))
        return 'Existing custom or previously cleaned name preserved';
    if (!$generic) return 'Original name is not a recognized generic service label: '.$original;
    if (llama_resource_reconcile_road($r,$tags)===null) return 'No road name in saved address or OSM tags';
    return 'Name already suitable or exceeds name length limit';
}

/** Geometry narrows the candidate list; the existing matching policy still
 * requires a confirmed shared Place Service, strict interior, and no overlap. */
function llama_resource_reconcile_parent(PDO $db,array $r,array $services,array $tags): array
{
    $lat=(float)$r['latitude']; $lon=(float)$r['longitude'];
    $point='POINT('.$lon.' '.$lat.')';
    $stmt=$db->prepare('SELECT f.place_id,ST_AsGeoJSON(f.geometry,7) AS shape
        FROM place_map_features f JOIN places p ON p.id=f.place_id
        WHERE f.feature_type="place_boundary" AND f.geometry_type="polygon" AND f.is_active=1
        AND p.status IN ("active","featured")
        AND MBRIntersects(f.geometry,ST_GeomFromText(?,ST_SRID(f.geometry))) LIMIT 101');
    $stmt->execute([$point]);
    $matches=[];
    $rows=$stmt->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows)>100) return ['reason'=>'Too many overlapping boundaries'];
    foreach ($rows as $boundary) {
        $shape=json_decode((string)$boundary['shape'],true);
        try {
            $ring=llama_place_map_feature_validate_polygon($shape??[])['coordinates'][0];
        } catch (InvalidArgumentException $e) { return ['reason'=>'Invalid candidate boundary']; }
        // Count bounding-box candidates conservatively; no competing owner.
        $id=(int)$boundary['place_id'];
        $inside=llama_research_resource_strict_interior($ring,$lat,$lon);
        $matches[$id]=($matches[$id]??false)||$inside;
    }
    if (!$matches) return [];
    if (count($matches)!==1 || !reset($matches)) return ['reason'=>'Overlapping or edge boundary'];
    $placeId=(int)array_key_first($matches);
    $current=llama_place_report_current_place_answers($db,$placeId);
    $confirmed=llama_research_resource_candidates($current);
    foreach ($confirmed as $candidate) {
        if (empty($services[$candidate['service']]) || $candidate['service']==='other') continue;
        // A genuine source business name must not become a campground facility.
        $name=trim((string)($tags['name']??''));
        if ($name!=='' && !llama_research_resource_generic_name($name,$candidate['service'],$r['source_external_id'])) continue;
        $row=$r+['inside_place'=>1,'other_place'=>0,'service_active'=>1,'service_type'=>$candidate['service']];
        if (llama_research_resource_match_decision($row,$candidate)==='link') {
            return ['place_id'=>$placeId,'candidate'=>$candidate];
        }
    }
    return ['reason'=>'Inside a Place; ownership or matching Service not confirmed'];
}

/** Only retained evidence, never guesses based on a generic amenity or distance. */
function llama_resource_cleanup_relevance(array $r,array $tags): string
{
    if (llama_osm_access_restricted($tags)
        || in_array($r['access_policy']??'unknown',['restricted','customers','members','registered_guests'],true))
        return 'Restricted access';
    foreach (['disused','abandoned','construction','demolished'] as $key)
        if (strtolower((string)($tags[$key]??''))==='yes') return 'Closed or inactive source';
    if (strtolower(trim((string)($tags['opening_hours']??'')))==='closed') return 'Closed or inactive source';
    $waterReason=llama_osm_water_fixture_reason($tags,[(string)($r['marker_service_type']??'')]);
    if ($waterReason!==null) return $waterReason;
    // Same-object context only. A nearby zoo or school is not proof of ownership.
    if (llama_osm_access_venue_hold($tags) || in_array(strtolower((string)($tags['tourism']??'')),['zoo','theme_park'],true)
        || in_array(strtolower((string)($tags['amenity']??'')),['school','college','university','kindergarten'],true))
        return 'Potentially unsuitable venue';
    if (in_array(strtolower((string)($tags['highway']??'')),['path','footway','steps'],true)
        || strtolower((string)($tags['motor_vehicle']??''))==='no')
        return 'Possible pedestrian-only access';
    return '';
}

/** Archive only exact rows explicitly selected from a fresh preview.
 * Revalidate the displayed snapshot and leave all service/history data intact. */
function llama_resource_cleanup_archive(PDO $db,int $actor,array $selected,array $preview): int
{
    if ($actor<1 || !$selected || count($selected)>25 || $db->inTransaction()) throw new InvalidArgumentException('Choose up to 25 reviewed Resources.');
    $allowed=[];
    foreach ($preview['results']??[] as $row) if (!empty($row['archive_token'])) $allowed[(string)$row['id']]=$row['archive_token'];
    $db->beginTransaction();
    try {
        $read=$db->prepare('SELECT * FROM resources WHERE id=? FOR UPDATE');
        $write=$db->prepare('UPDATE resources SET is_active=0,updated_by=? WHERE id=? AND is_active=1');
        $count=0;$seen=[];
        foreach ($selected as $item) {
            if (!is_string($item) || !preg_match('/^([1-9][0-9]*):([a-f0-9]{64})$/D',$item,$m) || isset($seen[$m[1]])
                || !isset($allowed[$m[1]]) || !hash_equals($allowed[$m[1]],$m[2])) throw new InvalidArgumentException('Review the current batch again before archiving.');
            $seen[$m[1]]=true;$read->execute([$m[1]]);$r=$read->fetch(PDO::FETCH_ASSOC);
            if (!$r || !$r['is_active'] || !empty($r['parent_place_id']) || !empty($r['verified_at'])
                || !hash_equals(llama_resource_cleanup_token($r),$m[2])) throw new RuntimeException('A Resource changed after preview. Review again.');
            $write->execute([$actor,$m[1]]);$count+=$write->rowCount();
            admin_users_audit($db,$actor,null,'resource.cleanup_archived','Admin archived a reviewed imported Resource.',
                ['resource_id'=>(int)$m[1],'source_external_id'=>$r['source_external_id']]);
        }
        $db->commit();return $count;
    } catch (Throwable $e) {if ($db->inTransaction()) $db->rollBack();throw $e;}
}

function llama_resource_cleanup_token(array $r): string
{
    return hash('sha256',json_encode($r,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE));
}

/** Archive only clear access restrictions on an untouched imported identity.
 * Retain the source, history and services; never delete a Resource. */
function llama_resource_reconcile_restricted_archive(PDO $db,array $r,array $baseline,array $tags,array $appliedFields=[]): bool {
    if (!llama_osm_access_archive_evidence($tags) || empty($r['is_active']) || !empty($r['parent_place_id'])
        || !empty($r['verified_at']) || !empty($r['created_by'])
        || ($r['source_provider']??'')!=='OpenStreetMap' || !empty($r['notes'])
        || !isset($baseline['osm_type'],$baseline['osm_id'],$baseline['latitude'],$baseline['longitude'],$baseline['name'])
        || $r['source_external_id']!==$baseline['osm_type'].'/'.$baseline['osm_id']
        || abs((float)$r['latitude']-(float)$baseline['latitude'])>0.000001
        || abs((float)$r['longitude']-(float)$baseline['longitude'])>0.000001
        || !llama_osm_fixture_services($baseline['services']??[])) return false;
    // A source-derived "public" value is not verified access through the
    // surrounding property's gate. Preserve manually entered public access.
    if (($r['access_policy']??'')==='public'
        && (!llama_osm_access_venue_hold($tags) || (!llama_osm_access_public($baseline['source_tags']??[]) && !in_array('access_policy',$appliedFields,true)))) return false;
    $name=trim((string)$r['name']);
    $original=trim((string)$baseline['name']);
    $suffix=' ('.($r['state_region']??'').' '.$baseline['osm_type'].' '.$baseline['osm_id'].')';
    $generated=[$original,mb_substr($original,0,160-mb_strlen($suffix)).$suffix];
    if (llama_resource_reconcile_generic_label($baseline,$r['source_external_id'])) {
        $generated=array_merge($generated,llama_resource_reconcile_legacy_names($r,$baseline,$tags));
        $road=llama_resource_reconcile_road($r,$tags);
        if ($road!==null) $generated=array_merge($generated,llama_resource_reconcile_road_candidates($original.' - '.$road,$baseline,$r,$tags));
    }
    if (!empty($tags['name'])) $generated[]=(string)$tags['name'];
    if (!in_array($name,$generated,true)) return false;
    try {
        $q=$db->prepare('SELECT 1 FROM resources r WHERE r.id=? AND (
            EXISTS(SELECT 1 FROM resource_images i WHERE i.resource_id=r.id)
            OR EXISTS(SELECT 1 FROM resource_weekly_hours h WHERE h.resource_id=r.id)
            OR EXISTS(SELECT 1 FROM resource_submissions s WHERE s.resource_id=r.id OR s.target_resource_id=r.id)
            OR EXISTS(SELECT 1 FROM resource_scout_reports sr WHERE sr.resource_id=r.id)
            OR EXISTS(SELECT 1 FROM resource_services rs WHERE rs.resource_id=r.id AND
               (rs.notes IS NOT NULL OR rs.access_notes IS NOT NULL OR rs.fee_description IS NOT NULL)))');
        $q->execute([$r['id']]);
        if ($q->fetchColumn()) return false;
        $q=$db->prepare('SELECT service_type FROM resource_services WHERE resource_id=? AND is_active=1');
        $q->execute([$r['id']]);
        return llama_osm_fixture_services($q->fetchAll(PDO::FETCH_COLUMN));
    } catch (PDOException $e) {
        if (in_array($e->getCode(),['42S02','42S22'],true)) return false;
        throw $e;
    }
}

function llama_resource_reconcile_batch(PDO $db,int $actor,string $region,int $after,bool $apply,string $serviceFilter='',int $limit=25,?callable $checkpoint=null,?int $through=null,?float $budget=null): array
{
    if ($actor<1 || $after<0 || !llama_resource_reconcile_ready($db)) throw new InvalidArgumentException('Resource reconciliation unavailable.');
    $sql='SELECT r.*,p.region,p.osm_type,p.osm_id,p.source_snapshot,f.tags,f.applied_fields AS facts_applied,f.snapshot_date AS facts_date,f.review_reason AS source_review_reason FROM osm_resource_publications p
        JOIN resources r ON r.id=p.resource_id
        LEFT JOIN osm_resource_enrichment_facts f ON f.osm_type=p.osm_type AND f.osm_id=p.osm_id
        WHERE p.disposition="published" AND r.is_active=1 AND r.parent_place_id IS NULL AND r.id>?';
    $params=[$after];
    if ($region!=='') { $sql.=' AND p.region=?'; $params[]=$region; }
    if ($serviceFilter!=='') {
        if (!isset(llama_resource_service_types()[$serviceFilter])) throw new InvalidArgumentException('Invalid Service filter.');
        $sql.=' AND EXISTS (SELECT 1 FROM resource_services rs WHERE rs.resource_id=r.id AND rs.is_active=1 AND rs.service_type=?)';
        $params[]=$serviceFilter;
    }
    $limit=max(1,min(25,$limit));
    if ($through!==null) { $sql.=' AND r.id<=?'; $params[]=$through; }
    $stmt=$db->prepare($sql.' ORDER BY r.id LIMIT '.$limit);
    $stmt->execute($params);
    $rows=$stmt->fetchAll(PDO::FETCH_ASSOC);
    $addressLookup=null;
    try {
        $db->query('SELECT resource_id,latitude,longitude,status,candidate FROM resource_address_enrichment LIMIT 0');
        $addressLookup=$db->prepare('SELECT latitude,longitude,status,candidate FROM resource_address_enrichment WHERE resource_id=? LIMIT 1');
    } catch (PDOException $e) {
        if ($e->getCode()!=='42S02') throw $e;
    }
    $currentSource=$db->prepare('SELECT address_tags,snapshot_date,latitude,longitude FROM osm_nearest_services
        WHERE region=? AND osm_type=? AND osm_id=? ORDER BY snapshot_date DESC,service_type LIMIT 1');
    $results=[];$reservedSlugs=[];$started=microtime(true);
    foreach ($rows as $snapshot) {
        if ($results && $budget!==null && microtime(true)-$started>=$budget) break;
        $id=(int)$snapshot['id'];
        $after=$id;
        $db->beginTransaction();
        try {
            $baseline=json_decode((string)$snapshot['source_snapshot'],true,32,JSON_THROW_ON_ERROR);
            $tags=$snapshot['tags']!==null?json_decode((string)$snapshot['tags'],true,32,JSON_THROW_ON_ERROR):($baseline['source_tags']??[]);
            if (!is_array($tags)) $tags=[];
            $tags=array_replace($baseline['source_tags']??[],$tags);
            $currentSource->execute([$snapshot['region'],$snapshot['osm_type'],$snapshot['osm_id']]);
            $current=$currentSource->fetch(PDO::FETCH_ASSOC);
            $sourceAt=max((string)($baseline['snapshot_date']??''),(string)($snapshot['facts_date']??''));
            $moved=false;
            if ($current && (string)$current['snapshot_date']>=$sourceAt) {
                $currentTags=json_decode((string)$current['address_tags'],true);
                $moved=abs((float)$current['latitude']-(float)$snapshot['latitude'])>0.000001 || abs((float)$current['longitude']-(float)$snapshot['longitude'])>0.000001;
                if (is_array($currentTags)) {
                    // A completed newer property lookup supersedes old context.
                    if (!empty($currentTags['llama:context:checked'])) foreach (array_keys($tags) as $key)
                        if (str_starts_with($key,'llama:context:')) unset($tags[$key]);
                    $tags=array_replace($tags,$currentTags);
                }
            }
            if (empty($tags['name']) && !empty($baseline['name'])) $tags['name']=$baseline['name'];
            // Lock the Resource, then recheck the exact source identity and state.
            $lock=$db->prepare('SELECT * FROM resources WHERE id=? FOR UPDATE');
            $lock->execute([$id]); $r=$lock->fetch(PDO::FETCH_ASSOC);
            $result=['id'=>$id,'name'=>$r['name']??$snapshot['name'],'changes'=>[],'reason'=>'','category'=>'Needs review','archive_token'=>null,
                'latitude'=>$r['latitude']??$snapshot['latitude'],'longitude'=>$r['longitude']??$snapshot['longitude'],'source_external_id'=>$r['source_external_id']??$snapshot['source_external_id']];
            $relevance=$r?llama_resource_cleanup_relevance($r,$tags):'';
            $sourceReason=llama_resource_reconcile_source_reason($r?:null,$baseline,$tags,(string)($snapshot['source_review_reason']??''));
            $nameRow=$r;
            if ($r && $addressLookup && trim((string)($r['street_address']??''))==='') {
                $addressLookup->execute([$id]);
                $nameRow=llama_resource_reconcile_cached_address($r,$addressLookup->fetch(PDO::FETCH_ASSOC)?:null);
            }
            $result['road']=$nameRow?llama_resource_reconcile_road($nameRow,$tags):null;
            if ($r && !empty($r['is_active']) && empty($r['parent_place_id']) && empty($r['verified_at'])
                && ($r['source_provider']??'')==='OpenStreetMap') $result['archive_token']=llama_resource_cleanup_token($r);
            $campParent=null;
            if ($r && !$moved && ($tags['llama:context:kind']??'')==='campground' && empty($r['created_by'])
                && in_array($r['access_policy']??'unknown',['unknown','registered_guests'],true)
                && llama_resource_reconcile_source_valid($r,$baseline,array_diff_key($tags,array_flip(['access','toilets:access','drinking_water:access'])))) {
                $q=$db->prepare('SELECT service_type FROM resource_services WHERE resource_id=? AND is_active=1');
                $q->execute([$id]);$activeTypes=$q->fetchAll(PDO::FETCH_COLUMN);
                $campParent=llama_osm_publication_campground_parent($db,['address_tags'=>$tags,'services'=>$activeTypes,'latitude'=>$r['latitude'],'longitude'=>$r['longitude']]);
            }
            if ($campParent) {
                $result['changes'][]='Link confirmed campground facility to Place '.$campParent;
                $result['category']='Supported cleanup';
                $result['reason']='Mapped campground and existing Place boundary agree';
                if ($apply) $db->prepare('UPDATE resources SET parent_place_id=?,access_policy=?,updated_by=? WHERE id=? AND parent_place_id IS NULL')
                    ->execute([$campParent,llama_osm_access_public($tags)?'public':'registered_guests',$actor,$id]);
            } elseif ($r && !$moved && llama_resource_reconcile_restricted_archive($db,$r,$baseline,$tags,json_decode((string)($snapshot['facts_applied']??'[]'),true)?:[])) {
                $result['category']='Supported cleanup';
                $result['changes'][]='Archive explicitly restricted Resource';
                $result['reason']='Restricted access or unconfirmed access within a mapped/named venue';
                if ($apply) {
                    $db->prepare('UPDATE resources SET is_active=0,updated_by=? WHERE id=? AND is_active=1')->execute([$actor,$id]);
                    $db->prepare("UPDATE osm_resource_publications SET reason='Archived during reconciliation: explicit restricted access' WHERE resource_id=? AND disposition='published'")->execute([$id]);
                }
            } elseif ($relevance!=='') {
                $result['category']='Archive review';
                $result['reason']=$relevance;
            } elseif ($moved) {
                $result['reason']='Current source coordinates changed; verify location';
            } elseif ($sourceReason!=='') {
                $result['reason']=$sourceReason;
            } else {
                $serviceStmt=$db->prepare('SELECT service_type,is_active,sort_order FROM resource_services WHERE resource_id=? FOR UPDATE');
                $serviceStmt->execute([$id]); $existing=[]; $active=[]; $order=0;
                foreach ($serviceStmt->fetchAll(PDO::FETCH_ASSOC) as $s) {
                    $existing[$s['service_type']]=true;
                    if ($s['is_active']) $active[$s['service_type']]=true;
                    $order=max($order,(int)$s['sort_order']+1);
                }
                $parent=llama_resource_reconcile_parent($db,$r,$active,$tags);
                if (isset($parent['place_id'])) {
                    $pid=$parent['place_id'];
                    $place=$db->prepare('SELECT name FROM places WHERE id=? AND status IN ("active","featured") FOR UPDATE');
                    $place->execute([$pid]); $placeName=$place->fetchColumn();
                    $again=llama_resource_reconcile_parent($db,$r,$active,$tags);
                    if (!$placeName || $again!==$parent) $result['reason']='Place match changed';
                    elseif (!$apply || llama_research_resource_link_mapped($db,$pid,$actor,$r,(string)$placeName,$parent['candidate'])) {
                        $result['changes'][]='Link to '.$placeName;
                    } else $result['reason']='Link could not be safely saved';
                } else {
                    $result['reason']=$parent['reason']??'';
                    if ($result['reason']==='') $result['reason']='No verified Place match';
                    $name=llama_resource_reconcile_name($nameRow,$baseline,$tags);
                    if ($name===null && !isset($parent['reason'])) $result['reason']=llama_resource_reconcile_name_reason($nameRow,$baseline,$tags);
                    if ($name!==null) {
                        $dup=$db->prepare('SELECT id FROM resources WHERE id<>? AND (slug=? OR (parent_place_id IS NULL AND name=?)) LIMIT 1');
                        $available=null;
                        foreach (llama_resource_reconcile_road_candidates($name,$baseline,$nameRow,$tags) as $candidateName) {
                            $slug=llama_resource_slug($candidateName);
                            if ($slug==='' || isset($reservedSlugs[$slug])) continue;
                            $dup->execute([$id,$slug,$candidateName]);
                            if (!$dup->fetchColumn()) {$available=[$candidateName,$slug];break;}
                        }
                        if ($available===null) $result['reason']='Name collision; review physical identity';
                        else {
                            [$name,$slug]=$available;
                            if ($apply) $db->prepare('UPDATE resources SET name=?,slug=?,updated_by=? WHERE id=?')->execute([$name,$slug,$actor,$id]);
                            $reservedSlugs[$slug]=true;
                            $result['changes'][]='Rename to '.$name;
                            if (!isset($parent['reason'])) $result['reason']='';
                        }
                    }
                }
                foreach (llama_resource_reconcile_services($tags,$existing) as $service=>$tag) {
                    if ($apply) $db->prepare('INSERT INTO resource_services
                        (resource_id,service_type,status,fee_status,sort_order,is_active)
                        VALUES (?,?,"unknown","unknown",?,1)')->execute([$id,$service,$order++]);
                    $result['changes'][]='Add '.llama_resource_service_types()[$service].' ('.$tag.'=yes)';
                }
                if ($result['changes']) $result['category']=isset($parent['place_id'])?'Place match':'Supported cleanup';
                elseif (isset($parent['reason'])) $result['category']='Place review';
                else $result['category']='Needs location research';
                if (!$result['changes'] && $result['reason']==='') $result['reason']='No supported changes in cached data';
                if ($apply && $result['changes']) admin_users_audit($db,$actor,null,'research_scout.resource_reconciled',
                    'Reconciled existing Resource using local source evidence.',
                    ['resource_id'=>$id,'source_external_id'=>$r['source_external_id'],'region'=>$snapshot['region'],
                        'changes'=>$result['changes']]);
            }
            if ($checkpoint!==null) $checkpoint($result);
            $db->commit();
            $results[]=$result;
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }
    return ['after'=>$after,'done'=>count($results)===count($rows) && count($rows)<$limit,'results'=>$results];
}
