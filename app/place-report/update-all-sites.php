<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/admin-users.php';
require_once __DIR__ . '/report-targets.php';
require_once __DIR__ . '/target-model.php';
require_once dirname(__DIR__) . '/place-update.php';
require_once __DIR__ . '/scoped-update-review.php';

/** Bulk publishing is an explicitly privileged Admin/Owner edit, not a Scout report. */
function llama_update_all_sites_allowed(int $userId): bool
{
    return $userId > 0 && (user_has_role('admin', $userId) || user_has_role('owner', $userId));
}

function llama_update_all_sites_targets(PDO $db, int $placeId): array
{
    $targets = array_values(array_filter(llama_report_targets($db, $placeId),
        static fn(array $t): bool => $t['scope'] === 'site'));
    if (!$targets) throw new InvalidArgumentException('There are no active Sites to update.');
    return $targets;
}

/** Common facts only; mixed/unrecorded Site answers never masquerade as a common answer. */
function llama_update_all_sites_common(array $models): array
{
    if (!$models) return [];
    $common = $models[0];
    foreach (array_slice($models, 1) as $values) {
        foreach ($common as $key => $value) {
            if (!array_key_exists($key, $values)
                || !llama_place_report_values_equal($value, $values[$key], llama_report_question($key))) {
                unset($common[$key]);
            }
        }
    }
    return $common;
}

/** Use the existing batch resolver so opening All Sites does not query the
 * entire Place and all scoped answers again for every individual Site. */
function llama_update_all_sites_models(PDO $db, int $placeId, array $targets): array
{
    $placeValues = llama_place_report_current_answer_values(
        llama_place_report_current_place_answers($db,$placeId));
    $resolved = llama_scoped_report_effective_answers_for_targets($db,$placeId,$placeValues,$targets);
    $campsites=[];
    foreach (llama_place_campsites($db,$placeId) as $site) $campsites[(int)$site['id']]=$site;
    $models=[];
    foreach ($targets as $target) {
        $key='site:'.$target['source'].':'.$target['id'];
        $model=$resolved[$key];
        if ($target['source']==='campsite_record') {
            if (!isset($campsites[(int)$target['id']])) throw new RuntimeException('Site list changed. Reload before bulk editing.');
            $model=llama_place_report_with_campsite_baseline($model,$campsites[(int)$target['id']]);
        }
        $models[$key]=$model['values'];
    }
    return $models;
}

function llama_update_all_sites_context(PDO $db, int $placeId): array
{
    $targets = llama_update_all_sites_targets($db, $placeId);
    $models = llama_update_all_sites_models($db,$placeId,$targets);
    return ['direct'=>llama_update_all_sites_common(array_values($models)), 'inherited'=>[],
        'site_identity'=>[], 'site_count'=>count($targets),
        'site_targets'=>llama_update_all_sites_target_keys($targets)];
}

function llama_update_all_sites_target_keys(array $targets): array
{
    $keys = array_map(static fn(array $t):string=>$t['source'].':'.$t['id'],$targets);
    sort($keys, SORT_STRING);
    return $keys;
}

/** Validate every intended Site before publishing any answer. */
function llama_update_all_sites_save(PDO $db, int $actor, int $placeId, array $input): array
{
    if (!llama_update_all_sites_allowed($actor)
        || !user_has_place_complete_access($placeId, $actor)) {
        throw new RuntimeException('Only Admin and Owner may update all Sites.');
    }
    if (($input['confirm_all_sites'] ?? '') !== '1'
        || ($input['report_target_scope'] ?? '') !== 'site'
        || ($input['report_target_source'] ?? '') !== 'all_sites'
        || (int)($input['report_target_id'] ?? 0) !== $placeId) {
        throw new InvalidArgumentException('Confirm the All Sites administrative edit.');
    }
    if (trim((string)($input['site_identity_json'] ?? '')) !== ''
        || llama_photo_decode_form_photos($input['photos_json'] ?? '[]')) {
        throw new InvalidArgumentException('Site identity and evidence photos must be edited on an individual Site.');
    }
    $raw = (string)($input['scoped_answers_json'] ?? '');
    if (strlen($raw) > 200000) throw new InvalidArgumentException('Too many Site answers.');
    $entries = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    if (!is_array($entries) || !array_is_list($entries) || !$entries || count($entries)>50) {
        throw new InvalidArgumentException('Choose between 1 and 50 Site answers.');
    }
    $answers = [];
    foreach ($entries as $entry) {
        if (!is_array($entry) || !is_string($entry['key'] ?? null)
            || array_key_exists($entry['key'],$answers)) {
            throw new InvalidArgumentException('Invalid or duplicate Site answer.');
        }
        $key=$entry['key'];
        $field=llama_scoped_report_field($key,'site');
        if (!llama_place_update_allows_field($field) || in_array($key,['site_number','site_loop','visited_at'],true)) {
            throw new InvalidArgumentException('Individual Site identity cannot be bulk edited.');
        }
        $parsed=llama_place_report_submission_answer($field,$entry['value'] ?? null);
        if (!$parsed['recorded']) throw new InvalidArgumentException('Unanswered values cannot be bulk applied.');
        $answers[$key]=$parsed['scoped_value'];
    }
    $db->beginTransaction();
    try {
        $lock=$db->prepare('SELECT id FROM places WHERE id=? FOR UPDATE');
        $lock->execute([$placeId]);
        if (!$lock->fetchColumn()) throw new InvalidArgumentException('Place no longer exists.');
        $targets=llama_update_all_sites_targets($db,$placeId);
        $expected=(int)($input['all_sites_count'] ?? 0);
        $expectedTargets=json_decode((string)($input['all_sites_targets'] ?? '[]'),true,32,JSON_THROW_ON_ERROR);
        if ($expected !== count($targets) || $expectedTargets !== llama_update_all_sites_target_keys($targets)) {
            throw new RuntimeException('Site list changed. Reload before bulk editing.');
        }
        $plans=[];
        $models=llama_update_all_sites_models($db,$placeId,$targets);
        foreach ($targets as $target) {
            llama_scoped_report_assert_owner($db,$placeId,'site',(int)$target['id'],(string)$target['source']);
            $effective=$models['site:'.$target['source'].':'.$target['id']];
            $writes=[];
            foreach ($answers as $key=>$value) {
                if (array_key_exists($key,$effective)
                    && llama_place_report_values_equal($effective[$key],$value,llama_report_question($key))) continue;
                $writes[$key]=$value;
            }
            // Validate the complete intended answer set for each Site, even
            // when some parent answers already match and need no new override.
            llama_scoped_update_assert_applicable($effective,$answers);
            $plans[]=['target'=>$target,'writes'=>$writes,'original'=>array_intersect_key($effective,$writes)];
        }
        $count=0; $changed=0;
        foreach ($plans as $plan) {
            if (!$plan['writes']) continue;
            $target=$plan['target'];
            foreach ($plan['writes'] as $key=>$value) {
                llama_scoped_report_save($db,$placeId,'site',(int)$target['id'],(string)$target['source'],$key,$value);
                ++$count;
            }
            ++$changed;
        }
        admin_users_audit($db,$actor,null,'place.site_report_bulk_updated',
            'Admin/Owner updated All Sites through the contribution editor.',
            ['place_id'=>$placeId,'targets'=>array_map(static fn(array $t):string=>$t['source'].':'.$t['id'],$targets),
             'sites_updated'=>$changed,'answers_saved'=>$count,'field_keys'=>array_keys($answers),
             'original_answers'=>array_map(static fn(array $plan):array=>[
                'target'=>$plan['target']['source'].':'.$plan['target']['id'],'answers'=>$plan['original']
             ],$plans),'proposed_answers'=>$answers]);
        $db->commit();
        return ['sites'=>$changed,'answers'=>$count];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
