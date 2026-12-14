<?php
declare(strict_types=1);

require_once __DIR__ . '/nps-place-fill.php';
require_once __DIR__ . '/nps-report-mapping.php';
require_once __DIR__ . '/nps-rates-seasons.php';
require_once __DIR__ . '/nps-resource-import.php';
require_once __DIR__ . '/moderation.php';

/** Work from the already acquired NPS cache. No API calls or inferred Site inventory. */
function llama_nps_import_cached_record(PDO $cache, string $park, string $id): array
{
    if (!preg_match('/^[a-z]{4}$/D',$park) || $id === '' || strlen($id)>128
        || preg_match('/[\x00-\x1f\x7f]/',$id) || str_starts_with($id,'unidentified-')) {
        throw new InvalidArgumentException('Select a campground with a stable NPS source ID.');
    }
    $q=$cache->prepare("SELECT park_code,record_id,record_name,source_json,source_hash,source_url
        FROM nps_raw_records WHERE resource_type='campgrounds' AND park_code=? AND record_id=?");
    $q->execute([$park,$id]);
    $row=$q->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new InvalidArgumentException('Campground not found in the existing NPS cache.');
    $raw=json_decode($row['source_json'],true,512,JSON_THROW_ON_ERROR);
    if (!is_array($raw) || (string)($raw['id'] ?? '')!==$id) throw new RuntimeException('NPS source identity is incomplete or changed.');
    $row['raw']=$raw;
    return $row;
}

/** Detect authoritative links across all park contexts of the same NPS record. */
function llama_nps_import_existing_link(PDO $db,string $provider,string $id): ?array
{
    $q=$db->prepare('SELECT p.id,p.name,p.status FROM place_external_sources s
        JOIN places p ON p.id=s.place_id WHERE s.source_provider=? AND s.source_external_id=? LIMIT 2');
    $q->execute([$provider,$id]);
    $rows=$q->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows)>1) throw new RuntimeException('Conflicting source links require reconciliation.');
    return $rows[0] ?? null;
}

function llama_nps_import_plan(PDO $cache,PDO $db,string $park,string $id,bool $details=true): array
{
    $source=llama_nps_import_cached_record($cache,$park,$id);
    $raw=$source['raw'];
    $fields=llama_nps_fill_fields($raw);
    $p=$fields['places'];
    $name=llama_nps_fill_text($raw['name'] ?? null);
    $linked=llama_nps_import_existing_link($db,'nps',$id);
    $blockers=[];
    if (!$name || strlen($name)>255) $blockers[]='A usable official campground name is required.';
    if ($p['latitude']===null || $p['longitude']===null) $blockers[]='A complete official campground coordinate pair is required.';
    // Existing confirmed pair takes precedence even when its snapshot is stale.
    // A source in multiple park contexts must not circumvent a reviewed match.
    $q=$cache->prepare("SELECT r.ridb_facility_id,r.nps_park_code,r.nps_source_hash
        FROM nps_ridb_review_events r LEFT JOIN nps_ridb_review_events newer
        ON newer.nps_record_id=r.nps_record_id AND newer.nps_park_code=r.nps_park_code AND newer.id>r.id
        WHERE r.nps_record_id=? AND newer.id IS NULL AND r.decision='confirmed_match'
        ORDER BY r.nps_park_code,r.id");
    $q->execute([$id]);
    $reviews=$q->fetchAll(PDO::FETCH_ASSOC);
    $ridbIds=array_column($reviews,'ridb_facility_id');
    if (preg_match('~^https://(?:www\.)?recreation\.gov/camping/campgrounds/([0-9]+)(?:[/?#]|$)~i',
        (string)($raw['reservationUrl'] ?? ''),$m)) $ridbIds[]=$m[1];
    $ridbIds=array_values(array_unique(array_filter(array_map('strval',$ridbIds))));
    if ($ridbIds) $blockers[]='Recreation.gov reference or reviewed RIDB match: '.implode(', ',$ridbIds).'. Use existing source matching and enrichment.';
    $candidates=[];
    if ($name && $p['latitude']!==null && $p['longitude']!==null) {
        // Candidates are not automatic matches. Include archived and manually
        // entered Places. Keep the selected-record query bounded.
        $q=$db->prepare('SELECT id,name,type,status,city,state,latitude,longitude FROM places
            WHERE name=? OR (latitude BETWEEN ? AND ? AND longitude BETWEEN ? AND ?)
            ORDER BY id LIMIT 51');
        $q->execute([$name,$p['latitude']-.025,$p['latitude']+.025,$p['longitude']-.035,$p['longitude']+.035]);
        $candidates=$q->fetchAll(PDO::FETCH_ASSOC);
        if (count($candidates)>50) $blockers[]='Too many nearby Places to review safely. Reconcile the source manually.';
    }
    // Bind confirmation to the exact cached source and visible candidate set.
    $signature=hash('sha256',json_encode([$park,$id,$source['source_hash'],$linked,$reviews,$candidates,$blockers],JSON_THROW_ON_ERROR));
    $identity=['source'=>$source,'name'=>$name,'fields'=>$fields,'linked'=>$linked,
        'candidates'=>$candidates,'ridb_ids'=>$ridbIds,'blockers'=>$blockers,'signature'=>$signature];
    if (!$details) return $identity;
    return $identity+['photos'=>llama_nps_fill_images($raw),'photo_storage_ready'=>llama_place_photo_attribution_ready($db),
        'photos_source_count'=>count((array)($raw['images'] ?? [])),
        'report_candidates'=>llama_nps_report_candidates($raw),
        'rate_plan'=>llama_nps_rate_plan($raw),'season_candidate'=>llama_nps_season_candidate($raw),
        'resource_preview'=>llama_nps_resource_preview($db,$linked,$raw)];
}

function llama_nps_import_create(PDO $cache,PDO $db,string $park,string $id,int $actor,string $signature,bool $distinct,bool $bulk=false): array
{
    if ($actor<1 || !$distinct || $db->inTransaction()) throw new InvalidArgumentException('Confirm this is a distinct Place before importing.');
    // A bounded database-wide NPS publication lock serializes duplicate checks
    // and slug creation across simultaneous imports, including different park contexts.
    $lockName=llama_nps_publication_lock($db,$bulk?0:5);
    try {
        $db->beginTransaction();
        $plan=llama_nps_import_plan($cache,$db,$park,$id);
        if ($plan['linked']) {
            // A retry never creates another Place or reactivates an archived one.
            $db->commit();
            return ['place_id'=>(int)$plan['linked']['id'],'created'=>false];
        }
        if (!hash_equals($plan['signature'],$signature)) throw new RuntimeException('Source or possible duplicates changed. Inspect again.');
        if ($plan['blockers']) throw new RuntimeException(implode(' ',$plan['blockers']));
        if ($bulk && $plan['candidates']) throw new RuntimeException('Possible existing Place; inspect before importing.');
        $placeId=llama_nps_insert_place($db,$plan,$actor);
        $url=(string)$plan['source']['source_url'];
        $photosAdded=llama_nps_photo_append($db,$placeId,$plan['photos'],$actor,$url);
        $report=llama_nps_report_apply($db,$placeId,$actor,$plan['source']);
        $rates=llama_nps_rates_apply($db,$placeId,$actor,$plan['source']);
        $seasons=llama_nps_season_apply($db,$placeId,$actor,$plan['source']);
        $resources=llama_nps_resource_apply($db,$placeId,$actor,$plan['source']);
        $db->commit();
        require_once __DIR__.'/osm-place-boundary.php';
        $boundary=llama_osm_boundary_after_import($db,$placeId,$actor,true);
        return ['place_id'=>$placeId,'created'=>true,'osm_boundary'=>$boundary,'photos_added'=>$photosAdded,'answers_added'=>$report['applied'],'answers_skipped'=>$report['skipped'],'rates_added'=>$rates,'seasons_added'=>$seasons,'resources_added'=>$resources['added'],'resources_held'=>$resources['held'],'resource_outcomes'=>$resources['outcomes']];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    } finally {
        $release=$db->prepare('SELECT RELEASE_LOCK(?)'); $release->execute([$lockName]);
    }
}

/** Shared canonical Place creation; caller owns the transaction. */
function llama_nps_insert_place(PDO $db,array $plan,int $actor): int
{
    return llama_official_campground_insert_place($db,$plan,$actor,'nps','National Park Service');
}

/** Shared reviewed campground publication; explicit provider identity. */
function llama_official_campground_insert_place(PDO $db,array $plan,int $actor,string $provider,string $providerLabel): int
{
    $placeType=$plan['placeType']??'developed-campground';
    if (!in_array($placeType,['developed-campground','dispersed-camping'],true)) throw new InvalidArgumentException('Unsupported official camping Place type.');
    $placeId=llama_reviewed_external_place_insert($db,$plan,$actor,$provider,$providerLabel);
    $id=$plan['source']['record_id'];
    $facts=$plan['fields']['place_facility_facts'];
    $facts['source_provider']=$providerLabel;
    $facts['source_external_id']=$id;
    $columns=array_keys($facts);
    $q=$db->prepare('INSERT INTO place_facility_facts (place_id,'.implode(',',$columns).')
        VALUES ('.implode(',',array_fill(0,count($columns)+1,'?')).')');
    $q->execute(array_merge([$placeId],array_values($facts)));
    return $placeId;
}

/** Shared external Place identity and provenance creation. Generic sources
 * do not become official facility baselines. Caller owns the transaction. */
function llama_reviewed_external_place_insert(PDO $db,array $plan,int $actor,string $provider,string $providerLabel): int
{
    if (!$db->inTransaction()) throw new LogicException('Place transaction required.');
    $id=$plan['source']['record_id'];
    $p=$plan['fields']['places'];
    // Fill only a missing geographic city; reviewed source data wins.
    if (trim((string)($p['city'] ?? ''))==='' && trim((string)($p['state'] ?? ''))!=='') {
        require_once __DIR__.'/location-engine.php';
        $location=llama_location_resolve_city($db,['latitude'=>$p['latitude'],'longitude'=>$p['longitude'],
            'state_region'=>$p['state'],'city'=>'']);
        $p['city']=$location['fields']['city'] ?? $p['city'];
    }
    $slug=moderation_unique_slug($db,substr(moderation_slugify($plan['name']),0,170));
    $q=$db->prepare('INSERT INTO places (slug,name,type,status,status_changed_at,status_changed_by,
        source_type,created_by,description,public_latitude,public_longitude,latitude,longitude,city,state,published_at)
        VALUES (?,?,?, ?,CURRENT_TIMESTAMP,?, ?,?,?,?,?,?,?,?,?,CURRENT_TIMESTAMP)');
    $placeType=$plan['placeType']??'developed-campground';
    if (!isset(llama_place_report_place_types()[$placeType])) throw new InvalidArgumentException('Unsupported Place type.');
    $q->execute([$slug,$plan['name'],$placeType,'active',$actor,'external',$actor,
        $p['description'],$p['public_latitude'],$p['public_longitude'],$p['latitude'],$p['longitude'],$p['city'],$p['state']]);
    $placeId=(int)$db->lastInsertId();
    $url=trim((string)$plan['source']['source_url']);
    if (!preg_match('~^https://[^\s]+$~i',$url)) $url=null;
    // Plain insert, not a reassignment: a unique-link conflict rolls back
    // the Place and all its facts.
    $q=$db->prepare('INSERT INTO place_external_sources (place_id,source_provider,source_type,source_external_id,source_url,synced_at)
        VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())');
    $sourceType=$provider==='universal'?'place':'campground';
    $q->execute([$placeId,$provider,$sourceType,$id,$url]);
    $q=$db->prepare('INSERT INTO place_status_history (place_id,old_status,new_status,reason,changed_by)
        VALUES (?,NULL,?,?,?)');
    $q->execute([$placeId,'active','Imported from '.$providerLabel.' '.$sourceType.' '.$id.'.',$actor]);
    return $placeId;
}

/** Multiple official records can describe one Place; a partial source must
 * not be treated as an authoritative whole-property report on refresh. */
function llama_nps_place_source_count(PDO $db,int $placeId): int
{
    $q=$db->prepare("SELECT COUNT(*) FROM place_external_sources WHERE place_id=? AND source_provider='nps'");
    $q->execute([$placeId]);return (int)$q->fetchColumn();
}

/** Same named lock for independent creation and explicit attachment. */
function llama_nps_publication_lock(PDO $db,int $wait=0): string
{
    $name='nps_place_import_'.substr(hash('sha256',(string)$db->query('SELECT DATABASE()')->fetchColumn()),0,32);
    $q=$db->prepare('SELECT GET_LOCK(?,?)');
    $q->execute([$name,max(0,min(5,$wait))]);
    if ((int)$q->fetchColumn()!==1) throw new RuntimeException('Another NPS publication is running. Retry.');
    return $name;
}

/** Deliberate attachment to a reviewed candidate, not fuzzy auto-matching.
 * Preserve existing Place values and other providers' official fact rows.
 * The ordinary linked enrichment action is available after attachment. */
function llama_nps_import_attach(PDO $cache,PDO $db,string $park,string $id,int $placeId,int $actor,string $signature,bool $confirmed): array
{
    if ($placeId<1 || $actor<1 || !$confirmed || $db->inTransaction()) throw new InvalidArgumentException('Confirm the existing Place identity.');
    $lockName=llama_nps_publication_lock($db,0);
    try {
        $db->beginTransaction();
        $plan=llama_nps_import_plan($cache,$db,$park,$id,false);
        if ($plan['linked']) {
            if ((int)$plan['linked']['id']!==$placeId) throw new RuntimeException('Source is linked to another Place.');
            $db->commit();return ['place_id'=>$placeId,'created'=>false,'attached'=>false];
        }
        if (!hash_equals($plan['signature'],$signature) || $plan['blockers']) throw new RuntimeException('Source or candidate changed, or RIDB reconciliation is required. Inspect again.');
        $selected=null;
        foreach ($plan['candidates'] as $row) if ((int)$row['id']===$placeId) $selected=$row;
        if (!$selected || !in_array($selected['type'],['developed-campground','rv-park-resort','dispersed-camping'],true)
            || !in_array($selected['status'],['active','featured'],true)) throw new InvalidArgumentException('Choose an active camping Place from the reviewed candidates.');
        $q=$db->prepare('SELECT id,name,type,status,city,state,latitude,longitude FROM places WHERE id=? FOR UPDATE');
        $q->execute([$placeId]);
        if ($q->fetch(PDO::FETCH_ASSOC)!==$selected) throw new RuntimeException('Existing Place changed. Inspect again.');
        $q=$db->prepare("SELECT source_external_id FROM place_external_sources WHERE place_id=? AND source_provider='nps' FOR UPDATE");
        $q->execute([$placeId]);
        if ($q->fetchColumn()!==false) throw new RuntimeException('This Place already has an NPS source. Select both records and use Compare & Combine.');
        $url=trim((string)$plan['source']['source_url']);
        if (!preg_match('~^https://[^\s]+$~i',$url)) $url=null;
        $q=$db->prepare('INSERT INTO place_external_sources (place_id,source_provider,source_type,source_external_id,source_url,synced_at)
            VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())');
        $q->execute([$placeId,'nps','campground',$id,$url]);
        // A Place can already have a RIDB or manually curated official record.
        // Do not relabel that record or mix providers in its provenance.
        $q=$db->prepare('SELECT place_id FROM place_facility_facts WHERE place_id=? FOR UPDATE');
        $q->execute([$placeId]);
        if ($q->fetchColumn()===false) {
            $facts=$plan['fields']['place_facility_facts'];
            $facts['source_provider']='National Park Service';$facts['source_external_id']=$id;
            $q=$db->prepare('INSERT INTO place_facility_facts (place_id,'.implode(',',array_keys($facts)).')
                VALUES ('.implode(',',array_fill(0,count($facts)+1,'?')).')');
            $q->execute(array_merge([$placeId],array_values($facts)));
        }
        admin_users_audit($db,$actor,null,'nps.place_source_attached','Admin confirmed an existing Place matches the official NPS campground.',
            ['place_id'=>$placeId,'source_id'=>$id,'source_hash'=>$plan['source']['source_hash'],'park_code'=>$park,'source_url'=>$url]);
        $db->commit();
        return ['place_id'=>$placeId,'created'=>false,'attached'=>true];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    } finally {
        $q=$db->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lockName]);
    }
}

/** Append eligible photos to an exactly linked active NPS Place. */
function llama_nps_import_linked_photos(PDO $cache,PDO $db,string $park,string $id,int $actor,string $signature,bool $includeReport=false): array
{
    if ($actor<1 || $db->inTransaction()) throw new InvalidArgumentException('Authorized import required.');
    $db->beginTransaction();
    try {
        $plan=llama_nps_import_plan($cache,$db,$park,$id);
        if (!$plan['linked'] || !hash_equals($plan['signature'],$signature))
            throw new RuntimeException('Source or Place changed. Inspect again.');
        if (!$includeReport && !$plan['photo_storage_ready']) throw new RuntimeException('Install the photo attribution migration first.');
        $placeId=(int)$plan['linked']['id'];
        $q=$db->prepare('SELECT status FROM places WHERE id=? FOR UPDATE');
        $q->execute([$placeId]);
        if (!in_array($q->fetchColumn(),['active','featured'],true))
            throw new RuntimeException('Archived or inactive Places are not modified.');
        $link=llama_nps_import_existing_link($db,'nps',$id);
        if ((int)($link['id'] ?? 0)!==$placeId) throw new RuntimeException('Source link changed. Inspect again.');
        if ($includeReport && llama_nps_place_source_count($db,$placeId)>1)
            throw new RuntimeException('Combined Place: individual source facts cannot be applied to the whole property.');
        $added=llama_nps_photo_append($db,$placeId,$plan['photos'],$actor,(string)$plan['source']['source_url']);
        $report=$includeReport ? llama_nps_report_apply($db,$placeId,$actor,$plan['source']) : ['applied'=>0,'skipped'=>0];
        $rates=$includeReport ? llama_nps_rates_apply($db,$placeId,$actor,$plan['source']) : 0;
        $seasons=$includeReport ? llama_nps_season_apply($db,$placeId,$actor,$plan['source']) : 0;
        $resources=$includeReport ? llama_nps_resource_apply($db,$placeId,$actor,$plan['source']) : ['added'=>0,'held'=>0,'outcomes'=>[]];
        $db->commit();
        return ['place_id'=>$placeId,'created'=>false,'photos_added'=>$added,'answers_added'=>$report['applied'],'answers_skipped'=>$report['skipped'],'rates_added'=>$rates,'seasons_added'=>$seasons,'resources_added'=>$resources['added'],'resources_held'=>$resources['held'],'resource_outcomes'=>$resources['outcomes']];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
