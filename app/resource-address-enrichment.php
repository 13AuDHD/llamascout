<?php
declare(strict_types=1);
require_once __DIR__.'/resource-postal-city.php';

function llama_resource_address_ready(PDO $db): bool {
    try {
        $db->query('SELECT resource_id FROM resource_address_enrichment LIMIT 0');
        return true;
    } catch (PDOException $e) {
        if ($e->getCode()==='42S02') return false;
        throw $e;
    }
}

function llama_resource_address_city_missing(string $alias='r'): string {
    return "TRIM(COALESCE($alias.city,''))=''";
}

function llama_resource_address_missing(string $alias='r'): string {
    return llama_resource_address_city_missing($alias);
}

/** Exact cached OSM address facts, not the nearest settlement. */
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
    if ($country!=='' && !llama_postal_us_country($country)) return '';
    $county=trim((string)($r['county'] ?? ''));
    $tagCounty=trim((string)($tags['addr:county'] ?? ''));
    if ($county!=='' && $tagCounty!=='' && strcasecmp($county,$tagCounty)!==0) return '';
    // Explicit settlement tags only. The state extract already bounds the
    // source identity; reject a conflicting explicit state conservatively.
    $tagState=trim((string)($tags['addr:state'] ?? ''));
    if ($tagState!=='' && (llama_postal_state_code($tagState)==='' || llama_postal_state_code($tagState)!==llama_postal_state_code((string)$r['state_region']))) return '';
    foreach (['addr:city','addr:town','addr:village','addr:municipality','addr:hamlet'] as $key) {
        $value=trim((string)($tags[$key] ?? ''));
        if ($value!=='' && mb_strlen($value)<=120 && strcasecmp($value,$county)!==0 && strcasecmp($value,$tagCounty)!==0) return $value;
    }
    return '';
}


/** One bounded local transaction. A cursor makes a full pass finite even
 * when some rural records legitimately have no city. The button can rerun
 * against new cached facts later, without any request or usage charges. */
function llama_resource_address_step(PDO $db,string $state='',int $afterId=0): array {
    if (!llama_resource_address_ready($db)) throw new RuntimeException('Address enrichment storage is unavailable.');
    $reference=llama_postal_city_reference();
    $lock='llama-address-enrichment-'.substr(hash('sha256',(string)$db->query('SELECT DATABASE()')->fetchColumn()),0,32);
    $stmt=$db->prepare('SELECT GET_LOCK(?,0)');$stmt->execute([$lock]);
    if ((int)$stmt->fetchColumn()!==1) throw new RuntimeException('Another address job is running.');
    try {
        $db->beginTransaction();
        $sql="SELECT r.*,e.candidate AS lookup_candidate,e.applied_fields AS lookup_applied,e.latitude AS lookup_lat,e.longitude AS lookup_lon,e.status AS lookup_status
            FROM resources r LEFT JOIN resource_address_enrichment e ON e.resource_id=r.id
            WHERE r.id>? AND r.is_active=1 AND r.parent_place_id IS NULL AND ".llama_resource_address_city_missing();
        $params=[max(0,$afterId)];
        if ($state!=='') {$sql.=' AND r.state_region=?';$params[]=$state;}
        $stmt=$db->prepare($sql.' ORDER BY r.id LIMIT 100 FOR UPDATE');
        $stmt->execute($params);$rows=$stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) {$db->commit();return ['done'=>true,'next_id'=>$afterId,'processed'=>0,'cities_saved'=>0,'zip_saved'=>0,'unresolved'=>0,'requests'=>0];}
        $saveCity=$db->prepare("UPDATE resources SET city=? WHERE id=? AND ".llama_resource_address_city_missing('resources'));
        $saveZip=$db->prepare("UPDATE resources SET postal_code=? WHERE id=? AND TRIM(COALESCE(postal_code,''))=''");
        $saveHistory=$db->prepare("INSERT INTO resource_address_enrichment (resource_id,latitude,longitude,status,candidate,applied_fields)
            VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE latitude=VALUES(latitude),longitude=VALUES(longitude),
            status=VALUES(status),candidate=VALUES(candidate),applied_fields=VALUES(applied_fields),updated_at=CURRENT_TIMESTAMP");
        $cities=$zips=$unresolved=0;
        foreach ($rows as $r) {
            $afterId=(int)$r['id'];
            $same=$r['lookup_lat']!==null && (string)$r['lookup_lat']===(string)$r['latitude'] && (string)$r['lookup_lon']===(string)$r['longitude'];
            $candidate=$same?json_decode((string)$r['lookup_candidate'],true):[];
            $candidate=is_array($candidate)?$candidate:[];
            $history=$same?json_decode((string)$r['lookup_applied'],true):[];
            $history=is_array($history)?$history:[];
            $result=llama_resource_postal_completion($r,$candidate,$reference);
            if (!$result['fields'] && $result['reason']!=='ZIP belongs to a different state' && $result['reason']!=='US location not established') {
                $osmCity=llama_resource_cached_osm_city($db,$r);
                if ($osmCity!=='') $result=llama_resource_postal_completion($r,$candidate,$reference,$osmCity);
            }
            $fields=$result['fields'];
            if (isset($fields['city'])) {
                $saveCity->execute([$fields['city'],$afterId]);
                if ($saveCity->rowCount()!==1) throw new RuntimeException('Resource changed during local city completion.');
                ++$cities;
                if (isset($fields['postal_code'])) {
                    $saveZip->execute([$fields['postal_code'],$afterId]);
                    if ($saveZip->rowCount()!==1) throw new RuntimeException('Resource ZIP changed during local city completion.');
                    ++$zips;
                }
                $history=array_replace($history,$fields);
            } else {
                ++$unresolved;
            }
            // Keep historical road evidence intact for Resource reconciliation.
            // The local result is separate from the obsolete provider diagnostics.
            $candidate['postal_city_v1']=['source'=>$result['source'],'reason'=>$result['reason'],'fields'=>$fields,
                'zip'=>trim((string)($fields['postal_code'] ?? $r['postal_code'] ?? '')),'state'=>trim((string)($r['state_region'] ?? ''))];
            $final=array_replace($r,$fields);
            $missing=false;
            foreach (['street_address','city','county','state_region','postal_code','country_code'] as $key) {
                if (trim((string)($final[$key] ?? ''))==='') {$missing=true;break;}
            }
            $status=!$missing?'filled':($history?'partial':(!empty($candidate['fields'])?'review':'none'));
            $saveHistory->execute([$afterId,$r['latitude'],$r['longitude'],$status,
                json_encode($candidate,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE),json_encode((object)$history,JSON_THROW_ON_ERROR)]);
        }
        $db->commit();
        return ['done'=>false,'next_id'=>$afterId,'processed'=>count($rows),'cities_saved'=>$cities,'zip_saved'=>$zips,'unresolved'=>$unresolved,'requests'=>0];
    } finally {
        if ($db->inTransaction()) $db->rollBack();
        $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
    }
}
