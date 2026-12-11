<?php
declare(strict_types=1);

/** Candidate labels are only collision signals, never proof of physical identity. */
function llama_ridb_site_candidate_label(mixed $value): string
{
    $text = html_entity_decode(strip_tags((string)$value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    $label = trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? '');
    $label = preg_replace('/^(?:campsite|site)\s+/u', '', $label) ?? $label;
    if (preg_match('/^\d+$/D', $label)) $label = ltrim($label, '0') ?: '0';
    return $label;
}

/** Match the importer's first-nonempty alias semantics. */
function llama_ridb_site_identity_value(array $row, array $keys): string
{
    foreach ($keys as $key) {
        if (isset($row[$key]) && $row[$key] !== '') return (string)$row[$key];
    }
    return '';
}

/** Only explicit lettered loop descriptions are aliases; arbitrary named
 * loops, group sites and other nonnumeric identifiers remain untouched. */
function llama_ridb_site_number_evidence(string $name, string $loop): ?array
{
    $raw = llama_ridb_site_candidate_label($name);
    $key = llama_ridb_site_loop_key($loop);
    if (!preg_match('/^([a-z])?\s*([0-9]+)(?:\s+electric)?$/D', $raw, $m)) return null;
    $prefix = $m[1] ?? '';
    $number = ltrim($m[2], '0') ?: '0';
    // A prefix alone does not establish a loop. Without an explicit lettered
    // loop, keep the complete identifier (A24 and B24 are distinct labels).
    // Never strip a prefix or assign a guessed loop to such a record.
    if (!preg_match('/^[a-z]$/D', $key)) {
        if ($prefix === '' && str_ends_with($raw,' electric')) return ['label'=>$number,'loop_key'=>'','ambiguous'=>true];
        return null;
    }
    if ($prefix !== '' && $prefix !== $key) return ['label'=>$number,'loop_key'=>'','ambiguous'=>true];
    return ['label'=>$number,'loop_key'=>$key,'ambiguous'=>false];
}

/** Compare real WGS84 coordinates, never estimate missing points. */
function llama_ridb_site_point_distance(array $a, array $b): ?float
{
    foreach ([$a,$b] as $p) {
        if (count($p)!==2 || !is_numeric($p[0]) || !is_numeric($p[1])
            || abs((float)$p[0])>90 || abs((float)$p[1])>180
            || ((float)$p[0]===0.0 && (float)$p[1]===0.0)) return null;
    }
    $lat1=deg2rad((float)$a[0]); $lat2=deg2rad((float)$b[0]);
    $dlat=$lat2-$lat1; $dlon=deg2rad((float)$b[1]-(float)$a[1]);
    $h=sin($dlat/2)**2+cos($lat1)*cos($lat2)*sin($dlon/2)**2;
    return 6371008.8*2*asin(sqrt(max(0.0,min(1.0,$h))));
}

/** A source loop is evidence only when its name is meaningful. */
function llama_ridb_site_loop_key(mixed $value): string
{
    $key = llama_ridb_site_candidate_label($value);
    $key = preg_replace('/^loop\s+|\s+loop$/u', '', $key) ?? $key;
    if (preg_match('/^([a-z]) (?:tent only|rv or tent|rv only|tent or rv)$/D', $key, $m)) $key = $m[1];
    if (preg_match('/^\d+$/D', $key)) $key = ltrim($key, '0') ?: '0';
    return in_array($key, ['', 'loop', 'n a', 'na', 'none', 'unknown', 'not applicable', 'unspecified', 'null'], true)
        ? '' : $key;
}

function llama_ridb_site_source_loop(array $row): string
{
    $loop = trim(html_entity_decode(strip_tags(llama_ridb_site_identity_value($row,
        ['Loop','loop','CampsiteLoop','campsiteLoop'])), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    return llama_ridb_site_loop_key($loop) !== '' && strlen($loop) <= 255 ? $loop : '';
}

/** Classify explicit provider evidence, not physical identity or reservation policy. */
function llama_ridb_site_record_kind(array $row): string
{
    $type = llama_ridb_site_candidate_label(llama_ridb_site_identity_value($row,
        ['CampsiteType','CampsiteTypeDescription','campsiteType']));
    $loop = llama_ridb_site_loop_key(llama_ridb_site_source_loop($row));
    $name = llama_ridb_site_candidate_label(llama_ridb_site_identity_value($row,
        ['CampsiteName','campsiteName']));
    foreach ([$name, $loop] as $label) {
        if (preg_match('/^scan ?(?:and )?pay(?: \d+)?$/D', $label) === 1) return 'payment';
    }
    foreach ([$name, $type] as $label) {
        if (preg_match('/^(?:(?:camp(?:ground)? )?host(?: site)?|site host)(?: [a-z]?[0-9]+)?$/D', $label) === 1)
            return 'camp_host';
    }
    if ($type === 'management' || preg_match('/^management sites?(?: \d+)?$/D', $loop) === 1) return 'management';
    if (preg_match('/\bpicnic\b/', $type) === 1) return 'picnic';
    return 'site';
}

/** Legacy exclusion guard: payment evidence is not an ordinary Site candidate either.
 * It requires reconciliation to a physical Site, payment Resource or facility fact.
 */
function llama_ridb_site_management_record(array $row): bool
{
    return in_array(llama_ridb_site_record_kind($row), ['management','payment','camp_host'], true);
}

function llama_ridb_site_source_evidence(array $row, ?string $facilityId): array
{
    $name = trim(llama_ridb_site_identity_value($row, ['CampsiteName','campsiteName']));
    $loop = llama_ridb_site_source_loop($row);
    $scope = trim((string)$facilityId);
    $rawScope = trim(llama_ridb_site_identity_value($row, ['FacilityID','ParentFacilityID','facilityID','parentFacilityID']));
    if ($scope === '' || strlen($scope) > 64 || ($rawScope !== '' && $rawScope !== $scope)) $scope = '';
    $kind = llama_ridb_site_record_kind($row);
    $number = $kind === 'site' ? llama_ridb_site_number_evidence($name,$loop) : null;
    return ['name'=>$name, 'label'=>$number['label'] ?? llama_ridb_site_candidate_label($name), 'loop'=>$loop,
        'loop_key'=>$number['loop_key'] ?? llama_ridb_site_loop_key($loop), 'scope'=>$scope,
        'number_ambiguous'=>$number['ambiguous'] ?? false,
        'management'=>in_array($kind,['management','payment','camp_host'],true), 'kind'=>$kind];
}

/** Only a verified, truly unnamed picnic record may use the explicit single-source review. */
function llama_ridb_site_unnamed_picnic(array $raw, string $facilityId, string $sourceId): bool
{
    $e = llama_ridb_site_source_evidence($raw,$facilityId);
    return preg_match('/^[0-9]{1,20}$/D',$sourceId) === 1
        && trim(llama_ridb_site_identity_value($raw,['CampsiteID','campsiteID','campsite_id'])) === $sourceId
        && $e['kind'] === 'picnic' && $e['name'] === '' && $e['scope'] !== '';
}

function llama_ridb_site_distinct_loops(array $a, array $b): bool
{
    return ($a['scope'] ?? '') !== '' && $a['scope'] === ($b['scope'] ?? '')
        && ($a['loop_key'] ?? '') !== '' && ($b['loop_key'] ?? '') !== ''
        && $a['loop_key'] !== $b['loop_key'];
}

/**
 * Source IDs remain exact. Same-number records are separate only when a
 * meaningful loop differs inside the same source facility. Missing scope,
 * loop, conflicting data, or a manual Site is never proof of distinct identity.
 * No automatic merges, deactivation or source reassignment.
 */
function llama_ridb_site_collision_review(array $incoming, array $existing, ?string $facilityId = null): array
{
    $records = [];
    $byLabel = [];
    $known = [];
    foreach ($incoming as $cacheKey => $row) {
        $id = is_string($cacheKey) && str_starts_with($cacheKey, 'site:')
            ? trim(substr($cacheKey, 5))
            : trim(llama_ridb_site_identity_value($row, ['CampsiteID','campsiteID','campsite_id']));
        if ($id === '') continue;
        $key = 'site:' . $id;
        $evidence = llama_ridb_site_source_evidence($row, $facilityId);
        $signature = json_encode([$evidence['label'], $evidence['loop_key'], $evidence['scope'], $evidence['kind']]);
        $records[$key][$signature] = $evidence;
    }

    foreach ($records as $key => $variants) {
        $single = count($variants) === 1;
        foreach ($variants as $evidence) {
            if ($single && $evidence['management']) continue;
            if ($evidence['label'] === '') continue;
            $byLabel['label:' . $evidence['label']]['incoming'][$key] = $single
                ? $evidence : ['scope'=>'','loop_key'=>''];
        }
    }

    foreach ($existing as $index => $row) {
        $key = 'site:' . (string)($row['source_external_id'] ?? '');
        $isRidb = ($row['source_provider'] ?? '') === 'ridb' && $key !== 'site:';
        if ($isRidb) $known[$key] = true;
        $raw = $isRidb && count($records[$key] ?? []) === 1 ? reset($records[$key]) : null;
        if ($raw !== null && $raw['management']) continue; // preserve existing row, do not import/update it
        $storedScope = $isRidb ? trim((string)($row['ridb_source_facility_id'] ?? '')) : '';
        $storedLoop = $isRidb ? llama_ridb_site_loop_key($row['ridb_source_loop'] ?? '') : '';
        $storedName = $isRidb ? (string)($row['ridb_source_site_label'] ?? '') : '';
        $storedNumber = llama_ridb_site_number_evidence($storedName,(string)($row['ridb_source_loop'] ?? ''));
        $storedLabel = $storedNumber['label'] ?? llama_ridb_site_candidate_label($storedName);
        if (!empty($storedNumber['ambiguous'])) $storedLoop = '';
        $evidence = ['scope'=>'','loop_key'=>''];
        // Only a current exact source record corroborates a distinct loop. An old
        // record absent from this batch might be a renamed/replaced reservation.
        if ($raw !== null && $raw['scope'] !== '' && $raw['loop_key'] !== ''
            && ($storedScope === '' || $storedScope === $raw['scope'])
            && ($storedLoop === '' || $storedLoop === $raw['loop_key'])
            && ($storedLabel === '' || $storedLabel === $raw['label'])) {
            $evidence = $raw;
        }
        $labels = [$storedLabel];
        foreach (['site_code','site_name'] as $field) {
            $labels[] = llama_ridb_site_candidate_label($row[$field] ?? '');
        }
        if ($raw !== null) $labels[] = $raw['label'];
        foreach (array_unique($labels) as $label) {
            if ($label !== '') $byLabel['label:' . $label]['existing'][$index] = $evidence;
        }
    }

    $review = [];
    foreach ($records as $key => $variants) {
        $evidence = reset($variants);
        $reason = null;
        if (count($variants) === 1 && $evidence['management']) {
            $reason = $evidence['kind'] === 'payment'
                ? 'Scan & Pay evidence; physical Site or payment location not established'
                : ($evidence['kind'] === 'camp_host' ? 'Camp Host record; Resource rather than guest Site' : 'Management record; not imported as a public Site');
        } elseif (isset($known[$key])) {
            continue;
        } elseif (count($variants) !== 1 || $evidence['label'] === '' || !empty($evidence['number_ambiguous'])) {
            $reason = count($variants) === 1 && $evidence['kind'] === 'picnic'
                ? 'Unnamed picnic Site; distinct physical identity requires corroboration'
                : 'Missing or inconsistent Site identifier or loop';
        } else {
            $group = $byLabel['label:' . $evidence['label']] ?? [];
            foreach ($group['incoming'] ?? [] as $otherKey => $other) {
                if ($otherKey !== $key && !llama_ridb_site_distinct_loops($evidence, $other)) {
                    $reason = 'Repeated Site identifier in the same or unresolved loop; review required';
                    break;
                }
            }
            if ($reason === null) {
                foreach ($group['existing'] ?? [] as $other) {
                    if (!llama_ridb_site_distinct_loops($evidence, $other)) {
                        $reason = 'Repeated Site identifier matches an existing or unresolved Site; review required';
                        break;
                    }
                }
            }
        }
        if ($reason !== null) {
            $review[$key] = ['id'=>substr($key, 5), 'name'=>$evidence['name'],
                'loop'=>$evidence['loop'], 'reason'=>$reason];
        }
    }
    ksort($review, SORT_STRING);
    return $review;
}

/** Keep pre-migration imports conservative instead of breaking the importer. */
function llama_ridb_site_loop_storage_ready(PDO $db): bool
{
    static $ready = null;
    $ready ??= new WeakMap();
    if (isset($ready[$db])) return $ready[$db];
    $stmt = $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'place_campsites'
        AND COLUMN_NAME IN ('ridb_source_facility_id','ridb_source_loop','ridb_source_site_label')");
    return $ready[$db] = (int)$stmt->fetchColumn() === 3;
}

function llama_ridb_site_existing_rows(PDO $db, int $placeId, bool $lock = false): array
{
    $metadata = llama_ridb_site_loop_storage_ready($db)
        ? ', ridb_source_facility_id, ridb_source_loop, ridb_source_site_label' : '';
    $stmt = $db->prepare('SELECT id, site_code, site_name, source_provider, source_external_id'
        . $metadata . ' FROM place_campsites WHERE place_id = ?' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute([$placeId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function llama_ridb_site_qualified_name(array $evidence): ?string
{
    if ($evidence['name'] === '' || $evidence['scope'] === '' || $evidence['loop_key'] === '') return null;
    $name = $evidence['name'] . ' (' . $evidence['loop'] . ')';
    return strlen($name) <= 160 ? $name : null;
}

/** Preserve first source evidence. Never change a curated name, Site ID or loop on refresh. */
function llama_ridb_site_remember_loop(PDO $db, int $placeId, int $siteId, string $externalId, array $evidence): void
{
    if ($evidence['scope'] === '' || $evidence['loop_key'] === '' || $evidence['label'] === ''
        || strlen($evidence['name']) > 160 || !llama_ridb_site_loop_storage_ready($db)) return;
    $stmt = $db->prepare("UPDATE place_campsites
        SET ridb_source_facility_id = ?, ridb_source_loop = ?, ridb_source_site_label = ?
        WHERE id = ? AND place_id = ? AND source_provider = 'ridb' AND source_external_id = ?
        AND ridb_source_facility_id IS NULL AND ridb_source_loop IS NULL AND ridb_source_site_label IS NULL");
    $stmt->execute([$evidence['scope'],$evidence['loop'],$evidence['name'],$siteId,$placeId,$externalId]);
}


/** Optional migration: pre-migration installs retain the old collision guard. */
function llama_ridb_site_links_ready(PDO $db): bool
{
    static $cache = null;
    $cache ??= new WeakMap();
    if (isset($cache[$db])) return $cache[$db];
    return $cache[$db] = (bool)$db->query("SELECT COUNT(*) FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'place_campsite_ridb_sources'")->fetchColumn();
}

/** All explicitly confirmed source IDs, including the representative source. */
function llama_ridb_site_links(PDO $db, int $placeId): array
{
    if (!llama_ridb_site_links_ready($db)) return [];
    $stmt = $db->prepare("SELECT s.*, c.is_active, c.source_external_id AS primary_id,
        c.id AS verified_site_id FROM place_campsite_ridb_sources s
        LEFT JOIN place_campsites c ON c.id=s.campsite_id AND c.place_id=s.place_id
        WHERE s.place_id=?");
    $stmt->execute([$placeId]);
    $links = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $links['site:' . $row['source_external_id']] = $row;
    return $links;
}

function llama_ridb_site_link_owner(PDO $db, string $externalId): ?array
{
    if (!llama_ridb_site_links_ready($db)) return null;
    $stmt = $db->prepare('SELECT place_id,campsite_id FROM place_campsite_ridb_sources WHERE source_external_id=?');
    $stmt->execute([$externalId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** The reviewed snapshot is immutable. Changed identity stays held, not reassigned. */
function llama_ridb_site_link_matches(array $link, array $raw, string $facilityId): bool
{
    if (empty($link['verified_site_id']) || $link['facility_id'] !== $facilityId) return false;
    $snapshot = json_decode($link['source_snapshot'], true);
    if (!is_array($snapshot) || !is_array($snapshot['raw'] ?? null)) return false;
    $a = llama_ridb_site_source_evidence($snapshot['raw'], $facilityId);
    $b = llama_ridb_site_source_evidence($raw, $facilityId);
    if (($snapshot['review_kind'] ?? '') === 'distinct_unnamed_picnic') {
        $id = (string)$link['source_external_id'];
        if ($id !== (string)$link['primary_id']
            || !llama_ridb_site_unnamed_picnic($snapshot['raw'],$facilityId,$id)
            || !llama_ridb_site_unnamed_picnic($raw,$facilityId,$id)
            || $a['loop_key'] !== $b['loop_key']
            || trim((string)($snapshot['corroboration'] ?? '')) === '') return false;
        // Do not silently follow a renamed, retyped or relocated unnamed unit.
        foreach ([['CampsiteType','CampsiteTypeDescription','campsiteType'],
            ['CampsiteLatitude','Latitude','latitude'],['CampsiteLongitude','Longitude','longitude']] as $keys) {
            if (trim(llama_ridb_site_identity_value($snapshot['raw'],$keys))
                !== trim(llama_ridb_site_identity_value($raw,$keys))) return false;
        }
        return true;
    }
    if (($snapshot['review_kind'] ?? '') === 'current_inventory_authority') {
        // Retired aliases are historical, not current research facts. Hold a
        // changed source identity instead of creating a new Site on refresh.
        foreach ([['CampsiteName','campsiteName'],['Loop','loop','CampsiteLoop','campsiteLoop']] as $keys) {
            if (llama_ridb_site_candidate_label(llama_ridb_site_identity_value($snapshot['raw'],$keys))
                !== llama_ridb_site_candidate_label(llama_ridb_site_identity_value($raw,$keys))) return false;
        }
    }
    if (($snapshot['review_kind'] ?? '') === 'numbered_site_alias') {
        $point=static fn(array $r):array=>[
            llama_ridb_site_identity_value($r,['CampsiteLatitude','Latitude','latitude','campsiteLatitude']),
            llama_ridb_site_identity_value($r,['CampsiteLongitude','Longitude','longitude','campsiteLongitude'])
        ];
        $distance=llama_ridb_site_point_distance($point($snapshot['raw']),$point($raw));
        if ($distance===null || $distance>3.0) return false;
    }
    return !$b['management'] && $a['kind']===$b['kind'] && $a['scope'] !== '' && $a['scope'] === $b['scope']
        && $a['label'] !== '' && $a['label'] === $b['label']
        && $a['loop_key'] !== '' && $a['loop_key'] === $b['loop_key'];
}

/** Add alias rows to screening only, not to any canonical Site inventory. */
function llama_ridb_site_review_rows(array $existing, array $links): array
{
    foreach ($links as $link) {
        if (empty($link['verified_site_id']) || $link['source_external_id'] === $link['primary_id']) continue;
        $snapshot = json_decode($link['source_snapshot'], true);
        $raw = is_array($snapshot) ? ($snapshot['raw'] ?? []) : [];
        $e = llama_ridb_site_source_evidence($raw, $link['facility_id']);
        $existing[] = ['id'=>$link['campsite_id'], 'source_provider'=>'ridb',
            'source_external_id'=>$link['source_external_id'], 'site_code'=>$e['name'],
            'ridb_source_facility_id'=>$link['facility_id'], 'ridb_source_loop'=>$e['loop'],
            'ridb_source_site_label'=>$e['name']];
    }
    return $existing;
}

/** Shared import preflight: recognized links are never passed to ordinary Site writers. */
function llama_ridb_site_import_screen(PDO $db, int $placeId, array $incoming, string $facilityId): array
{
    $links = llama_ridb_site_links($db, $placeId);
    $existing = llama_ridb_site_review_rows(llama_ridb_site_existing_rows($db,$placeId), $links);
    $review = llama_ridb_site_collision_review($incoming, $existing,
        llama_ridb_site_loop_storage_ready($db) ? $facilityId : null);
    $retained = [];
    $changed = [];
    foreach ($incoming as $key=>$raw) {
        $external = is_string($key) && str_starts_with($key,'site:') ? substr($key,5)
            : trim(llama_ridb_site_identity_value($raw,['CampsiteID','campsiteID','campsite_id']));
        $key = 'site:' . $external;
        if (!isset($links[$key])) continue;
        if (!isset($changed[$key]) && llama_ridb_site_link_matches($links[$key],$raw,$facilityId)) {
            $retained[$key] = (int)$links[$key]['campsite_id'];
            unset($review[$key]);
        } else {
            $changed[$key] = true;
            unset($retained[$key]);
            $review[$key] = ['id'=>$external,'name'=>llama_ridb_site_identity_value($raw,['CampsiteName','campsiteName']),
                'loop'=>llama_ridb_site_source_loop($raw),'reason'=>'Confirmed source identity changed or target unavailable; review required'];
        }
    }
    return ['review'=>$review,'retained'=>$retained];
}

function llama_ridb_site_lock_place(PDO $db, int $placeId): void
{
    if (!$db->inTransaction()) throw new LogicException('Site source changes require a transaction.');
    $stmt = $db->prepare('SELECT id FROM places WHERE id=? FOR UPDATE');
    $stmt->execute([$placeId]);
    if ((int)$stmt->fetchColumn() !== $placeId) throw new RuntimeException('Place no longer exists.');
}
