<?php
declare(strict_types=1);

require_once __DIR__ . '/osm-resource-import.php';
require_once __DIR__ . '/resources.php';
require_once __DIR__ . '/location-engine.php';
require_once __DIR__ . '/osm-resource-facts.php';
require_once __DIR__ . '/osm-resource-access.php';

const LLAMA_OSM_PUBLICATION_BATCH = 25;

function llama_osm_publication_categories(): array
{
    return [
        // Ordered by the primary service priority for multi-service Resources.
        'dump_station'=>'dump_station','toilet'=>'restroom_facility','laundry'=>'laundry',
        'shower'=>'shower_facility','propane'=>'propane_fill','water_fill'=>'water_station',
        'bottle_refill'=>'water_station','potable_water'=>'water_station','public_trash'=>'waste_disposal',
    ];
}

function llama_osm_publication_ready(PDO $db): bool
{
    try {
        $db->query('SELECT osm_type,osm_id,resource_id,source_snapshot,disposition FROM osm_resource_publications LIMIT 0');
        $db->query('SELECT address_tags FROM osm_nearest_services LIMIT 0');
        return true;
    } catch (PDOException $e) {
        if (in_array($e->getCode(),['42S02','42S22'],true)) return false;
        throw $e;
    }
}

function llama_osm_publication_counts(PDO $db): array
{
    $result=['published'=>0,'review'=>0];
    foreach ($db->query('SELECT disposition,COUNT(*) AS total FROM osm_resource_publications GROUP BY disposition')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $result[$row['disposition']]=(int)$row['total'];
    }
    return $result;
}

/** One source feature, not one pin per service. Retry only the retired proximity holds. */
function llama_osm_publication_candidates(PDO $db,string $region,string $category='',?string $reviewIdentity=null,?array $snapshot=null): array
{
    $recover=$region==='held';
    if ($reviewIdentity!==null && (!$recover || !preg_match('~^(node|way|relation)/([1-9][0-9]{0,19})$~D',$reviewIdentity,$identityParts))) throw new InvalidArgumentException('Invalid held source identity.');
    if (!$recover && !isset(llama_osm_resource_states()[$region])) throw new InvalidArgumentException('Select a valid state.');
    $categories=llama_osm_publication_categories();
    if ($category!=='' && !isset($categories[$category])) throw new InvalidArgumentException('Select a priority service.');
    $keys=array_keys($categories);
    $in=implode(',',array_fill(0,count($keys),'?'));
    // Derive candidate ordering and primary-service naming from the same
    // fixed category registry; no independent priority lists to drift.
    $nameChoices=[];
    $priorityChoices=[];
    foreach ($keys as $index=>$key) {
        $nameChoices[]="MAX(CASE WHEN s.service_type='$key' THEN s.name END)";
        $priorityChoices[]="WHEN SUM(s.service_type='$key')>0 THEN ".($index+1);
    }
    $sql="SELECT s.osm_type,s.osm_id,MIN(s.region) AS region,
        COALESCE(".implode(',',$nameChoices).",MIN(s.name)) AS name,
        MIN(s.latitude) AS latitude,MIN(s.longitude) AS longitude,
        MAX(s.snapshot_date) AS snapshot_date,MAX(s.address_tags) AS address_tags,GROUP_CONCAT(DISTINCT s.service_type ORDER BY s.service_type) AS services
        FROM osm_nearest_services s";
    if ($recover) {
        $sql.=" JOIN osm_resource_publications p ON p.osm_type=s.osm_type AND p.osm_id=s.osm_id AND p.region=s.region
            WHERE p.disposition='review' AND p.resource_id IS NULL";
        $params=[];
        if ($reviewIdentity!==null) {
            $sql.=" AND p.osm_type=? AND p.osm_id=?";
            $params=[$identityParts[1],$identityParts[2]];
        } else {
            $sql.=" AND p.reason IN ('Nearby Resource or Facility; review possible duplicate.','Nearby Place; review whether this belongs to a Facility.')";
        }
        $sql.=" AND s.service_type IN ($in)";
        $params=array_merge($params,$keys);
    } else {
        $sql.=" WHERE s.region=? AND s.service_type IN ($in)
            AND NOT EXISTS (SELECT 1 FROM osm_resource_publications p WHERE p.osm_type=s.osm_type AND p.osm_id=s.osm_id"
            .($snapshot!==null?" AND NOT (p.region=s.region AND p.disposition='review' AND p.resource_id IS NULL AND p.reason IN ('Nearby Resource or Facility; review possible duplicate.','Nearby Place; review whether this belongs to a Facility.','Close matching service; review possible duplicate or archived Resource.'))":"").")";
        $params=[$region,...$keys];
    }
    // Drinking-water tags alone do not establish a usable fill station.
    // Keep those records in the reference layer, without making a publication
    // decision, so a later source refresh can supply better evidence.
    if ($snapshot!==null) {
        if ($recover || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',(string)($snapshot['date']??''))) throw new InvalidArgumentException('Invalid publication snapshot.');
        $sql.=" AND s.snapshot_date=?".(!empty($snapshot['points_only'])?" AND s.osm_type='node'":"");
        $params[]=$snapshot['date'];
    }
    $sql.=" GROUP BY s.osm_type,s.osm_id HAVING SUM(s.service_type<>'potable_water')>0";
    if ($category!=='') { $sql.=' AND SUM(s.service_type=?)>0'; $params[]=$category; }
    $sql.=" ORDER BY CASE ".implode(' ',$priorityChoices)." ELSE ".(count($keys)+1)." END,s.osm_type,s.osm_id LIMIT ".LLAMA_OSM_PUBLICATION_BATCH;
    $stmt=$db->prepare($sql);
    $stmt->execute($params);
    $rows=$stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) {
        $row['services']=array_values(array_intersect($keys,explode(',',$row['services'])));
        $row['address_tags']=json_decode((string)($row['address_tags'] ?? ''),true) ?: [];
    }
    unset($row);
    return $rows;
}

/** Explicit evidence only. Unwanted indoor fixtures stay out of automatic publication,
 * but an administrator can inspect and decide the retained source. */
const LLAMA_OSM_PROPERTY_REVIEW_REASON = 'Mapped institutional property; review standalone usefulness.';

function llama_osm_publication_context_review(array $candidate): ?string {
    $tags=$candidate['address_tags'] ?? [];
    $services=$candidate['services'] ?? [];
    $get=static fn($key)=>strtolower(trim((string)($tags[$key]??'')));
    $waterReason=llama_osm_water_fixture_reason($tags,$services);
    if ($waterReason!==null) return $waterReason;
    $accessReason=llama_osm_access_fixture_reason($tags,$services);
    if ($accessReason!==null) return $accessReason;
    $fixture=array_intersect($services,['potable_water','water_fill','bottle_refill','toilet','shower']);
    if (!$fixture || array_diff($services,['potable_water','water_fill','bottle_refill','toilet','shower'])) return null;
    if ($get('fountain')==='bubbler' && !in_array('bottle_refill',$services,true)
        && !in_array('toilet',$services,true) && !in_array('shower',$services,true)) return 'Bubbler; not a supported fill or refill station.';
    if (!llama_osm_access_public($tags) && (in_array($get('indoor'),['yes','room','area','corridor'],true)
        || $get('location')==='indoor' || in_array($get('building'),['university','school','college','mall'],true))) {
        return 'Indoor or institutional fixture; review standalone usefulness.';
    }
    return null;
}

/** Conservative review flag; never auto-merge or change an existing Resource. */
function llama_osm_publication_conflict(PDO $db,array $candidate): ?string
{
    $context=llama_osm_publication_context_review($candidate);
    if ($context!==null && !llama_osm_publication_pending_campground($db,$candidate)) return $context;
    $lat=(float)$candidate['latitude'];
    $lon=(float)$candidate['longitude'];
    $external=$candidate['osm_type'].'/'.$candidate['osm_id'];
    $existing=$db->prepare("SELECT id FROM resources WHERE source_provider='OpenStreetMap' AND source_external_id=? LIMIT 1");
    $existing->execute([$external]);
    if ($existing->fetchColumn()) return 'An existing Resource already has this OSM identity.';
    // Only essentially coincident representations with an overlapping service
    // need duplicate review. Nearby distinct facilities are valid.
    $dy=0.000001;
    $dx=$dy;
    $west=$lon-$dx;
    $east=$lon+$dx;
    $where='latitude BETWEEN ? AND ?';
    $params=[max(-90,$lat-$dy),min(90,$lat+$dy)];
    if ($west<-180) { $where.=' AND (longitude>=? OR longitude<=?)'; array_push($params,$west+360,$east); }
    elseif ($east>180) { $where.=' AND (longitude>=? OR longitude<=?)'; array_push($params,$west,$east-360); }
    else { $where.=' AND longitude BETWEEN ? AND ?'; array_push($params,$west,$east); }
    // Include inactive resources and service rows, including archived records.
    // Never treat a nearby Place or a different service as proof of duplication.
    $services=array_values($candidate['services']);
    $nativeServices=array_map(static fn($key)=>$key==='public_trash'?'trash':$key,$services);
    $types=array_map(static fn($key)=>llama_osm_publication_categories()[$key],$services);
    $in=implode(',',array_fill(0,count($services),'?'));
    $near=$db->prepare("SELECT id,source_provider,source_external_id,latitude,longitude,is_active FROM resources r
        WHERE ".$where." AND ((resource_type IN ($in) AND NOT EXISTS
        (SELECT 1 FROM resource_services rs0 WHERE rs0.resource_id=r.id)) OR EXISTS
        (SELECT 1 FROM resource_services rs WHERE rs.resource_id=r.id AND rs.service_type IN ($in)))");
    $near->execute([...$params,...$types,...$nativeServices]);
    while ($row=$near->fetch(PDO::FETCH_ASSOC)) {
        $coincident=abs((float)$row['latitude']-$lat)<0.000001
            && abs((float)$row['longitude']-$lon)<0.000001;
        // Distinct mapped locations are not duplicates merely because they
        // are within a few metres, even across node/area representations.
        if (!$coincident) continue;
        return 'Coincident matching service; review possible duplicate or archived Resource.';
    }
    return null;
}

function llama_osm_publication_baseline(array $row): array
{
    return [
        'osm_type'=>$row['osm_type'],'osm_id'=>(int)$row['osm_id'],'region'=>$row['region'],
        'name'=>$row['name'],'latitude'=>(float)$row['latitude'],'longitude'=>(float)$row['longitude'],
        'snapshot_date'=>$row['snapshot_date'],'services'=>array_values($row['services']),
        'address_tags'=>llama_osm_address_tags($row['address_tags'] ?? []),
        'source_tags'=>llama_osm_source_tags($row['address_tags'] ?? []),
    ];
}

/** A campground fixture may be usable by campground guests, but not by staff
 * or other restricted parties. Keep maintenance/plumbing holds intact. */
function llama_osm_publication_reviewable_tap(array $candidate): bool {
    return in_array('water_fill',$candidate['services']??[],true)
        && llama_osm_water_fixture_reason($candidate['address_tags']??[],$candidate['services']??[])==='Unconfirmed water tap; verify public fill access and drinking water.';
}

/** A real tap can be useful even when drinking safety is unknown or explicitly no.
 * Do not use this exception for bubblers, refill conflicts, or other plumbing. */
function llama_osm_publication_campground_tap(array $candidate): bool {
    $tags=$candidate['address_tags']??[];
    return in_array('water_fill',$candidate['services']??[],true)
        && ($tags['man_made']??'')==='water_tap'
        && in_array(llama_osm_water_fixture_reason($tags,$candidate['services']??[]),[
            'Unconfirmed water tap; verify public fill access and drinking water.',
            'Non-drinking-water tap; no evidence of a traveller fill station.'
        ],true);
}
function llama_osm_publication_pending_campground(PDO $db,array $candidate,bool $reviewed=false): bool {
    $tags=$candidate['address_tags']??[];
    if (($tags['llama:context:kind']??'')!=='campground' || !llama_osm_fixture_services($candidate['services']??[])
        || !llama_resource_access_ready($db) || !llama_resource_parent_place_ready($db)) return false;
    foreach (['access','toilets:access','drinking_water:access'] as $key)
        if (array_diff(llama_osm_access_tokens($tags,$key),['yes','public','permissive','customers','guests','registered_guests'])) return false;
    if (!empty($tags['access:conditional'])) return false;
    if (llama_osm_water_fixture_reason($tags,$candidate['services']??[])===null) return true;
    if ($reviewed && llama_osm_publication_reviewable_tap($candidate)) return true;
    return llama_osm_publication_campground_tap($candidate)
        && llama_osm_publication_campground_boundary_parent($db,$candidate)!==null;
}

/** An unambiguous existing Place inside mapped campground context. */
function llama_osm_publication_campground_parent(PDO $db,array $candidate,bool $reviewed=false): ?int {
    if (!llama_osm_publication_pending_campground($db,$candidate,$reviewed)) return null;
    return llama_osm_publication_campground_boundary_parent($db,$candidate);
}
/** Exact containment, without recursively checking the pending-publication policy. */
function llama_osm_publication_campground_boundary_parent(PDO $db,array $candidate): ?int {
    try {
        $point='POINT('.(float)$candidate['longitude'].' '.(float)$candidate['latitude'].')';
        $q=$db->prepare("SELECT DISTINCT p.id FROM place_map_features f JOIN places p ON p.id=f.place_id
            WHERE f.feature_type='place_boundary' AND f.geometry_type='polygon' AND f.is_active=1
            AND p.status IN ('active','featured')
            AND MBRIntersects(f.geometry,ST_GeomFromText(?,ST_SRID(f.geometry))) AND ST_Intersects(f.geometry,ST_GeomFromText(?,ST_SRID(f.geometry))) LIMIT 2");
        $q->execute([$point,$point]); $ids=$q->fetchAll(PDO::FETCH_COLUMN);
        if (count($ids)!==1) return null;
        $q=$db->prepare("SELECT 1 FROM place_map_features WHERE place_id=? AND feature_type='place_boundary'
            AND geometry_type='polygon' AND is_active=1 AND ST_Contains(geometry,ST_GeomFromText(?,ST_SRID(geometry))) LIMIT 1");
        $q->execute([$ids[0],$point]);
        return $q->fetchColumn()?(int)$ids[0]:null;
    } catch (PDOException $e) {
        if (in_array($e->getCode(),['42S02','42S22'],true)) return null;
        throw $e;
    }
}

/** Real native Resource with existing page, service and Scout update flows. */
function llama_osm_publication_create(PDO $db,array $candidate,int $actor,bool $reviewed=false): int
{
    $services=array_values(array_intersect(array_keys(llama_osm_publication_categories()),$candidate['services']));
    // Keep the water-fill service, never infer drinking water from the campground.
    if (llama_osm_publication_campground_tap($candidate)
        && strtolower(trim((string)($candidate['address_tags']['drinking_water']??'')))!=='yes') {
        $services=array_values(array_diff($services,['potable_water']));
    }
    $primary=$services[0] ?? '';
    $type=llama_osm_publication_categories()[$primary] ?? null;
    if (!$type || $primary==='potable_water' && count($services)===1
        || !llama_resource_coordinates_valid($candidate['latitude'],$candidate['longitude'])) {
        throw new RuntimeException('Invalid or reference-only candidate.');
    }
    $state=llama_osm_resource_states()[$candidate['region']];
    $identity=$candidate['osm_type'].'/'.$candidate['osm_id'];
    // Stable source suffix only for repeated names; preserve the original
    // source name independently in the publication baseline.
    $name=mb_substr(trim($candidate['name']),0,160);
    if ($name==='') throw new RuntimeException('Missing source name.');
    $check=$db->prepare('SELECT id FROM resources WHERE name=? OR slug=? LIMIT 1');
    $slug=llama_resource_slug($name);
    $check->execute([$name,$slug]);
    if ($slug==='' || $check->fetchColumn()) {
        $suffix=' ('.$state.' '.$candidate['osm_type'].' '.$candidate['osm_id'].')';
        $name=mb_substr($name,0,160-mb_strlen($suffix)).$suffix;
        $slug=llama_resource_slug($name);
    }
    $check->execute([$name,$slug]);
    if ($slug==='' || $check->fetchColumn()) throw new RuntimeException('Resource name or URL collision.');
    $location=llama_location_resolve_address($db,['latitude'=>$candidate['latitude'],'longitude'=>$candidate['longitude'],
        'state_region'=>$state,'country_code'=>'US'],[], $candidate['address_tags'] ?? []);
    $address=$location['fields'];
    $insert=$db->prepare("INSERT INTO resources
        (resource_type,marker_service_type,name,slug,latitude,longitude,state_region,street_address,city,county,postal_code,country_code,hours_mode,status,
         source_provider,source_external_id,source_url,source_updated_at,verified_at,created_by,updated_by,is_active)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,'US','unknown','unknown','OpenStreetMap',?,?,?,NULL,?,?,1)");
    $insert->execute([$type,$primary==='public_trash'?'trash':$primary,$name,$slug,$candidate['latitude'],$candidate['longitude'],$state,
        $address['street_address'] ?? null,$address['city'] ?? null,$address['county'] ?? null,$address['postal_code'] ?? null,$identity,
        'https://www.openstreetmap.org/'.$identity,$candidate['snapshot_date'].' 00:00:00',$reviewed?$actor:null,$actor ?: null]);
    $id=(int)$db->lastInsertId();
    if ($id<1) throw new RuntimeException('Resource creation failed.');
    $insertService=$db->prepare("INSERT INTO resource_services (resource_id,service_type,status,fee_status,sort_order,is_active)
        VALUES (?,?,'unknown','unknown',?,1)");
    foreach ($services as $order=>$service) $insertService->execute([$id,$service==='public_trash'?'trash':$service,$order]);
    llama_osm_facts_apply($db,$id,$candidate['address_tags'] ?? []);
    if (($candidate['address_tags']['llama:context:kind']??'')==='campground') {
        $eligible=llama_osm_publication_pending_campground($db,$candidate,$reviewed);
        if (!$eligible && !$reviewed) throw new RuntimeException('Campground facility access is restricted.');
        if ($eligible) {
            $parent=llama_osm_publication_campground_parent($db,$candidate,$reviewed);
            if (!$reviewed && llama_osm_publication_campground_tap($candidate) && !$parent)
                throw new RuntimeException('Campground tap no longer has a unique Place match.');
            // Retain one Resource identity even before a campground Place exists.
            $db->prepare("UPDATE resources SET parent_place_id=?,access_policy=? WHERE id=?")
                ->execute([$parent,$parent && llama_osm_access_public($candidate['address_tags'])?'public':'registered_guests',$id]);
        } elseif (llama_resource_access_ready($db)) {
            // Explicitly reviewed facilities can exist without a parent or
            // a public-access claim, including when the original tag is restricted.
            $db->prepare("UPDATE resources SET access_policy='restricted' WHERE id=?")->execute([$id]);
        }
    }
    return $id;
}

/** Explicit Admin approval, 25 candidates per transaction, no nationwide cap. */
function llama_osm_publication_publish(PDO $db,string $region,string $category,array $identities,int $actor,bool $all=false,?array $snapshot=null,?callable $onCommit=null): array
{
    if ($actor<1 || (!$all && !$identities) || count($identities)>LLAMA_OSM_PUBLICATION_BATCH) throw new InvalidArgumentException('Select up to 25 candidates.');
    foreach ($identities as $identity) {
        if (!is_string($identity) || !preg_match('~^(node|way|relation)/[1-9][0-9]{0,19}$~D',$identity)) {
            throw new InvalidArgumentException('Invalid source feature selection.');
        }
    }
    $selected=array_fill_keys($identities,true);
    $lockName='llama-osm-publication-'.substr(hash('sha256',(string)$db->query('SELECT DATABASE()')->fetchColumn()),0,32);
    $lock=$db->prepare('SELECT GET_LOCK(?,0)');
    $lock->execute([$lockName]);
    if ((int)$lock->fetchColumn()!==1) throw new RuntimeException('Another publication batch is running.');
    try {
        $db->beginTransaction();
        $rows=llama_osm_publication_candidates($db,$region,$category,null,$snapshot);
        $result=['published'=>0,'review'=>0];
        $decision=$db->prepare('INSERT INTO osm_resource_publications
            (osm_type,osm_id,region,source_snapshot,disposition,resource_id,reason) VALUES (?,?,?,?,?,?,?)');
        $retry=$db->prepare("UPDATE osm_resource_publications SET source_snapshot=?,disposition=?,resource_id=?,reason=?
            WHERE osm_type=? AND osm_id=? AND disposition='review' AND resource_id IS NULL");
        $retryExisting=$db->prepare("SELECT 1 FROM osm_resource_publications WHERE osm_type=? AND osm_id=? AND disposition='review' AND resource_id IS NULL");
        foreach ($rows as $row) {
            $identity=$row['osm_type'].'/'.$row['osm_id'];
            if (!$all && !isset($selected[$identity])) continue;
            $reason=llama_osm_publication_conflict($db,$row);
            $id=null;
            if ($reason===null) {
                $id=llama_osm_publication_create($db,$row,$actor);
                $result['published']++;
            } else $result['review']++;
            $baseline=json_encode(llama_osm_publication_baseline($row),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
            if ($region==='held' || ($snapshot!==null && $retryExisting->execute([$row['osm_type'],$row['osm_id']]) && $retryExisting->fetchColumn())) {
                $retry->execute([$baseline,$id?'published':'review',$id,$reason,$row['osm_type'],$row['osm_id']]);
                if ($retry->rowCount()!==1) throw new RuntimeException('Recovery decision changed unexpectedly.');
            } else {
                $decision->execute([$row['osm_type'],$row['osm_id'],$row['region'],$baseline,$id?'published':'review',$id,$reason]);
            }
        }
        if ($onCommit!==null) $onCommit($result);
        $db->commit();
        return $result;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    } finally {
        $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
    }
}


/** Explicit admin decision on one held identity. Automatic eligibility holds
 * are review reasons, not vetoes. Exact identities, stale sources and
 * unsupported categories remain protected. */
function llama_osm_publication_review_decide(PDO $db,string $identity,string $action,int $actor,?string $expectedRegion=null): array
{
    if ($actor<1 || !in_array($action,['publish','archive','campground_tap'],true)
        || !preg_match('~^(node|way|relation)/([1-9][0-9]{0,19})$~D',$identity,$parts))
        throw new InvalidArgumentException('Choose a held Resource and a review action.');
    $lockName='llama-osm-publication-'.substr(hash('sha256',(string)$db->query('SELECT DATABASE()')->fetchColumn()),0,32);
    $lock=$db->prepare('SELECT GET_LOCK(?,0)');
    $lock->execute([$lockName]);
    if ((int)$lock->fetchColumn()!==1) throw new RuntimeException('Another publication batch is running.');
    try {
        $db->beginTransaction();
        $q=$db->prepare("SELECT region,source_snapshot FROM osm_resource_publications WHERE osm_type=? AND osm_id=? AND disposition='review' AND resource_id IS NULL FOR UPDATE");
        $q->execute([$parts[1],$parts[2]]);
        $held=$q->fetch(PDO::FETCH_ASSOC);
        if (!$held || ($expectedRegion!==null && $held['region']!==$expectedRegion)) throw new RuntimeException('This source is no longer held for review in the selected state. Reload the page.');
        $id=null;
        $baseline=$held['source_snapshot'];
        if ($action==='publish' || $action==='campground_tap') {
            $rows=llama_osm_publication_candidates($db,'held','',$identity);
            if ($action==='campground_tap') {
                // Re-evaluate the current source, not its stale review label.
                if (count($rows)!==1 || !llama_osm_publication_campground_tap($rows[0])
                    || !llama_osm_publication_pending_campground($db,$rows[0])
                    || llama_osm_publication_conflict($db,$rows[0])!==null) {
                    $db->rollBack();
                    return ['resource_id'=>null,'disposition'=>'review'];
                }
            }
            if (count($rows)!==1) throw new RuntimeException('This source is no longer present or eligible in the current imported state. It cannot be published.');
            $row=$rows[0];
            // Do not turn an uncertain or non-drinking mapped water fixture
            // into a potable-water service when the reviewer adds the pin.
            if (llama_osm_water_fixture_reason($row['address_tags'],$row['services'])!==null
                && strtolower(trim((string)($row['address_tags']['drinking_water']??'')))!=='yes') {
                $row['services']=array_values(array_diff($row['services'],['potable_water']));
            }
            // Review is the owner/admin's decision. Never reapply automatic
            // venue/access/fixture holds here; retain the source and attribution.
            $existing=$db->prepare("SELECT id FROM resources WHERE source_provider='OpenStreetMap' AND source_external_id=? LIMIT 1");
            $existing->execute([$identity]);
            if ($existing->fetchColumn()) throw new RuntimeException('A Resource already has this exact OSM identity. Use the existing Resource instead.');
            $id=llama_osm_publication_create($db,$row,$actor,$action==='publish');
            $baseline=json_encode(llama_osm_publication_baseline($row),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        }
        $write=$db->prepare("UPDATE osm_resource_publications SET disposition=?,resource_id=?,reason=?,source_snapshot=? WHERE osm_type=? AND osm_id=? AND disposition='review' AND resource_id IS NULL");
        $write->execute([$id?'published':'archived',$id,$id?null:'Archived by admin during source review.',$baseline,$parts[1],$parts[2]]);
        if ($write->rowCount()!==1) throw new RuntimeException('Review decision changed unexpectedly.');
        $db->commit();
        return ['resource_id'=>$id,'disposition'=>$id?'published':'archived'];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    } finally {
        $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
    }
}

/** Verify the review migration without disabling other publication functions. */
/** Group only unpublished fixtures held explicitly because of property context. */
function llama_osm_property_review_groups(PDO $db,string $region): array {
    $sql=<<<'SQL'
SELECT JSON_UNQUOTE(JSON_EXTRACT(source_snapshot,'$."source_tags"."llama:context:id"')) AS property_id,
       MAX(JSON_UNQUOTE(JSON_EXTRACT(source_snapshot,'$."source_tags"."llama:context:name"'))) AS property_name,
       MAX(JSON_UNQUOTE(JSON_EXTRACT(source_snapshot,'$."source_tags"."llama:context:kind"'))) AS property_kind,
       COUNT(*) AS total
FROM osm_resource_publications
WHERE region=? AND disposition='review' AND resource_id IS NULL AND reason=?
GROUP BY property_id ORDER BY total DESC,property_id LIMIT 100
SQL;
    $q=$db->prepare($sql); $q->execute([$region,LLAMA_OSM_PROPERTY_REVIEW_REASON]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/** Explicit group archive; never touches live Resource records. */
function llama_osm_property_review_archive(PDO $db,string $region,string $property,int $expected,int $actor): int {
    if ($actor<1 || !isset(llama_osm_resource_states()[$region]) || $expected<1
        || !preg_match('~^(way|relation)/[1-9][0-9]{0,19}$~D',$property)) throw new InvalidArgumentException('Choose a property group.');
    $lockName='llama-osm-publication-'.substr(hash('sha256',(string)$db->query('SELECT DATABASE()')->fetchColumn()),0,32);
    $lock=$db->prepare('SELECT GET_LOCK(?,0)'); $lock->execute([$lockName]);
    if ((int)$lock->fetchColumn()!==1) throw new RuntimeException('Another publication batch is running.');
    try {
        $db->beginTransaction();
        $where=<<<'SQL'
region=? AND disposition='review' AND resource_id IS NULL AND reason=?
AND JSON_UNQUOTE(JSON_EXTRACT(source_snapshot,'$."source_tags"."llama:context:id"'))=?
SQL;
        $params=[$region,LLAMA_OSM_PROPERTY_REVIEW_REASON,$property];
        $q=$db->prepare('SELECT COUNT(*) FROM osm_resource_publications WHERE '.$where);
        $q->execute($params);
        if ((int)$q->fetchColumn()!==$expected) throw new RuntimeException('Property group changed. Review the current count first.');
        $q=$db->prepare("UPDATE osm_resource_publications SET disposition='archived',reason='Archived by admin during property group review.' WHERE ".$where);
        $q->execute($params);
        if ($q->rowCount()!==$expected) throw new RuntimeException('Property group changed during archive.');
        $db->commit();
        return $expected;
    } finally {
        if ($db->inTransaction()) $db->rollBack();
        $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
    }
}

function llama_osm_publication_review_ready(PDO $db): bool
{
    $row=$db->query("SHOW COLUMNS FROM osm_resource_publications LIKE 'disposition'")->fetch(PDO::FETCH_ASSOC);
    return $row && str_contains((string)($row['Type'] ?? ''),"'archived'");
}
