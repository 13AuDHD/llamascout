<?php
declare(strict_types=1);
require_once __DIR__ . '/research-scout-runs.php';
require_once __DIR__ . '/admin-campsite-pricing.php';

/** Preserve the full available passage with its qualifiers. A quoted fee is
 * not a rate card, and a dated notice is not proof of current availability. */
function llama_research_rates_findings(array $sources): array
{
    $findings = [];
    $seen = [];
    $remaining = 42000;
    $omitted = false;
    foreach ($sources as $source) {
        $label = (string)($source['label'] ?? '');
        $text = (string)($source['text'] ?? '');
        if ($text === '') continue;
        $tags = [];
        if (preg_match('/\b(?:fees?|prices?|pricing|rates?|charges?|costs?|free camping|no charge|no fee)\b|\$\s*\d/i',$text)) $tags[] = 'fees';
        if (preg_match('/\b(?:closed|closure|closures|closing|reopen(?:s|ed|ing)?|shut down|not open|unavailable)\b/i',$text)) $tags[] = 'closures';
        if (preg_match('/\b(?:seasons?|seasonal|year.round|winter|summer|spring|fall|autumn|open(?:s|ing)? (?:from|through|until|on|between))\b/i',$text)) $tags[] = 'seasons';
        if (preg_match('/\b(?:reservations?|reservable|first[\s-]+come|first[\s-]+served|fcfs|walk[\s-]+up|advance booking)\b/i',$text)) $tags[] = 'reservations';
        if (!$tags) continue;
        $hash = hash('sha256',$text);
        if (isset($seen[$hash])) {
            $findings[$seen[$hash]]['source_label'] .= '; '.$label;
            continue;
        }
        if (strlen($text)>$remaining || count($findings)>=60) { $omitted = true; continue; }
        $remaining -= strlen($text);
        // Display monetary expressions verbatim, including ranges and units.
        // Do not turn an extra-vehicle, reservation or group fee into a nightly rate.
        preg_match_all('/\$\s*\d{1,6}(?:,\d{3})*(?:\.\d{1,2})?(?:\s*(?:-|–|—|to)\s*\$?\s*\d{1,6}(?:,\d{3})*(?:\.\d{1,2})?)?(?:\s*(?:\/|per\s+|a\s+)(?:night|day|week|month|stay|person|vehicle|site|season)\b)?/iu',$text,$amounts);
        $seen[$hash] = count($findings);
        $findings[] = ['source_label'=>$label,'evidence'=>$text,'tags'=>$tags,
            'amounts'=>array_slice(array_values(array_unique($amounts[0] ?? [])),0,40)];
    }
    return ['findings'=>$findings,'omitted'=>$omitted];
}

function llama_research_rates_context(PDO $db,int $placeId,array $refresh=[]): array
{
    $context = llama_research_pilot_context($db,$placeId,$refresh);
    $scan = llama_research_rates_findings($context['sources']);
    return ['id'=>$placeId,'name'=>$context['name'],'site_count'=>$context['site_count'],
        'findings'=>$scan['findings'],'omitted'=>$scan['omitted'],
        'cache_status'=>$context['cache_status'],'ridb_statuses'=>$context['ridb_statuses']];
}

/** Read the current canonical pricing and closure records without changing them. */
function llama_research_rates_current(PDO $db,int $placeId): array
{
    $doc = llama_pricing_document($db,['id'=>$placeId]);
    $answers = llama_place_report_current_place_answers($db,$placeId);
    $facts = [];
    foreach (['seasonal_closure','season_ends','season_begins','reservation_required','reservation_fee',
        'extra_vehicle_fee','membership_fee','check_in_required','check_in_begins','check_out_required','checkout_ends'] as $key) {
        $field = llama_report_question($key);
        $answer = $answers[$key] ?? [];
        if (!$field || empty($answer['recorded'])) continue;
        $value = llama_place_report_answer_form_value($field,$answer['value'] ?? null,($answer['state'] ?? '') === 'unknown');
        $facts[] = ['label'=>$field['label'],'value'=>($answer['state'] ?? '') === 'unknown'
            ? 'Unknown' : (string)($field['options'][$value] ?? $value)];
    }
    return ['invalid'=>!empty($doc['invalid']),'profile'=>$doc['profile'],'rows'=>$doc['rows'],
        'seasons'=>llama_seasons_for_place($db,$placeId,true),'facts'=>$facts];
}

function llama_research_rates_save(PDO $db,int $placeId,int $actor,array $context,string $version): string
{
    if (($context['id'] ?? 0) !== $placeId || $actor<1 || !$context['findings']
        || !preg_match('/^[a-f0-9]{64}$/D',$version) || !hash_equals(llama_research_run_hash($context),$version)) {
        throw new InvalidArgumentException('Source evidence changed. Review the current scan before saving.');
    }
    $result = ['proposals'=>[],'diagnostics'=>['questions'=>[],'counts'=>[],'returned'=>0,'unrecognized'=>0],
        'input_tokens'=>0,'output_tokens'=>0,'estimated_microusd'=>0,'web_calls'=>0,'web_mode'=>false,'request_ids'=>[],
        'rate_closure_findings'=>$context['findings'],'rate_closure_omitted'=>$context['omitted'],
        'rate_closure_cache_status'=>$context['cache_status']];
    $db->beginTransaction();
    try {
        $id = llama_research_run_start($db,$placeId,$actor,'local',$context,'ridb-rates');
        llama_research_run_save($db,$placeId,$id,$result,'completed');
        $db->commit();
        return $id;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
