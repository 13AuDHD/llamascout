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

/**
 * Hold every new ID in a collision, rather than importing whichever ID came first.
 * Existing exact source IDs remain mapped to their current Site, including archived
 * Sites. Distinct loops cannot yet be proved from a canonical Site row; hold for review.
 * The raw RIDB mirror is not modified. No automatic merge or source reassignment.
 */
function llama_ridb_site_collision_review(array $incoming, array $existing): array
{
    $byLabel = [];
    $known = [];
    foreach ($existing as $row) {
        $id = 'site:' . (string)($row['source_external_id'] ?? '');
        if (($row['source_provider'] ?? '') === 'ridb' && $id !== 'site:') $known[$id] = true;
        foreach (['site_code', 'site_name'] as $field) {
            $label = llama_ridb_site_candidate_label($row[$field] ?? '');
            if ($label !== '') $byLabel['label:' . $label]['existing'] = true;
        }
    }

    $labels = [];
    $names = [];
    foreach ($incoming as $cacheKey => $row) {
        // Safe sync writes by mirror key; review exactly that same identity.
        $id = is_string($cacheKey) && str_starts_with($cacheKey, 'site:')
            ? trim(substr($cacheKey, 5))
            : trim(llama_ridb_site_identity_value($row, ['CampsiteID','campsiteID','campsite_id']));
        if ($id === '') continue;
        $key = 'site:' . $id;
        $name = llama_ridb_site_identity_value($row, ['CampsiteName','campsiteName']);
        $label = llama_ridb_site_candidate_label($name);
        $labels[$key][$label] = true;
        $names[$key] = $name;
        if ($label !== '') $byLabel['label:' . $label]['incoming'][$key] = true;
    }

    $review = [];
    foreach ($labels as $key => $candidates) {
        if (isset($known[$key])) continue;
        $reason = null;
        if (count($candidates) !== 1 || isset($candidates[''])) {
            $reason = 'Missing or inconsistent Site identifier';
        } else {
            $label = array_key_first($candidates);
            $group = $byLabel['label:' . $label];
            if (!empty($group['existing']) || count($group['incoming'] ?? []) > 1) {
                $reason = 'Repeated Site identifier; physical Site or loop needs review';
            }
        }
        if ($reason !== null) {
            $review[$key] = ['id'=>substr($key, 5), 'name'=>$names[$key], 'reason'=>$reason];
        }
    }
    ksort($review, SORT_STRING);
    return $review;
}

function llama_ridb_site_existing_rows(PDO $db, int $placeId): array
{
    $stmt = $db->prepare('SELECT id, site_code, site_name, source_provider, source_external_id
        FROM place_campsites WHERE place_id = ?');
    $stmt->execute([$placeId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
