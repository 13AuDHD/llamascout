<?php
declare(strict_types=1);
require_once __DIR__ . '/research-scout-rates-ai.php';
require_once __DIR__ . '/research-scout-reviews.php';
require_once __DIR__ . '/research-scout-apply-place.php';

/** Hash the complete saved structured proposal; audit aliases do not determine identity. */
function llama_research_rates_review_proposals(array $result): array
{
    $items=$result['rate_closure_proposals']??null;
    if (!is_array($items) || !array_is_list($items) || count($items)>120) throw new RuntimeException('Invalid rate proposals.');
    $rows=[];
    foreach ($items as $item) {
        if (!is_array($item) || !is_string($item['source_label']??null)) throw new RuntimeException('Invalid rate proposal.');
        foreach (llama_research_rates_ai_schema() as $key=>$rule) {
            $v=$item[$key]??null;
            if (($rule['type']==='integer'?!is_int($v):!is_string($v))
                || (isset($rule['enum']) && !in_array($v,$rule['enum'],true))) throw new RuntimeException('Invalid rate proposal field.');
        }
        if (isset($item['source_url']) && !llama_research_pilot_web_url($item['source_url'])) throw new RuntimeException('Invalid rate source URL.');
        $snapshot=$item; ksort($snapshot);
        $hash=hash('sha256',json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
        if (isset($rows[$hash])) throw new RuntimeException('Duplicate rate proposal.');
        $rows[$hash]=$item+['key'=>$item['kind']];
    }
    return $rows;
}

/** Only exact, unqualified Site categories have a canonical match. */
function llama_research_rates_category(array $item): ?string
{
    $target=strtolower(trim($item['target']));
    if ($item['scope']==='whole_place' && in_array($target,['','all sites','all campsites','campground','entire campground','each campsite','each site'],true)) return '';
    if ($item['scope']==='site_group' && preg_match('/^(single|double|group) (?:camp)?sites?$/D',$target,$m)) return $m[1];
    if ($item['scope']==='site_group') {
        $target=llama_pricing_token($target);
        if (in_array($target,['standard electric','standard electric site','standard electric sites','standard electric campsite','standard electric campsites'],true)) return 'standard_electric';
        if (in_array($target,['standard nonelectric','standard non electric','standard nonelectric site','standard non electric site','standard nonelectric sites','standard non electric sites','standard nonelectric campsite','standard non electric campsite','standard nonelectric campsites','standard non electric campsites'],true)) return 'standard_nonelectric';
    }
    return null;
}

/** Exact RIDB Site types must not be generalized to every electric or
 * non-electric Site. Use the ordinary hookup group only when its coverage
 * exactly matches the published raw Site type. */
function llama_research_rates_group_match(string $category): array
{
    return match($category) {
        'standard_electric'=>['category'=>'','hookups'=>'electric','raw_type'=>'STANDARD ELECTRIC'],
        'standard_nonelectric'=>['category'=>'','hookups'=>'none','raw_type'=>'STANDARD NONELECTRIC'],
        default=>['category'=>$category,'hookups'=>'','raw_type'=>''],
    };
}

function llama_research_rates_groups_overlap(array $a,array $b): bool
{
    if (($a['category']??'')!=='' && ($b['category']??'')!=='' && $a['category']!==$b['category']) return false;
    $ah=$a['hookups']??''; $bh=$b['hookups']??'';
    if (($ah==='none' && in_array($bh,['electric','full'],true)) || ($bh==='none' && in_array($ah,['electric','full'],true))) return false;
    return true;
}

function llama_research_rates_same_period(array $item,array $season): bool
{
    if (empty($season['is_active'])) return false;
    if ($item['date_kind']==='annual' && !empty($season['is_recurring'])) {
        return $item['start']===($season['start_mmdd']??'') && $item['end']===($season['end_mmdd']??'');
    }
    return $item['date_kind']==='dated' && empty($season['is_recurring'])
        && $item['start']===($season['starts_on']??'') && $item['end']===($season['ends_on']??'');
}

/** Insertion only. Preserve every existing row and pricing profile.
 * Reject overlapping or indeterminate match conditions conservatively. */
function llama_research_rates_rate_row(array $item,array $doc,array $seasons): array
{
    $category=llama_research_rates_category($item);
    if ($category===null || $item['fee_kind']!=='camping' || $item['unit']!=='night'
        || $item['amount_min']==='' || $item['amount_max']===''
        || (float)$item['amount_min']!==(float)$item['amount_max'] || $item['qualifiers']!==''
        || !llama_research_rates_ai_amount_supported($item['amount_min'],$item['evidence'])
        || !preg_match('/(?:\bper\s+night\b|\/\s*night\b|\ba\s+night\b|\bnightly\b)/i',$item['evidence'])
        || preg_match('/\b(?:weekends?|weekdays?|holidays?|except|unless|additional|discount|subject to|starting at|from\s+\$|up to|per person|per vehicle|weather permitting)\b/i',$item['evidence'])) {
        throw new InvalidArgumentException('Requires manual pricing: scope, unit, amount or conditions are not a simple exact nightly rate.');
    }
    if (!empty($doc['invalid']) || $doc['profile']!==llama_pricing_empty()['profile']) {
        throw new InvalidArgumentException('Existing pricing profile is recorded. Preserve it in the manual editor.');
    }
    $match=llama_research_rates_group_match($category);
    $id=admin_cpr_group_key($match['category'],$match['hookups'],'');
    foreach ($doc['rows'] as $row) {
        if ($row['id']===$id) throw new InvalidArgumentException('A rate group already exists. Existing rates are protected.');
        if ($row['unit']!=='night') continue;
        if (llama_research_rates_groups_overlap($match,$row['match']??[])) throw new InvalidArgumentException('An existing nightly rate may overlap this proposal.');
    }
    $price=llama_pricing_amount($item['amount_min']);
    $name=$match['raw_type']!=='' ? ucwords(strtolower($match['raw_type'])) : ucfirst($category?:'All Sites');
    $row=['id'=>$id,'name'=>$name.' · Research Scout','match'=>array_filter($match,static fn(string $v):bool=>$v!==''),
        'unit'=>'night','price'=>null,'weekend_price'=>null,'holiday_price'=>null,'seasons'=>[],
        'notes'=>mb_substr($item['source_label'].': '.$item['evidence'],0,1000)];
    if ($item['date_kind']==='none' && $item['start']==='' && $item['end']==='') {
        // Base price is not inferred from a dated or explicitly seasonal offer.
        if (preg_match('/\b(?:seasonal|summer|winter|spring|fall|autumn|peak|off.season)\b/i',$item['evidence']))
            throw new InvalidArgumentException('Seasonal fee requires an exact existing operating season.');
        $row['price']=$price;
    } else {
        $matches=array_values(array_filter($seasons,static fn(array $s):bool=>llama_research_rates_same_period($item,$s)));
        if (count($matches)!==1 || $item['start']==='' || $item['end']==='')
            throw new InvalidArgumentException('Match the exact date window to an existing operating season first.');
        $row['seasons'][]=['season_id'=>(int)$matches[0]['id'],'price'=>$price,'weekend_price'=>null,'holiday_price'=>null];
    }
    $candidate=$doc;
    $candidate['rows'][]=$row;
    return llama_pricing_validate($candidate);
}

/** A new operating season is not an automatic closure or reservation claim. */
function llama_research_rates_season(array $item,array $seasons): array
{
    if ($item['scope']!=='whole_place' || $item['qualifiers']!=='' || $item['start']==='' || $item['end']===''
        || !in_array($item['date_kind'],['annual','dated'],true)) {
        throw new InvalidArgumentException('Only an explicit unqualified whole-Place operating window is supported.');
    }
    foreach ($seasons as $season) {
        if (llama_research_rates_same_period($item,array_replace($season,['is_active'=>1])))
            throw new InvalidArgumentException('A matching operating season already exists (possibly archived).');
    }
    $annual=$item['date_kind']==='annual';
    $candidate=llama_season_definition([
        'name'=>'Operating season '.$item['start'].' to '.$item['end'],
        'is_recurring'=>$annual?1:0,'start_mmdd'=>$annual?$item['start']:'','end_mmdd'=>$annual?$item['end']:'',
        'starts_on'=>$annual?'':$item['start'],'ends_on'=>$annual?'':$item['end'],
        'is_active'=>1,'is_default'=>0,'notes'=>$item['source_label'].': '.$item['evidence'],
    ]);
    llama_seasons_validate_schedule([...$seasons,$candidate]);
    return $candidate;
}

/** Do not resolve disagreements by approving only the first price found. */
function llama_research_rates_competing(array $item,array $other): bool
{
    if ($item['kind']!==$other['kind']) return false;
    if ($item['kind']==='rate') {
        if ($other['fee_kind']!=='camping') return false;
        $a=llama_research_rates_category($item); $b=llama_research_rates_category($other);
        return $a===null || $b===null || llama_research_rates_groups_overlap(
            llama_research_rates_group_match($a),llama_research_rates_group_match($b));
    }
    return true;
}

function llama_research_rates_apply_plan(array $proposals,array $states,array $doc,array $seasons,array $base,array $current,
    array $coverage,bool $calendarReady): array
{
    $rows=[];
    foreach ($proposals as $hash=>$item) {
        $state=$states[$hash]??[];
        $row=['status'=>'Not approved','action'=>null];
        if (!empty($state['applied_at'])) $row['status']='Applied';
        elseif (($state['decision']??'pending')==='approved') {
            try {
                if ($item['kind']==='rate') {
                    $category=llama_research_rates_category($item);
                    if ($category===null || empty($coverage[$category]['ids']) || !empty($coverage[$category]['uncertain']))
                        throw new InvalidArgumentException('No definite matching overnight Sites, or Site classification needs review.');
                    foreach ($proposals as $otherHash=>$other) {
                        if ($hash!==$otherHash && ($states[$otherHash]['decision']??'pending')!=='rejected'
                            && llama_research_rates_competing($item,$other))
                            throw new InvalidArgumentException('Another potentially overlapping rate proposal must be resolved or rejected first.');
                    }
                    $row['action']=['type'=>'rate','document'=>llama_research_rates_rate_row($item,$doc,$seasons),
                        'site_ids'=>$coverage[$category]['ids']];
                    $row['status']='Ready: new nightly rate group';
                } elseif ($item['kind']==='operating_season') {
                    if ($item['date_kind']==='dated' && !$calendarReady)
                        throw new InvalidArgumentException('Year-specific season storage is unavailable.');
                    $row['action']=['type'=>'season','season'=>llama_research_rates_season($item,$seasons)];
                    $row['status']='Ready: new operating season';
                } elseif ($item['kind']==='reservation' && $item['scope']==='whole_place'
                    && $item['reservation_method']==='required' && $item['date_kind']==='none' && $item['qualifiers']==='') {
                    foreach ($proposals as $otherHash=>$other) {
                        if ($hash!==$otherHash && $other['kind']==='reservation'
                            && ($states[$otherHash]['decision']??'pending')!=='rejected')
                            throw new InvalidArgumentException('Other reservation statements require manual reconciliation.');
                    }
                    $key='reservation_required';
                    if (!isset(llama_research_pilot_fields($base,$current)[$key]))
                        throw new InvalidArgumentException('Reservation requirement is already recorded or not applicable.');
                    $row['action']=['type'=>'report','input'=>[$key=>'1']];
                    $row['status']='Ready: reservation requirement';
                } else throw new InvalidArgumentException('Manual review: closure dates, ranges, extra fees and Site-specific reservation methods are not automatically applied.');
            } catch (InvalidArgumentException $e) { $row['status']=$e->getMessage(); }
        }
        $rows[$hash]=$row;
    }
    return ['rows'=>$rows,'version'=>hash('sha256',serialize([
        llama_research_review_version($proposals,$states),$doc,$seasons,$coverage,$rows]))];
}

function llama_research_rates_apply_preview(PDO $db,int $placeId,string $runId): array
{
    $run=llama_research_run_get($db,$placeId,$runId);
    if (!$run || $run['model_id']!=='gpt-6-luna-rates' || $run['status']!=='completed' || !is_array($run['result']))
        throw new InvalidArgumentException('No saved structured rates research for this Place.');
    $proposals=llama_research_rates_review_proposals($run['result']);
    $states=llama_research_review_states($db,$runId,$proposals);
    $doc=llama_pricing_document($db,['id'=>$placeId]);
    $coverage=[];
    foreach (['','single','double','group','standard_electric','standard_nonelectric'] as $category) {
        $selector=llama_research_rates_group_match($category);
        $match=admin_cpr_matching_sites($db,$placeId,$selector['category'],$selector['hookups'],'');
        $ids=array_map('intval',array_column($match['sites'],'id')); sort($ids);
        $uncertain=$match['uncertain'];
        if ($selector['raw_type']!=='') {
            $raw=llama_pricing_token($selector['raw_type']);
            $exact=[];
            foreach (llama_place_campsites($db,$placeId) as $site) {
                $type=llama_pricing_token($site['raw_site_type']??'');
                if ($type===$raw) $exact[]=(int)$site['id'];
            }
            sort($exact);
            // Refuse mismatched classifications or unrelated Sites in this group.
            if ($exact!==$ids) $uncertain++;
        }
        $coverage[$category]=['ids'=>$ids,'uncertain'=>$uncertain];
    }
    $plan=llama_research_rates_apply_plan($proposals,$states,$doc,llama_seasons_for_place($db,$placeId,true),
        admin_place_shared_report_data($db,$placeId),llama_place_report_current_place_answers($db,$placeId),
        $coverage,llama_season_year_columns_ready($db));
    return $plan+['proposals'=>$proposals,'states'=>$states];
}

/** Apply one approved proposal, with exact preview revalidation and one audit transaction. */
function llama_research_rates_apply(PDO $db,int $placeId,string $runId,int $actor,string $hash,string $version,bool $confirmed,bool $automatic=false): void
{
    if (!$confirmed || $actor<1 || $placeId<1 || !preg_match('/^[a-f0-9]{32}$/D',$runId)
        || !preg_match('/^[a-f0-9]{64}$/D',$hash) || !preg_match('/^[a-f0-9]{64}$/D',$version))
        throw new InvalidArgumentException('Confirm the application preview.');
    $db->beginTransaction();
    try {
        $lock=$db->prepare('SELECT id FROM places WHERE id=? FOR UPDATE'); $lock->execute([$placeId]);
        if (!$lock->fetchColumn()) throw new InvalidArgumentException('Place not found.');
        $lock=$db->prepare('SELECT run_id FROM research_scout_runs WHERE run_id=? AND place_id=? FOR UPDATE');
        $lock->execute([$runId,$placeId]);
        if (!$lock->fetchColumn()) throw new InvalidArgumentException('Research not found.');
        $lock=$db->prepare('SELECT id FROM place_campsites WHERE place_id=? ORDER BY id FOR UPDATE');
        $lock->execute([$placeId]); $lock->fetchAll(PDO::FETCH_COLUMN);
        $plan=llama_research_rates_apply_preview($db,$placeId,$runId);
        if (!hash_equals($plan['version'],$version)) throw new InvalidArgumentException('Pricing, Site inventory, approvals or seasons changed. Review again.');
        $action=$plan['rows'][$hash]['action']??null;
        if (!$action) throw new InvalidArgumentException('This proposal is not ready for application.');
        $detail=[];
        if ($action['type']==='rate') {
            admin_cpr_insert_research_document($db,$placeId,$action['document']);
            $detail=['site_ids'=>$action['site_ids']];
        } elseif ($action['type']==='season') {
            $detail=['season_id'=>llama_season_save($db,$placeId,$actor,$action['season'])];
        } elseif ($action['type']==='report') {
            if (!llama_report_current_store_available($db)) throw new RuntimeException('Canonical answer storage unavailable.');
            admin_place_save_shared_report($db,$actor,$placeId,$action['input']);
            $answer=llama_place_report_current_place_answers($db,$placeId)['reservation_required']??[];
            if (empty($answer['recorded']) || ($answer['state']??'')!=='answered'
                || !in_array($answer['value']??null,[true,1,'1'],true)) throw new RuntimeException('Answer verification failed.');
        } else throw new RuntimeException('Unknown application type.');
        $stmt=$db->prepare("UPDATE research_scout_reviews SET applied_at=UTC_TIMESTAMP(),applied_by_user_id=?
            WHERE run_id=? AND proposal_hash=? AND decision='approved' AND applied_at IS NULL");
        $stmt->execute([$actor,$runId,$hash]);
        if ($stmt->rowCount()!==1) throw new RuntimeException('Review changed.');
        admin_users_audit($db,$actor,null,'research_scout.rates_applied',
            $automatic ? 'Automatically applied a supported pricing or season finding.':'Applied a reviewed pricing or season proposal.',
            ['place_id'=>$placeId,'run_id'=>$runId,'proposal_hash'=>$hash,'action'=>$action['type'],'automatic'=>$automatic]+$detail);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
