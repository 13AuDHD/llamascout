<?php
declare(strict_types=1);

/** A separate source snapshot, not published Scout geometry. */
function llama_osm_campground_catalog_ready(PDO $db): bool {
    try {
        $db->query('SELECT 1 FROM osm_campground_boundary_snapshots LIMIT 0');
        $db->query('SELECT 1 FROM osm_campground_boundaries LIMIT 0');
        return true;
    } catch (PDOException $e) {
        if (in_array($e->getCode(),['42S02','42S22'],true)) return false;
        throw $e;
    }
}

/** Validate and preserve all rings, including complex outlines the editor
 * cannot yet publish. Bounds are calculated from coordinates, not supplied. */
function llama_osm_campground_catalog_bounds(array $element): array {
    if (!in_array($element['type']??null,['way','relation'],true)
        || !is_int($element['id']??null) || $element['id']<1
        || !is_array($element['tags']??null)
        || !in_array($element['tags']['tourism']??null,['camp_site','caravan_site'],true)) throw new RuntimeException('Invalid campground identity.');
    foreach (['name','official_name','alt_name'] as $key) {
        if (isset($element['tags'][$key]) && (!is_string($element['tags'][$key]) || mb_strlen($element['tags'][$key])>1000)) throw new RuntimeException('Invalid campground name tag.');
    }
    $geometry=$element['catalog_geometry']??[];
    $polygons=match($geometry['type']??'') {
        'Polygon'=>[$geometry['coordinates']??null],
        'MultiPolygon'=>$geometry['coordinates']??null,
        default=>null,
    };
    if (!is_array($polygons) || !array_is_list($polygons) || !$polygons) throw new RuntimeException('Invalid campground geometry.');
    $minLat=90.0;$maxLat=-90.0;$minLon=180.0;$maxLon=-180.0;$count=0;
    foreach ($polygons as $polygon) {
        if (!is_array($polygon)||!array_is_list($polygon)||!$polygon) throw new RuntimeException('Invalid campground polygon.');
        foreach ($polygon as $ring) {
            if (!is_array($ring)||!array_is_list($ring)||count($ring)<4) throw new RuntimeException('Invalid campground ring.');
            foreach ($ring as $point) {
                if (!is_array($point)||!array_is_list($point)||count($point)!==2
                    || (!is_int($point[0])&&!is_float($point[0])) || (!is_int($point[1])&&!is_float($point[1]))
                    || !is_finite((float)$point[0])||!is_finite((float)$point[1])||abs($point[0])>180||abs($point[1])>90
                    || ++$count>100000) throw new RuntimeException('Invalid campground vertex.');
                $minLat=min($minLat,$point[1]);$maxLat=max($maxLat,$point[1]);
                $minLon=min($minLon,$point[0]);$maxLon=max($maxLon,$point[0]);
            }
            if ($ring[0]!=$ring[count($ring)-1]) throw new RuntimeException('Open campground ring.');
        }
    }
    return [$minLat,$maxLat,$minLon,$maxLon];
}

/** Stream one complete source snapshot into a transaction. A malformed or
 * interrupted refresh never replaces the previously committed snapshot. */
function llama_osm_campground_catalog_import(PDO $db,$stream): int {
    if ($db->inTransaction()) throw new LogicException('Catalog import requires its own transaction.');
    $read=static function() use ($stream): ?array {
        $line=fgets($stream,2097153);
        if ($line===false) return null;
        if (strlen($line)>=2097152) throw new RuntimeException('Campground source record exceeds size limit.');
        $row=json_decode($line,true,32,JSON_THROW_ON_ERROR);
        if (!is_array($row)||array_is_list($row)) throw new RuntimeException('Invalid campground source row.');
        return $row;
    };
    $header=$read();$region=$header['region']??'';$date=$header['snapshot_date']??'';
    $parsed=is_string($date)?DateTimeImmutable::createFromFormat('!Y-m-d',$date):false;
    if (($header['format']??'')!=='llama-osm-campground-boundaries-v1'||($header['license']??'')!=='ODbL-1.0'
        || !is_string($region)||!preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D',$region)
        || !$parsed||$parsed->format('Y-m-d')!==$date||$date>gmdate('Y-m-d')) throw new RuntimeException('Invalid campground snapshot header.');
    $db->beginTransaction();
    try {
        $db->prepare('INSERT IGNORE INTO osm_campground_boundary_snapshots(region) VALUES (?)')->execute([$region]);
        $lock=$db->prepare('SELECT snapshot_date FROM osm_campground_boundary_snapshots WHERE region=? FOR UPDATE');
        $lock->execute([$region]);$old=$lock->fetchColumn();
        if ($old && $old>$date) throw new RuntimeException('A newer campground snapshot already exists.');
        $db->prepare('DELETE FROM osm_campground_boundaries WHERE region=?')->execute([$region]);
        $insert=$db->prepare('INSERT INTO osm_campground_boundaries(region,osm_type,osm_id,min_lat,max_lat,min_lon,max_lon,element_json) VALUES (?,?,?,?,?,?,?,?)');
        $count=0;$ended=false;
        while (($row=$read())!==null) {
            if ($ended) throw new RuntimeException('Unexpected data after campground trailer.');
            if (($row['end']??false)===true) {
                if (($row['count']??null)!==$count) throw new RuntimeException('Incomplete campground snapshot.');
                $ended=true;continue;
            }
            if (++$count>20000) throw new RuntimeException('Campground snapshot exceeds row limit.');
            $bounds=llama_osm_campground_catalog_bounds($row);
            $insert->execute([$region,$row['type'],$row['id'],...$bounds,json_encode($row,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION)]);
        }
        if (!$ended) throw new RuntimeException('Missing campground snapshot trailer.');
        $db->prepare('UPDATE osm_campground_boundary_snapshots SET snapshot_date=?,feature_count=? WHERE region=?')->execute([$date,$count,$region]);
        $db->commit();return $count;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** Read only a bounded set of candidates around the Place and Site cluster.
 * Return null for unavailable/oversized data, not a partial candidate set. */
function llama_osm_campground_catalog_lookup(PDO $db,array $centers): ?array {
    if (!llama_osm_campground_catalog_ready($db)||!$centers) return null;
    $clauses=[];$params=[];
    foreach ($centers as [$lat,$lon]) {
        $lat=(float)$lat;$lon=(float)$lon;
        $dx=0.028/max(0.01,cos(deg2rad($lat)));
        // Fall back rather than risk dropping antimeridian candidates.
        if ($lon-$dx < -180 || $lon+$dx > 180 || abs($lat)>85) return null;
        $clauses[]='(b.min_lat<=? AND b.max_lat>=? AND b.min_lon<=? AND b.max_lon>=?)';
        array_push($params,$lat+0.028,$lat-0.028,$lon+$dx,$lon-$dx);
    }
    $q=$db->prepare('SELECT b.element_json,s.snapshot_date FROM osm_campground_boundaries b
        JOIN osm_campground_boundary_snapshots s ON s.region=b.region
        WHERE s.snapshot_date IS NOT NULL AND ('.implode(' OR ',$clauses).')
        ORDER BY s.snapshot_date DESC,b.region,b.osm_type,b.osm_id LIMIT 1001');
    $q->execute($params);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows)>1000) return null;
    $out=[];$seen=[];
    foreach ($rows as $row) {
        $element=json_decode($row['element_json'],true,32,JSON_THROW_ON_ERROR);
        $key=$element['type'].'/'.$element['id'];
        if (isset($seen[$key])) continue;
        $seen[$key]=true;$element['catalog_snapshot_date']=$row['snapshot_date'];
        $out[]=$element;
    }
    return ['elements'=>$out];
}
