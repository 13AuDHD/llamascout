<?php
declare(strict_types=1);
require_once __DIR__.'/nps-place-bulk.php';

/** Bounded source selection. Same provider identity in two park contexts
 * is one record, not two inventories. */
function llama_nps_combine_selection(array $selection,int $actor): array
{
    if (count($selection)<2 || count($selection)>3)
        throw new InvalidArgumentException('Select two or three distinct source records.');
    $job=llama_nps_bulk_new($selection,$actor);
    if (count($job['items'])!==count($selection))
        throw new InvalidArgumentException('Select two or three distinct source records.');
    return $job;
}

function llama_nps_combine_plan(PDO $cache,PDO $db,array $selection,int $actor): array
{
    $job=llama_nps_combine_selection($selection,$actor);
    $plans=[];$blockers=[];$matches=[];$owners=[];$common=null;
    foreach ($job['items'] as $item) {
        $p=llama_nps_import_plan($cache,$db,$item['park'],$item['id'],false);
        if (!hash_equals($item['hash'],$p['source']['source_hash'])) throw new RuntimeException('Source changed. Select the records again.');
        if ($p['linked']) $owners[(int)$p['linked']['id']]=$p['linked'];
        foreach ($p['blockers'] as $blocker) $blockers[]=$p['name'].': '.$blocker;
        $eligible=[];
        foreach ($p['candidates'] as $candidate) {
            $matches[$candidate['id']]=$candidate;
            if (in_array($candidate['status'],['active','featured'],true) && in_array($candidate['type'],['developed-campground','rv-park-resort','dispersed-camping'],true))
                $eligible[(int)$candidate['id']]=$candidate;
        }
        if ($p['linked']) {
            // A linked source can only stay with its current owner.
            $eligible=array_intersect_key($eligible,[(int)$p['linked']['id']=>true]);
        }
        $common=$common===null?$eligible:array_intersect_key($common,$eligible);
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
    if (count($owners)>1) $blockers[]='These records belong to different Places. No Places will be merged or moved.';
    $selectedIds=array_map(static fn($p)=>(string)$p['source']['record_id'],$plans);
    $targets=[];
    // Only an active, explicitly reviewed candidate shared by every record
    // is eligible. No N+1 report reads: require a unique destination before
    // loading the current inventory and rates.
    if (count($common??[])>1) $blockers[]='More than one existing Place matches. Reconcile the Place identities first.';
    if (count($common??[])===1 && count($owners)<=1) {
        $target=reset($common);$targetId=(int)$target['id'];
        $q=$db->prepare("SELECT source_external_id FROM place_external_sources WHERE place_id=? AND source_provider='nps' ORDER BY source_external_id LIMIT 4");
        $q->execute([$targetId]);$ids=array_map('strval',$q->fetchAll(PDO::FETCH_COLUMN));
        if (array_diff($ids,$selectedIds)) $blockers[]='Include all existing NPS source records for this Place in the selection.';
        else {
            $current=llama_place_report_current_place_answers($db,$targetId,false);
            $count=$current['campsite_count']??[];
            $target['source_ids']=$ids;
            $target['site_total_recorded']=!empty($count['recorded']);
            $target['site_total']=$target['site_total_recorded']?($count['value']??null):null;
            $target['site_total_state']=$count['state']??null;
            $target['existing_rates']=llama_pricing_document($db,['id'=>$targetId])!==llama_pricing_empty();
            $targets[$targetId]=$target;
        }
    }
    if (($matches || $owners) && !$targets && !$blockers) $blockers[]='Possible existing Place found. Review the identities before combining.';
    return ['plans'=>$plans,'blockers'=>array_values(array_unique($blockers)),'matches'=>$matches,'targets'=>$targets,
        'signature'=>hash('sha256',json_encode([array_column($plans,'signature'),$targets],JSON_THROW_ON_ERROR))];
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

/** Preserve usable descriptions as attributed section text; never silently discard
 * complementary information. Coordinates still come from the chosen primary. */
function llama_nps_combine_core(array $plans,int $primary,array $scopes): array
{
    $fields=$plans[$primary]['fields'];
    $descs=[];$labels=[];
    foreach ($plans as $plan) {
        $desc=$plan['fields']['places']['description'];
        if (!llama_nps_fill_is_empty($desc)) {
            $descs[(string)$desc]=true;
            $labels[$plan['name'].":\n".$desc]=true;
        }
    }
    $fields['places']['description']=count($descs)===1 && ($scopes[$primary]==='duplicate' || count($labels)===count($plans))
        ? array_key_first($descs) : ($labels?implode("\n\n",array_keys($labels)):null);
    foreach (['places'=>['city','state'],'place_facility_facts'=>array_keys($fields['place_facility_facts'])] as $table=>$columns) {
        foreach ($columns as $column) {
            $values=[];
            foreach ($plans as $plan) {
                $v=$plan['fields'][$table][$column];
                if (!llama_nps_fill_is_empty($v)) $values[(string)$v]=$v;
            }
            // A section reservation link is not a whole-property booking link.
            $complete=count(array_filter($plans,static fn($p)=>!llama_nps_fill_is_empty($p['fields'][$table][$column])))===count($plans);
            $fields[$table][$column]=count($values)===1 && ($column!=='reservation_url' || $scopes[$primary]==='duplicate' || $complete)
                ? reset($values):null;
        }
    }
    // Do not assemble a hybrid street address from conflicting sections.
    foreach (['official_address_1','official_address_2','official_city','official_state','official_postal_code'] as $column) {
        $values=[];
        foreach ($plans as $plan) {
            $v=$plan['fields']['place_facility_facts'][$column];
            if (!llama_nps_fill_is_empty($v)) $values[(string)$v]=true;
        }
        if (count($values)>1) {
            foreach (['official_address_1','official_address_2','official_city','official_state','official_postal_code'] as $key)
                $fields['place_facility_facts'][$key]=null;
            break;
        }
    }
    return $fields;
}

/** Fill blanks only, with one read and at most one write per table. Existing
 * coordinates, identity, curated text and provider attribution are untouched. */
function llama_nps_combine_fill_core(PDO $db,int $placeId,array $fields,string $sourceId): array
{
    $added=[];
    $fields['places']=array_intersect_key($fields['places'],array_flip(['description','city','state']));
    foreach ($fields as $table=>$values) {
        $key=$table==='places'?'id':'place_id';
        $q=$db->prepare('SELECT '.implode(',',array_keys($values)).' FROM '.$table.' WHERE '.$key.'=? FOR UPDATE');
        $q->execute([$placeId]);$row=$q->fetch(PDO::FETCH_ASSOC);
        $fill=[];
        foreach ($values as $column=>$value) {
            if (!llama_nps_fill_is_empty($value) && llama_nps_fill_is_empty($row[$column]??null)) $fill[$column]=$value;
        }
        if (!$fill) continue;
        if ($row===false) {
            if ($table==='places') throw new RuntimeException('Existing Place disappeared.');
            $insert=$fill+['source_provider'=>'National Park Service','source_external_id'=>$sourceId];
            $q=$db->prepare('INSERT INTO '.$table.' ('.$key.','.implode(',',array_keys($insert)).') VALUES ('.implode(',',array_fill(0,count($insert)+1,'?')).')');
            $q->execute(array_merge([$placeId],array_values($insert)));
        } else {
            $q=$db->prepare('UPDATE '.$table.' SET '.implode(',',array_map(static fn($c)=>$c.'=?',array_keys($fill))).' WHERE '.$key.'=?');
            $q->execute(array_merge(array_values($fill),[$placeId]));
        }
        foreach ($fill as $column=>$value) $added[$table.'.'.$column]=$value;
    }
    return $added;
}

/** One atomic property publication using the existing writers. No synthetic
 * external source ID, no fabricated Site rows, no partial-source refresh. */
function llama_nps_combine_create(PDO $cache,PDO $db,array $selection,int $actor,string $signature,string $name,int $primary,array $scopes,bool $confirmed,int $targetId=0,bool $replaceCount=false): array
{
    if (!$confirmed || $actor<1 || $db->inTransaction() || $targetId<0 || (!$targetId && (trim($name)==='' || mb_strlen(trim($name))>160)))
        throw new InvalidArgumentException('Confirm the same property and enter its name.');
    return llama_nps_bulk_with_budget($cache,$db,static function() use($cache,$db,$selection,$actor,$signature,$name,$primary,$scopes,$targetId,$replaceCount):array {
        $lock=llama_nps_publication_lock($db,0);
        try {
            $db->beginTransaction();
            // Lock the destination before opening a consistent read snapshot
            // so concurrent edits committed while waiting are visible.
            if ($targetId) {
                $q=$db->prepare('SELECT id FROM places WHERE id=? AND status IN ("active","featured") FOR UPDATE');
                $q->execute([$targetId]);
                if (!$q->fetchColumn()) throw new RuntimeException('Existing Place changed. Compare again.');
            }
            $group=llama_nps_combine_plan($cache,$db,$selection,$actor);
            if (!hash_equals($group['signature'],$signature) || $group['blockers']) throw new RuntimeException('Sources or Place matches changed. Compare again.');
            if ($targetId) {
                $target=$group['targets'][$targetId]??null;
                if (!$target) throw new InvalidArgumentException('Select the reviewed existing Place.');
            } elseif ($group['matches'] || $group['targets']) {
                throw new InvalidArgumentException('Choose the existing Place; a second Place cannot be created.');
            }
            $plans=$group['plans'];
            if (!isset($plans[$primary])) throw new InvalidArgumentException('Choose a primary source.');
            $reconciled=llama_nps_combine_reconcile($plans,$scopes);
            $p=$plans[$primary];$p['name']=trim($name);
            $p['fields']=llama_nps_combine_core($plans,$primary,$scopes);
            $placeId=$targetId?:llama_nps_insert_place($db,$p,$actor);
            $coreAdded=$targetId?llama_nps_combine_fill_core($db,$placeId,$p['fields'],$p['source']['record_id']):[];
            if (!$targetId) {
                $core=array_intersect_key($p['fields']['places'],array_flip(['description','city','state']));
                foreach (['places'=>$core,'place_facility_facts'=>$p['fields']['place_facility_facts']] as $table=>$values)
                    foreach ($values as $column=>$value) if (!llama_nps_fill_is_empty($value)) $coreAdded[$table.'.'.$column]=$value;
            }
            $link=$db->prepare('INSERT INTO place_external_sources (place_id,source_provider,source_type,source_external_id,source_url,synced_at)
                VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())');
            $photos=0;$evidence=[];
            foreach ($plans as $i=>$plan) {
                $source=$plan['source'];$url=(string)$source['source_url'];
                if (!preg_match('~^https://[^\s]+$~i',$url)) $url=null;
                if ($targetId) {
                    if ($plan['linked'] && (int)$plan['linked']['id']!==$placeId) throw new RuntimeException('Source belongs to another Place.');
                    if (!$plan['linked']) $link->execute([$placeId,'nps','campground',$source['record_id'],$url]);
                } elseif ($i!==$primary) $link->execute([$placeId,'nps','campground',$source['record_id'],$url]);
                $photos+=llama_nps_photo_append($db,$placeId,llama_nps_fill_images($source['raw']),$actor,$url);
                $evidence[]=['record_id'=>$source['record_id'],'park_code'=>$source['park_code'],'source_hash'=>$source['source_hash'],
                    'source_url'=>$url,'scope'=>$scopes[$i],'primary'=>$i===$primary];
            }
            $countUpdated=false;
            // No automatic overwrite even if an old count came from NPS.
            // The user may explicitly approve the newly reconciled count.
            if ($targetId && $replaceCount) {
                $count=$reconciled['answers']['campsite_count']??null;
                if (!$count) throw new InvalidArgumentException('The selected records do not establish a combined Site total.');
                $field=llama_report_question('campsite_count');
                $data=[];
                llama_place_report_set_path($data,(string)$field['storage'],$count['value']);
                llama_place_report_publish_data($db,$placeId,$data,['campsite_count']);
                $after=llama_place_report_current_place_answers($db,$placeId,false);
                if (empty($after['campsite_count']['recorded']) || !llama_place_report_values_equal($after['campsite_count']['value'],$count['value'],$field))
                    throw new RuntimeException('Combined Site total could not be saved.');
                $countUpdated=true;
            }
            $report=llama_nps_report_apply($db,$placeId,$actor,$p['source'],$reconciled['answers']);
            $rates=llama_nps_rates_apply($db,$placeId,$actor,$p['source'],$reconciled['rates']);
            $seasons=$reconciled['season']?llama_nps_season_apply($db,$placeId,$actor,$p['source']):0;
            $resources=llama_nps_resource_apply($db,$placeId,$actor,$p['source'],$reconciled['resources']);
            if (!$targetId && !$coreAdded && !$report['applied'] && !$photos && !$rates && !$seasons && !$resources['added'])
                throw new RuntimeException('No usable details beyond name and coordinates could be combined. Nothing was imported. Inspect the source records for missing or conflicting information.');
            admin_users_audit($db,$actor,null,'nps.place_sources_combined','Combined explicitly reviewed NPS source records.',
                ['place_id'=>$placeId,'sources'=>$evidence,'answers'=>$reconciled['answers'],'held'=>$reconciled['held'],'rates'=>$reconciled['rates'],'resources'=>$resources,
                    'core_fields_added'=>$coreAdded,'existing_place'=>$targetId>0,'count_update_approved'=>$countUpdated,'previous_site_total'=>$targetId?$target['site_total']:null]);
            $db->commit();
            require_once __DIR__.'/osm-place-boundary.php';
            $boundary=llama_osm_boundary_after_import($db,$placeId,$actor,!$targetId);
            return ['place_id'=>$placeId,'created'=>!$targetId,'osm_boundary'=>$boundary,'core_fields_added'=>count($coreAdded),'count_updated'=>$countUpdated,'answers_added'=>$report['applied'],'photos_added'=>$photos,'rates_added'=>$rates,
                'seasons_added'=>$seasons,'resources_added'=>$resources['added'],'resources_held'=>$resources['held']];
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        } finally {
            $q=$db->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lock]);
        }
    });
}
