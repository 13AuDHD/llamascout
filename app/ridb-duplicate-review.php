<?php
declare(strict_types=1);

require_once __DIR__ . '/ridb-import.php';
require_once __DIR__ . '/ridb-catalog.php';

/** Candidate signals only: never establish identity or write to either database. */
function llama_ridb_duplicate_normalize(mixed $text): string
{
    $text = html_entity_decode(strip_tags((string)$text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(preg_replace('/[^\p{L}\p{N}]+/u',' ',mb_strtolower($text,'UTF-8')) ?? '');
}

function llama_ridb_duplicate_name(mixed $name): string
{
    // State suffixes and other qualifiers are deliberately retained.
    return llama_ridb_duplicate_normalize($name);
}

function llama_ridb_duplicate_token(string $name): ?string
{
    $generic = ['camp','camping','campground','campgrounds','site','sites','area','recreation',
        'park','rv','the','and','of','at','group','day','use','facility','national','forest'];
    $tokens = array_filter(explode(' ',llama_ridb_duplicate_name($name)),
        static fn(string $token): bool => mb_strlen($token) >= 3 && !in_array($token,$generic,true));
    usort($tokens,static fn(string $a,string $b): int => mb_strlen($b) <=> mb_strlen($a));
    return $tokens[0] ?? null;
}

function llama_ridb_duplicate_distance(array $a,array $b): ?float
{
    [$lat1,$lng1] = llama_ridb_import_coordinate_pair($a['latitude'] ?? null,$a['longitude'] ?? null);
    [$lat2,$lng2] = llama_ridb_import_coordinate_pair($b['latitude'] ?? null,$b['longitude'] ?? null);
    if ($lat1 === null || $lat2 === null) return null;
    $x = sin(deg2rad($lat2-$lat1)/2)**2
        + cos(deg2rad($lat1))*cos(deg2rad($lat2))*sin(deg2rad($lng2-$lng1)/2)**2;
    return 6371.0088 * 2 * asin(sqrt(max(0,min(1,$x))));
}

function llama_ridb_duplicate_compare(array $a,array $b): array
{
    $signals = []; $conflicts = []; $score = 0;
    $an = llama_ridb_duplicate_name($a['facility_name'] ?? '');
    $bn = llama_ridb_duplicate_name($b['facility_name'] ?? '');
    $nameMatch = $an !== '' && $an === $bn && llama_ridb_duplicate_token($an) !== null;
    if ($nameMatch) { $signals[] = 'Same normalized facility name'; $score += 3; }
    $ad = llama_ridb_duplicate_normalize($a['description'] ?? '');
    $bd = llama_ridb_duplicate_normalize($b['description'] ?? '');
    $descriptionMatch = mb_strlen($ad) >= 100 && $ad === $bd;
    if ($descriptionMatch) { $signals[] = 'Matching substantial description excerpt'; $score += 4; }
    foreach (['state_code'=>'state','city'=>'city','parent_rec_area_id'=>'parent recreation area',
        'facility_type_description'=>'facility type'] as $key=>$label) {
        $av = llama_ridb_duplicate_normalize($a[$key] ?? '');
        $bv = llama_ridb_duplicate_normalize($b[$key] ?? '');
        if ($av === '' || $bv === '') continue;
        if ($av === $bv) {
            if ($key !== 'facility_type_description') { $signals[] = 'Same '.$label; $score += $key === 'parent_rec_area_id' ? 2 : 1; }
        } elseif ($key !== 'city') {
            $conflicts[] = 'Different '.$label;
        }
    }
    $distance = llama_ridb_duplicate_distance($a,$b);
    if ($distance !== null) {
        if ($distance <= 1) { $signals[] = 'Coordinates within 1 km'; $score += 3; }
        elseif ($distance > 5) $conflicts[] = 'Coordinates more than 5 km apart';
        else $signals[] = 'Coordinates within 5 km';
    }
    [$alat,$alng] = llama_ridb_import_coordinate_pair($a['latitude'] ?? null,$a['longitude'] ?? null);
    [$blat,$blng] = llama_ridb_import_coordinate_pair($b['latitude'] ?? null,$b['longitude'] ?? null);
    $ac = (int)($a['cached_campsite_count'] ?? 0);
    $bc = (int)($b['cached_campsite_count'] ?? 0);
    $complementary = ($alat !== null && $ac === 0 && $blat === null && $bc > 0)
        || ($blat !== null && $bc === 0 && $alat === null && $ac > 0);
    if ($complementary) $signals[] = 'Complementary cache coverage: coordinates versus Sites';
    // Complementary data by itself is not identity evidence.
    $candidate = $nameMatch || $descriptionMatch
        || ($distance !== null && $distance <= 1 && $score >= 5);
    $level = $conflicts ? 'conflict' : ($candidate && $score >= 6 ? 'strong' : 'weak');
    return ['candidate'=>$candidate,'level'=>$level,'score'=>$score,'signals'=>$signals,
        'conflicts'=>$conflicts,'distance_km'=>$distance,'complementary'=>$complementary];
}

function llama_ridb_duplicate_select(): string
{
    return 'SELECT f.ridb_facility_id, f.facility_name, f.facility_type_description,
        LEFT(f.description,16000) AS description, f.latitude, f.longitude,
        f.city, f.state_code, f.parent_rec_area_id, f.last_seen_at,
        (SELECT COUNT(*) FROM ridb_campsites c WHERE c.ridb_facility_id=f.ridb_facility_id) AS cached_campsite_count
        FROM ridb_facilities f';
}

function llama_ridb_duplicate_record(PDO $db,string $id): ?array
{
    $stmt = $db->prepare(llama_ridb_duplicate_select().' WHERE f.ridb_facility_id = ? LIMIT 1');
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

/** Bounded local search. Manual ID comparison can bypass the name prefilter. */
function llama_ridb_duplicate_review(PDO $ridbDb,PDO $mainDb,string $id,string $compareId = ''): array
{
    $anchor = llama_ridb_duplicate_record($ridbDb,$id);
    if ($anchor === null) throw new InvalidArgumentException('Facility is not in the local RIDB cache.');
    $rows = []; $truncated = false;
    $token = llama_ridb_duplicate_token((string)$anchor['facility_name']);
    $parent = trim((string)($anchor['parent_rec_area_id'] ?? ''));
    $conditions = []; $params = [$id];
    if ($token !== null) {
        // Token consists only of Unicode letters/numbers; no SQL LIKE wildcards.
        $conditions[] = 'LOWER(f.facility_name) LIKE ?'; $params[] = '%'.$token.'%';
    }
    if ($parent !== '' && $parent !== '0') {
        $conditions[] = 'f.parent_rec_area_id = ?'; $params[] = $parent;
    }
    if ($conditions) {
        $stmt = $ridbDb->prepare(llama_ridb_duplicate_select()
            .' WHERE f.ridb_facility_id <> ? AND ('.implode(' OR ',$conditions).')'
            .' ORDER BY CASE WHEN LOWER(TRIM(f.facility_name)) = LOWER(TRIM(?)) THEN 0 ELSE 1 END,
               f.ridb_facility_id LIMIT 201');
        $stmt->execute([...$params,(string)$anchor['facility_name']]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $truncated = count($rows) > 200;
        $rows = array_slice($rows,0,200);
    }
    $candidates = [];
    foreach ($rows as $row) {
        $assessment = llama_ridb_duplicate_compare($anchor,$row);
        if ($assessment['candidate']) $candidates[(string)$row['ridb_facility_id']] = $row + ['assessment'=>$assessment];
    }
    uasort($candidates,static function(array $a,array $b): int {
        $rank = ['strong'=>0,'weak'=>1,'conflict'=>2];
        return ($rank[$a['assessment']['level']] <=> $rank[$b['assessment']['level']])
            ?: ($b['assessment']['score'] <=> $a['assessment']['score'])
            ?: strcmp((string)$a['ridb_facility_id'],(string)$b['ridb_facility_id']);
    });
    $more = count($candidates) > 30;
    $candidates = array_slice($candidates,0,30,true);
    if ($compareId !== '' && $compareId !== $id) {
        $row = llama_ridb_duplicate_record($ridbDb,$compareId);
        if ($row === null) throw new InvalidArgumentException('Comparison facility is not in the local RIDB cache.');
        $candidates = [$compareId=>$row + ['assessment'=>llama_ridb_duplicate_compare($anchor,$row),'manual'=>true]] + $candidates;
    }
    $links = llama_ridb_catalog_imported_lookup($mainDb,[$id,...array_keys($candidates)]);
    $anchor['linked_place'] = $links[$id] ?? null;
    foreach ($candidates as $key=>&$row) $row['linked_place'] = $links[$key] ?? null;
    unset($row);
    return ['anchor'=>$anchor,'candidates'=>array_values($candidates),'truncated'=>$truncated || $more,
        'generic_name'=>$token === null,'examined'=>count($rows)];
}
