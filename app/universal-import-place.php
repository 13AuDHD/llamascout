<?php
declare(strict_types=1);
require_once __DIR__.'/universal-import-answers.php';
require_once __DIR__.'/universal-import-source.php';
require_once __DIR__.'/nps-place-import.php';

/** Explicit source record identity, not an inferred address or coordinates.
 * Source link keys are local deterministic identifiers, not agency IDs. */
function llama_import_place_identity(array $workspace,string $ref,string $type,string $url): array
{
    $sources=llama_import_answer_sources($workspace,[$ref]);
    $source=reset($sources);$c=$source['candidate'];
    if ($c['kind']!=='place') throw new InvalidArgumentException('Select a Place record, not a Site or Resource.');
    $name=trim($c['name']);
    if ($name==='' || mb_strlen($name)>200 || !$c['coordinates']) {
        throw new InvalidArgumentException('A verified Place name and complete source coordinate pair are required.');
    }
    if (!isset(llama_place_report_place_types()[$type])) throw new InvalidArgumentException('Choose the verified Place type.');
    $url=trim($url);
    if (strlen($url)>1000) throw new InvalidArgumentException('Source URL exceeds the supported length.');
    // Validation only; no additional request. Preserve the original URL,
    // including ArcGIS layer URLs, instead of storing a generated query.
    llama_import_source_url($url);
    $lat=$c['coordinates']['latitude'];$lon=$c['coordinates']['longitude'];
    $state=$c['answers']['state']['value']??null;
    if (!is_string($state) || !in_array($state,llama_place_report_states(),true)) $state=null;
    $city=$c['answers']['city']['value']??null;
    if (!is_string($city) || mb_strlen($city)>100) $city=null;
    // Different campground names within the same directory are distinct
    // source keys. A later source edit does not create a second link.
    $id=hash('sha256',serialize([$url,mb_strtolower($name)]));
    return ['name'=>$name,'placeType'=>$type,'source'=>['record_id'=>$id,'source_url'=>$url,'source_hash'=>$source['hash']],
        'fields'=>['places'=>['description'=>!empty($source['row']['state_park_description'])?mb_strcut(trim((string)$source['row']['state_park_description']),0,1000):null,'latitude'=>$lat,'longitude'=>$lon,
            'public_latitude'=>round($lat,1),'public_longitude'=>round($lon,1),'city'=>$city,'state'=>$state]],
        'candidate'=>$c,'original'=>$source,'ref'=>$ref];
}

function llama_import_place_preview(PDO $db,array $workspace,string $ref,string $type,string $url): array
{
    $plan=llama_import_place_identity($workspace,$ref,$type,$url);
    $p=$plan['fields']['places'];$lat=$p['latitude'];$lon=$p['longitude'];
    $link=$db->prepare("SELECT p.id,p.name,p.status FROM place_external_sources s JOIN places p ON p.id=s.place_id
        WHERE s.source_provider='universal' AND s.source_external_id=? LIMIT 1");
    $link->execute([$plan['source']['record_id']]);$linked=$link->fetch(PDO::FETCH_ASSOC)?:null;
    // Include inactive/archived Places. A nearby Place is not necessarily
    // a duplicate; an exact source link is never re-created or reactivated.
    $span=min(2.0,.025/max(.0125,cos(deg2rad($lat))));
    $west=$lon-$span;$east=$lon+$span;$clause='longitude BETWEEN ? AND ?';
    if ($west < -180) {$west+=360;$clause='(longitude>=? OR longitude<=?)';}
    elseif ($east > 180) {$east-=360;$clause='(longitude>=? OR longitude<=?)';}
    $q=$db->prepare('SELECT id,name,type,status,city,state,latitude,longitude FROM places
        WHERE name=? OR (latitude BETWEEN ? AND ? AND '.$clause.') ORDER BY id LIMIT 51');
    $q->execute([$plan['name'],max(-90,$lat-.025),min(90,$lat+.025),$west,$east]);
    $candidates=$q->fetchAll(PDO::FETCH_ASSOC);
    $blockers=[];
    if (count($candidates)>50) $blockers[]='Too many possible matches. Reconcile manually.';
    foreach ($candidates as $row) {
        if (strcasecmp($row['name'],$plan['name'])!==0 || !is_numeric($row['latitude']) || !is_numeric($row['longitude'])) continue;
        $delta=abs((float)$row['longitude']-$lon);
        if (abs((float)$row['latitude']-$lat)<.001 && min($delta,360-$delta)<.001) {
            $blockers[]='Existing Place has the same name and nearly identical coordinates. Use existing Place review.';
            break;
        }
    }
    $plan+=compact('linked','candidates','blockers');
    $plan['signature']=hash('sha256',serialize($plan));
    return $plan;
}

function llama_import_place_create(PDO $db,array $workspace,int $actor,string $ref,string $type,string $url,string $signature,bool $confirmed,bool $distinct): array
{
    if ($actor<1 || !$confirmed || $db->inTransaction() || !preg_match('/^[a-f0-9]{64}$/D',$signature)) throw new InvalidArgumentException('Confirm the reviewed Place before creating it.');
    // Same lock as NPS and public-lands creation; recheck the snapshot under
    // lock. Other unrelated creation paths still rely on normal unique keys.
    $lock=llama_nps_publication_lock($db,0);
    try {
        $db->beginTransaction();
        $plan=llama_import_place_preview($db,$workspace,$ref,$type,$url);
        if ($plan['linked']) {
            $db->commit();
            return ['place_id'=>(int)$plan['linked']['id'],'created'=>false];
        }
        if (!hash_equals($plan['signature'],$signature)) throw new InvalidArgumentException('Source or possible matches changed. Review again.');
        if ($plan['blockers']) throw new InvalidArgumentException(implode(' ',$plan['blockers']));
        if ($plan['candidates'] && !$distinct) throw new InvalidArgumentException('Review all possible matches and confirm this is a distinct Place.');
        $placeId=llama_reviewed_external_place_insert($db,$plan,$actor,'universal','Universal Importer');
        $q=$db->prepare('SELECT name,type,latitude,longitude FROM places WHERE id=?');$q->execute([$placeId]);$after=$q->fetch(PDO::FETCH_ASSOC);
        $p=$plan['fields']['places'];
        if (!$after || $after['name']!==$plan['name'] || $after['type']!==$type
            || abs((float)$after['latitude']-$p['latitude'])>.0000001
            || abs((float)$after['longitude']-$p['longitude'])>.0000001) throw new RuntimeException('New Place identity verification failed.');
        admin_users_audit($db,$actor,null,'universal_import.place_created','Created a reviewed external Place.',
            ['place_id'=>$placeId,'source_id'=>$plan['source']['record_id'],'source_url'=>$plan['source']['source_url'],
                'source_hash'=>$plan['source']['source_hash'],'source_label'=>$plan['original']['label'],
                'record'=>$plan['original']['row']['location'],'identity'=>['name'=>$plan['name'],'type'=>$type,'coordinates'=>$plan['candidate']['coordinates']],
                'source_identity_evidence'=>array_intersect_key($plan['candidate']['answers'],array_fill_keys(['name','type','latitude','longitude','city','state'],true)),
                'possible_match_ids'=>array_column($plan['candidates'],'id')]);
        $db->commit();
        require_once __DIR__.'/osm-place-boundary.php';
        $boundary=llama_osm_boundary_after_import($db,$placeId,$actor,true);
        return ['place_id'=>$placeId,'created'=>true,'osm_boundary'=>$boundary];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    } finally {
        $q=$db->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lock]);
    }
}
