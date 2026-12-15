<?php
declare(strict_types=1);

require_once __DIR__ . '/research-scout-reviews.php';
require_once __DIR__ . '/research-scout-individual-fields.php';
require_once __DIR__ . '/ridb-site-identity.php';

/** Plan only canonical, active campsite records. Effective inherited answers,
 * direct overrides, explicit Unknown, and imported baselines are protected. */
function llama_research_apply_site_plan(array $models,array $proposals,array $states): array
{
    $allowed = llama_research_pilot_site_fields();
    $individual = llama_research_individual_site_fields();
    $broadIndividual = llama_research_individual_site_fields(true);
    $editable = array_fill_keys(admin_place_campsite_field_keys(),true);
    $rows = []; $candidates = []; $writes = [];
    foreach ($proposals as $hash=>$item) {
        if (!in_array($item['scope'],['all_sites','site'],true)) continue;
        $targetId = $item['scope'] === 'site' ? (int)$item['site_id'] : null;
        $key = $item['key'];
        $state = $states[$hash] ?? [];
        $row = ['key'=>$key,'label'=>$item['label'],'answer_label'=>$item['answer_label'],
            'status'=>'not_approved','ready'=>0,'recorded'=>0,'inapplicable'=>0,'sites'=>[],
            'scope'=>$item['scope'],'target_id'=>$targetId,'target_label'=>$item['site_label'] ?? ''];
        if (!empty($state['applied_at'])) {
            $row['status'] = 'applied';
        } elseif (($state['decision'] ?? '') === 'approved') {
            $row['status'] = 'invalid_value';
            $question = $targetId === null ? ($allowed['all_sites:'.$key] ?? null)
                : (!empty($item['broad_research']) ? ($broadIndividual[$key] ?? null) : ($individual[$key] ?? null));
            $field = llama_report_question($key);
            if ($targetId === null && !empty($item['campground_coverage'])) {
                require_once __DIR__ . '/research-scout-external-baselines.php';
                // The special aggregate path is narrow; general AI research must not fill ratings.
                $linked=[];
                foreach ($models as $model) foreach ($model['ridb_facility_ids']??[] as $id) $linked[(string)$id]=(string)$id;
                if (llama_research_coverage_proposal_valid($item,array_values($linked)) && $field && ($field['type']??'')==='rating')
                    $question=['type'=>'rating'];
            }
            try {
                if (!$question || !$field || !isset($editable[$key]) || !empty($field['derived'])
                    || !empty($field['location_field']) || !empty($field['pricing_managed'])
                    || (in_array($question['type'],['tri','select'],true) && !array_key_exists($item['value'],$question['options']))
                    || llama_place_report_parse_answer($field,llama_research_proposal_input($field,$item['value']))['state'] !== 'answered') {
                    throw new InvalidArgumentException('Invalid Site answer.');
                }
                $row['status'] = 'eligible';
                $candidates[$key][] = $hash;
            } catch (InvalidArgumentException $e) { /* Invalid proposals are never written. */ }
        }
        $rows[$hash] = $row;
    }
    foreach ($candidates as $key=>$hashes) {
        $universal = array_filter($hashes,static fn($hash): bool => $proposals[$hash]['scope'] === 'all_sites');
        if ($universal && count($hashes) !== 1) {
            foreach ($hashes as $hash) $rows[$hash]['status'] = 'conflicting';
            unset($candidates[$key]);
        }
    }
    ksort($models);
    foreach ($models as $siteId=>$model) {
        $values = $model['values'];
        $form = admin_place_site_applicability_input($values);
        if (isset($model['place_type'])) $form['type'] = (string)$model['place_type'];
        $input = [];
        $chosen = [];
        foreach ($candidates as $key=>$hashes) {
            $matching = [];
            foreach ($hashes as $hash) {
                $item = $proposals[$hash];
                if ($item['scope'] === 'site') {
                    if ((int)$item['site_id'] !== (int)$siteId) continue;
                    if (!empty($item['broad_research'])) {
                        require_once __DIR__ . '/research-scout-broad.php';
                        $matchesIdentity = hash_equals(llama_research_broad_site_identity((int)$siteId,$model),(string)$item['site_identity']);
                    } else {
                        $matchesIdentity = ($model['ridb_site_id'] ?? '') === $item['ridb_site_id']
                            && in_array($item['ridb_facility_id'],$model['ridb_facility_ids'] ?? [],true)
                            && (string)($item['ridb_group_identity'] ?? '') === (string)($model['ridb_group_identity'] ?? '');
                    }
                    if (!$matchesIdentity) {
                        $rows[$hash]['status'] = 'target_changed';
                        continue;
                    }
                }
                $matching[] = $hash;
            }
            if (count($matching) > 1) {
                foreach ($matching as $hash) $rows[$hash]['status'] = 'conflicting';
                continue;
            }
            if (!$matching) continue;
            $hash = $matching[0];
            $chosen[$key] = $hash;
            if (array_key_exists($key,$values) || array_key_exists($key,$model['overrides'])
                || array_key_exists($key,$model['baseline']) || array_key_exists($key,$model['imported'])) {
                $rows[$hash]['recorded']++;
                continue;
            }
            $input[$key] = llama_research_proposal_input(llama_report_question($key),$proposals[$hash]['value']);
        }
        // Evaluate the prospective answers together, removing inapplicable
        // children and repeating until the remaining input is consistent.
        do {
            $removed = false;
            $effective = array_replace($form,$input);
            foreach ($input as $key=>$value) {
                if (!llama_place_report_question_applicable($effective,$key)) {
                    $rows[$chosen[$key]]['inapplicable']++;
                    unset($input[$key]);
                    $removed = true;
                }
            }
        } while ($removed);
        if (!$input) continue;
        ksort($input);
        foreach ($input as $key=>$value) {
            $hash = $chosen[$key];
            $rows[$hash]['ready']++;
            $rows[$hash]['sites'][] = (int)$siteId;
            $writes[(int)$siteId][$key] = ['hash'=>$hash,'value'=>$value];
        }
    }
    foreach ($rows as &$row) {
        if ($row['status'] === 'eligible') $row['status'] = $row['ready'] ? 'ready' : 'no_targets';
    }
    unset($row);
    ksort($rows);
    $siteIds = array_map('intval',array_keys($models));
    $count = array_sum(array_map('count',$writes));
    $siteLabels = [];
    foreach ($models as $id=>$model) $siteLabels[$id] = $model['label'] ?? ('Site #'.$id);
    return ['rows'=>$rows,'writes'=>$writes,'site_ids'=>$siteIds,'site_labels'=>$siteLabels,'site_count'=>count($siteIds),
        'write_count'=>$count,'version'=>hash('sha256',serialize([
            llama_research_review_version($proposals,$states),$siteIds,$siteLabels,$rows,$writes]))];
}

/** Use the existing batched scoped model plus the imported campsite baseline. */
function llama_research_apply_site_models(PDO $db,int $placeId): array
{
    $sites = llama_place_campsites($db,$placeId);
    if (count($sites)>1000) throw new RuntimeException('Site inventory exceeds the current application limit.');
    $targets = [];
    $sourceIds = [];
    $sourceStmt = $db->prepare("SELECT id,source_external_id FROM place_campsites
        WHERE place_id=? AND is_active=1 AND source_provider='ridb'");
    $sourceStmt->execute([$placeId]);
    foreach ($sourceStmt->fetchAll(PDO::FETCH_ASSOC) as $source) {
        $sourceIds[(int)$source['id']] = (string)$source['source_external_id'];
    }
    $facilityIds = llama_research_pilot_linked_ids($db,$placeId);
    $groups = [];
    foreach (llama_ridb_site_links($db,$placeId) as $key=>$link) {
        if (empty($link['verified_site_id']) || !(int)$link['is_active']) continue;
        $groups[(int)$link['campsite_id']][$key] = $link;
    }
    $catalog = [];
    foreach (llama_report_targets($db,$placeId) as $target) {
        if ($target['scope']==='site' && $target['source']==='campsite_record') $catalog[$target['id']] = $target;
    }
    foreach ($sites as $site) {
        $id = (int)$site['id'];
        if (!isset($catalog[$id])) throw new InvalidArgumentException('Site is not a canonical reporting target for this Place.');
        $targets[$id] = $catalog[$id];
    }
    $values = llama_place_report_current_answer_values(llama_place_report_current_place_answers($db,$placeId));
    $resolved = llama_scoped_report_effective_answers_for_targets($db,$placeId,$values,array_values($targets));
    $models = [];
    foreach ($sites as $site) {
        $id = (int)$site['id'];
        $model = llama_place_report_with_campsite_baseline($resolved['site:campsite_record:'.$id],$site);
        $imported = admin_place_campsite_imported_form_values($site);
        $model['place_type'] = $values['type'] ?? '';
        $model['ridb_site_id'] = $sourceIds[$id] ?? '';
        $model['ridb_facility_ids'] = $facilityIds;
        $model['ridb_source_group'] = $groups[$id] ?? [];
        if ($model['ridb_source_group']) {
            ksort($model['ridb_source_group'],SORT_STRING);
            $model['ridb_group_identity'] = hash('sha256',serialize(array_map(static fn(array $link): array =>
                [$link['source_external_id'],$link['facility_id'],hash('sha256',$link['source_snapshot'])],
                $model['ridb_source_group'])));
        }
        $model['label'] = (string)($targets[$id]['label'] ?? ('Site #'.$id));
        $model['imported'] = array_filter($imported,static fn($value): bool =>
            $value !== null && $value !== '' && $value !== llama_place_report_unanswered_token());
        $models[$id] = $model;
    }
    return $models;
}

function llama_research_apply_site_preview(PDO $db,int $placeId,string $runId,?array $selected=null): array
{
    $run = llama_research_run_get($db,$placeId,$runId);
    if (!$run || !is_array($run['result']) || !in_array($run['status'],['completed','partial'],true)) {
        throw new InvalidArgumentException('No saved research for this Place.');
    }
    if (!llama_report_current_store_available($db)) throw new RuntimeException('Canonical current answers unavailable.');
    $proposals = llama_research_review_proposals($run['result']);
    $states = llama_research_review_states($db,$runId,$proposals);
    if ($selected !== null) $proposals = array_intersect_key($proposals,array_fill_keys($selected,true));
    $plan = llama_research_apply_site_plan(llama_research_apply_site_models($db,$placeId),$proposals,$states);
    $plan['original_site_count'] = (int)$run['site_count'];
    return $plan;
}

/** One atomic batch. An applied proposal is not replayed against future Sites. */
function llama_research_apply_sites(PDO $db,int $placeId,string $runId,int $actor,string $version,bool $confirmed,bool $automatic=false,?array $selected=null): array
{
    if ($placeId<1 || $actor<1 || !$confirmed || !preg_match('/^[a-f0-9]{32}$/D',$runId)
        || !preg_match('/^[a-f0-9]{64}$/D',$version)) throw new InvalidArgumentException('Confirm the Site application preview.');
    $db->beginTransaction();
    try {
        $lock = $db->prepare('SELECT id FROM places WHERE id=? FOR UPDATE');
        $lock->execute([$placeId]);
        if (!$lock->fetchColumn()) throw new InvalidArgumentException('Place not found.');
        $lock = $db->prepare('SELECT run_id FROM research_scout_runs WHERE run_id=? AND place_id=? FOR UPDATE');
        $lock->execute([$runId,$placeId]);
        if (!$lock->fetchColumn()) throw new InvalidArgumentException('Research run not found.');
        $lock = $db->prepare('SELECT id FROM place_campsites WHERE place_id=? ORDER BY id FOR UPDATE');
        $lock->execute([$placeId]);
        $lock->fetchAll(PDO::FETCH_COLUMN);
        $plan = llama_research_apply_site_preview($db,$placeId,$runId,$selected);
        if (!hash_equals($plan['version'],$version)) throw new InvalidArgumentException('Site inventory, answers or approvals changed. Review again.');
        if (!$plan['write_count']) throw new InvalidArgumentException('No approved unanswered Site fields are ready.');
        if ($plan['write_count']>5000) throw new InvalidArgumentException('Batch exceeds 5,000 answers. Approve a smaller group first.');
        LlamaLockedReportSites::with($db,$placeId,static function (LlamaLockedReportSites $lockedSites) use ($db,$placeId,$plan): void {
            foreach ($plan['writes'] as $siteId=>$answers) {
                foreach ($answers as $key=>$entry) {
                    llama_scoped_report_save($db,$placeId,'site',$siteId,'campsite_record',$key,$entry['value'],$lockedSites);
                }
            }
        });
        $after = llama_research_apply_site_models($db,$placeId);
        foreach ($plan['writes'] as $siteId=>$answers) {
            foreach ($answers as $key=>$entry) {
                $field = llama_report_question($key);
                $expected = llama_place_report_parse_answer($field,$entry['value'])['value'];
                if (!array_key_exists($key,$after[$siteId]['overrides'] ?? [])
                    || !llama_place_report_values_equal($after[$siteId]['overrides'][$key],$expected,$field)) {
                    throw new RuntimeException('Site answer verification failed.');
                }
            }
        }
        $mark = $db->prepare("UPDATE research_scout_reviews SET applied_at=UTC_TIMESTAMP(),applied_by_user_id=?
            WHERE run_id=? AND proposal_hash=? AND decision='approved' AND applied_at IS NULL");
        $applied = [];
        foreach ($plan['rows'] as $hash=>$row) {
            if ($row['status'] !== 'ready') continue;
            $mark->execute([$actor,$runId,$hash]);
            if ($mark->rowCount() !== 1) throw new RuntimeException('Application state changed.');
            $applied[] = ['proposal_hash'=>$hash,'key'=>$row['key'],'site_ids'=>$row['sites'],
                'recorded_skipped'=>$row['recorded'],'inapplicable_skipped'=>$row['inapplicable']];
        }
        admin_users_audit($db,$actor,null,'research_scout.site_answers_applied',
            $automatic ? 'Automatically enriched Site Reports from saved Research Scout facts.':'Applied reviewed Site facts to unanswered Site fields.',
            ['place_id'=>$placeId,'run_id'=>$runId,'automatic'=>$automatic,'proposals'=>$applied,'answer_count'=>$plan['write_count']]);
        $db->commit();
        return ['answers'=>$plan['write_count'],'sites'=>count($plan['writes']),'proposals'=>count($applied)];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
