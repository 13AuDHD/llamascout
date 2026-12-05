<?php
declare(strict_types=1);

require_once __DIR__ . '/community-profiles.php';
require_once __DIR__ . '/place-report.php';
require_once __DIR__ . '/place-report/report-targets.php';

/** Dates are recorded calendar dates, never inferred from check-ins. */
function llama_community_activity_date(mixed $raw): ?string
{
    if (!is_string($raw) || $raw === '') return null;
    $value = substr($raw, 0, 10);
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value ? $date->format('M j, Y') : null;
}

/** Project only display-safe fields, not private notes or raw report metadata. */
function llama_community_activity_item(array $row, bool $signedIn): array
{
    $meta = json_decode((string)($row['metadata_json'] ?? ''), true);
    $meta = is_array($meta) ? $meta : [];
    $active = ($row['status'] ?? '') === 'active' && trim((string)($row['username'] ?? '')) !== '';
    $public = $active && !empty($row['is_public']);
    $visible = $active && ($signedIn || $public);
    $name = $visible ? (trim((string)($row['display_name'] ?? '')) ?: (string)$row['username'])
        : ($active ? 'Llama Scout member' : 'Former member');
    $scope = ($row['target_scope'] ?? '') === 'site' ? 'Site' : 'Place';
    $action = !empty($meta['site_submission_id']) || !empty($meta['place_submission_id'])
        ? 'Added ' . $scope : 'Updated ' . $scope . ' Scout Report';
    $length = $meta['visit_length_of_stay'] ?? json_decode((string)($row['legacy_stay_json'] ?? ''), true);
    $options = llama_report_question('visit_length_of_stay')['options'] ?? [];
    $stay = is_scalar($length) ? ($options[(string)$length] ?? null) : null;

    return [
        'name' => $name,
        'profile_url' => $visible ? '/' . rawurlencode((string)$row['username']) : null,
        'action' => $action,
        'approved_date' => llama_community_activity_date($row['approved_at'] ?? null),
        'visit_date' => llama_community_activity_date($row['visit_date'] ?? null),
        'stay' => $stay,
        'setups' => $public ? llama_public_camping_setup_labels($row) : [],
        'answer_count' => max(0,(int)($row['answer_count'] ?? 0)),
        'photo_count' => max(0,(int)($row['photo_count'] ?? 0)),
    ];
}

/**
 * Exact target only. The existing Complete Access check must authorize Site
 * history before any query; the public Place feed never includes child Sites.
 * Bound work using existing target/report indexes and a recent report limit.
 */
function llama_community_activity(PDO $db, int $placeId, ?int $siteId, int $viewerId, bool $canReadSite = false): array
{
    if ($placeId < 1 || ($siteId !== null && ($siteId < 1 || !$canReadSite || $viewerId < 1))) {
        return [];
    }
    if ($siteId !== null) {
        llama_report_verified_target($db,$placeId,'site','campsite_record',$siteId);
    }
    $setupColumn = llama_profile_camping_setups_ready($db) ? 'cp.camping_setups' : 'NULL';
    $stmt = $db->prepare(
        'SELECT r.target_scope,r.visit_date,e.created_at AS approved_at,e.metadata_json,
                u.username,u.display_name,u.status,COALESCE(cp.is_public,0) AS is_public,
                '.$setupColumn.' AS camping_setups,
                (SELECT COUNT(*) FROM scout_report_answers a WHERE a.report_id=r.id
                    AND a.question_key NOT IN ("visited_at","visit_length_of_stay","visit_setup_types")) AS answer_count,
                (SELECT COUNT(*) FROM scout_report_photos p WHERE p.report_id=r.id) AS photo_count,
                (SELECT a.value_json FROM scout_report_answers a WHERE a.report_id=r.id
                    AND a.question_key="visit_length_of_stay" AND a.answer_state="answered" LIMIT 1) AS legacy_stay_json
         FROM scout_reports r
         JOIN scout_report_moderation_events e ON e.report_id=r.id
            AND e.id=(SELECT MAX(me.id) FROM scout_report_moderation_events me WHERE me.report_id=r.id)
            AND e.event_type="approved"
         LEFT JOIN users u ON u.id=r.contributor_id
         LEFT JOIN community_profiles cp ON cp.user_id=r.contributor_id
         WHERE r.place_id=? AND r.target_scope=? AND r.target_source=? AND r.target_id=?
         ORDER BY e.created_at DESC,r.id DESC LIMIT 20'
    );
    $stmt->execute([$placeId,$siteId===null?'place':'site',$siteId===null?'place':'campsite_record',$siteId??$placeId]);
    return array_map(static fn(array $row):array=>llama_community_activity_item($row,$viewerId>0),
        $stmt->fetchAll(PDO::FETCH_ASSOC));
}

function llama_community_activity_html(array $activity): string
{
    ob_start();
    try {
        require dirname(__DIR__).'/partials/place/community-activity.php';
        return (string)ob_get_clean();
    } catch (Throwable $e) {
        ob_end_clean();
        throw $e;
    }
}
