<?php
declare(strict_types=1);

require_once __DIR__.'/admin-resources.php';
require_once __DIR__.'/admin-places.php';
require_once __DIR__.'/place-map-features.php';

/** Only generic source labels are eligible for generated display names.
 * The original OSM identifier and all location/service data stay untouched. */
function llama_research_resource_generic_name(string $name,string $service,string $identity): bool
{
    if (!preg_match('~^(node|way|relation)/([1-9][0-9]{0,19})$~D',$identity,$id)) return false;
    $name=preg_replace('/ \([^()]+ '.preg_quote($id[1],'/').' '.preg_quote($id[2],'/').'\)$/i','',trim($name));
    $name=strtolower(trim((string)$name));
    $aliases=[
        'toilet'=>['toilet','toilets','public toilet','public toilets','restroom','restrooms','public restroom','public restrooms','bathroom','bathrooms'],
        'potable_water'=>['drinking water','potable water','water station','drinking water station','water spigot'],
        'water_fill'=>['water fill','water filling station','water station','drinking water'],
        'dump_station'=>['rv dump station','dump station','sanitary dump station','sanitary dump'],
        'shower'=>['shower','showers','shower facility','public shower','public showers'],
        'laundry'=>['laundry','laundromat'],
        'trash'=>['trash','trash disposal','waste disposal','waste basket','dumpster','trash bin'],
        'recycling'=>['recycling','recycling bin','recycling station'],
    ];
    return in_array($name,$aliases[$service]??[],true);
}

function llama_research_resource_near_bounds(array $place,array $rings): ?array
{
    $xs=[]; $ys=[];
    foreach ($rings as $ring) foreach ($ring as $p) {
        $xs[]=(float)$p[0]; $ys[]=(float)$p[1];
    }
    if (!$xs) {
        if (!llama_resource_coordinates_valid($place['latitude']??null,$place['longitude']??null)) return null;
        $xs=[(float)$place['longitude']]; $ys=[(float)$place['latitude']];
    }
    // Bounds are candidate discovery only, never automatic ownership.
    $lat=(min($ys)+max($ys))/2;
    $padding=500/111000;
    $lonPadding=$padding/max(0.01,cos(deg2rad($lat)));
    if (max($xs)-min($xs)>1 || max($ys)-min($ys)>1) return null;
    return [max(-90,min($ys)-$padding),min(90,max($ys)+$padding),
        max(-180,min($xs)-$lonPadding),min(180,max($xs)+$lonPadding)];
}

/** Explicit strict point-in-polygon test with a two-metre edge buffer.
 * SQL spatial predicates can differ on coincident edges; an edge or an
 * imprecise point is never enough evidence to assign a Parent Place.
 * Rings are already validated GeoJSON longitude/latitude coordinates.
 */
function llama_research_resource_strict_interior(array $ring,float $lat,float $lon): bool
{
    if (count($ring)<4) return false;
    $scaleX=111000.0*cos(deg2rad($lat));
    if ($scaleX<1000.0) return false;
    $inside=false;
    for ($i=1;$i<count($ring);$i++) {
        [$ax,$ay]=[($ring[$i-1][0]-$lon)*$scaleX,($ring[$i-1][1]-$lat)*111000.0];
        [$bx,$by]=[($ring[$i][0]-$lon)*$scaleX,($ring[$i][1]-$lat)*111000.0];
        $dx=$bx-$ax; $dy=$by-$ay;
        $length=$dx*$dx+$dy*$dy;
        if ($length>0.0) {
            $t=max(0.0,min(1.0,-($ax*$dx+$ay*$dy)/$length));
            $x=$ax+$t*$dx; $y=$ay+$t*$dy;
            if ($x*$x+$y*$y<=4.0) return false;
        }
        if (($ay>0.0)!==($by>0.0) && $ax+($bx-$ax)*(-$ay)/($by-$ay)>0.0) $inside=!$inside;
    }
    return $inside;
}

/** Read the actual polygon, not the Place marker or map viewport. */
function llama_research_resource_map_candidates(PDO $db,int $placeId): array
{
    $place=admin_place_get($db,$placeId);
    if (!$place) throw new InvalidArgumentException('Place unavailable.');
    $rings=[];
    $stmt=$db->prepare('SELECT ST_AsGeoJSON(geometry,7) AS shape FROM place_map_features
        WHERE place_id=? AND feature_type="place_boundary" AND geometry_type="polygon" AND is_active=1');
    $stmt->execute([$placeId]);
    $invalidBoundary=false;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $shape=json_decode((string)$row['shape'],true);
        if (!is_array($shape)) { $invalidBoundary=true; continue; }
        try {
            $normalized=llama_place_map_feature_validate_polygon($shape);
            $rings[]=$normalized['coordinates'][0];
        } catch (InvalidArgumentException $e) { $invalidBoundary=true; }
    }
    $bounds=llama_research_resource_near_bounds($place,$rings);
    if ($bounds===null) return ['rows'=>[],'complete'=>false,'place_name'=>(string)$place['name']];
    $access=llama_resource_access_ready($db) ? 'r.access_policy' : '"unknown" AS access_policy';
    $stmt=$db->prepare('SELECT r.id,r.name,r.resource_type,r.marker_service_type,r.latitude,r.longitude,
        r.parent_place_id,r.source_provider,r.source_external_id,r.verified_at,r.is_active,'.$access.',
        s.service_type,s.is_active AS service_active,
        EXISTS(SELECT 1 FROM place_map_features f WHERE f.place_id=? AND f.feature_type="place_boundary"
            AND f.geometry_type="polygon" AND f.is_active=1
            AND ST_Contains(f.geometry,ST_GeomFromText(CONCAT("POINT(",r.longitude," ",r.latitude,")"),ST_SRID(f.geometry)))) AS inside_place,
        EXISTS(SELECT 1 FROM place_map_features f JOIN places p ON p.id=f.place_id
            WHERE f.place_id<>? AND p.status IN ("active","featured") AND f.feature_type="place_boundary"
            AND f.geometry_type="polygon" AND f.is_active=1
            AND ST_Intersects(f.geometry,ST_GeomFromText(CONCAT("POINT(",r.longitude," ",r.latitude,")"),ST_SRID(f.geometry)))) AS other_place
        FROM resources r JOIN resource_services s ON s.resource_id=r.id
        WHERE r.parent_place_id IS NULL AND r.latitude BETWEEN ? AND ? AND r.longitude BETWEEN ? AND ?
        ORDER BY r.id,s.service_type LIMIT 1001');
    $stmt->execute([$placeId,$placeId,...$bounds]);
    $rows=$stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $activePlace=in_array($place['status']??'',['active','featured'],true);
    foreach ($rows as &$row) {
        $row['inside_place']=0;
        if (!$activePlace || $invalidBoundary) continue;
        foreach ($rings as $ring) {
            if (llama_research_resource_strict_interior($ring,(float)$row['latitude'],(float)$row['longitude'])) {
                $row['inside_place']=1; break;
            }
        }
    }
    unset($row);
    return ['rows'=>array_slice($rows,0,1000),'complete'=>count($rows)<=1000 && !$invalidBoundary,'place_name'=>(string)$place['name']];
}

/** Interior + exact active service + generic imported identity are required.
 * Named businesses, explicit public/restricted access, archived or verified
 * records and overlapping Place boundaries remain review candidates. */
function llama_research_resource_match_decision(array $row,array $candidate): string
{
    if (($row['service_type']??'')!==$candidate['service'] || $candidate['service']==='other') return 'unrelated';
    if (empty($row['inside_place']) || !empty($row['other_place']) || empty($row['is_active'])
        || empty($row['service_active']) || !empty($row['parent_place_id'])
        || ($row['source_provider']??'')!=='OpenStreetMap' || !empty($row['verified_at'])
        || !in_array($row['access_policy']??'unknown',['unknown','registered_guests','',null],true)
        || !llama_research_resource_generic_name((string)$row['name'],$candidate['service'],(string)$row['source_external_id'])) return 'review';
    return 'link';
}

function llama_research_resource_match_findings(array $findings,array $map): array
{
    foreach ($findings as &$item) {
        $item['mapped_matches']=[];
        $item['map_scan_complete']=$map['complete'];
        foreach ($map['rows'] as $row) {
            $decision=llama_research_resource_match_decision($row,$item);
            if ($decision==='unrelated') continue;
            $item['mapped_matches'][(string)$row['id']]=['id'=>(int)$row['id'],'name'=>$row['name'],
                'latitude'=>(string)$row['latitude'],'longitude'=>(string)$row['longitude'],
                'decision'=>$decision,'source_external_id'=>$row['source_external_id']];
        }
    }
    unset($item);
    return $findings;
}

/** Locked, narrow ownership/name write. Do not call the full Resource editor
 * (it replaces service rows); preserve the original Resource ID and data. */
function llama_research_resource_link_mapped(PDO $db,int $placeId,int $actor,array $row,string $placeName,array $candidate): ?int
{
    if (!$db->inTransaction()) throw new LogicException('Place reconciliation must be locked.');
    $access=llama_resource_access_ready($db) ? 'access_policy' : '"unknown" AS access_policy';
    $stmt=$db->prepare('SELECT id,name,parent_place_id,latitude,longitude,source_provider,source_external_id,verified_at,is_active,'.$access.' FROM resources WHERE id=? FOR UPDATE');
    $stmt->execute([(int)$row['id']]);
    $current=$stmt->fetch(PDO::FETCH_ASSOC);
    if (!$current || !empty($current['parent_place_id']) || empty($current['is_active'])
        || !empty($current['verified_at']) || $current['source_provider']!=='OpenStreetMap'
        || $current['name']!==$row['name'] || $current['source_external_id']!==$row['source_external_id']
        || (string)$current['latitude']!==(string)$row['latitude'] || (string)$current['longitude']!==(string)$row['longitude']) return null;
    if (!in_array($current['access_policy']??'unknown',['unknown','registered_guests','',null],true)) return null;
    $service=$db->prepare('SELECT id FROM resource_services WHERE resource_id=? AND service_type=? AND is_active=1 FOR UPDATE');
    $service->execute([$current['id'],$candidate['service']]);
    if (!$service->fetchColumn()) return null;
    $label=llama_resource_service_types()[$candidate['service']];
    $base=mb_substr($placeName,0,110).' - '.$label;
    $check=$db->prepare('SELECT id FROM resources WHERE id<>? AND (slug=? OR (parent_place_id=? AND name=?)) LIMIT 1');
    for ($i=1;$i<=1000;$i++) {
        $name=$base.($i===1?'':' '.$i);
        $slug='facility-'.$placeId.'-'.llama_resource_slug($name);
        if (strlen($slug)>190) return null;
        $check->execute([$current['id'],$slug,$placeId,$name]);
        if (!$check->fetchColumn()) break;
    }
    if ($i>1000) return null;
    $write=$db->prepare('UPDATE resources SET parent_place_id=?,name=?,slug=?,updated_by=?
        WHERE id=? AND parent_place_id IS NULL AND is_active=1');
    $write->execute([$placeId,$name,$slug,$actor,$current['id']]);
    if ($write->rowCount()!==1) return null;
    return (int)$current['id'];
}
