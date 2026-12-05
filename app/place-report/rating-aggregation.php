<?php
declare(strict_types=1);

/**
 * Read-only community rating policy. Never use averages as submitted answers,
 * current-answer storage, moderation snapshots or editable form defaults.
 * Publication is a separate consumer of this model.
 */
function llama_report_community_rating_keys(): array
{
    return [
        'connectivity_att', 'connectivity_t_mobile', 'connectivity_verizon',
        'connectivity_other_cell', 'connectivity_satellite', 'site_wifi_rating',
        'daytime_noise', 'daytime_traffic', 'daytime_crowds', 'daytime_privacy',
        'daytime_light_pollution', 'daytime_sensory_comfort', 'daytime_social_interaction',
        'nighttime_noise', 'nighttime_traffic', 'nighttime_crowds', 'nighttime_privacy',
        'nighttime_light_pollution', 'nighttime_sensory_comfort', 'nighttime_social_interaction',
        'felt_safe_daytime_rating', 'felt_safe_nighttime_rating',
        'sensory_dust_from_traffic', 'road_exposure', 'sensory_generator_noise',
        'sensory_aircraft_noise', 'sensory_train_noise', 'sensory_dog_barking',
        'sensory_wildlife_noise',
        'sensory_wind_noise', 'sensory_smoke_risk', 'sensory_strong_odors',
        'sensory_visual_exposure', 'sensory_predictability',
        'environment_wind_exposure', 'environment_wildlife_activity', 'critter_activity',
        'environment_bug_nuisance', 'environment_open_sky', 'environment_sun_exposure',
        'environment_shade', 'experience_sunrise_view', 'experience_sunset_view',
        'experience_overall_scenery', 'experience_stargazing',
        'experience_quiet_evening', 'experience_sensory_retreat',
    ];
}

function llama_report_rating_aggregation_policy(string $key): string
{
    if ($key === 'connectivity_overall') return 'derived';
    return in_array($key, llama_report_community_rating_keys(), true) ? 'average' : 'current';
}

/**
 * Summarize rows for ONE verified target. SQL supplies the newest approved
 * numeric observation per question and contributor, ordered by report ID.
 * Ignore unknown, malformed and incompatible scale observations, not zero.
 * Contributor sets stay private; only distinct counts leave this function.
 */
function llama_report_summarize_community_ratings(iterable $rows, int $minimum): array
{
    if (!in_array($minimum, [0, 1], true)) {
        throw new InvalidArgumentException('Unsupported rating scale.');
    }
    $keys = array_fill_keys(llama_report_community_rating_keys(), true);
    $observations = [];
    foreach ($rows as $row) {
        $key = (string) ($row['question_key'] ?? '');
        $id = (int) ($row['contributor_id'] ?? 0);
        if (!isset($keys[$key]) || $id < 1 || isset($observations[$key][$id])
            || ($row['answer_state'] ?? '') !== 'answered') continue;
        $value = json_decode((string) ($row['value_json'] ?? ''), true);
        if (!is_int($value) && !(is_string($value) && preg_match('/^[0-5]$/D', $value))) continue;
        $value = (int) $value;
        if ($value < $minimum || $value > 5) continue;
        $date = substr((string) (($row['visit_date'] ?? '') ?: ($row['submitted_at'] ?? '')), 0, 10);
        $observations[$key][$id] = ['value' => $value, 'date' => $date];
    }
    $result = [];
    foreach ($observations as $key => $users) {
        $result[$key] = [
            'value' => array_sum(array_column($users, 'value')) / count($users),
            'user_count' => count($users),
            'latest_date' => max(array_column($users, 'date')),
        ];
    }
    $carriers = ['connectivity_att', 'connectivity_t_mobile', 'connectivity_verizon'];
    $values = []; $users = []; $dates = [];
    foreach ($carriers as $key) {
        if (!isset($result[$key])) continue;
        $values[] = $result[$key]['value'];
        $dates[] = $result[$key]['latest_date'];
        foreach ($observations[$key] as $id => $_) $users[$id] = true;
    }
    if ($values) {
        $result['connectivity_overall'] = [
            'value' => array_sum($values) / count($values),
            'user_count' => count($users),
            'carrier_count' => count($values),
            'latest_date' => max($dates),
        ];
    }
    return $result;
}

/**
 * Exact target only. Caller must independently authorize public visibility.
 * The existing append-only ledger contains approved observations, including
 * the contributor and schema version; imports/current rows are not votes.
 * No inheritance, cross-Site rollups, synthetic votes or writes.
 * Read only a single scale and web contributions; audit additional channels
 * before enabling public projections. No database migration is required.
 */
function llama_report_community_ratings(PDO $db, int $placeId, array $target): array
{
    require_once __DIR__ . '/report-targets.php';
    $scope = (string) ($target['scope'] ?? '');
    $source = (string) ($target['source'] ?? '');
    $id = (int) ($target['id'] ?? 0);
    $verified = llama_report_verified_target($db, $placeId, $scope, $source, $id);
    return llama_report_community_ratings_for_verified_target($db, $placeId, $verified, llama_place_report_rating_scale_version());
}

/** Internal read for a target already verified in this request. */
function llama_report_community_ratings_for_verified_target(PDO $db, int $placeId, array $verified, int $version): array
{
    if (!in_array($version, [1, 2], true)) throw new InvalidArgumentException('Invalid rating scale version.');
    $scope = (string) ($verified['scope'] ?? '');
    $source = (string) ($verified['source'] ?? '');
    $id = (int) ($verified['id'] ?? 0);
    $keys = llama_report_community_rating_keys();
    $placeholders = implode(',', array_fill(0, count($keys), '?'));
    $sql = "SELECT question_key, contributor_id, answer_state, value_json, visit_date, submitted_at
        FROM (
            SELECT a.question_key, r.contributor_id, a.answer_state, a.value_json,
                r.visit_date, r.submitted_at,
                ROW_NUMBER() OVER (PARTITION BY a.question_key, r.contributor_id ORDER BY r.id DESC, a.id DESC) AS observation_rank
            FROM scout_reports r
            JOIN scout_report_answers a ON a.report_id = r.id
            JOIN scout_report_schemas s ON s.schema_version = r.schema_version
            WHERE r.place_id = ? AND r.target_scope = ? AND r.target_source = ? AND r.target_id = ?
                AND r.source_channel = 'web' AND r.contributor_id > 0
                AND a.answer_state = 'answered'
                AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(s.definition_json, '$.rating_scale_version')), '1') = ?
                AND a.question_key IN ($placeholders)
        ) ranked WHERE observation_rank = 1";
    $stmt = $db->prepare($sql);
    $stmt->execute([$placeId, $scope, $source, $id, (string) $version, ...$keys]);
    return llama_report_summarize_community_ratings($stmt->fetchAll(PDO::FETCH_ASSOC), $version === 2 ? 0 : 1);
}


/** Display-only attribution, without exposing contributor identities. */
function llama_report_community_rating_source(array $rating): array
{
    $count = (int) ($rating['user_count'] ?? 0);
    $date = (string) ($rating['latest_date'] ?? '');
    $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return [
        'kind' => 'community_average',
        'label' => $count . ($count === 1 ? ' user' : ' users'),
        'dateLabel' => $day instanceof DateTimeImmutable && $day->format('Y-m-d') === $date ? $day->format('M j, Y') : '',
        'userCount' => $count,
        ...(isset($rating['carrier_count']) ? ['carrierCount' => (int) $rating['carrier_count']] : []),
    ];
}

function llama_report_community_rating_display(array $rating): string
{
    return number_format((float) $rating['value'], 1, '.', '') . '/5';
}

/** Seasonal overrides are not votes. Preserve their existing precedence.
 * Do not imply an all-season overall score describes overridden carriers. */
function llama_report_community_ratings_for_display(array $ratings, array $seasonSources): array
{
    foreach ($seasonSources as $key => $_) unset($ratings[$key]);
    foreach (['connectivity_overall','connectivity_att','connectivity_t_mobile','connectivity_verizon'] as $key) {
        if (array_key_exists($key, $seasonSources)) unset($ratings['connectivity_overall']);
    }
    return $ratings;
}

/** Overlay only the authorized, applicable public projection, never mutable
 * current-answer envelopes or form values. No-history values remain intact. */
function llama_report_apply_community_rating_projection(
    array $projection, array $ratings, array $seasonSources = [], ?float &$calculatedCellRating = null
): array {
    $calculatedCellRating = null;
    $ratings = llama_report_community_ratings_for_display($ratings, $seasonSources);
    foreach ($ratings as $key => $rating) {
        if ($key === 'connectivity_overall' || !array_key_exists($key, $projection['report_answer_states'] ?? [])) continue;
        $display = llama_report_community_rating_display($rating);
        $projection['report_effective_values'][$key] = $display;
        $projection['report_answer_states'][$key] = 'answered';
        $projection['report_answer_sources'][$key] = llama_report_community_rating_source($rating);
    }

    // Derive the score from the same eligible Site carrier cards the reader
    // sees. Older current answers may predate the immutable Scout ledger.
    // They are valid inputs to a calculation, but NOT identifiable votes.
    $overallKey = 'connectivity_overall';
    if (!array_key_exists($overallKey, $projection['report_answer_states'] ?? [])) return $projection;
    unset($projection['report_effective_values'][$overallKey], $projection['report_answer_sources'][$overallKey]);
    $projection['report_answer_states'][$overallKey] = 'unanswered';
    $values = [];
    $communityInputs = 0;
    $communityCarriers = 0;
    foreach (['connectivity_att', 'connectivity_t_mobile', 'connectivity_verizon'] as $key) {
        if (isset($ratings[$key])) ++$communityCarriers;
        if (($projection['report_answer_states'][$key] ?? '') !== 'answered') continue;
        if (isset($ratings[$key])) {
            // Keep full precision for calculations and warning thresholds.
            $value = (float) $ratings[$key]['value'];
        } else {
            $display = $projection['report_effective_values'][$key] ?? null;
            if (!is_string($display) || !preg_match('~^([0-5](?:\\.\\d+)?)/5$~D', $display, $match)) continue;
            $value = (float) $match[1];
        }
        if (!is_finite($value) || $value < 0 || $value > 5) continue;
        $values[] = $value;
        if (isset($ratings[$key])) ++$communityInputs;
    }
    if (!$values) return $projection;

    $count = count($values);
    $calculatedCellRating = array_sum($values) / $count;
    $projection['report_effective_values'][$overallKey] = llama_report_community_rating_display(['value'=>$calculatedCellRating]);
    $projection['report_answer_states'][$overallKey] = 'answered';
    if ($communityInputs === $count && $communityCarriers === $count
        && isset($ratings[$overallKey]) && (int) $ratings[$overallKey]['carrier_count'] === $count) {
        $projection['report_answer_sources'][$overallKey] = llama_report_community_rating_source($ratings[$overallKey]);
    } else {
        // Without complete contributor provenance, report the number of
        // carriers, not a fabricated number of people or observation date.
        $projection['report_answer_sources'][$overallKey] = [
            'kind'=>'calculated_carriers',
            'label'=>$count . ($count === 1 ? ' carrier' : ' carriers'),
            'carrierCount'=>$count,
        ];
    }
    return $projection;
}

/** Batch history for the exact authorized Site IDs; identical latest-user
 * ranking and scale policy to the individual report history reader. */
function llama_report_site_carrier_history(PDO $db,int $placeId,array $ids,int $version): array
{
    if (!$ids) return [];
    if (!in_array($version,[1,2],true)) throw new InvalidArgumentException('Invalid rating scale version.');
    $marks = implode(',',array_fill(0,count($ids),'?'));
    $query = $db->prepare("SELECT target_id, question_key, contributor_id, answer_state, value_json, visit_date, submitted_at
        FROM (
            SELECT r.target_id, a.question_key, r.contributor_id, a.answer_state, a.value_json,
                r.visit_date, r.submitted_at,
                ROW_NUMBER() OVER (PARTITION BY r.target_id, a.question_key, r.contributor_id ORDER BY r.id DESC, a.id DESC) AS observation_rank
            FROM scout_reports r
            JOIN scout_report_answers a ON a.report_id = r.id
            JOIN scout_report_schemas s ON s.schema_version = r.schema_version
            WHERE r.place_id = ? AND r.target_scope = 'site' AND r.target_source = 'campsite_record'
                AND r.target_id IN ($marks) AND r.source_channel = 'web' AND r.contributor_id > 0
                AND a.answer_state = 'answered'
                AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(s.definition_json, '$.rating_scale_version')), '1') = ?
                AND a.question_key IN ('connectivity_att','connectivity_t_mobile','connectivity_verizon')
        ) ranked WHERE observation_rank = 1");
    $query->execute([$placeId,...$ids,(string)$version]);
    $rows = [];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) $rows[(int)$row['target_id']][] = $row;
    $out = [];
    foreach ($rows as $id=>$observations) $out[$id] = llama_report_summarize_community_ratings($observations,$version===2?0:1);
    return $out;
}

/** Lightweight projection for the catalog. Connectivity is Site-only and
 * has no seasonal override or parent-answer dependencies. Reuse the same
 * canonical display and derived-rating calculation as the detailed report. */
function llama_report_catalog_cell_rating(array $raw,array $history,string $placeType): ?float
{
    $states = []; $values = [];
    $unknown = llama_place_report_unknown_token();
    foreach (['connectivity_att','connectivity_t_mobile','connectivity_verizon','connectivity_overall'] as $key) {
        if (!llama_place_report_question_applicable(['type'=>$placeType],$key,true)) continue;
        $states[$key] = 'unanswered';
        if ($key === 'connectivity_overall' || !array_key_exists($key,$raw)) continue;
        if ($raw[$key] === $unknown) {
            $states[$key] = 'unknown';
            continue;
        }
        $value = $raw[$key];
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^[0-5]$/D',(string)$value)) continue;
        $states[$key] = 'answered';
        $values[$key] = $value;
    }
    $projection = ['report_answer_states'=>$states,'report_effective_values'=>llama_scoped_report_display_values($values),
        'report_answer_sources'=>[]];
    $score = null;
    llama_report_apply_community_rating_projection($projection,$history,[],$score);
    return $score;
}
