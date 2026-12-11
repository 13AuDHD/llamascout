<?php
declare(strict_types=1);
require_once __DIR__ . '/research-scout-individual-sites.php';

/** Local public evidence only. Already extractable structured facts and
 * explicitly ambiguous repeated attributes are excluded from AI candidates. */
function llama_research_site_ai_evidence(array $raw,array $attrs,array $fields,array $identity): array
{
    $extra = [
        'parking_grade'=>['parking_grade'],'parking_type'=>['pull_through','back_in','double_driveway'],
        'hike_in_distance'=>['hike_in_distance_feet'],
    ];
    $extracted = llama_ridb_site_answer_extract([['raw'=>$raw,'attrs'=>$attrs]]);
    $structured = $extracted['facts'];
    foreach ($structured + $extracted['blocked'] as $key=>$_) unset($fields[$key]);
    $groups = [];
    foreach ($attrs as $attr) {
        $name = trim((string)($attr['attribute_name'] ?? ''));
        $value = trim((string)($attr['attribute_value'] ?? ''));
        if ($name === '' || $value === '') continue;
        $canonical = llama_ridb_normalization_match($name)['canonical'] ?? '';
        $keys = array_keys(llama_ridb_site_answer_entries($name,$value));
        if (!$keys) $keys = $extra[$canonical] ?? [];
        foreach ($keys as $key) {
            $groups[$key][] = ['name'=>$name,'value'=>$value,'canonical'=>$canonical];
        }
    }
    // A repeated source field with incompatible values is not a question
    // for the model to settle. An explicit Unknown is not a gap to infer.
    foreach ($groups as $key=>$rows) {
        $values = array_unique(array_map(static fn(array $row): string => strtolower(trim($row['value'])),$rows));
        if (count($values)>1 || array_intersect($values,['unknown','n/a','na','not applicable','not known','unspecified'])) {
            unset($fields[$key]);
        }
    }
    $sources = []; $seen = []; $remaining = 24000; $truncated = false;
    $prefix = 'Cached RIDB facility #'.$identity['ridb_facility_id'].' / Site #'.$identity['ridb_site_id'];
    $add = static function(string $label,string $rawText) use (&$sources,&$seen,&$remaining,&$truncated,$prefix): void {
        $text = llama_research_pilot_plain_text($rawText);
        if ($text === '' || isset($seen[$text])) return;
        if (strlen($text)>$remaining) { $truncated = true; return; }
        $seen[$text] = true;
        $remaining -= strlen($text);
        $sources[] = ['label'=>$prefix.' / '.$label,'text'=>$text];
    };
    // These keys are optional in the cache. Never send the whole source JSON.
    foreach (['CampsiteImportantNotices'=>'Important notices','CampsiteDescription'=>'Site description',
        'CampsiteNotes'=>'Site notes'] as $key=>$label) {
        $value = llama_ridb_record_value($raw,[$key,lcfirst($key)],'');
        if (is_string($value)) $add($label,$value);
    }
    foreach ($attrs as $attr) {
        $name = trim((string)($attr['attribute_name'] ?? ''));
        $value = trim((string)($attr['attribute_value'] ?? ''));
        if ($name === '' || $value === '') continue;
        $canonical = llama_ridb_normalization_match($name)['canonical'] ?? '';
        $keys = array_keys(llama_ridb_site_answer_entries($name,$value));
        if (!$keys) $keys = $extra[$canonical] ?? [];
        if (array_intersect($keys,array_keys($fields))
            || in_array(strtolower($name),['site notes','campsite notes','site description','campsite description',
                'site restrictions','campsite restrictions','important notices'],true)) {
            $add('Attribute',$name.': '.$value);
        }
    }
    return ['sources'=>$sources,'fields'=>$fields,'structured_count'=>count($structured),'truncated'=>$truncated];
}

/** One bounded AI context per physical Site, not per reservation record. */
function llama_research_site_ai_group_evidence(array $records,array $fields,array $identity): array
{
    $combined = llama_ridb_site_answer_extract($records);
    foreach ($combined['facts'] + $combined['blocked'] as $key=>$_) unset($fields[$key]);
    $attrs = [];
    foreach ($records as $record) $attrs = array_merge($attrs,$record['attrs']);
    $screen = llama_research_site_ai_evidence([],$attrs,$fields,$identity);
    $fields = $screen['fields'];
    $sources = []; $seen = []; $remaining = 24000; $truncated = false;
    foreach ($records as $id=>$record) {
        $one = llama_research_site_ai_evidence($record['raw'],$record['attrs'],$fields,[
            'ridb_site_id'=>(string)$id,'ridb_facility_id'=>$record['facility']]);
        $fields = array_intersect_key($fields,$one['fields']);
        $truncated = $truncated || $one['truncated'];
        foreach ($one['sources'] as $source) {
            $text = $source['text'];
            if (isset($seen[$text])) continue;
            if (strlen($text)>$remaining) { $truncated = true; continue; }
            $remaining -= strlen($text);
            $seen[$text] = true;
            $sources[] = $source;
        }
    }
    return ['sources'=>$sources,'fields'=>$fields,'structured_count'=>count($combined['facts']),'truncated'=>$truncated];
}

function llama_research_site_ai_context(PDO $db,PDO $cache,int $placeId,int $siteId,?array $models=null): array
{
    if ($placeId<1 || $siteId<1) throw new InvalidArgumentException('Choose one individual Site.');
    $place = admin_place_get($db,$placeId);
    if (!$place) throw new InvalidArgumentException('Place not found.');
    $models ??= llama_research_apply_site_models($db,$placeId);
    $model = $models[$siteId] ?? null;
    if (!$model) throw new InvalidArgumentException('Site is not active at this Place.');
    $sourceId = $model['ridb_site_id'];
    $stmt = $cache->prepare('SELECT ridb_campsite_id,ridb_facility_id,source_json FROM ridb_campsites
        WHERE ridb_campsite_id=? LIMIT 2');
    $attrStmt = $cache->prepare('SELECT attribute_name,attribute_value FROM ridb_campsite_attributes
        WHERE ridb_campsite_id=? ORDER BY id LIMIT 1001');
    $records = llama_research_individual_source_records($stmt,$attrStmt,$model,$model['ridb_facility_ids']);
    $identity = ['site_id'=>$siteId,'site_label'=>$model['label'],'ridb_site_id'=>$sourceId,
        'ridb_facility_id'=>$records[$sourceId]['facility']];
    if (isset($model['ridb_group_identity'])) {
        $identity['ridb_group_identity'] = $model['ridb_group_identity'];
        $identity['ridb_site_ids'] = array_map('strval',array_keys($records));
    }
    $form = admin_place_site_applicability_input($model['values']);
    $form['type'] = (string)$model['place_type'];
    $fields = llama_research_individual_site_fields();
    foreach ($fields as $key=>$question) {
        if (array_key_exists($key,$model['values']) || array_key_exists($key,$model['overrides'])
            || array_key_exists($key,$model['baseline']) || array_key_exists($key,$model['imported'])
            || !llama_research_question_may_apply($form,llama_report_question($key))) unset($fields[$key]);
    }
    $evidence = llama_research_site_ai_group_evidence($records,$fields,$identity);
    return ['id'=>$placeId,'name'=>(string)$place['name'],'site_count'=>count($models),
        'individual_site'=>$identity,'ridb_id'=>$identity['ridb_facility_id'],'ridb_ids'=>[$identity['ridb_facility_id']],
        'sources'=>$evidence['sources'],'source'=>implode("\n\n",array_column($evidence['sources'],'text')),
        'fields'=>$evidence['fields'],'structured_count'=>$evidence['structured_count'],'truncated'=>$evidence['truncated']];
}

/** Reuse the paid pilot and committed reservation. Caller owns nonce/CSRF.
 * Start a durable run first and never retry automatically. */
function llama_research_site_ai_run(PDO &$db,int $placeId,int $actor,array $context,?callable $runner=null,bool $web=false): string
{
    if (($context['id'] ?? null) !== $placeId || empty($context['individual_site']) || !$context['fields'] || (!$web && $context['source'] === '')) {
        throw new InvalidArgumentException('No eligible individual Site research.');
    }
    $id = llama_research_run_start($db,$placeId,$actor,$web ? 'web' : 'local',$context);
    try {
        $runner ??= static function(array $input) use (&$db,$web): array {
            return $web ? llama_research_pilot_run_workflow($db,$input)
                : llama_research_pilot_run($db,$input,false);
        };
        $result = $runner($context);
        $result['site_target'] = $context['individual_site'];
        llama_research_run_save($db,$placeId,$id,$result,'completed');
        return $id;
    } catch (Throwable $e) {
        try { llama_research_run_fail($db,$placeId,$id); } catch (Throwable $ignored) {}
        throw $e;
    }
}
