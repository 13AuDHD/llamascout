<?php
declare(strict_types=1);

require_once __DIR__ . '/site-visibility.php';
require_once __DIR__ . '/place-pricing.php';

function llama_site_occupancy_ready(PDO $db): bool
{
    static $ready;
    $ready ??= new WeakMap();
    if (isset($ready[$db])) return $ready[$db];
    try {
        $db->query('SELECT user_id FROM site_occupancy_stays LIMIT 0');
        return $ready[$db] = true;
    } catch (PDOException $e) {
        if ((int)($e->errorInfo[1] ?? 0) !== 1146) throw $e;
        return $ready[$db] = false;
    }
}

function llama_site_occupancy_nights(mixed $raw): int
{
    if (!is_int($raw) && !is_string($raw)) throw new InvalidArgumentException('Select 1 to 30 nights.');
    $nights = filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>30]]);
    if ($nights === false) throw new InvalidArgumentException('Select 1 to 30 nights.');
    return $nights;
}

function llama_site_occupancy_has_coordinates(array $site): bool
{
    return llama_coordinate_status($site['latitude'] ?? null,$site['longitude'] ?? null) !== 'missing';
}

/** Day-use Sites must never advertise an overnight stay or accept its proof. */
function llama_site_occupancy_overnight_eligible(array $site): bool
{
    return llama_pricing_site_unit($site) === 'night';
}

/** Verify against this exact Site, not a distant parent Place pin. */
function llama_site_occupancy_preflight(int $userId,int $placeId,array $site,float $lat,float $lon,float $accuracy): array
{
    require_once __DIR__ . '/place-checkins.php';
    if (!llama_site_occupancy_overnight_eligible($site)) throw new InvalidArgumentException('Overnight occupancy is not available at a day-use Site.');
    if ($userId < 1 || $placeId < 1 || (int)($site['id'] ?? 0)<1 || !llama_site_occupancy_has_coordinates($site)
        || !llama_place_checkin_coordinates_valid($lat,$lon) || !is_finite($accuracy) || $accuracy<=0) {
        throw new InvalidArgumentException('A usable Site and device location are required.');
    }
    // Fixed conservative Site-specific limits; GPS cannot establish exact stall occupancy.
    $radius=100; $maxAccuracy=50;
    if ($accuracy>$maxAccuracy) return ['status'=>'retry','accuracy_meters'=>round($accuracy)];
    $distance=llama_place_checkin_distance_meters($lat,$lon,(float)$site['latitude'],(float)$site['longitude']);
    if ($distance>$radius+$accuracy) return ['status'=>'too_far','distance_meters'=>round($distance)];
    return ['status'=>'allowed','proof_token'=>llama_place_checkin_issue_location_proof(
        $userId,$placeId,$distance,$accuracy,$radius,(int)$site['id'])];
}

/** Only called after account, exact target, visibility, consent and location-proof checks. */
function llama_site_occupancy_store(PDO $db,int $userId,int $placeId,int $siteId,int $nights): void
{
    if ($userId<1 || $placeId<1 || $siteId<1) throw new InvalidArgumentException('Invalid Site check-in.');
    $nights=llama_site_occupancy_nights($nights);
    // One active stay per account. A move replaces the previous stay atomically.
    $stmt=$db->prepare('INSERT INTO site_occupancy_stays (user_id,place_id,site_id,expires_at)
        VALUES (?,?,?,DATE_ADD(UTC_TIMESTAMP(), INTERVAL '.$nights.' DAY))
        ON DUPLICATE KEY UPDATE place_id=VALUES(place_id),site_id=VALUES(site_id),expires_at=VALUES(expires_at)');
    $stmt->execute([$userId,$placeId,$siteId]);
    // Bounded opportunistic cleanup; the read predicate independently expires old stays.
    $db->exec('DELETE FROM site_occupancy_stays WHERE expires_at<=UTC_TIMESTAMP() LIMIT 100');
}

function llama_site_occupancy_submit(PDO $db,int $userId,int $placeId,array $site,array $input): void
{
    require_once __DIR__ . '/place-checkins.php';
    $siteId=(int)($site['id'] ?? 0);
    if (!llama_site_occupancy_overnight_eligible($site)) throw new InvalidArgumentException('Overnight occupancy is not available at a day-use Site.');
    if (!llama_site_occupancy_has_coordinates($site) || (string)($input['share_occupancy'] ?? '')!=='1'
        || (string)($input['at_site'] ?? '')!=='1') {
        throw new InvalidArgumentException('Confirm you are camping at this Site and choose to share anonymous occupancy.');
    }
    $nights=llama_site_occupancy_nights($input['nights'] ?? null);
    $token=(string)($input['proof_token'] ?? '');
    if (!llama_place_checkin_location_proof($token,$userId,$placeId,$siteId)) {
        throw new InvalidArgumentException('Check your location again before sharing occupancy.');
    }
    llama_site_occupancy_store($db,$userId,$placeId,$siteId,$nights);
    llama_place_checkin_consume_location_proof($token);
}

function llama_site_occupancy_checkout(PDO $db,int $userId,int $placeId,int $siteId): void
{
    $stmt=$db->prepare('DELETE FROM site_occupancy_stays WHERE user_id=? AND place_id=? AND site_id=?');
    $stmt->execute([$userId,$placeId,$siteId]);
}

/** The only personal stay lookup is for the authenticated owner's controls. */
function llama_site_occupancy_own(PDO $db,int $userId,int $placeId,int $siteId): ?string
{
    $stmt=$db->prepare('SELECT expires_at FROM site_occupancy_stays WHERE user_id=? AND place_id=? AND site_id=? AND expires_at>UTC_TIMESTAMP()');
    $stmt->execute([$userId,$placeId,$siteId]);
    $value=$stmt->fetchColumn();
    return is_string($value) ? $value : null;
}

/** Authenticated owner's current stay, including a stay at another Place.
 * This is private account navigation, never part of a public Site projection.
 */
function llama_site_occupancy_current_own(PDO $db, int $userId): ?array
{
    if ($userId < 1 || !llama_site_occupancy_ready($db)) return null;
    $stmt = $db->prepare('SELECT place_id, site_id, expires_at FROM site_occupancy_stays
        WHERE user_id = ? AND expires_at > UTC_TIMESTAMP() LIMIT 1');
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** A bounded, exact-Place query; never return counts, identity, or expiry. */
function llama_site_occupancy_ids(PDO $db,int $placeId,array $visibleIds): array
{
    $ids=array_values(array_unique(array_filter(array_map('intval',$visibleIds),static fn(int $id):bool=>$id>0)));
    $occupied=[];
    foreach (array_chunk($ids,500) as $batch) {
        $stmt=$db->prepare('SELECT DISTINCT s.site_id FROM site_occupancy_stays s
            JOIN users u ON u.id=s.user_id AND u.status="active"
            WHERE s.place_id=? AND s.expires_at>UTC_TIMESTAMP()
                AND s.site_id IN ('.implode(',',array_fill(0,count($batch),'?')).')');
        $stmt->execute(array_merge([$placeId],$batch));
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) $occupied[(int)$id]=true;
    }
    return $occupied;
}

/** Only add narrow, anonymous flags to already-authorized Site rows. */
function llama_site_occupancy_catalog(PDO $db,int $placeId,array $sites,bool $completeAccess): array
{
    if (!$completeAccess || !$sites || !llama_site_occupancy_ready($db)) return $sites;
    $overnight = array_filter($sites, 'llama_site_occupancy_overnight_eligible');
    $occupied=llama_site_occupancy_ids($db,$placeId,array_column($overnight,'id'));
    foreach ($sites as &$site) {
        if (!llama_site_occupancy_overnight_eligible($site)) {
            unset($site['occupancy_status'], $site['occupancy_checkin']);
            continue;
        }
        $site['occupancy_status']=isset($occupied[(int)$site['id']]) ? 'possibly_occupied' : 'unknown';
        $site['occupancy_checkin']=llama_site_occupancy_has_coordinates($site);
    }
    unset($site);
    return $sites;
}
