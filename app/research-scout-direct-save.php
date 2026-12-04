<?php
declare(strict_types=1);

require_once __DIR__.'/research-scout-apply-place.php';
require_once __DIR__.'/research-scout-apply-sites.php';

/** A direct save is explicit approval of the chosen saved suggestions,
 * followed by the same protected questionnaire writers as manual apply. */
function llama_research_direct_selection(array $proposals,array $states,array $selected,bool $all,?string $scope=null): array
{
    if ($scope !== null && (!$all || !in_array($scope,['place','all_sites','site'],true))) {
        throw new InvalidArgumentException('Invalid research answer group.');
    }
    if ($all) {
        $selected=array_keys(array_filter($proposals,static fn(array $item,string $hash): bool =>
            ($scope === null || $item['scope'] === $scope)
            && empty($states[$hash]['applied_at']) && in_array($states[$hash]['decision']??'pending',['pending','approved'],true),
            ARRAY_FILTER_USE_BOTH));
    }
    if (!$selected) throw new InvalidArgumentException('No suggestions selected to save.');
    $hashes=llama_research_review_selection($proposals,$selected,'approved',true);
    foreach ($hashes as $hash) {
        if (!empty($states[$hash]['applied_at'])) throw new InvalidArgumentException('A selected answer was already saved. Reload the suggestions.');
    }
    return $hashes;
}

function llama_research_direct_save(PDO $db,int $placeId,string $runId,int $actor,array $selected,bool $all,string $version,?string $scope=null): array
{
    $run=llama_research_run_get($db,$placeId,$runId);
    if (!$run || !in_array($run['status'],['completed','partial'],true) || !is_array($run['result'])
        || $run['model_id']==='gpt-6-luna-rates') throw new InvalidArgumentException('No saved questionnaire suggestions.');
    $proposals=llama_research_review_proposals($run['result']);
    $states=llama_research_review_states($db,$runId,$proposals);
    if (!hash_equals(llama_research_review_version($proposals,$states),$version)) {
        throw new InvalidArgumentException('Suggestions changed. Reload before saving.');
    }
    $hashes=llama_research_direct_selection($proposals,$states,$selected,$all,$scope);
    // Approval is durable: if one writer fails, retry approved suggestions
    // without another research request. Only the selected hashes can be written.
    llama_research_review_save($db,$placeId,$runId,$actor,$hashes,'approved',true,$version);
    $out=['place'=>0,'site_answers'=>0,'sites'=>0,'saved_proposals'=>0,'remaining'=>0,'errors'=>[]];
    $placeHashes=[]; $siteHashes=[];
    foreach ($hashes as $hash) {
        if ($proposals[$hash]['scope']==='place') $placeHashes[]=$hash;
        else $siteHashes[]=$hash;
    }
    if ($placeHashes) {
        try {
            $plan=llama_research_apply_place_preview($db,$placeId,$runId,$placeHashes);
            if ($plan['input']) $out['place']=llama_research_apply_place($db,$placeId,$runId,$actor,$plan['version'],true,false,$placeHashes);
        } catch (Throwable $e) {
            llama_log_caught_exception($e,'research.direct_save_place');
            $out['errors'][]='Place answers could not be saved. Their approval is retained; retry the saved suggestions.';
        }
    }
    if ($siteHashes) {
        try {
            $plan=llama_research_apply_site_preview($db,$placeId,$runId,$siteHashes);
            if ($plan['write_count']>5000) {
                $out['errors'][]='Site selection exceeds 5,000 answers. Save a smaller selection.';
            } elseif ($plan['write_count']) {
                $saved=llama_research_apply_sites($db,$placeId,$runId,$actor,$plan['version'],true,false,$siteHashes);
                $out['site_answers']=$saved['answers']; $out['sites']=$saved['sites'];
            }
        } catch (Throwable $e) {
            llama_log_caught_exception($e,'research.direct_save_sites');
            $out['errors'][]='Site answers could not be saved. Their approval is retained; retry the saved suggestions.';
        }
    }
    $states=llama_research_review_states($db,$runId,$proposals);
    foreach ($hashes as $hash) {
        if (!empty($states[$hash]['applied_at'])) $out['saved_proposals']++;
        else $out['remaining']++;
    }
    return $out;
}
