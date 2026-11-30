<?php

declare(strict_types=1);
require_once __DIR__ . '/place-pricing.php';

/**
 * Read-only, evidence-backed camping fee statuses for public map output.
 *
 * A saved rate card describes the overnight options at a Place. Without one,
 * use campground-wide evidence and never extrapolate from Site evidence.
 *
 * If the fee evidence migration has not run, the map remains available and
 * returns unknown for every Place rather than implying that they are free.
 */

/**
 * Conservative source-text classifier for overnight camping charges.
 * It intentionally ignores entrance, parking, reservation, and amenity fees
 * unless the same text explicitly ties a positive amount to camping/site use.
 */
function llama_camping_fee_source_text_status(string $description): string
{
    $text = html_entity_decode(strip_tags($description), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/\s+/', ' ', trim($text)) ?? trim($text);

    if ($text === '') {
        return 'unknown';
    }

    $hasPositiveAmount = preg_match(
        '/(?:\$\s*[1-9]\d{0,3}(?:\.\d{1,2})?|\b[1-9]\d{0,3}(?:\.\d{1,2})?\s*(?:USD|dollars?)\b)/i',
        $text
    ) === 1;

    $hasCampingContext = preg_match(
        '/\b(?:camp(?:ing|ground)?|campsites?|sites?|overnight|per\s+night|nightly)\b/i',
        $text
    ) === 1;

    $hasFeeContext = preg_match(
        '/\b(?:fee|rate|cost|charge|price|per\s+night|nightly)\b|\$/i',
        $text
    ) === 1;

    if (!$hasPositiveAmount || !$hasCampingContext || !$hasFeeContext) {
        return 'unknown';
    }

    $mentionsFreeCamping = preg_match(
        '/\b(?:free\s+(?:camping|campsites?|sites?)|(?:camping|campsites?|sites?)\s+(?:(?:is|are)\s+)?free|some\s+(?:camping|campsites?|sites?)\s+(?:(?:is|are)\s+)?free)\b/i',
        $text
    ) === 1;

    if ($mentionsFreeCamping) {
        return 'mixed';
    }

    return 'paid';
}

function llama_camping_fee_map_statuses(PDO $db, array $placeIds): array
{
    $placeIds = array_values(array_unique(array_filter(
        array_map('intval', $placeIds),
        static fn (int $id): bool => $id > 0
    )));

    $result = array_fill_keys($placeIds, 'unknown');
    $profileOverrides = [];

    if ($placeIds === []) {
        return $result;
    }

    /*
     * The Scout Report's Camping fee is the canonical manual answer.
     * A positive saved camping fee must immediately classify the Place as
     * paid on the public map. This was previously omitted entirely, which
     * meant an Admin could save a real nightly price and still get no $
     * marker unless a separate fee-evidence/USFS/RIDB source happened to
     * classify the Place too.
     *
     * Only the camping fee column is considered here. Entrance/day-use,
     * parking, reservation, membership and other charges do not establish
     * paid camping. A stored zero is treated as free; NULL remains unknown.
     */
    foreach (array_chunk($placeIds, 400) as $chunk) {
        $placeholders = implode(', ', array_fill(0, count($chunk), '?'));

        try {
            $stmt = $db->prepare(
                "SELECT place_id, fee
                 FROM place_rules
                 WHERE place_id IN ($placeholders)
                   AND fee IS NOT NULL"
            );
            $stmt->execute($chunk);

            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $id = (int) ($row['place_id'] ?? 0);

                if ($id < 1) {
                    continue;
                }

                $fee = $row['fee'] ?? null;

                if ($fee === null || $fee === '' || !is_numeric($fee)) {
                    continue;
                }

                $result[$id] = (float) $fee > 0.0
                    ? 'paid'
                    : 'free';
            }
        } catch (PDOException $exception) {
            $code = (string) ($exception->errorInfo[1] ?? '');

            if ($code !== '1146' && $code !== '42S02' && $code !== '1054' && $code !== '42S22') {
                throw $exception;
            }
        }
    }

    /*
     * Detailed Rate Cards are also manual camping-fee evidence when the
     * simple campground-wide Camping fee is blank. Multiple positive and
     * zero-dollar cards make the Place mixed; a positive card makes it paid.
     * Keep this separate from the legacy fee query so older deployments keep
     * working safely until the rate_cards_json migration has been installed.
     */
    foreach (array_chunk($placeIds, 400) as $chunk) {
        // Explicit pricing profiles take precedence even over a legacy scalar fee.
        $placeholders = implode(', ', array_fill(0, count($chunk), '?'));

        try {
            $stmt = $db->prepare(
                "SELECT place_id, rate_cards_json
                 FROM place_rules
                 WHERE place_id IN ($placeholders)
                   AND rate_cards_json IS NOT NULL
                   AND rate_cards_json <> ''"
            );
            $stmt->execute($chunk);

            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $id = (int) ($row['place_id'] ?? 0);
                if ($id < 1) {
                    continue;
                }

                $rateCards = json_decode(
                    (string) ($row['rate_cards_json'] ?? ''),
                    true
                );

                if (!is_array($rateCards)) {
                    continue;
                }
                if (($rateCards['version'] ?? null) === 2) {
                    $doc = llama_pricing_decode($rateCards);
                    if (!empty($doc['invalid'])) continue;
                    $explicit = llama_pricing_profile_status($doc);
                    if ($explicit !== null) $profileOverrides[$id] = $explicit;
                    elseif (($doc['profile']['mode'] ?? 'detailed') === 'estimated') {
                        $inferred = llama_pricing_estimated_overview($doc)['status'];
                        if ($inferred !== 'unknown') $profileOverrides[$id] = $inferred;
                    }
                    // Detailed Site-targeted prices require the authorized public
                    // Site resolver in llama_camping_fee_enrich_map_places().
                    continue;
                }

                if (($result[$id] ?? 'unknown') !== 'unknown') continue;
                $hasPaidRate = false;
                $hasFreeRate = false;

                foreach ($rateCards as $rateCard) {
                    if (!is_array($rateCard)) {
                        continue;
                    }

                    if (!in_array($rateCard['unit'] ?? 'night', ['night', 'week', 'month', 'stay', 'season', 'person_night'], true)
                        || !empty($rateCard['needs_review']) || llama_pricing_row_targets_sites($rateCard)) continue;
                    $price = $rateCard['price'] ?? null;
                    if ($price === null || $price === '' || !is_numeric($price) || !is_finite((float) $price) || (float) $price < 0) {
                        continue;
                    }

                    if ((float) $price > 0.0) {
                        $hasPaidRate = true;
                    } else {
                        $hasFreeRate = true;
                    }
                }

                if ($hasPaidRate && $hasFreeRate) {
                    $result[$id] = 'mixed';
                } elseif ($hasPaidRate) {
                    $result[$id] = 'paid';
                } elseif ($hasFreeRate) {
                    $result[$id] = 'free';
                }
            }
        } catch (PDOException $exception) {
            $code = (string) ($exception->errorInfo[1] ?? '');
            if ($code !== '1054' && $code !== '42S22' && $code !== '1146' && $code !== '42S02') {
                throw $exception;
            }
        }
    }

    // Chunk requests to avoid giant IN clauses on large map inventories.
    foreach (array_chunk($placeIds, 400) as $chunk) {
        $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
        $sql = <<<SQL
SELECT e.place_id, e.status
FROM place_camping_fee_evidence AS e
WHERE e.place_id IN ($placeholders)
  AND e.place_campsite_id IS NULL
  AND e.id = (
      SELECT newest.id
      FROM place_camping_fee_evidence AS newest
      WHERE newest.place_id = e.place_id
        AND newest.place_campsite_id IS NULL
      ORDER BY newest.verified_on DESC, newest.id DESC
      LIMIT 1
  )
SQL;

        try {
            $stmt = $db->prepare($sql);
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $id = (int) ($row['place_id'] ?? 0);

                if ($id < 1 || ($result[$id] ?? 'unknown') !== 'unknown') {
                    continue;
                }

                $status = strtolower((string) ($row['status'] ?? ''));
                if (in_array($status, ['paid', 'free', 'mixed'], true)) {
                    $result[$id] = $status;
                }
            }
        } catch (PDOException $exception) {
            // No fee-evidence table yet: retain unknown classifications.
            // Other database errors should surface rather than hide an outage.
            $code = (string) ($exception->errorInfo[1] ?? '');
            if ($code !== '1146' && $code !== '42S02') {
                throw $exception;
            }
            return array_replace($result, $profileOverrides);
        }
    }

    /*
     * A human-reviewed USFS link is usable evidence for an explicitly
     * priced overnight campground. Do not override a verified manual
     * decision. Missing fee description or a generic fee flag is unknown.
     */
    foreach (array_chunk($placeIds, 400) as $chunk) {
        $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
        try {
            $stmt = $db->prepare(
                "SELECT place_id, fee_charged, fee_description,
                        camping_fee_candidate, camping_rate_candidate
                 FROM place_usfs_enrichment
                 WHERE place_id IN ($placeholders)"
            );
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $id = (int) $row['place_id'];
                if (($result[$id] ?? 'unknown') !== 'unknown') {
                    continue;
                }
                $description = (string) ($row['fee_description'] ?? '');
                $amount = (float) ($row['camping_rate_candidate'] ?? 0);
                if (
                    strtoupper(trim((string) ($row['fee_charged'] ?? ''))) !== 'Y'
                    || (string) ($row['camping_fee_candidate'] ?? '') !== 'paid_candidate'
                    || $amount <= 0
                ) {
                    continue;
                }

                $status = llama_camping_fee_source_text_status($description);

                /*
                 * The USFS enrichment parser has already identified this as
                 * a positive camping-rate candidate. Preserve that signal even
                 * when the source prose is terse, such as "$22/night".
                 */
                $result[$id] = $status === 'mixed' ? 'mixed' : 'paid';
            }
        } catch (PDOException $exception) {
            $code = (string) ($exception->errorInfo[1] ?? '');
            if ($code !== '1146' && $code !== '42S02') {
                throw $exception;
            }
        }
    }

    /*
     * Recreation.gov / RIDB exposes FacilityUseFeeDescription separately
     * from reservation and entrance fields. Use it only when the text itself
     * clearly identifies a positive overnight camping/site charge.
     */
    foreach (array_chunk($placeIds, 400) as $chunk) {
        $placeholders = implode(', ', array_fill(0, count($chunk), '?'));

        try {
            $stmt = $db->prepare(
                "SELECT place_id, fee_description, source_provider
                 FROM place_facility_facts
                 WHERE place_id IN ($placeholders)"
            );
            $stmt->execute($chunk);

            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $id = (int) ($row['place_id'] ?? 0);

                if ($id < 1 || ($result[$id] ?? 'unknown') !== 'unknown') {
                    continue;
                }

                $provider = strtolower(trim((string) ($row['source_provider'] ?? '')));

                if (
                    $provider !== ''
                    && !str_contains($provider, 'recreation.gov')
                    && !str_contains($provider, 'ridb')
                ) {
                    continue;
                }

                $status = llama_camping_fee_source_text_status(
                    (string) ($row['fee_description'] ?? '')
                );

                if ($status !== 'unknown') {
                    $result[$id] = $status;
                }
            }
        } catch (PDOException $exception) {
            $code = (string) ($exception->errorInfo[1] ?? '');
            if ($code !== '1146' && $code !== '42S02') {
                throw $exception;
            }
        }
    }

    return array_replace($result, $profileOverrides);
}

/** Enrich existing map rows without exposing the underlying audit evidence. */
function llama_camping_fee_enrich_map_places(PDO $db, array $places): array
{
    $ids = array_map(
        static fn (array $place): int => (int) ($place['id'] ?? 0),
        $places
    );
    $statuses = llama_camping_fee_map_statuses($db, $ids);
    $placesById = array_column($places, null, 'id');

    $labels = [];
    foreach (array_chunk($ids, 400) as $batch) {
        if (!$batch) continue;
        $marks = implode(',', array_fill(0, count($batch), '?'));
        try {
            $q = $db->prepare('SELECT place_id, rate_cards_json, fee FROM place_rules WHERE place_id IN (' . $marks . ')');
            $q->execute($batch);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $doc = llama_pricing_decode($row['rate_cards_json']);
                if (empty($row['rate_cards_json']) && $row['fee'] !== null) $doc['rows'][] = ['unit' => 'night', 'match' => [], 'price' => (float) $row['fee']];
                $id = (int) $row['place_id'];
                $overview = llama_pricing_public_place_overview($db, $placesById[$id], $doc);
                $labels[$id] = $overview['label'];
                // Explicit Place-level classification is authoritative, including
                // an intentional Unknown. Otherwise use resolved public prices;
                // a blank schedule must not erase valid external fee evidence.
                $raw = json_decode((string) ($row['rate_cards_json'] ?? ''), true);
                if (is_array($raw) && ($raw['version'] ?? null) === 2 && empty($doc['invalid'])) {
                    $explicit = llama_pricing_profile_status($doc);
                    if ($explicit !== null) $statuses[$id] = $explicit;
                    elseif ($overview['status'] !== 'unknown') $statuses[$id] = $overview['status'];
                }
            }
        } catch (PDOException $e) {
            if (!in_array((string) ($e->errorInfo[1] ?? ''), ['1146','1054'], true)) throw $e;
        }
    }
    foreach ($places as &$place) {
        $id = (int) ($place['id'] ?? 0);
        $place['camping_fee_status'] = $statuses[$id] ?? 'unknown';
        $place['pricing_summary'] = $labels[$id] ?? '';
        if ($place['pricing_summary'] === '') {
            $place['pricing_summary'] = match ($place['camping_fee_status']) {
                'paid' => 'Paid camping · Rates not published',
                'mixed' => 'Free and paid camping options',
                'free' => 'Free camping',
                default => '',
            };
        }
    }
    unset($place);

    return $places;
}
