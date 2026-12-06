<?php
declare(strict_types=1);
require_once __DIR__.'/public-lands-import.php';
require_once __DIR__.'/place-map-features.php';

const LLAMA_BLM_RECREATION_LAYER='https://gis.blm.gov/natl/rest/services/recreation/BLM_Natl_Recs_poly/MapServer/0';

/** BLM recreation polygons are independent of the RIDB-derived point catalog.
 * Only request a named, bounded selection; never sync land ownership polygons. */
function llama_public_lands_blm_search(string $name): array
{
    $name=trim($name);
    if (mb_strlen($name)<3 || mb_strlen($name)>100 || !preg_match("/^[\p{L}\p{N} .'’()-]+$/uD",$name))
        throw new InvalidArgumentException('Enter a camping area name or at least three letters.');
    $needle=str_replace("'","''",mb_strtoupper($name));
    $url=LLAMA_BLM_RECREATION_LAYER.'/query?'.http_build_query([
        'f'=>'json','where'=>"UPPER(FET_NAME) LIKE '%".$needle."%' AND FET_TYPE IN (1,4)",
        'outFields'=>'GlobalID,OBJECTID,FET_NAME,FET_TYPE,FET_SUBTYPE,ADM_UNIT_CD,ADMIN_ST,GIS_ACRES,DESCRIPTION,WEB_LINK,UNIT_NAME,SOURCE',
        'returnGeometry'=>'true','outSR'=>4326,'orderByFields'=>'FET_NAME,OBJECTID','resultRecordCount'=>10
    ],'','&',PHP_QUERY_RFC3986);
    $curl=curl_init($url);
    if (!$curl) throw new RuntimeException('BLM request could not start.');
    $body='';
    curl_setopt_array($curl,[CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>12,CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_HTTPHEADER=>['Accept: application/json','User-Agent: LlamaScout-PublicLands/1.0'],
        CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk) use (&$body):int {
            if (strlen($body)+strlen($chunk)>1024*1024) return 0;
            $body.=$chunk;return strlen($chunk);
        }]);
    $ok=curl_exec($curl);$status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);curl_close($curl);
    if ($ok===false || $status!==200) throw new RuntimeException('BLM search unavailable or response too large. Try a more specific name.');
    $data=json_decode($body,true,64,JSON_THROW_ON_ERROR);
    if (!is_array($data) || isset($data['error']) || !is_array($data['features']??null) || count($data['features'])>10
        || (int)($data['spatialReference']['wkid']??0)!==4326)
        throw new RuntimeException('BLM did not return the expected bounded WGS84 polygon response.');
    return ['features'=>$data['features'],'more'=>!empty($data['exceededTransferLimit']) || count($data['features'])===10];
}

/** Only official campground designation or explicit designated camping name.
 * RMA, day-use, OHV and generic ownership records do not establish camping. */
function llama_public_lands_blm_kind(array $a): ?string
{
    $type=(int)($a['FET_TYPE']??0);
    $name=trim((string)($a['FET_NAME']??''));
    if (!in_array($type,[1,4],true)) return null;
    if (preg_match('/\b(?:LTVA|long[\s-]+term visitor area)\b/i',$name)) return 'LTVA';
    if (preg_match('/\bdesignated dispersed camping\b/i',$name)) return 'DESIGNATED CAMPING AREA';
    if ($type===1 && strcasecmp(trim((string)($a['FET_SUBTYPE']??'')),'Campground')===0) return 'CAMPGROUND';
    return null;
}

function llama_public_lands_blm_record(array $feature): array
{
    $a=$feature['attributes']??null;
    if (!is_array($a)) throw new InvalidArgumentException('Missing BLM source attributes.');
    $id=strtolower(trim((string)($a['GlobalID']??''),'{} '));
    $name=llama_nps_fill_text($a['FET_NAME']??null);
    $type=llama_public_lands_blm_kind($a);
    if (!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$id) || !$name || !$type)
        throw new InvalidArgumentException('Not an identified BLM camping designation.');
    $raw=json_encode($feature,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if (strlen($raw)>512*1024) throw new RuntimeException('BLM boundary exceeds the per-record cache budget. No partial boundary cached.');
    return ['provider'=>'blm','id'=>$id,'name'=>$name,'type'=>$type,'raw'=>$raw,'hash'=>hash('sha256',$raw)];
}

function llama_public_lands_cache_blm(PDO $cache,array $features): int
{
    return llama_public_lands_cache_records($cache,$features,'llama_public_lands_blm_record');
}

/** Preserve the raw rings. Compute an interior map reference point by even-odd
 * scanline intersections. This point is not a surveyed entrance or campsite.
 * Only the existing editor's supported single closed ring is publishable. */
function llama_public_lands_blm_geometry(array $feature): array
{
    $out=['point'=>null,'bounds'=>null,'polygon'=>null,'rings'=>0,'vertices'=>0];
    $rings=$feature['geometry']['rings']??null;
    if (!is_array($rings) || !$rings || count($rings)>200) return $out;
    $xs=[];$ys=[];$total=0;
    foreach ($rings as $ring) {
        if (!is_array($ring) || count($ring)<4 || ($total+=count($ring))>10000) return $out;
        foreach ($ring as $p) {
            if (!is_array($p) || !isset($p[0],$p[1]) || !is_numeric($p[0]) || !is_numeric($p[1])) return $out;
            $x=(float)$p[0];$y=(float)$p[1];
            if (!is_finite($x) || !is_finite($y) || abs($x)>180 || abs($y)>90) return $out;
            $xs[]=$x;$ys[]=$y;
        }
        if (array_slice($ring[0],0,2)!=array_slice($ring[count($ring)-1],0,2)) return $out;
    }
    $west=min($xs);$east=max($xs);$south=min($ys);$north=max($ys);
    if ($east-$west>180 || $east<=$west || $north<=$south) return $out;
    $out['bounds']=[$west,$south,$east,$north];
    $out['rings']=count($rings);$out['vertices']=$total;
    $best=0;
    foreach ([.5,.25,.75,.125,.875] as $fraction) {
        $y=$south+($north-$south)*$fraction;$hits=[];
        foreach ($rings as $ring) {
            for ($i=1;$i<count($ring);$i++) {
                [$ax,$ay]=$ring[$i-1];[$bx,$by]=$ring[$i];
                if (($ay>$y)===($by>$y)) continue;
                $hits[]=(float)$ax+($y-$ay)*($bx-$ax)/($by-$ay);
            }
        }
        sort($hits,SORT_NUMERIC);
        if (count($hits)%2!==0) continue;
        for ($i=0;$i<count($hits);$i+=2) {
            $width=$hits[$i+1]-$hits[$i];
            if ($width>$best) {$best=$width;$out['point']=[($hits[$i]+$hits[$i+1])/2,$y];}
        }
    }
    if (count($rings)===1 && $total<=500 && $out['point']!==null) {
        $out['polygon']=llama_place_map_feature_validate_polygon(['type'=>'Polygon','coordinates'=>$rings]);
    }
    return $out;
}

function llama_public_lands_blm_plan(PDO $cache,PDO $db,string $id): array
{
    $q=$cache->prepare("SELECT source_json,source_hash FROM public_lands_recreation_sources WHERE provider='blm' AND source_id=?");
    $q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new InvalidArgumentException('Search the official BLM catalog first.');
    $feature=json_decode($row['source_json'],true,64,JSON_THROW_ON_ERROR);
    $record=llama_public_lands_blm_record($feature);
    if ($record['id']!==$id || !hash_equals($row['source_hash'],$record['hash'])) throw new RuntimeException('Source snapshot changed.');
    $a=$feature['attributes'];$name=$record['name'];
    $url=trim((string)($a['WEB_LINK']??''));
    $parts=parse_url($url);
    if (!filter_var($url,FILTER_VALIDATE_URL) || ($parts['scheme']??'')!=='https'
        || !in_array(strtolower($parts['host']??''),['www.blm.gov','blm.gov'],true) || isset($parts['user']) || isset($parts['pass']))
        $url=LLAMA_BLM_RECREATION_LAYER;
    $geometry=llama_public_lands_blm_geometry($feature);
    $point=$geometry['point'];
    $fields=llama_nps_fill_fields(['latitude'=>$point[1]??null,'longitude'=>$point[0]??null,'description'=>$a['DESCRIPTION']??null]);
    // ADMIN_ST is an administrative jurisdiction, not necessarily physical state.
    $linked=llama_nps_import_existing_link($db,'blm',$id);$ridb=$ridbId=null;
    $blockers=[];$candidates=[];
    if (!$point) $blockers[]='A safe map reference point could not be derived. Review the official polygon manually.';
    if ($geometry['bounds']) {
        [$west,$south,$east,$north]=$geometry['bounds'];
        $q=$db->prepare('SELECT id,name,type,status,city,state,latitude,longitude FROM places
            WHERE name=? OR (latitude BETWEEN ? AND ? AND longitude BETWEEN ? AND ?)
            ORDER BY id LIMIT 51');
        $q->execute([$name,$south-.025,$north+.025,$west-.035,$east+.035]);
        $candidates=$q->fetchAll(PDO::FETCH_ASSOC);
    }
    if (count($candidates)>50) $blockers[]='Too many nearby candidates. Reconcile manually.';
    $placeType=$record['type']==='CAMPGROUND'?'developed-campground':'dispersed-camping';
    $source=['record_id'=>$id,'source_url'=>$url,'source_hash'=>$record['hash'],'raw'=>$a];
    $signature=hash('sha256',json_encode([$record['hash'],$linked,$candidates,$blockers],JSON_THROW_ON_ERROR));
    return compact('source','name','fields','linked','ridb','ridbId','candidates','blockers','signature','record','geometry','placeType');
}
