<?php
declare(strict_types=1);
require_once __DIR__.'/place-map-features.php';
require_once __DIR__.'/research-scout-resource-matching.php';
require_once __DIR__.'/osm-campground-catalog.php';
require_once __DIR__.'/osm-boundary-baselines.php';
require_once __DIR__.'/campground-boundary-fallback.php';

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
    if (isset($element['catalog_geometry'])) {
        $geometry=$element['catalog_geometry'];
        $polygons=match($geometry['type']??'') {
            'Polygon'=>[$geometry['coordinates']??[]],
            'MultiPolygon'=>$geometry['coordinates']??[],
            default=>[],
        };
        if (count($polygons)!==1 || count($polygons[0])!==1) return null;
        $ring=llama_osm_boundary_points(array_map(static fn($p)=>['lon'=>$p[0],'lat'=>$p[1]],$polygons[0][0]));
    } elseif (($element['type'] ?? '')==='way') {
        $ring=llama_osm_boundary_points($element['geometry'] ?? []);
    } elseif (($element['type'] ?? '')==='relation') {
        // Campgrounds can be mapped as boundary relations as well as multipolygons.
        // Both must pass the same single-outer-ring and topology checks below.
        if (!in_array($element['tags']['type'] ?? '', ['multipolygon','boundary'], true)) return null;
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
/** Site locations belong to the imported campground and are independent
 * of the agency's entrance/representative Place point. */
function llama_osm_boundary_site_points(PDO $db,int $placeId): array {
    try {
        $q=$db->prepare('SELECT DISTINCT latitude,longitude FROM place_campsites
            WHERE place_id=? AND is_active=1 AND latitude IS NOT NULL AND longitude IS NOT NULL
            ORDER BY latitude,longitude LIMIT 5001');
        $q->execute([$placeId]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows)>5000) throw new RuntimeException('Too many Site coordinates for safe automatic matching.');
        return array_values(array_filter($rows,static fn($p)=>llama_resource_coordinates_valid($p['latitude'],$p['longitude'])));
    } catch (PDOException $e) {
        // Older partial installations may not yet have Site coordinate storage.
        if (!in_array($e->getCode(),['42S02','42S22'],true)) throw $e;
        return [];
    }
}
function llama_osm_boundary_base_name(string $name): string {
    $name=trim(mb_strtolower($name));
    $name=preg_replace('/\s+(?:campground|camp ground|campsite|camp site|rv park|caravan park)$/u','',$name) ?? $name;
    return llama_osm_boundary_name($name);
}
/** RIDB appends postal state codes in parentheses to distinguish facilities
 * nationally. Compare these as geographic qualifiers, not campground names.
 * Never remove arbitrary parenthetical words or match conflicting states. */
function llama_osm_boundary_state_qualifier(string $name): array {
    if (preg_match('/\s+\((AL|AK|AZ|AR|CA|CO|CT|DE|DC|FL|GA|HI|ID|IL|IN|IA|KS|KY|LA|ME|MD|MA|MI|MN|MS|MO|MT|NE|NV|NH|NJ|NM|NY|NC|ND|OH|OK|OR|PA|RI|SC|SD|TN|TX|UT|VT|VA|WA|WV|WI|WY)\)\s*$/iD',$name,$m,PREG_OFFSET_CAPTURE)===1)
        return [trim(substr($name,0,$m[0][1])),strtoupper($m[1][0])];
    return [$name,null];
}
/** RIDB can publish one facility whose independently mapped campground loops
 * have separate outlines. Require a shared campground name, explicit loop
 * suffixes, distinct Site evidence and high coverage by their union. */
function llama_osm_boundary_loop_match(array $place,array $response): ?array {
    [$stem,$state]=llama_osm_boundary_state_qualifier((string)$place['name']);
    $base=llama_osm_boundary_base_name($stem);
    $sites=$place['site_points']??[];
    if (mb_strlen($base)<4 || count($sites)<4) return null;
    $candidates=[];$seen=[];$covered=[];$names=[];$unsupported=false;$found=false;
    foreach ($response['elements'] as $element) {
        $tags=$element['tags']??[];
        if (!in_array($tags['tourism']??'',['camp_site','caravan_site'],true)) continue;
        $type=$element['type']??'';$id=(string)($element['id']??'');
        if (!in_array($type,['way','relation'],true)||!preg_match('/^[1-9][0-9]{0,19}$/D',$id)) continue;
        $identity=$type.'/'.$id;
        if (isset($seen[$identity])) continue;
        $seen[$identity]=true;$loop=null;$label='';
        foreach (['name','official_name','alt_name'] as $key) foreach (explode(';',(string)($tags[$key]??'')) as $alias) {
            [$alias,$aliasState]=llama_osm_boundary_state_qualifier(trim($alias));
            if ($state!==null && $aliasState!==null && $state!==$aliasState) continue;
            if (!preg_match('/^(.+?)\s+loop$/iu',$alias,$m)) continue;
            // Only a separated suffix may identify a loop; a longer
            // unrelated campground name with the same prefix is not enough.
            $parts=preg_split('/[\s\p{Pd}]+/u',trim($m[1]),-1,PREG_SPLIT_NO_EMPTY);
            for ($i=1;$i<count($parts);$i++) {
                if (llama_osm_boundary_base_name(implode(' ',array_slice($parts,0,$i)))!==$base) continue;
                $loop=llama_osm_boundary_name(implode(' ',array_slice($parts,$i)));
                $label=$alias;break 2;
            }
        }
        if ($loop===null||$loop==='') continue;
        $found=true;
        $ring=llama_osm_boundary_ring($element);
        if (!$ring) {$unsupported=true;continue;}
        $inside=[];
        foreach ($sites as $i=>$site) if (llama_research_resource_strict_interior($ring,(float)$site['latitude'],(float)$site['longitude'])) $inside[$i]=true;
        if (count($inside)<2) continue;
        if (isset($names[$loop])||array_intersect_key($covered,$inside)) return ['state'=>'ambiguous','reason'=>'multiple_matches'];
        $names[$loop]=true;$covered+=$inside;
        $geometry=llama_place_map_feature_validate_polygon(['type'=>'Polygon','coordinates'=>[$ring]]);
        $candidates[]=['identity'=>$identity,'geometry'=>$geometry,'label'=>$label,'site_matches'=>count($inside),
            'catalog_snapshot_date'=>$element['catalog_snapshot_date']??null,
            'source_record'=>llama_osm_boundary_source_record($element,$geometry)];
    }
    if (!$found) return null;
    if ($unsupported) return ['state'=>'manual_required','reason'=>'unsupported_geometry'];
    if (count($candidates)<2 || count($covered)<ceil(count($sites)*0.9)) return ['state'=>'manual_required','reason'=>'site_conflict'];
    return ['state'=>'matched','match_method'=>'named_loop_group','parts'=>$candidates,'site_matches'=>count($covered),'site_count'=>count($sites)];
}

function llama_osm_boundary_match(array $place,array $response): array {
    if (isset($response['remark']) || !is_array($response['elements'] ?? null)) return ['state'=>'unavailable'];
    $name=llama_osm_boundary_name((string)$place['name']);
    $base=llama_osm_boundary_base_name((string)$place['name']);
    if ($name==='') return ['state'=>'manual_required','reason'=>'missing_name'];
    $sites=$place['site_points'] ?? [];
    $matching=[];$unsupported=false;$unsupportedIdentity=null;$namedCandidates=0;$siteConflicts=0;
    foreach ($response['elements'] as $element) {
        $tags=$element['tags'] ?? [];
        if (!in_array($tags['tourism'] ?? '',['camp_site','caravan_site'],true)) continue;
        $named=false;$qualified=false;
        [$placeStem,$placeState]=llama_osm_boundary_state_qualifier((string)$place['name']);
        foreach (['name','official_name','alt_name'] as $key) foreach (explode(';',(string)($tags[$key] ?? '')) as $alias) {
            if (llama_osm_boundary_name($alias)===$name || (mb_strlen($base)>=4 && llama_osm_boundary_base_name($alias)===$base)) $named=true;
            [$aliasStem,$aliasState]=llama_osm_boundary_state_qualifier($alias);
            if (($placeState!==null || $aliasState!==null) && !($placeState!==null && $aliasState!==null && $placeState!==$aliasState)) {
                $stem=llama_osm_boundary_base_name($placeStem);
                if (mb_strlen($stem)>=4 && $stem===llama_osm_boundary_base_name($aliasStem)) $qualified=true;
            }
        }
        if (!$named && !$qualified) continue;
        ++$namedCandidates;
        $id=(string)($element['id'] ?? '');$type=$element['type'] ?? '';
        if (!in_array($type,['way','relation'],true)||!preg_match('/^[1-9][0-9]{0,19}$/D',$id)) continue;
        $identity=$type.'/'.$id;
        if (isset($matching[$identity])) continue;
        $ring=llama_osm_boundary_ring($element);
        if (!$ring) {$unsupported=true;$unsupportedIdentity=$identity;continue;}
        $inside=0;
        foreach ($sites as $site) if (llama_research_resource_strict_interior($ring,(float)$site['latitude'],(float)$site['longitude'])) ++$inside;
        // A Place marker can be at an entrance or miles away. Site evidence,
        // when present, takes precedence. Without sites, a unique named
        // polygon returned by the geographically bounded lookup is sufficient.
        if ($sites && $inside<=count($sites)/2) {++$siteConflicts;continue;}
        // A relaxed state-suffix match still requires geographic evidence.
        if (!$named && !$sites && (!llama_resource_coordinates_valid($place['latitude']??null,$place['longitude']??null)
            || !llama_research_resource_strict_interior($ring,(float)$place['latitude'],(float)$place['longitude']))) {++$siteConflicts;continue;}
        $matching[$identity]=['state'=>'matched','identity'=>$identity,'geometry'=>llama_place_map_feature_validate_polygon(['type'=>'Polygon','coordinates'=>[$ring]]),
            'match_method'=>$named?'name':'state_qualified_name','site_matches'=>$inside,'site_count'=>count($sites),'catalog_snapshot_date'=>$element['catalog_snapshot_date']??null,
            'source_record'=>llama_osm_boundary_source_record($element,['type'=>'Polygon','coordinates'=>[$ring]])];
    }
    if (count($matching)>1) return ['state'=>'ambiguous','reason'=>'multiple_matches'];
    if ($unsupported) {
        $failure=['state'=>'manual_required','reason'=>'unsupported_geometry'];
        // Only a single identifiable named object is eligible for a catalog
        // recheck. Never use this to bypass ambiguity or a Site conflict.
        if ($namedCandidates===1 && $unsupportedIdentity!==null && !$matching) $failure['recheck_identity']=$unsupportedIdentity;
        return $failure;
    }
    if (!$matching) {
        $loops=llama_osm_boundary_loop_match($place,$response);
        if ($loops!==null) return $loops;
        return ['state'=>'manual_required','reason'=>$siteConflicts?'site_conflict':($namedCandidates?'unsupported_geometry':'no_named_outline')];
    }
    return reset($matching);
}
/** Only use an unnamed mapped campground as a live fallback when distinct
 * saved Sites provide strong evidence. No name guessing, no alternate named
 * property, no unsupported shape in the candidate set. */
function llama_osm_boundary_unnamed_site_match(array $place,array $response): array {
    $missing=['state'=>'manual_required','reason'=>'no_named_outline'];
    if (!llama_osm_boundary_response_usable($response)) return $missing;
    $sites=[];
    foreach ($place['site_points']??[] as $site) {
        if (!llama_resource_coordinates_valid($site['latitude']??null,$site['longitude']??null)) continue;
        $lat=round((float)$site['latitude'],7);$lon=round((float)$site['longitude'],7);
        $sites[sprintf('%.7F,%.7F',$lat,$lon)]=[$lat,$lon];
    }
    // Repeated pins and missing coordinates do not count as independent Sites.
    if (count($sites)<3||count($sites)>5000) return $missing;
    // Require some spatial spread; three slightly different copies of a pin
    // at the same entrance are not meaningful campground coverage.
    $lats=array_column($sites,0);$lons=array_column($sites,1);
    if (hypot((max($lats)-min($lats))*111195,(max($lons)-min($lons))*111195*cos(deg2rad(reset($lats))))<30) return $missing;
    if (count($response['elements'])>100) return $missing;
    $matching=[];$seen=[];
    foreach ($response['elements'] as $element) {
        if (!in_array($element['tags']['tourism']??'',['camp_site','caravan_site'],true)) continue;
        $type=$element['type']??'';$id=(string)($element['id']??'');
        if (!in_array($type,['way','relation'],true)||!preg_match('/^[1-9][0-9]{0,18}$/D',$id)) continue;
        $identity=$type.'/'.$id;
        if (isset($seen[$identity])) continue;
        $seen[$identity]=true;
        $ring=llama_osm_boundary_ring($element);
        // An unsupported campground outline may overlap the candidate. Do
        // not discard it and declare the remaining polygon unambiguous.
        if ($ring===null) return $missing;
        $inside=0;
        foreach ($sites as [$lat,$lon]) if (llama_research_resource_strict_interior($ring,$lat,$lon)) ++$inside;
        if ($inside===0) continue;
        // Any other mapped campground containing even one Site prevents an
        // unnamed fallback; named but different campgrounds never qualify.
        if ($inside!==count($sites)) return $missing;
        foreach (['name','official_name','alt_name','short_name','loc_name','brand'] as $key)
            if (trim((string)($element['tags'][$key]??''))!=='') return $missing;
        $geometry=llama_place_map_feature_validate_polygon(['type'=>'Polygon','coordinates'=>[$ring]]);
        $matching[$identity]=['state'=>'matched','identity'=>$identity,'geometry'=>$geometry,
            'site_matches'=>$inside,'site_count'=>count($sites),'catalog_snapshot_date'=>null,
            'source_record'=>llama_osm_boundary_source_record($element,$geometry),'match_method'=>'unnamed_site_cluster'];
        if (count($matching)>1) return ['state'=>'ambiguous','reason'=>'multiple_matches'];
    }
    return $matching?reset($matching):$missing;
}

/** Search the existing local radius around the agency point and the median
 * Site point. A bad agency pin must not constrain the Site-based search. */
function llama_osm_boundary_centers(array $place): array {
    $centers=[];
    // PDO returns DECIMAL coordinates as strings; all boundary providers need numbers.
    if (llama_resource_coordinates_valid($place['latitude'],$place['longitude'])) $centers[]=[(float)$place['latitude'],(float)$place['longitude']];
    $sites=$place['site_points'] ?? [];
    if ($sites) {
        $lat=array_map('floatval',array_column($sites,'latitude'));sort($lat,SORT_NUMERIC);
        $lon=array_map('floatval',array_column($sites,'longitude'));sort($lon,SORT_NUMERIC);
        $mid=(int)floor(count($sites)/2);$centers[]=[$lat[$mid],$lon[$mid]];
    }
    return $centers;
}
function llama_osm_boundary_query(array $place): string {
    $parts=[];
    foreach (llama_osm_boundary_centers($place) as [$lat,$lon]) {
        $around='around:3000,'.number_format((float)$lat,7,'.','').','.number_format((float)$lon,7,'.','');
        foreach (['way','relation'] as $type) $parts[]=$type.'('.$around.')["tourism"~"^(camp_site|caravan_site)$"];';
    }
    return '[out:json][timeout:8];('.implode('',array_unique($parts)).');out geom;';
}
/** A usable empty response is authoritative for this lookup; only transport
 * failures or incomplete/malformed responses qualify for one failover attempt. */
function llama_osm_boundary_response_usable(?array $response): bool {
    return $response!==null && !isset($response['remark']) && is_array($response['elements'] ?? null)
        && array_is_list($response['elements']);
}
/** Keep safe diagnostics without leaking URLs, query coordinates or raw server bodies. */
function llama_osm_boundary_http_result(int $errno,int $status,$body): array {
    if ($errno!==0) return ['response'=>null,'detail'=>match($errno) {
        5,6=>'DNS lookup failed',
        7=>'connection refused or unreachable',
        28=>'connection/request timed out',
        35,51,58,60,77,83,90,91=>'TLS/certificate error (cURL '.$errno.')',
        default=>'connection error (cURL '.$errno.')',
    }];
    if ($status<200 || $status>=300) return ['response'=>null,'detail'=>'HTTP '.$status];
    if (!is_string($body) || $body==='') return ['response'=>null,'detail'=>'empty HTTP response'];
    $response=json_decode($body,true);
    if (!is_array($response)) return ['response'=>null,'detail'=>'invalid JSON (HTTP '.$status.')'];
    if (isset($response['remark'])) {
        $remark=is_string($response['remark'])?strtolower($response['remark']):'';
        return ['response'=>null,'detail'=>str_contains($remark,'timed out') || str_contains($remark,'timeout')?'Overpass query timed out':'Overpass returned an incomplete result'];
    }
    if (!llama_osm_boundary_response_usable($response)) return ['response'=>null,'detail'=>'missing or invalid elements'];
    return ['response'=>$response,'detail'=>'OK'];
}
/** Overpass recommends form-encoded POST. Keep TLS verification enabled;
 * do not redirect a POST containing coordinates to an unconfigured host. */
function llama_osm_boundary_http(string $endpoint,string $query,int $timeout): array {
    if (!function_exists('curl_init')) return ['response'=>null,'detail'=>'PHP cURL is unavailable'];
    $curl=curl_init($endpoint);
    if ($curl===false) return ['response'=>null,'detail'=>'could not initialize cURL'];
    curl_setopt_array($curl,[
        CURLOPT_POST=>true,
        CURLOPT_POSTFIELDS=>$query,
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_CONNECTTIMEOUT=>5,
        CURLOPT_TIMEOUT=>$timeout,
        CURLOPT_ENCODING=>'',
        CURLOPT_HTTPHEADER=>['Accept: application/json','Content-Type: application/x-www-form-urlencoded','User-Agent: LlamaScout/1.0 (https://llamascout.com)'],
    ]);
    $body=curl_exec($curl);
    $errno=curl_errno($curl);
    $status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    return llama_osm_boundary_http_result($errno,$status,$body);
}
/** Regional provider explicitly permits commercial use. Keep the worldwide
 * service for locations outside our current US coverage, and as a failover. */
function llama_osm_boundary_endpoints(array $place): array {
    $global='https://overpass.private.coffee/api/interpreter';
    $points=$place['site_points']??[];
    $points[]=$place;
    foreach ($points as $point) {
        if (!llama_resource_coordinates_valid($point['latitude']??null,$point['longitude']??null)) continue;
        $lat=(float)$point['latitude'];$lon=(float)$point['longitude'];
        // Contiguous US, Alaska (including western Aleutians), and Hawaii.
        if (($lat>=24 && $lat<=50 && $lon>=-125 && $lon<=-66)
            || ($lat>=51 && $lat<=72 && ($lon<=-129 || $lon>=172))
            || ($lat>=18 && $lat<=29 && $lon>=-179 && $lon<=-154)) {
            return ['https://ovp.dresel.systems/api-na/interpreter',$global];
        }
    }
    return [$global];
}
function llama_osm_boundary_lookup(array $place,?callable $fetch=null,?array &$diagnostics=null,?string $queryOverride=null): ?array {
    $fetch=$fetch??'llama_osm_boundary_http';
    $diagnostics=[];
    $query=http_build_query(['data'=>$queryOverride??llama_osm_boundary_query($place)],'','&',PHP_QUERY_RFC3986);
    foreach (llama_osm_boundary_endpoints($place) as $endpoint) {
        $result=$fetch($endpoint,$query,12);
        $response=$result['response']??null;
        if (llama_osm_boundary_response_usable($response)) return $response;
        $diagnostics[]=parse_url($endpoint,PHP_URL_HOST).': '.($result['detail']??'incomplete response');
    }
    return null;
}
/** New-import hook only. The caller must have committed its Place import.
 * Lock the Place, recheck coordinates and existing geometry before writing.
 * A failed OSM lookup never rolls back the already imported Place. */
function llama_osm_boundary_after_import(PDO $db,int $placeId,int $actor,bool $created,?callable $lookup=null): array {
    if (!$created) return ['state'=>'existing_place'];
    if ($lookup===null) {
        try {
            $q=$db->prepare('SELECT type FROM places WHERE id=?');$q->execute([$placeId]);
            if ($q->fetchColumn()==='dispersed-camping') {
                require_once __DIR__.'/place-road-import.php';
                return llama_road_import_missing($db,$placeId,$actor);
            }
        } catch (Throwable $e) {
            if (function_exists('llama_log_caught_exception')) llama_log_caught_exception($e,'place.road.after_import',['place_id'=>$placeId]);
            return ['state'=>'road_unavailable'];
        }
    }
    return llama_osm_boundary_import_missing($db,$placeId,$actor,$lookup);
}

/** A local snapshot can contain an unsupported/stale representation of a
 * named object that is valid in current OSM. Require a complete live lookup
 * and the exact same object to pass every ordinary matching check. */
function llama_osm_boundary_recheck_catalog(array $target,array $local,?callable $lookup=null): array {
    $identity=$local['recheck_identity']??null;
    if (($local['reason']??'')!=='unsupported_geometry' || !is_string($identity)) return $local;
    if ($lookup===null && defined('LLAMA_OSM_PLACE_LOOKUP_OFFLINE') && LLAMA_OSM_PLACE_LOOKUP_OFFLINE) {
        $local['recheck_status']='offline';return $local;
    }
    $diagnostics=[];
    $response=$lookup===null?llama_osm_boundary_lookup($target,null,$diagnostics):$lookup($target);
    if (!is_array($response)||!llama_osm_boundary_response_usable($response)) {
        $local['recheck_status']='unavailable';$local['diagnostics']=$diagnostics;return $local;
    }
    $live=llama_osm_boundary_match($target,$response);
    if (($live['state']??'')==='matched' && ($live['identity']??null)===$identity) return $live;
    $local['recheck_status']=($live['reason']??'')==='unsupported_geometry' && ($live['recheck_identity']??null)===$identity
        ?'still_unsupported':'no_confirmed_same_object';
    return $local;
}

/** Resolve a boundary candidate without saving Place or map feature data. */
function llama_osm_boundary_resolve(PDO $db,array $target,?callable $lookup=null): array {
        $match=null;$response=null;$deadline=microtime(true)+26;
        if ($lookup===null) {
            $local=llama_osm_campground_catalog_lookup($db,llama_osm_boundary_centers($target));
            if ($local!==null) {
                $candidate=llama_osm_boundary_match($target,$local);
                // Preserve ambiguity and unsupported shapes rather than guessing
                // from another source. A missing local name can use the live API.
                if (($candidate['reason']??'')!=='no_named_outline') $match=$candidate;
            }
        }
        $lookupOrigin='state_catalog';
        if ($lookup===null && $match!==null && isset($match['recheck_identity'])) {
            $match=llama_osm_boundary_recheck_catalog($target,$match);
            if ($match['state']==='matched') $lookupOrigin='live_osm';
        }
        if ($match===null) {
            $offline=$lookup===null && defined('LLAMA_OSM_PLACE_LOOKUP_OFFLINE') && LLAMA_OSM_PLACE_LOOKUP_OFFLINE;
            $diagnostics=[];
            $response=$offline?null:($lookup===null ? llama_osm_boundary_lookup($target,null,$diagnostics) : $lookup($target));
            $lookupOrigin='live_osm';
            if (!is_array($response)) {
                // Partial historical source copies may rescue a failed lookup.
                // Never substitute a cached outline for a valid empty live response.
                // An injected lookup remains isolated for tests/explicit callers.
                $failure=['state'=>'unavailable','reason'=>$offline?'offline_config':($lookup===null?'providers_unavailable':'lookup_failed'),'diagnostics'=>$diagnostics];
                if ($lookup!==null) return $failure;
                $cached=llama_osm_boundary_baseline_lookup($db,llama_osm_boundary_centers($target));
                $candidate=$cached===null?null:llama_osm_boundary_match($target,$cached);
                $match=($candidate['state']??'')==='matched'?$candidate:$failure;
                $lookupOrigin=($match['state']==='matched')?'stored_source':'live_osm';
            } else {
                $match=llama_osm_boundary_match($target,$response);
                // Only a complete live response can establish the candidate
                // set for an unnamed match. Partial historic caches cannot.
                if (($match['reason']??'')==='no_named_outline') {
                    $match=llama_osm_boundary_unnamed_site_match($target,$response);
                }
            }
        }
        // Injected OSM fixtures and offline deployments must never contact external services.
        if ($match['state']!=='matched' && $lookup===null
            && !(defined('LLAMA_OSM_PLACE_LOOKUP_OFFLINE') && LLAMA_OSM_PLACE_LOOKUP_OFFLINE)) {
            $agency=llama_boundary_agency_lookup($target,null,$deadline);
            $match=llama_boundary_choose_fallback($target,$match,$agency,$response,static fn($p)=>llama_boundary_cpw_estimate($p,null,$deadline));
            $lookupOrigin=$match['fallback_origin']??$lookupOrigin;
        }
        return ($match['state']??'')==='matched' ? $match+['lookup_origin'=>$lookupOrigin] : $match;
}

/** Explicit editor action and new-import hook share the same no-overwrite path. */
function llama_osm_boundary_import_missing(PDO $db,int $placeId,int $actor,?callable $lookup=null,bool $allowUnlisted=false): array {
    if ($actor<1 || $placeId<1) throw new InvalidArgumentException('Authorized Place and user required.');
    require_once __DIR__.'/admin-users.php';
    if ($db->inTransaction()) throw new LogicException('Boundary lookup requires a committed Place.');
    try {
        $q=$db->prepare('SELECT id,name,type,latitude,longitude,status FROM places WHERE id=?');
        $q->execute([$placeId]);$place=$q->fetch(PDO::FETCH_ASSOC);
        if (!$place || !in_array($place['type'],['developed-campground','rv-park-resort','dispersed-camping','camping-area'],true)
            || !in_array($place['status'],$allowUnlisted ? ['active','featured','unlisted'] : ['active','featured'],true)
            ) return ['state'=>'not_applicable'];
        $existing=$db->prepare("SELECT id FROM place_map_features WHERE place_id=? AND feature_type='place_boundary' AND is_active=1 LIMIT 1");
        $existing->execute([$placeId]);if ($existing->fetchColumn()!==false) return ['state'=>'existing_boundary'];
        $sites=llama_osm_boundary_site_points($db,$placeId);
        if (!$sites && !llama_resource_coordinates_valid($place['latitude'],$place['longitude'])) return ['state'=>'not_applicable'];
        if (!llama_osm_boundary_baselines_ready($db)) return ['state'=>'unavailable','reason'=>'baseline_schema_missing'];
        $target=$place+['site_points'=>$sites];
        $match=llama_osm_boundary_resolve($db,$target,$lookup);
        if ($match['state']!=='matched') return $match;
        $lookupOrigin=$match['lookup_origin']??'live_osm';
        $db->beginTransaction();
        $locked=$db->prepare('SELECT id,name,type,latitude,longitude,status FROM places WHERE id=? FOR UPDATE');
        $locked->execute([$placeId]);if ($locked->fetch(PDO::FETCH_ASSOC)!==$place) { $db->rollBack();return ['state'=>'place_changed']; }
        $existing->execute([$placeId]);if ($existing->fetchColumn()!==false) { $db->rollBack();return ['state'=>'existing_boundary']; }
        if (llama_osm_boundary_site_points($db,$placeId)!==$sites) {$db->rollBack();return ['state'=>'place_changed'];}
        $ids=[];$sources=[];
        foreach ($match['parts']??[$match] as $part) {
            if (isset($part['boundary_source'])) {
                $source=$part['boundary_source'];
                $label=$part['label']??$place['name'];
                $id=llama_place_map_feature_save($db,$placeId,$actor,'place_boundary',(string)mb_substr($label,0,120),
                    $part['geometry'],0,'manual',null,['boundary_source'=>$source]);
                $ids[]=$id;$sources[]=$source;
                admin_users_audit($db,$actor,null,'place.campground_boundary_imported','Saved a campground outline, not a surveyed property boundary.',
                    ['place_id'=>$placeId,'feature_id'=>$id,'source'=>$source,'lookup_origin'=>$lookupOrigin]);
                continue;
            }
            $source=['provider'=>'OpenStreetMap','identity'=>$part['identity'],'url'=>'https://www.openstreetmap.org/'.$part['identity']];
            if (!empty($part['catalog_snapshot_date'])) $source['snapshot_date']=$part['catalog_snapshot_date'];
            $source['baseline_hash']=llama_osm_boundary_baseline_store($db,$part['source_record']);
            $id=llama_place_map_feature_save($db,$placeId,$actor,'place_boundary',(string)mb_substr($part['label']??$place['name'],0,120),$part['geometry'],0,'manual',null,['osm_source'=>$source]);
            $ids[]=$id;$sources[]=$source;
            admin_users_audit($db,$actor,null,'place.osm_boundary_imported','Imported mapped campground outline from OpenStreetMap; not a surveyed property line.',
                ['place_id'=>$placeId,'feature_id'=>$id,'source'=>$source,'lookup_origin'=>$lookupOrigin,'match_method'=>$match['match_method']??'name','site_matches'=>$part['site_matches'],'site_count'=>$match['site_count']]);
        }
        $db->commit();
        return ['state'=>'imported','feature_id'=>$ids[0],'feature_ids'=>$ids,'source'=>$sources[0],'sources'=>$sources,'lookup_origin'=>$lookupOrigin,'match_method'=>$match['match_method']??'name'];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        if (function_exists('llama_log_caught_exception')) llama_log_caught_exception($e,'place.osm_boundary_import',['place_id'=>$placeId]);
        return ['state'=>'unavailable','reason'=>'internal_error'];
    }
}

/** Short status for the existing import results, not a new tool. */
function llama_osm_boundary_message(array $result): string {
    return match($result['state'] ?? '') {
        'imported'=>match($result['lookup_origin']??'') {'agency_gis'=>'Published agency campground boundary imported.','site_estimate'=>'Estimated campground boundary generated from Site GPS coordinates.',default=>'Campground boundary imported from OpenStreetMap.'},
        'existing_boundary'=>'Existing boundary preserved.',
        'deferred_pair'=>'Boundary lookup deferred until both RIDB records finish importing.',
        'road_imported'=>'Forest Service road imported and saved; camping restrictions not yet verified.',
        'road_existing'=>'Existing road preserved.',
        'road_schema_missing'=>'Place saved. Install dispersed roads SQL to import roads.',
        'road_no_match','road_ambiguous','road_unavailable'=>'Place saved. No reliable road imported; use the road editor if needed.',
        'manual_required','ambiguous','place_changed'=>'No reliable campground boundary found; draw it manually if needed.',
        'unavailable'=>($result['reason']??'')==='baseline_schema_missing'?'Run the OSM boundary source baseline SQL migration; Place saved.':'Boundary lookup unavailable or incomplete; Place saved.',
        default=>'',
    };
}

/** Explicit admin recovery of a legacy tagged outline. Query only its public
 * OSM object, compare the exact saved geometry, and never change the polygon.
 * A matching current source is recovered evidence, not an historical version. */
function llama_osm_boundary_recover_baseline(PDO $db,int $featureId,?callable $lookup=null): string {
    if ($featureId<1 || !llama_osm_boundary_baselines_ready($db) || $db->inTransaction()) throw new RuntimeException('Baseline recovery is unavailable.');
    $sql="SELECT id,metadata_json,ST_AsGeoJSON(geometry,7) AS geometry_json FROM place_map_features
        WHERE id=? AND feature_type='place_boundary' AND is_active=1 AND geometry_type='polygon'";
    $read=$db->prepare($sql);$read->execute([$featureId]);$old=$read->fetch(PDO::FETCH_ASSOC);
    if (!$old) throw new RuntimeException('Saved Place boundary not found.');
    $metadata=json_decode((string)$old['metadata_json'],true,32,JSON_THROW_ON_ERROR);
    $source=$metadata['osm_source']??[];
    if (($source['provider']??'')!=='OpenStreetMap'||!preg_match('~^(way|relation)/([1-9][0-9]{0,18})$~D',(string)($source['identity']??''),$parts)) throw new RuntimeException('No verified OSM source identity on this boundary.');
    if (!empty($source['baseline_hash'])) return 'Source baseline already linked.';
    $geometry=json_decode((string)$old['geometry_json'],true,32,JSON_THROW_ON_ERROR);
    $key=llama_osm_boundary_ring_key($geometry);
    if ($key===null) throw new RuntimeException('Saved boundary geometry requires manual review.');
    [$lon,$lat]=$geometry['coordinates'][0][0];
    $query='[out:json][timeout:8];'.$parts[1].'('.$parts[2].');out geom;';
    if ($lookup===null && defined('LLAMA_OSM_PLACE_LOOKUP_OFFLINE') && LLAMA_OSM_PLACE_LOOKUP_OFFLINE) throw new RuntimeException('Live OSM lookup disabled.');
    $diagnostics=[];
    $response=$lookup===null?llama_osm_boundary_lookup(['latitude'=>$lat,'longitude'=>$lon],null,$diagnostics,$query):$lookup($query);
    if (!llama_osm_boundary_response_usable($response)) throw new RuntimeException('OSM source lookup failed. '.implode('; ',$diagnostics));
    $record=null;
    foreach ($response['elements'] as $element) {
        if (($element['type']??'')!==$parts[1]||(string)($element['id']??'')!==$parts[2]
            ||!in_array($element['tags']['tourism']??'',['camp_site','caravan_site'],true)) continue;
        $ring=llama_osm_boundary_ring($element);
        if ($ring===null) continue;
        $shape=['type'=>'Polygon','coordinates'=>[$ring]];
        if (llama_osm_boundary_ring_key($shape)!==$key) continue;
        $record=llama_osm_boundary_source_record($element,$shape);
    }
    if ($record===null) throw new RuntimeException('Current OSM outline differs or is missing. Existing geometry was not changed or exported. Review its source manually.');
    $db->beginTransaction();
    try {
        $locked=$db->prepare($sql.' FOR UPDATE');$locked->execute([$featureId]);
        if ($locked->fetch(PDO::FETCH_ASSOC)!==$old) throw new RuntimeException('Boundary changed during lookup. Try again.');
        $source['baseline_hash']=llama_osm_boundary_baseline_store($db,$record);
        $metadata['osm_source']=$source;
        $db->prepare('UPDATE place_map_features SET metadata_json=? WHERE id=?')
            ->execute([json_encode($metadata,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE),$featureId]);
        $db->commit();
        return 'Matching current OSM source recovered. Saved Place geometry was not changed.';
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
