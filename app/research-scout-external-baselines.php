<?php
declare(strict_types=1);

require_once __DIR__ . '/research-scout-apply-rates.php';

/** Explicit published campground-wide values, never individual visitor reviews
 * or synthetic Scout observations. */
function llama_research_coverage_carriers(): array
{
    return ['connectivity_verizon'=>'Verizon','connectivity_att'=>'AT&T',
        'connectivity_t_mobile'=>'T-Mobile','connectivity_other_cell'=>'Sprint'];
}

function llama_research_coverage_score(string $raw): ?int
{
    if (!preg_match('/^(?:[0-3](?:\.[0-9])?|4(?:\.0)?)$/D',$raw)) return null;
    $tenths=(int)round((float)$raw*10);
    return $tenths<=5?0:($tenths<=15?1:($tenths<=25?2:($tenths<=35?3:4)));
}

/** A public exact tab must have been returned by the provider, not simply
 * constructed from the facility ID after a search on an unrelated page. */
function llama_research_exact_tab(mixed $url,array $linkedIds,string $tab): bool
{
    if (!llama_research_pilot_web_url($url)) return false;
    $p=parse_url($url);
    return in_array(strtolower($p['host']??''),['www.recreation.gov','recreation.gov'],true)
        && ($p['query']??'')==='tab='.$tab && !isset($p['fragment'])
        && preg_match('~^/camping/campgrounds/([0-9]{1,20})/?$~D',(string)($p['path']??''),$m)
        && in_array($m[1],$linkedIds,true);
}

function llama_research_external_pages(array $linkedIds,string $tab): array
{
    $urls=[];
    foreach ($linkedIds as $id) if (preg_match('/^[0-9]{1,20}$/D',(string)$id))
        $urls[]='https://www.recreation.gov/camping/campgrounds/'.$id.'?tab='.$tab;
    return $urls;
}

/** Validate source-reported score and count as a single row. The raw score
 * is retained for attribution; conversion is deterministic, not model output. */
function llama_research_coverage_item(array $row,array $ctx,array $sources): ?array
{
    $key=$row['key'];$carrier=llama_research_coverage_carriers()[$key]??null;
    $url=$row['source_url'];
    if (!$carrier || $row['reference']!==$carrier || count($ctx['ridb_ids']??[])!==1
        || empty($ctx['research_coverage']) || !isset($sources[$url])
        || !llama_research_exact_tab($url,$ctx['ridb_ids'],'ratings')) return null;
    $data=json_decode($row['value'],true);
    if (!is_array($data) || !is_string($data['average']??null) || !is_int($data['reports']??null)
        || $data['reports']<1 || $data['reports']>10000000) return null;
    $score=llama_research_coverage_score($data['average']);
    $evidence=trim($row['evidence']);
    if ($score===null || strlen($evidence)>400
        || !preg_match('/\b'.preg_quote($carrier,'/').'\b/i',$evidence)
        || !preg_match('/(?<![0-9.])'.preg_quote($data['average'],'/').'(?![0-9.])/',$evidence)
        || !preg_match('/(?<![0-9])'.preg_quote((string)$data['reports'],'/').'\s+(?:reviews?|reports?|ratings?)(?![a-z])/i',$evidence)) return null;
    return ['key'=>$key,'carrier'=>$carrier,'average'=>$data['average'],'reports'=>$data['reports'],
        'score'=>$score,'source_url'=>$url,'evidence'=>$evidence];
}

/** Convert a simple published base rate into the existing rate review schema.
 * All date-qualified, extra, range, or variable prices stay outside this
 * base-rate path. Never relabel a general nightly range as a specific price. */
function llama_research_base_rate_item(array $row,array $ctx,array $sources): ?array
{
    if ($row['key']!=='base_nightly_rate' || empty($ctx['research_base_pricing'])
        || count($ctx['ridb_ids']??[])!==1) return null;
    $target=trim($row['reference']);$amount=trim($row['value']);$evidence=trim($row['evidence']);$url=$row['source_url'];
    if ($target==='' || strlen($target)>100 || strlen($evidence)>400
        || stripos($evidence,$target)===false || !llama_research_rates_ai_amount_supported($amount,$evidence)
        || !preg_match('/(?:\bper\s+night\b|\/\s*night\b|\ba\s+night\b|\bnightly\b)/i',$evidence)
        || preg_match('/\b(?:weekends?|weekdays?|holidays?|except|unless|additional|discount|subject to|starting at|from\s+\$|up to|per person|per vehicle|seasonal|summer|winter|spring|fall|autumn|peak|off.season|20[0-9]{2})\b/i',$evidence)
        || preg_match('/\$\s*\d+(?:\.\d{1,2})?\s*(?:-|–|—|to)\s*\$?\s*\d/u',$evidence)) return null;
    $sourceLabel=null;$priority=0;
    if ($url!=='') {
        if (!isset($sources[$url])) return null;
        if (llama_research_exact_tab($url,$ctx['ridb_ids'],'seasons')) $priority=3;
        elseif (llama_research_rate_source_bound($url,[],$ctx['official_web_pages']??[])) $priority=2;
        else return null;
        $sourceLabel='Official webpage: '.$url;
    } else {
        $sourceLabel=llama_research_broad_cached_source($ctx,$evidence);
        if (!$sourceLabel) return null;
        $priority=1;
    }
    $scope=in_array(strtolower($target),['all sites','all campsites','campground','entire campground','each campsite','each site'],true)?'whole_place':'site_group';
    $item=['kind'=>'rate','scope'=>$scope,'target'=>$target,'fee_kind'=>'camping','amount_min'=>$amount,'amount_max'=>$amount,
        'unit'=>'night','date_kind'=>'none','start'=>'','end'=>'','reservation_method'=>'none','qualifiers'=>'',
        'source_index'=>-1,'source_label'=>$sourceLabel,'evidence'=>$evidence];
    if ($url!=='') $item['source_url']=$url;
    $category=llama_research_rates_category($item);
    if ($category===null) return null;
    return ['category'=>$category,'priority'=>$priority,'item'=>$item];
}

/** Highest-priority source for each exact group wins. Equal-priority
 * disagreements are kept for the existing conflict-aware pricing planner.
 * Different target scopes are never silently reconciled. */
function llama_research_prefer_base_rates(array $candidates): array
{
    $best=[];$items=[];
    foreach ($candidates as $candidate) {
        $key=$candidate['category'];$priority=$candidate['priority'];
        if (!isset($best[$key]) || $priority>$best[$key]) {
            $best[$key]=$priority;$items[$key]=[];
        }
        if ($priority===$best[$key]) {
            $item=$candidate['item'];$amount=(string)(float)$item['amount_min'];
            $items[$key][$amount]=$item;
        }
    }
    return array_merge(...array_values($items));
}

/** Save a derived, zero-additional-cost rate review run before applying any
 * findings. Reuse the existing audited price planner and canonical writer. */
function llama_research_apply_base_rates(PDO $db,int $placeId,int $actor,string $parentRun,array $context,array $items): array
{
    if (!$items) return ['run_id'=>'','applied'=>0,'remaining'=>0];
    $result=llama_research_batch_empty();
    $result['rate_closure_proposals']=$items;
    $result['rate_closure_evidence_run']=$parentRun;
    $runId=llama_research_run_start($db,$placeId,$actor,'local',$context,'gpt-6-luna-rates');
    try { llama_research_run_save($db,$placeId,$runId,$result,'completed'); }
    catch (Throwable $e) { llama_research_run_fail($db,$placeId,$runId);throw $e; }
    $run=llama_research_run_get($db,$placeId,$runId);
    $hashes=array_keys(llama_research_rates_review_proposals($result));
    $out=llama_research_batch_apply_rates($db,$placeId,$actor,['run_id'=>$runId,'hashes'=>$hashes],$run);
    return ['run_id'=>$runId]+$out;
}
