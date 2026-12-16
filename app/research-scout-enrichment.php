<?php
declare(strict_types=1);

require_once __DIR__ . '/research-scout-batch.php';
require_once __DIR__ . '/research-scout-broad.php';
require_once __DIR__ . '/research-scout-individual-sites.php';

/** Recheck automatic publication against current linked identities, not a
 * model-provided confidence score or an arbitrary official-looking URL. */
function llama_research_enrichment_context(PDO $db,int $placeId,bool $sites): array
{
    $place=admin_place_get($db,$placeId);
    if (!$place) throw new InvalidArgumentException('Place not found.');
    $official=llama_place_facility_public_data($db,$placeId);
    $pages=llama_research_linked_agency_pages((string)$place['name'],$official);
    return ['linked'=>llama_research_pilot_linked_ids($db,$placeId),'pages'=>$pages,
        'fire_pages'=>llama_research_fire_agency_pages($pages,$official),
        'models'=>$sites?llama_research_apply_site_models($db,$placeId):[]];
}

function llama_research_enrichment_eligible(array $item,array $context): bool
{
    $key=(string)($item['key'] ?? '');
    if (!empty($item['supplied_evidence']) || !empty($item['visitor_observation']) || trim((string)($item['evidence'] ?? ''))==='') return false;
    $pages=$key==='current_fire_restrictions_url'?$context['fire_pages']:$context['pages'];
    if (!empty($item['campground_coverage'])) return llama_research_coverage_proposal_valid($item,$context['linked']);
    if (!empty($item['universal_research'])) {
        if (($item['scope'] ?? '')!=='all_sites' || count($context['linked'])!==1
            || (llama_research_universal_values((string)$item['evidence'])[$key] ?? null)!==($item['value'] ?? null)) return false;
        $copy=$item;
        $copy['scope']='place';
        return llama_research_auto_eligible($copy,$context['linked'],$pages);
    }
    if (empty($item['broad_research'])) return llama_research_auto_eligible($item,$context['linked'],$pages);
    if (empty($item['external']) || !llama_research_broad_source_url($item['source_url'] ?? null)) return false;
    $copy=$item;
    unset($copy['broad_research']);
    if (($item['scope'] ?? '')==='place') return llama_research_auto_eligible($copy,$context['linked'],$pages);
    if (($item['scope'] ?? '')!=='site') return false;
    $id=(int)($item['site_id'] ?? 0);
    $model=$context['models'][$id] ?? null;
    if (!$model || !$context['linked'] || !hash_equals(llama_research_broad_site_identity($id,$model),(string)($item['site_identity'] ?? ''))
        || !llama_research_site_web_url($item['source_url'] ?? null,$model)) return false;
    // Exact current Site URL has been independently bound above. Reuse the
    // ordinary automatic field/type policy, not a general broad-web exception.
    $copy['external']=false;
    return llama_research_auto_eligible($copy,$context['linked'],$pages);
}

/** Apply a saved result through existing review and locked canonical writers.
 * Pending uncertain findings remain available for review; recorded fields,
 * rejected rows and already-applied rows are never overwritten. */
function llama_research_enrichment_apply(PDO $db,int $placeId,int $actor,string $runId): int
{
    $run=llama_research_run_get($db,$placeId,$runId);
    if (!$run || (int)$run['actor_user_id']!==$actor || !is_array($run['result'])) throw new InvalidArgumentException('Saved research unavailable.');
    $proposals=llama_research_review_proposals($run['result']);
    if (!$proposals) return 0;
    $states=llama_research_review_states($db,$runId,$proposals);
    $context=llama_research_enrichment_context($db,$placeId,(bool)array_filter($proposals,static fn(array $p):bool=>($p['scope']??'')==='site' && !empty($p['broad_research'])));
    $pending=[];$selected=[];
    foreach ($proposals as $hash=>$item) {
        $state=$states[$hash] ?? [];
        if (!empty($state['applied_at']) || ($state['decision'] ?? 'pending')==='rejected'
            || !llama_research_enrichment_eligible($item,$context)) continue;
        $selected[]=$hash;
        if (($state['decision'] ?? 'pending')==='pending') $pending[]=$hash;
    }
    if ($pending) llama_research_review_save($db,$placeId,$runId,$actor,$pending,'approved',true,llama_research_review_version($proposals,$states),true);
    if (!$selected) return 0;
    $placeHashes=array_values(array_filter($selected,static fn(string $h):bool=>$proposals[$h]['scope']==='place'));
    $siteHashes=array_values(array_filter($selected,static fn(string $h):bool=>in_array($proposals[$h]['scope'],['site','all_sites'],true)));
    if ($placeHashes) {
        $plan=llama_research_apply_place_preview($db,$placeId,$runId,$placeHashes);
        if ($plan['input']) llama_research_apply_place($db,$placeId,$runId,$actor,$plan['version'],true,true,$placeHashes);
    }
    if ($siteHashes) {
        $plan=llama_research_apply_site_preview($db,$placeId,$runId,$siteHashes);
        if ($plan['write_count']) llama_research_apply_sites($db,$placeId,$runId,$actor,$plan['version'],true,true,$siteHashes);
    }
    $states=llama_research_review_states($db,$runId,$proposals);
    return count(array_filter($selected,static fn(string $hash):bool=>!empty($states[$hash]['applied_at'])));
}

/** Exhaust deterministic cached Site facts before spending research credits.
 * Bound each saved group below the existing 500-proposal review limit. A
 * committed scan is useful even if the subsequent paid search fails. */
function llama_research_enrichment_cached_sites(PDO $db,int $placeId,int $actor): int
{
    if (!llama_research_pilot_linked_ids($db,$placeId)) return 0;
    $models=llama_research_apply_site_models($db,$placeId);
    if (!$models) return 0;
    $cache=ridb_db();
    $applied=0;$group=llama_research_batch_empty();
    $flush=static function() use ($db,$placeId,$actor,$models,&$group,&$applied): void {
        if (!$group['proposals']) return;
        $context=['id'=>$placeId,'site_count'=>count($models),'proposals'=>$group['proposals']];
        $db->beginTransaction();
        try {
            $runId=llama_research_run_start($db,$placeId,$actor,'local',$context,'ridb-structured');
            llama_research_run_save($db,$placeId,$runId,$group,'completed');
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
        $applied+=llama_research_enrichment_apply($db,$placeId,$actor,$runId);
        $group=llama_research_batch_empty();
    };
    // Use the exact existing per-Site extractor; avoid the all-Sites cap.
    foreach ($models as $id=>$model) {
        $scan=llama_research_individual_preview($db,$cache,$placeId,(int)$id,$models)['result'];
        if (count($group['proposals'])+count($scan['proposals'])>400) $flush();
        $group=llama_research_batch_merge($group,$scan,(int)$id);
    }
    $flush();
    return $applied;
}


/** Apply explicit facts in cached official descriptions without buying an AI
 * request. Shared Site answers use the existing protected all-Sites writer. */
function llama_research_enrichment_cached_facility(PDO $db,int $placeId,int $actor,array $context): int
{
    $rows=llama_research_broad_cached_rows($context);
    if (!$rows) return 0;
    $result=llama_research_broad_validate($context,['proposals'=>$rows],[])
        + ['input_tokens'=>0,'output_tokens'=>0,'estimated_microusd'=>0,'web_calls'=>0,'web_mode'=>false,'request_ids'=>[]];
    if (!$result['proposals']) return 0;
    $db->beginTransaction();
    try {
        $runId=llama_research_run_start($db,$placeId,$actor,'local',$context,'ridb-structured');
        llama_research_run_save($db,$placeId,$runId,$result,'completed');
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    return llama_research_enrichment_apply($db,$placeId,$actor,$runId);
}
