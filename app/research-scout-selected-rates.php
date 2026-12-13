<?php
declare(strict_types=1);
require_once __DIR__ . '/research-scout-apply-rates.php';
require_once __DIR__ . '/research-scout-apply-sites.php';

/** Do not infer Site numbers, dates or membership from model text. */
function llama_research_selected_operation(array $item,array $season): array
{
    if (!in_array($item['scope'],['whole_place','site_group','individual_sites'],true)
        || ($item['scope']!=='whole_place' && trim($item['target'])==='') || $item['qualifiers']!=='')
        throw new InvalidArgumentException('Scope or qualifications need manual review.');
    if ($item['date_kind']==='none') {
        if ($item['kind']==='closure' || preg_match('/\b(?:seasonal|summer|winter|spring|fall|autumn|peak|off.season)\b/i',$item['evidence']))
            throw new InvalidArgumentException('A closure or seasonal statement requires exact source dates.');
    } elseif (!llama_research_rates_same_period($item,$season) || $item['start']==='' || $item['end']==='') {
        throw new InvalidArgumentException('Choose an active season matching both published dates exactly.');
    }
    if ($item['kind']==='reservation' && in_array($item['reservation_method'],['reservable','first_come','not_reservable'],true)) {
        $pattern=match ($item['reservation_method']) {
            'reservable'=>'/\b(?:reservable|reservations? (?:accepted|available|required)|can be reserved)\b/i',
            'first_come'=>'~\b(?:first[\s-]+come[\s,/-]+first[\s-]+served|fcfs)\b~i',
            'not_reservable'=>'/\b(?:not reservable|cannot be reserved|no reservations? (?:accepted|available))\b/i',
        };
        if (!preg_match($pattern,$item['evidence']) || preg_match('/\b(?:except|unless|subject to|may be)\b/i',$item['evidence'])
            || ($item['reservation_method']==='reservable' && preg_match('/\b(?:not reservable|non.reservable|cannot be reserved|no reservations?)\b/i',$item['evidence'])))
            throw new InvalidArgumentException('Reservation method needs explicit unqualified evidence.');
        return ['type'=>'reservation','method'=>$item['reservation_method']];
    }
    if ($item['kind']==='closure') {
        if (!preg_match('/\b(?:closed|closure|unavailable)\b/i',$item['evidence'])
            || preg_match('/\b(?:may(?!\s+\d{1,2}(?:st|nd|rd|th)?\b)|might|possibly|subject to|weather|unless|except|until further notice|road|trail|gate|office|water|restroom|not\s+closed|not\s+unavailable)\b/i',$item['evidence']))
            throw new InvalidArgumentException('Closure evidence is qualified or may refer to another feature.');
        return ['type'=>'closure'];
    }
    if ($item['kind']!=='rate' || !in_array($item['fee_kind'],['camping','extra_vehicle'],true)
        || $item['amount_min']==='' || $item['amount_max']==='' || (float)$item['amount_min']!==(float)$item['amount_max']
        || !llama_research_rates_ai_amount_supported($item['amount_min'],$item['evidence'])
        || !preg_match('/(?:\bper\s+night\b|\/\s*night\b|\ba\s+night\b|\bnightly\b|\bper\s+vehicle\s+per\s+night\b)/i',$item['evidence'])
        || preg_match('/\b(?:weekdays?|weekends?|holidays?|except|unless|discount|subject to|starting at|from\s+\$|up to|per person)\b/i',$item['evidence']))
        throw new InvalidArgumentException('Only explicit exact unqualified nightly rates are supported.');
    if ($item['fee_kind']==='camping' && $item['unit']==='night'
        && !preg_match('/\b(?:per vehicle|extra vehicle|additional vehicle|reservation fee|entrance fee)\b/i',$item['evidence'])) {
        return ['type'=>'rate','unit'=>'night','amount'=>llama_pricing_amount($item['amount_min'])];
    }
    if ($item['fee_kind']==='extra_vehicle' && in_array($item['unit'],['night','vehicle_night'],true)
        && preg_match('/\b(?:extra|additional)\s+vehicles?\b/i',$item['evidence'])) {
        return ['type'=>'rate','unit'=>'vehicle_night','amount'=>llama_pricing_amount($item['amount_min'])];
    }
    throw new InvalidArgumentException('Fee category or billing unit needs manual review.');
}

/** Conservative overlap protection, including rows with uncertain matching
 * attributes. Different explicitly linked seasons may coexist. */
function llama_research_selected_rate_conflict(array $doc,array $site,int $seasonId,string $unit): bool
{
    foreach ($doc['rows'] as $row) {
        if ($row['unit']!==$unit || llama_pricing_match($row['match'],llama_pricing_site_context($site))===null) continue;
        if (!empty($row['needs_review']) || !empty($row['occupancy_tiers']) || $row['price']!==null || $row['weekend_price']!==null
            || $row['holiday_price']!==null || !empty($row['holiday_prices'])) return true;
        foreach ($row['seasons'] as $period) {
            if (!isset($period['season_id']) || (int)$period['season_id']===$seasonId) return true;
        }
    }
    return false;
}

function llama_research_selected_rate_document(array $doc,array $operation,array $ids,int $seasonId,string $hash,array $item): array
{
    if (!empty($doc['invalid']) || ($doc['profile']['mode']??'')!=='detailed'
        || ($doc['profile']['fee_status']??null)==='unknown')
        throw new InvalidArgumentException('Detailed pricing must be available; recorded Unknown is protected.');
    $status=$doc['profile']['fee_status']??null;
    if ($operation['unit']==='night' && (($status==='free' && $operation['amount']>0)
        || ($status==='paid' && $operation['amount']===0.0)))
        throw new InvalidArgumentException('Published fee classification conflicts with the proposed price.');
    $doc['rows'][]=['id'=>'research-'.substr($hash,0,48).'-'.$seasonId,
        'name'=>'Selected Sites · '.($operation['unit']==='night'?'Nightly':'Extra vehicle'),
        'match'=>['site_ids'=>$ids,'site_selection'=>true],'unit'=>$operation['unit'],
        'price'=>null,'weekend_price'=>null,'holiday_price'=>null,
        'seasons'=>[['season_id'=>$seasonId,'price'=>$operation['amount'],'weekend_price'=>null,'holiday_price'=>null]],
        'notes'=>mb_substr($item['source_label'].': '.$item['evidence'],0,1000)];
    return llama_pricing_validate($doc);
}

function llama_research_selected_rates_load(PDO $db,int $placeId,string $runId,string $hash): array
{
    $run=llama_research_run_get($db,$placeId,$runId);
    if (!$run || $run['model_id']!=='gpt-6-luna-rates' || $run['status']!=='completed' || !is_array($run['result']))
        throw new InvalidArgumentException('Saved structured research not found.');
    $proposals=llama_research_rates_review_proposals($run['result']);
    $states=llama_research_review_states($db,$runId,$proposals);
    if (!isset($proposals[$hash]) || ($states[$hash]['decision']??'')!=='approved' || !empty($states[$hash]['applied_at']))
        throw new InvalidArgumentException('Choose an approved, unapplied proposal.');
    return ['item'=>$proposals[$hash],'proposals'=>$proposals,'states'=>$states];
}

function llama_research_selected_rates_preview(PDO $db,int $placeId,string $runId,string $hash,int $seasonId,array $ids): array
{
    $review=llama_research_selected_rates_load($db,$placeId,$runId,$hash);
    $item=$review['item'];
    $ids=llama_season_bulk_site_ids($ids);
    $seasons=llama_seasons_for_place($db,$placeId);
    $season=array_column($seasons,null,'id')[$seasonId]??null;
    if (!$season) throw new InvalidArgumentException('Choose an active season belonging to this Place.');
    $operation=llama_research_selected_operation($item,$season);
    $sites=array_column(llama_place_campsites($db,$placeId),null,'id');
    $doc=llama_pricing_document($db,['id'=>$placeId]);
    $contexts=$operation['type']==='rate'?llama_pricing_effective_site_contexts($db,$placeId,array_values($sites),$doc):[];
    if ($operation['type']==='reservation' && !llama_report_current_store_available($db))
        throw new RuntimeException('Canonical current-answer storage is unavailable.');
    $models=$operation['type']==='reservation'?llama_research_apply_site_models($db,$placeId):[];
    $parent=llama_season_answers_for_target($db,$placeId,$seasonId,['scope'=>'place','source'=>'place','id'=>$placeId]);
    $ready=[]; $rows=[];
    foreach ($ids as $id) {
        $site=$sites[$id]??null;
        if (!$site || preg_match('/PICNIC|SHELTER|DAY USE/i',(string)($site['raw_site_type']??'')))
            throw new InvalidArgumentException('Every selected Site must be an active overnight Site of this Place.');
        $target=['scope'=>'site','source'=>'campsite_record','id'=>$id];
        $status=llama_season_site_status_for_target($db,$placeId,$seasonId,$target);
        $answers=llama_season_answers_for_target($db,$placeId,$seasonId,$target);
        $reason='';
        if ($operation['type']==='rate') {
            if (llama_research_selected_rate_conflict($doc,$contexts[$id]??$site,$seasonId,$operation['unit']))
                $reason='Existing or potentially overlapping rate';
        } elseif ($operation['type']==='reservation') {
            $model=$models[$id]??null;
            if (!$model || isset($answers['site_reservation_method']) || isset($parent['seasonal_booking_method'])
                || isset($parent['reservation_required'])
                || array_key_exists('site_reservation_method',$model['values'])
                || array_key_exists('site_reservation_method',$model['overrides'])
                || array_key_exists('site_reservation_method',$model['baseline'])
                || array_key_exists('site_reservation_method',$model['imported'])
                || ($status['operating_status']??'')==='closed'
                || isset($parent['seasonal_place_closed']) || isset($parent['seasonal_sites_closed']))
                $reason='Recorded, inherited or seasonal reservation/closure information';
        } elseif ($status!==null || isset($parent['seasonal_place_closed']) || isset($parent['seasonal_sites_closed'])) {
            $reason='Existing Site or Place seasonal status';
        }
        $rows[$id]=['label'=>(string)(($site['site_name']??'')?:('Site #'.$id)),'reason'=>$reason,
            'status'=>$status,'answers'=>$answers];
        if ($reason==='') $ready[]=$id;
    }
    // All-or-nothing selection. Never silently apply to only some Sites.
    $document=null;
    if ($ready===$ids && $operation['type']==='rate')
        $document=llama_research_selected_rate_document($doc,$operation,$ids,$seasonId,$hash,$item);
    $version=hash('sha256',serialize([llama_research_review_version($review['proposals'],$review['states']),
        $season,$ids,$rows,$parent,$doc,$operation,$document]));
    return ['item'=>$item,'season'=>$season,'ids'=>$ids,'rows'=>$rows,'ready'=>$ready===$ids,
        'operation'=>$operation,'document'=>$document,'version'=>$version];
}

function llama_research_selected_rates_apply(PDO $db,int $placeId,string $runId,string $hash,int $seasonId,array $ids,
    int $actor,string $version,bool $confirmed): void
{
    if (!$confirmed || $actor<1 || !preg_match('/^[a-f0-9]{64}$/D',$version))
        throw new InvalidArgumentException('Confirm the exact Site and season selection.');
    $db->beginTransaction();
    try {
        $lock=$db->prepare('SELECT id FROM places WHERE id=? FOR UPDATE'); $lock->execute([$placeId]);
        if (!$lock->fetchColumn()) throw new InvalidArgumentException('Place not found.');
        $lock=$db->prepare('SELECT run_id FROM research_scout_runs WHERE run_id=? AND place_id=? FOR UPDATE');
        $lock->execute([$runId,$placeId]);
        if (!$lock->fetchColumn()) throw new InvalidArgumentException('Research run not found.');
        $lock=$db->prepare('SELECT id FROM place_campsites WHERE place_id=? ORDER BY id FOR UPDATE');
        $lock->execute([$placeId]); $lock->fetchAll(PDO::FETCH_COLUMN);
        $plan=llama_research_selected_rates_preview($db,$placeId,$runId,$hash,$seasonId,$ids);
        if (!$plan['ready'] || !hash_equals($plan['version'],$version))
            throw new InvalidArgumentException('Selected Sites, pricing, season or approval changed. Preview again.');
        $operation=$plan['operation'];
        if ($operation['type']==='rate') {
            admin_cpr_insert_research_document($db,$placeId,$plan['document']);
        } else {
            foreach ($plan['ids'] as $id) {
                $target=['scope'=>'site','source'=>'campsite_record','id'=>$id];
                if ($operation['type']==='reservation') {
                    // A booking method is not an open-status assertion.
                    llama_season_save_target_answers($db,$placeId,$seasonId,$target,$actor,
                        ['site_reservation_method'=>'answer'],['site_reservation_method'=>$operation['method']],null);
                    $after=llama_season_answers_for_target($db,$placeId,$seasonId,$target);
                    if (($after['site_reservation_method']['value']??null)!==$operation['method'])
                        throw new RuntimeException('Reservation method readback failed.');
                } else {
                    // Never erase booking information to record a closure.
                    llama_season_save_target_answers($db,$placeId,$seasonId,$target,$actor,[],[],'closed');
                    $after=llama_season_site_status_for_target($db,$placeId,$seasonId,$target);
                    if (($after['operating_status']??null)!=='closed') throw new RuntimeException('Closure readback failed.');
                }
            }
        }
        $stmt=$db->prepare("UPDATE research_scout_reviews SET applied_at=UTC_TIMESTAMP(),applied_by_user_id=?
            WHERE run_id=? AND proposal_hash=? AND decision='approved' AND applied_at IS NULL");
        $stmt->execute([$actor,$runId,$hash]);
        if ($stmt->rowCount()!==1) throw new RuntimeException('Review state changed.');
        admin_users_audit($db,$actor,null,'research_scout.selected_site_rates_applied',
            'Applied reviewed pricing or seasonal operations to explicitly selected Sites.',
            ['place_id'=>$placeId,'run_id'=>$runId,'proposal_hash'=>$hash,'season_id'=>$seasonId,
                'site_ids'=>$plan['ids'],'operation'=>$operation]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
