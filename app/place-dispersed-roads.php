<?php
declare(strict_types=1);
require_once __DIR__.'/operating-closures.php';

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
function llama_dispersed_road_save(PDO $db,int $placeId,int $actor,array $sections,string $revision,?callable $guard=null): void {
    if ($placeId<1||$actor<1||!preg_match('/^[a-f0-9]{64}$/D',$revision)||$db->inTransaction()) throw new InvalidArgumentException('Invalid road save.');
    if (!llama_dispersed_road_ready($db)) throw new RuntimeException('Run the dispersed roads migration first.');
    $clean=llama_dispersed_road_validate($sections);
    $json=json_encode($clean,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION|JSON_UNESCAPED_SLASHES);
    $db->beginTransaction();
    try {
        $q=$db->prepare('SELECT type,status FROM places WHERE id=? FOR UPDATE');$q->execute([$placeId]);$place=$q->fetch(PDO::FETCH_ASSOC);
        if (!$place||$place['type']!=='dispersed-camping'||!in_array($place['status'],['active','featured'],true)) throw new RuntimeException('Only active dispersed camping Places can store roads.');
        if (!hash_equals(llama_dispersed_road_read($db,$placeId)['revision'],$revision)) throw new RuntimeException('The road changed in another session. Reload before saving.');
        if ($guard!==null) $guard();
        $db->prepare('INSERT INTO place_dispersed_roads(place_id,sections_json,updated_by) VALUES (?,?,?) ON DUPLICATE KEY UPDATE sections_json=VALUES(sections_json),updated_by=VALUES(updated_by)')->execute([$placeId,$json,$actor]);
        $db->commit();
    } catch (Throwable $e) {if ($db->inTransaction()) $db->rollBack();throw $e;}
}
