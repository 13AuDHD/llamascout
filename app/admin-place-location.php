<?php
declare(strict_types=1);

require_once __DIR__ . '/admin-place-report.php';
require_once __DIR__ . '/place-location-lookup.php';

function admin_place_location_missing_inputs(array $fields, array $data, array $current): array
{
    $eligible = array_fill_keys(['elevation_feet','road','city','county','state','land_type','land_manager','region'], true);
    $input = [];
    // Do not infer a manager or unit for a different curated land category.
    if (llama_place_report_answer_state($data,'land_type') === 'unknown'
        || ($current['land_type']['state'] ?? '') === 'unknown'
        || llama_place_report_answer_state($data,'land_manager') === 'unknown'
        || ($current['land_manager']['state'] ?? '') === 'unknown') {
        unset($fields['land_type'],$fields['land_manager'],$fields['region']);
    }
    $existingType = llama_place_report_form_value_from_data($data,'land_type');
    $existingManager = llama_place_report_form_value_from_data($data,'land_manager');
    if ((isset($fields['land_type']) && is_string($existingType) && $existingType !== '' && $fields['land_type'] !== $existingType)
        || (isset($fields['land_manager']) && is_string($existingManager) && $existingManager !== '' && $fields['land_manager'] !== $existingManager)) {
        unset($fields['land_type'],$fields['land_manager'],$fields['region']);
    }
    foreach (array_intersect_key($fields, $eligible) as $key=>$value) {
        if (!is_scalar($value) || trim((string)$value)===''
            || !empty($current[$key]['recorded'])
            || llama_place_report_answer_state($data,$key)!=='unanswered') continue;
        $input[$key] = (string)$value;
    }
    return $input;
}

/** Run the same location lookup as Locate, on the saved point, outside a
 * write transaction. Recheck coordinates and unanswered fields before saving. */
function admin_place_location_after_import(PDO $db, int $placeId, int $actorUserId, ?callable $lookup = null): array
{
    $empty = ['filled'=>0,'keys'=>[]];
    if ($db->inTransaction()) return ['state'=>'unavailable']+$empty;
    try {
        $read = $db->prepare('SELECT latitude, longitude FROM places WHERE id = ?');
        $read->execute([$placeId]);
        $point = $read->fetch(PDO::FETCH_ASSOC);
        if (!$point || !is_numeric($point['latitude']) || !is_numeric($point['longitude'])
            || abs((float)$point['latitude'])>90 || abs((float)$point['longitude'])>180
            || ((float)$point['latitude']===0.0 && (float)$point['longitude']===0.0)) {
            return ['state'=>'no_coordinates']+$empty;
        }
        $base = admin_place_shared_report_data($db,$placeId);
        $current = llama_place_report_current_place_answers($db,$placeId);
        $missing = false;
        foreach (['elevation_feet','road','city','county','state','land_type','land_manager','region'] as $key) {
            if (empty($current[$key]['recorded']) && llama_place_report_answer_state($base,$key)==='unanswered') {
                $missing = true;
                break;
            }
        }
        if (!$missing) return ['state'=>'complete']+$empty;
        $result = ($lookup ?? 'llama_place_location_lookup')($db,(float)$point['latitude'],(float)$point['longitude'],false);
        $fields = $result['place_fields'] ?? llama_place_location_report_fields($result);
        if (!is_array($fields) || !$fields) return ['state'=>'unavailable']+$empty;

        $db->beginTransaction();
        $lock = $db->prepare('SELECT latitude, longitude FROM places WHERE id = ? FOR UPDATE');
        $lock->execute([$placeId]);
        $latest = $lock->fetch(PDO::FETCH_ASSOC);
        if (!$latest || $point !== $latest) {
            $db->rollBack();
            return ['state'=>'coordinates_changed']+$empty;
        }
        $base = admin_place_shared_report_data($db,$placeId);
        $current = llama_place_report_current_place_answers($db,$placeId);
        $input = admin_place_location_missing_inputs($fields,$base,$current);
        $effective = array_replace(llama_place_report_form_input_from_data($base),$input);
        $input = array_filter($input,static fn($value,$key)=>llama_place_report_question_applicable($effective,$key),ARRAY_FILTER_USE_BOTH);
        if ($input) admin_place_save_shared_report($db,$actorUserId,$placeId,$input);
        $db->commit();
        return ['state'=>'ready','filled'=>count($input),'keys'=>array_keys($input)];
    } catch (Throwable $exception) {
        if ($db->inTransaction()) $db->rollBack();
        llama_log_caught_exception($exception,'admin.place.location_import',['place_id'=>$placeId]);
        return ['state'=>'unavailable']+$empty;
    }
}
