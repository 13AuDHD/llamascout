<?php
declare(strict_types=1);

require_once __DIR__ . '/research-scout-reviews.php';

/** Plan against the live canonical and compatibility answers, never against POST values. */
function llama_research_apply_place_plan(array $base,array $current,array $proposals,array $states,array $official=[]): array
{
    $eligible = llama_research_pilot_fields($base,$current,false,$official);
    $broadEligible = llama_research_pilot_fields($base,$current,true,$official);
    $knownOfficial = llama_research_official_known_fields($official);
    $rows = [];
    $input = [];
    $byKey = [];
    $form = llama_place_report_form_input_from_data($base);
    foreach ($current as $key=>$answer) {
        $field = llama_report_question($key);
        if ($field && !empty($answer['recorded'])) {
            $form[$key] = llama_place_report_answer_form_value($field,$answer['value'] ?? null,
                ($answer['state'] ?? '') === 'unknown');
        }
    }
    foreach ($proposals as $hash=>$item) {
        if ($item['scope'] !== 'place') continue;
        $key = $item['key'];
        $state = $states[$hash] ?? [];
        $row = ['key'=>$key,'label'=>$item['label'],'answer_label'=>$item['answer_label'],'status'=>'not_approved'];
        if (!empty($state['applied_at'])) {
            $row['status'] = 'applied';
        } elseif (($state['decision'] ?? 'pending') === 'approved') {
            if (!empty($current[$key]['recorded']) || isset($knownOfficial[$key])
                || llama_place_report_answer_state($base,$key) !== 'unanswered') {
                $row['status'] = 'already_recorded';
            } elseif (!isset((!empty($item['broad_research']) ? $broadEligible : $eligible)[$key])) {
                $row['status'] = 'not_eligible';
            } else {
                $row['status'] = 'invalid_value';
                $question = (!empty($item['broad_research']) ? $broadEligible : $eligible)[$key];
                $field = llama_report_question($key);
                try {
                    if (!$field || !empty($field['derived']) || !in_array('place',(array)($field['report_scopes'] ?? []),true)
                        || (in_array($question['type'],['tri','select'],true) && !array_key_exists($item['value'],$question['options']))
                        || llama_place_report_parse_answer($field,llama_research_proposal_input($field,$item['value']))['state'] !== 'answered') {
                        throw new InvalidArgumentException('Answer no longer matches the question.');
                    }
                    $row['status'] = 'ready';
                    $byKey[$key][] = $hash;
                } catch (InvalidArgumentException $e) { /* Keep invalid candidates out of the write. */ }
            }
        }
        $rows[$hash] = $row;
    }
    foreach ($byKey as $key=>$hashes) {
        if (count($hashes) !== 1) {
            foreach ($hashes as $hash) $rows[$hash]['status'] = 'conflicting';
            continue;
        }
        $input[$key] = llama_research_proposal_input(llama_report_question($key),$proposals[$hashes[0]]['value']);
    }
    // Multiple otherwise eligible proposals can change each other's applicability.
    // Never pass an override or allow an inapplicable child through the publisher.
    do {
        $removed = false;
        $effective = array_replace($form,$input);
        foreach ($input as $key=>$value) {
            if (!llama_place_report_question_applicable($effective,$key)) {
                $rows[$byKey[$key][0]]['status'] = 'not_eligible';
                unset($input[$key]);
                $removed = true;
            }
        }
    } while ($removed);
    ksort($rows);
    ksort($input);
    return ['rows'=>$rows,'input'=>$input,
        'version'=>hash('sha256',serialize([llama_research_review_version($proposals,$states),$rows,$input]))];
}

function llama_research_apply_place_preview(PDO $db,int $placeId,string $runId,?array $selected=null): array
{
    $run = llama_research_run_get($db,$placeId,$runId);
    if (!$run || !is_array($run['result']) || !in_array($run['status'],['completed','partial'],true)) {
        throw new InvalidArgumentException('No saved research results for this Place.');
    }
    $proposals = llama_research_review_proposals($run['result']);
    $states = llama_research_review_states($db,$runId,$proposals);
    if ($selected !== null) $proposals = array_intersect_key($proposals,array_fill_keys($selected,true));
    if (!llama_report_current_store_available($db)) {
        throw new RuntimeException('Canonical current-answer storage is unavailable.');
    }
    return llama_research_apply_place_plan(admin_place_shared_report_data($db,$placeId),
        llama_place_report_current_place_answers($db,$placeId),$proposals,$states,llama_place_facility_public_data($db,$placeId));
}

/** Apply only approved, still-unanswered Place facts in one audited transaction. */
function llama_research_apply_place(PDO $db,int $placeId,string $runId,int $actor,string $version,bool $confirmed,bool $automatic=false,?array $selected=null): int
{
    if ($placeId<1 || $actor<1 || !$confirmed || !preg_match('/^[a-f0-9]{32}$/D',$runId)
        || !preg_match('/^[a-f0-9]{64}$/D',$version)) throw new InvalidArgumentException('Confirm the application preview first.');
    $db->beginTransaction();
    try {
        // Use the same Place lock as the existing Admin questionnaire writer.
        $lock = $db->prepare('SELECT id FROM places WHERE id=? FOR UPDATE');
        $lock->execute([$placeId]);
        if (!$lock->fetchColumn()) throw new InvalidArgumentException('Place not found.');
        $lock = $db->prepare('SELECT run_id FROM research_scout_runs WHERE run_id=? AND place_id=? FOR UPDATE');
        $lock->execute([$runId,$placeId]);
        if (!$lock->fetchColumn()) throw new InvalidArgumentException('Saved research not found for this Place.');
        $plan = llama_research_apply_place_preview($db,$placeId,$runId,$selected);
        if (!hash_equals($plan['version'],$version)) {
            throw new InvalidArgumentException('Answers, approvals or applicability changed. Review the new preview before applying.');
        }
        if (!$plan['input']) throw new InvalidArgumentException('No approved unanswered Place answers are ready.');
        // Reuse the canonical shared Place save path. No Site or applicability override inputs.
        admin_place_save_shared_report($db,$actor,$placeId,$plan['input']);
        $after = llama_place_report_current_place_answers($db,$placeId);
        $mark = $db->prepare("UPDATE research_scout_reviews SET applied_at=UTC_TIMESTAMP(),applied_by_user_id=?
            WHERE run_id=? AND proposal_hash=? AND decision='approved' AND applied_at IS NULL");
        $applied = [];
        foreach ($plan['rows'] as $hash=>$row) {
            if ($row['status'] !== 'ready') continue;
            $key = $row['key'];
            $field = llama_report_question($key);
            $expected = llama_place_report_parse_answer($field,$plan['input'][$key])['value'];
            if (empty($after[$key]['recorded']) || ($after[$key]['state'] ?? '') !== 'answered'
                || !llama_place_report_values_equal($after[$key]['value'],$expected,$field)) {
                throw new RuntimeException('Canonical answer verification failed.');
            }
            $mark->execute([$actor,$runId,$hash]);
            if ($mark->rowCount() !== 1) throw new RuntimeException('Application state changed.');
            $applied[] = ['proposal_hash'=>$hash,'key'=>$key,'value'=>$plan['input'][$key]];
        }
        admin_users_audit($db,$actor,null,'research_scout.place_answers_applied',
            $automatic ? 'Automatically enriched Place Report from saved Research Scout facts.':'Applied reviewed Research Scout facts to the shared Place Report.',
            ['place_id'=>$placeId,'run_id'=>$runId,'automatic'=>$automatic,'proposals'=>$applied]);
        $db->commit();
        return count($applied);
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
