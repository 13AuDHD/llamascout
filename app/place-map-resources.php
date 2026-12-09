<?php
declare(strict_types=1);

require_once __DIR__ . '/admin-resources.php';

function llama_place_map_resource_points(PDO $db, int $placeId): array
{
    if (!llama_resource_parent_place_ready($db)) return [];
    $stmt = $db->prepare('SELECT id, name, resource_type, marker_service_type, latitude, longitude FROM resources
        WHERE parent_place_id = ? AND is_active = 1 ORDER BY name, id');
    $stmt->execute([$placeId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($rows as &$row) {
        $row['id'] = (int) $row['id'];
        $row['has_coordinates'] = llama_resource_coordinates_valid($row['latitude'], $row['longitude']);
        $row['latitude'] = $row['has_coordinates'] ? (float) $row['latitude'] : null;
        $row['longitude'] = $row['has_coordinates'] ? (float) $row['longitude'] : null;
    }
    unset($row);
    return $rows;
}

function llama_place_map_resource_pin(PDO $db, int $placeId, int $actorId, array $input, bool $clear = false): int
{
    $rawId = $input['resource_id'] ?? 0;
    $id = filter_var($rawId, FILTER_VALIDATE_INT, ['options' => ['min_range'=>0]]);
    if ($id === false || $placeId < 1 || $actorId < 1 || !llama_resource_parent_place_ready($db)) {
        throw new InvalidArgumentException('Select a valid Resource within this Place.');
    }
    $lat = $input['latitude'] ?? null;
    $lng = $input['longitude'] ?? null;
    if (!$clear && !llama_resource_coordinates_valid($lat, $lng)) {
        throw new InvalidArgumentException('Enter valid Resource GPS coordinates.');
    }
    if ($id === 0) {
        if ($clear) throw new InvalidArgumentException('Select a saved Resource pin.');
        $service = $input['service_type'] ?? '';
        if (!is_string($service) || !isset(llama_resource_service_types()[$service])) {
            throw new InvalidArgumentException('Choose the Service this Resource provides.');
        }
        // Use the canonical creator. Never guess access, fees, hours or status.
        return admin_resource_save($db, $actorId, 0, [
            'parent_place_id'=>$placeId, 'name'=>$input['name'] ?? '',
            'resource_type'=>$input['resource_type'] ?? '',
            'coordinates'=>round((float)$lat,7).', '.round((float)$lng,7),
            'marker_service_type'=>$service,
            'services'=>[$service=>['enabled'=>'1','status'=>'unknown','fee_status'=>'unknown']],
            'status'=>'unknown','hours_mode'=>'unknown',
        ]);
    }

    $db->beginTransaction();
    try {
        $stmt = $db->prepare('SELECT latitude, longitude FROM resources
            WHERE id = ? AND parent_place_id = ? AND is_active = 1 FOR UPDATE');
        $stmt->execute([$id,$placeId]);
        $current = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$current) throw new InvalidArgumentException('The Resource is no longer available within this Place.');
        foreach (['latitude','longitude'] as $axis) {
            $expected = $input['expected_'.$axis] ?? null;
            if (!array_key_exists('expected_'.$axis,$input)
                || ($current[$axis] === null ? $expected !== null
                    : !is_numeric($expected) || abs((float)$current[$axis]-(float)$expected)>0.00000011)) {
                throw new InvalidArgumentException('The Resource location changed. Reload the map before editing it.');
            }
        }
        if ($clear && ($current['latitude'] === null || $current['longitude'] === null)) {
            throw new InvalidArgumentException('This Resource does not have a saved pin.');
        }
        $stmt = $db->prepare('UPDATE resources SET latitude = ?, longitude = ?, updated_by = ?
            WHERE id = ? AND parent_place_id = ? AND is_active = 1');
        $stmt->execute([$clear ? null : round((float)$lat,7), $clear ? null : round((float)$lng,7), $actorId,$id,$placeId]);
        $db->commit();
        return $id;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}



/** Lightweight Admin-only viewport query; no gallery, hours or report hydration. */
function llama_place_map_nearby_resources(PDO $db, array $input): array
{
    $empty = ['resources'=>[], 'truncated'=>false, 'zoom_required'=>false];
    if (!llama_resource_parent_place_ready($db)) return $empty;
    require_once __DIR__ . '/resource-map-query.php';
    // Reuse the public map's validated, antimeridian-aware bounds parser,
    // but include every standalone Resource, even one without a Service.
    $q = llama_resource_map_query_input(array_intersect_key($input,
        array_flip(['south','north','west','east','zoom'])));
    if ($q['zoom'] < 13 || $q['east']-$q['west'] > .25 || $q['north']-$q['south'] > .25) {
        return array_replace($empty, ['zoom_required'=>true]);
    }
    $where = ['parent_place_id IS NULL','is_active=1','latitude BETWEEN ? AND ?',
        'NOT (latitude=0 AND longitude=0)'];
    $params = [$q['south'],$q['north']];
    if ($q['east'] > 180) {
        $where[] = '(longitude>=? OR longitude<=?)';
        array_push($params,$q['west'],$q['east']-360);
    } else {
        $where[] = 'longitude BETWEEN ? AND ?';
        array_push($params,$q['west'],$q['east']);
    }
    $centerLat = ($q['south']+$q['north'])/2;
    $centerLng = fmod(($q['west']+$q['east'])/2+540,360)-180;
    $stmt = $db->prepare('SELECT id,name,resource_type,marker_service_type,latitude,longitude,source_provider
        FROM resources WHERE '.implode(' AND ',$where).'
        ORDER BY POW(latitude-?,2)+POW(LEAST(ABS(longitude-?),360-ABS(longitude-?)),2),id LIMIT 101');
    $stmt->execute([...$params,$centerLat,$centerLng,$centerLng]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $truncated = count($rows)>100;
    $rows = array_slice($rows,0,100);
    foreach ($rows as &$row) {
        $row['id'] = (int)$row['id'];
        $row['latitude'] = (float)$row['latitude'];
        $row['longitude'] = (float)$row['longitude'];
        $row['has_coordinates'] = true;
    }
    unset($row);
    return ['resources'=>$rows,'truncated'=>$truncated,'zoom_required'=>false];
}

/** Each attachment is an independent canonical relationship transaction.
 * A failed duplicate/stale item never prevents reporting the successful items.
 */
function llama_place_map_attach_resources(PDO $db, int $placeId, int $actorId, array $rawIds): array
{
    if ($placeId<1 || $actorId<1 || !$rawIds || count($rawIds)>20) {
        throw new InvalidArgumentException('Select between 1 and 20 standalone Resources.');
    }
    $ids = [];
    foreach ($rawIds as $rawId) {
        $id = is_scalar($rawId) ? filter_var($rawId,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) : false;
        if ($id===false) throw new InvalidArgumentException('Invalid Resource selection.');
        $ids[$id]=$id;
    }
    $results=[];
    foreach ($ids as $id) {
        try {
            admin_resource_set_parent($db,$actorId,$id,$placeId,0);
            $results[]=['id'=>$id,'ok'=>true];
        } catch (InvalidArgumentException $e) {
            $results[]=['id'=>$id,'ok'=>false,'error'=>$e->getMessage()];
        }
    }
    return $results;
}
