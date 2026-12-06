<?php
declare(strict_types=1);
require_once __DIR__.'/nps-place-bulk.php';

/** Bounded source selection. Same provider identity in two park contexts
 * is one record, not two inventories. */
function llama_nps_combine_plan(PDO $cache,PDO $db,array $selection,int $actor): array
{
    $job=llama_nps_bulk_new($selection,$actor);
    if (count($job['items'])<2 || count($job['items'])>3 || count($selection)>3)
        throw new InvalidArgumentException('Select two or three distinct source records.');
    $plans=[];$blockers=[];$matches=[];
    foreach ($job['items'] as $item) {
        $p=llama_nps_import_plan($cache,$db,$item['park'],$item['id'],false);
        if (!hash_equals($item['hash'],$p['source']['source_hash'])) throw new RuntimeException('Source changed. Select the records again.');
        if ($p['linked']) $blockers[]=$p['name'].' is already linked.';
        foreach ($p['blockers'] as $blocker) $blockers[]=$p['name'].': '.$blocker;
        foreach ($p['candidates'] as $candidate) $matches[$candidate['id']]=$candidate;
        $plans[]=$p;
    }
    // Broad geographic plausibility guard, not an automatic identity match.
    $first=$plans[0]['fields']['places'];
    foreach ($plans as $p) {
        $v=$p['fields']['places'];
        if ($first['latitude']===null || $v['latitude']===null || $first['longitude']===null || $v['longitude']===null
            || abs($first['latitude']-$v['latitude'])>.025 || abs($first['longitude']-$v['longitude'])>.035)
            $blockers[]='Source locations are too far apart for this combined import.';
    }
    if ($matches) $blockers[]='Possible existing Place found. Review before creating a combined Place.';
    return ['plans'=>$plans,'blockers'=>array_values(array_unique($blockers)),'matches'=>$matches,
        'signature'=>hash('sha256',json_encode(array_column($plans,'signature'),JSON_THROW_ON_ERROR))];
}

/** scope: duplicate = overlapping inventory, tent/rv = explicitly distinct
 * sections. Mixed/unknown section types require manual reconciliation. */
function llama_nps_combine_reconcile(array $plans,array $scopes): array
{
    if (count($plans)!==count($scopes) || count($plans)<2 || count($plans)>3
        || array_diff($scopes,['duplicate','tent_site','rv_site']))
        throw new InvalidArgumentException('Choose the scope of every record.');
    $duplicates=count(array_unique($scopes))===1 && $scopes[0]==='duplicate';
    $sections=!in_array('duplicate',$scopes,true) && count(array_unique($scopes))===count($scopes);
    if (!$duplicates && !$sections) throw new InvalidArgumentException('Use overlapping records or distinct tent/RV sections; do not mix them.');
    $mapped=[];$resourceMap=[];$rateRows=[];$rateEvidence=[];$rateHeld=false;
    foreach ($plans as $i=>$p) {
        $source=$p['source'];$raw=$source['raw'];$scope=$scopes[$i];
        $meta=['source_id'=>$source['record_id'],'source_hash'=>$source['source_hash'],'source_url'=>$source['source_url'],'scope'=>$scope];
        foreach (llama_nps_report_candidates($raw) as $key=>$item) $mapped[$key][$i]=$item+['source'=>$meta];
        foreach (llama_nps_resource_candidates($raw) as $key=>$item) $resourceMap[$key][$i]=$item+['source_url'=>$source['source_url'],'source'=>$meta];
        $r=llama_nps_rate_plan($raw);
        $rateEvidence[]=$meta+['fees'=>$r['entries']];
        if ($r['held']) $rateHeld=true;
        foreach ($r['rows'] as $row) {
            if ($sections) {
                if ($row['match'] && ($row['match']['site_type']??'')!==$scope) { $rateHeld=true;continue; }
                $row['match']=['site_type'=>$scope];
                $row['name']=$scope==='tent_site'?'Tent Sites':'RV Sites';
                $row['identity']=$scope.':'.$row['unit'];
            }
            $key=$row['identity'];
            if (isset($rateRows[$key]) && $rateRows[$key]['price']!==$row['price']) $rateHeld=true;
            $rateRows[$key] ??= $row+['source_url'=>$source['source_url']];
        }
    }
    foreach ($rateRows as $row) if ($row['match'] && isset($rateRows['all:'.$row['unit']])) $rateHeld=true;
    $answers=[];$held=[];$resources=[];
    foreach ($mapped as $key=>$items) {
        $first=reset($items);
        if ($key==='campsite_count' && $sections) {
            if (count($items)!==count($plans)) { $held[]=$key;continue; }
            $sum=array_sum(array_map(static fn($v)=>(int)$v['value'],$items));
            $field=llama_report_question($key);
            try { $parsed=llama_place_report_parse_answer($field,(string)$sum); }
            catch (InvalidArgumentException) { $held[]=$key;continue; }
            if ($parsed['state']!=='answered') { $held[]=$key;continue; }
            $answers[$key]=array_replace($first,['input'=>(string)$sum,'value'=>$parsed['value'],'path'=>'combined non-overlapping campsite totals','evidence'=>array_values($items)]);
            continue;
        }
        // Section rules and hours do not imply whole-property rules. Keep
        // them only if every section explicitly agrees. For shared amenities,
        // also require agreement when reported; no inference from a No alone.
        $values=array_unique(array_map(static fn($v)=>json_encode($v['value'],JSON_THROW_ON_ERROR),$items));
        if (count($values)!==1 || ($sections && count($items)!==count($plans)
            && (!str_starts_with($key,'amenity_') || in_array($first['input'],['0','no'],true)))) {
            $held[]=$key;continue;
        }
        $answers[$key]=$first;
        $answers[$key]['sources']=array_values(array_column($items,'source'));
        if (isset($resourceMap[$key])) {
            $resources[$key]=reset($resourceMap[$key]);
        }
    }
    // No season publication from a partial source; only identical full
    // schedules may define the whole Place. Keep the source evidence intact.
    $seasons=array_map(static fn($p)=>llama_nps_season_candidate($p['source']['raw']),$plans);
    $season=$seasons[0];
    foreach ($seasons as $s) if ($s!==$season) $season=null;
    return ['answers'=>$answers,'resources'=>$resources,'rates'=>['rows'=>$rateHeld?[]:array_values($rateRows),'entries'=>$rateEvidence,'held'=>$rateHeld],
        'season'=>$season,'held'=>$held,'scopes'=>$scopes];
}

/** One atomic property publication using the existing writers. No synthetic
 * external source ID, no fabricated Site rows, no partial-source refresh. */
function llama_nps_combine_create(PDO $cache,PDO $db,array $selection,int $actor,string $signature,string $name,int $primary,array $scopes,bool $confirmed): array
{
    if (!$confirmed || $actor<1 || $db->inTransaction() || trim($name)==='' || mb_strlen(trim($name))>160)
        throw new InvalidArgumentException('Confirm the same property and enter its name.');
    return llama_nps_bulk_with_budget($cache,$db,static function() use($cache,$db,$selection,$actor,$signature,$name,$primary,$scopes):array {
        $lock=llama_nps_publication_lock($db,0);
        try {
            $db->beginTransaction();
            $group=llama_nps_combine_plan($cache,$db,$selection,$actor);
            if (!hash_equals($group['signature'],$signature) || $group['blockers']) throw new RuntimeException('Sources or Place matches changed. Compare again.');
            $plans=$group['plans'];
            if (!isset($plans[$primary])) throw new InvalidArgumentException('Choose a primary source.');
            $reconciled=llama_nps_combine_reconcile($plans,$scopes);
            $p=$plans[$primary];$p['name']=trim($name);
            // A section description is not the description of the whole
            // property. Use it only for overlapping records or exact agreement.
            $descs=array_unique(array_map(static fn($x)=>(string)$x['fields']['places']['description'],$plans));
            if ($scopes[$primary]!=='duplicate' && count($descs)>1) $p['fields']['places']['description']=null;
            $placeId=llama_nps_insert_place($db,$p,$actor);
            $link=$db->prepare('INSERT INTO place_external_sources (place_id,source_provider,source_type,source_external_id,source_url,synced_at)
                VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())');
            $photos=0;$evidence=[];
            foreach ($plans as $i=>$plan) {
                $source=$plan['source'];$url=(string)$source['source_url'];
                if (!preg_match('~^https://[^\s]+$~i',$url)) $url=null;
                if ($i!==$primary) $link->execute([$placeId,'nps','campground',$source['record_id'],$url]);
                $photos+=llama_nps_photo_append($db,$placeId,llama_nps_fill_images($source['raw']),$actor,$url);
                $evidence[]=['record_id'=>$source['record_id'],'park_code'=>$source['park_code'],'source_hash'=>$source['source_hash'],
                    'source_url'=>$url,'scope'=>$scopes[$i],'primary'=>$i===$primary];
            }
            $report=llama_nps_report_apply($db,$placeId,$actor,$p['source'],$reconciled['answers']);
            $rates=llama_nps_rates_apply($db,$placeId,$actor,$p['source'],$reconciled['rates']);
            $seasons=$reconciled['season']?llama_nps_season_apply($db,$placeId,$actor,$p['source']):0;
            $resources=llama_nps_resource_apply($db,$placeId,$actor,$p['source'],$reconciled['resources']);
            admin_users_audit($db,$actor,null,'nps.place_sources_combined','Combined explicitly reviewed NPS source records.',
                ['place_id'=>$placeId,'sources'=>$evidence,'answers'=>$reconciled['answers'],'held'=>$reconciled['held'],'rates'=>$reconciled['rates'],'resources'=>$resources]);
            $db->commit();
            return ['place_id'=>$placeId,'created'=>true,'answers_added'=>$report['applied'],'photos_added'=>$photos,'rates_added'=>$rates,
                'seasons_added'=>$seasons,'resources_added'=>$resources['added'],'resources_held'=>$resources['held']];
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        } finally {
            $q=$db->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lock]);
        }
    });
}
