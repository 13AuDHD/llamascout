<?php
declare(strict_types=1);
require_once __DIR__ . '/research-scout-apply-sites.php';

/** Match production and cache only by verified source identity, never Site name. */
function llama_research_individual_preview(PDO $db,PDO $cache,int $placeId,int $selected=0,?array $models=null): array
{
    if (!admin_place_get($db,$placeId)) throw new InvalidArgumentException('Place not found.');
    $models ??= llama_research_apply_site_models($db,$placeId);
    if ($selected && !isset($models[$selected])) throw new InvalidArgumentException('Site not found in this Place.');
    $fields = llama_research_individual_site_fields();
    $rows = []; $diagnostics = []; $statuses = []; $proposals = []; $linked = llama_research_pilot_linked_ids($db,$placeId);
    $siteStmt = $cache->prepare('SELECT ridb_campsite_id,ridb_facility_id,source_json FROM ridb_campsites WHERE ridb_campsite_id=? LIMIT 2');
    $attrStmt = $cache->prepare('SELECT attribute_name,attribute_value FROM ridb_campsite_attributes WHERE ridb_campsite_id=? ORDER BY id LIMIT 1001');
    foreach ($models as $id=>$model) {
        if ($selected && $selected !== (int)$id) continue;
        $sourceId = $model['ridb_site_id'];
        if (!preg_match('/^[0-9]{1,20}$/D',$sourceId)) { $statuses[$id] = 'No RIDB Site source'; continue; }
        $siteStmt->execute([$sourceId]);
        $found = $siteStmt->fetchAll(PDO::FETCH_ASSOC);
        $record = count($found) === 1 ? $found[0] : null;
        if (!$record || !in_array((string)$record['ridb_facility_id'],$linked,true)) {
            $statuses[$id] = 'Cache missing, ambiguous, or not linked to this Place'; continue;
        }
        $raw = json_decode((string)$record['source_json'],true);
        if (!is_array($raw) || (string)llama_ridb_record_value($raw,['CampsiteID','campsiteID'],'') !== $sourceId) {
            $statuses[$id] = 'Cached Site identity mismatch'; continue;
        }
        $facility = (string)$record['ridb_facility_id'];
        $attrStmt->execute([$sourceId]);
        $attrs = $attrStmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($attrs)>1000) { $statuses[$id] = 'Attribute limit exceeded'; continue; }
        $facts = llama_research_individual_extract($attrs,$raw);
        $form = admin_place_site_applicability_input($model['values']);
        $form['type'] = (string)$model['place_type'];
        $candidates = [];
        foreach ($facts as $key=>$fact) {
            $question = $fields[$key] ?? null;
            if (!$question || array_key_exists($key,$model['values']) || array_key_exists($key,$model['overrides'])
                || array_key_exists($key,$model['baseline']) || array_key_exists($key,$model['imported'])) continue;
            try {
                if (strlen($fact['evidence'])>1500 || (in_array($question['type'],['tri','select'],true)
                    && !array_key_exists($fact['value'],$question['options']))) continue;
                $parsed = llama_place_report_parse_answer(llama_report_question($key),$fact['value']);
                if ($parsed['state'] !== 'answered') continue;
                $candidates[$key] = ['key'=>$key,'scope'=>'site','label'=>$question['label'],'value'=>$fact['value'],
                    'answer_label'=>(string)($question['options'][$fact['value']] ?? $parsed['value']),
                    'evidence'=>$fact['evidence'],'source_label'=>'Cached RIDB facility #'.$facility.' / Site #'.$sourceId,
                    'source_url'=>'','external'=>false,'site_id'=>(int)$id,'site_label'=>$model['label'],
                    'ridb_site_id'=>$sourceId,'ridb_facility_id'=>$facility];
            } catch (InvalidArgumentException $e) { continue; }
        }
        do {
            $removed = false;
            $effective = array_replace($form,array_column($candidates,'value','key'));
            foreach ($candidates as $key=>$item) {
                if (!llama_place_report_question_applicable($effective,$key)) {
                    unset($candidates[$key]); $removed = true;
                }
            }
        } while ($removed);
        $statuses[$id] = count($candidates).' missing supported answers';
        foreach ($candidates as $key=>$item) {
            $proposals[] = $item;
            $diagnostics['site:'.$id.':'.$key] = ['label'=>$model['label'].': '.$item['label'],'scope'=>'site','status'=>'accepted'];
            if (count($proposals)>500) throw new InvalidArgumentException('More than 500 proposals. Choose an individual Site and scan again.');
        }
    }
    $result = ['proposals'=>$proposals,'diagnostics'=>['returned'=>count($proposals),'unrecognized'=>0,
        'questions'=>$diagnostics,'counts'=>['accepted'=>count($proposals)]],
        'input_tokens'=>0,'output_tokens'=>0,'estimated_microusd'=>0,'web_calls'=>0,'web_mode'=>false,'request_ids'=>[]];
    $context = ['id'=>$placeId,'site_count'=>count($models),'selected_site_id'=>$selected,'proposals'=>$proposals];
    return ['context'=>$context,'result'=>$result,'models'=>$models,'statuses'=>$statuses,
        'version'=>llama_research_run_hash($context)];
}

/** Persist a free local run after an explicit confirmation; no model call. */
function llama_research_individual_save(PDO $db,PDO $cache,int $placeId,int $actor,int $selected,string $version): string
{
    if ($actor<1 || !preg_match('/^[a-f0-9]{64}$/D',$version)) throw new InvalidArgumentException('Review the scan first.');
    $preview = llama_research_individual_preview($db,$cache,$placeId,$selected);
    if (!hash_equals($preview['version'],$version) || !$preview['result']['proposals']) {
        throw new InvalidArgumentException('The source or current Site answers changed. Review the scan again.');
    }
    $db->beginTransaction();
    try {
        $id = llama_research_run_start($db,$placeId,$actor,'local',$preview['context'],'ridb-structured');
        llama_research_run_save($db,$placeId,$id,$preview['result'],'completed');
        $db->commit();
        return $id;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
