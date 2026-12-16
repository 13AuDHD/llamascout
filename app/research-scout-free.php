<?php
declare(strict_types=1);

require_once __DIR__ . '/research-scout-enrichment.php';

/** Literal, independently useful answers from public official passages.
 * No AI request, no network scraper, no guess from missing data. */
function llama_research_free_text_rows(array $ctx,string $text,string $url=''): array
{
    $rows=[];
    $add=static function(int $target,string $key,string $value,string $evidence,string $reference='') use (&$rows,$url,$ctx):void {
        if (strlen($evidence)<4 || strlen($evidence)>400) return;
        if ($target===0 && !isset($ctx['place_fields'][$key])) return;
        if ($target===-1 && !isset(llama_research_broad_universal_fields($ctx)[$key])) return;
        $rows[]=['target_id'=>$target,'reference'=>$reference,'key'=>$key,'value'=>$value,'evidence'=>$evidence,'source_url'=>$url];
    };
    $sentences=preg_split('/(?<=[.!?])\s+|\n+/u',$text)?:[];
    foreach ($sentences as $sentence) {
        $sentence=trim($sentence);
        if ($sentence==='' || strlen($sentence)>400) continue;
        foreach (llama_research_universal_values($sentence) as $key=>$value) $add(-1,$key,$value,$sentence);
        if (preg_match('/^(?:you may stay up to|maximum (?:consecutive )?stay(?: is| of|:)?|(?:camping|stay) limit(?: is|:)?|stays? (?:are|is) limited to)\s+([1-9][0-9]?)\s+nights?\b/i',$sentence,$m)) {
            $add(0,'overnight_camping_allowed','1',$sentence);
            $add(0,'stay_limit_days',$m[1].' nights',$sentence);
        }
        // Require explicit positive language. A mention or a generic rule
        // about another location is not evidence of a facility amenity.
        if (!preg_match('/\b(?:no|not|without|closed|except|unless|may|nearby|outside|seasonal|sometimes)\b/i',$sentence)) {
            if (preg_match('/^(?:vault|pit) toilets?(?:\(s\))?(?:\s*[.!]?|\s+(?:are\s+)?(?:provided|available)[.!]?|\s*,.+\bare provided[.!]?)$/iD',$sentence))
                $add(0,'amenity_toilets','pit',$sentence);
            if (preg_match('/^(?:flush) toilets?(?:\(s\))?(?:\s*[.!]?|\s+(?:are\s+)?(?:provided|available)[.!]?)$/iD',$sentence))
                $add(0,'amenity_toilets','flush',$sentence);
            if (preg_match('/\b(?:potable|drinking) water (?:is )?(?:available|provided)\b/i',$sentence))
                $add(0,'amenity_potable_water','1',$sentence);
            if (preg_match('/\b(?:trash collection|trash service|trash bins|dumpsters) (?:is |are )?provided\b/i',$sentence))
                $add(0,'amenity_trash','1',$sentence);
            if (preg_match('/^(?:dogs|pets) must be on (?:a )?(?:hand-held |handheld )?leash[.!]?$/iD',$sentence)) {
                $add(0,'pets_allowed','1',$sentence);
                $add(0,'dogs_required_to_be_leashed','1',$sentence);
            }
        }
    }
    if (!empty($ctx['research_base_pricing']) && ($url==='' || llama_research_exact_tab($url,$ctx['ridb_ids']??[],'seasons')
        || llama_research_rate_source_bound($url,[],$ctx['official_web_pages']??[]))) {
        // Accept simple complete rows only. A conditional or date-qualified
        // row is deliberately not converted into an unconditional base rate.
        foreach (preg_split('/\R/u',$text)?:[] as $line) {
            $line=trim($line);
            if (preg_match('/^(?:(?:overnight use|overnight camping)\s*:\s*)?((?:single|double|group|standard electric|standard nonelectric|all) (?:camp)?sites?)\s*:\s*\$\s*([0-9]{1,6}(?:\.[0-9]{1,2})?)\s*(?:per\s+night|\/\s*night|a\s+night)[.!]?$/iD',$line,$m))
                $add(-2,'base_nightly_rate',$m[2],$line,$m[1]);
        }
    }
    if ($url!=='' && llama_research_exact_tab($url,$ctx['ridb_ids']??[],'ratings') && !empty($ctx['research_coverage'])) {
        // The copied public Mobile Coverage table is not the individual
        // review feed. Only its labeled aggregate rows are eligible.
        $section=preg_split('/\bMobile Coverage\b/i',$text,2);
        if (count($section)===2) {
            $body=preg_split('/\b(?:Sort by|Most Recent|Guest Reviews)\b/i',$section[1],2)[0];
            foreach (llama_research_coverage_carriers() as $key=>$carrier) {
                $pattern='/\b'.preg_quote($carrier,'/').'\s*\(\s*([0-9]{1,7})\s+(?:reviews?|reports?|ratings?)\s*\)\s*([0-4](?:\.[0-9])?)(?![0-9.])/iu';
                if (preg_match_all($pattern,$body,$matches,PREG_SET_ORDER)!==1) continue;
                $m=$matches[0];
                $evidence=preg_replace('/\s+/u',' ',$m[0])??'';
                $add(-3,$key,json_encode(['average'=>$m[2],'reports'=>(int)$m[1]],JSON_THROW_ON_ERROR),$evidence,$carrier);
            }
        }
    }
    return $rows;
}

/** Only current bound official pages may be selected for supplied text.
 * This is administrator-provided evidence, not a claim of provider access. */
function llama_research_free_source_pages(array $ctx): array
{
    if (count($ctx['ridb_ids']??[])!==1) return [];
    $id=$ctx['ridb_ids'][0];
    if (!preg_match('/^[0-9]{1,20}$/D',(string)$id)) return [];
    $base='https://www.recreation.gov/camping/campgrounds/'.$id;
    $pages=[$base=>'Recreation.gov facility information and rules',
        $base.'?tab=seasons'=>'Recreation.gov Seasons & Fees',
        $base.'?tab=ratings'=>'Recreation.gov Mobile Coverage'];
    foreach ($ctx['official_web_pages']??[] as $page) {
        if (llama_research_pilot_web_url($page['url']??null)) $pages[$page['url']]='Official agency page: '.$page['url'];
    }
    return $pages;
}

function llama_research_free_result(array $ctx,string $url='',string $text=''): array
{
    $rows=[];
    if (count($ctx['ridb_ids']??[])===1) {
        foreach ($ctx['cached_sources']??[] as $source) {
            if (!preg_match('/^(?:Cached RIDB |Fresh RIDB |RIDB )/D',(string)($source['label']??''))) continue;
            $rows=array_merge($rows,llama_research_free_text_rows($ctx,(string)($source['text']??'')));
        }
    }
    $sources=[];
    if ($text!=='' || $url!=='') {
        if (!isset(llama_research_free_source_pages($ctx)[$url]) || strlen($text)>60000 || trim($text)==='')
            throw new InvalidArgumentException('Choose a linked official page and supply its visible text (up to 60,000 bytes).');
        $text=llama_research_pilot_plain_text($text);
        $rows=array_merge($rows,llama_research_free_text_rows($ctx,$text,$url));
        $sources[]=$url;
    }
    $result=llama_research_broad_validate($ctx,['proposals'=>$rows],$sources);
    foreach ($result['proposals'] as &$p) {
        if ($url!=='' && $p['source_url']===$url) $p['source_label']='Administrator-supplied official page text: '.$url.'; '.$p['source_label'];
    }
    unset($p);
    foreach ($result['base_rate_proposals']??[] as $i=>$rate) {
        if ($url!=='' && ($rate['source_url']??'')===$url) $result['base_rate_proposals'][$i]['source_label']='Administrator-supplied official page text: '.$url;
    }
    $result['free_source_scan']=true;
    return $result+['input_tokens'=>0,'output_tokens'=>0,'estimated_microusd'=>0,'web_calls'=>0,'web_mode'=>false,'request_ids'=>[]];
}

function llama_research_free_run(PDO $db,int $placeId,int $actor,array $ctx,string $url='',string $text=''): array
{
    $result=llama_research_free_result($ctx,$url,$text);
    $runId=llama_research_run_start($db,$placeId,$actor,'local',$ctx,'ridb-structured');
    try { llama_research_run_save($db,$placeId,$runId,$result,'completed'); }
    catch (Throwable $e) { llama_research_run_fail($db,$placeId,$runId);throw $e; }
    $applied=llama_research_enrichment_apply($db,$placeId,$actor,$runId);
    $prices=llama_research_apply_base_rates($db,$placeId,$actor,$runId,$ctx,$result['base_rate_proposals']??[]);
    return ['run_id'=>$runId,'applied'=>$applied,'prices'=>$prices];
}
