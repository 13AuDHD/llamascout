<?php
declare(strict_types=1);
require_once __DIR__.'/operating-closures.php';
require_once __DIR__.'/place-report/season-definitions.php';
require_once __DIR__.'/operating-calendar.php';

/** A road is a set of open LineStrings, not a filled campground polygon.
 * These statuses describe observations, not a legal access determination. */
function llama_dispersed_road_statuses(): array {
    return ['unknown'=>'Camping not verified','scouted'=>'Reported open camping','excluded'=>'Not a camping section'];
}

/** Month/day dates are deliberately yearless. Feb 29 takes effect March 1
 * in non-leap years, since the first following calendar date is March 1. */
function llama_dispersed_road_mmdd(mixed $value): string {
    if (!is_string($value)||!preg_match('/^(\d{2})-(\d{2})$/D',$value,$m)||!checkdate((int)$m[1],(int)$m[2],2000)) throw new InvalidArgumentException('Choose a valid annual month and day.');
    return $value;
}

/** Only explicitly dated, classified open seasons establish scheduled access. */
function llama_road_season_open(?array $season,bool $closed): bool {
    return !$closed && $season!==null && llama_operating_calendar_has_dated_seasons([$season])
        && in_array(llama_season_operating_type($season),['peak','off_peak','fcfs','road_access'],true);
}
/** A separate legal vehicle-access calendar can close a road even during
 * an otherwise open camping season. It can never establish camping permission. */
function llama_road_access_closed_on(array $seasons,array $facts,string $today): bool {
    $access=llama_season_road_access_schedule($seasons);
    if (!llama_operating_calendar_has_dated_seasons($access)) return false;
    $season=llama_season_for_date($access,$today);
    return llama_season_place_closed($season,true,($facts[(int)($season['id']??0)]['closed']??false)===true);
}
/** Road sections reference existing Place seasons; never copy their dates. */
function llama_road_season_context(PDO $db,int $placeId,string $today): array {
    $seasons=llama_seasons_for_place($db,$placeId);
    $current=llama_season_for_date($seasons,$today);
    $facts=llama_operating_calendar_facts($db,$placeId);
    $normalClosed=llama_season_place_closed($current,llama_operating_calendar_has_dated_seasons(llama_season_operating_schedule($seasons)),($facts[(int)($current['id']??0)]['closed']??false)===true);
    $view=llama_road_map_season_preview($seasons,$facts,0,$today,$normalClosed,false);
    return ['current_id'=>$view['season_id'],'active_ids'=>$view['season_ids'],'place_closed'=>$view['place_closed'],'place_open'=>$view['place_open'],'seasons'=>array_map(static function($s){
        $range=llama_season_calendar_repeats($s)
            ? ($s['start_mmdd']??'').' to '.($s['end_mmdd']??'')
            : ($s['starts_on']??'').' to '.($s['ends_on']??'');
        return ['id'=>(int)$s['id'],'name'=>(string)$s['name'],'range'=>$range,'closed'=>llama_season_operating_type($s)==='closed'];
    },$seasons)];
}
/** Preview the canonical selected schedule, not an invented future date.
 * Active verified Place closures and additional section closures remain
 * current-day safety overrides. Normal report and invalid IDs use today. */
function llama_road_map_season_preview(array $seasons,array $facts,mixed $requested,string $today,bool $currentClosed,bool $verifiedClosed): array {
    $current=llama_season_for_date($seasons,$today);
    $access=llama_season_road_access_schedule($seasons);
    $hasAccess=llama_operating_calendar_has_dated_seasons($access);
    $roadSeason=$hasAccess?llama_season_for_date($access,$today):$current;
    // An explicit access calendar describes the road, not camping operations.
    // A verified whole-Place closure still overrides any open schedule.
    $currentClosed=$verifiedClosed||($hasAccess
        ? llama_road_access_closed_on($seasons,$facts,$today)
        : ($currentClosed||($facts[(int)($current['id']??0)]['closed']??false)===true));
    $seasonIds=array_values(array_unique(array_filter([(int)($current['id']??0),(int)($roadSeason['id']??0)])));
    $result=['season_id'=>(int)($current['id']??$roadSeason['id']??0),'season_ids'=>$seasonIds,'place_closed'=>$currentClosed,'place_open'=>llama_road_season_open($roadSeason,$currentClosed),'preview_name'=>null,'preview_id'=>0];
    if(!is_scalar($requested)||!preg_match('/^[1-9][0-9]{0,9}$/D',(string)$requested))return $result;
    foreach($seasons as $season){
        if((int)($season['id']??0)!==(int)$requested||(int)($season['is_active']??1)!==1)continue;
        // An undated report view cannot establish an open operating season.
        if(!llama_operating_calendar_has_dated_seasons([$season]))return $result;
        $id=(int)$season['id'];
        $closed=$verifiedClosed||llama_season_place_closed($season,true,($facts[$id]['closed']??false)===true);
        return ['season_id'=>$id,'season_ids'=>[$id],'place_closed'=>$closed,'place_open'=>llama_road_season_open($season,$closed),'preview_name'=>(string)$season['name'],'preview_id'=>$id];
    }
    return $result;
}
/** Presentation only: inherit recorded Place facts without filling section data. */
function llama_road_place_popup_facts_from_answers(array $answers): array {
    $value=static function(string $key)use($answers):mixed{
        $answer=$answers[$key]??[];
        return ($answer['state']??'')==='answered'?($answer['value']??null):null;
    };
    $facts=[];
    $manager=$value('land_manager');
    if(is_string($manager)&&trim($manager)!=='')$facts['land_manager']=trim($manager);
    foreach(['clearance'=>['high_clearance_recommended','standard'],'drive'=>['four_wheel_drive_recommended','two_wheel']] as $key=>[$source,$no]){
        $v=$value($source);
        if(is_bool($v))$v=$v?'1':'0';
        elseif(is_int($v))$v=(string)$v;
        $mapped=match($v){'0'=>$no,'1'=>'recommended','2'=>'required',default=>null};
        if($mapped!==null)$facts[$key]=$mapped;
    }
    return $facts;
}
function llama_road_place_popup_facts(PDO $db,int $placeId,int $seasonId=0): array {
    require_once __DIR__.'/place-report/season-public.php';
    $answers=llama_place_report_current_place_answers($db,$placeId,false);
    if($seasonId>0){
        $overrides=llama_public_season_place_conditions($db,$placeId,$seasonId);
        foreach(['high_clearance_recommended','four_wheel_drive_recommended'] as $key){
            if(isset($overrides[$key]))$answers[$key]=$overrides[$key];
        }
    }
    return llama_road_place_popup_facts_from_answers($answers);
}
function llama_road_season_ids(mixed $ids): array {
    if(!is_array($ids)||!array_is_list($ids)||count($ids)>100)throw new InvalidArgumentException('Choose valid Place seasons.');
    $out=[];
    foreach($ids as $id){
        if(!is_int($id)||$id<1)throw new InvalidArgumentException('Invalid Place season.');
        $out[$id]=$id;
    }
    return array_values($out);
}
function llama_road_validate_season_ownership(PDO $db,int $placeId,array $sections): void {
    $ids=[];
    foreach($sections as $s)foreach($s['closed_season_ids']??[] as $id)$ids[$id]=true;
    if(!$ids)return;
    // Archived seasons can remain in saved sections for history; they never
    // participate in the active season calculation.
    $q=$db->prepare('SELECT id FROM place_seasons WHERE place_id=?');
    $q->execute([$placeId]);$owned=array_fill_keys($q->fetchAll(PDO::FETCH_COLUMN),true);
    if(array_diff_key($ids,$owned))throw new InvalidArgumentException('A selected season does not belong to this Place.');
}
/** Reuse approved question definitions and parsing. Road answers are scoped
 * to this line, not written into the parent Place's report. */
function llama_road_question_catalog(): array {
    static $catalog=null;
    if($catalog!==null)return $catalog;
    require_once __DIR__.'/place-report.php';
    $keys=['approach_road_type','road_surface','approach_road_condition','approach_road_hazards','approach_deep_ruts','rocks','washboards','potholes','mud_risk','sand_depth','steep_grades','drop_off_exposure','water_crossing_depth','downed_tree_severity',
        'sedan_accessible','approach_turnaround_available','approach_overhead_obstacles','approach_permit_required','approach_gate_present','approach_gate_access_type','approach_winter_maintenance','approach_snow_chains'];
    $available=llama_report_questions_for_scope('place',true);
    $result=[];
    foreach($keys as $key)if(isset($available[$key])&&in_array($available[$key]['type']??'',['tri','select','rating','multiselect'],true)&&empty($available[$key]['precise_control']))$result[$key]=$available[$key];
    return $catalog=$result;
}
function llama_road_question_manifest(): array {
    $out=[];
    foreach(llama_road_question_catalog() as $key=>$field){
        $options=(array)($field['options']??[]);
        if($field['type']==='tri')$options=['0'=>'No','1'=>'Yes'];
        if($field['type']==='rating'){
            $meta=llama_place_report_rating_metadata($field);
            $options=[];
            foreach(llama_place_report_rating_values() as $value)$options[$value]=$value.((int)$value===$meta['rating_min']?' · '.($meta['low']??'') : ((int)$value===5?' · '.($meta['high']??''):''));
        }
        $out[]=['key'=>$key,'label'=>$field['label'],'type'=>$field['type'],'options'=>(object)$options,'applicable_if'=>$field['applicable_if']??[]];
    }
    return $out;
}
function llama_road_question_answers(mixed $input): array {
    if(!is_array($input)||count($input)>50)throw new InvalidArgumentException('Invalid road question answers.');
    if(!$input)return [];
    $fields=llama_road_question_catalog();$out=[];
    foreach($input as $key=>$value){
        if(!isset($fields[$key]))throw new InvalidArgumentException('Question does not apply to a road section.');
        $parsed=llama_place_report_parse_answer($fields[$key],$value);
        if($parsed['state']==='answered')$out[$key]=$parsed['value'];
    }
    return $out;
}

function llama_dispersed_road_validate(array $sections): array {
    if (!array_is_list($sections)||count($sections)>100) throw new InvalidArgumentException('Use up to 100 road sections.');
    $clean=[];$total=0;
    foreach ($sections as $section) {
        if (!is_array($section)||!isset(llama_dispersed_road_statuses()[$section['status']??''])) throw new InvalidArgumentException('Invalid section status.');
        $geometry=$section['geometry']??[];
        $coords=$geometry['coordinates']??null;
        if (($geometry['type']??'')!=='LineString'||!is_array($coords)||!array_is_list($coords)||count($coords)<2||count($coords)>10000) throw new InvalidArgumentException('Each road section needs 2 to 10000 points.');
        $points=[];
        foreach ($coords as $p) {
            if (!is_array($p)||!array_is_list($p)||count($p)!==2||!is_numeric($p[0])||!is_numeric($p[1])||!is_finite((float)$p[0])||!is_finite((float)$p[1])||abs((float)$p[0])>180||abs((float)$p[1])>90||++$total>20000) throw new InvalidArgumentException('Invalid road coordinates or total point limit.');
            $point=[round((float)$p[0],7),round((float)$p[1],7)];
            if ($point===[0.0,0.0]||($points&&end($points)===$point)) throw new InvalidArgumentException('Duplicate or missing road point.');
            $points[]=$point;
        }
        $source=$section['source']??'manual';
        if (!in_array($source,['manual','usfs_reference','blm_reference'],true)) throw new InvalidArgumentException('Invalid road source.');
        $roadId=trim((string)($section['road_id']??''));
        $roadName=trim((string)($section['road_name']??''));
        if (strlen($roadId)>100||strlen($roadName)>200) throw new InvalidArgumentException('Road source label is too long.');
        $clean[]=['status'=>$section['status'],'geometry'=>['type'=>'LineString','coordinates'=>$points],
            'source'=>$source,'road_id'=>$source!=='manual'?$roadId:'','road_name'=>$source!=='manual'?$roadName:''];
        // Optional user labels and independent access restrictions are not
        // provider route names. Old sections remain valid without these fields.
        if (isset($section['label'])) {
            if (!is_string($section['label'])||mb_strlen(trim($section['label']))>120) throw new InvalidArgumentException('Section name must be at most 120 characters.');
            if (trim($section['label'])!=='') $clean[array_key_last($clean)]['label']=trim($section['label']);
        }
        foreach (['clearance'=>['standard','recommended','required'],'drive'=>['two_wheel','recommended','required']] as $key=>$values) {
            if (!isset($section[$key])||$section[$key]==='unknown') continue;
            if (!in_array($section[$key],$values,true)) throw new InvalidArgumentException('Invalid section vehicle access.');
            $clean[array_key_last($clean)][$key]=$section[$key];
        }
        if (isset($section['closed_season_ids'])) {
            $ids=llama_road_season_ids($section['closed_season_ids']);
            if ($ids) $clean[array_key_last($clean)]['closed_season_ids']=$ids;
        }
        if (isset($section['answers'])) {
            $answers=llama_road_question_answers($section['answers']);
            if ($answers) $clean[array_key_last($clean)]['answers']=$answers;
        }
        // Keep baseline camping eligibility separate from operating closures.
        // The existing Place closure calendar uses the same date semantics.
        if (isset($section['closure'])) {
            $closure=$section['closure'];
            if (!is_array($closure)||!in_array($closure['status']??null,['temporary','seasonal','permanent'],true)) throw new InvalidArgumentException('Invalid road closure.');
            $reason=trim((string)($closure['reason']??''));
            if (strlen($reason)>500) throw new InvalidArgumentException('Closure reason is too long.');
            $annual=$closure['repeat_annually']??false;
            if (!is_bool($annual)) throw new InvalidArgumentException('Invalid closure recurrence.');
            if ($annual) {
                if ($closure['status']!=='seasonal') throw new InvalidArgumentException('Only seasonal closures can repeat annually.');
                $start=llama_dispersed_road_mmdd($closure['start_mmdd']??null);
                $end=llama_dispersed_road_mmdd($closure['reopen_mmdd']??null);
                if ($start===$end) throw new InvalidArgumentException('Annual closure and reopening must be on different days. Use permanent closure for year-round closure.');
                $clean[array_key_last($clean)]['closure']=['status'=>'seasonal','repeat_annually'=>true,'start_mmdd'=>$start,'reopen_mmdd'=>$end,'reason'=>$reason];
            } else {
                $start=llama_closure_date($closure['closure_began']??null);
                $end=llama_closure_date($closure['expected_reopening']??null);
                if ($closure['status']==='permanent'&&$end!==null) throw new InvalidArgumentException('A permanent closure cannot have a reopening date.');
                if ($start!==null&&$end!==null&&$end<=$start) throw new InvalidArgumentException('Reopening must be after the closure begins.');
                $clean[array_key_last($clean)]['closure']=['status'=>$closure['status'],'closure_began'=>$start,'expected_reopening'=>$end,'reason'=>$reason];
            }
        }
        // Admin/Owner field knowledge is independent of automated parcel data.
        if (isset($section['reported_land'])) {
            if (!in_array($section['reported_land'],['usfs','blm','private_unknown'],true)) throw new InvalidArgumentException('Invalid reported land management.');
            $clean[array_key_last($clean)]['reported_land']=$section['reported_land'];
        }
        if (isset($section['land'])) {
            if (!in_array($section['land'],['usfs','blm','private_unknown','unverified'],true)) throw new InvalidArgumentException('Invalid surface-management classification.');
            $clean[array_key_last($clean)]['land']=$section['land'];
        }
        if ($source!=='manual'&&isset($section['route_key'])) {
            if (!is_string($section['route_key'])||!preg_match('/^[A-Za-z0-9{}_.\-]{1,80}$/D',$section['route_key'])) throw new InvalidArgumentException('Invalid agency route key.');
            $clean[array_key_last($clean)]['route_key']=$section['route_key'];
        }
    }
    return $clean;
}

function llama_dispersed_road_ready(PDO $db): bool {
    try {$db->query('SELECT 1 FROM place_dispersed_roads LIMIT 0');return true;}
    catch (PDOException $e) {if ($e->getCode()==='42S02') return false;throw $e;}
}
function llama_dispersed_road_read(PDO $db,int $placeId): array {
    if (!llama_dispersed_road_ready($db)) return ['sections'=>[],'revision'=>hash('sha256','[]')];
    $q=$db->prepare('SELECT sections_json FROM place_dispersed_roads WHERE place_id=?');
    $q->execute([$placeId]);$raw=$q->fetchColumn();
    $json=$raw===false?'[]':(string)$raw;
    return ['sections'=>llama_dispersed_road_validate(json_decode($json,true,64,JSON_THROW_ON_ERROR)), 'revision'=>hash('sha256',$json)];
}
/** Only geometry belongs in the regular map's read-only reference overlay. */
function llama_dispersed_road_reference(PDO $db,int $placeId): array {
    return array_map(static fn($section)=>$section['geometry'],llama_dispersed_road_read($db,$placeId)['sections']);
}
/** Shared transaction-owned road writer for the editor and reviewed imports. */
function llama_dispersed_road_write_locked(PDO $db,int $placeId,int $actor,array $sections,string $revision,?callable $guard=null): void {
    if ($placeId<1||$actor<1||!preg_match('/^[a-f0-9]{64}$/D',$revision)||!$db->inTransaction()) throw new InvalidArgumentException('Invalid road save.');
    if (!llama_dispersed_road_ready($db)) throw new RuntimeException('Run the dispersed roads migration first.');
    $clean=llama_dispersed_road_validate($sections);
    $json=json_encode($clean,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION|JSON_UNESCAPED_SLASHES);
    $q=$db->prepare('SELECT type,status FROM places WHERE id=? FOR UPDATE');$q->execute([$placeId]);$place=$q->fetch(PDO::FETCH_ASSOC);
    if (!$place||$place['type']!=='dispersed-camping'||!in_array($place['status'],['active','featured'],true)) throw new RuntimeException('Only active dispersed camping Places can store roads.');
    if (!hash_equals(llama_dispersed_road_read($db,$placeId)['revision'],$revision)) throw new RuntimeException('The road changed in another session. Reload before saving.');
    if ($guard!==null) $guard();
    llama_road_validate_season_ownership($db,$placeId,$clean);
    $db->prepare('INSERT INTO place_dispersed_roads(place_id,sections_json,updated_by) VALUES (?,?,?) ON DUPLICATE KEY UPDATE sections_json=VALUES(sections_json),updated_by=VALUES(updated_by)')->execute([$placeId,$json,$actor]);
}
function llama_dispersed_road_save(PDO $db,int $placeId,int $actor,array $sections,string $revision,?callable $guard=null): void {
    if ($db->inTransaction()) throw new InvalidArgumentException('Invalid road save.');
    $db->beginTransaction();
    try {
        llama_dispersed_road_write_locked($db,$placeId,$actor,$sections,$revision,$guard);
        $db->commit();
    } catch (Throwable $e) {if ($db->inTransaction()) $db->rollBack();throw $e;}
}
