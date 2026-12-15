<?php
declare(strict_types=1);
require_once __DIR__.'/resource-address-enrichment.php';
require_once __DIR__.'/address-autocomplete.php';

// Provider job size and bounded database application size are independent.
const LLAMA_ADDRESS_BATCH_SIZE=1000;
const LLAMA_ADDRESS_BATCH_APPLY_SIZE=100;
const LLAMA_ADDRESS_BATCH_POLL_SECONDS=60;
function llama_address_batch_limit(): int {
    $config=llama_config();
    return max(0,min(2500,(int)($config['geoapify']['bulk_daily_credits'] ?? 2500)));
}
function llama_address_batch_ready(PDO $db): bool {
    try {
        $db->query('SELECT manual_address_fields FROM resources LIMIT 0');
        $db->query('SELECT batch_half_credits FROM resource_address_daily_usage LIMIT 0');
        $db->query('SELECT provider_job_id FROM resource_address_batch_jobs LIMIT 0');
        return llama_resource_address_ready($db);
    } catch (PDOException $e) {
        if (in_array($e->getCode(),['42S02','42S22'],true)) return false;
        throw $e;
    }
}
function llama_address_batch_spent(PDO $db): int {
    $v=$db->query('SELECT batch_half_credits FROM resource_address_daily_usage WHERE usage_date=UTC_DATE()')->fetchColumn();
    return (int)$v;
}
/** Store the cost before each network attempt. Never refund ambiguous requests. */
function llama_address_batch_charge(PDO $db,int $units,int $limit): void {
    $db->exec('INSERT IGNORE INTO resource_address_daily_usage (usage_date,requests,batch_half_credits) VALUES (UTC_DATE(),0,0)');
    $q=$db->prepare('UPDATE resource_address_daily_usage SET batch_half_credits=batch_half_credits+? WHERE usage_date=UTC_DATE() AND batch_half_credits+?<=?');
    $q->execute([$units,$units,$limit*2]);
    if ($q->rowCount()!==1) throw new RuntimeException('Daily bulk credit limit reached. The saved job can resume after the UTC day resets.');
}
function llama_address_batch_payload(array $inputs): array {
    if (!$inputs || count($inputs)>1000) throw new InvalidArgumentException('Invalid batch size.');
    return ['api'=>'/v1/geocode/reverse','priority'=>0.5,'params'=>['format'=>'json','lang'=>'en','limit'=>1],
        'inputs'=>array_map(static fn($r)=>['id'=>(string)$r['id'],'params'=>['lat'=>(float)$r['latitude'],'lon'=>(float)$r['longitude']]],$inputs)];
}
/** No API key in the browser, database, or exception messages. No retries here. */
function llama_address_batch_http(?array $payload,?string $jobId): array {
    $query=['apiKey'=>llama_address_geoapify_key()];
    if ($jobId!==null) $query['id']=$jobId;
    $curl=curl_init('https://api.geoapify.com/v1/batch?'.http_build_query($query,'','&',PHP_QUERY_RFC3986));
    if ($curl===false) throw new RuntimeException('Could not start Geoapify batch request.');
    $opts=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15,
        CURLOPT_HTTPHEADER=>['Accept: application/json','Content-Type: application/json','User-Agent: LlamaScout/1.0 (https://llamascout.com)']];
    if ($payload!==null) {$opts[CURLOPT_POST]=true;$opts[CURLOPT_POSTFIELDS]=json_encode($payload,JSON_THROW_ON_ERROR);}
    curl_setopt_array($curl,$opts);
    $body=curl_exec($curl);$code=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);curl_close($curl);
    if (!is_string($body) || $body==='') throw new RuntimeException('Geoapify did not return a response. Submission will not be automatically repeated.');
    if (!in_array($code,[200,202],true)) throw new RuntimeException('Geoapify returned HTTP '.$code.'. No automatic resubmission.');
    $data=json_decode($body,true,512,JSON_THROW_ON_ERROR);
    if (!is_array($data)) throw new RuntimeException('Invalid Geoapify response.');
    return ['http'=>$code,'data'=>$data];
}
function llama_address_batch_manual_fields(array $r): array {
    $saved=json_decode((string)($r['manual_address_fields'] ?? ''),true);
    $locked=is_array($saved)?array_intersect($saved,array_keys(llama_location_address_fields())):[];
    $street=(string)($r['street_address'] ?? '');
    if (trim($street)!=='' && (!empty($r['verified_at']) || preg_match('/(?:\b(?:suite|ste|unit|apt|apartment|room|rm|floor|fl|space|spc|lot|building|bldg)\.?\s*[-#]?\s*[A-Z0-9]+|#\s*[A-Z0-9]+)/i',$street))) $locked[]='street_address';
    return array_values(array_unique($locked));
}
/** Shared manual reverse-geocode parser, then postal-city preference.
 * Do not copy a nearby building's number, or downgrade a more precise street. */
function llama_address_batch_candidate(array $r,array $raw): array {
    $address=llama_address_result_from_row($raw,true);
    if (!$address || $address['country_code']!=='US') return ['fields'=>[],'reason'=>'No usable US address returned'];
    $state=llama_postal_state_code((string)$address['state_name']);
    if ($state==='') return ['fields'=>[],'reason'=>'No recognized state returned'];
    $fields=['city'=>$address['city'],'county'=>$address['county'],'state_region'=>$address['state_name'],
        'postal_code'=>$address['postal_code'],'country_code'=>$address['country_code']];
    $zip=llama_postal_zip($fields['postal_code']);
    $ref=llama_postal_city_reference();
    if ($zip!=='' && isset($ref[$zip])) {
        if ($ref[$zip][0]!==$state) return ['fields'=>[],'reason'=>'Provider ZIP and state conflict'];
        $fields['city']=$ref[$zip][1];
    }
    if ($fields['postal_code']!=='' && $zip==='') unset($fields['postal_code']);
    if (!llama_postal_valid_city((string)$fields['city'],['county'=>$fields['county']])) unset($fields['city']);
    $distance=$address['distance_meters'];
    $street=trim((string)($raw['street'] ?? ''));
    $number=trim((string)($raw['housenumber'] ?? ''));
    $existing=trim((string)($r['street_address'] ?? ''));
    if ($street!=='' && $distance!==null && $distance>=0 && $distance<=100) {
        if ($number!=='' && $distance<=25 && in_array((string)($raw['result_type'] ?? ''),['building','amenity'],true)) $fields['street_address']=trim($number.' '.$street);
        elseif ($existing==='' || !preg_match('/^\d+[A-Za-z-]*\s+/',$existing)) $fields['street_address']=$street;
    }
    $locked=llama_address_batch_manual_fields($r);
    $out=[];
    foreach (llama_location_address_fields() as $key=>$max) {
        $value=trim((string)($fields[$key] ?? ''));
        if ($value==='' || mb_strlen($value)>$max || in_array($key,$locked,true)) continue;
        $out[$key]=$value;
    }
    return ['fields'=>$out,'reason'=>$out?'Geoapify coordinate result':'No eligible address fields','protected'=>$locked];
}
function llama_address_batch_current(PDO $db): ?array {
    $row=$db->query('SELECT * FROM resource_address_batch_jobs ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    return $row?:null;
}
/** Determine the saved batch's original scope. Old batches lacked state
 * metadata; use current Resource IDs only to recover a homogeneous scope. */
function llama_address_batch_scope(PDO $db,array $job): string {
    $inputs=json_decode((string)$job['inputs'],true);
    if (!is_array($inputs) || !$inputs) return '';
    $states=[]; $legacy=[];
    foreach ($inputs as $input) {
        if (array_key_exists('state_region',$input)) $states[]=(string)$input['state_region'];
        elseif (!empty($input['id'])) $legacy[]=(int)$input['id'];
        else return '';
    }
    if ($legacy) {
        $q=$db->prepare('SELECT id,state_region FROM resources WHERE id IN ('.implode(',',array_fill(0,count($legacy),'?')).')');
        $q->execute($legacy); $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows)!==count($legacy)) return '';
        foreach ($rows as $row) $states[]=(string)$row['state_region'];
    }
    $states=array_values(array_unique($states));
    return count($states)===1?$states[0]:'';
}
/** Cache is keyed by Resource and coordinate. Even a partial or empty
 * successful provider response is retained rather than purchased repeatedly. */
function llama_address_batch_eligible_sql(string $state): string {
    return " FROM resources r LEFT JOIN resource_address_enrichment e ON e.resource_id=r.id
        AND e.latitude=r.latitude AND e.longitude=r.longitude
        WHERE r.is_active=1 AND r.parent_place_id IS NULL
        AND r.latitude BETWEEN -90 AND 90 AND r.longitude BETWEEN -180 AND 180
        AND NOT (r.latitude=0 AND r.longitude=0)
        AND (e.resource_id IS NULL OR JSON_EXTRACT(e.candidate,'$.geoapify_batch_v1') IS NULL)"
        .($state!==''?' AND r.state_region=?':'');
}
function llama_address_batch_remaining(PDO $db,string $state): int {
    $q=$db->prepare('SELECT COUNT(*)'.llama_address_batch_eligible_sql($state));
    $q->execute($state!==''?[$state]:[]);
    return (int)$q->fetchColumn();
}
function llama_address_batch_public(PDO $db,?array $job,int $limit,string $state=''): array {
    if ($state!=='' && $job && $job['status']==='complete' && llama_address_batch_scope($db,$job)!==$state) $job=null;
    $summary=$job?json_decode((string)($job['summary'] ?? ''),true):null;
    $remaining=llama_address_batch_remaining($db,$state);
    $spent=llama_address_batch_spent($db);
    $inputs=$job?json_decode((string)$job['inputs'],true):[];
    $timing=['elapsed_seconds'=>0,'poll_in_seconds'=>0];
    if ($job) {
        $q=$db->prepare("SELECT GREATEST(0,TIMESTAMPDIFF(SECOND,created_at,CASE WHEN status='complete' THEN updated_at ELSE CURRENT_TIMESTAMP END)) AS elapsed_seconds,
            GREATEST(0,COALESCE(TIMESTAMPDIFF(SECOND,UTC_TIMESTAMP(),next_poll_at),0)) AS poll_in_seconds
            FROM resource_address_batch_jobs WHERE id=?");
        $q->execute([$job['id']]);$timing=$q->fetch(PDO::FETCH_ASSOC)?:$timing;
    }
    return ['status'=>$job['status'] ?? 'idle','message'=>$job['message'] ?? '',
        'job_id'=>$job?(int)$job['id']:null,'batch_size'=>is_array($inputs)?count($inputs):0,
        'elapsed_seconds'=>(int)$timing['elapsed_seconds'],'poll_in_seconds'=>(int)$timing['poll_in_seconds'],
        'summary'=>is_array($summary)?$summary:[],'spent'=>$spent/2,'limit'=>$limit,
        'remaining'=>$remaining,'can_start'=>$remaining>0 && $spent+5<=$limit*2,
        'poll_after'=>LLAMA_ADDRESS_BATCH_POLL_SECONDS];
}
/** Exact id mapping only. Save the provider payload before applying; reject
 * missing/duplicated/mismatched IDs instead of assigning results by position. */
function llama_address_batch_receive(PDO $db,int $id,array $response): void {
    $data=$response['data'];
    if ($response['http']===202) {
        $providerId=(string)($data['id'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_-]{1,128}$/D',$providerId)) throw new RuntimeException('Geoapify did not return a valid job identifier.');
        $q=$db->prepare("UPDATE resource_address_batch_jobs SET status='pending',provider_job_id=?,next_poll_at=UTC_TIMESTAMP()+INTERVAL 60 SECOND,message='Geoapify is processing the saved batch' WHERE id=?");
        $q->execute([$providerId,$id]);return;
    }
    if (!isset($data['results']) || !is_array($data['results'])) throw new RuntimeException('Geoapify response did not contain batch results.');
    $q=$db->prepare("UPDATE resource_address_batch_jobs SET status='received',results=?,message='Provider results saved; applying addresses' WHERE id=?");
    $q->execute([json_encode($data['results'],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE),$id]);
}
function llama_address_batch_apply(PDO $db,array $job): void {
    $inputs=json_decode($job['inputs'],true,512,JSON_THROW_ON_ERROR);
    $results=json_decode($job['results'],true,512,JSON_THROW_ON_ERROR);
    $byId=[];
    foreach ($results as $item) {
        $key=(string)($item['id'] ?? '');
        if ($key==='' || isset($byId[$key])) throw new RuntimeException('Unidentified or duplicate provider result; nothing applied.');
        $byId[$key]=$item;
    }
    if (count($byId)!==count($inputs)) throw new RuntimeException('Provider result count does not match submitted coordinates.');
    foreach ($inputs as $input) if (!isset($byId[(string)$input['id']])) throw new RuntimeException('Provider result does not match submitted Resource.');
    $db->beginTransaction();
    try {
        $read=$db->prepare('SELECT * FROM resources WHERE id=? FOR UPDATE');
        $old=$db->prepare('SELECT latitude,longitude,candidate,applied_fields FROM resource_address_enrichment WHERE resource_id=? FOR UPDATE');
        $save=$db->prepare("INSERT INTO resource_address_enrichment (resource_id,latitude,longitude,status,candidate,applied_fields)
            VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE latitude=VALUES(latitude),longitude=VALUES(longitude),status=VALUES(status),candidate=VALUES(candidate),applied_fields=VALUES(applied_fields),updated_at=CURRENT_TIMESTAMP");
        $summary=json_decode((string)($job['summary'] ?? ''),true);
        $summary=is_array($summary)?$summary:['checked'=>0,'fields_saved'=>0,'rows'=>[]];
        $offset=(int)$summary['checked'];
        // Commit progress and resource writes together. A killed worker resumes
        // saved results without repurchasing or double-applying them.
        foreach (array_slice($inputs,$offset,LLAMA_ADDRESS_BATCH_APPLY_SIZE) as $input) {
            $id=(int)$input['id'];$read->execute([$id]);$r=$read->fetch(PDO::FETCH_ASSOC);
            $item=$byId[(string)$id];$raw=$item['result']['results'][0] ?? null;
            ++$summary['checked'];
            $row=['id'=>$id,'name'=>$input['name'],'before'=>[],'after'=>[],'protected'=>[],'message'=>''];
            if (!$r || !$r['is_active'] || $r['parent_place_id']!==null ||
                abs((float)$r['latitude']-(float)$input['latitude'])>0.0000001 || abs((float)$r['longitude']-(float)$input['longitude'])>0.0000001) {
                $row['message']='Resource changed location or is no longer eligible';if (count($summary['rows'])<10) $summary['rows'][]=$row;continue;
            }
            $old->execute([$id]);$history=$old->fetch(PDO::FETCH_ASSOC);
            $same=$history && abs((float)$history['latitude']-(float)$r['latitude'])<=0.0000001 && abs((float)$history['longitude']-(float)$r['longitude'])<=0.0000001;
            $candidate=$same?json_decode((string)$history['candidate'],true):[];
            $candidate=is_array($candidate)?$candidate:[];
            $applied=$same?json_decode((string)$history['applied_fields'],true):[];
            $applied=is_array($applied)?$applied:[];
            $decision=is_array($raw)?llama_address_batch_candidate($r,$raw):['fields'=>[],'reason'=>'Provider returned no usable address'];
            $changes=[];
            foreach (llama_location_address_fields() as $key=>$max) {
                $row['before'][$key]=trim((string)($r[$key] ?? ''));
                $value=$decision['fields'][$key] ?? null;
                if ($value!==null && $value!==$row['before'][$key]) $changes[$key]=$value;
            }
            if ($changes) {
                $set=implode(',',array_map(static fn($k)=>$k.'=?',array_keys($changes)));
                $write=$db->prepare('UPDATE resources SET '.$set.' WHERE id=?');
                $write->execute([...array_values($changes),$id]);
                $applied=array_replace($applied,$changes);
                $summary['fields_saved']+=count($changes);
            }
            $row['after']=array_replace($row['before'],$changes);
            $row['protected']=$decision['protected'] ?? [];
            $row['message']=$decision['reason'];
            if (count($summary['rows'])<10) $summary['rows'][]=$row;
            $candidate['geoapify_batch_v1']=['job'=>$job['provider_job_id'] ?? null,'result'=>$item,'fields'=>$decision['fields'],'changes'=>$changes,'reason'=>$decision['reason']];
            $missing=array_filter($row['after'],static fn($value)=>$value==='');
            $status=$missing?($decision['fields']?'partial':'none'):'filled';
            $save->execute([$id,$r['latitude'],$r['longitude'],$status,json_encode($candidate,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE),json_encode((object)$applied,JSON_THROW_ON_ERROR)]);
        }
        $complete=$summary['checked']>=count($inputs);
        $q=$db->prepare("UPDATE resource_address_batch_jobs SET status=?,summary=?,message=? WHERE id=?");
        $q->execute([$complete?'complete':'received',json_encode($summary,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE),
            $complete?'Batch complete. Results saved.':'Applying saved results: '.$summary['checked'].' of '.count($inputs),$job['id']]);$db->commit();
    } catch (Throwable $e) {if ($db->inTransaction()) $db->rollBack();throw $e;}
}
function llama_address_batch_run(PDO $db,string $action,?callable $transport=null,?int $limit=null,string $state='',int $batchSize=LLAMA_ADDRESS_BATCH_SIZE,bool $recoverLegacy=false): array {
    if (!llama_address_batch_ready($db)) throw new RuntimeException('Apply the batch address SQL migration first.');
    $limit ??= llama_address_batch_limit();$transport ??= 'llama_address_batch_http';
    $lock='llama-address-batch-'.substr(hash('sha256',(string)$db->query('SELECT DATABASE()')->fetchColumn()),0,32);
    $q=$db->prepare('SELECT GET_LOCK(?,0)');$q->execute([$lock]);
    if ((int)$q->fetchColumn()!==1) throw new RuntimeException('An address batch request is already running.');
    try {
        $job=llama_address_batch_current($db);
        if ($recoverLegacy) {
            if ($action==='start' || !$job || $job['status']==='complete' || llama_address_batch_scope($db,$job)!=='')
                throw new RuntimeException('No unfinished mixed-state legacy batch to recover.');
        } elseif ($state!=='' && $job && $job['status']!=='complete' && llama_address_batch_scope($db,$job)!==$state) {
            throw new RuntimeException('An unfinished batch belongs to another state or a legacy mixed-state job. Open its recovery controls before starting another batch.');
        }
        if ($action==='start' && (!$job || $job['status']==='complete')) {
            $capacity=min(LLAMA_ADDRESS_BATCH_SIZE,max(1,$batchSize),$limit*2-llama_address_batch_spent($db)-4);
            if ($capacity<1) throw new RuntimeException('Daily bulk credit limit reached. Resume after the UTC reset.');
            $select=$db->prepare('SELECT r.id,r.name,r.latitude,r.longitude,r.state_region'.llama_address_batch_eligible_sql($state).' ORDER BY r.id LIMIT '.(int)$capacity);
            $select->execute($state!==''?[$state]:[]);
            $inputs=$select->fetchAll(PDO::FETCH_ASSOC);
            if (!$inputs) return llama_address_batch_public($db,$job,$limit,$state);
            $db->beginTransaction();
            try {
                // Reserve input work plus creation; leave at least one poll credit.
                if (llama_address_batch_spent($db)+count($inputs)+4>$limit*2) throw new RuntimeException('Not enough daily bulk credits for this batch.');
                llama_address_batch_charge($db,count($inputs)+2,$limit);
                $q=$db->prepare("INSERT INTO resource_address_batch_jobs (status,inputs,message) VALUES ('submitting',?,'Submitting address batch')");
                $q->execute([json_encode($inputs,JSON_THROW_ON_ERROR)]);$id=(int)$db->lastInsertId();$db->commit();
            } catch (Throwable $e) {if ($db->inTransaction()) $db->rollBack();throw $e;}
            try {llama_address_batch_receive($db,$id,$transport(llama_address_batch_payload($inputs),null));}
            catch (Throwable $e) {
                $db->prepare("UPDATE resource_address_batch_jobs SET status='blocked',message=? WHERE id=?")->execute(['Submission not confirmed; no automatic retry. Check Geoapify before retrying.',$id]);
                throw new RuntimeException('Batch submission not confirmed. No automatic retry was made.');
            }
        } elseif ($action==='poll' && $job && $job['status']==='pending') {
            $q=$db->prepare('SELECT next_poll_at<=UTC_TIMESTAMP() FROM resource_address_batch_jobs WHERE id=?');$q->execute([$job['id']]);
            if ((int)$q->fetchColumn()===1) {
                llama_address_batch_charge($db,2,$limit);
                $db->prepare('UPDATE resource_address_batch_jobs SET next_poll_at=UTC_TIMESTAMP()+INTERVAL 60 SECOND WHERE id=?')->execute([$job['id']]);
                try {llama_address_batch_receive($db,(int)$job['id'],$transport(null,$job['provider_job_id']));}
                catch (Throwable $e) {throw new RuntimeException('Could not retrieve the saved Geoapify job. Check again later; it was not resubmitted.');}
            }
        }
        $job=llama_address_batch_current($db);
        if ($job && $job['status']==='received') {llama_address_batch_apply($db,$job);$job=llama_address_batch_current($db);}
        return llama_address_batch_public($db,$job,$limit,$state);
    } finally {
        if ($db->inTransaction()) $db->rollBack();
        $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
    }
}
