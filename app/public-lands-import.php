<?php
declare(strict_types=1);

require_once __DIR__.'/usfs-enrichment.php';
require_once __DIR__.'/nps-place-bulk.php';

/** Explicit, bounded live search; no remote calls on ordinary page loads or publication. */
function llama_public_lands_usfs_search(string $name): array
{
    $name=trim($name);
    if (mb_strlen($name)<3 || mb_strlen($name)>100 || !preg_match("/^[\p{L}\p{N} .'’()-]+$/uD",$name))
        throw new InvalidArgumentException('Enter a campground name or at least three letters.');
    $needle=str_replace("'","''",mb_strtoupper($name));
    $fields='site_cn,site_id,parent_cn,root_cn,site_name,site_type,states_spanned,managing_org,recarea_name,recarea_description,alternative_name,latitude,longitude,rec1stop_id,rec1stop_url,usda_portal_url,fee_charged,fee_type,fee_description,open_season,season_description,operational_hours,seasonal_operational_status,op_status_reason,restrictions,water_availability,restroom_availability,service_type_list,activity_type_list,operated_by,closest_towns,directions';
    $url=LLAMA_USFS_RECREATION_LAYER.'/query?'.http_build_query([
        'f'=>'json','where'=>"UPPER(site_name) LIKE '%".$needle."%' AND site_type IN ('CAMPGROUND','GROUP CAMPGROUND','HORSE CAMP','CAMPING AREA')",
        'outFields'=>$fields,'returnGeometry'=>'true','outSR'=>4326,'orderByFields'=>'site_name,objectid','resultRecordCount'=>25
    ],'','&',PHP_QUERY_RFC3986);
    $curl=curl_init($url);
    if (!$curl) throw new RuntimeException('USFS request could not start.');
    $body='';
    curl_setopt_array($curl,[CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>12,CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_HTTPHEADER=>['Accept: application/json','User-Agent: LlamaScout-PublicLands/1.0'],
        CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk) use (&$body):int {
            if (strlen($body)+strlen($chunk)>1024*1024) return 0;
            $body.=$chunk;return strlen($chunk);
        }]);
    $ok=curl_exec($curl);$status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);curl_close($curl);
    if ($ok===false || $status!==200) throw new RuntimeException('USFS search was unavailable or exceeded the response budget. Try a more specific name.');
    $data=json_decode($body,true,64,JSON_THROW_ON_ERROR);
    if (!is_array($data) || isset($data['error']) || !is_array($data['features']??null) || count($data['features'])>25)
        throw new RuntimeException('USFS did not return a valid bounded campground response.');
    return ['features'=>$data['features'],'more'=>!empty($data['exceededTransferLimit']) || count($data['features'])===25];
}

function llama_public_lands_usfs_record(array $feature): array
{
    $a=$feature['attributes']??null;
    if (!is_array($a)) throw new InvalidArgumentException('Missing official campground attributes.');
    $id=trim((string)($a['site_cn']??''));
    $type=strtoupper(trim((string)($a['site_type']??'')));
    $name=llama_nps_fill_text($a['site_name']??null);
    if (!preg_match('/^[A-Za-z0-9._-]{1,64}$/D',$id) || !$name || mb_strlen($name)>255
        || !in_array($type,['CAMPGROUND','GROUP CAMPGROUND','HORSE CAMP','CAMPING AREA'],true))
        throw new InvalidArgumentException('Not a recognized official campground record.');
    $raw=json_encode($feature,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if (strlen($raw)>65536) throw new InvalidArgumentException('Official record exceeds the cache budget.');
    return ['provider'=>'usfs','id'=>$id,'name'=>$name,'type'=>$type,'raw'=>$raw,'hash'=>hash('sha256',$raw)];
}

/** Source identities stay separate from the primary published Place database. */
function llama_public_lands_cache_usfs(PDO $cache,array $features): int
{
    return llama_public_lands_cache_records($cache,$features,'llama_public_lands_usfs_record');
}

function llama_public_lands_cache_records(PDO $cache,array $features,callable $normalize): int
{
    if (count($features)>25 || $cache->inTransaction()) throw new InvalidArgumentException('Bounded source batch required.');
    $records=[];
    foreach ($features as $feature) {
        if (!is_array($feature)) continue;
        try {$row=$normalize($feature);} catch (InvalidArgumentException $e) {continue;}
        if (isset($records[$row['id']]) && $records[$row['id']]['hash']!==$row['hash'])
            throw new RuntimeException('USFS returned conflicting snapshots for one identity. No records cached.');
        $records[$row['id']]=$row;
    }
    $cache->beginTransaction();
    try {
        $q=$cache->prepare('INSERT INTO public_lands_recreation_sources (provider,source_id,source_name,source_type,source_hash,source_json,synced_at)
            VALUES (?,?,?,?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE source_name=VALUES(source_name),source_type=VALUES(source_type),
            source_hash=VALUES(source_hash),source_json=VALUES(source_json),synced_at=UTC_TIMESTAMP()');
        foreach ($records as $row) $q->execute([$row['provider'],$row['id'],$row['name'],$row['type'],$row['hash'],$row['raw']]);
        $cache->commit();return count($records);
    } catch (Throwable $e) {if ($cache->inTransaction()) $cache->rollBack();throw $e;}
}

function llama_public_lands_usfs_url(array $a): string
{
    $url=trim((string)($a['usda_portal_url']??''));
    $parts=parse_url($url);
    if (filter_var($url,FILTER_VALIDATE_URL) && ($parts['scheme']??'')==='https'
        && in_array(strtolower($parts['host']??''),['www.fs.usda.gov','fs.usda.gov','www.fs.fed.us','fs.fed.us'],true)
        && !isset($parts['user']) && !isset($parts['pass'])) return $url;
    return LLAMA_USFS_RECREATION_LAYER;
}

function llama_public_lands_usfs_plan(PDO $cache,PDO $db,string $id): array
{
    $q=$cache->prepare("SELECT * FROM public_lands_recreation_sources WHERE provider='usfs' AND source_id=?");
    $q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new InvalidArgumentException('Search the official USFS catalog first.');
    $feature=json_decode($row['source_json'],true,64,JSON_THROW_ON_ERROR);
    $record=llama_public_lands_usfs_record($feature);
    if ($record['id']!==$id || !hash_equals($row['source_hash'],$record['hash'])) throw new RuntimeException('Source snapshot is inconsistent.');
    $a=$feature['attributes'];$name=$record['name'];$url=llama_public_lands_usfs_url($a);
    $geometry=$feature['geometry']??[];
    $lat=llama_nps_fill_coordinates($geometry['y']??null,true);
    $lon=llama_nps_fill_coordinates($geometry['x']??null,false);
    if ($lat===null || $lon===null || ($lat===0.0 && $lon===0.0)) {
        $lat=llama_nps_fill_coordinates($a['latitude']??null,true);
        $lon=llama_nps_fill_coordinates($a['longitude']??null,false);
    }
    if ($lat===0.0 && $lon===0.0) $lat=$lon=null;
    $state=llama_place_report_state_value(trim((string)($a['states_spanned']??'')));
    if (!in_array($state,llama_place_report_states(),true)) $state=null;
    // A broader recreation area's description is not necessarily the selected campground's.
    $desc=llama_usfs_normalized_campground_name($name)===llama_usfs_normalized_campground_name((string)($a['recarea_name']??''))
        ? llama_nps_fill_text($a['recarea_description']??null):null;
    $fields=llama_nps_fill_fields(['latitude'=>$lat,'longitude'=>$lon,'description'=>$desc]);
    $fields['places']['state']=$state;
    $linked=llama_nps_import_existing_link($db,'usfs',$id);
    $blockers=[];
    if ($lat===null || $lon===null) $blockers[]='A complete official coordinate pair is needed to create a new Place.';
    if ($record['type']==='CAMPING AREA') $blockers[]='Camping Area classification needs manual review; it is not automatically a developed campground.';
    $ridbId=null;
    if (preg_match('~^https?://(?:www\.)?recreation\.gov/camping/(?:campgrounds|poi)/([0-9]+)(?:[/?#]|$)~i',(string)($a['rec1stop_url']??''),$m)) $ridbId=$m[1];
    $ridb=$ridbId?llama_nps_import_existing_link($db,'ridb',$ridbId):null;
    $candidates=[];
    if ($lat!==null && $lon!==null) {
        $q=$db->prepare('SELECT id,name,type,status,city,state,latitude,longitude FROM places
            WHERE name=? OR (latitude BETWEEN ? AND ? AND longitude BETWEEN ? AND ?) OR id=?
            ORDER BY id LIMIT 51');
        $q->execute([$name,$lat-.025,$lat+.025,$lon-.035,$lon+.035,(int)($ridb['id']??0)]);
        $candidates=$q->fetchAll(PDO::FETCH_ASSOC);
    }
    if (count($candidates)>50) $blockers[]='Too many nearby candidates. Reconcile manually.';
    $source=['record_id'=>$id,'source_url'=>$url,'source_hash'=>$record['hash'],'raw'=>$a];
    $signature=hash('sha256',json_encode([$record['hash'],$linked,$ridb,$candidates,$blockers],JSON_THROW_ON_ERROR));
    return compact('source','name','fields','linked','ridb','ridbId','candidates','blockers','signature','record');
}

/** One explicitly reviewed campground, with no paid calls, network requests or Site fabrication. */
function llama_public_lands_usfs_publish(PDO $cache,PDO $db,string $id,int $actor,string $signature,bool $confirmed,int $targetId=0): array
{
    return llama_public_lands_publish($cache,$db,$id,$actor,$signature,$confirmed,$targetId,'usfs');
}

function llama_public_lands_publish(PDO $cache,PDO $db,string $id,int $actor,string $signature,bool $confirmed,int $targetId,string $provider,bool $importBoundary=false): array
{
    if (!in_array($provider,['usfs','blm'],true)) throw new InvalidArgumentException('Choose a supported provider.');
    $providerLabel=$provider==='blm'?'Bureau of Land Management':'U.S. Forest Service';
    if (!$confirmed || $actor<1 || $db->inTransaction()) throw new InvalidArgumentException('Confirm the reviewed campground.');
    return llama_nps_bulk_with_budget($cache,$db,static function() use($cache,$db,$id,$actor,$signature,$targetId,$provider,$providerLabel,$importBoundary):array {
        $lock=llama_nps_publication_lock($db,0);
        try {
            $db->beginTransaction();
            $plan=$provider==='blm'?llama_public_lands_blm_plan($cache,$db,$id):llama_public_lands_usfs_plan($cache,$db,$id);
            if ($plan['linked']) {
                if ($targetId && (int)$plan['linked']['id']!==$targetId) throw new RuntimeException('Already linked to another Place.');
                $db->commit();return ['place_id'=>(int)$plan['linked']['id'],'created'=>false];
            }
            if (!hash_equals($plan['signature'],$signature) || $plan['blockers']) throw new RuntimeException('Source or candidates changed, or manual review is required. Inspect again.');
            if ($targetId) {
                $selected=null;
                foreach ($plan['candidates'] as $row) if ((int)$row['id']===$targetId) $selected=$row;
                if (!$selected || !in_array($selected['status'],['active','featured'],true)
                    || !in_array($selected['type'],['developed-campground','rv-park-resort','dispersed-camping'],true)
                    || ($plan['ridb'] && (int)$plan['ridb']['id']!==$targetId)) throw new InvalidArgumentException('Choose the correct reviewed active Place.');
                $q=$db->prepare('SELECT id,name,type,status,city,state,latitude,longitude FROM places WHERE id=? FOR UPDATE');
                $q->execute([$targetId]);
                if ($q->fetch(PDO::FETCH_ASSOC)!==$selected) throw new RuntimeException('Place changed. Inspect again.');
                $q=$db->prepare("SELECT source_external_id FROM place_external_sources WHERE place_id=? AND source_provider=? FOR UPDATE");
                $q->execute([$targetId,$provider]);
                if ($q->fetchColumn()!==false) throw new RuntimeException('This Place already has a different source from this provider. Review separately.');
                $q=$db->prepare('INSERT INTO place_external_sources (place_id,source_provider,source_type,source_external_id,source_url,synced_at) VALUES (?,?,?,?,?,UTC_TIMESTAMP())');
                $q->execute([$targetId,$provider,'campground',$id,$plan['source']['source_url']]);
                $placeId=$targetId;
            } else {
                if ($plan['ridb']) throw new RuntimeException('The Recreation.gov source is already linked. Attach to that existing Place.');
                $placeId=llama_official_campground_insert_place($db,$plan,$actor,$provider,$providerLabel);
                // Only publish explicitly supported canonical facts, never interpret fee/season prose as rules.
                $data=[];$keys=[];
                foreach (['land_manager'=>$providerLabel,'contact_website_url'=>$plan['source']['source_url']] as $key=>$value) {
                    if ($key==='contact_website_url' && in_array($value,[LLAMA_USFS_RECREATION_LAYER,'https://gis.blm.gov/natl/rest/services/recreation/BLM_Natl_Recs_poly/MapServer/0'],true)) continue;
                    $field=llama_report_question($key);
                    if (!$field || !in_array('place',(array)$field['report_scopes'],true)) continue;
                    $answer=llama_place_report_parse_answer($field,$value);
                    if ($answer['state']!=='answered') continue;
                    llama_place_report_set_path($data,(string)$field['storage'],$answer['value']);$keys[]=$key;
                }
                if ($keys) llama_place_report_publish_data($db,$placeId,$data,$keys);
            }
            $boundaryId=null;
            if ($importBoundary) {
                if ($provider!=='blm' || !$plan['geometry']['polygon']) throw new RuntimeException('This boundary requires manual geometry review.');
                $q=$db->prepare("SELECT id FROM place_map_features WHERE place_id=? AND feature_type='place_boundary' AND is_active=1 LIMIT 1 FOR UPDATE");
                $q->execute([$placeId]);
                if ($q->fetchColumn()!==false) throw new RuntimeException('An existing Place boundary is protected. Uncheck boundary import to attach the source only.');
                $boundaryId=llama_place_map_feature_save($db,$placeId,$actor,'place_boundary',$plan['name'],$plan['geometry']['polygon']);
            }
            admin_users_audit($db,$actor,null,$provider.'.campground_source_linked','Reviewed official '.$providerLabel.' campground source.',
                ['place_id'=>$placeId,'source_id'=>$id,'source_hash'=>$plan['source']['source_hash'],'created'=>!$targetId,'boundary_id'=>$boundaryId,'source_url'=>$plan['source']['source_url']]);
            $db->commit();
            require_once __DIR__.'/osm-place-boundary.php';
            $boundary=llama_osm_boundary_after_import($db,$placeId,$actor,!$targetId);
            return ['place_id'=>$placeId,'created'=>!$targetId,'boundary_id'=>$boundaryId??($boundary['feature_id']??null),'osm_boundary'=>$boundary];
        } catch (Throwable $e) {if ($db->inTransaction()) $db->rollBack();throw $e;}
        finally {$q=$db->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lock]);}
    });
}
