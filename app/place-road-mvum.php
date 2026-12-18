<?php
declare(strict_types=1);
require_once __DIR__.'/place-road-import.php';

/** A route's official vehicle dates are not evidence of camping permission. */
function llama_mvum_date_range(string $raw): ?array {
    if (!preg_match('~^([0-9]{2})/([0-9]{2})\s*-\s*([0-9]{2})/([0-9]{2})$~D',trim($raw),$m)) return null;
    if (!checkdate((int)$m[1],(int)$m[2],2001)||!checkdate((int)$m[3],(int)$m[4],2001)) return null;
    return [$m[1].'-'.$m[2],$m[3].'-'.$m[4]];
}
function llama_mvum_vehicle_classes(): array {
    return ['passengervehicle'=>'Passenger vehicles','highclearancevehicle'=>'High-clearance vehicles',
        'truck'=>'Trucks','bus'=>'Buses','motorhome'=>'Motorhomes'];
}
function llama_mvum_route_key(array $sections): ?string {
    $keys=[];
    foreach ($sections as $s) {
        if (($s['source']??'')!=='usfs_reference'||empty($s['route_key'])) return null;
        $keys[(string)$s['route_key']]=true;
    }
    $key=(string)array_key_first($keys);
    return count($keys)===1&&preg_match('/^[A-Za-z0-9{}_.\-]{1,80}$/D',$key)?$key:null;
}
function llama_mvum_route_miles(array $sections): float {
    $meters=0.0;
    foreach ($sections as $section) {
        $points=$section['geometry']['coordinates'];
        for ($i=1;$i<count($points);++$i) {
            $a=$points[$i-1];$b=$points[$i];
            $meters+=111195*hypot(($b[0]-$a[0])*cos(deg2rad(($a[1]+$b[1])/2)),$b[1]-$a[1]);
        }
    }
    return $meters/1609.344;
}
/** Reject partial, conflicting, or unclassified records rather than inventing
 * an annual schedule from the nearest section or vehicle-specific dates. */
function llama_mvum_plan(array $sections,?array $response): array {
    $key=llama_mvum_route_key($sections);
    if (!$key||!$response||isset($response['error'])||!empty($response['exceededTransferLimit'])
        ||!is_array($response['features']??null)||!$response['features']||count($response['features'])>100) return [];
    $rows=[];
    foreach ($response['features'] as $feature) {
        $row=array_change_key_case((array)($feature['attributes']??[]),CASE_LOWER);
        if ((string)($row['rte_cn']??'')!==$key||!is_numeric($row['bmp']??null)||!is_numeric($row['emp']??null)
            ||(float)$row['bmp']<0||(float)$row['emp']<=(float)$row['bmp']) return [];
        $rows[]=$row;
    }
    usort($rows,static fn($a,$b)=>(float)$a['bmp']<=>(float)$b['bmp']);
    $end=0.0;
    foreach ($rows as $row) {
        if (abs((float)$row['bmp']-$end)>.001) return [];
        $end=(float)$row['emp'];
    }
    // MVUM may describe just a motorized portion of a RoadBasic route.
    // Do not generalize its opening dates or mileage to a substantially longer route.
    $geometryMiles=llama_mvum_route_miles($sections);
    if ($geometryMiles<=0||abs($end-$geometryMiles)>max(.25,$geometryMiles*.25)) return [];
    $source='https://apps.fs.usda.gov/arcx/rest/services/EDW/EDW_MVUM_01/MapServer/1/query?'.http_build_query(
        ['where'=>"rte_cn='".$key."'",'outFields'=>'*','returnGeometry'=>'false','f'=>'pjson'],'','&',PHP_QUERY_RFC3986);
    $answers=$end>=.01?['dispersed_road_length'=>(string)round($end,3)]:[];
    $names=array_unique(array_map(static fn($s)=>trim((string)$s['road_name']),$sections));
    $ids=array_unique(array_map(static fn($s)=>trim((string)$s['road_id']),$sections));
    if (count($names)===1&&count($ids)===1) {
        $name=reset($names);$id=reset($ids);
        if ($name!==''||$id!=='') $answers['road']=$id!==''?($name!==''?$name.' (FR '.$id.')':'FR '.$id):$name;
    }
    $surfaces=[];$clearance=[];$forestRoads=[];$allRanges=[];$descriptions=[];$complete=true;
    foreach ($rows as $row) {
        $forestRoads[]=str_starts_with(strtoupper(trim((string)($row['system']??''))),'NFSR')
            && str_starts_with(strtoupper(trim((string)($row['jurisdiction']??''))),'FS -');
        $surface=strtoupper(trim((string)($row['surfacetype']??'')));
        $surfaces[]=match(true) {
            (bool)preg_match('/^(?:NAT(?:\s*-.*)?|NATIVE MATERIAL|NATURAL(?: MATERIAL)?|DIRT)$/D',$surface)=>'dirt',
            (bool)preg_match('/^(?:AC(?:\s*-.*)?|ASPHALT(?: PAVEMENT)?|PAVED)$/D',$surface)=>'paved',
            $surface==='CONCRETE'=>'concrete',
            default=>null,
        };
        $clearance[]=str_starts_with(strtoupper(trim((string)($row['operationalmaintlevel']??''))),'2 - HIGH CLEARANCE');
        $parts=[];$ranges=[];
        foreach (llama_mvum_vehicle_classes() as $field=>$label) {
            $status=strtolower(trim((string)($row[$field]??'')));
            $raw=trim((string)($row[$field.'_datesopen']??''));
            if (in_array($status,['yes','open'],true)) {
                $range=llama_mvum_date_range($raw);
                if (!$range) {$complete=false;$parts[]=$label.': dates unverified';continue;}
                $ranges[]=implode('|',$range);
                $parts[]=$label.': '.$range[0].' to '.$range[1].' annually';
            } elseif (in_array($status,['no','closed','clsd'],true)&&($raw===''||strtolower($raw)==='closed')) {
                $parts[]=$label.': closed';
            } else {$complete=false;$parts[]=$label.': access unverified';}
        }
        if (!$ranges) $complete=false;
        $allRanges=array_merge($allRanges,$ranges);
        $descriptions[]='Mile '.$row['bmp'].' to '.$row['emp'].': '.implode('; ',$parts).'.';
    }
    if (!in_array(false,$forestRoads,true)) $answers['approach_road_type']='usfs';
    if (count(array_unique($surfaces,SORT_REGULAR))===1&&$surfaces[0]!==null) $answers['road_surface']=$surfaces[0];
    if (!in_array(false,$clearance,true)) {
        // Maintenance level 2 targets high-clearance vehicles, not sedans.
        $answers['sedan_accessible']='0';
        $answers['high_clearance_recommended']='1';
    }
    $notes='USFS MVUM vehicle access only. Camping permission, snow and temporary closures are separate. '.implode(' ',$descriptions);
    if (strlen($notes)<=3000) $answers['dispersed_road_seasonal_restrictions']=$notes;
    $ranges=array_values(array_unique($allRanges));
    $season=null;
    if ($complete&&count($ranges)===1) {
        [$start,$endDate]=explode('|',$ranges[0]);
        $season=['name'=>'Road Access','start_mmdd'=>$start,'end_mmdd'=>$endDate,'is_recurring'=>1,
            'notes'=>'Official USFS motor vehicle access dates; not camping permission. Check vehicle restrictions and current closures.',
            'source_url'=>$source,'is_active'=>1,'is_default'=>0];
    }
    return ['answers'=>$answers,'season'=>$season,'source_url'=>$source,'route_key'=>$key];
}
function llama_mvum_lookup(array $sections,?callable $query=null): array {
    $key=llama_mvum_route_key($sections);
    if (!$key) return [];
    $params=['where'=>"rte_cn='".$key."'",'outFields'=>'*','returnGeometry'=>'false','f'=>'json','resultRecordCount'=>'101'];
    return llama_mvum_plan($sections,$query?$query($params):llama_road_import_query($params,true));
}
/** Resolve the official access road separately from the edited Place map.
 * Manual spurs, split sections and their observations are not MVUM mileage.
 * Never change geometry here or pick one of several competing official routes. */
function llama_mvum_lookup_existing(array $place,array $sections,?callable $roadQuery=null,?callable $mvumQuery=null): array {
    if (!$sections) return [];
    $roadQuery??='llama_road_import_query';
    $keys=[];$references=[];
    foreach ($sections as $section) {
        $source=$section['source']??'manual';
        if ($source==='manual') continue;
        if ($source!=='usfs_reference') return [];
        $references[]=$section;
        $key=(string)($section['route_key']??'');
        if ($key==='') continue;
        if (!preg_match('/^[A-Za-z0-9{}_.\\-]{1,80}$/D',$key)) return [];
        $keys[$key]=true;
    }
    if (count($keys)>1) return [];
    if ($keys) {
        $key=(string)array_key_first($keys);
        $groups=llama_road_import_groups($roadQuery(['where'=>"rte_cn = '".$key."'"]));
        if ($groups===null||count($groups)!==1||!isset($groups[$key])||!empty($groups[$key]['invalid'])) return [];
        try {$official=llama_dispersed_road_validate($groups[$key]['sections']??[]);}
        catch (InvalidArgumentException $e) {return [];}
    } else {
        // Older geometry may have no saved source key. Reuse the same
        // exact-name/number and proximity rules as the original importer.
        $match=llama_road_import_plan($place,[],$roadQuery);
        if (($match['state']??'')!=='road_matched') return [];
        $official=$match['sections'];
    }
    if (!$official||!llama_mvum_route_key($official)) return [];
    // Confirm the stored map still touches the source route. Sample a bounded
    // number of vertices, prioritizing imported reference sections.
    $anchors=$references?:$sections;
    $work=0;$near=false;
    $vertices=array_sum(array_map(static fn($s)=>count($s['geometry']['coordinates']),$official));
    foreach ($anchors as $section) {
        $points=$section['geometry']['coordinates'];
        foreach (array_unique([0,(int)floor(count($points)/2),count($points)-1]) as $i) {
            if (($work+=$vertices)>2000000) return [];
            foreach ($official as $road) {
                if (llama_road_import_distance($points[$i],$road['geometry']['coordinates'])<=250) {
                    $near=true;break 3;
                }
            }
        }
    }
    if (!$near) return [];
    return llama_mvum_lookup($official,$mvumQuery);
}
/** Import only into the vehicle-access track. Camping dates and rules are
 * independent; they must neither block nor be overwritten by MVUM. */
function llama_mvum_season_status(?array $season,array $seasons,array $current=[]): string {
    if (!$season) return 'source_uncertain';
    $archived=false;$placeholder=false;
    foreach ($seasons as $existing) {
        if (llama_season_operating_type($existing)!=='road_access') continue;
        if ((int)($existing['is_active']??1)!==1) {$archived=true;continue;}
        if (llama_season_calendar_repeats($existing) && ($existing['start_mmdd']??null)===$season['start_mmdd']
            && ($existing['end_mmdd']??null)===$season['end_mmdd']) return 'already_imported';
        if (!empty($existing['start_mmdd']) || !empty($existing['end_mmdd']) ||
            !empty($existing['starts_on']) || !empty($existing['ends_on'])) return 'road_schedule_preserved';
        $placeholder=true;
    }
    if ($placeholder) return 'fill_placeholder';
    return $archived?'archived_schedule':'ready';
}

/** Called inside the Place import transaction. Verify the canonical calendar
 * row, not just the insert count, before reporting success. */
function llama_mvum_save_season(PDO $db,int $placeId,int $actor,?array $season): array {
    $existing=llama_seasons_for_place($db,$placeId,true);
    $status=llama_mvum_season_status($season,$existing);
    if (!in_array($status,['ready','fill_placeholder'],true)) return ['id'=>0,'status'=>$status];
    if ($status==='fill_placeholder') {
        foreach (llama_season_road_access_schedule($existing) as $row) {
            if (!empty($row['start_mmdd'])||!empty($row['end_mmdd'])||!empty($row['starts_on'])||!empty($row['ends_on'])) continue;
            $season=array_replace($row,['start_mmdd'=>$season['start_mmdd'],'end_mmdd'=>$season['end_mmdd'],
                'is_recurring'=>1,'source_url'=>$row['source_url']?:$season['source_url'],'notes'=>$row['notes']?:$season['notes']]);
            break;
        }
    }
    $id=llama_season_save($db,$placeId,$actor,$season);
    foreach (llama_seasons_for_place($db,$placeId) as $saved) {
        if ((int)$saved['id']===$id && llama_mvum_season_status($season,[$saved])==='already_imported')
            return ['id'=>$id,'status'=>'added'];
    }
    throw new RuntimeException('USFS road access season could not be verified after saving.');
}
/** The same canonical writer used by reviewed import; never replace recorded
 * answers or existing seasons. Caller owns transaction. */
function llama_mvum_apply(PDO $db,int $placeId,int $actor,array $plan): array {
    if (!$plan) return ['answers'=>0,'seasons'=>0,'season_status'=>'source_uncertain'];
    if (!$db->inTransaction()||$actor<1) throw new InvalidArgumentException('Authorized Place transaction required.');
    require_once __DIR__.'/admin-place-report.php';
    $q=$db->prepare('SELECT type FROM places WHERE id=? FOR UPDATE');$q->execute([$placeId]);
    if ($q->fetchColumn()!=='dispersed-camping') throw new InvalidArgumentException('Not a dispersed Place.');
    $current=llama_place_report_current_place_answers($db,$placeId);
    $answers=[];
    foreach ($plan['answers'] as $key=>$value) {
        if (empty($current[$key]['recorded'])) $answers[$key]=$value;
    }
    if (!empty($current['sedan_accessible']['recorded']) && ($current['sedan_accessible']['value']??null)!==false) unset($answers['high_clearance_recommended']);
    if ($answers) {
        if (!llama_report_current_store_available($db)) throw new RuntimeException('Install the canonical current-answer migration first.');
        admin_place_save_shared_report($db,$actor,$placeId,$answers);
        $after=llama_place_report_current_place_answers($db,$placeId);
        foreach ($answers as $key=>$raw) {
            $field=llama_report_question($key);
            $expected=llama_place_report_parse_answer($field,$raw);
            if (empty($after[$key]['recorded'])||($after[$key]['state']??'')!=='answered'
                ||!llama_place_report_values_equal($after[$key]['value'],$expected['value'],$field))
                throw new RuntimeException('USFS road answer verification failed: '.$key);
        }
    }
    $seasonResult=llama_mvum_save_season($db,$placeId,$actor,$plan['season']);
    $seasonId=$seasonResult['id'];$seasonStatus=$seasonResult['status'];
    if ($answers||$seasonId) admin_users_audit($db,$actor,null,'usfs.mvum_import','Imported official road facts and recurring vehicle access dates.',
        ['place_id'=>$placeId,'route_key'=>$plan['route_key'],'source_url'=>$plan['source_url'],'answers'=>$answers,'season_id'=>$seasonId]);
    return ['answers'=>count($answers),'seasons'=>$seasonId?1:0,'season_status'=>$seasonStatus];
}
