<?php
declare(strict_types=1);

const LLAMA_OSM_NEAREST_TYPES = ['town','fuel','ev_charging','alcohol_sales','propane','groceries','potable_water','toilet','hospital','dump_station','shower','laundry','trash','water_fill','bottle_refill','public_trash'];

function llama_osm_nearest_region_valid(string $region): bool
{
    return preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', $region) === 1;
}

function llama_osm_nearest_ready(PDO $db): bool
{
    try {
        return $db->query('SELECT 1 FROM osm_nearest_services LIMIT 1')->fetchColumn() !== false;
    } catch (PDOException $e) {
        if ($e->getCode() === '42S02') return false;
        throw $e;
    }
}

function llama_osm_nearest_header(string $region, string $date): array
{
    return ['format'=>'llama-osm-nearest-v1', 'region'=>$region, 'snapshot_date'=>$date,
        'attribution'=>'© OpenStreetMap contributors', 'license'=>'ODbL-1.0',
        'license_url'=>'https://www.openstreetmap.org/copyright'];
}

function llama_osm_nearest_decode_row(string $line): array
{
    $row = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($row) || array_is_list($row)) throw new RuntimeException('Expected a JSON object.');
    return $row;
}

/** Retain only explicit, bounded address tags; no unrelated OSM metadata. */
function llama_osm_address_tags(array $tags): array {
    $limits=['addr:housenumber'=>40,'addr:street'=>200,'addr:full'=>255,
        'addr:city'=>120,'addr:town'=>120,'addr:village'=>120,'addr:municipality'=>120,
        'addr:hamlet'=>120,'addr:county'=>120,'addr:postcode'=>32,'addr:state'=>120,'addr:country'=>32];
    $out=[];
    foreach ($limits as $key=>$limit) {
        $value=$tags[$key] ?? null;
        if (!is_string($value)) continue;
        $value=trim($value);
        if ($value!=='' && mb_strlen($value)<=$limit) $out[$key]=$value;
    }
    return $out;
}

/** Keep bounded facility evidence in the existing snapshot JSON payload.
 * Address consumers still use llama_osm_address_tags() to read only address keys. */
function llama_osm_source_tags(array $tags,bool $allowContext=true): array {
    $out=llama_osm_address_tags($tags);
    foreach (['name','brand','operator','amenity','shop','man_made','aeroway','tourism','leisure','building','indoor','level','lit','access','access:conditional','drinking_water:access','operator:wikidata','check_date','wheelchair','toilets:wheelchair','male','female','unisex','toilets:male','toilets:female','toilets:unisex','toilets:disposal','toilets','room','drinking_water','drinking_water:refill','fountain','bottle','water_point','waterway','pump','seasonal','opening_hours','fee','charge','contact:phone','phone','contact:website','website','hot_water','shower','sanitary_dump_station','sanitary_dump_station:rinse_water','sanitary_dump_station:fee','sanitary_dump_station:grey_water','sanitary_dump_station:chemical_toilet','sanitary_dump_station:drinking_water','self_service','internet_access','payment:coins','payment:notes','payment:cash','payment:credit_cards','payment:debit_cards','payment:tokens','fuel:propane','propane','fuel:octane_85','fuel:octane_87','fuel:octane_88','fuel:octane_89','fuel:octane_91','fuel:octane_93','fuel:diesel','fuel:biodiesel','fuel:e85','socket:type1','socket:ccs1','socket:chademo','socket:nacs','socket:tesla_supercharger','capacity','waste','waste:household','landfill:waste','not:waste','disused','abandoned','construction','demolished','highway','motor_vehicle','description','alt_name','official_name','short_name','loc_name','old_name','ref','operator:type','brand:wikidata','email','contact:email','contact:fax','fax','contact:mobile','mobile','addr:unit','addr:floor','addr:door','building:levels','level:ref','location','entrance','landuse','place','healthcare','access:lanes','water_source','water','drinking_water:legal','drinking_water:quality','man_made:water_tap','fountain:type','bottle_refill','opening_hours:covid19','wheelchair:description','toilets:access','toilets:fee','toilets:position','toilets:handwashing','changing_table','baby_changing','dog','covered','shelter','surface','parking','maxheight','maxlength','maxweight','maxwidth','motorhome','caravan','capacity:disabled','service','network','authentication','payment','collection_times','image','wikidata','wikipedia'] as $key) {
        $value=$tags[$key] ?? null;
        if (is_string($value) && trim($value)!=='') $out[$key]=mb_substr(trim($value),0,in_array($key,['description','opening_hours','website','contact:website'],true)?1000:255);
    }
    // These are calculated containment facts, not original fixture tags.
    if ($allowContext && is_string($tags['llama:context:id']??null)
        && preg_match('~^(way|relation)/[1-9][0-9]{0,19}$~D',$tags['llama:context:id'])
        && in_array($tags['llama:context:kind']??null,['campus','school','mall','hospital','stadium','campground','theme_park','water_park','zoo','resort','military','hotel','airport'],true)) {
        $out['llama:context:id']=$tags['llama:context:id'];
        $out['llama:context:kind']=$tags['llama:context:kind'];
        if (is_string($tags['llama:context:name']??null)) $out['llama:context:name']=mb_substr(trim($tags['llama:context:name']),0,255);
        foreach (['access','fee'] as $key) if (is_string($tags['llama:context:'.$key]??null)) $out['llama:context:'.$key]=mb_substr(trim($tags['llama:context:'.$key]),0,255);
    }
    return $out;
}

function llama_osm_address_json(array $row): ?string {
    $tags=$row['address_tags'] ?? [];
    if (!is_array($tags)) throw new InvalidArgumentException('Invalid OSM address tags.');
    $tags=llama_osm_source_tags($tags);
    return $tags?json_encode($tags,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE):null;
}

/** Atomic replacement of one complete regional snapshot, never Scout data. */
function llama_osm_nearest_import(PDO $db, $stream): int
{
    $line = fgets($stream, 65536);
    if ($line === false) throw new RuntimeException('Missing snapshot header.');
    $header = llama_osm_nearest_decode_row($line);
    $region = (string) ($header['region'] ?? '');
    $date = (string) ($header['snapshot_date'] ?? '');
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (($header['format'] ?? '') !== 'llama-osm-nearest-v1'
        || ($header['license'] ?? '') !== 'ODbL-1.0'
        || !llama_osm_nearest_region_valid($region)
        || !$parsed || $parsed->format('Y-m-d') !== $date || $date > gmdate('Y-m-d')) {
        throw new RuntimeException('Invalid OSM snapshot metadata.');
    }
    $lockName = 'llama-osm-' . substr(hash('sha256', (string) $db->query('SELECT DATABASE()')->fetchColumn() . ':' . $region), 0, 40);
    $lock = $db->prepare('SELECT GET_LOCK(?, 10)');
    $lock->execute([$lockName]);
    if ((int) $lock->fetchColumn() !== 1) throw new RuntimeException('Another import is running for this region.');
    try {
        $db->beginTransaction();
        $previous = $db->prepare('SELECT MAX(snapshot_date) FROM osm_nearest_services WHERE region = ?');
        $previous->execute([$region]);
        $oldDate = $previous->fetchColumn();
        if (is_string($oldDate) && $oldDate > $date) throw new RuntimeException('Refusing to replace newer regional data.');
        $delete = $db->prepare('DELETE FROM osm_nearest_services WHERE region = ?');
        $delete->execute([$region]);
        $insert = $db->prepare('INSERT INTO osm_nearest_services
            (region,osm_type,osm_id,service_type,name,latitude,longitude,snapshot_date,address_tags)
            VALUES (?,?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE name=VALUES(name),latitude=VALUES(latitude),longitude=VALUES(longitude),address_tags=VALUES(address_tags)');
        $count = 0;
        $ended = false;
        while (($line = fgets($stream, 65536)) !== false) {
            if (trim($line) === '') continue;
            if ($ended) throw new RuntimeException('Unexpected content after snapshot trailer.');
            $row = llama_osm_nearest_decode_row($line);
            if (($row['end'] ?? false) === true) {
                if (!is_int($row['count'] ?? null) || $row['count'] !== $count || $count === 0) {
                    throw new RuntimeException('Incomplete or empty snapshot.');
                }
                $ended = true;
                continue;
            }
            $kind = $row['osm_type'] ?? null;
            $id = $row['osm_id'] ?? null;
            $service = $row['service_type'] ?? null;
            $name = $row['name'] ?? null;
            $lat = $row['latitude'] ?? null;
            $lng = $row['longitude'] ?? null;
            if (!in_array($kind,['node','way','relation'],true) || !is_int($id) || $id < 1
                || !in_array($service, LLAMA_OSM_NEAREST_TYPES,true)
                || !is_string($name) || trim($name) === '' || mb_strlen($name) > 255
                || (!is_int($lat) && !is_float($lat)) || (!is_int($lng) && !is_float($lng))
                || !is_finite((float)$lat) || !is_finite((float)$lng)
                || abs($lat)>90 || abs($lng)>180 || ($lat==0 && $lng==0)) {
                throw new RuntimeException('Invalid OSM service row at record ' . ($count+1));
            }
            $insert->execute([$region,$kind,$id,$service,$name,$lat,$lng,$date,llama_osm_address_json($row)]);
            $count++;
        }
        if (!$ended) throw new RuntimeException('Snapshot trailer missing; import rolled back.');
        $db->commit();
        return $count;
    } catch (Throwable $exception) {
        if ($db->inTransaction()) $db->rollBack();
        throw $exception;
    } finally {
        $release = $db->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$lockName]);
    }
}

/** Regional public download metadata, no proprietary Resource rows. */
function llama_osm_nearest_regions(PDO $db): array
{
    if (!llama_osm_nearest_ready($db)) return [];
    return $db->query('SELECT region,MAX(snapshot_date) AS snapshot_date,COUNT(*) AS count
        FROM osm_nearest_services GROUP BY region ORDER BY region')->fetchAll(PDO::FETCH_ASSOC);
}
