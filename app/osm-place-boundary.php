<?php
declare(strict_types=1);
require_once __DIR__.'/place-map-features.php';
require_once __DIR__.'/research-scout-resource-matching.php';

/** Compare names without treating a different campground as an alias.
 * Only the explicit OSM name/official_name/alt_name tags are evidence. */
function llama_osm_boundary_name(string $name): string {
    return preg_replace('/[^\p{L}\p{N}]+/u','',mb_strtolower(trim($name))) ?? '';
}
function llama_osm_boundary_points(array $points): ?array {
    $out=[];
    foreach ($points as $point) {
        if (!is_array($point) || !is_numeric($point['lon'] ?? null) || !is_numeric($point['lat'] ?? null)) return null;
        $x=round((float)$point['lon'],7);$y=round((float)$point['lat'],7);
        if (!is_finite($x)||!is_finite($y)||abs($x)>180||abs($y)>90) return null;
        $out[]=[$x,$y];
    }
    return count($out)>=2?$out:null;
}
/** Assemble one exact ring. Never remove inner rings or disconnected outer
 * rings, invent closing segments, simplify vertices, or substitute a box. */
function llama_osm_boundary_ring(array $element): ?array {
    if (($element['type'] ?? '')==='way') {
        $ring=llama_osm_boundary_points($element['geometry'] ?? []);
    } elseif (($element['type'] ?? '')==='relation') {
        if (($element['tags']['type'] ?? '')!=='multipolygon') return null;
        $parts=[];
        foreach ($element['members'] ?? [] as $member) {
            if (($member['type'] ?? '')!=='way' || ($member['role'] ?? '')!=='outer') return null;
            $part=llama_osm_boundary_points($member['geometry'] ?? []);
            if ($part===null) return null;
            $parts[]=$part;
        }
        if (!$parts) return null;
        $ring=array_shift($parts);
        while ($parts) {
            if ($ring[0]===end($ring)) return null; // separate outer polygons
            $tail=end($ring);$matches=[];
            foreach ($parts as $i=>$part) {
                if ($part[0]===$tail) $matches[]=[$i,false];
                elseif (end($part)===$tail) $matches[]=[$i,true];
            }
            if (count($matches)!==1) return null;
            [$i,$reverse]=$matches[0];
            $part=$reverse?array_reverse($parts[$i]):$parts[$i];
            $ring=array_merge($ring,array_slice($part,1));unset($parts[$i]);
            if (count($ring)>500) return null;
        }
    } else return null;
    if (!$ring || count($ring)<4 || count($ring)>500 || $ring[0]!==end($ring)) return null;
    // Reject repeated vertices, zero-area or self-intersecting polygons.
    $open=array_slice($ring,0,-1);
    if (count(array_unique(array_map(static fn($p)=>implode(',',$p),$open)))!==count($open)) return null;
    $area=0.0;$n=count($open);$origin=$open[0];
    for ($i=0;$i<$n;$i++) {
        $a=$ring[$i];$b=$ring[$i+1];
        $area+=($a[0]-$origin[0])*($b[1]-$origin[1])-($b[0]-$origin[0])*($a[1]-$origin[1]);
    }
    if (abs($area)<1e-14 || max(array_column($ring,0))-min(array_column($ring,0))>1 || max(array_column($ring,1))-min(array_column($ring,1))>1) return null;
    $cross=static fn($a,$b,$c)=>($b[0]-$a[0])*($c[1]-$a[1])-($b[1]-$a[1])*($c[0]-$a[0]);
    for ($i=0;$i<$n;$i++) for ($j=$i+2;$j<$n;$j++) {
        if ($i===0 && $j===$n-1) continue;
        [$a,$b,$c,$d]=[$ring[$i],$ring[$i+1],$ring[$j],$ring[$j+1]];
        if (max($a[0],$b[0])<min($c[0],$d[0]) || max($c[0],$d[0])<min($a[0],$b[0])
            || max($a[1],$b[1])<min($c[1],$d[1]) || max($c[1],$d[1])<min($a[1],$b[1])) continue;
        if ($cross($a,$b,$c)*$cross($a,$b,$d)<=0 && $cross($c,$d,$a)*$cross($c,$d,$b)<=0) return null;
    }
    return $ring;
}
function llama_osm_boundary_match(array $place,array $response): array {
    if (isset($response['remark']) || !is_array($response['elements'] ?? null)) return ['state'=>'unavailable'];
    $name=llama_osm_boundary_name((string)$place['name']);
    if ($name==='') return ['state'=>'manual_required'];
    $matching=[];
    foreach ($response['elements'] as $element) {
        $tags=$element['tags'] ?? [];
        if (!in_array($tags['tourism'] ?? '',['camp_site','caravan_site'],true)) continue;
        $aliases=[];
        foreach (['name','official_name','alt_name'] as $key) foreach (explode(';',(string)($tags[$key] ?? '')) as $alias) $aliases[]=llama_osm_boundary_name($alias);
        if (!in_array($name,$aliases,true)) continue;
        $id=(string)($element['id'] ?? '');$type=$element['type'] ?? '';
        if (!in_array($type,['way','relation'],true)||!preg_match('/^[1-9][0-9]{0,19}$/D',$id)) continue;
        $identity=$type.'/'.$id;
        if (isset($matching[$identity])) continue;
        $ring=llama_osm_boundary_ring($element);
        // A same-name unsupported shape makes auto-selection unsafe.
        if (!$ring) return ['state'=>'manual_required'];
        if (!llama_research_resource_strict_interior($ring,(float)$place['latitude'],(float)$place['longitude'])) continue;
        $matching[$identity]=['state'=>'matched','identity'=>$identity,'geometry'=>llama_place_map_feature_validate_polygon(['type'=>'Polygon','coordinates'=>[$ring]])];
    }
    if (count($matching)!==1) return ['state'=>count($matching)>1?'ambiguous':'manual_required'];
    return reset($matching);
}
/** One bounded OSM query, no geocoder credits. Uses the existing HTTP helper. */
function llama_osm_boundary_lookup(array $place): ?array {
    require_once __DIR__.'/location-engine.php';
    $lat=number_format((float)$place['latitude'],7,'.','');$lon=number_format((float)$place['longitude'],7,'.','');
    $query='[out:json][timeout:8];(way(around:3000,'.$lat.','.$lon.')["tourism"~"^(camp_site|caravan_site)$"];'
        .'relation(around:3000,'.$lat.','.$lon.')["tourism"~"^(camp_site|caravan_site)$"];);out geom;';
    return location_lookup_json('https://overpass-api.de/api/interpreter?'.http_build_query(['data'=>$query]),[],12);
}
/** New-import hook only. The caller must have committed its Place import.
 * Lock the Place, recheck coordinates and existing geometry before writing.
 * A failed OSM lookup never rolls back the already imported Place. */
function llama_osm_boundary_after_import(PDO $db,int $placeId,int $actor,bool $created,?callable $lookup=null): array {
    if (!$created) return ['state'=>'existing_place'];
    if ($db->inTransaction()) throw new LogicException('Boundary lookup requires a committed Place.');
    try {
        $q=$db->prepare('SELECT id,name,type,latitude,longitude,status FROM places WHERE id=?');
        $q->execute([$placeId]);$place=$q->fetch(PDO::FETCH_ASSOC);
        if (!$place || !in_array($place['type'],['developed-campground','rv-park-resort','dispersed-camping','camping-area'],true)
            || !in_array($place['status'],['active','featured'],true)
            || !llama_resource_coordinates_valid($place['latitude'],$place['longitude'])) return ['state'=>'not_applicable'];
        $existing=$db->prepare("SELECT id FROM place_map_features WHERE place_id=? AND feature_type='place_boundary' AND is_active=1 LIMIT 1");
        $existing->execute([$placeId]);if ($existing->fetchColumn()!==false) return ['state'=>'existing_boundary'];
        if ($lookup===null && defined('LLAMA_OSM_PLACE_LOOKUP_OFFLINE') && LLAMA_OSM_PLACE_LOOKUP_OFFLINE) return ['state'=>'unavailable'];
        $response=($lookup??'llama_osm_boundary_lookup')($place);
        if (!is_array($response)) return ['state'=>'unavailable'];
        $match=llama_osm_boundary_match($place,$response);
        if ($match['state']!=='matched') return $match;
        $db->beginTransaction();
        $locked=$db->prepare('SELECT id,name,type,latitude,longitude,status FROM places WHERE id=? FOR UPDATE');
        $locked->execute([$placeId]);if ($locked->fetch(PDO::FETCH_ASSOC)!==$place) { $db->rollBack();return ['state'=>'place_changed']; }
        $existing->execute([$placeId]);if ($existing->fetchColumn()!==false) { $db->rollBack();return ['state'=>'existing_boundary']; }
        $source=['provider'=>'OpenStreetMap','identity'=>$match['identity'],'url'=>'https://www.openstreetmap.org/'.$match['identity']];
        $id=llama_place_map_feature_save($db,$placeId,$actor,'place_boundary',(string)mb_substr($place['name'],0,120),$match['geometry'],0,'manual',null,['osm_source'=>$source]);
        admin_users_audit($db,$actor,null,'place.osm_boundary_imported','Imported mapped campground outline from OpenStreetMap; not a surveyed property line.',
            ['place_id'=>$placeId,'feature_id'=>$id,'source'=>$source]);
        $db->commit();
        return ['state'=>'imported','feature_id'=>$id,'source'=>$source];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        if (function_exists('llama_log_caught_exception')) llama_log_caught_exception($e,'place.osm_boundary_import',['place_id'=>$placeId]);
        return ['state'=>'unavailable'];
    }
}

/** Short status for the existing import results, not a new tool. */
function llama_osm_boundary_message(array $result): string {
    return match($result['state'] ?? '') {
        'imported'=>'Campground boundary imported from OpenStreetMap.',
        'existing_boundary'=>'Existing boundary preserved.',
        'manual_required','ambiguous','place_changed'=>'No unambiguous supported OSM boundary; draw it manually if needed.',
        'unavailable'=>'OSM boundary lookup unavailable; Place saved.',
        default=>'',
    };
}
