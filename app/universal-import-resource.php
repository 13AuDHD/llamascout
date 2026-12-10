<?php
declare(strict_types=1);
require_once __DIR__.'/universal-import-place.php';
require_once __DIR__.'/nps-resource-import.php';

/** Resource identities are reviewed explicitly; aggregate amenity counts,
 * shared Place facts and Areas never become physical Resources here. */
function llama_import_resource_identity(array $workspace,string $ref,int $parentId,string $type,array $services,string $url): array
{
    if (!preg_match('/^([a-f0-9]{64}):(0|[1-9][0-9]{0,3})$/D',$ref,$m) || $parentId<0) {
        throw new InvalidArgumentException('Select a saved Resource and destination.');
    }
    $preview=$workspace['sources'][$m[1]]??null;$row=$preview['rows'][(int)$m[2]]??null;
    if (!$row || ($row['kind']??'')!=='resource') throw new InvalidArgumentException('Choose an individually identified Resource, not an Area or a Place amenity.');
    $c=llama_import_review_candidate($row);$name=trim($c['name']);
    if ($name==='' || mb_strlen($name)>160 || !isset(llama_resource_types()[$type])) throw new InvalidArgumentException('A valid Resource name and reviewed type are required.');
    if (in_array('Conflicting Parent Place names held for review.',$c['warnings'],true)
        || in_array('Conflicting Resource type evidence.',$c['warnings'],true)
        || in_array('Incomplete, invalid or conflicting coordinate pair held.',$c['warnings'],true)) {
        throw new InvalidArgumentException('Resolve conflicting source identity or coordinates before creating this Resource.');
    }
    foreach ($row['text_conflicts']??[] as $key=>$observations) {
        if (in_array($key,['resource_type','latitude','longitude'],true)) throw new InvalidArgumentException('Conflicting source identity requires review.');
    }
    if ($c['resource'] && $c['resource']['type']!==$type) throw new InvalidArgumentException('Selected type conflicts with the source type. Resolve it first.');
    if (!$services || count($services)>20) throw new InvalidArgumentException('Select the documented services.');
    $serviceRows=[];
    foreach ($services as $service) {
        if (!is_string($service) || !isset(llama_resource_service_types()[$service]) || isset($serviceRows[$service])) {
            throw new InvalidArgumentException('Invalid or repeated service selection.');
        }
        $serviceRows[$service]=['enabled'=>'1','status'=>'unknown','fee_status'=>'unknown'];
    }
    if (!empty($c['resource']['service']) && !isset($serviceRows[$c['resource']['service']])) {
        throw new InvalidArgumentException('Include the explicit service identified by the source.');
    }
    ksort($serviceRows);
    if (!$parentId && ($c['parent']!=='' || !$c['coordinates'])) throw new InvalidArgumentException('A standalone Resource needs verified coordinates and no stated Parent Place.');
    $url=trim($url);
    if (strlen($url)>1000) throw new InvalidArgumentException('Source URL exceeds the supported length.');
    llama_import_source_url($url);
    $id=hash('sha256',serialize([$url,$parentId,mb_strtolower($name)]));
    $input=['name'=>$name,'parent_place_id'=>$parentId,'resource_type'=>$type,
        'coordinates'=>$c['coordinates']?implode(', ',$c['coordinates']):'',
        'marker_service_type'=>$c['resource']['service']??array_key_first($serviceRows),
        'services'=>$serviceRows,'status'=>'unknown','hours_mode'=>'unknown','access_policy'=>'unknown',
        'source_provider'=>'Universal Importer','source_external_id'=>$id,'source_url'=>$url];
    return ['ref'=>$ref,'input'=>$input,'candidate'=>$c,'row'=>$row,'source_hash'=>$preview['sha256'],'source_label'=>$preview['label']];
}

function llama_import_resource_preview(PDO $db,array $workspace,string $ref,int $parentId,string $type,array $services,string $url): array
{
    $plan=llama_import_resource_identity($workspace,$ref,$parentId,$type,$services,$url);
    if (!admin_resources_tables_ready($db) || !llama_resource_parent_place_ready($db)) throw new RuntimeException('Resource storage is unavailable.');
    $parent=null;$c=$plan['candidate'];$input=$plan['input'];
    if ($parentId) {
        $q=$db->prepare('SELECT id,name,status,latitude,longitude FROM places WHERE id=?');$q->execute([$parentId]);$parent=$q->fetch(PDO::FETCH_ASSOC);
        if (!$parent || !in_array($parent['status'],['active','featured'],true)) throw new InvalidArgumentException('Select an active Parent Place.');
        if ($c['parent']!=='' && strcasecmp($c['parent'],$parent['name'])!==0) throw new InvalidArgumentException('Source Parent Place differs from selected Place.');
        if (!$c['coordinates'] && !llama_nps_resource_storage_ready($db)) throw new RuntimeException('Unmapped linked Resource storage is unavailable.');
    }
    $q=$db->prepare("SELECT id,name,parent_place_id,is_active FROM resources WHERE source_provider='Universal Importer' AND source_external_id=? LIMIT 1");
    $q->execute([$input['source_external_id']]);$linked=$q->fetch(PDO::FETCH_ASSOC)?:null;
    $blockers=[];$candidates=[];
    // Include archived records and Resources attached to other Places.
    $parts=['(r.name=? AND COALESCE(r.parent_place_id,0)=?)'];$params=[$input['name'],$parentId];
    $serviceIds=array_keys($input['services']);
    $relevant='(r.resource_type=? OR EXISTS(SELECT 1 FROM resource_services s WHERE s.resource_id=r.id AND s.service_type IN ('.implode(',',array_fill(0,count($serviceIds),'?')).')))';
    if ($parentId) {
        $parts[]='(r.parent_place_id=? AND '.$relevant.')';
        array_push($params,$parentId,$type,...$serviceIds);
    }
    // Use the existing Place boundary/nearby reconciliation scan for
    // unlinked mapped Resources, even when the new source has no GPS.
    if ($parentId) {
        $map=llama_research_resource_map_candidates($db,$parentId);
        if (!$map['complete']) $blockers[]='Nearby Resource scan incomplete. Reconcile manually.';
        foreach ($map['rows'] as $row) {
            if ($row['resource_type']===$type || in_array($row['service_type'],$serviceIds,true) || strcasecmp($row['name'],$input['name'])===0) {
                $candidates[(int)$row['id']]=array_intersect_key($row,array_fill_keys(['id','name','resource_type','parent_place_id','latitude','longitude','is_active'],true));
            }
        }
    }
    $coords=$c['coordinates'];
    if ($coords) {
        $lat=$coords['latitude'];$lon=$coords['longitude'];
        $span=min(1.0,.01/max(.01,cos(deg2rad($lat))));
        $west=$lon-$span;$east=$lon+$span;$lng='r.longitude BETWEEN ? AND ?';
        if ($west < -180) {$west+=360;$lng='(r.longitude>=? OR r.longitude<=?)';}
        elseif ($east > 180) {$east-=360;$lng='(r.longitude>=? OR r.longitude<=?)';}
        $parts[]='(r.latitude BETWEEN ? AND ? AND '.$lng.' AND (r.name=? OR '.$relevant.'))';
        array_push($params,max(-90,$lat-.01),min(90,$lat+.01),$west,$east,$input['name'],$type,...$serviceIds);
    }
    $q=$db->prepare('SELECT r.id,r.name,r.resource_type,r.parent_place_id,r.latitude,r.longitude,r.is_active FROM resources r WHERE '.implode(' OR ',$parts).' ORDER BY r.id LIMIT 51');
    $q->execute($params);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) $candidates[(int)$row['id']]=$row;
    ksort($candidates);$candidates=array_values($candidates);
    if (count($candidates)>50) $blockers[]='Too many possible Resources. Reconcile manually.';
    foreach ($candidates as $row) {
        if (strcasecmp($row['name'],$input['name'])===0 && (int)$row['parent_place_id']===$parentId) {
            $blockers[]='A Resource with this name already exists in the destination. Review the existing record.';break;
        }
    }
    $plan+=['parent'=>$parent,'linked'=>$linked,'candidates'=>array_slice($candidates,0,51),'blockers'=>$blockers];
    $plan['signature']=hash('sha256',serialize($plan));
    return $plan;
}

function llama_import_resource_create(PDO $db,array $workspace,int $actor,string $ref,int $parentId,string $type,array $services,string $url,string $signature,bool $confirmed,bool $distinct): array
{
    if ($actor<1 || !$confirmed || $db->inTransaction() || !preg_match('/^[a-f0-9]{64}$/D',$signature)) throw new InvalidArgumentException('Confirm the reviewed Resource.');
    $lock=llama_nps_publication_lock($db,0);
    try {
        $db->beginTransaction();
        if ($parentId) {
            $q=$db->prepare('SELECT id FROM places WHERE id=? FOR UPDATE');$q->execute([$parentId]);
            if (!$q->fetchColumn()) throw new InvalidArgumentException('Parent Place not found.');
        }
        $plan=llama_import_resource_preview($db,$workspace,$ref,$parentId,$type,$services,$url);
        if ($plan['linked']) {
            $db->commit();return ['resource_id'=>(int)$plan['linked']['id'],'created'=>false];
        }
        if (!hash_equals($plan['signature'],$signature)) throw new InvalidArgumentException('Source or possible matches changed. Review again.');
        if ($plan['blockers']) throw new InvalidArgumentException(implode(' ',$plan['blockers']));
        if ($plan['candidates'] && !$distinct) throw new InvalidArgumentException('Confirm that this is distinct from every possible match.');
        $id=admin_resource_save($db,$actor,0,$plan['input'],true);
        $q=$db->prepare('SELECT name,resource_type,parent_place_id,latitude,longitude,source_external_id FROM resources WHERE id=?');$q->execute([$id]);$after=$q->fetch(PDO::FETCH_ASSOC);
        $coords=$plan['candidate']['coordinates'];
        if (!$after || $after['name']!==$plan['input']['name'] || $after['resource_type']!==$type || (int)$after['parent_place_id']!==$parentId
            || $after['source_external_id']!==$plan['input']['source_external_id']
            || ($coords ? (!is_numeric($after['latitude']) || !is_numeric($after['longitude'])
                || abs((float)$after['latitude']-$coords['latitude'])>.0000001 || abs((float)$after['longitude']-$coords['longitude'])>.0000001)
                : ($after['latitude']!==null || $after['longitude']!==null))) throw new RuntimeException('Resource identity verification failed.');
        $q=$db->prepare('SELECT service_type FROM resource_services WHERE resource_id=? AND is_active=1 ORDER BY service_type');$q->execute([$id]);$actual=$q->fetchAll(PDO::FETCH_COLUMN);
        $expected=array_keys($plan['input']['services']);sort($actual);sort($expected);
        if ($actual!==$expected) throw new RuntimeException('Resource service verification failed.');
        $evidence=['source_label'=>$plan['source_label'],'source_hash'=>$plan['source_hash'],'source_url'=>$url,
            'record'=>$plan['row'],'type'=>$type,'services'=>$expected,'possible_match_ids'=>array_column($plan['candidates'],'id')];
        if (strlen(json_encode($evidence,JSON_THROW_ON_ERROR))>45000) throw new InvalidArgumentException('Source evidence exceeds audit limit. Inspect a smaller source.');
        admin_users_audit($db,$actor,null,'universal_import.resource_created','Created reviewed source-backed Resource.',
            ['resource_id'=>$id,'place_id'=>$parentId?:null,'evidence'=>$evidence]);
        $db->commit();return ['resource_id'=>$id,'created'=>true];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();throw $e;
    } finally {
        $q=$db->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lock]);
    }
}
