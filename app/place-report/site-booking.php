<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/ridb-site-answers.php';

/**
 * Public Site reservation-method labels, never a live availability claim.
 *
 * Precedence: selected season's approved Site override > current approved
 * canonical Site answer > positive RIDB CampsiteReservable flag.
 *
 * RIDB "not reservable" does NOT prove first-come/first-served; never show an
 * FF badge from a negative/unknown imported flag.
 */
function llama_site_booking_method_label(mixed $value): ?string
{
    return match ((string) $value) {
        'reservable' => 'reservable',
        'reservation_required' => 'reservation_required',
        'reservation_optional' => 'reservation_optional',
        'first_come' => 'first_come',
        default => null,
    };
}

function llama_site_booking_ridb_reservable(mixed $value): bool
{
    return in_array(
        strtolower(trim((string) ($value ?? ''))),
        ['true', 'yes', 'y', '1'],
        true
    );
}

/** Caller MUST filter to authorized/visible Site records before this read. */
function llama_public_site_booking_methods(
    PDO $db,
    int $placeId,
    ?int $seasonId,
    array $visibleSiteIds
): array {
    $ids = array_values(array_unique(array_filter(
        array_map('intval', $visibleSiteIds),
        static fn (int $id): bool => $id > 0
    )));
    if ($placeId < 1 || !$ids) {
        return [];
    }
    $methods = [];
    $seasonDefault = null;
    if ($seasonId !== null && $seasonId > 0) {
        require_once __DIR__ . '/season-public.php';
        $conditions = llama_public_season_place_conditions($db, $placeId, $seasonId);
        $seasonDefault = llama_site_booking_method_label($conditions['seasonal_booking_method']['value'] ?? null);
    }
    foreach (array_chunk($ids, 400) as $chunk) {
        $marks = implode(',', array_fill(0, count($chunk), '?'));
        $ridb = $db->prepare(
            'SELECT campsite_id, feature_value
             FROM place_campsite_features
             WHERE feature_key = ? AND source_provider = ?
               AND is_active = 1 AND campsite_id IN (' . $marks . ')'
        );
        $ridb->execute([
            'ridb_reservable', 'Recreation.gov / RIDB', ...$chunk,
        ]);
        $sourceFlags = [];
        foreach ($ridb->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $sourceFlags[(int)$row['campsite_id']][] = ['value'=>$row['feature_value']??''];
        }
        foreach ($sourceFlags as $id=>$rows) {
            if (llama_ridb_site_consensus($rows,'reservation')==='reservable') {
                $methods[$id]='reservable';
            }
        }

        $normal = $db->prepare(
            'SELECT target_id, answer_state, value_json
             FROM place_report_current_answers
             WHERE place_id = ? AND target_scope = ? AND target_source = ?
               AND question_key = ? AND target_id IN (' . $marks . ')'
        );
        $normal->execute([
            $placeId, 'site', 'campsite_record', 'site_reservation_method', ...$chunk,
        ]);
        foreach ($normal->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $id = (int) $row['target_id'];
            if ((string) $row['answer_state'] !== 'answered') {
                unset($methods[$id]);
                continue;
            }
            $method = llama_site_booking_method_label(
                json_decode((string) $row['value_json'], true, 512, JSON_THROW_ON_ERROR)
            );
            if ($method === null) {
                unset($methods[$id]);
            } else {
                $methods[$id] = $method;
            }
        }

        if ($seasonDefault !== null) {
            foreach ($chunk as $id) {
                $methods[$id] = $seasonDefault;
            }
        }
        if ($seasonId !== null && $seasonId > 0) {
            $season = $db->prepare(
                'SELECT target_id, answer_state, value_json
                 FROM place_season_answers
                 WHERE place_id = ? AND season_id = ? AND target_scope = ?
                   AND target_source = ? AND question_key = ?
                   AND target_id IN (' . $marks . ')'
            );
            $season->execute([
                $placeId, $seasonId, 'site', 'campsite_record',
                'site_reservation_method', ...$chunk,
            ]);
            foreach ($season->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $id = (int) $row['target_id'];
                if ((string) $row['answer_state'] !== 'answered') {
                    unset($methods[$id]);
                    continue;
                }
                $method = llama_site_booking_method_label(
                    json_decode((string) $row['value_json'], true, 512, JSON_THROW_ON_ERROR)
                );
                if ($method === null) {
                    unset($methods[$id]);
                } else {
                    $methods[$id] = $method;
                }
            }
        }
    }
    return $methods;
}


/**
 * Only use community-submitted accessibility designations where the caller
 * already has Complete Place access. Public catalog badges use the official
 * imported accessible_status field, preserving existing data-access rules.
 */
function llama_authorized_site_accessibility_overrides(
    PDO $db,
    int $placeId,
    array $authorizedSiteIds
): array {
    $ids = array_values(array_unique(array_filter(
        array_map('intval', $authorizedSiteIds),
        static fn (int $id): bool => $id > 0
    )));
    $out = [];
    foreach (array_chunk($ids, 400) as $batch) {
        $marks = implode(',', array_fill(0, count($batch), '?'));
        $stmt = $db->prepare(
            'SELECT target_id, answer_state, value_json
             FROM place_report_current_answers
             WHERE place_id = ? AND target_scope = ? AND target_source = ?
               AND question_key = ? AND target_id IN (' . $marks . ')'
        );
        $stmt->execute([
            $placeId, 'site', 'campsite_record', 'site_accessible', ...$batch,
        ]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $id = (int) $row['target_id'];
            $out[$id] = (string) $row['answer_state'] === 'answered'
                && json_decode((string) $row['value_json'], true, 512, JSON_THROW_ON_ERROR) === true;
        }
    }
    return $out;
}

/** Only for authorized Site catalog consumers. Connectivity never inherits.
 * Batch the three carrier inputs, never read the retired manual overall field.
 */
function llama_authorized_site_cell_ratings(PDO $db,int $placeId,array $authorizedSiteIds,string $placeType): array
{
    require_once __DIR__ . '/rating-aggregation.php';
    $ids = array_values(array_unique(array_filter(array_map('intval',$authorizedSiteIds),
        static fn(int $id): bool => $id > 0)));
    if ($placeId < 1 || !$ids) return [];
    $out = [];
    $version = llama_place_report_rating_scale_version();
    foreach (array_chunk($ids,400) as $batch) {
        $marks = implode(',',array_fill(0,count($batch),'?'));
        $keys = ['connectivity_att','connectivity_t_mobile','connectivity_verizon'];
        $raw = [];
        // Match the detail reader's legacy fallback and V3 precedence.
        $legacy = $db->prepare("SELECT scope_id AS target_id, field_key AS question_key, value_json
            FROM place_report_scoped_answers WHERE place_id = ? AND scope_type = 'site'
            AND scope_source = 'campsite_record' AND field_key IN (?,?,?)
            AND scope_id IN ($marks)");
        $legacy->execute([$placeId,...$keys,...$batch]);
        foreach ($legacy->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $raw[(int)$row['target_id']][$row['question_key']] = json_decode((string)$row['value_json'],true,512,JSON_THROW_ON_ERROR);
        }
        if (llama_report_current_store_available($db)) {
            $current = $db->prepare("SELECT target_id, question_key, answer_state, value_json
                FROM place_report_current_answers WHERE place_id = ? AND target_scope = 'site'
                AND target_source = 'campsite_record' AND question_key IN (?,?,?)
                AND target_id IN ($marks)");
            $current->execute([$placeId,...$keys,...$batch]);
            foreach ($current->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $answer = llama_report_current_store_decode($row,'site');
                if ($answer === null) continue;
                $raw[(int)$row['target_id']][$row['question_key']] = $answer['state']==='unknown'
                    ? llama_place_report_unknown_token() : $answer['value'];
            }
        }
        $history = [];
        try {
            $history = llama_report_site_carrier_history($db,$placeId,$batch,$version);
        } catch (Throwable $exception) {
            // As with the detail endpoint, published carrier answers remain
            // usable if the optional immutable history cannot be queried.
            llama_log_caught_exception($exception,'scout-report.catalog-cell-ratings');
        }
        foreach ($batch as $id) {
            $score = llama_report_catalog_cell_rating($raw[$id] ?? [],$history[$id] ?? [],$placeType);
            if ($score !== null) $out[$id] = $score;
        }
    }
    return $out;
}
