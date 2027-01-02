<?php

declare(strict_types=1);

/**
 * Issue #6 / Phase 1B: Read-only NPS ↔ RIDB identity audit.
 *
 * Comparison is read-only; one explicit admin-only action can cache an
 * official RIDB facility in the dedicated RIDB source database.
 * No Place writes, auto-linking, or publishing. Identity candidates are
 * NEVER approved automatically.
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/nps.php';
require_once dirname(__DIR__) . '/app/ridb.php';

$adminUser = moderation_require_admin();

/** Preserve source identity and normalize only for comparison. */
function llama_nps_match_words(string $name): array
{
    $ascii = function_exists('iconv')
        ? iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name)
        : false;
    $normalized = strtolower($ascii !== false ? $ascii : $name);
    $normalized = (string) preg_replace('/[^a-z0-9]+/', ' ', $normalized);
    $parts = array_filter(explode(' ', trim($normalized)));
    $unimportant = [
        'campground' => true, 'campgrounds' => true, 'camping' => true,
        'campsite' => true, 'campsites' => true, 'park' => true,
        'national' => true, 'rv' => true, 'primitive' => true,
        'reservations' => true, 'required' => true,
    ];

    return array_values(array_unique(array_filter(
        $parts,
        static fn (string $word): bool => !isset($unimportant[$word])
    )));
}

function llama_nps_match_name_similarity(string $left, string $right): float
{
    $a = llama_nps_match_words($left);
    $b = llama_nps_match_words($right);
    if (!$a || !$b) {
        return 0.0;
    }

    $overlap = count(array_intersect($a, $b));
    if ($overlap === 0) {
        return 0.0;
    }

    $precision = $overlap / count($a);
    $recall = $overlap / count($b);
    return (2.0 * $precision * $recall) / ($precision + $recall);
}

function llama_nps_match_distance_miles(
    ?float $latA,
    ?float $lonA,
    ?float $latB,
    ?float $lonB
): ?float {
    if ($latA === null || $lonA === null || $latB === null || $lonB === null
        || abs($latA) > 90.0 || abs($latB) > 90.0 || abs($lonA) > 180.0 || abs($lonB) > 180.0
        || ($latA == 0.0 && $lonA == 0.0) || ($latB == 0.0 && $lonB == 0.0)) {
        // Official source caches sometimes use (0,0) as a missing-location
        // sentinel. Do not interpret it as a geographic contradiction.
        return null;
    }

    $a = deg2rad($latA);
    $b = deg2rad($latB);
    $latDifference = deg2rad($latB - $latA);
    $lonDifference = deg2rad($lonB - $lonA);
    $h = sin($latDifference / 2) ** 2
        + cos($a) * cos($b) * sin($lonDifference / 2) ** 2;

    return 3958.7613 * 2.0 * asin(min(1.0, sqrt(max(0.0, $h))));
}

function llama_nps_match_float(mixed $value): ?float
{
    if (!is_numeric($value)) {
        return null;
    }
    $float = (float) $value;
    return is_finite($float) ? $float : null;
}

/** Recreation.gov facility ID is a candidate key, not proof of identity. */
function llama_nps_match_ridb_id(array $record): string
{
    $url = (string) ($record['reservationUrl'] ?? '');
    if (preg_match('~^https://(?:www\.)?recreation\.gov/camping/campgrounds/([0-9]+)(?:[/?#]|$)~i', $url, $m)) {
        return $m[1];
    }
    return '';
}

function llama_nps_match_category(
    bool $sameId,
    float $nameScore,
    ?float $distance
): array {
    // The source IDs can coincide while denoting different things. Never
    // auto-link; contradicting coordinates or names remain visible.
    if ($sameId && $distance !== null && $distance > 25.0) {
        return ['Identifier conflict', 0, 'Same reservation ID, but coordinates differ by over 25 miles'];
    }
    if ($sameId && $distance !== null && $distance > 5.0) {
        return ['Identifier needs review', 65, 'Matching reservation ID, but coordinates are more than 5 miles apart'];
    }
    if ($sameId && $distance !== null && $nameScore >= 0.4) {
        return ['Strong candidate — review', 100, 'Recreation.gov ID, name, and coordinates agree'];
    }
    if ($sameId && $distance === null && $nameScore >= 0.6) {
        return ['Strong candidate — review', 95, 'Recreation.gov ID and name agree; coordinates unavailable'];
    }
    if ($sameId) {
        return ['Identifier needs review', 65, 'Reservation ID matches; name or position needs checking'];
    }
    if ($distance !== null && $distance <= 1.5 && $nameScore >= 0.7) {
        return ['Possible match — review', 85, 'Similar name within 1.5 miles'];
    }
    if ($distance !== null && $distance <= 5.0 && $nameScore >= 0.5) {
        return ['Possible match — review', 72, 'Name overlap within 5 miles'];
    }
    if ($distance !== null && $distance <= 0.3 && $nameScore >= 0.25) {
        return ['Possible match — review', 60, 'Very close coordinates but different name'];
    }
    return ['Uncertain', 0, 'Not enough agreement for a proposed link'];
}

/** Keep the exported report safe when opened in spreadsheet applications. */
function llama_nps_match_csv_safe(mixed $value): string
{
    $cell = (string) ($value ?? '');
    // A leading Unicode BOM, whitespace, control character, or formula
    // prefix must never make untrusted source data executable as a formula.
    if (preg_match('/^[\x00-\x20\x{FEFF}]*[=+@\-]/u', $cell)) {
        return "'" . $cell;
    }
    return $cell;
}

function llama_nps_match_first_search_token(string $name): string
{
    $words = llama_nps_match_words($name);
    foreach ($words as $word) {
        if (strlen($word) >= 4) {
            return substr($word, 0, 4);
        }
    }
    return '';
}

/** Limit per-source cache reads; queries only known RIDB schema columns. */
function llama_nps_match_candidates(
    PDO $ridb,
    array $npsRecord,
    string $recordName
): array {
    $latitude = llama_nps_match_float($npsRecord['latitude'] ?? null);
    $longitude = llama_nps_match_float($npsRecord['longitude'] ?? null);
    $facilityId = llama_nps_match_ridb_id($npsRecord);
    $candidateRows = [];

    $addRows = static function (PDOStatement $statement) use (&$candidateRows): void {
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $candidateRows[(string) $row['ridb_facility_id']] = $row;
        }
    };

    if ($facilityId !== '') {
        $statement = $ridb->prepare(
            'SELECT ridb_facility_id, facility_name, latitude, longitude
               FROM ridb_facilities
              WHERE ridb_facility_id = ? LIMIT 1'
        );
        $statement->execute([$facilityId]);
        $addRows($statement);
    }

    $token = llama_nps_match_first_search_token($recordName);
    if ($token !== '') {
        $statement = $ridb->prepare(
            'SELECT ridb_facility_id, facility_name, latitude, longitude
               FROM ridb_facilities
              WHERE facility_name LIKE ? LIMIT 80'
        );
        $statement->execute([$token . '%']);
        $addRows($statement);
    }

    if ($latitude !== null && $longitude !== null) {
        // A small geographic range helps locate official records under
        // alternate names. Bounds are conservative and review-only.
        $statement = $ridb->prepare(
            'SELECT ridb_facility_id, facility_name, latitude, longitude
               FROM ridb_facilities
              WHERE latitude BETWEEN ? AND ?
                AND longitude BETWEEN ? AND ? LIMIT 120'
        );
        $statement->execute([
            $latitude - 0.15, $latitude + 0.15,
            $longitude - 0.18, $longitude + 0.18,
        ]);
        $addRows($statement);
    }

    $ranked = [];
    foreach ($candidateRows as $row) {
        $ridbId = (string) $row['ridb_facility_id'];
        $otherName = (string) $row['facility_name'];
        $distance = llama_nps_match_distance_miles(
            $latitude,
            $longitude,
            llama_nps_match_float($row['latitude'] ?? null),
            llama_nps_match_float($row['longitude'] ?? null)
        );
        $nameScore = llama_nps_match_name_similarity($recordName, $otherName);
        [$category, $rank, $reason] = llama_nps_match_category(
            $facilityId !== '' && $facilityId === $ridbId,
            $nameScore,
            $distance
        );
        if ($category === 'Uncertain') {
            continue;
        }
        $ranked[] = [
            'ridb_id' => $ridbId,
            'ridb_name' => $otherName,
            'distance' => $distance,
            'category' => $category,
            'rank' => $rank,
            'reason' => $reason,
            'name_agreement' => $nameScore,
            'coordinates' => llama_nps_match_coord_text(
                llama_nps_match_float($row['latitude'] ?? null),
                llama_nps_match_float($row['longitude'] ?? null)
            ),
        ];
    }

    usort($ranked, static function (array $a, array $b): int {
        $byRank = $b['rank'] <=> $a['rank'];
        return $byRank !== 0 ? $byRank : strcmp($a['ridb_id'], $b['ridb_id']);
    });

    // When official IDs agree, nearby but unrelated campgrounds/visitor
    // centers must not appear as competing source-identity candidates.
    if ($facilityId !== '') {
        foreach ($ranked as $candidate) {
            if ($candidate['ridb_id'] === $facilityId
                && $candidate['category'] === 'Strong candidate — review') {
                return [$candidate];
            }
        }
    }
    return array_slice($ranked, 0, 3);
}

/** Existing Place links are read only; they are not proof NPS is linked. */
function llama_nps_match_existing_places(PDO $main, array $ridbIds): array
{
    $ridbIds = array_values(array_unique(array_filter($ridbIds)));
    if (!$ridbIds) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($ridbIds), '?'));
    $statement = $main->prepare(
        'SELECT s.source_external_id, p.id AS place_id, p.name AS place_name,
                p.slug AS place_slug
           FROM place_external_sources s
           JOIN places p ON p.id = s.place_id
          WHERE s.source_provider = \'ridb\'
            AND s.source_external_id IN (' . $placeholders . ')'
    );
    $statement->execute($ridbIds);
    $result = [];
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $result[(string) $row['source_external_id']] = $row;
    }
    return $result;
}

/**
 * Rank exact official ID candidates across the filtered catalog without
 * running the more expensive fuzzy/nearby search for every campground.
 * The full candidate lookup and confirmation safeguards still run per page.
 */
function llama_nps_match_priority(PDO $nps, PDO $ridb, string $predicate, array $params): array
{
    $metadata = $nps->prepare(
        "SELECT record_id, park_code, record_name, source_hash,
                JSON_VALUE(source_json, '$.name') AS source_name,
                JSON_VALUE(source_json, '$.reservationUrl') AS reservation_url,
                JSON_VALUE(source_json, '$.latitude') AS latitude,
                JSON_VALUE(source_json, '$.longitude') AS longitude
           FROM nps_raw_records WHERE " . $predicate
    );
    $metadata->execute($params);
    $rows = $metadata->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $ids = [];
    foreach ($rows as &$row) {
        $row['reservation_id'] = llama_nps_match_ridb_id(['reservationUrl' => $row['reservation_url']]);
        if ($row['reservation_id'] !== '') {
            $ids[$row['reservation_id']] = $row['reservation_id'];
        }
    }
    unset($row);
    $facilities = [];
    foreach (array_chunk(array_values($ids), 200) as $batch) {
        $stmt = $ridb->prepare('SELECT ridb_facility_id, facility_name, latitude, longitude FROM ridb_facilities WHERE ridb_facility_id IN (' .
            implode(',', array_fill(0, count($batch), '?')) . ')');
        $stmt->execute($batch);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $facility) {
            $facilities[(string) $facility['ridb_facility_id']] = $facility;
        }
    }
    $reviews = [];
    try {
        $history = $nps->query(
            "SELECT e.nps_park_code, e.nps_record_id, e.decision, e.nps_source_hash, e.ridb_facility_id
               FROM nps_ridb_review_events e
               JOIN (SELECT MAX(id) AS id FROM nps_ridb_review_events GROUP BY nps_park_code,nps_record_id) latest ON latest.id=e.id"
        );
        foreach ($history->fetchAll(PDO::FETCH_ASSOC) ?: [] as $review) {
            $reviews[$review['nps_park_code'] . ':' . $review['nps_record_id']] = $review;
        }
    } catch (PDOException $exception) {
        if (($exception->errorInfo[1] ?? null) !== 1146) {
            throw $exception;
        }
        // Installation notice is handled by the existing review flow.
    }
    $strong = 0;
    foreach ($rows as &$row) {
        $key = $row['park_code'] . ':' . $row['record_id'];
        $review = $reviews[$key] ?? null;
        $id = $row['reservation_id'];
        $facility = $facilities[$id] ?? null;
        $category = '';
        $distance = null;
        if ($facility !== null) {
            $distance = llama_nps_match_distance_miles(
                llama_nps_match_float($row['latitude']),
                llama_nps_match_float($row['longitude']),
                llama_nps_match_float($facility['latitude']),
                llama_nps_match_float($facility['longitude'])
            );
            $nameScore = llama_nps_match_name_similarity((string) ($row['source_name'] ?? $row['record_name']), (string) $facility['facility_name']);
            [$category] = llama_nps_match_category(true, $nameScore, $distance);
        }
        $verified = $review !== null && $review['nps_source_hash'] === $row['source_hash']
            && (($review['decision'] === 'confirmed_match' && (string) $review['ridb_facility_id'] === $id
                && $category === 'Strong candidate — review')
                || ($review['decision'] === 'nps_only_reviewed' && $id === ''));
        // Exact-ID candidates first; unknown/contradictory IDs next;
        // NPS-only or fuzzy suggestions next; current reviewed decisions last.
        $row['priority'] = $verified ? 3 : ($category === 'Strong candidate — review' ? 0 : ($id !== '' ? 1 : 2));
        $row['distance'] = $distance ?? INF;
        if ($row['priority'] === 0) {
            $strong++;
        }
    }
    unset($row);
    usort($rows, static function (array $a, array $b): int {
        $rank = $a['priority'] <=> $b['priority'];
        if ($rank !== 0) return $rank;
        if ($a['priority'] === 0 && ($distance = $a['distance'] <=> $b['distance']) !== 0) return $distance;
        return strcasecmp((string) $a['park_code'], (string) $b['park_code'])
            ?: strcasecmp((string) $a['record_name'], (string) $b['record_name'])
            ?: strcmp((string) $a['record_id'], (string) $b['record_id']);
    });
    return ['rows' => $rows, 'strong' => $strong];
}

/** Cached campsite records are evidence, not a promise of full source coverage. */
function llama_nps_match_site_evidence(PDO $ridb, array $ids): array
{
    $result = [];
    $ids = array_values(array_unique(array_filter($ids)));
    foreach (array_chunk($ids, 200) as $batch) {
        $stmt = $ridb->prepare(
            "SELECT ridb_facility_id,
                    COUNT(DISTINCT ridb_campsite_id) AS site_count,
                    COUNT(DISTINCT CASE WHEN LOWER(JSON_VALUE(source_json,'$.CampsiteReservable')) IN ('true','1')
                        THEN ridb_campsite_id END) AS reservable_count,
                    COUNT(DISTINCT CASE WHEN LOWER(JSON_VALUE(source_json,'$.CampsiteReservable')) IN ('true','1','false','0')
                        THEN ridb_campsite_id END) AS known_reservation_count
               FROM ridb_campsites
              WHERE ridb_facility_id IN (" . implode(',', array_fill(0, count($batch), '?')) . ")
              GROUP BY ridb_facility_id"
        );
        $stmt->execute($batch);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $result[(string) $row['ridb_facility_id']] = [
                'sites' => (int) $row['site_count'],
                'reservable' => (int) $row['reservable_count'],
                'known' => (int) $row['known_reservation_count'],
            ];
        }
    }
    return $result;
}

function llama_nps_match_coord_text(?float $lat, ?float $lon): string
{
    if ($lat === null || $lon === null || abs($lat) > 90.0 || abs($lon) > 180.0
        || ($lat == 0.0 && $lon == 0.0)) {
        return 'Not provided';
    }
    return number_format($lat, 5, '.', '') . ', ' . number_format($lon, 5, '.', '');
}

function llama_nps_match_audit(PDO $nps, PDO $ridb, ?PDO $main, string $park = '', string $search = '', int $page = 1, bool $export = false, string $sort = 'review'): array
{
    $where = ["resource_type = 'campgrounds'"];
    $params = [];
    if ($park !== '') {
        $where[] = 'LOWER(park_code) = ?';
        $params[] = $park;
    }
    if ($search !== '') {
        $where[] = '(record_name LIKE ? OR record_id = ? OR park_code = ?)';
        $params[] = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
        $params[] = $search;
        $params[] = strtolower($search);
    }
    $predicate = implode(' AND ', $where);
    $count = $nps->prepare("SELECT COUNT(*) FROM nps_raw_records WHERE " . $predicate);
    $count->execute($params);
    $total = (int) $count->fetchColumn();
    $perPage = 25;
    $pages = max(1, (int) ceil($total / $perPage));
    $page = max(1, min($pages, $page));
    $priority = null;
    $orderedKeys = [];
    if ($sort === 'review' && !$export) {
        $priority = llama_nps_match_priority($nps, $ridb, $predicate, $params);
        $selected = array_slice($priority['rows'], ($page - 1) * $perPage, $perPage);
        $pairs = [];
        $queryParams = [];
        foreach ($selected as $record) {
            $pairs[] = '(park_code = ? AND record_id = ?)';
            $queryParams[] = $record['park_code'];
            $queryParams[] = $record['record_id'];
            $orderedKeys[$record['park_code'] . ':' . $record['record_id']] = count($orderedKeys);
        }
        $stmt = $nps->prepare(
            "SELECT record_id, park_code, record_name, source_url, source_json, source_hash
               FROM nps_raw_records WHERE resource_type='campgrounds' AND (" .
            ($pairs ? implode(' OR ', $pairs) : '1=0') . ")"
        );
        $stmt->execute($queryParams);
    } else {
        $limit = $export ? '' : ' LIMIT ' . $perPage . ' OFFSET ' . (($page - 1) * $perPage);
        $stmt = $nps->prepare(
            "SELECT record_id, park_code, record_name, source_url, source_json, source_hash
               FROM nps_raw_records WHERE " . $predicate .
            " ORDER BY park_code, record_name, record_id" . $limit
        );
        $stmt->execute($params);
    }

    $rows = [];
    $seen = 0;
    $allIds = [];
    while (($item = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
        $json = json_decode((string) $item['source_json'], true);
        if (!is_array($json)) {
            continue;
        }
        $seen++;
        $name = trim((string) ($json['name'] ?? $item['record_name']));
        try {
            $matches = llama_nps_match_candidates($ridb, $json, $name);
        } catch (Throwable $exception) {
            // Include the source record being compared so failures are
            // actionable without exposing credentials or raw API responses.
            throw new RuntimeException(
                'RIDB candidate lookup failed for NPS record '
                . (string) $item['record_id'] . ' (' . $name . '): '
                . $exception->getMessage(),
                0,
                $exception
            );
        }
        foreach ($matches as $candidate) {
            $allIds[] = $candidate['ridb_id'];
        }
        $rows[] = [
            'park' => (string) $item['park_code'],
            'nps_id' => (string) $item['record_id'],
            'nps_source_hash' => (string) $item['source_hash'],
            'name' => $name,
            'nps_url' => (string) ($item['source_url'] ?? ''),
            'reservation_id' => llama_nps_match_ridb_id($json),
            'nps_coordinates' => llama_nps_match_coord_text(
                llama_nps_match_float($json['latitude'] ?? null),
                llama_nps_match_float($json['longitude'] ?? null)
            ),
            'nps_total_sites' => (string) ($json['campsites']['totalSites'] ?? ''),
            'nps_reservable_sites' => (string) ($json['numberOfSitesReservable'] ?? ''),
            'nps_rv_max_ft' => (string) ($json['accessibility']['rvMaxLength'] ?? ''),
            'matches' => $matches,
        ];
    }

    $links = [];
    $linkNotice = '';
    if ($main instanceof PDO && $allIds) {
        try {
            $links = llama_nps_match_existing_places($main, $allIds);
        } catch (Throwable) {
            $linkNotice = 'Published Place link lookup is unavailable. Matching still works without it.';
        }
    }

    $siteEvidence = [];
    if (!$export && $allIds) {
        try {
            $siteEvidence = llama_nps_match_site_evidence($ridb, $allIds);
        } catch (Throwable $exception) {
            // Optional context must not disable identity review.
            $linkNotice .= ($linkNotice !== '' ? ' ' : '') . 'Cached RIDB campsite counts are unavailable.';
        }
    }

    foreach ($rows as &$row) {
        foreach ($row['matches'] as &$candidate) {
            $candidate['linked_place'] = $links[$candidate['ridb_id']] ?? null;
            $candidate['site_evidence'] = $siteEvidence[$candidate['ridb_id']] ?? null;
        }
        unset($candidate);
    }
    unset($row);

    if ($orderedKeys) {
        usort($rows, static fn(array $a, array $b): int =>
            $orderedKeys[$a['park'] . ':' . $a['nps_id']] <=> $orderedKeys[$b['park'] . ':' . $b['nps_id']]);
    }
    return ['rows' => $rows, 'strong' => $priority['strong'] ?? null, 'checked' => $seen, 'total' => $total, 'page' => $page, 'pages' => $pages, 'link_notice' => $linkNotice];
}

/**
 * Identify source IDs found in NPS reservation links but not yet available
 * in the local RIDB facility cache. No fuzzy matching is used here.
 */
function llama_nps_match_uncached_ridb_ids(PDO $ridb, array $audit): array
{
    $check = $ridb->prepare(
        'SELECT 1 FROM ridb_facilities WHERE ridb_facility_id = ? LIMIT 1'
    );
    $missing = [];
    foreach ((array) ($audit['rows'] ?? []) as $row) {
        $id = trim((string) ($row['reservation_id'] ?? ''));
        if (!preg_match('/^[0-9]{1,16}$/D', $id) || isset($missing[$id])) {
            continue;
        }
        $check->execute([$id]);
        if ($check->fetchColumn() === false) {
            $missing[$id] = (string) ($row['name'] ?? 'Unnamed NPS campground');
        }
    }
    return $missing;
}

/**
 * Review events are append-only. The latest event per park and NPS record
 * governs its review state; source records and published Places are untouched.
 */
function llama_nps_match_review_history(PDO $nps, array $audit): array
{
    // Bound the review lookup to the campground records currently on screen.
    // The complete historical log can grow without slowing each page load.
    $where = [];
    $parameters = [];
    foreach ($audit['rows'] as $row) {
        $where[] = '(nps_park_code = ? AND nps_record_id = ?)';
        $parameters[] = (string) $row['park'];
        $parameters[] = (string) $row['nps_id'];
    }
    if (!$where) {
        return [];
    }
    $statement = $nps->prepare(
        'SELECT id, nps_park_code, nps_record_id, decision, ridb_facility_id,
                nps_source_hash, ridb_name_at_review, reviewer_user_id,
                review_note, reviewed_at
           FROM nps_ridb_review_events
          WHERE ' . implode(' OR ', $where) . '
          ORDER BY id DESC'
    );
    $statement->execute($parameters);
    $latest = [];
    while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
        $key = (string) $row['nps_park_code'] . ':' . (string) $row['nps_record_id'];
        if (!isset($latest[$key])) {
            $latest[$key] = $row;
        }
    }
    return $latest;
}

/**
 * A unique exact Recreation.gov identifier is required for pair confirmation.
 * Fuzzy suggestions can never produce a permanent source-identity decision.
 */
function llama_nps_match_confirmable(array $row): ?array
{
    $reservationId = (string) ($row['reservation_id'] ?? '');
    if ($reservationId === '') {
        return null;
    }
    foreach ($row['matches'] as $candidate) {
        if ((string) $candidate['ridb_id'] !== $reservationId
            || (string) $candidate['category'] !== 'Strong candidate — review') {
            continue;
        }
        return $candidate;
    }
    return null;
}

function llama_nps_match_review_write(
    PDO $nps,
    PDO $ridb,
    array $audit,
    array $existing,
    string $action,
    string $park,
    string $id,
    string $notes,
    int $reviewer
): void {
    if (!in_array($action, ['confirm_pair', 'nps_only_reviewed', 'reopen_review'], true)) {
        throw new InvalidArgumentException('Unknown review action.');
    }
    $target = null;
    foreach ($audit['rows'] as $row) {
        if ($row['park'] === $park && $row['nps_id'] === $id) {
            $target = $row;
            break;
        }
    }
    if ($target === null) {
        throw new RuntimeException('That NPS campground is not in the current comparison.');
    }
    $decision = $action === 'confirm_pair' ? 'confirmed_match'
        : ($action === 'nps_only_reviewed' ? 'nps_only_reviewed' : 'unresolved');
    $ridbId = null;
    $ridbName = null;
    if ($action === 'confirm_pair') {
        $candidate = llama_nps_match_confirmable($target);
        if ($candidate === null) {
            throw new RuntimeException(
                'No verified exact-ID candidate is available. Do not confirm a nearby facility.'
            );
        }
        $ridbId = (string) $candidate['ridb_id'];
        $ridbName = (string) $candidate['ridb_name'];
        // Check the latest review for *every* NPS record, not merely the
        // currently displayed pilot parks. An older superseded review does
        // not reserve its former RIDB facility.
        $conflicts = $nps->prepare(
            'SELECT e.nps_park_code, e.nps_record_id
               FROM nps_ridb_review_events e
          LEFT JOIN nps_ridb_review_events later
                 ON later.nps_park_code = e.nps_park_code
                AND later.nps_record_id = e.nps_record_id
                AND later.id > e.id
              WHERE e.ridb_facility_id = ?
                AND e.decision = ?
                AND later.id IS NULL'
        );
        $conflicts->execute([$ridbId, 'confirmed_match']);
        foreach ($conflicts->fetchAll(PDO::FETCH_ASSOC) ?: [] as $link) {
            if ((string) $link['nps_record_id'] !== $id) {
                throw new RuntimeException(
                    'This RIDB facility has already been confirmed for a different NPS record.'
                );
            }
        }
        $check = $ridb->prepare(
            'SELECT facility_name FROM ridb_facilities WHERE ridb_facility_id = ? LIMIT 1'
        );
        $check->execute([$ridbId]);
        $name = $check->fetchColumn();
        if ($name === false) {
            throw new RuntimeException('The RIDB facility is no longer in the source cache.');
        }
        $ridbName = (string) $name;
    }
    if ($action === 'nps_only_reviewed' && $target['reservation_id'] !== '') {
        throw new RuntimeException(
            'An official Recreation.gov ID is present. Investigate it before declaring no RIDB match.'
        );
    }
    $notes = trim($notes);
    if (strlen($notes) > 1000) {
        throw new InvalidArgumentException('Review notes must be 1,000 bytes or shorter.');
    }
    if ($action === 'nps_only_reviewed' && $notes === '') {
        throw new InvalidArgumentException('Explain what was checked before marking an NPS-only record.');
    }
    $nps->prepare(
        'INSERT INTO nps_ridb_review_events
         (nps_park_code, nps_record_id, decision, ridb_facility_id,
          nps_source_hash, ridb_name_at_review, reviewer_user_id, review_note,
          reviewed_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())'
    )->execute([
        $park, $id, $decision, $ridbId,
        (string) $target['nps_source_hash'], $ridbName, $reviewer, $notes,
    ]);
}

function llama_nps_match_apply_reviews(array &$data, array $reviews): void
{
    foreach ($data['rows'] as &$row) {
        $key = $row['park'] . ':' . $row['nps_id'];
        $row['review'] = $reviews[$key] ?? null;
        $row['confirmable'] = llama_nps_match_confirmable($row);
        $row['review_stale'] = $row['review'] !== null
            && (string) $row['review']['nps_source_hash'] !== $row['nps_source_hash'];
    }
    unset($row);
}

/**
 * Export the original RIDB facility JSON for manually reviewed, current
 * NPS/RIDB identity pairs. This does not fetch external APIs or change data.
 * The source cache is authoritative for the value being exported; matching
 * here only determines which record we are permitted to compare.
 */
function llama_nps_match_reviewed_ridb_source_export(
    PDO $ridb,
    array $rows
): array {
    $statement = $ridb->prepare(
        'SELECT ridb_facility_id, facility_name, facility_type_description,
                latitude, longitude, last_updated_date, source_json
           FROM ridb_facilities
          WHERE ridb_facility_id = ? LIMIT 1'
    );

    $records = [];
    $skipped = [];
    $confirmed = 0;
    $usedRidbIds = [];
    foreach ($rows as $row) {
        $review = $row['review'] ?? null;
        if (!is_array($review) || ($review['decision'] ?? '') !== 'confirmed_match') {
            continue;
        }
        $confirmed++;
        $npsIdentity = (string) ($row['park'] ?? '') . ':'
            . (string) ($row['nps_id'] ?? '');
        if (!empty($row['review_stale'])) {
            $skipped[] = [
                'nps_identity' => $npsIdentity,
                'reason' => 'NPS source changed since identity confirmation',
            ];
            continue;
        }
        $ridbId = trim((string) ($review['ridb_facility_id'] ?? ''));
        $verifiedCandidate = $row['confirmable'] ?? null;
        if ($ridbId === '' || !is_array($verifiedCandidate)
            || (string) $verifiedCandidate['ridb_id'] !== $ridbId) {
            $skipped[] = [
                'nps_identity' => $npsIdentity,
                'reason' => 'Reviewed RIDB identifier no longer matches a current exact-ID candidate',
            ];
            continue;
        }
        if (isset($usedRidbIds[$ridbId])) {
            $skipped[] = [
                'nps_identity' => $npsIdentity,
                'reason' => 'Duplicate reviewed RIDB identity in export',
            ];
            continue;
        }
        $usedRidbIds[$ridbId] = true;

        $statement->execute([$ridbId]);
        $source = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($source)) {
            $skipped[] = [
                'nps_identity' => $npsIdentity,
                'reason' => 'RIDB facility no longer available in the source cache',
            ];
            continue;
        }
        try {
            $raw = json_decode(
                (string) ($source['source_json'] ?? ''),
                true,
                512,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException) {
            $raw = null;
        }
        if (!is_array($raw) || array_is_list($raw)) {
            $skipped[] = [
                'nps_identity' => $npsIdentity,
                'reason' => 'RIDB facility source JSON is unavailable or invalid',
            ];
            continue;
        }
        $records[] = [
            'nps_identity' => [
                'park_code' => (string) $row['park'],
                'record_id' => (string) $row['nps_id'],
                'campground_name' => (string) $row['name'],
                'source_hash_at_review' => (string) $review['nps_source_hash'],
                'reviewed_at_utc' => (string) $review['reviewed_at'],
            ],
            'ridb_identity' => [
                'facility_id' => (string) $source['ridb_facility_id'],
                'facility_name' => (string) $source['facility_name'],
                'facility_type' => (string) $source['facility_type_description'],
                'latitude' => $source['latitude'],
                'longitude' => $source['longitude'],
                'last_updated_at_source' => $source['last_updated_date'],
            ],
            'ridb_original_record' => $raw,
        ];
    }
    return [
        'description' => 'Read-only raw RIDB facility records for confirmed NPS/RIDB identity pairs. No Llama Scout Place links are inferred.',
        'generated_at_utc' => gmdate('Y-m-d\\TH:i:s\\Z'),
        'reviewed_confirmed_records' => $confirmed,
        'exported_facilities' => count($records),
        'skipped_facilities' => count($skipped),
        'records' => $records,
        'skipped' => $skipped,
    ];
}

$parkFilter = strtolower(trim((string) ($_GET['park'] ?? '')));
$searchFilter = substr(trim((string) ($_GET['q'] ?? '')), 0, 200);
$selectedPage = max(1, (int) ($_GET['page'] ?? 1));
$sortFilter = ($_GET['sort'] ?? 'review') === 'park' ? 'park' : 'review';
$exportRequested = in_array((string) ($_GET['format'] ?? ''), ['csv','ridb-source-json'], true)
    && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST';
$parkOptions = [];
$matchUrl = static function (array $overrides = []) use ($parkFilter, $searchFilter, $selectedPage, $sortFilter): string {
    return '/nps-ridb-matches.php?' . http_build_query(array_merge(
        ['park' => $parkFilter, 'q' => $searchFilter, 'page' => $selectedPage, 'sort' => $sortFilter], $overrides));
};

$error = '';
$ridbError = '';
$npsError = '';
$sourceNotice = '';
$reviewNotice = '';
$reviewInstallNotice = '';
$reviewReady = false;
$reviewHistory = [];
$missingFacilityIds = [];
$data = ['rows' => [], 'checked' => 0, 'link_notice' => ''];
$ridbReady = false;
$npsReady = false;

try {
    $nps = nps_db();
    $nps->query(
        'SELECT record_id, park_code, record_name, source_url, source_json
         FROM nps_raw_records LIMIT 1'
    );
    $npsReady = true;
    $parkOptions = $nps->query("SELECT DISTINCT park_code FROM nps_raw_records WHERE resource_type='campgrounds' AND park_code <> '' ORDER BY park_code")->fetchAll(PDO::FETCH_COLUMN) ?: [];
} catch (Throwable $exception) {
    $npsError = 'NPS source cache check failed: ' . $exception->getMessage();
}

try {
    $ridb = ridb_db();
    $ridb->query(
        'SELECT ridb_facility_id, facility_name, latitude, longitude
         FROM ridb_facilities LIMIT 1'
    );
    $ridbReady = true;
} catch (Throwable $exception) {
    $ridbError = 'RIDB facility cache check failed: ' . $exception->getMessage();
}

if ($npsReady && $ridbReady) {
    try {
        // Primary database is optional to this source-to-source comparison.
        $main = null;
        try {
            $main = db();
        } catch (Throwable) {
            // The RIDB/NPS comparison remains available independently.
        }
        $data = llama_nps_match_audit($nps, $ridb, $main, $parkFilter, $searchFilter, $selectedPage, $exportRequested, $sortFilter);
        $missingFacilityIds = llama_nps_match_uncached_ridb_ids($ridb, $data);

        try {
            $reviewHistory = llama_nps_match_review_history($nps, $data);
            $reviewReady = true;
        } catch (PDOException $exception) {
            if (($exception->errorInfo[1] ?? null) !== 1146) {
                throw $exception;
            }
            $reviewInstallNotice = 'Source-identity review is unavailable until the NPS review table SQL is installed.';
        }

        if ($reviewReady
            && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
            && in_array((string) ($_POST['action'] ?? ''),
                ['confirm_pair', 'nps_only_reviewed', 'reopen_review'], true)) {
            if (!moderation_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
                throw new RuntimeException('Your session token expired. Reload and try again.');
            }
            $park = trim((string) ($_POST['nps_park_code'] ?? ''));
            $id = trim((string) ($_POST['nps_record_id'] ?? ''));
            $reviewAction = (string) $_POST['action'];
            if ($park === '' || $id === '') {
                throw new InvalidArgumentException('Choose an NPS campground to review.');
            }
            // A ranked queue can move while an admin is reading it. Recompute
            // the exact submitted campground and revalidate its evidence.
            $targetData = llama_nps_match_audit($nps, $ridb, $main, strtolower($park), $id, 1, false, 'park');
            llama_nps_match_review_write(
                $nps, $ridb, $targetData, $reviewHistory, $reviewAction,
                $park, $id, (string) ($_POST['review_note'] ?? ''),
                (int) ($adminUser['id'] ?? 0)
            );
            $data = llama_nps_match_audit($nps, $ridb, $main, $parkFilter, $searchFilter, $selectedPage, false, $sortFilter);
            $missingFacilityIds = llama_nps_match_uncached_ridb_ids($ridb, $data);
            $reviewHistory = llama_nps_match_review_history($nps, $data);
            $reviewNotice = 'Review decision saved in the NPS audit trail. No Llama Scout Place was changed.';
        }
        llama_nps_match_apply_reviews($data, $reviewHistory);

        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
            && ($_POST['action'] ?? '') === 'fetch_ridb_facility'
        ) {
            if (!moderation_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
                throw new RuntimeException('Your session token expired. Reload and try again.');
            }
            $requestedId = trim((string) ($_POST['ridb_facility_id'] ?? ''));
            if (!array_key_exists($requestedId, $missingFacilityIds)) {
                throw new InvalidArgumentException(
                    'Choose a Recreation.gov facility ID from the uncached list.'
                );
            }

            // This admin-triggered request reads a single official facility.
            // It writes ONLY to the existing dedicated RIDB source cache.
            // Published Places, campsite records, Scout facts, and source
            // linkages are intentionally not modified.
            $response = llama_ridb_facility($requestedId);
            $record = llama_ridb_response_record($response);
            $returnedId = trim((string) llama_ridb_record_value(
                $record, ['FacilityID', 'facilityID', 'facility_id'], ''
            ));
            if ($returnedId !== $requestedId) {
                throw new RuntimeException(
                    'RIDB did not return the requested facility ID. Nothing was cached.'
                );
            }
            $count = llama_ridb_store_facilities($ridb, [$record]);
            if ($count !== 1) {
                throw new RuntimeException(
                    'RIDB did not confirm the facility cache update.'
                );
            }
            $sourceNotice = 'RIDB facility ' . $requestedId
                . ' was added to the source cache. No Place was created or modified.';
            // Re-evaluate the report using the newly cached official record.
            $data = llama_nps_match_audit($nps, $ridb, $main, $parkFilter, $searchFilter, $selectedPage, $exportRequested, $sortFilter);
            $missingFacilityIds = llama_nps_match_uncached_ridb_ids($ridb, $data);
            $reviewHistory = llama_nps_match_review_history($nps, $data);
            llama_nps_match_apply_reviews($data, $reviewHistory);
        }
    } catch (Throwable $exception) {
        // Admin-only page. Show the actual failed operation rather than a
        // misleading blanket assertion that the schemas are missing.
        $error = 'The source comparison failed: ' . $exception->getMessage();
    }
}

// The NPS source export was already supplied for Phase 1B. Exporting the
// paired original RIDB records completes the source-to-source evidence set.
// This endpoint remains owner/admin-only through moderation_require_admin().
if ($exportRequested && ($_GET['format'] ?? '') === 'ridb-source-json'
    && $error === '' && $npsReady && $ridbReady && $reviewReady) {
    try {
        $payload = llama_nps_match_reviewed_ridb_source_export(
            $ridb,
            (array) ($data['rows'] ?? [])
        );
        $json = json_encode(
            $payload,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="nps-reviewed-ridb-sources.json"');
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Content-Type-Options: nosniff');
        echo $json;
        exit;
    } catch (Throwable $exception) {
        $error = 'Reviewed RIDB source export failed: ' . $exception->getMessage();
    }
}

if ($exportRequested && ($_GET['format'] ?? '') === 'csv' && !$error && $npsReady && $ridbReady) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="nps-ridb-match-audit.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'wb');
    if ($out !== false) {
        fputcsv($out, [
            'NPS park code', 'NPS campground', 'NPS record ID', 'NPS source URL',
            'Recreation.gov campground ID', 'NPS total sites', 'NPS reservable sites',
            'NPS RV limit (ft)', 'RIDB facility ID', 'RIDB facility name',
            'Distance (miles)', 'Name agreement', 'Assessment', 'Reason',
            'Linked Llama Scout Place ID', 'Linked Llama Scout Place name',
            'Reviewed identity decision', 'Reviewed RIDB ID',
            'NPS source changed since review', 'Review notes', 'Reviewed UTC',
        ]);
        foreach ($data['rows'] as $row) {
            foreach ($row['matches'] ?: [[
                'ridb_id' => '', 'ridb_name' => '', 'distance' => null,
                'name_agreement' => 0, 'category' => 'No candidate in cached RIDB',
                'reason' => 'Does not establish that the facility is absent from RIDB',
                'linked_place' => null,
            ]] as $candidate) {
                $linked = (array) ($candidate['linked_place'] ?? []);
                fputcsv($out, array_map('llama_nps_match_csv_safe', [
                    $row['park'], $row['name'], $row['nps_id'], $row['nps_url'],
                    $row['reservation_id'], $row['nps_total_sites'],
                    $row['nps_reservable_sites'], $row['nps_rv_max_ft'],
                    $candidate['ridb_id'], $candidate['ridb_name'],
                    $candidate['distance'] === null ? '' : round($candidate['distance'], 2),
                    $candidate['name_agreement'], $candidate['category'],
                    $candidate['reason'], $linked['place_id'] ?? '',
                    $linked['place_name'] ?? '',
                    $row['review']['decision'] ?? 'unresolved',
                    $row['review']['ridb_facility_id'] ?? '',
                    !empty($row['review_stale']) ? 'Yes' : 'No',
                    $row['review']['review_note'] ?? '',
                    $row['review']['reviewed_at'] ?? '',
                ]));
            }
        }
        fclose($out);
    }
    exit;
}

$adminPageTitle = 'Review source matches';
$adminPageEyebrow = 'Map Data';
$adminActiveNav = 'nps-importer';
require __DIR__ . '/_header.php';
?>

<div class="nps-source-layout nps-match-layout">
<section class="admin-panel">
    <header class="admin-panel-header">
        <h2>Review source matches</h2>
        <a class="admin-button is-secondary" href="/nps-place-import.php">Back to campgrounds</a>
    </header>
    <p>Compare NPS and RIDB campground identities. Confirming a match records a review only; it never changes a Place.</p>
    <?php if ($npsReady && $ridbReady && $error === ''): ?>
    <form class="nps-match-filters" method="get" action="/nps-ridb-matches.php">
        <label><span>Park</span><select name="park"><option value="">All parks</option>
        <?php foreach ($parkOptions as $park): ?>
            <option value="<?= moderation_e((string) $park) ?>" <?= strtolower((string) $park) === $parkFilter ? 'selected' : '' ?>><?= moderation_e(strtoupper((string) $park)) ?></option>
        <?php endforeach; ?></select></label>
        <label><span>Campground, park code or NPS ID</span><input name="q" value="<?= moderation_e($searchFilter) ?>" placeholder="Search campgrounds"></label>
        <label><span>Sort</span><select name="sort"><option value="review" <?= $sortFilter === 'review' ? 'selected' : '' ?>>Needs review first</option><option value="park" <?= $sortFilter === 'park' ? 'selected' : '' ?>>Park / campground</option></select></label>
        <button class="admin-button" type="submit">Apply filters</button>
        <a class="admin-button is-secondary" href="/nps-ridb-matches.php">Clear</a>
    </form>
    <?php endif; ?>
</section>

<?php if ($reviewNotice !== ''): ?>
<section class="admin-panel"><div class="admin-user-notice" role="status">
    <?= moderation_e($reviewNotice) ?>
</div></section>
<?php endif; ?>

<?php if ($reviewInstallNotice !== ''): ?>
<section class="admin-panel"><div class="admin-user-notice is-error" role="status">
    <?= moderation_e($reviewInstallNotice) ?>
</div></section>
<?php endif; ?>

<?php if ($sourceNotice !== ''): ?>
<section class="admin-panel">
    <div class="admin-user-notice" role="status">
        <?= moderation_e($sourceNotice) ?>
    </div>
</section>
<?php endif; ?>

<?php foreach ([$error, $npsError, $ridbError, $data['link_notice']] as $notice): ?>
    <?php if ($notice !== ''): ?>
        <section class="admin-panel">
            <div class="admin-user-notice is-error" role="status">
                <?= moderation_e($notice) ?>
            </div>
        </section>
    <?php endif; ?>
<?php endforeach; ?>

<?php if ($npsReady && $ridbReady && $error === ''): ?>
<section class="admin-panel">
    <header class="admin-panel-header">
        <div>
            <p>Cached source coverage</p>
            <h2><?= number_format($data['total']) ?> matching NPS campgrounds</h2>
        </div>
    </header>
    <p>Page <?= (int) $data['page'] ?> of <?= (int) $data['pages'] ?> · <?= (int) $data['checked'] ?> records compared · 25 per page</p>
    <p class="nps-match-caption">RIDB counts reflect cached campsite records only. Missing counts or coordinates are not disagreements.</p>
    <?php if ($data['strong'] !== null): ?><p><strong><?= (int) $data['strong'] ?> strong exact-ID candidates need review.</strong> Closest first; confirmation is manual.</p><?php endif; ?>
    <?php if ($missingFacilityIds): ?>
    <details class="nps-match-export"><summary><?= count($missingFacilityIds) ?> uncached Recreation.gov IDs on this page</summary>
        <form method="post" action="<?= moderation_e($matchUrl(['page' => $data['page']])) ?>">
            <input type="hidden" name="csrf_token"
                value="<?= moderation_e(moderation_csrf_token()) ?>">
            <input type="hidden" name="action" value="fetch_ridb_facility">
            <label>
                <span>Verify one uncached Recreation.gov facility ID</span>
                <select name="ridb_facility_id" required>
                    <?php foreach ($missingFacilityIds as $id => $name): ?>
                        <option value="<?= moderation_e((string) $id) ?>">
                            <?= moderation_e($name . ' — ' . $id) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <div class="admin-user-form-actions">
                <button class="admin-button" type="submit">
                    Fetch one facility into RIDB source cache
                </button>
            </div>
            <p>
                Imports one official RIDB facility record into the dedicated
                RIDB source cache. Does not publish or link a Llama Scout Place.
                Repeat only for the IDs you want to inspect.
            </p>
        </form>
    </details>
    <?php endif; ?>
    <?php if (!$data['rows']): ?>
        <div class="admin-empty-state">
            <p>No cached NPS campground records were found.</p>
        </div>
    <?php else: ?>
        <div class="admin-table-wrap">
            <table class="admin-table">
                <thead>
                    <tr>
                        <th>NPS campground</th>
                        
                        <th>RIDB candidate(s)</th>
                        <th>Existing Place link</th>
                        <th>Review</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($data['rows'] as $row): ?>
                    <tr>
                        <td>
                            <strong><?= moderation_e($row['name']) ?></strong>
                            <p><?= moderation_e(strtoupper($row['park'])) ?></p>
                        </td>
                        <td>
                            <?php if (!$row['matches']): ?>
                                <p>Not found in cached RIDB.</p>
                            <?php else: ?>
                                <?php foreach ($row['matches'] as $candidate): ?>
                                    <p>
                                        <strong><?= moderation_e($candidate['ridb_name']) ?></strong>
                                        (<?= moderation_e($candidate['ridb_id']) ?>)
                                    </p>
                                    <p><?= moderation_e($candidate['category']) ?></p>
                                    <p><strong>Distance:</strong> <?= $candidate['distance'] === null ? 'Unavailable' : moderation_e(number_format($candidate['distance'], 2) . ' mi') ?></p>
                                    <?php $sites = $candidate['site_evidence']; ?>
                                    <div class="nps-match-evidence">
                                        <span></span><strong>NPS</strong><strong>RIDB cache</strong>
                                        <span>Sites</span><span><?= moderation_e($row['nps_total_sites'] !== '' ? $row['nps_total_sites'] : 'Unknown') ?></span><span><?= $sites === null ? 'Not cached' : (int) $sites['sites'] ?></span>
                                        <span>Reservable</span><span><?= moderation_e($row['nps_reservable_sites'] !== '' ? $row['nps_reservable_sites'] : 'Unknown') ?></span><span><?php if ($sites === null): ?>Not cached<?php elseif ($sites['known'] === 0): ?>Unknown<?php else: ?><?= (int) $sites['reservable'] ?><?php if ($sites['known'] < $sites['sites']): ?> (<?= (int) ($sites['sites'] - $sites['known']) ?> unknown)<?php endif; ?><?php endif; ?></span>
                                    </div>
                                    

                                <?php endforeach; ?>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php $anyLink = false; ?>
                            <?php foreach ($row['matches'] as $candidate): ?>
                                <?php $linked = (array) ($candidate['linked_place'] ?? []); ?>
                                <?php if ($linked): $anyLink = true; ?>
                                    <p>
                                        <?= moderation_e($linked['place_name']) ?>
                                        (Place #<?= (int) $linked['place_id'] ?>)
                                    </p>
                                <?php endif; ?>
                            <?php endforeach; ?>
                            <?php if (!$anyLink): ?>
                                <p>No existing RIDB-linked Place identified.</p>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php $review = (array) ($row['review'] ?? []); ?>
                            <p><strong><?= moderation_e(match ($review['decision'] ?? '') {'confirmed_match'=>'Confirmed','nps_only_reviewed'=>'NPS only','unresolved'=>'Open',default=>'Unreviewed'}) ?></strong></p>
                            <?php if (!empty($row['review_stale'])): ?><p><strong>Source changed</strong></p><?php endif; ?>
                            <details class="nps-match-review"><summary><?= $row['confirmable'] !== null && (($review['decision'] ?? '') !== 'confirmed_match' || !empty($row['review_stale'])) ? 'Review candidate' : 'Review details' ?></summary>
                            <?php if (preg_match('~^https://~i', $row['nps_url'])): ?>
                                <a href="<?= moderation_e($row['nps_url']) ?>" target="_blank" rel="noopener noreferrer">NPS source</a>
                            <?php endif; ?>
                            <p><strong>NPS coordinates</strong><br><?= moderation_e($row['nps_coordinates']) ?></p>
                            <?php foreach ($row['matches'] as $candidate): ?>
                                <p><strong>RIDB coordinates<?= count($row['matches']) > 1 ? ' (' . moderation_e($candidate['ridb_id']) . ')' : '' ?></strong><br><?= moderation_e($candidate['coordinates']) ?></p>
                                <p><?= moderation_e($candidate['reason']) ?></p>
                            <?php endforeach; ?>
                            <?php if (!empty($row['review_stale'])): ?>
                                <p><strong>NPS source changed since review. Recheck before use.</strong></p>
                            <?php endif; ?>
                            <?php if (!empty($review['review_note'])): ?>
                                <p><?= moderation_e((string) $review['review_note']) ?></p>
                            <?php endif; ?>
                            <?php if (!empty($review['reviewed_at'])): ?>
                                <p>Reviewed UTC: <?= moderation_e((string) $review['reviewed_at']) ?></p>
                            <?php endif; ?>
                            <?php if ($reviewReady): ?>
                                <?php if ($row['confirmable'] !== null
                                    && (($review['decision'] ?? '') !== 'confirmed_match'
                                        || !empty($row['review_stale']))): ?>
                                <form method="post" action="<?= moderation_e($matchUrl(['page' => $data['page']])) ?>">
                                    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                                    <input type="hidden" name="action" value="confirm_pair">
                                    <input type="hidden" name="nps_park_code" value="<?= moderation_e($row['park']) ?>">
                                    <input type="hidden" name="nps_record_id" value="<?= moderation_e($row['nps_id']) ?>">
                                    <p>Exact Recreation.gov ID agrees.</p>
                                    <button class="admin-button is-secondary" type="submit">Confirm same facility</button>
                                </form>
                                <?php elseif ($row['reservation_id'] === ''
                                    && (($review['decision'] ?? '') !== 'nps_only_reviewed'
                                        || !empty($row['review_stale']))): ?>
                                <form method="post" action="<?= moderation_e($matchUrl(['page' => $data['page']])) ?>">
                                    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                                    <input type="hidden" name="action" value="nps_only_reviewed">
                                    <input type="hidden" name="nps_park_code" value="<?= moderation_e($row['park']) ?>">
                                    <input type="hidden" name="nps_record_id" value="<?= moderation_e($row['nps_id']) ?>">
                                    <label><span>Investigation notes (required)</span>
                                        <input name="review_note" maxlength="1000" required placeholder="Search performed or reason RIDB has no counterpart">
                                    </label>
                                    <button class="admin-button is-secondary" type="submit">Reviewed: no RIDB link identified</button>
                                </form>
                                <?php elseif (!$review): ?>
                                <p>Confirmation unavailable: investigate the official ID, name or coordinates. No match can be confirmed while evidence conflicts.</p>
                                <?php endif; ?>
                                <?php if ($review): ?>
                                <form method="post" action="<?= moderation_e($matchUrl(['page' => $data['page']])) ?>">
                                    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                                    <input type="hidden" name="action" value="reopen_review">
                                    <input type="hidden" name="nps_park_code" value="<?= moderation_e($row['park']) ?>">
                                    <input type="hidden" name="nps_record_id" value="<?= moderation_e($row['nps_id']) ?>">
                                    <button class="admin-button is-muted" type="submit">Reopen for review</button>
                                </form>
                                <?php endif; ?>
                            <?php endif; ?>
                            </details>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <?php if ($data['pages'] > 1): ?>
        <nav class="nps-catalog-pages" aria-label="Match review pages">
            <?php for ($p = 1; $p <= $data['pages']; $p++): ?>
                <a class="admin-button <?= $p === $data['page'] ? '' : 'is-secondary' ?>" href="<?= moderation_e($matchUrl(['page'=>$p])) ?>" <?= $p === $data['page'] ? 'aria-current="page"' : '' ?>><?= $p ?></a>
            <?php endfor; ?>
        </nav>
    <?php endif; ?>
</section>
<?php endif; ?>
</div>
<?php require __DIR__ . '/_footer.php'; ?>
