<?php
declare(strict_types=1);

// Only explicitly mapped camping areas, not whole parks or land ownership.
function llama_boundary_agencies(): array {
    return [
        'BLM'=>['url'=>'https://gis.blm.gov/natl/rest/services/recreation/BLM_Natl_Recs_poly/FeatureServer/0',
            'where'=>"FET_SUBTYPE='Campground'",'name'=>'FET_NAME','kind'=>'FET_SUBTYPE','value'=>'Campground'],
        'USACE'=>['url'=>'https://services7.arcgis.com/n1YM8pTrFmm7L4hs/arcgis/rest/services/usace_recreation_areas/FeatureServer/0',
            'where'=>"PRIMARYAREASUBTYPE='campground'",'name'=>'FEATURENAME','kind'=>'PRIMARYAREASUBTYPE','value'=>'campground'],
    ];
}
function llama_boundary_agency_http(string $url,array $params): ?array {
    if (!function_exists('curl_init')) return null;
    $ch=curl_init($url.'/query?'.http_build_query($params,'','&',PHP_QUERY_RFC3986));
    if (!$ch) return null;
    $body='';
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>false,CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>5,CURLOPT_ENCODING=>'',
        CURLOPT_HTTPHEADER=>['Accept: application/json','User-Agent: LlamaScout/1.0 (https://llamascout.com)'],
        CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk) use (&$body): int {
            if (strlen($body)+strlen($chunk)>4000000) return 0;
            $body.=$chunk;return strlen($chunk);
        }]);
    $ok=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
    if (!$ok||$status!==200) return null;
    $data=json_decode($body,true);
    return is_array($data)?$data:null;
}
function llama_boundary_agency_match(array $place,array $features,array $agency): array {
    $candidates=[];$conflict=false;
    [$stem,$state]=llama_osm_boundary_state_qualifier($place['name']);
    $name=llama_osm_boundary_base_name($stem);
    if (mb_strlen($name)<4) return ['state'=>'manual_required','reason'=>'agency_conflict'];
    $sites=$place['site_points']??[];
    foreach ($features as $f) {
        $p=$f['properties']??[];
        if (($p[$agency['kind']]??'')!==$agency['value']) continue;
        [$alias,$aliasState]=llama_osm_boundary_state_qualifier((string)($p[$agency['name']]??''));
        if ($name!==llama_osm_boundary_base_name($alias)||($state&&$aliasState&&$state!==$aliasState)) continue;
        $id=(string)($p['OBJECTID']??$f['id']??'');
        $ring=llama_osm_boundary_ring(['catalog_geometry'=>$f['geometry']??[]]);
        if (!$ring||!preg_match('/^[1-9][0-9]{0,18}$/D',$id)) {$conflict=true;continue;}
        $inside=0;
        foreach ($sites as $site) if (llama_research_resource_strict_interior($ring,(float)$site['latitude'],(float)$site['longitude'])) ++$inside;
        if ($sites? $inside<ceil(count($sites)*0.9) :
            (!llama_resource_coordinates_valid($place['latitude']??null,$place['longitude']??null)||
             !llama_research_resource_strict_interior($ring,(float)$place['latitude'],(float)$place['longitude']))) {
            $conflict=true;continue;
        }
        $candidates[$id]=['state'=>'matched','identity'=>$id,'geometry'=>['type'=>'Polygon','coordinates'=>[$ring]],
            'site_matches'=>$inside,'site_count'=>count($sites)];
    }
    if ($conflict||count($candidates)>1) return ['state'=>'manual_required','reason'=>'agency_conflict'];
    return $candidates?reset($candidates):['state'=>'manual_required','reason'=>'no_agency_outline'];
}
function llama_boundary_agency_lookup(array $place,?callable $fetch=null,?float $deadline=null): array {
    $fetch=$fetch??'llama_boundary_agency_http';
    $centers=llama_osm_boundary_centers($place);
    $matches=[];$failed=false;$conflict=false;
    foreach (llama_boundary_agencies() as $provider=>$agency) {
        $features=[];
        // At most two small searches per service. The Site cluster is independent
        // of the agency pin, which can be at an entrance miles away.
        $boxes=[];
        foreach ($centers as [$lat,$lon]) {
            $dy=3000/111195;$dx=$dy/max(0.1,cos(deg2rad((float)$lat)));
            if (abs($lon)+$dx>180||abs($lat)+$dy>90) {$failed=true;continue;}
            $box=[(float)$lon-$dx,(float)$lat-$dy,(float)$lon+$dx,(float)$lat+$dy];
            if ($boxes && abs($lat-$centers[0][0])<=$dy && abs($lon-$centers[0][1])<=$dx) {
                $boxes[0]=[min($boxes[0][0],$box[0]),min($boxes[0][1],$box[1]),max($boxes[0][2],$box[2]),max($boxes[0][3],$box[3])];
            } else $boxes[]=$box;
        }
        foreach ($boxes as $box) {
            if ($deadline!==null && microtime(true)+5>$deadline) {$failed=true;continue;}
            $r=$fetch($agency['url'],['f'=>'geojson','where'=>$agency['where'],'outFields'=>'OBJECTID,'.$agency['name'].','.$agency['kind'],
                'geometry'=>implode(',',array_map(static fn($n)=>number_format($n,7,'.',''),$box)),
                'geometryType'=>'esriGeometryEnvelope','inSR'=>4326,'outSR'=>4326,
                'spatialRel'=>'esriSpatialRelIntersects','returnGeometry'=>'true','resultRecordCount'=>1000]);
            if (!is_array($r)||isset($r['error'])||!empty($r['exceededTransferLimit'])||($r['type']??'')!=='FeatureCollection'
                ||!is_array($r['features']??null)||count($r['features'])>=1000) {$failed=true;continue;}
            foreach ($r['features'] as $f) $features[]=$f;
        }
        $m=llama_boundary_agency_match($place,$features,$agency);
        if ($m['state']==='matched') $matches[]=$m+['boundary_source'=>['provider'=>$provider,'identity'=>$m['identity'],'url'=>$agency['url']]];
        elseif ($m['reason']==='agency_conflict') $conflict=true;
    }
    if ($conflict||count($matches)>1) return ['state'=>'manual_required','reason'=>'agency_conflict'];
    if ($matches) return reset($matches);
    if ($failed||!$centers) return ['state'=>'unavailable','reason'=>'agency_unavailable'];
    return ['state'=>'manual_required','reason'=>'no_agency_outline'];
}
// Produce a convex hull with a 15 metre buffer. Independent, spatially
// coherent Site pins are required; never derive an outline from a Place pin.
function llama_boundary_estimate(array $place): ?array {
    if (!in_array($place['type']??'',['developed-campground','rv-park-resort','camping-area'],true)) return null;
    $points=[];
    foreach ($place['site_points']??[] as $p) {
        if (!llama_resource_coordinates_valid($p['latitude']??null,$p['longitude']??null)) continue;
        $lat=round((float)$p['latitude'],7);$lon=round((float)$p['longitude'],7);
        $points[sprintf('%.7F,%.7F',$lon,$lat)]=[$lon,$lat];
    }
    $points=array_values($points);$n=count($points);
    if ($n<3||$n>5000) return null;
    [$lon0,$lat0]=$points[0];$sx=111195*cos(deg2rad($lat0));$sy=111195;
    if ($sx<10000) return null;
    $xy=array_map(static fn($p)=>[($p[0]-$lon0)*$sx,($p[1]-$lat0)*$sy],$points);
    $span=hypot(max(array_column($xy,0))-min(array_column($xy,0)),max(array_column($xy,1))-min(array_column($xy,1)));
    if ($span<30||$span>2000) return null;
    // Require a connected cluster using 250 m links, not isolated outliers
    // or disconnected loops separated by large stretches of unrelated land.
    $seen=[0=>true];$queue=[0];
    for ($i=0;$i<count($queue);++$i) {
        $a=$xy[$queue[$i]];
        foreach ($xy as $j=>$b) if (!isset($seen[$j])&&hypot($a[0]-$b[0],$a[1]-$b[1])<=250) {
            $seen[$j]=true;$queue[]=$j;
        }
    }
    if (count($seen)!==$n) return null;
    $hull=static function(array $p): array {
        usort($p,static fn($a,$b)=>($a[0]<=>$b[0])?:($a[1]<=>$b[1]));
        $cross=static fn($a,$b,$c)=>($b[0]-$a[0])*($c[1]-$a[1])-($b[1]-$a[1])*($c[0]-$a[0]);
        $half=static function($arr) use ($cross) {
            $out=[];
            foreach ($arr as $v) {
                while (count($out)>=2&&$cross($out[count($out)-2],end($out),$v)<=0) array_pop($out);
                $out[]=$v;
            }
            array_pop($out);return $out;
        };
        return array_merge($half($p),$half(array_reverse($p)));
    };
    $expanded=[];
    foreach ($hull($xy) as [$x,$y]) for ($i=0;$i<8;$i++) {
        $angle=$i*M_PI/4;$expanded[]=[$x+15*cos($angle),$y+15*sin($angle)];
    }
    $ring=array_map(static fn($p)=>[round($lon0+$p[0]/$sx,7),round($lat0+$p[1]/$sy,7)],$hull($expanded));
    if (count($ring)<3||count($ring)>=500) return null;
    $ring[]=$ring[0];
    $geometry=['type'=>'Polygon','coordinates'=>[$ring]];
    if (!llama_osm_boundary_ring(['catalog_geometry'=>$geometry])) return null;
    return ['state'=>'matched','geometry'=>$geometry,'label'=>'Estimated campground boundary',
        'boundary_source'=>['provider'=>'Site GPS estimate','site_count'=>$n,'buffer_m'=>15],
        'site_count'=>$n,'site_matches'=>$n];
}

/** An existing conflicting/unsupported mapped outline is not evidence that
 * no polygon exists. Only a successful, clean miss can authorize an estimate. */
function llama_boundary_choose_fallback(array $target,array $osm,array $agency,?array $osmResponse,?callable $cpw=null): array {
    if ($agency['state']==='matched') return $agency+['fallback_origin'=>'agency_gis'];
    if (($agency['reason']??'')!=='no_agency_outline') return $agency;
    if (($osm['reason']??'')!=='no_named_outline'||!llama_osm_boundary_response_usable($osmResponse)) return $osm;
    foreach ($osmResponse['elements'] as $element) {
        if (!in_array($element['tags']['tourism']??'',['camp_site','caravan_site'],true)) continue;
        $ring=llama_osm_boundary_ring($element);
        if (!$ring) return ['state'=>'manual_required','reason'=>'unsupported_geometry'];
        foreach ($target['site_points']??[] as $site)
            if (llama_research_resource_strict_interior($ring,(float)$site['latitude'],(float)$site['longitude']))
                return ['state'=>'manual_required','reason'=>'site_conflict'];
    }
    $estimate=llama_boundary_estimate($target);
    if (!$estimate && $cpw!==null) {
        // CPW's extra points must not overlap a conflicting mapped campground.
        // Only use them when the successful OSM search contained no camping shapes.
        $mapped=array_filter($osmResponse['elements'],static fn($e)=>in_array($e['tags']['tourism']??'',['camp_site','caravan_site'],true));
        if (!$mapped) $estimate=$cpw($target);
    }
    return $estimate ? $estimate+['fallback_origin'=>'site_estimate'] : $osm;
}

// CPW publishes facility points rather than campground polygons. Use only
// individual campsite features explicitly named for this campground; a
// common PARK_ID alone can group several unrelated campgrounds.
function llama_boundary_cpw_url(): string {
    return 'https://services5.arcgis.com/ttNGmDvKQA7oeDQ3/ArcGIS/rest/services/CPW_Facilities_Populated_2025/FeatureServer/2';
}
function llama_boundary_cpw_points(array $place,array $features): array {
    [$stem]=llama_osm_boundary_state_qualifier($place['name']);
    $name=llama_osm_boundary_base_name($stem);$points=[];$parks=[];
    if (mb_strlen($name)<4) return [];
    foreach ($features as $f) {
        $a=$f['properties']??[];$g=$f['geometry']??[];
        if ((int)($a['FAC_TYPE']??0)!==1072 || ($g['type']??'')!=='Point'
            || !in_array(strtolower((string)($a['SOURCE']??'')),['gps','digitized'],true)
            || !preg_match('/^(.+?)[\s\p{Pd}]+(?:camp\s*site|site)\s*#?\s*[a-z0-9]+$/iuD',trim((string)($a['FAC_NAME']??'')),$m)
            || llama_osm_boundary_base_name($m[1])!==$name) continue;
        $park=trim((string)($a['PARK_ID']??''));
        if ($park==='') continue;
        $parks[$park]=true;
        [$lon,$lat]=array_pad($g['coordinates']??[],2,null);
        if (llama_resource_coordinates_valid($lat,$lon)) $points[]=['latitude'=>$lat,'longitude'=>$lon];
    }
    return count($parks)===1?$points:[];
}
function llama_boundary_cpw_estimate(array $place,?callable $fetch=null,?float $deadline=null): ?array {
    $fetch=$fetch??'llama_boundary_agency_http';$features=[];
    foreach (llama_osm_boundary_centers($place) as [$lat,$lon]) {
        if ($lat<36.95||$lat>41.05||$lon< -109.10||$lon> -101.95) continue;
        if ($deadline!==null&&microtime(true)+5>$deadline) return null;
        $dy=3000/111195;$dx=$dy/cos(deg2rad((float)$lat));
        $r=$fetch(llama_boundary_cpw_url(),['f'=>'geojson','where'=>'FAC_TYPE=1072',
            'outFields'=>'FAC_TYPE,FAC_NAME,PARK_ID,SOURCE','geometry'=>implode(',',[$lon-$dx,$lat-$dy,$lon+$dx,$lat+$dy]),
            'geometryType'=>'esriGeometryEnvelope','inSR'=>4326,'outSR'=>4326,'spatialRel'=>'esriSpatialRelIntersects',
            'returnGeometry'=>'true','resultRecordCount'=>1000]);
        if (!is_array($r)||isset($r['error'])||!empty($r['exceededTransferLimit'])||($r['type']??'')!=='FeatureCollection'
            ||!is_array($r['features']??null)||count($r['features'])>=1000) return null;
        $features=array_merge($features,$r['features']);
    }
    $points=llama_boundary_cpw_points($place,$features);
    // Do not silently discard existing Site evidence or guess that a nearby
    // campsite with no matching name belongs to this property.
    $estimate=llama_boundary_estimate(array_replace($place,['site_points'=>array_merge($place['site_points']??[],$points)]));
    if (!$estimate||count($points)<3) return null;
    $estimate['boundary_source']['provider']='CPW Site estimate';
    $estimate['boundary_source']['url']=llama_boundary_cpw_url();
    return $estimate;
}
