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

/** The bounding box is only a prefilter. Require proximity to the actual
 * outline or interior, so a diagonal or large polygon cannot win by its box. */
function llama_osm_campground_catalog_near(array $element,array $centers): bool {
    $geometry=$element['catalog_geometry'];
    $polygons=$geometry['type']==='Polygon'?[$geometry['coordinates']]:$geometry['coordinates'];
    foreach ($centers as [$lat,$lon]) {
        $lat=(float)$lat;$lon=(float)$lon;$scale=111195.0*cos(deg2rad($lat));
        foreach ($polygons as $polygon) {
            $ring=$polygon[0];
            if (llama_research_resource_strict_interior($ring,$lat,$lon)) return true;
            for ($i=1;$i<count($ring);$i++) {
                $ax=($ring[$i-1][0]-$lon)*$scale;$ay=($ring[$i-1][1]-$lat)*111195.0;
                $bx=($ring[$i][0]-$lon)*$scale;$by=($ring[$i][1]-$lat)*111195.0;
                $dx=$bx-$ax;$dy=$by-$ay;$den=$dx*$dx+$dy*$dy;
                $t=$den>0?max(0,min(1,-($ax*$dx+$ay*$dy)/$den)):0;
                if (hypot($ax+$t*$dx,$ay+$t*$dy)<=3000) return true;
            }
        }
    }
    return false;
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
    $q=$db->prepare('SELECT CASE WHEN OCTET_LENGTH(b.element_json)<=131072 THEN b.element_json ELSE NULL END AS element_json,s.snapshot_date FROM osm_campground_boundaries b
        JOIN osm_campground_boundary_snapshots s ON s.region=b.region
        WHERE s.snapshot_date IS NOT NULL AND ('.implode(' OR ',$clauses).')
        ORDER BY s.snapshot_date DESC,b.region,b.osm_type,b.osm_id LIMIT 101');
    $q->execute($params);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows)>100) return null;
    $out=[];$seen=[];
    foreach ($rows as $row) {
        if ($row['element_json']===null) return null;
        $element=json_decode($row['element_json'],true,32,JSON_THROW_ON_ERROR);
        if (!llama_osm_campground_catalog_near($element,$centers)) continue;
        $key=$element['type'].'/'.$element['id'];
        if (isset($seen[$key])) continue;
        $seen[$key]=true;$element['catalog_snapshot_date']=$row['snapshot_date'];
        $out[]=$element;
    }
    return ['elements'=>$out];
}

/** Admin coverage is based only on committed catalog metadata, not Resource jobs. */
function llama_osm_campground_catalog_inventory(PDO $db): array {
    if (!llama_osm_campground_catalog_ready($db)) return [];
    $rows=$db->query('SELECT region,snapshot_date,feature_count FROM osm_campground_boundary_snapshots WHERE snapshot_date IS NOT NULL')->fetchAll(PDO::FETCH_ASSOC);
    return array_column($rows,null,'region');
}

/** Only source fields leave the reference database. Never export Place IDs,
 * membership-restricted Site positions, account data or authored geometry. */
function llama_osm_campground_catalog_export_row(array $element): array {
    llama_osm_campground_catalog_bounds($element);
    $tags=[];
    foreach (['tourism','name','official_name','alt_name','operator'] as $key) {
        if (is_string($element['tags'][$key]??null)) $tags[$key]=$element['tags'][$key];
    }
    return ['type'=>$element['type'],'id'=>$element['id'],'tags'=>$tags,
        'catalog_geometry'=>['type'=>$element['catalog_geometry']['type'],'coordinates'=>$element['catalog_geometry']['coordinates']]];
}

/** One consistent statement includes metadata even for a zero-feature state.
 * Spool to a caller-owned stream; caller publishes only after complete export. */
function llama_osm_campground_catalog_export(PDO $db,string $region,$stream): ?int {
    if (!preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D',$region)) throw new InvalidArgumentException('Invalid region.');
    if (!llama_osm_campground_catalog_ready($db)) return null;
    $stmt=$db->prepare('SELECT s.snapshot_date,s.feature_count,b.element_json
        FROM osm_campground_boundary_snapshots s
        LEFT JOIN osm_campground_boundaries b ON b.region=s.region
        WHERE s.region=? AND s.snapshot_date IS NOT NULL
        ORDER BY b.osm_type,b.osm_id');
    $stmt->execute([$region]);
    try {
        $row=$stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        $expected=(int)$row['feature_count'];$count=0;
        $emit=static function(array $value) use ($stream): void {
            $line=json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION)."\n";
            if (fwrite($stream,$line)!==strlen($line)) throw new RuntimeException('Could not write complete export.');
        };
        $emit(['format'=>'llama-osm-campground-boundaries-v1','region'=>$region,'snapshot_date'=>$row['snapshot_date'],
            'attribution'=>'© OpenStreetMap contributors','license'=>'ODbL-1.0',
            'license_url'=>'https://opendatacommons.org/licenses/odbl/1-0/','source_url'=>'https://www.openstreetmap.org/copyright']);
        do {
            if ($row['element_json']===null) continue;
            $element=json_decode($row['element_json'],true,32,JSON_THROW_ON_ERROR);
            $emit(llama_osm_campground_catalog_export_row($element));
            ++$count;
        } while ($row=$stmt->fetch(PDO::FETCH_ASSOC));
        if ($count!==$expected) throw new RuntimeException('Catalog export count mismatch.');
        $emit(['end'=>true,'count'=>$count]);
        return $count;
    } finally { $stmt->closeCursor(); }
}
