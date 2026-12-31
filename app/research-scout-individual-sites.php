<?php
declare(strict_types=1);
require_once __DIR__ . '/research-scout-apply-sites.php';

/** Read all confirmed aliases, never a partial group or a name match. */
function llama_research_individual_source_records(PDOStatement $siteStmt,PDOStatement $attrStmt,array $model,array $linked): array
{
    $primary = (string)($model['ridb_site_id'] ?? '');
    if (!preg_match('/^[0-9]{1,20}$/D',$primary)) throw new InvalidArgumentException('No RIDB Site source');
    $group = $model['ridb_source_group'] ?? [];
    if ($group && (!isset($group['site:'.$primary]) || count($group)>50))
        throw new InvalidArgumentException('Confirmed source group is incomplete');
    $ids = $group ? array_map(static fn($key)=>substr($key,5),array_keys($group)) : [$primary];
    $records = []; $total = 0;
    foreach ($ids as $id) {
        if ($id!==$primary && $group) {
            $snapshot=json_decode((string)($group['site:'.$id]['source_snapshot']??''),true);
            if (($snapshot['review_kind']??'')==='current_inventory_authority') continue;
        }
        if (!preg_match('/^[0-9]{1,20}$/D',$id)) throw new InvalidArgumentException('Invalid RIDB source ID');
        $siteStmt->execute([$id]);
        $found = $siteStmt->fetchAll(PDO::FETCH_ASSOC);
        $record = count($found)===1 ? $found[0] : null;
        if (!$record || !in_array((string)$record['ridb_facility_id'],$linked,true))
            throw new InvalidArgumentException('Cache missing, ambiguous, or not linked to this Place');
        $facility = (string)$record['ridb_facility_id'];
        $raw = json_decode((string)$record['source_json'],true);
        if (!is_array($raw) || (string)llama_ridb_record_value($raw,['CampsiteID','campsiteID'],'') !== $id
            || llama_ridb_site_management_record($raw))
            throw new InvalidArgumentException('Cached Site identity mismatch');
        if ($group && !llama_ridb_site_link_matches($group['site:'.$id],$raw,$facility))
            throw new InvalidArgumentException('Confirmed source identity changed; review the Site group');
        $attrStmt->execute([$id]);
        $attrs = $attrStmt->fetchAll(PDO::FETCH_ASSOC);
        if ($group) {
            $embedded = $raw['ATTRIBUTES'] ?? $raw['Attributes'] ?? $raw['attributes'] ?? [];
            if (is_array($embedded)) foreach ($embedded as $attribute) {
                if (!is_array($attribute)) continue;
                $attrs[] = ['attribute_name'=>llama_ridb_record_value($attribute,['AttributeName','AttributeKey','attributeName'],''),
                    'attribute_value'=>llama_ridb_record_value($attribute,['AttributeValue','AttributeText','attributeValue'],'')];
            }
        }
        $total += count($attrs);
        if (count($attrs)>1000 || $total>5000) throw new InvalidArgumentException('Cached attribute limit exceeded');
        $records[$id] = ['raw'=>$raw,'attrs'=>$attrs,'facility'=>$facility,
            'label'=>'Cached RIDB facility #'.$facility.' / Site #'.$id];
    }
    return $records;
}

/** Fetch public structured data only through the existing official RIDB API.
 * Each returned record must match the confirmed Site and linked facility.
 * Keep cached evidence alongside the fresh response so disagreements are withheld.
 */
function llama_research_individual_fresh_records(array $records,array $model,?callable $fetch=null): array
{
    require_once __DIR__ . '/ridb.php';
    $fetch ??= static fn(string $id): array => llama_ridb_response_record(llama_ridb_campsite($id));
    if (!$records || count($records)>4) throw new InvalidArgumentException('Official refresh requires a bounded confirmed Site identity.');
    $fresh=[];
    foreach ($records as $id=>$record) {
        $id=(string)$id;
        if (!preg_match('/^[0-9]{1,20}$/D',$id)) throw new InvalidArgumentException('Invalid RIDB Site identifier.');
        $raw=$fetch($id);
        $facility=(string)llama_ridb_record_value($raw,['FacilityID','facilityID','facilityId'],'');
        if ((string)llama_ridb_record_value($raw,['CampsiteID','campsiteID'],'')!==$id
            || $facility!==$record['facility'] || llama_ridb_site_management_record($raw))
            throw new InvalidArgumentException('Official Site response identity does not match the linked Site.');
        $link=$model['ridb_source_group']['site:'.$id]??null;
        if ($link && !llama_ridb_site_link_matches($link,$raw,$facility))
            throw new InvalidArgumentException('Official Site identity changed; review the source group.');
        if (count(llama_ridb_site_attribute_rows($raw,[]))>1000)
            throw new InvalidArgumentException('Official Site response has too many attributes.');
        $fresh['official:'.$id]=['raw'=>$raw,'attrs'=>[],'facility'=>$facility,
            'label'=>'Official RIDB API facility #'.$facility.' / Site #'.$id];
    }
    return $records+$fresh;
}

/** Match production and cache only by verified source identity, never Site name. */
function llama_research_individual_preview(PDO $db,PDO $cache,int $placeId,int $selected=0,?array $models=null,bool $officialRefresh=false): array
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
        try {
            $records = llama_research_individual_source_records($siteStmt,$attrStmt,$model,$linked);
        } catch (InvalidArgumentException $e) { $statuses[$id] = $e->getMessage(); continue; }
        $facility = $records[$sourceId]['facility'];
        $refreshStatus='';
        if ($officialRefresh) {
            try { $records=llama_research_individual_fresh_records($records,$model); $refreshStatus='; official RIDB API checked'; }
            catch (Throwable $e) { $refreshStatus='; official RIDB API unavailable or identity unresolved; cached facts retained'; }
        }
        $extracted = llama_ridb_site_answer_extract($records);
        $facts = $extracted['facts'];
        $form = admin_place_site_applicability_input($model['values']);
        $form['type'] = (string)$model['place_type'];
        $candidates = [];
        $alreadyRecorded = 0;
        foreach ($facts as $key=>$fact) {
            $question = $fields[$key] ?? null;
            if (!$question) continue;
            if (array_key_exists($key,$model['values']) || array_key_exists($key,$model['overrides'])
                || array_key_exists($key,$model['baseline']) || array_key_exists($key,$model['imported'])) {
                $alreadyRecorded++;
                continue;
            }
            try {
                if (strlen($fact['evidence'])>1500 || (in_array($question['type'],['tri','select'],true)
                    && !array_key_exists($fact['value'],$question['options']))) continue;
                $parsed = llama_place_report_parse_answer(llama_report_question($key),$fact['value']);
                if ($parsed['state'] !== 'answered') continue;
                $answerLabel=is_array($parsed['value'])
                    ? implode(', ',array_map(static fn($value)=>(string)($question['options'][$value]??$value),$parsed['value']))
                    : (string)($question['options'][$fact['value']] ?? $parsed['value']);
                $candidates[$key] = ['key'=>$key,'scope'=>'site','label'=>$question['label'],'value'=>$fact['value'],
                    'answer_label'=>$answerLabel,
                    'evidence'=>$fact['evidence'],'source_label'=>$fact['source_label'],
                    'source_url'=>'','external'=>false,'site_id'=>(int)$id,'site_label'=>$model['label'],
                    'ridb_site_id'=>$sourceId,'ridb_facility_id'=>$facility];
                if (isset($model['ridb_group_identity'])) $candidates[$key]['ridb_group_identity'] = $model['ridb_group_identity'];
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
        $statuses[$id] = count($candidates).' missing supported answers; '.count($facts).' cached facts extracted; '.$alreadyRecorded.' already present'
            . $refreshStatus . (count($records)>1 ? ' from '.count($records).' source records; '.count($extracted['blocked']).' conflicting or unresolved fields withheld' : '');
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
