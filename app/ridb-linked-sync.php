<?php
declare(strict_types=1);

require_once __DIR__ . '/ridb-duplicate-review.php';
require_once __DIR__ . '/admin-users.php';

/** Only one already-linked active Place and one unlinked source are supported. */
function llama_ridb_link_plan(array $a,array $b): ?array
{
    $assessment = llama_ridb_duplicate_compare($a,$b);
    if (!$assessment['candidate'] || $assessment['conflicts']) return null;
    $ap = $a['linked_place'] ?? null;
    $bp = $b['linked_place'] ?? null;
    if ((bool)$ap === (bool)$bp) return null;
    $linked = $ap ? $a : $b;
    $incoming = $ap ? $b : $a;
    $target = $linked['linked_place'];
    if (($target['status'] ?? '') !== 'active' || (int)($target['place_id'] ?? 0) < 1) return null;
    $from = (string)$incoming['ridb_facility_id'];
    $to = (string)$linked['ridb_facility_id'];
    if ($from === $to || !preg_match('/^[0-9]{1,20}$/D',$from) || !preg_match('/^[0-9]{1,20}$/D',$to)) return null;
    // The review UI attaches assessment/manual keys; exclude those from
    // the fingerprint so a fresh database read produces the same snapshot.
    $snapshot = static function(array $row): array {
        unset($row['assessment'],$row['manual']);
        ksort($row);
        return $row;
    };
    return ['incoming_id'=>$from,'linked_id'=>$to,'place_id'=>(int)$target['place_id'],
        'place_name'=>(string)$target['name'],
        'fingerprint'=>hash('sha256',serialize([$snapshot($linked),$snapshot($incoming)]))];
}

/** Review two unimported facilities. Import the coordinate-bearing record first. */
function llama_ridb_pair_import_plan(array $a,array $b): ?array
{
    if (!empty($a['linked_place']) || !empty($b['linked_place'])) return null;
    $assessment = llama_ridb_duplicate_compare($a,$b);
    if (!$assessment['candidate'] || $assessment['conflicts']) return null;
    $idA = (string)($a['ridb_facility_id'] ?? '');
    $idB = (string)($b['ridb_facility_id'] ?? '');
    if ($idA === $idB || !preg_match('/^[0-9]{1,20}$/D',$idA)
        || !preg_match('/^[0-9]{1,20}$/D',$idB)) return null;
    $rank = static function(array $row): array {
        [$lat,$lng] = llama_ridb_import_coordinate_pair($row['latitude'] ?? null,$row['longitude'] ?? null);
        return [$lat !== null && $lng !== null ? 1 : 0, (int)($row['cached_campsite_count'] ?? 0)];
    };
    // Deterministic regardless of which record opened the comparison.
    $ar = $rank($a); $br = $rank($b);
    if ($br > $ar || ($br === $ar && strcmp($idB,$idA) < 0)) {
        [$a,$b] = [$b,$a]; [$idA,$idB] = [$idB,$idA];
    }
    $snapshot = static function(array $row): array {
        unset($row['assessment'],$row['manual']);
        ksort($row);
        return $row;
    };
    return ['primary_id'=>$idA,'secondary_id'=>$idB,
        'fingerprint'=>hash('sha256',serialize([$snapshot($a),$snapshot($b)]))];
}

/** Reload the exact pair and current associations before any production import. */
function llama_ridb_pair_import_confirm(PDO $db,PDO $ridbDb,string $aId,string $bId,string $fingerprint): array
{
    if (!preg_match('/^[0-9]{1,20}$/D',$aId) || !preg_match('/^[0-9]{1,20}$/D',$bId) || $aId === $bId) {
        throw new InvalidArgumentException('Choose two different RIDB facilities.');
    }
    $a = llama_ridb_duplicate_record($ridbDb,$aId);
    $b = llama_ridb_duplicate_record($ridbDb,$bId);
    if (!$a || !$b) throw new InvalidArgumentException('Both facility records must be cached.');
    $links = llama_ridb_catalog_imported_lookup($db,[$aId,$bId]);
    $a['linked_place'] = $links[$aId] ?? null;
    $b['linked_place'] = $links[$bId] ?? null;
    $plan = llama_ridb_pair_import_plan($a,$b);
    if (!$plan || !hash_equals($plan['fingerprint'],$fingerprint)) {
        throw new InvalidArgumentException('The reviewed pair changed. Return to duplicate review.');
    }
    return $plan;
}

/** After the regular primary import, link only to its verified Place.
 * The normal import commits independently. If this step fails, the primary
 * Place remains and the existing Link to existing Place action can resume.
 */
function llama_ridb_pair_finish_import(PDO $db,PDO $ridbDb,int $userId,array $pair,int $placeId): array
{
    $aId = $pair['primary_id']; $bId = $pair['secondary_id'];
    $a = llama_ridb_duplicate_record($ridbDb,$aId);
    $b = llama_ridb_duplicate_record($ridbDb,$bId);
    if (!$a || !$b) throw new RuntimeException('A source record is no longer cached.');
    $links = llama_ridb_catalog_imported_lookup($db,[$aId,$bId]);
    $a['linked_place'] = $links[$aId] ?? null;
    $b['linked_place'] = $links[$bId] ?? null;
    $plan = llama_ridb_link_plan($a,$b);
    if (!$plan || $plan['place_id'] !== $placeId || $plan['linked_id'] !== $aId
        || $plan['incoming_id'] !== $bId) {
        throw new RuntimeException('Source associations or matching evidence changed. Review the pair again.');
    }
    return llama_ridb_link_confirm($db,$ridbDb,$userId,$aId,$bId,$plan['fingerprint']);
}

/** Normalize Site labels only for conservative collision screening, not matching. */
function llama_ridb_link_site_label(mixed $value): string
{
    return llama_ridb_site_candidate_label($value);
}

function llama_ridb_link_site_decision(array $existing,string $id,array $identity): string
{
    $labels = [];
    foreach (['site_name','site_code'] as $key) {
        $label = llama_ridb_link_site_label($identity[$key] ?? '');
        if ($label !== '') $labels[$label] = true;
    }
    foreach ($existing as $site) {
        if (($site['source_provider'] ?? '') === 'ridb' && (string)($site['source_external_id'] ?? '') === $id) return 'existing';
    }
    if (!$labels) return 'review';
    foreach ($existing as $site) {
        foreach (['site_name','site_code'] as $key) {
            $label = llama_ridb_link_site_label($site[$key] ?? '');
            if ($label !== '' && isset($labels[$label])) return 'review';
        }
    }
    return 'new';
}

/** Reads the cached input before the production transaction; no network requests. */
function llama_ridb_link_cached_input(PDO $ridbDb,string $id,?PDO $main=null,int $place=0): array
{
    $facility = llama_ridb_safe_cached_facility($ridbDb,$id);
    if (!$facility || (string)llama_ridb_record_value($facility,['FacilityID','facilityID'],'') !== $id) {
        throw new RuntimeException('The cached facility is missing or its identity does not match.');
    }
    $camp=$main ? llama_ridb_import_camp_defaults($main,$place,$facility) : [];
    $sites = [];
    foreach (llama_ridb_safe_cached_campsites($ridbDb,$id) as $key=>$site) {
        $siteId = substr((string)$key,5);
        if (!preg_match('/^[0-9]{1,20}$/D',$siteId)
            || (string)llama_ridb_record_value($site,['CampsiteID','campsiteID'],'') !== $siteId) {
            throw new RuntimeException('A cached Site identity does not match. Refresh the RIDB record first.');
        }
        $attributes = llama_ridb_safe_cached_attributes($ridbDb,$siteId);
        $sites[] = ['id'=>$siteId,'raw'=>$site,'payload'=>llama_ridb_import_site_payload($site,$attributes,$camp),'attributes'=>count($attributes)];
    }
    return ['facility'=>$facility,'sites'=>$sites];
}

/** Called with the canonical Place row locked. No existing Site is rewritten. */
function llama_ridb_link_add_sites(PDO $db,int $placeId,int $userId,array $sites,?string $facilityId = null): array
{
    if (!$db->inTransaction()) throw new LogicException('Linked import requires a transaction.');
    $existing = llama_ridb_site_existing_rows($db, $placeId, true);
    $loopFacility = llama_ridb_site_loop_storage_ready($db) ? $facilityId : null;
    $screen = llama_ridb_site_import_screen($db,$placeId,array_column($sites,'raw'),(string)$facilityId);
    $review = $screen['review'];
    $retained = $screen['retained'];
    $counts = ['campsites'=>0,'attributes'=>0,'existing_sites'=>0,'review_sites'=>0,
        'sites_enriched'=>0,'site_metadata_imported'=>0,'site_media_imported'=>0];
    foreach ($sites as $site) {
        $id = $site['id']; $payload = $site['payload'];
        $owner = $db->prepare('SELECT place_id FROM place_campsites
            WHERE source_provider = ? AND source_external_id = ? AND place_id <> ? LIMIT 1 FOR UPDATE');
        $owner->execute(['ridb',$id,$placeId]);
        if ($owner->fetchColumn() !== false) throw new RuntimeException('An incoming Site already belongs to a different Place.');
        if (isset($retained['site:' . $id])) { $counts['existing_sites']++; continue; }
        if (isset($review['site:' . $id])) { $counts['review_sites']++; continue; }
        $decision = llama_ridb_link_site_decision($existing,$id,$payload['identity']);
        if ($decision === 'existing') { $counts['existing_sites']++; continue; }
        // The batch review is authoritative for new IDs. The older label-only
        // check cannot distinguish legitimate different loops.
        if ($decision === 'review' && $loopFacility === null) { $counts['review_sites']++; continue; }
        $campsiteId = llama_ridb_import_upsert_site($db,$placeId,$id,$payload,$loopFacility,$site['raw']);
        llama_ridb_import_upsert_site_facts($db,$campsiteId,$id,$payload['facts']);
        llama_ridb_import_replace_site_features($db,$campsiteId,$id,$payload['features']);
        $counts['site_metadata_imported'] += llama_ridb_complete_site_metadata($db,$campsiteId,$id,$site['raw']);
        $counts['site_media_imported'] += llama_ridb_complete_site_media($db,$placeId,$campsiteId,$id,$site['raw'],$userId);
        $counts['sites_enriched']++;
        $counts['campsites']++;
        $counts['attributes'] += $site['attributes'];
        $existing[] = $payload['identity'] + ['source_provider'=>'ridb','source_external_id'=>$id];
    }
    $counts['site_identity_review'] = array_values($review);
    $counts['linked_source_records'] = count($retained);
    return $counts;
}

/** Both source links and the added Sites commit together or roll back together. */
function llama_ridb_link_sync(PDO $db,PDO $ridbDb,int $userId,int $placeId,string $id,?array $plan = null): array
{
    if ($userId < 1 || $placeId < 1) throw new InvalidArgumentException('Admin and Place required.');
    $input = llama_ridb_link_cached_input($ridbDb,$id,$db,$placeId);
    $db->beginTransaction();
    try {
        $lock = $db->prepare('SELECT id,name,slug,status FROM places WHERE id = ? FOR UPDATE');
        $lock->execute([$placeId]);
        $place = $lock->fetch(PDO::FETCH_ASSOC);
        if (!$place || ($place['status'] ?? '') !== 'active') throw new RuntimeException('Select an active Place.');
        $sources = $db->prepare('SELECT source_external_id,place_id FROM place_external_sources
            WHERE source_provider = ? AND source_type = ? AND (place_id = ? OR source_external_id = ?) FOR UPDATE');
        $sources->execute(['ridb','facility',$placeId,$id]);
        $linked = []; $owner = null;
        foreach ($sources->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ((int)$row['place_id'] === $placeId) $linked[(string)$row['source_external_id']] = true;
            if ((string)$row['source_external_id'] === $id) $owner = (int)$row['place_id'];
        }
        if ($plan !== null) {
            if ($owner !== null || !isset($linked[$plan['linked_id']]) || $plan['place_id'] !== $placeId
                || $plan['incoming_id'] !== $id) {
                throw new RuntimeException('Source associations changed. Reload the duplicate review.');
            }
            // A plain INSERT must fail, not reparent, if another import wins.
            $insert = $db->prepare('INSERT INTO place_external_sources
                (place_id,source_provider,source_type,source_external_id,source_url,source_updated_at,synced_at)
                VALUES (?,?,?,?,?,?,UTC_TIMESTAMP())');
            $insert->execute([$placeId,'ridb','facility',$id,'https://www.recreation.gov/',
                llama_ridb_import_datetime(llama_ridb_record_value($input['facility'],['LastUpdatedDate','lastUpdatedDate']))]);
        } elseif ($owner !== $placeId || count($linked) < 2) {
            throw new RuntimeException('The linked source association changed. Reload the Importer.');
        }
        // Only a wholly missing point can be filled. Never replace shared
        // facility facts, existing canonical answers, names, or descriptions.
        [$lat,$lng] = llama_ridb_import_coordinate_pair(
            llama_ridb_record_value($input['facility'],['FacilityLatitude','facilityLatitude']),
            llama_ridb_record_value($input['facility'],['FacilityLongitude','facilityLongitude'])
        );
        llama_ridb_import_fill_place_point($db,$placeId,$lat,$lng);
        $counts = llama_ridb_link_add_sites($db,$placeId,$userId,$input['sites'],$id);
        $stamp = $db->prepare('UPDATE place_external_sources SET source_updated_at = COALESCE(?,source_updated_at),
            synced_at = UTC_TIMESTAMP() WHERE place_id = ? AND source_provider = ? AND source_type = ? AND source_external_id = ?');
        $stamp->execute([llama_ridb_import_datetime(llama_ridb_record_value($input['facility'],['LastUpdatedDate','lastUpdatedDate'])),
            $placeId,'ridb','facility',$id]);
        if ($plan !== null) {
            admin_users_audit($db,$userId,null,'ridb.facility_linked','Linked a complementary RIDB facility to an existing Place.',
                ['place_id'=>$placeId,'incoming_id'=>$id,'linked_id'=>$plan['linked_id'],'new_sites'=>$counts['campsites'],
                    'review_sites'=>$counts['review_sites']]);
        }
        $db->commit();
        return $counts + ['place_id'=>$placeId,'slug'=>(string)$place['slug'],'created'=>false,
            'sync_mode'=>'linked','canonical_answers'=>0];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** Rebuild the reviewed pair from both databases; do not trust posted Place IDs. */
function llama_ridb_link_confirm(PDO $db,PDO $ridbDb,int $userId,string $aId,string $bId,string $fingerprint): array
{
    if (!preg_match('/^[0-9]{1,20}$/D',$aId) || !preg_match('/^[0-9]{1,20}$/D',$bId) || $aId === $bId) {
        throw new InvalidArgumentException('Choose two different RIDB facilities.');
    }
    $a = llama_ridb_duplicate_record($ridbDb,$aId);
    $b = llama_ridb_duplicate_record($ridbDb,$bId);
    if (!$a || !$b) throw new InvalidArgumentException('Both facility records must be cached.');
    $links = llama_ridb_catalog_imported_lookup($db,[$aId,$bId]);
    $a['linked_place'] = $links[$aId] ?? null;
    $b['linked_place'] = $links[$bId] ?? null;
    $plan = llama_ridb_link_plan($a,$b);
    if (!$plan || !hash_equals($plan['fingerprint'],$fingerprint)) {
        throw new InvalidArgumentException('The reviewed pair changed or is not eligible for linking. Reload and review it.');
    }
    return llama_ridb_link_sync($db,$ridbDb,$userId,$plan['place_id'],$plan['incoming_id'],$plan);
}
