<?php
declare(strict_types=1);

require_once __DIR__.'/site-creation-guard.php';
require_once __DIR__.'/admin-users.php';

/** Explicit official identifiers and bounded numeric ranges, never totals alone. */
function llama_site_inventory_label(string $label): string
{
    $key=llama_ridb_site_candidate_label($label);
    // Treat A01/A1 as possible collisions, not a license to merge.
    return preg_replace('/^([a-z]+)\s*0*(\d+)$/D','$1'.' $2',$key) ?? $key;
}

/** Expand only an explicitly entered numeric range; preserve zero padding. */
function llama_site_inventory_expand(string $label): array
{
    if (!preg_match('/^(\d{1,6})\s*[-–]\s*(\d{1,6})$/uD',$label,$m)) return [$label];
    $first=(int)$m[1];$last=(int)$m[2];
    if ($first<1 || $last<$first || $last-$first>=100)
        throw new InvalidArgumentException('Enter an ascending published range of at most 100 Sites.');
    $padded=(strlen($m[1])>1 && $m[1][0]==='0') || (strlen($m[2])>1 && $m[2][0]==='0');
    if ($padded && strlen($m[1])!==strlen($m[2]))
        throw new InvalidArgumentException('Use consistent zero padding in the Site range.');
    return array_map(static fn(int $n): string=>$padded?str_pad((string)$n,strlen($m[1]),'0',STR_PAD_LEFT):(string)$n,range($first,$last));
}

function llama_site_inventory_parse(string $rv,string $tent,string $url,string $unspecified=''): array
{
    $url=trim($url);
    $parts=parse_url($url);
    if (strlen($url)>1024 || !filter_var($url,FILTER_VALIDATE_URL) || strtolower((string)($parts['scheme']??''))!=='https'
        || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']))
        throw new InvalidArgumentException('Enter the HTTPS address of the official inventory or map.');
    if (strlen($rv)+strlen($tent)+strlen($unspecified)>12000) throw new InvalidArgumentException('Site list is too long.');
    $rows=[];$seen=[];
    foreach ([['rv_site',$rv],['tent_site',$tent],[null,$unspecified]] as [$type,$list]) {
        foreach (preg_split('/[\r\n,]+/',$list)?:[] as $raw) {
            $label=trim($raw);
            if ($label==='') continue;
            foreach (llama_site_inventory_expand($label) as $code) {
                if (strlen($code)>64 || !preg_match('/^[\p{L}\p{N}][\p{L}\p{N} ._-]*$/uD',$code)
                    || preg_match('/\d\s*-\s*(?:[A-Za-z]*\s*)?\d/u',$code))
                    throw new InvalidArgumentException('Enter individual Site identifiers or an explicit numeric range: '.$label);
                $key=llama_site_inventory_label($code);
                if ($key==='' || isset($seen[$key])) throw new InvalidArgumentException('Repeated or ambiguous Site identifier: '.$code);
                $seen[$key]=true;
                $rows[]=['code'=>$code,'type'=>$type,'key'=>$key];
                if (count($rows)>100) throw new InvalidArgumentException('Review at most 100 Sites per import.');
            }
        }
    }
    if (!$rows) throw new InvalidArgumentException('Enter at least one published Site identifier.');
    return ['url'=>$url,'rows'=>$rows];
}

/** Read existing active AND archived canonical identities once per request. */
function llama_site_inventory_plan(PDO $db,int $placeId,string $rv,string $tent,string $url,string $unspecified=''): array
{
    $plan=llama_site_inventory_parse($rv,$tent,$url,$unspecified);
    $q=$db->prepare('SELECT id,name,status FROM places WHERE id=?');
    $q->execute([$placeId]);$place=$q->fetch(PDO::FETCH_ASSOC);
    if (!$place || !in_array($place['status'],['active','featured'],true))
        throw new InvalidArgumentException('Select an active Place.');
    $metadata=llama_ridb_site_loop_storage_ready($db)?',ridb_source_site_label':'';
    $q=$db->prepare('SELECT id,site_code,site_name,is_active,source_provider,source_external_id'.$metadata.
        ' FROM place_campsites WHERE place_id=? ORDER BY id LIMIT 2001'.($db->inTransaction()?' FOR UPDATE':''));
    $q->execute([$placeId]);$existing=$q->fetchAll(PDO::FETCH_ASSOC);
    if (count($existing)>2000) throw new RuntimeException('Too many existing Sites for a bounded inventory review.');
    $index=[];
    foreach ($existing as $site) {
        foreach ([$site['site_code'],$site['site_name'],$site['ridb_source_site_label']??null] as $value) {
            $key=llama_site_inventory_label((string)$value);
            if ($key!=='') $index[$key][(int)$site['id']]=$site;
        }
    }
    foreach ($plan['rows'] as &$row) {
        $row['matches']=array_values($index[$row['key']]??[]);
    }
    unset($row);
    $plan['signature']=hash('sha256',json_encode([$place,$plan],JSON_THROW_ON_ERROR));
    return $plan;
}

/** Canonical Site records, nullable coordinates, official source facts, one audit.
 * Never update a possible match or claim that a map was machine-verified. */
function llama_site_inventory_import(PDO $db,int $placeId,int $actor,string $rv,string $tent,string $url,string $signature,bool $confirmed,string $unspecified=''): array
{
    if (!$confirmed || $actor<1 || $db->inTransaction()) throw new InvalidArgumentException('Confirm the reviewed official Site inventory.');
    $db->beginTransaction();
    try {
        llama_site_creation_lock($db,$placeId);
        $plan=llama_site_inventory_plan($db,$placeId,$rv,$tent,$url,$unspecified);
        if (!hash_equals($plan['signature'],$signature)) throw new RuntimeException('Site inventory changed. Review again.');
        $result=llama_site_inventory_apply($db,$placeId,$actor,$plan,'Official website');
        $db->commit();
        return ['added'=>count($result['added']),'held'=>count($result['held'])];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}


/** Apply a reviewed canonical inventory plan inside the caller's transaction.
 * Universal imports are attributed separately from official agency data. */
function llama_site_inventory_apply(PDO $db,int $placeId,int $actor,array $plan,string $provider,array $coordinates=[]): array
{
    if (!$db->inTransaction() || $actor<1 || !in_array($provider,['Official website','Universal Importer'],true)) throw new InvalidArgumentException('Locked Site inventory transaction required.');
        $q=$db->prepare('INSERT INTO place_campsites (place_id,site_code,site_name,raw_site_type,site_type,latitude,longitude,source_provider,source_external_id,is_active)
            VALUES (?,?,?,?,?,?,?,?,?,1)');
        // New dispersed inventory has no installed hookups by default. Keep these
        // as imported baseline facts, not authoritative Scout/Admin overrides.
        $type=$db->prepare('SELECT type FROM places WHERE id=?');
        $type->execute([$placeId]);
        $dispersed=$type->fetchColumn()==='dispersed-camping';
        $facts=$db->prepare($dispersed
            ? "INSERT INTO place_campsite_facts (campsite_id,source_provider,source_external_id,source_url,electric_hookup,water_hookup,sewer_hookup) VALUES (?,?,?,?,0,0,0)"
            : 'INSERT INTO place_campsite_facts (campsite_id,source_provider,source_external_id,source_url) VALUES (?,?,?,?)');
        $added=[];$held=[];
        foreach ($plan['rows'] as $row) {
            if ($row['matches']) {
                $held[]=['code'=>$row['code'],'existing_ids'=>array_column($row['matches'],'id')];
                continue;
            }
            $externalId=($provider==='Official website'?'official-map:':'universal-map:').hash('sha256',$placeId.'|'.$row['key']);
            $lat=null;$lon=null;
            if (isset($coordinates[$row['code']])) {
                $point=$coordinates[$row['code']];
                if (!is_array($point)||!isset($point['latitude'],$point['longitude'])||!is_numeric($point['latitude'])||!is_numeric($point['longitude']))
                    throw new InvalidArgumentException('Invalid reviewed Site coordinate.');
                $lat=(float)$point['latitude'];$lon=(float)$point['longitude'];
                if (!is_finite($lat)||!is_finite($lon)||abs($lat)>90||abs($lon)>180||($lat===0.0&&$lon===0.0))
                    throw new InvalidArgumentException('Invalid reviewed Site coordinate.');
            }
            $q->execute([$placeId,$row['code'],$row['code'],match($row['type']){'rv_site'=>'RV Site','tent_site'=>'Tent Site',default=>null},$row['type'],$lat,$lon,$provider,$externalId]);
            $siteId=(int)$db->lastInsertId();
            if ($siteId<1) throw new RuntimeException('Site creation failed.');
            $facts->execute([$siteId,$provider,$externalId,$plan['url']]);
            $added[]=['id'=>$siteId,'code'=>$row['code'],'type'=>$row['type'],'source_external_id'=>$externalId];
        }
        if ($added) admin_users_audit($db,$actor,null,'place.site_inventory_imported','Imported Admin-reviewed official Site identifiers.',
            ['place_id'=>$placeId,'source_url'=>$plan['url'],'sites'=>$added,'held'=>$held]);

    return ['added'=>$added,'held'=>$held];
}
