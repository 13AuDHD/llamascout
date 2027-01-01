<?php
declare(strict_types=1);

require_once __DIR__ . '/points.php';
require_once __DIR__ . '/resource-observations.php';
require_once __DIR__ . '/resource-report-field-reconciliation.php';

/** Compare the explicitly submitted answers with the prior and approved records. */
function llama_resource_contribution_points(array $submission, array $before, array $published): int
{
    $submitted = is_array($submission['_resource_observation'] ?? null) ? $submission['_resource_observation'] : $submission;
    $old = $before ? llama_resource_observation_baseline($before) : [];
    $new = llama_resource_observation_baseline($published);
    $points = 0;
    $credit = static function (mixed $answer, mixed $prior, mixed $approved): int {
        if (!llama_points_value_present($answer) || !llama_points_value_present($approved)) return 0;
        return llama_resource_observation_experience_same($prior, $approved) ? 0 : 1;
    };
    // Identity and user-supplied observations; exclude geocoded address,
    // map marker defaults, inherited parent and internal form markers.
    foreach (['name', 'resource_type', 'access_policy', 'status', 'phone', 'website_url', 'notes'] as $key) {
        if ($key === 'status' && !$before) continue; // New Resources use the default operating state.
        if (array_key_exists($key, $submitted)) $points += $credit($submitted[$key], $old[$key] ?? null, $new[$key] ?? null);
    }
    // The schedule is one compound answer; days/times don't multiply credit.
    if (array_key_exists('hours_mode', $submitted) || array_key_exists('weekly_hours', $submitted)) {
        $keys = array_flip(['hours_mode','fixed_open_hour','fixed_close_hour','weekly_hours']);
        $points += $credit(array_intersect_key($submitted,$keys), array_intersect_key($old,$keys), array_intersect_key($new,$keys));
    }
    foreach ((array) ($submitted['services'] ?? []) as $service => $row) {
        if (!is_array($row) || !isset($new['services'][$service])) continue;
        $approved = $new['services'][$service];
        $previous = $old['services'][$service] ?? [];
        if (!empty($row['enabled']) && !$previous) $points++;
        foreach (['status','fee_status','fee_description','access_notes','notes'] as $key) {
            if (array_key_exists($key, $row)) $points += $credit($row[$key], $previous[$key] ?? null, $approved[$key] ?? null);
        }
    }
    foreach ((array) ($submitted['experience'] ?? []) as $service => $groups) {
        foreach ((array) $groups as $group => $questions) {
            foreach ((array) $questions as $key => $answer) {
                $points += $credit($answer, $old['experience'][$service][$group][$key] ?? null, $new['experience'][$service][$group][$key] ?? null);
            }
        }
    }
    return $points;
}
