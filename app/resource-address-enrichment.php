<?php
declare(strict_types=1);
require_once __DIR__.'/address-autocomplete.php';
require_once __DIR__.'/osm-resource-import.php';

const LLAMA_RESOURCE_ADDRESS_DAILY_LIMIT = 1000;
const LLAMA_RESOURCE_ADDRESS_FIELDS = ['street_address'=>'address_line_1','city'=>'city','county'=>'county','state_region'=>'state_name','postal_code'=>'postal_code','country_code'=>'country_code'];

function llama_resource_address_ready(PDO $db): bool {
    try {
        $db->query('SELECT resource_id FROM resource_address_enrichment LIMIT 0');
        $db->query('SELECT usage_date FROM resource_address_daily_usage LIMIT 0');
        return true;
    } catch (PDOException $e) {return false;}
}

function llama_resource_address_missing(string $alias='r'): string {
    return '('.implode(' OR ',array_map(static fn($key)=>"TRIM(COALESCE($alias.$key,''))=''",array_keys(LLAMA_RESOURCE_ADDRESS_FIELDS))).')';
}

function llama_resource_address_city_missing(string $alias='r'): string {
    return "TRIM(COALESCE($alias.city,''))=''";
}

/** Share the queue eligibility with the Admin pending count. */
function llama_resource_address_pending(string $alias='r',string $lookup='e',bool $citiesOnly=false): string {
    return "($lookup.resource_id IS NULL OR $lookup.status='pending' OR $lookup.latitude<>$alias.latitude OR $lookup.longitude<>$alias.longitude OR ("
        .llama_resource_address_city_missing($alias)." AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT($lookup.candidate,'$.city_policy_v4')),'')<>'true')"
        .($citiesOnly?'':" OR JSON_UNQUOTE(JSON_EXTRACT($lookup.candidate,'$.city_only_first'))='true'").")";
}

function llama_resource_address_candidate(array $r,array $raw): array {
    $address=llama_address_result_from_row($raw,true) ?? [];
    $fields=[];
    foreach (LLAMA_RESOURCE_ADDRESS_FIELDS as $field=>$key) {
        $value=trim((string)($address[$key] ?? ''));
        $limits=['street_address'=>255,'city'=>120,'county'=>120,'state_region'=>120,'postal_code'=>32,'country_code'=>2];
        if ($value!=='' && mb_strlen($value)<=$limits[$field]) $fields[$field]=$value;
    }
    // A US state may already be stored as a full name or postal abbreviation.
    $same=static fn($a,$b)=>strcasecmp(trim((string)$a),trim((string)$b))===0;
    $existingState=trim((string)($r['state_region'] ?? ''));
    $existingCountry=trim((string)($r['country_code'] ?? ''));
    $countryOk=isset($fields['country_code']) && ($existingCountry!==''?$same($existingCountry,$fields['country_code']):$same('US',$fields['country_code']));
    $stateOk=$existingState==='' || (isset($fields['state_region']) && $same($existingState,$fields['state_region']))
        || (!empty($address['state']) && $same($existingState,$address['state']));
    $distance=is_numeric($raw['distance'] ?? null)?(float)$raw['distance']:null;
    $confidence=is_numeric($raw['rank']['confidence'] ?? null)?(float)$raw['rank']['confidence']:null;
    $type=(string)($raw['result_type'] ?? '');
    $street=isset($fields['street_address']) && trim((string)($raw['housenumber'] ?? ''))!==''
        && $distance!==null && $distance<=25 && $distance>=0 && $confidence!==null && $confidence>=0.8
        && $type==='building';
    $auto=[];
    if ($countryOk && $stateOk) {
        // Admin requested the same best available address as the manual coordinate search.
        foreach ($fields as $field=>$value) {
            if (trim((string)($r[$field] ?? ''))==='') $auto[$field]=$value;
        }
    }
    return ['fields'=>$fields,'automatic'=>$auto,'distance'=>$distance,'confidence'=>$confidence,
        'result_type'=>$type,'label'=>(string)($address['label'] ?? ''),
        'reason'=>!$countryOk || !$stateOk?'Country or state mismatch':(!isset($fields['city']) && trim((string)($r['city'] ?? ''))===''?'City not returned':(!$street?'Street address is approximate or unavailable':'Close building match')),
        'attribution'=>'Geoapify / OpenStreetMap contributors'];
}

/** Accept locality evidence, not just a nearby settlement center. Optional
 * provider fields are not mandatory; explicit conflicts still block writes.
 * A bounding box is supporting evidence, not proof of municipal boundaries. */
function llama_resource_city_candidate(array $r,array $raw): array {
    $type=(string)($raw['result_type'] ?? '');
    // Some city-level results identify the settlement as name, not city.
    if (in_array($type,['city','town','village','hamlet'],true)
        && trim((string)($raw['city'] ?? ''))==='' && trim((string)($raw['name'] ?? ''))!=='') {
        $hasLocality=false;
        foreach (['town','village','municipality','hamlet'] as $key) if (trim((string)($raw[$key] ?? ''))!=='') $hasLocality=true;
        if (!$hasLocality) $raw['city']=$raw['name'];
    }
    $candidate=llama_resource_address_candidate($r,$raw);
    $city=$candidate['fields']['city'] ?? '';
    $county=trim((string)($r['county'] ?? ''));
    $returnedCounty=trim((string)($candidate['fields']['county'] ?? ''));
    $countyConflict=$county!=='' && $returnedCounty!=='' && strcasecmp($county,$returnedCounty)!==0;
    $zip=trim((string)($r['postal_code'] ?? ''));
    $returnedZip=trim((string)($candidate['fields']['postal_code'] ?? ''));
    $zipMatch=$zip!=='' && $returnedZip!=='' && strcasecmp($zip,$returnedZip)===0;
    $zipConflict=$zip!=='' && $returnedZip!=='' && !$zipMatch;
    $confidence=$raw['rank']['confidence_city_level'] ?? $raw['rank']['confidence'] ?? null;
    $distance=$candidate['distance'];
    $bbox=$raw['bbox'] ?? [];
    $inside=false;
    if (is_array($bbox) && isset($r['latitude'],$r['longitude'])) {
        foreach (['lon1','lat1','lon2','lat2'] as $key) if (!isset($bbox[$key]) || !is_numeric($bbox[$key])) {$bbox=[];break;}
        if ($bbox) $inside=(float)$r['latitude']>=min($bbox['lat1'],$bbox['lat2']) && (float)$r['latitude']<=max($bbox['lat1'],$bbox['lat2'])
            && (float)$r['longitude']>=min($bbox['lon1'],$bbox['lon2']) && (float)$r['longitude']<=max($bbox['lon1'],$bbox['lon2']);
    }
    $close=$distance!==null && $distance>=0 && $distance<=1000;
    $confident=is_numeric($confidence) && (float)$confidence>=0.8;
    $confidenceOk=!is_numeric($confidence) || (float)$confidence>=0.8;
    $corroboratedZip=$zipMatch && $county!=='' && $returnedCounty!=='' && !$countyConflict && $confident;
    $safe=$city!=='' && isset($candidate['automatic']['city']) && !$countyConflict && !$zipConflict && $confidenceOk
        && ($close || ($inside && $confident) || $corroboratedZip);
    return ['city'=>$city,'automatic'=>$safe?['city'=>$city]:[],
        'distance'=>$distance,'confidence'=>$confidence,
        'reason'=>$safe?'City matched by targeted lookup':($candidate['reason']==='Country or state mismatch'?'Country or state mismatch':($city!==''?'Nearby or uncertain city; not saved as an address':'No city returned by targeted lookup'))];
}

/** Reuse explicit city tags from a previously matched OSM object without a
 * provider call. Reject stale coordinates, changed identity and held facts. */
function llama_resource_cached_osm_city(PDO $db,array $r): string {
    if (($r['source_provider'] ?? '')!=='OpenStreetMap' || !preg_match('~^(node|way|relation)/([1-9][0-9]*)$~D',(string)($r['source_external_id'] ?? ''),$identity)) return '';
    try {
        $stmt=$db->prepare("SELECT p.source_snapshot,f.tags,f.review_reason FROM osm_resource_publications p JOIN osm_resource_enrichment_facts f ON f.osm_type=p.osm_type AND f.osm_id=p.osm_id AND f.region=p.region
            WHERE p.resource_id=? AND p.disposition='published' AND p.osm_type=? AND p.osm_id=?");
        $stmt->execute([$r['id'],$identity[1],$identity[2]]);
        $row=$stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        if ($e->getCode()==='42S02') return '';
        throw $e;
    }
    if (!$row || !in_array($row['review_reason'],[null,'','No additional blank fields could be filled','Opening hours require review'],true)) return '';
    $baseline=json_decode((string)$row['source_snapshot'],true);
    $tags=json_decode((string)$row['tags'],true);
    if (!is_array($tags) || !isset($baseline['latitude'],$baseline['longitude'])
        || abs((float)$baseline['latitude']-(float)$r['latitude'])>0.000001
        || abs((float)$baseline['longitude']-(float)$r['longitude'])>0.000001) return '';
    $country=trim((string)($tags['addr:country'] ?? ''));
    if ($country!=='' && strcasecmp($country,(string)$r['country_code'])!==0) return '';
    $county=trim((string)($r['county'] ?? ''));
    $tagCounty=trim((string)($tags['addr:county'] ?? ''));
    if ($county!=='' && $tagCounty!=='' && strcasecmp($county,$tagCounty)!==0) return '';
    // Explicit settlement tags only. The state extract already bounds the
    // source identity; reject a conflicting explicit state conservatively.
    $tagState=trim((string)($tags['addr:state'] ?? ''));
    if ($tagState!=='' && strcasecmp($tagState,(string)$r['state_region'])!==0) return '';
    foreach (['addr:city','addr:town','addr:village','addr:municipality','addr:hamlet'] as $key) {
        $value=trim((string)($tags[$key] ?? ''));
        if ($value!=='' && mb_strlen($value)<=120 && strcasecmp($value,$county)!==0 && strcasecmp($value,$tagCounty)!==0) return $value;
    }
    return '';
}

/** Same-state settlement suggestion only, never an address write. */
function llama_resource_nearby_town(PDO $db,array $r): ?array {
    $state=trim((string)($r['state_region'] ?? ''));
    $region=array_search($state,llama_osm_resource_states(),true);
    if ($region===false || strtoupper((string)($r['country_code'] ?? 'US'))!=='US' || !llama_osm_nearest_ready($db)) return null;
    $lat=(float)$r['latitude']; $lon=(float)$r['longitude'];
    $lngRange=min(5.0,0.6/max(0.12,cos(deg2rad($lat))));
    $stmt=$db->prepare("SELECT name,latitude,longitude FROM osm_nearest_services WHERE region=? AND service_type='town' AND latitude BETWEEN ? AND ? AND longitude BETWEEN ? AND ?");
    $stmt->execute([$region,$lat-0.6,$lat+0.6,$lon-$lngRange,$lon+$lngRange]);
    $best=null;
    while ($town=$stmt->fetch(PDO::FETCH_ASSOC)) {
        $dlat=deg2rad((float)$town['latitude']-$lat); $dlon=deg2rad((float)$town['longitude']-$lon);
        $a=sin($dlat/2)**2+cos(deg2rad($lat))*cos(deg2rad((float)$town['latitude']))*sin($dlon/2)**2;
        $meters=12742000*asin(min(1.0,sqrt(max(0.0,$a))));
        if ($meters<=50000 && ($best===null || $meters<$best['distance_meters']))
            $best=['name'=>$town['name'],'distance_meters'=>(int)round($meters),'source'=>'OpenStreetMap settlement center'];
    }
    return $best;
}

function llama_resource_address_apply(PDO $db,array $r,array $fields): array {
    $set=[];$params=[];$applied=[];
    foreach (LLAMA_RESOURCE_ADDRESS_FIELDS as $field=>$key) {
        if (trim((string)($r[$field] ?? ''))!=='' || !isset($fields[$field])) continue;
        $value=trim((string)$fields[$field]);
        $limits=['street_address'=>255,'city'=>120,'county'=>120,'state_region'=>120,'postal_code'=>32,'country_code'=>2];
        if ($value==='' || mb_strlen($value)>$limits[$field] || ($field==='country_code'&&!preg_match('/^[A-Z]{2}$/D',$value))) continue;
        $set[]=$field.'=?';$params[]=$value;$applied[$field]=$value;
    }
    if ($set) {
        $params[]=$r['id'];
        $db->prepare('UPDATE resources SET '.implode(',',$set).' WHERE id=?')->execute($params);
    }
    return $applied;
}

/** Reuse previously paid-for results, including partial results, before calling Geoapify again. */
function llama_resource_address_cached(PDO $db,string $state): ?array {
    $sql="SELECT r.*,e.candidate,e.applied_fields FROM resources r JOIN resource_address_enrichment e ON e.resource_id=r.id
        AND e.latitude=r.latitude AND e.longitude=r.longitude
        WHERE r.is_active=1 AND r.parent_place_id IS NULL AND ".llama_resource_address_missing()."
        AND e.status IN ('partial','review','none')
        AND JSON_EXTRACT(e.candidate,'$.bulk_policy_v2') IS NULL";
    $params=[];
    if ($state!=='') {$sql.=' AND r.state_region=?';$params[]=$state;}
    $db->beginTransaction();
    $stmt=$db->prepare($sql.' ORDER BY r.id LIMIT 100 FOR UPDATE'); $stmt->execute($params);
    $rows=$stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) {$db->commit();return null;}
    $count=0;$appliedCount=0;
    foreach ($rows as $r) {
        $candidate=json_decode($r['candidate'],true,32,JSON_THROW_ON_ERROR);
        $previous=json_decode($r['applied_fields'],true,32,JSON_THROW_ON_ERROR);
        $fields=$candidate['fields'] ?? [];
        // Retain the explicit state/country conflict guard. No existing value is replaced.
        $applied=($candidate['reason'] ?? '')==='Country or state mismatch'?[]:llama_resource_address_apply($db,$r,$fields);
        $candidate['bulk_policy_v2']=true;
        $final=array_replace($r,$applied);
        $missing=array_filter(array_keys(LLAMA_RESOURCE_ADDRESS_FIELDS),static fn($key)=>trim((string)($final[$key] ?? ''))==='');
        $history=array_replace((array)$previous,$applied);
        $status=!$missing?'filled':($history?'partial':($fields?'review':'none'));
        $db->prepare('UPDATE resource_address_enrichment SET candidate=?,applied_fields=?,status=? WHERE resource_id=?')
            ->execute([json_encode($candidate,JSON_THROW_ON_ERROR),json_encode((object)$history,JSON_THROW_ON_ERROR),$status,$r['id']]);
        $count++;$appliedCount+=count($applied);
    }
    $db->commit();
    return ['done'=>false,'name'=>'Previously retrieved addresses','status'=>'saved','processed'=>$count,'field_count'=>$appliedCount,'applied'=>[]];
}

function llama_resource_address_step(PDO $db,string $state='',bool $citiesOnly=false,bool $localOnly=false): array {
    if (!llama_resource_address_ready($db)) throw new RuntimeException('Run the address enrichment SQL first.');
    $lock='llama-address-enrichment-'.substr(hash('sha256',(string)$db->query('SELECT DATABASE()')->fetchColumn()),0,32);
    $stmt=$db->prepare('SELECT GET_LOCK(?,0)');$stmt->execute([$lock]);
    if ((int)$stmt->fetchColumn()!==1) throw new RuntimeException('Another address lookup is running.');
    try {
        if (!$citiesOnly && !$localOnly) {
            $cached=llama_resource_address_cached($db,$state);
            if ($cached!==null) return $cached;
        }
        $sql="SELECT r.*,e.candidate AS lookup_candidate,e.status AS lookup_status,e.latitude AS lookup_lat,e.longitude AS lookup_lon,e.applied_fields AS lookup_applied
            FROM resources r LEFT JOIN resource_address_enrichment e ON e.resource_id=r.id
            WHERE r.is_active=1 AND r.parent_place_id IS NULL AND ".(($citiesOnly || $localOnly)?llama_resource_address_city_missing():llama_resource_address_missing())."
            AND ".($localOnly?"(e.resource_id IS NULL OR e.latitude<>r.latitude OR e.longitude<>r.longitude OR COALESCE(JSON_UNQUOTE(JSON_EXTRACT(e.candidate,'$.local_community_v1')),'')<>'true')":llama_resource_address_pending('r','e',$citiesOnly));
        $params=[];
        if ($state!=='') {$sql.=' AND r.state_region=?';$params[]=$state;}
        $stmt=$db->prepare($sql.' ORDER BY r.id LIMIT 1');$stmt->execute($params);$r=$stmt->fetch(PDO::FETCH_ASSOC);
        if (!$r) return ['done'=>true];
        $sameLocation=$r['lookup_lat']!==null && $r['lookup_lat']===$r['latitude'] && $r['lookup_lon']===$r['longitude'];
        $prior=$sameLocation?json_decode((string)$r['lookup_candidate'],true):null;
        $prior=is_array($prior)?$prior:[];
        $needsCity=trim((string)($r['city'] ?? ''))==='';
        $targetCity=$localOnly || $citiesOnly || ($needsCity && $prior && $r['lookup_status']!=='pending' && empty($prior['city_policy_v4']) && empty($prior['city_only_first']));
        $candidate=$targetCity?$prior:[];
        $candidate['automatic']=[];
        // Reuse a saved, geographically compatible city before spending a credit.
        $cachedCity=$prior['fields']['city'] ?? '';
        $cachedState=$prior['fields']['state_region'] ?? '';
        $cachedCountry=$prior['fields']['country_code'] ?? '';
        $canReuse=$targetCity && $cachedCity!=='' && ($prior['reason'] ?? '')!=='Country or state mismatch'
            && $cachedState!=='' && strcasecmp($cachedState,(string)$r['state_region'])===0
            && $cachedCountry!=='' && strcasecmp($cachedCountry,(string)$r['country_code'])===0
            && (trim((string)$r['county'])==='' || strcasecmp((string)$r['county'],(string)($prior['fields']['county'] ?? ''))===0);
        $osmCity=$targetCity?llama_resource_cached_osm_city($db,$r):'';
        $requests=0;
        if ($osmCity!=='') {
            $candidate['automatic']=['city'=>$osmCity];
            $candidate['fields']['city']=$osmCity;
            $candidate['reason']='City recovered from exact OSM source tags';
            $candidate['city_source']='OpenStreetMap';
        } elseif ($canReuse) {
            $candidate['automatic']=['city'=>$cachedCity];
            $candidate['reason']='City recovered from saved lookup';
        } elseif ($localOnly) {
            // Do not spend credits to find a settlement. Keep the original
            // address lookup history and leave the city field untouched.
        } else {
            llama_address_geoapify_key();
            $db->exec('INSERT IGNORE INTO resource_address_daily_usage (usage_date,requests) VALUES (UTC_DATE(),0)');
            $stmt=$db->prepare('UPDATE resource_address_daily_usage SET requests=requests+1 WHERE usage_date=UTC_DATE() AND requests<?');
            $stmt->execute([LLAMA_RESOURCE_ADDRESS_DAILY_LIMIT]);
            if ($stmt->rowCount()!==1) return ['done'=>true,'limit'=>true];
            $params=['lat'=>(float)$r['latitude'],'lon'=>(float)$r['longitude'],'limit'=>$targetCity?3:1];
            if ($targetCity) $params['type']='city';
            $requests=1;
            $data=llama_address_geoapify_request('reverse',$params);
            if (!isset($data['results']) || !is_array($data['results'])) throw new RuntimeException('Unexpected address provider response; resume to retry.');
            if ($targetCity) {
                $cityResult=llama_resource_city_candidate($r,[]);
                foreach ($data['results'] as $raw) {
                    if (!is_array($raw)) continue;
                    $option=llama_resource_city_candidate($r,$raw);
                    if ($option['automatic']) {$cityResult=$option;break;}
                    if ($cityResult['city']==='' && $option['city']!=='' && $option['reason']!=='Country or state mismatch') $cityResult=$option;
                }
                $candidate['city_lookup']=$cityResult;
                $candidate['automatic']=$cityResult['automatic'];
                if ($cityResult['automatic']) $candidate['fields']['city']=$cityResult['city'];
                $candidate['reason']=$cityResult['reason'];

            } else {
                $candidate=llama_resource_address_candidate($r,$data['results'][0] ?? []);
                if (!empty($prior['city_only_first']) && $r['lookup_status']!=='pending') {
                    foreach (['city_lookup','nearby_town','local_community_v1'] as $key) if (isset($prior[$key])) $candidate[$key]=$prior[$key];
                }
            }
        }
        $newCommunity=false;
        if ($needsCity && !isset($candidate['automatic']['city']) && ($targetCity || !empty($prior['local_community_v1']))) {
            if (!empty($prior['nearby_town']['name'])) {
                $candidate['nearby_town']=$prior['nearby_town'];
            } else {
                $candidate['nearby_town']=llama_resource_nearby_town($db,$r);
                $newCommunity=!empty($candidate['nearby_town']['name']);
            }
            $candidate['local_community_v1']=true;
        } elseif ($localOnly) {
            $candidate['local_community_v1']=true;
        }
        $candidate['bulk_policy_v2']=true;
        $candidate['city_policy_v4']=$localOnly?(!empty($prior['city_policy_v4']) || isset($candidate['automatic']['city'])):
            ($targetCity || !$needsCity || isset($candidate['automatic']['city'])
            || (!empty($prior['city_only_first']) && !empty($prior['city_policy_v4']) && $r['lookup_status']!=='pending'));
        $candidate['city_only_first']=$targetCity && (!$prior || !empty($prior['city_only_first']));
        $db->beginTransaction();
        $stmt=$db->prepare('SELECT * FROM resources WHERE id=? AND is_active=1 AND parent_place_id IS NULL FOR UPDATE');
        $stmt->execute([$r['id']]);$fresh=$stmt->fetch(PDO::FETCH_ASSOC);
        if (!$fresh || $fresh['latitude']!==$r['latitude'] || $fresh['longitude']!==$r['longitude']
            || $fresh['state_region']!==$r['state_region'] || $fresh['country_code']!==$r['country_code'] || $fresh['county']!==$r['county']) {
            throw new RuntimeException('Resource changed during lookup; resume to retry.');
        }
        $applied=llama_resource_address_apply($db,$fresh,$candidate['automatic']);
        $final=array_replace($fresh,$applied);
        $missing=array_filter(array_keys(LLAMA_RESOURCE_ADDRESS_FIELDS),static fn($key)=>trim((string)($final[$key] ?? ''))==='');
        $history=json_decode((string)($r['lookup_applied'] ?? ''),true);
        $status=!$missing?'filled':(($applied || ($sameLocation && $history))?'partial':(!empty($candidate['fields']) || !empty($candidate['city_lookup']['city']) || !empty($candidate['nearby_town']['name'])?'review':'none'));
        $stmt=$db->prepare('INSERT INTO resource_address_enrichment (resource_id,latitude,longitude,status,candidate,applied_fields)
            VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE latitude=VALUES(latitude),longitude=VALUES(longitude),status=VALUES(status),
            candidate=VALUES(candidate),applied_fields=JSON_MERGE_PATCH(applied_fields,VALUES(applied_fields)),updated_at=CURRENT_TIMESTAMP');
        $stmt->execute([$r['id'],$r['latitude'],$r['longitude'],$status,json_encode($candidate,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE),json_encode((object)$applied,JSON_THROW_ON_ERROR)]);
        $db->commit();
        return ['done'=>false,'id'=>$r['id'],'name'=>$r['name'],'status'=>$status,'applied'=>array_keys($applied),'requests'=>$requests,'community_saved'=>$newCommunity?1:0];
    } finally {
        if ($db->inTransaction()) $db->rollBack();
        $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
    }
}
