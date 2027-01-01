<?php
declare(strict_types=1);

/** V3 launch smoke tests. No DB, network, or live data writes. */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once dirname(__DIR__) . '/app/place-report.php';
require_once dirname(__DIR__) . '/app/place-report/scoped-answers.php';
require_once dirname(__DIR__) . '/app/place-report/diagnostics.php';

$checks = 0;
$failures = [];
$check = static function (string $name, callable $fn) use (&$checks, &$failures): void {
    ++$checks;
    try { $fn(); echo "PASS: $name\n"; }
    catch (Throwable $e) { $failures[] = "$name: " . $e->getMessage(); echo "FAIL: $name\n"; }
};
$assert = static function (bool $condition, string $why): void {
    if (!$condition) throw new RuntimeException($why);
};

$check('Columbine-style campground boundary relations use the same topology and matching checks', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/osm-place-boundary.php';
    // Actual relation ID, tags and member identity from the reported OSM
    // page. Coordinates are a synthetic closed-ring fixture, not live OSM.
    $ring=[[-105.551,39.815],[-105.549,39.815],[-105.549,39.817],[-105.551,39.817],[-105.551,39.815]];
    $points=array_map(static fn(array $p):array=>['lon'=>$p[0],'lat'=>$p[1]],$ring);
    $element=['type'=>'relation','id'=>10012168,'tags'=>['type'=>'boundary','boundary'=>'administrative','admin_level'=>'8','tourism'=>'camp_site','name'=>'Columbine Campground'],
        'members'=>[['type'=>'way','ref'=>720961528,'role'=>'outer','geometry'=>$points]]];
    $target=['name'=>'Columbine Campground','latitude'=>39.816,'longitude'=>-105.550,
        'site_points'=>[['latitude'=>39.816,'longitude'=>-105.550]]];
    $match=llama_osm_boundary_match($target,['elements'=>[$element]]);
    $assert($match['state']==='matched' && $match['identity']==='relation/10012168','Named boundary relation imports using its relation identity');
    $assert($match['geometry']['coordinates'][0]===$ring,'Preserve the exact outer ring');
    $multi=$element;$multi['tags']['type']='multipolygon';
    $assert(llama_osm_boundary_ring($multi)===$ring,'Existing multipolygon behavior remains unchanged');
    $route=$element;$route['tags']['type']='route';
    $assert(llama_osm_boundary_ring($route)===null,'Unrelated relation types remain rejected');
    $inner=$element;$inner['members'][]=['type'=>'way','ref'=>12,'role'=>'inner','geometry'=>$points];
    $assert(llama_osm_boundary_ring($inner)===null,'Unsupported inner rings remain rejected');
    $open=$element;array_pop($open['members'][0]['geometry']);
    $assert(llama_osm_boundary_ring($open)===null,'Unclosed boundary remains rejected');
    $cross=$element;$cross['members'][0]['geometry']=[$points[0],$points[2],$points[1],$points[3],$points[0]];
    $assert(llama_osm_boundary_ring($cross)===null,'Self-intersecting boundary remains rejected');
    $other=$element;unset($other['tags']['tourism']);
    $assert(llama_osm_boundary_match($target,['elements'=>[$other]])['state']!=='matched','Ordinary administrative boundaries are not campground matches');
});

$check('Unsupported catalog outline can recover only through the same live OSM identity', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/osm-place-boundary.php';
    $target=['name'=>'Columbine Campground','latitude'=>39.01,'longitude'=>-105.01,'site_points'=>[
        ['latitude'=>39.011,'longitude'=>-105.011],
        ['latitude'=>39.012,'longitude'=>-105.012],
        ['latitude'=>39.013,'longitude'=>-105.013],
    ]];
    $tags=['tourism'=>'camp_site','name'=>'Columbine Campground'];
    $ring=[[-105.02,39.00],[-105.00,39.00],[-105.00,39.02],[-105.02,39.02],[-105.02,39.00]];
    $hole=[[-105.019,39.001],[-105.018,39.001],[-105.018,39.002],[-105.019,39.002],[-105.019,39.001]];
    $catalog=['type'=>'way','id'=>123,'tags'=>$tags,'catalog_geometry'=>['type'=>'Polygon','coordinates'=>[$ring,$hole]]];
    $live=['type'=>'way','id'=>123,'tags'=>$tags,'geometry'=>array_map(static fn($p)=>['lon'=>$p[0],'lat'=>$p[1]],$ring)];
    $local=llama_osm_boundary_match($target,['elements'=>[$catalog]]);
    $assert(($local['recheck_identity']??null)==='way/123','Only named unsupported object is eligible for live recheck');
    $match=llama_osm_boundary_recheck_catalog($target,$local,static fn($p)=>['elements'=>[$live]]);
    $assert($match['state']==='matched' && $match['identity']==='way/123','Same live object passes regular matching');
    $other=$live;$other['id']=456;
    foreach ([['elements'=>[$other]],['elements'=>[$live,$other]],['elements'=>[]],null] as $response) {
        $result=llama_osm_boundary_recheck_catalog($target,$local,static fn($p)=>$response);
        $assert($result['state']==='manual_required','Different, ambiguous, missing or unavailable live result cannot be imported');
    }
    $result=llama_osm_boundary_recheck_catalog($target,$local,static fn($p)=>['elements'=>[$catalog]]);
    $assert(($result['recheck_status']??null)==='still_unsupported','Unsupported current geometry is still rejected');
    $ambiguous=llama_osm_boundary_match($target,['elements'=>[$catalog,$other]]);
    $assert(!isset($ambiguous['recheck_identity']),'Multiple named catalog candidates do not qualify');
    $assert(llama_osm_boundary_recheck_catalog($target,$ambiguous,static function(){throw new RuntimeException('Unexpected request');})===$ambiguous,'Ambiguous catalog is never rechecked');
});

$check('Arizona State Park diagnostic is bounded and read-only', static function () use ($assert): void {
    $root=dirname(__DIR__);
    require_once $root.'/app/state-park-probe.php';
    $date=(new DateTimeImmutable('today',new DateTimeZone('America/Phoenix')))->format('Y-m-d');
    $r=llama_az_probe_request('units',null,123,$date);
    $assert($r['url']==='https://azrdr.usedirect.com/azrdr/rdr/search/grid' && $r['method']==='POST','Fixed public grid endpoint');
    $assert($r['body']['FacilityId']===123 && $r['body']['WebOnly']===false
        && $r['body']['InSeasonOnly']===false && $r['body']['AvailableUnitsOnly']===false,'No availability-only filter');
    $photo=llama_az_probe_request('park_photo',7);
    $assert($photo['method']==='HEAD' && $photo['url']==='https://azstateparks.com/reserve/images/Arizona/ParkImages/Place/7.jpg','Photo probe does not download');
    foreach (['https://evil.example', '0','1/../../',[]] as $bad) {
        $rejected=false;
        try { llama_az_probe_request('details',$bad); } catch (InvalidArgumentException $e) { $rejected=true; }
        $assert($rejected,'Arbitrary upstream URL and malformed IDs rejected');
    }
    $catalog=[['PlaceId'=>7,'FacilityId'=>2,'Name'=>'Cabins'],['PlaceId'=>8,'FacilityId'=>3,'Name'=>'Other park']];
    $assert(count(llama_az_probe_rows($catalog,'facilities','',7))===1,'Only facilities under selected park');
    $units=['Facility'=>['Units'=>['4'=>['UnitId'=>4,'Name'=>'Cabin 4','IsAda'=>false,'Slices'=>['booking'],'VehicleLength'=>0],
        '5'=>['UnitId'=>5,'Name'=>'Site 5','AvailableCount'=>0]]]];
    $rows=llama_az_probe_rows($units,'units','',7);
    $assert(count($rows)===2 && $rows[0]['IsAda']===false && $rows[0]['VehicleLength']===0
        && !isset($rows[0]['Slices'],$rows[1]['AvailableCount']), 'Retain metadata including zero/false and nonavailable units; exclude booking slices');
    $page=file_get_contents($root.'/admin/state-park-probe.php');
    $assert(strpos($page,'moderation_require_admin()')<strpos($page,'llama_az_probe_fetch(')
        && strpos($page,'moderation_verify_csrf(')<strpos($page,'llama_az_probe_fetch('),'Admin and CSRF precede outbound request');
    $client=file_get_contents($root.'/app/state-park-probe.php');
    $assert(str_contains($client,'CURLOPT_FOLLOWLOCATION=>false') && str_contains($client,'CURLOPT_TIMEOUT=>10')
        && str_contains($client,'2 * 1024 * 1024'),'No redirects; bounded time and response size');
});

$ruleUsesOnlyType = null;
$ruleUsesOnlyType = static function (array $rule) use (&$ruleUsesOnlyType): bool {
    if (isset($rule['rules'])) {
        foreach ((array) $rule['rules'] as $nested) {
            if (!is_array($nested) || !$ruleUsesOnlyType($nested)) {
                return false;
            }
        }
        return true;
    }

    return (($rule['field'] ?? null) === 'type');
};

$assertNoAnswerDependencies = static function (
    array $field,
    string $why
) use ($assert, &$ruleUsesOnlyType): void {
    foreach ((array) ($field['applicable_if'] ?? []) as $rule) {
        $assert(
            is_array($rule) && $ruleUsesOnlyType($rule),
            $why
        );
    }
};

$check('Temporary Resource quick archive reuses the protected reversible action', static function () use ($assert): void {
    $root=dirname(__DIR__);
    $page=file_get_contents($root.'/resource.php');
    $handler=strpos($page,"=== 'quick_archive'");
    $guard=strpos($page,'if (!$canQuickArchive)', $handler);
    $csrf=strpos($page,'moderation_verify_csrf($token)', $handler);
    $archive=strpos($page,'admin_resource_deactivate(db(), $quickArchiveActorId, $resourceId)', $handler);
    $redirect=strpos($page,"header('Location: /map.php', true, 303)",$handler);
    $assert($handler!==false && $guard!==false && $csrf!==false && $archive!==false && $redirect!==false
        && $handler<$guard && $guard<$csrf && $csrf<$archive && $archive<$redirect,
        'Role and CSRF checks precede the canonical archive and fixed local redirect');
    $assert(str_contains($page,"user_has_role('admin', \$quickArchiveActorId)")
        && str_contains($page,'$canQuickArchive = !$isFacility && !$inline')
        && str_contains($page,"(\$_SERVER['REQUEST_METHOD'] ?? '') === 'POST'"),
        'Only authenticated platform Admin/Owner on standalone Resources may submit');
    $form=strpos($page,'name="resource_action" value="quick_archive"');
    $assert($form!==false && strrpos(substr($page,0,$form),'if ($canQuickArchive):')!==false,
        'Archive form is conditionally rendered');
    $assert(str_contains($page,'moderation_csrf_token()') && str_contains($page,'onsubmit="return confirm('),
        'Form uses existing token and confirmation');
    $assert(!str_contains($page,"\$_POST['resource_id']"),'No independently posted archive target');
    $resources=file_get_contents($root.'/app/admin-resources.php');
    $start=strpos($resources,'function admin_resource_deactivate(');
    $end=strpos($resources,'function admin_resource_attach_staged_photos(',$start);
    $action=substr($resources,$start,$end-$start);
    $assert(str_contains($action,'SET is_active = 0') && !str_contains($action,'DELETE FROM'),
        'Existing archive preserves Resource data');
});

$check('Authorized stay context validates inputs and resolves dates with cached seasonal facts', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/public-stay-estimate.php';
    $request=['arrival'=>'2027-06-29','departure'=>'2027-07-05','people'=>'2','vehicles'=>'1'];
    $parsed=llama_stay_estimate_request($request+['season'=>99,'values'=>['reservation_fee'=>0]]);
    $assert($parsed===['arrival'=>'2027-06-29','departure'=>'2027-07-05','unit'=>'night','people'=>2,'vehicles'=>1],
        'Client rates, season and answers ignored; only visitor inputs accepted');
    foreach ([
        ['arrival'=>['2027-06-29']], ['departure'=>'2027-02-30'],
        ['departure'=>'2029-07-05'], ['departure'=>'2027-06-29'],
        ['people'=>'2.5'], ['people'=>'0'], ['vehicles'=>'1001'], ['unit'=>'day'],
    ] as $bad) {
        $rejected=false;
        try { llama_stay_estimate_request(array_replace($request,$bad)); }
        catch (InvalidArgumentException $e) { $rejected=true; }
        $assert($rejected,'Invalid stay choice rejected before context lookup');
    }
    $seasons=[
        ['id'=>1,'name'=>'June','is_active'=>1,'is_recurring'=>1,'start_mmdd'=>'06-01','end_mmdd'=>'06-30'],
        ['id'=>2,'name'=>'July','is_active'=>1,'is_recurring'=>1,'start_mmdd'=>'07-01','end_mmdd'=>'07-03'],
    ];
    $closures=[['status'=>'temporary','closure_began'=>'2027-07-01','expected_reopening'=>'2027-07-02']];
    $calls=[];
    $nights=llama_stay_nights($parsed,$seasons,$closures,'2027-06-01',static function (?int $id) use (&$calls): array {
        $calls[]=$id;
        return ['values'=>['reservation_fee'=>$id===2?9:8],'site_status'=>$id===null?null:'open'];
    });
    $assert($calls===[1,2,null],'One context lookup per distinct matched season or normal report');
    $assert(array_column($nights,'season_id')===[1,1,2,2,2,null],'Canonical calendar and checkout exclusive');
    $assert(array_column($nights,'operating_status')===['open','open','closed','open','open','closed'],
        'Verified closure overrides schedule; reopening exclusive; gap not open');
    $assert($nights[2]['values']['reservation_fee']===9,'Season-specific approved fees reused');
    $assert(llama_stay_night_status([], '2027-06-01','2027-06-01',false,null,null,false)==='unknown',
        'No operating evidence is not a confirmed opening');
    $assert(llama_stay_night_status([], '2027-06-01','2027-06-01',true,1,'open',true)==='closed',
        'Place-level seasonal closure overrides Site schedule');
    $assert(llama_stay_night_status([['status'=>'temporary']], '2027-05-01','2027-06-01',false,null,null,false)==='unknown',
        'Undated closure is not retroactive');
    $typed = [
        ['id'=>11,'name'=>'Closed','is_active'=>1,'is_recurring'=>1,'start_mmdd'=>'06-01','end_mmdd'=>'06-30'],
        ['id'=>12,'name'=>'FCFS Season','is_active'=>1,'is_recurring'=>1,'start_mmdd'=>'07-01','end_mmdd'=>'07-03'],
    ];
    $typedNights=llama_stay_nights($parsed,$typed,$closures,'2027-06-01',
        static fn (?int $id): array => ['values'=>[],'site_status'=>'open']);
    $assert(array_column($typedNights,'operating_status')===['closed','closed','closed','open','open','closed'],
        'Closed and gaps override stale Site-open facts; verified closure and reopening still apply');
    $assert(llama_season_effective_site_status($typed[0],true,'open')==='closed','Closed closes every Site');
    $assert(llama_season_effective_site_status($typed[1],true,'closed')==='closed','FCFS does not reopen a closed Site');
    $assert(llama_season_effective_site_status($typed[1],true,null)===null,'Open Place season is not proof of individual Site status');
    $assert(llama_season_effective_site_status($typed[1],true,'open',true)==='closed','Explicit Place closure wins');
    $assert(llama_season_effective_site_status(null,false,null)===null,'Missing entire schedule stays unknown');
    $assert(llama_season_effective_site_status(null,true,'open')==='closed','Managed gap closes Site');
    $assert(llama_season_effective_booking_method($typed[1],null,'reservable')==='first_come','FCFS overrides stale booking label');
    $assert(llama_season_effective_booking_method($typed[1],'closed','reservable')===null,'Closed Site has no booking label');
    $assert(llama_season_effective_booking_method($typed[1],'open','reservable',true)===null,'Verified closure hides booking label');
    $peak=['name'=>'Peak Season'];
    $assert(llama_season_effective_booking_method($peak,'open','first_come')==='first_come','Peak retains mixed Site methods');
    $assert(llama_season_effective_booking_method($peak,'open','reservable')==='reservable','Peak retains reservable Sites');
    $api=file_get_contents(dirname(__DIR__).'/api/place-campsite-detail.php');
    $estimate=strpos($api,"if (\$mode === 'estimate') {");
    $assert($estimate!==false && strpos($api,'if (!$canRead)')<$estimate
        && strpos($api,'llama_site_can_read(')<$estimate
        && strpos($api,'place_member_by_slug(')<$estimate,
        'Estimate mode remains behind the existing Site visibility and Complete Place access gates');
    $assert(str_contains($api,"'Cache-Control: private, no-store'"),'Estimate response is private and not cacheable');
});

$check('Stay restrictions resolve complete weekday and holiday blocks and existing stay limits', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/stay-estimator.php';
    $doc=llama_pricing_empty();
    $doc['rows']=[['id'=>'night','unit'=>'night','price'=>20]];
    $doc['holidays']=[['id'=>'memorial','name'=>'Memorial weekend','start'=>'2027-05-28','end'=>'2027-05-30','recurring'=>false]];
    $doc['reservation_rules']=[
        ['id'=>'weekend','name'=>'Weekend','when'=>'weekdays','weekdays'=>[5,6],'require_together'=>true],
        ['id'=>'holiday','name'=>'Holiday block','when'=>'holiday','holiday_ids'=>['memorial'],'require_together'=>true,'minimum_nights'=>3,'overrides'=>['weekend']],
        ['id'=>'waiver','name'=>'Site exception','site_ids'=>[13],'when'=>'weekdays','weekdays'=>[5,6],'overrides'=>['weekend']],
        ['id'=>'other','name'=>'Unrelated Site rule','site_ids'=>[99],'minimum_nights'=>30],
        ['id'=>'cross','name'=>'Sunday Monday','site_ids'=>[14],'when'=>'weekdays','weekdays'=>[7,1],'require_together'=>true,'trigger'=>'arrival'],
    ];
    $doc=llama_pricing_validate($doc);
    $estimate=static function (string $a,string $b,int $site=11,array $values=[]) use ($doc): array {
        $nights=[];
        for ($d=new DateTimeImmutable($a);$d<new DateTimeImmutable($b);$d=$d->modify('+1 day')) {
            $nights[]=['date'=>$d->format('Y-m-d'),'season_id'=>null,'operating_status'=>'open','values'=>$values];
        }
        return llama_stay_estimate($doc,['id'=>$site],$a,$b,2,1,$nights);
    };
    $one=$estimate('2027-05-21','2027-05-22');
    $assert(count($one['restrictions'])===1 && str_contains($one['restrictions'][0],'2027-05-22'),'Friday requires Saturday night, not Saturday checkout');
    $assert(!$estimate('2027-05-21','2027-05-23')['restrictions'],'Full Friday/Saturday block passes');
    $assert(count($estimate('2027-05-22','2027-05-23')['restrictions'])===1,'Saturday-only arrival cannot omit Friday');
    $assert(!$estimate('2027-05-21','2027-05-22',13)['restrictions'],'Site waiver suppresses the entire weekend trigger');
    $holiday=$estimate('2027-05-28','2027-05-30');
    $assert(count($holiday['restrictions'])===2 && !str_contains(implode(' ',$holiday['restrictions']),'Weekend:'),'Holiday replacement applies both minimum and full block without redundant weekend warning');
    $assert(!$estimate('2027-05-28','2027-05-31')['restrictions'],'Full holiday block passes');
    $assert(count($estimate('2027-05-28','2027-06-05')['restrictions'])===1,'Holiday exception does not waive next weekend');
    $assert(!$estimate('2027-06-06','2027-06-08',14)['restrictions'],'Cross-week Sunday/Monday block passes');
    $assert(count($estimate('2027-06-06','2027-06-07',14)['restrictions'])===1,'Arrival-trigger Sunday requires Monday night');
    $assert(!$estimate('2027-06-05','2027-06-07',13)['restrictions'],'Unrelated Site rule is never disclosed');
    $assert(!$estimate('2027-06-08','2027-06-10',14)['restrictions'],'Arrival trigger does not apply outside the block');
    $limit=$estimate('2027-06-07','2027-06-11',11,['stay_limit_days'=>'3']);
    $assert(count($limit['restrictions'])===1 && str_contains($limit['restrictions'][0],'3-day'),'Existing numeric limit is enforced');
    $permit=$estimate('2027-06-07','2027-06-11',11,['stay_limit_days'=>'permit-limit']);
    $assert(!$permit['restrictions'] && str_contains(implode(' ',$permit['warnings']),'depends on the permit'),'Permit limit is unresolved, not guessed');
    $assert(str_contains(implode(' ',$limit['warnings']),'rolling'),'Prior visits and rolling limits remain explicitly unverified');
    $assert(llama_reservation_period_occurrence(['start'=>'12-31','end'=>'01-02','recurring'=>true],'2028-01-01')===['2027-12-31','2028-01-02'],'Recurring New Year block resolves actual years');
    $assert(llama_reservation_period_occurrence(['start'=>'02-27','end'=>'02-29','recurring'=>true],'2027-02-28')===['2027-02-27','2027-02-28'],'Non-leap end uses last real February night');
    $assert(llama_reservation_period_occurrence(['start'=>'02-29','end'=>'03-02','recurring'=>true],'2027-03-01')===['2027-03-01','2027-03-02'],'Non-leap start uses first real matching night');
    $assert(llama_reservation_period_occurrence(['start'=>'02-27','end'=>'02-29','recurring'=>true],'2028-02-29')===['2028-02-27','2028-02-29'],'Leap day retained');
});

$check('Named holiday weekends enforce exact weekday-dependent blocks without changing holiday pricing', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/stay-estimator.php';
    $doc=llama_pricing_empty();
    $doc['rows']=[['id'=>'night','unit'=>'night','price'=>20,'weekend_price'=>22,'holiday_price'=>24]];
    $doc['holidays']=array_map(static fn($id)=>['id'=>$id,'calendar_event'=>$id],['new_years_day','christmas_day','independence_day','memorial_day','veterans_day','thanksgiving']);
    $doc['reservation_rules']=[
        ['id'=>'weekend','name'=>'Weekend','when'=>'weekdays','weekdays'=>[5,6],'require_together'=>true],
        ['id'=>'holiday','name'=>'Three-night holiday weekend','when'=>'holiday','holiday_ids'=>array_column($doc['holidays'],'id'),
            'holiday_block'=>'three_night_weekend','require_together'=>true,'overrides'=>['weekend'],
            'effective_from'=>'2015-04-17','effective_through'=>'2050-12-31'],
    ];
    $doc=llama_pricing_validate($doc);
    $assert(llama_pricing_validate($doc)===$doc,'New rule data round-trips');
    $estimate=static function(string $arrival,string $departure) use ($doc):array {
        $nights=[];
        for ($d=new DateTimeImmutable($arrival);$d<new DateTimeImmutable($departure);$d=$d->modify('+1 day')) {
            $nights[]=['date'=>$d->format('Y-m-d'),'season_id'=>null,'operating_status'=>'open','values'=>[]];
        }
        return llama_stay_estimate($doc,['id'=>11],$arrival,$departure,2,1,$nights);
    };
    foreach ([
        ['2026-12-31','2027-01-02','2027-01-03'], // Friday, crosses New Year.
        ['2027-12-23','2027-12-25','2027-12-26'], // Saturday.
        ['2027-07-02','2027-07-04','2027-07-05'], // Sunday.
        ['2027-05-28','2027-05-30','2027-05-31'], // Monday, checkout on holiday.
        ['2028-05-26','2028-05-28','2028-05-29'], // Next year's moving holiday.
    ] as [$first,$last,$checkout]) {
        $assert(!$estimate($first,$checkout)['restrictions'],'Exact full block passes '.$first);
        $partial=$estimate($first,$last)['restrictions'];
        $assert(count($partial)===1 && str_contains($partial[0],$last),'Missing last night is detected '.$first);
        $partial=$estimate($last,$checkout)['restrictions'];
        $assert(count($partial)===1 && str_contains($partial[0],$first),'Missing first nights detected '.$last);
    }
    $assert(!$estimate('2027-05-31','2027-06-01')['restrictions'],'Monday holiday checkout date is not a required night');
    $assert(!$estimate('2027-11-11','2027-11-12')['restrictions'],'Thursday holiday has no invented block');
    $assert(!$estimate('2027-11-25','2027-11-26')['restrictions'],'Thanksgiving is not a specified weekend block');
    $assert(count($estimate('2027-06-04','2027-06-05')['restrictions'])===1,'Regular weekend rule remains');
    $assert(!in_array('holiday',array_column(llama_reservation_rules_for_night($doc,11,null,'2051-05-26','2051-05-26')['active'],'id'),true),'Rule expires after effective through date');
    $assert(!in_array('holiday',array_column(llama_reservation_rules_for_night($doc,11,null,'2014-05-23','2014-05-23')['active'],'id'),true),'Rule does not apply before start date');
    $assert(llama_pricing_for_site($doc,['id'=>11],'2027-05-28')['amount']===22.0,'Required weekend nights do not become holiday-priced nights');
    $assert(llama_pricing_for_site($doc,['id'=>11],'2027-05-31')['amount']===24.0,'Named actual holiday price unchanged');
    $description=llama_reservation_rule_description($doc['reservation_rules'][1],$doc['holidays']);
    $assert(str_contains($description,'Thursday, Friday and Saturday') && str_contains($description,'2050-12-31'),'Public requirement describes conditional nights and effective dates');
    foreach ([
        ['holiday_block'=>'invalid'],['trigger'=>'arrival'],['require_together'=>false],
        ['effective_from'=>'2051-01-01'],['holiday_ids'=>['manual']],
    ] as $patch) {
        $bad=$doc;
        $bad['holidays'][]=['id'=>'manual','name'=>'Manual','start'=>'2027-06-01','end'=>'2027-06-02'];
        $bad['reservation_rules'][1]=array_replace($bad['reservation_rules'][1],$patch);
        $rejected=false;
        try {llama_pricing_validate($bad);} catch(InvalidArgumentException) {$rejected=true;}
        $assert($rejected,'Reject invalid conditional rule: '.json_encode($patch));
    }
    $observed=llama_pricing_validate(['version'=>2,'holidays'=>[['id'=>'new-year','calendar_event'=>'new_years_day','calendar_observed'=>true]],'rows'=>[],
        'reservation_rules'=>[['name'=>'Observed New Year','when'=>'holiday','holiday_ids'=>['new-year'],'require_together'=>true,'holiday_block'=>'three_night_weekend']]]);
    $assert(llama_reservation_required_blocks($observed['reservation_rules'][0],$observed['holidays'],'2028-01-01')===[['2027-12-30','2028-01-01']],'Observed cross-year holiday block');
});

$check('Extended billing uses exact periods and keeps uncertain charges separate', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/stay-estimator.php';
    $doc=llama_pricing_empty();
    $doc['rows']=[
        ['id'=>'night','unit'=>'night','price'=>20],
        ['id'=>'month','unit'=>'month','price'=>600,'stay_terms'=>['billing_basis'=>'calendar_month']],
    ];
    $doc['fee_policies']=[
        ['kind'=>'electricity','name'=>'Weekly electricity','status'=>'required','basis'=>'week','amount'=>14],
        ['kind'=>'tax','name'=>'Local tax','status'=>'required','basis'=>'percent','tax_base'=>'lodging_and_mandatory_fees','amount'=>10],
        ['kind'=>'tax','name'=>'Lodging tax','status'=>'required','basis'=>'percent','tax_base'=>'lodging','amount'=>5],
        ['kind'=>'deposit','name'=>'Refundable security','status'=>'required','basis'=>'stay','amount'=>100,'refundability'=>'refundable'],
    ];
    $doc=llama_pricing_validate($doc);
    $estimate=static function(array $d,string $a,string $b,string $unit='night',array $values=[]): array {
        $nights=[];
        for ($day=new DateTimeImmutable($a);$day<new DateTimeImmutable($b);$day=$day->modify('+1 day')) {
            $nights[]=['date'=>$day->format('Y-m-d'),'season_id'=>null,'operating_status'=>'open','values'=>$values];
        }
        return llama_stay_estimate($d,['id'=>12],$a,$b,2,1,$nights,$unit);
    };
    $week=$estimate($doc,'2027-06-01','2027-06-08');
    $assert(abs($week['known_subtotal']-176.4)<.001,'Lodging 140, utility 14, local tax 15.40, lodging tax 7; no tax on refundable deposit or other taxes');
    $assert(count($week['deposits'])===1,'Refundable deposit separate');
    $partial=$estimate($doc,'2027-06-01','2027-06-07');
    $assert(abs($partial['known_subtotal']-126)<.001 && count($partial['unresolved'])===2,'Partial weekly charge and dependent tax unresolved; independent lodging tax still known');
    $monthly=$doc;$monthly['fee_policies']=[];
    foreach ([['2027-02-01','2027-03-01',600],['2028-02-01','2028-03-01',600],['2027-12-01','2028-02-01',1200]] as [$a,$b,$cost]) {
        $result=$estimate($monthly,$a,$b,'month');
        $assert($result['lodging_complete'] && $result['known_subtotal']==$cost,'Full calendar months across leap and year boundaries');
    }
    $partialMonth=$estimate($monthly,'2027-02-15','2027-03-15','month');
    $assert(!$partialMonth['lodging_complete'],'No assumed anniversary or partial-month billing');
    $uncertain=$doc;
    $uncertain['fee_policies'][]=['kind'=>'entrance','status'=>'conditional','condition'=>'Without annual pass','basis'=>'pass','valid_days'=>3];
    $uncertain['fee_policies'][]=['kind'=>'water','status'=>'required','basis'=>'gallon','amount'=>0.25];
    $uncertain['fee_policies'][]=['kind'=>'discount','status'=>'conditional','condition'=>'Eligible senior','discount_category'=>'senior','discount_target'=>'lodging','basis'=>'percent','amount'=>50];
    $uncertain=llama_pricing_validate($uncertain);
    $result=$estimate($uncertain,'2027-06-01','2027-06-08','night',['entrance_facility_fee'=>10,'discounts_available'=>['senior']]);
    $assert(abs($result['known_subtotal']-161)<.001,'Unresolved pass and usage prevent broader tax; discount never automatically subtracted');
    $notes=implode(' ',array_column($result['unresolved'],'reason'));
    $assert(str_contains($notes,'exceeds one pass validity period') && str_contains($notes,'Actual usage'),'Pass duration and usage limitations visible');
    $assert($result['potential_discounts'][0]['covers_stay']===true,'Discount coverage is reported, not eligibility');
    $nights=[];
    foreach (['2027-06-01','2027-06-02'] as $index=>$date) $nights[]=['date'=>$date,'season_id'=>null,'operating_status'=>'open','values'=>$index===0?['discounts_available'=>['senior']]:[]];
    $mixed=llama_stay_estimate($uncertain,['id'=>12],'2027-06-01','2027-06-03',2,1,$nights);
    $assert($mixed['potential_discounts'][0]['reported_nights']===1 && !$mixed['potential_discounts'][0]['covers_stay'],'Partial discount coverage not presented as whole-stay benefit');
});

$check('Stay estimator itemizes known costs and leaves uncertainty explicit', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/stay-estimator.php';
    $doc=llama_pricing_empty();
    $doc['rows']=[
        ['id'=>'night','unit'=>'night','price'=>37,'weekend_price'=>42],
        ['id'=>'vehicle','unit'=>'vehicle_night','price'=>8],
    ];
    $doc['fee_policies']=[
        ['kind'=>'reservation','status'=>'required','basis'=>'reservation'],
        ['kind'=>'extra_vehicle','status'=>'required','basis'=>'extra_vehicle_night','amount_source'=>'vehicle_rate','included_vehicles'=>1],
        ['kind'=>'entrance','status'=>'conditional','basis'=>'pass','condition'=>'Without an annual pass','valid_days'=>7],
        ['kind'=>'tax','name'=>'Sales tax','status'=>'required','basis'=>'percent','amount'=>5,'tax_base'=>'lodging'],
        ['kind'=>'deposit','status'=>'required','basis'=>'stay','amount'=>100,'refundability'=>'refundable'],
        ['kind'=>'discount','discount_category'=>'senior','discount_target'=>'lodging','status'=>'conditional','condition'=>'Eligible pass','basis'=>'percent','amount'=>50],
    ];
    $doc=llama_pricing_validate($doc);
    $nights=[];
    foreach (['2027-05-27','2027-05-28','2027-05-29'] as $date) $nights[]=['date'=>$date,'season_id'=>null,'operating_status'=>'open','values'=>['reservation_fee'=>8,'discounts_available'=>['senior']]];
    $result=llama_stay_estimate($doc,['id'=>10,'max_people'=>6],'2027-05-27','2027-05-30',2,2,$nights);
    $assert(abs($result['known_subtotal']-159.05)<0.001,'Known lodging 121, vehicle 24, booking 8 and tax 6.05');
    $assert($result['lodging_complete'] && !$result['is_final_total'],'Complete lodging is not a final total');
    $assert(count($result['deposits'])===1 && $result['deposits'][0]['amount']==100,'Refundable deposit separate');
    $assert(count($result['potential_discounts'])===1 && count($result['unresolved'])===1,'Discount and conditional admission remain outside subtotal');
    $nights[1]['operating_status']='closed';
    $assert(count(llama_stay_estimate($doc,['id'=>10,'max_people'=>1],'2027-05-27','2027-05-30',2,2,$nights)['restrictions'])===2,'Capacity and closure restrictions remain explicit');
    $nights[1]['values']['reservation_fee']=9;
    $changed=llama_stay_estimate($doc,['id'=>10],'2027-05-27','2027-05-30',2,2,$nights);
    $assert(abs($changed['known_subtotal']-151.05)<0.001,'Changing once-per-stay fee is unresolved, not added multiple times');
    $doc['profile']['mode']='contact';
    $unknown=llama_stay_estimate($doc,['id'=>10],'2027-05-27','2027-05-30',2,2,$nights);
    $assert(!$unknown['lodging_complete'] && $unknown['known_subtotal']==0,'Contact-only rates do not become known lodging or vehicle amounts');
});

$check('Stay estimator resolves group sizes, season changes and explicit packages', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/stay-estimator.php';
    $doc=llama_pricing_empty();
    $doc['rows']=[
        ['id'=>'group','unit'=>'night','match'=>['site_ids'=>[10],'site_selection'=>true],
            'occupancy_tiers'=>[
                ['min_people'=>1,'max_people'=>50,'price'=>75],
                ['min_people'=>51,'max_people'=>null,'price'=>125,'seasons'=>[['season_id'=>2,'price'=>150]]]
            ]],
        ['id'=>'week','unit'=>'week','price'=>225,'stay_terms'=>['billing_basis'=>'fixed_nights','period_nights'=>7,'min_nights'=>7]],
        ['id'=>'month','unit'=>'month','price'=>650,'stay_terms'=>['billing_basis'=>'calendar_month']],
    ];
    $doc=llama_pricing_validate($doc);
    $nights=[['date'=>'2027-05-27','season_id'=>1,'values'=>[]],['date'=>'2027-05-28','season_id'=>2,'values'=>[]]];
    $result=llama_stay_estimate($doc,['id'=>10,'max_people'=>100],'2027-05-27','2027-05-29',51,1,$nights);
    $assert($result['known_subtotal']==275 && $result['lodging_complete'],'Tier and season resolve on each actual night');
    $week=[];for($i=1;$i<=7;$i++) $week[]=['date'=>sprintf('2027-06-%02d',$i),'season_id'=>null,'values'=>[]];
    $package=llama_stay_estimate($doc,['id'=>10],'2027-06-01','2027-06-08',2,1,$week,'week');
    $assert($package['known_subtotal']==225 && $package['lodging_complete'],'Exact weekly package chosen explicitly');
    $partial=llama_stay_estimate($doc,['id'=>10],'2027-06-01','2027-06-07',2,1,array_slice($week,0,6),'week');
    $assert(!$partial['lodging_complete'] && $partial['known_subtotal']==0,'No inferred proration');
    $month=llama_stay_estimate($doc,['id'=>10],'2027-06-01','2027-06-08',2,1,$week,'month');
    $assert(!$month['lodging_complete'],'No automatic calendar-month package calculation');
});

$check('Public fee details use authorized amounts without inferring unknown fees or discounts', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/public-fee-details.php';
    $doc=llama_pricing_empty();
    $doc['fee_policies']=[
        ['kind'=>'reservation','status'=>'required','basis'=>'reservation'],
        ['kind'=>'entrance','status'=>'required','basis'=>'pass','valid_days'=>7],
        ['kind'=>'extra_vehicle','status'=>'conditional','basis'=>'extra_vehicle_night','amount_source'=>'vehicle_rate','condition'=>'Additional vehicles','included_vehicles'=>1],
        ['kind'=>'tax','name'=>'Sales tax','status'=>'required','basis'=>'percent','amount'=>8.375,'tax_base'=>'lodging'],
        ['kind'=>'deposit','status'=>'required','basis'=>'stay','amount'=>100,'refundability'=>'refundable'],
        ['kind'=>'entrance','site_ids'=>[12],'status'=>'included','basis'=>'pass'],
        ['kind'=>'discount','discount_category'=>'senior','discount_target'=>'lodging','status'=>'conditional','condition'=>'Qualifying pass','basis'=>'percent','amount'=>50],
        ['kind'=>'service','name'=>'Private Site fee','site_ids'=>[99],'basis'=>'stay','amount'=>25]
    ];
    $doc=llama_pricing_validate($doc);
    $details=llama_public_fee_details($doc,['reservation_fee'=>8,'entrance_facility_fee'=>0,'extra_vehicle_fee'=>99,'discounts_available'=>['senior']],12,null,8.0);
    $fees=array_column($details['fees'],null,'name');
    $assert(str_contains($fees['Reservation / booking']['amount_label'],'$8'),'Uses existing Scout Report amount');
    $assert($fees['Entrance / facility']['amount_label']==='Included in rate','Included exception hides inherited fee amount');
    $assert(str_contains($fees['Extra vehicle']['amount_label'],'$8') && !str_contains($fees['Extra vehicle']['amount_label'],'99'),'Uses selected vehicle rate only');
    $assert(str_contains($fees['Sales tax']['amount_label'],'8.375%'),'Tax precision retained');
    $assert(in_array('Refundable deposit',$fees['Deposit']['details'],true),'Deposit remains identified as refundable');
    $assert(count($details['discounts'])===1 && $details['discounts'][0]['status']==='Conditional','Approved discount remains conditional');
    $assert(!str_contains(json_encode($details),'Private Site fee') && !str_contains(json_encode($details),'site_ids'),'Unrelated Site and selectors are not exposed');
    $unknown=llama_public_fee_details($doc,[]);
    $unknownFees=array_column($unknown['fees'],null,'name');
    $assert(str_contains($unknownFees['Reservation / booking']['amount_label'],'Amount not reported') && !$unknown['discounts'],'Unknown amount and discount remain unknown');
    $zero=llama_public_fee_details($doc,['entrance_facility_fee'=>0]);
    $assert(str_contains(array_column($zero['fees'],null,'name')['Entrance / facility']['amount_label'],'$0'),'Explicit zero is not missing');
    $doc['profile']['mode']='contact';
    $dormant=llama_public_fee_details($doc,[],12,null,8.0);
    $assert(str_contains(array_column($dormant['fees'],null,'name')['Extra vehicle']['amount_label'],'Amount not reported'),'Contact-only profile does not publish dormant vehicle prices');
});

$check('Seasonal fees and discount terms retain scope and do not become automatic charges', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/admin-fee-policies.php';
    $doc=llama_pricing_empty();
    $doc['fee_policies']=[
        ['id'=>'base','kind'=>'electricity','status'=>'required','basis'=>'night','amount'=>8],
        ['id'=>'summer','kind'=>'electricity','season_ids'=>[3],'status'=>'required','basis'=>'night','amount'=>12],
        ['id'=>'winter','kind'=>'electricity','season_ids'=>[4],'status'=>'included','basis'=>'night'],
        ['id'=>'site','kind'=>'electricity','site_ids'=>[10],'status'=>'included','basis'=>'night'],
        ['id'=>'site-summer','kind'=>'electricity','site_ids'=>[10],'season_ids'=>[3],'status'=>'required','basis'=>'night','amount'=>5],
        ['id'=>'pass','kind'=>'discount','name'=>'Access pass discount','discount_category'=>'disability_access','discount_target'=>'lodging',
            'status'=>'conditional','condition'=>'Qualifying pass and eligible Site','basis'=>'percent','amount'=>50],
        ['id'=>'annual','kind'=>'discount','name'=>'Annual pass entrance','discount_category'=>'annual_pass','discount_target'=>'entrance',
            'status'=>'conditional','condition'=>'Valid annual pass','basis'=>'percent','amount'=>100,'season_ids'=>[3]],
    ];
    $doc=llama_pricing_validate($doc);
    $assert(llama_fee_policies_for_target($doc)[0]['id']==='base','Normal Place fee remains the default');
    $assert(llama_fee_policies_for_target($doc,null,3)[0]['id']==='summer','Matching seasonal Place fee replaces normal fee');
    $assert(llama_fee_policies_for_target($doc,null,4)[0]['status']==='included','Seasonal included charge is not an extra amount');
    $assert(llama_fee_policies_for_target($doc,10,4)[0]['id']==='site','Site normal fee wins over Place seasonal fee');
    $assert(llama_fee_policies_for_target($doc,10,3)[0]['id']==='site-summer','Site-season override wins');
    $assert(count(llama_fee_policies_for_target($doc,11,3))===1,'Discount terms never enter charge list or unrelated Site');
    $assert(llama_discount_policies_for_target($doc,[])===[],'Unreported discount eligibility does not imply availability');
    $assert(llama_discount_policies_for_target($doc,['none','disability_access'])===[],'Explicit none is not a discount');
    $assert(count(llama_discount_policies_for_target($doc,['disability_access','annual_pass'],null,3))===2,'Approved categories expose matching discount terms only');
    $assert(count(llama_discount_policies_for_target($doc,['disability_access','annual_pass'],null,4))===1,'Seasonal discount not exposed outside its season');
    $assert(llama_pricing_decode(json_encode($doc,JSON_THROW_ON_ERROR))===$doc,'Seasonal fees and discount terms round trip');
    $question=llama_report_question('discounts_available');
    $assert(!array_diff(array_keys(llama_discount_policy_categories()),array_keys($question['options'])),'Discount category references must remain in canonical question');
    foreach ([
        ['kind'=>'electricity','season_ids'=>[3],'amount'=>15],
        ['kind'=>'discount','discount_category'=>'none','discount_target'=>'lodging','basis'=>'percent','amount'=>50],
        ['kind'=>'discount','discount_category'=>'senior','discount_target'=>'lodging','status'=>'required','basis'=>'percent','amount'=>50],
        ['kind'=>'discount','discount_category'=>'senior','discount_target'=>'lodging','basis'=>'percent','amount'=>101],
        ['kind'=>'electricity','season_ids'=>[-1]],
    ] as $bad) {
        $invalid=$doc;$invalid['fee_policies'][]=$bad;
        $rejected=false;try {llama_pricing_validate($invalid);} catch (InvalidArgumentException) {$rejected=true;}
        $assert($rejected,'Invalid or overlapping seasonal and discount policy must fail');
    }
});

$check('Fee policy editor preserves pricing and rejects ambiguous changes', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/admin-fee-policies.php';
    $doc=llama_pricing_empty();
    $doc['rows']=[['id'=>'night','unit'=>'night','price'=>37],['id'=>'vehicle','unit'=>'vehicle_night','price'=>8]];
    $doc['reservation_rules']=[['id'=>'minimum','name'=>'Minimum stay','minimum_nights'=>2]];
    $doc=llama_pricing_validate($doc);
    $before=admin_cpr_fee_snapshot($doc);
    $assert($before['editable'] && !$before['rows'],'No invented fee policies for existing Places');
    $next=admin_cpr_fee_merge($doc,['operation'=>'save','id'=>'','policy'=>[
        'kind'=>'reservation','name'=>'Online reservation','status'=>'conditional','basis'=>'reservation',
        'amount_source'=>'report','condition'=>'Only when booked online'
    ]]);
    $assert($next['rows']===$doc['rows'] && $next['reservation_rules']===$doc['reservation_rules'],'Existing rates and restrictions are unchanged');
    $id=$next['fee_policies'][0]['id'];
    $assert(admin_cpr_fee_snapshot($next)['version']!==$before['version'],'Revision changes after save');
    $assert($next['fee_policies'][0]['amount']===null,'Do not duplicate existing Scout Report amount');
    $edited=admin_cpr_fee_merge($next,['operation'=>'save','id'=>$id,'policy'=>[
        'kind'=>'reservation','name'=>'Online reservation','status'=>'included','basis'=>'reservation','site_ids'=>[12,13]
    ]]);
    $assert($edited['fee_policies'][0]['id']===$id && $edited['fee_policies'][0]['site_ids']===[12,13],'Policy edit retains identity and explicit scope');
    $removed=admin_cpr_fee_merge($edited,['operation'=>'delete','id'=>$id]);
    $assert($removed===$doc,'Removing the policy leaves prior rate document intact');
    foreach ([
        ['operation'=>'delete','id'=>'missing'],
        ['operation'=>'save','id'=>'','policy'=>['kind'=>'reservation','amount'=>8]],
        ['operation'=>'save','id'=>'','policy'=>['kind'=>'reservation']],
    ] as $bad) {
        $rejected=false;try {admin_cpr_fee_merge($next,$bad);} catch (InvalidArgumentException) {$rejected=true;}
        $assert($rejected,'Missing policy or duplicated charge must be rejected');
    }
    $assert(!admin_cpr_fee_snapshot($doc+['invalid'=>true])['editable'],'Invalid pricing cannot be edited');
    $root=dirname(__DIR__);
    $php=file_get_contents($root.'/admin/campsite-pricing.php');
    $js=file_get_contents($root.'/js/admin/campsite-pricing.js');
    $assert(str_contains($php,"'save-fee-policy'") && str_contains($php,'admin_cpr_save_fee_policy('),'Uses protected pricing endpoint');
    $assert(str_contains($js,'fee_version:state.feePolicies.version') && str_contains($js,'feeSites=selectedIds()'),'Editor uses revision and existing Site picker');
});

$check('Fee policies reuse reported charges and distinguish billing, tax and deposit terms', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/place-pricing.php';
    $doc=llama_pricing_empty();
    $doc['rows']=[['id'=>'night','name'=>'Nightly','unit'=>'night','price'=>37],['id'=>'vehicle','unit'=>'vehicle_night','price'=>8]];
    $doc=llama_pricing_validate($doc);
    $old=$doc;
    $doc['fee_policies']=[
        ['id'=>'booking','kind'=>'reservation','status'=>'conditional','basis'=>'reservation','condition'=>'Only when a reservation is made'],
        ['id'=>'entry','kind'=>'entrance','status'=>'required','basis'=>'pass','valid_days'=>7],
        ['id'=>'vehicles','kind'=>'extra_vehicle','status'=>'conditional','basis'=>'extra_vehicle_night','amount_source'=>'vehicle_rate','included_vehicles'=>1,'condition'=>'Additional vehicles beyond included allowance'],
        ['id'=>'electric','kind'=>'electricity','status'=>'conditional','basis'=>'kwh','amount'=>0.15,'condition'=>'Metered electric usage'],
        ['id'=>'tax','kind'=>'tax','name'=>'Lodging tax','status'=>'required','basis'=>'percent','amount'=>8.375,'tax_base'=>'lodging'],
        ['id'=>'tax2','kind'=>'tax','name'=>'Local sales tax','status'=>'unknown','basis'=>'percent'],
        ['id'=>'deposit','kind'=>'deposit','status'=>'required','basis'=>'stay','amount'=>100,'refundability'=>'refundable'],
        ['id'=>'site-entry','kind'=>'entrance','site_ids'=>[12],'status'=>'included','basis'=>'pass'],
        ['id'=>'permit','kind'=>'permit','status'=>'required','basis'=>'pass','amount'=>180,'valid_days'=>180],
    ];
    $clean=llama_pricing_validate($doc);
    $assert($clean['rows']===$old['rows'],'Fee policies must not change nightly or extra vehicle prices');
    $assert($clean['fee_policies'][0]['amount']===null && $clean['fee_policies'][0]['amount_source']==='report','Booking amount remains canonical in Scout Report');
    $assert($clean['fee_policies'][2]['amount']===null && $clean['fee_policies'][2]['amount_source']==='vehicle_rate','Vehicle surcharge must reference existing rate');
    $assert($clean['fee_policies'][4]['amount']===8.375,'Tax percentage retains published precision');
    $assert($clean['fee_policies'][5]['amount']===null,'Unknown tax is not zero');
    $assert($clean['fee_policies'][6]['refundability']==='refundable','Deposit remains a separate refundable charge');
    $place=llama_fee_policies_for_target($clean);
    $site=llama_fee_policies_for_target($clean,12);
    $assert(count($place)===8 && count($site)===8,'Site policy replaces only corresponding Place policy');
    $assert(in_array('site-entry',array_column($site,'id'),true) && !in_array('entry',array_column($site,'id'),true),'Site entrance exception wins');
    $assert(!in_array('site-entry',array_column($place,'id'),true),'Site exception does not enter Place-wide policy');
    $assert(llama_pricing_decode(json_encode($clean,JSON_THROW_ON_ERROR))===$clean,'Fee policies round trip');
    $assert(!isset(llama_pricing_validate($old)['fee_policies']),'Legacy rate document remains unchanged');
    foreach ([
        [['kind'=>'reservation','amount'=>8]],
        [['kind'=>'extra_vehicle','amount_source'=>'vehicle_rate','basis'=>'stay']],
        [['kind'=>'tax','basis'=>'percent','amount'=>101]],
        [['kind'=>'electricity','status'=>'included','amount'=>10]],
        [['kind'=>'deposit','status'=>'conditional']],
        [['kind'=>'entrance'],['kind'=>'entrance_parking','site_ids'=>[12]]],
        [['kind'=>'utility_bundle'],['kind'=>'electricity']],
        [['kind'=>'tax','name'=>'Local tax'],['kind'=>'tax','name'=>'local TAX']],
        [['kind'=>'reservation','site_ids'=>[12,13]],['kind'=>'reservation','site_ids'=>[13,14]]],
    ] as $bad) {
        $rejected=false;try { llama_fee_policies_validate($bad); } catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Ambiguous or invalid fee policy must fail');
    }
});

$check('Extended-stay billing terms and rates preserve nightly pricing and distinguish packages', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/admin-occupancy-pricing.php';
    $doc=llama_pricing_empty();
    $doc['rows']=[['id'=>'night','name'=>'Nightly','unit'=>'night','price'=>40]];
    $doc=llama_pricing_validate($doc);
    $monthly=['operation'=>'save','id'=>'','extended_flat'=>true,'site_ids'=>[],'unit'=>'month','name'=>'Monthly',
        'schedule'=>['price'=>650,'seasons'=>[['season_id'=>3,'price'=>800]]],
        'stay_terms'=>['billing_basis'=>'calendar_month','min_nights'=>28]];
    $next=admin_cpr_occupancy_merge($doc,$monthly);
    $assert($next['rows'][0]===$doc['rows'][0],'Monthly pricing must not replace nightly rates');
    $assert($next['rows'][1]['match']['site_ids']===[],'Place-wide rates work without attached Sites');
    $weekly=['operation'=>'save','id'=>'','extended_flat'=>true,'site_ids'=>[12,13],'unit'=>'week','name'=>'Weekly',
        'schedule'=>['price'=>225],
        'stay_terms'=>['billing_basis'=>'fixed_nights','period_nights'=>7,'min_nights'=>7]];
    $next=admin_cpr_occupancy_merge($next,$weekly);
    $assert(count(admin_cpr_occupancy_snapshot($next)['extended'])===2,'Both extended rate types are editable');
    $assert(llama_pricing_for_site($next,['id'=>12],'2027-05-24')['amount']===40.0,'Nightly amount remains intact');
    $week=llama_pricing_for_site($next,['id'=>12],'2027-05-24','week');
    $assert($week['amount']===225.0 && $week['stay_terms']['period_nights']===7,'Weekly amount is a seven-night package, not nightly');
    $month=llama_pricing_for_site($next,['id'=>13],'2027-05-24','month');
    $assert($month['amount']===650.0 && $month['stay_terms']['billing_basis']==='calendar_month','Calendar month retained without assuming 30 nights');
    $matrix=llama_pricing_public_matrix($next,[],[12=>'A',13=>'B']);
    $assert(str_contains(json_encode($matrix),'Per calendar month'),'Public matrix explains billing period');
    $assert(llama_pricing_decode(json_encode($next,JSON_THROW_ON_ERROR))===$next,'Extended terms survive document round trip');
    $monthly['id']=$next['rows'][1]['id'];
    $monthly['stay_terms']=['billing_basis'=>'fixed_nights','period_nights'=>30,'min_nights'=>30];
    $edited=admin_cpr_occupancy_merge($next,$monthly);
    $assert($edited['rows'][1]['stay_terms']['period_nights']===30 && $edited['rows'][2]===$next['rows'][2],'Thirty-night rate is separate from calendar month');
    $removed=admin_cpr_occupancy_merge($edited,['operation'=>'delete','id'=>$monthly['id'],'extended_flat'=>true]);
    $assert(count($removed['rows'])===2 && $removed['rows'][0]===$doc['rows'][0],'Delete only the chosen extended rate');
    foreach ([
        ['billing_basis'=>'fixed_nights','period_nights'=>8],
        ['billing_basis'=>'calendar_month'],
        ['billing_basis'=>'unknown','min_nights'=>10,'max_nights'=>5],
    ] as $invalid) {
        $rejected=false;try { llama_pricing_stay_terms($invalid,'week'); } catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Invalid extended billing terms must fail');
    }
});

$check('Group-size editor preserves other rates and requires explicit flat conversion', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/admin-occupancy-pricing.php';
    $doc=llama_pricing_empty();
    $doc['rows']=[
        ['id'=>'flat-a','name'=>'Site A','unit'=>'night','match'=>['site_ids'=>[10],'site_selection'=>true],'price'=>75],
        ['id'=>'flat-b','name'=>'Site B','unit'=>'night','match'=>['site_ids'=>[11],'site_selection'=>true],'price'=>50],
        ['id'=>'vehicle','name'=>'Extra vehicle','unit'=>'vehicle_night','match'=>['site_ids'=>[10],'site_selection'=>true],'price'=>8]
    ];
    $doc=llama_pricing_validate($doc);
    $change=['operation'=>'save','id'=>'','site_ids'=>[10],'unit'=>'night','name'=>'Site A groups','tiers'=>[
        ['min_people'=>1,'max_people'=>50,'price'=>75],
        ['min_people'=>51,'max_people'=>null,'price'=>125]
    ]];
    $rejected=false; try { admin_cpr_occupancy_merge($doc,$change); } catch (InvalidArgumentException) { $rejected=true; }
    $assert($rejected,'Existing flat rate must not be silently replaced');
    $change['id']='flat-a'; $change['convert_flat']=true;
    $next=admin_cpr_occupancy_merge($doc,$change);
    $assert($next['rows'][1]===$doc['rows'][1] && $next['rows'][2]===$doc['rows'][2],'Unrelated flat rate and vehicle fee must remain unchanged');
    $assert(llama_pricing_for_site($next,['id'=>10,'max_people'=>100],'2027-05-24','night',51)['amount']===125.0,'Converted Site resolves upper tier');
    $assert(llama_pricing_for_site($next,['id'=>11],'2027-05-24')['amount']===50.0,'Other Site remains flat priced');
    $assert(admin_cpr_occupancy_snapshot($next)['version']!==admin_cpr_occupancy_snapshot($doc)['version'],'Pricing revision changes');
    $change['site_ids']=[11];
    $rejected=false; try { admin_cpr_occupancy_merge($doc,$change); } catch (InvalidArgumentException) { $rejected=true; }
    $assert($rejected,'Conversion cannot silently reassign Sites');
    $removed=admin_cpr_occupancy_merge($next,['operation'=>'delete','id'=>'flat-a']);
    $assert(count($removed['rows'])===2 && $removed['rows'][0]===$doc['rows'][1],'Deleting tiers does not remove other rates');
    $change['id']=''; $change['convert_flat']=false; $change['site_ids']=[12,13];
    $shared=admin_cpr_occupancy_merge($doc,$change);
    $assert(count($shared['rows'])===4 && $shared['rows'][3]['match']['site_ids']===[12,13] && $shared['rows'][3]['match']['site_override'],'Multiple Sites share one explicit tier schedule');
});

$check('Occupancy tiers resolve group-size rates, preserve flat rates and guard existing editors', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/admin-campsite-pricing.php';
    $doc=llama_pricing_empty();
    $doc['holidays']=[['id'=>'h','name'=>'Holiday','start'=>'2027-05-28','end'=>'2027-05-30','recurring'=>false]];
    $doc['rows']=[
        ['id'=>'group','name'=>'Group Site A','unit'=>'night','match'=>['site_ids'=>[10],'site_selection'=>true],
            'occupancy_tiers'=>[
                ['min_people'=>1,'max_people'=>50,'price'=>75,'weekend_price'=>80,'holiday_prices'=>['h'=>90],
                    'seasons'=>[['season_id'=>2,'price'=>100]]],
                ['min_people'=>51,'max_people'=>null,'price'=>125,'weekend_price'=>130,'holiday_prices'=>['h'=>150],
                    'seasons'=>[['season_id'=>2,'price'=>150]]],
            ]],
        ['id'=>'flat','name'=>'Group Site B','unit'=>'night','match'=>['site_ids'=>[11],'site_selection'=>true],'price'=>50]
    ];
    $doc=llama_pricing_validate($doc);
    $a=['id'=>10,'max_people'=>100];
    $b=['id'=>11,'max_people'=>100];
    $range=llama_pricing_for_site($doc,$a,'2027-05-24');
    $assert($range['state']==='priced' && $range['minimum']===75.0 && $range['maximum']===125.0 && $range['amount']===null,'Unknown occupancy yields a range, not a quote');
    $assert(llama_pricing_for_site($doc,$a,'2027-05-24','night',50)['amount']===75.0,'50 people use first tier');
    $assert(llama_pricing_for_site($doc,$a,'2027-05-24','night',51)['amount']===125.0,'51 people use second tier');
    $assert(llama_pricing_for_site($doc,$a,'2027-05-24','night',101)['state']==='unknown','Over-capacity group has no tier quote');
    $assert(llama_pricing_for_site($doc,$a,'2027-05-28','night',51)['amount']===150.0,'Holiday override applies inside tier');
    $assert(llama_pricing_for_site($doc,$a,'2027-06-04','night',50)['amount']===80.0,'Weekend price applies inside tier');
    $seasonal=$doc; $seasonal['_season_id']=2;
    $assert(llama_pricing_for_site($seasonal,$a,'2027-06-04','night',51)['amount']===150.0,'Seasonal fallback applies inside tier');
    $assert(llama_pricing_for_site($doc,$b,'2027-05-24','night',51)['amount']===50.0,'Other group Site retains its independent flat rate');
    $assert(llama_pricing_decode(json_encode($doc,JSON_THROW_ON_ERROR))===$doc,'Tier schedule round-trips without losing data');
    $matrix=llama_pricing_public_matrix($doc,[],[10=>'A',11=>'B']);
    $assert(count($matrix['base']['rows'])===3,'Public matrix separates group sizes and flat rates');
    $restricted=llama_pricing_public_matrix($doc,[],[11=>'B']);
    $assert(count($restricted['base']['rows'])===1,'Private Site tiers cannot leak into public matrix');
    [, $conflict]=admin_cpr_resolve_season_rates($doc,$a,'night',[['id'=>2]]);
    $assert($conflict,'Legacy flat editor must not edit a tiered schedule');
    foreach ([50,52] as $badMin) {
        $bad=$doc; $bad['rows'][0]['occupancy_tiers'][1]['min_people']=$badMin;
        $rejected=false; try { llama_pricing_validate($bad); } catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Overlapping or gapped group sizes must be rejected');
    }
    $bad=$doc; $bad['rows'][0]['price']=50;
    $rejected=false; try { llama_pricing_validate($bad); } catch (InvalidArgumentException) { $rejected=true; }
    $assert($rejected,'Mixing flat and tier pricing on one row must fail');
});

$check('Public reservation requirements preserve Site scope and hide restricted selectors', static function () use ($assert): void {
    $root=dirname(__DIR__);
    require_once $root.'/app/place-pricing.php';
    $doc=llama_pricing_empty();
    $doc['reservation_rules']=[
        ['id'=>'base','name'=>'Place weekend','when'=>'weekdays','weekdays'=>[5,6],'minimum_nights'=>2],
        ['id'=>'site','name'=>'Site exception','site_ids'=>[12],'minimum_nights'=>1,'overrides'=>['base']],
        ['id'=>'private','name'=>'Other Site private rule','site_ids'=>[99],'minimum_nights'=>3],
        ['id'=>'archived','name'=>'Archived requirement','season_ids'=>[7],'minimum_nights'=>4],
        ['id'=>'season','name'=>'Peak requirement','season_ids'=>[8],'minimum_nights'=>3],
    ];
    $doc=llama_pricing_validate($doc);
    $seasons=[['id'=>7,'name'=>'Old','is_active'=>0],['id'=>8,'name'=>'Peak','is_active'=>1]];
    $place=llama_reservation_public_requirements($doc,$seasons);
    $site=llama_reservation_public_requirements($doc,$seasons,12);
    $assert(count($place)===2 && count($site)===3,'Place and selected Site requirements must stay scoped');
    $assert(!str_contains(json_encode($site),'Other Site private rule') && !str_contains(json_encode($site),'Archived requirement'),'Other Site and archived rules excluded');
    $assert(!str_contains(json_encode($site),'site_ids') && !str_contains(json_encode($site),'season_ids'),'No raw selectors in public output');
    $privateDoc=$doc;
    $privateDoc['reservation_rules'][0]['notes']='Screenshot 1: internal research evidence';
    $public=llama_reservation_public_requirements($privateDoc,$seasons,12);
    $assert(!str_contains(json_encode($public),'Screenshot 1') && !array_key_exists('notes',$public[0]),'Research notes never enter public output');
    $assert(llama_reservation_public_description(['when'=>'weekdays','trigger'=>'any_night','weekdays'=>[5,6],'require_together'=>true,'minimum_nights'=>null])==='Friday and Saturday nights must be reserved together.','Plain weekend requirement without duplicated conditions');
    $assert(str_contains(llama_reservation_public_description(['when'=>'holiday','trigger'=>'any_night','weekdays'=>[],'require_together'=>true,'minimum_nights'=>null,'holiday_block'=>'three_night_weekend']),'Thursday through Saturday nights'),'Holiday weekend uses plain customer wording');
    $exception=array_values(array_filter($site,static fn($r)=>$r['name']==='Site exception'))[0];
    $assert($exception['scope']==='Site-specific' && $exception['replaces']===['Place weekend'],'Site exception identifies inherited requirement');
    $assert(llama_reservation_public_requirements(['invalid'=>true],[])===[],'Invalid pricing cannot publish requirements');
    $js=file_get_contents($root.'/js/place-campsites.js');
    $assert(str_contains($js,'data-site-reservation-requirements') && str_contains($js,'occupancyPill(site)'),'Site detail retains occupancy signal and requirement mount');
    $partial=file_get_contents($root.'/partials/place/reservation-requirements.php');
    $assert(str_contains($partial,'empty($placeReportCanViewCommunity)'),'Place detail requires Complete Access');
});

$check('Reservation exception precedence is explicit, scoped and date-sensitive', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/place-pricing.php';
    $doc=llama_pricing_empty();
    $doc['holidays']=[['id'=>'memorial','name'=>'Memorial weekend','start'=>'2027-05-28','end'=>'2027-05-30','recurring'=>false]];
    $doc['reservation_rules']=[
        ['id'=>'weekend','name'=>'Weekend','when'=>'weekdays','weekdays'=>[5,6],'require_together'=>true,'minimum_nights'=>2],
        ['id'=>'holiday','name'=>'Holiday exception','when'=>'holiday','holiday_ids'=>['memorial'],'minimum_nights'=>3,'require_together'=>true,'overrides'=>['weekend']],
        ['id'=>'late','name'=>'Late season','season_ids'=>[9],'minimum_nights'=>1,'overrides'=>['weekend']],
        ['id'=>'site','name'=>'Site 12 minimum','site_ids'=>[12],'minimum_nights'=>4],
        ['id'=>'waiver','name'=>'Waive weekend for Site 13','site_ids'=>[13],'when'=>'weekdays','weekdays'=>[5,6],'overrides'=>['weekend']],
        ['id'=>'arrival','name'=>'Sunday arrivals','when'=>'weekdays','weekdays'=>[7],'trigger'=>'arrival','minimum_nights'=>2]
    ];
    $doc=llama_pricing_validate($doc);
    $normal=llama_reservation_rules_for_night($doc,11,1,'2027-05-21','2027-05-21');
    $assert($normal['minimum_nights']===2 && !$normal['suppressed'],'Normal weekend retains two nights');
    $holiday=llama_reservation_rules_for_night($doc,11,1,'2027-05-28','2027-05-28');
    $assert($holiday['minimum_nights']===3 && $holiday['suppressed']===['weekend'=>'holiday'],'Holiday replaces only named weekend rule');
    $other=llama_reservation_rules_for_night($doc,12,1,'2027-05-28','2027-05-28');
    $assert($other['minimum_nights']===4 && in_array('site',array_column($other['active'],'id'),true),'Unrelated Site requirement remains active');
    $later=llama_reservation_rules_for_night($doc,11,1,'2027-06-04','2027-05-28');
    $assert($later['minimum_nights']===2 && !$later['suppressed'],'Holiday cannot waive an unrelated later weekend in the same stay');
    $late=llama_reservation_rules_for_night($doc,11,9,'2027-10-15','2027-10-15');
    $assert($late['minimum_nights']===1 && isset($late['suppressed']['weekend']),'Season-specific relaxation applies only in assigned season');
    $waived=llama_reservation_rules_for_night($doc,13,1,'2027-05-21','2027-05-21');
    $assert($waived['minimum_nights']===null && isset($waived['suppressed']['weekend']),'Explicit waiver need not invent minimum nights');
    $arrive=llama_reservation_rules_for_night($doc,11,1,'2027-06-06','2027-06-06');
    $pass=llama_reservation_rules_for_night($doc,11,1,'2027-06-06','2027-06-05');
    $assert($arrive['minimum_nights']===2 && $pass['minimum_nights']===null,'Arrival-trigger rule does not apply on later stay nights');
    $reordered=$doc;
    $reordered['reservation_rules']=array_reverse($doc['reservation_rules']);
    $assert(llama_reservation_rules_for_night($reordered,12,1,'2027-05-28','2027-05-28')===$other,'Precedence independent of storage order');
    $assert(llama_pricing_decode(json_encode($doc,JSON_THROW_ON_ERROR))===$doc,'Overrides survive document round-trip');
    foreach ([
        [['id'=>'a','name'=>'Missing','overrides'=>['missing']]],
        [['id'=>'a','name'=>'Self','overrides'=>['a']]],
        [['id'=>'a','name'=>'Cycle A','overrides'=>['b']],['id'=>'b','name'=>'Cycle B','overrides'=>['a']]],
    ] as $invalidRules) {
        $bad=llama_pricing_empty();
        $bad['reservation_rules']=$invalidRules;
        $rejected=false;
        try { llama_pricing_validate($bad); } catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Missing or circular override reference must fail');
    }
    $chain=llama_pricing_empty();
    $chain['reservation_rules']=[
        ['id'=>'base','name'=>'Base','minimum_nights'=>2],
        ['id'=>'middle','name'=>'Middle','minimum_nights'=>3,'overrides'=>['base']],
        ['id'=>'top','name'=>'Top','minimum_nights'=>1,'overrides'=>['middle']]
    ];
    $chain=llama_pricing_validate($chain);
    $result=llama_reservation_rules_for_night($chain,null,null,'2027-05-28','2027-05-28');
    $assert($result['minimum_nights']===2 && $result['suppressed']===['middle'=>'top'],'Suppressed rule cannot waive another requirement');
});

$check('Reservation editor uses canonical pricing document and revision protection', static function () use ($assert): void {
    $root=dirname(__DIR__);
    require_once $root.'/app/admin-reservation-rules.php';
    $doc=llama_pricing_empty();
    $before=llama_admin_reservation_snapshot($doc);
    $assert($before['editable'] && $before['rules']===[],'Legacy document has no invented requirements');
    $doc['reservation_rules']=[['name'=>'Weekend','when'=>'weekdays','weekdays'=>[6,7],'minimum_nights'=>2,'require_together'=>true,'site_ids'=>[4,8]]];
    $doc=llama_pricing_validate($doc);
    $after=llama_admin_reservation_snapshot($doc);
    $assert($before['version']!==$after['version'] && count($after['descriptions'])===1,'Rules have independent revision and description');
    $doc['holidays']=[['id'=>'h','name'=>'Holiday','start'=>'2027-05-28','end'=>'2027-05-30','recurring'=>false]];
    $assert(llama_admin_reservation_snapshot($doc)['version']!==$after['version'],'Holiday edits invalidate rule editor revision');
    $doc['invalid']=true;
    $assert(!llama_admin_reservation_snapshot($doc)['editable'],'Invalid rate documents are read-only');
    $php=file_get_contents($root.'/admin/campsite-pricing.php');
    $js=file_get_contents($root.'/js/admin/campsite-pricing.js');
    $assert(str_contains($php,"'save-reservation-rule'") && str_contains($php,'llama_admin_reservation_save('),'Rule write uses the authorized pricing endpoint');
    $assert(str_contains($js,'state.bulkIds') && str_contains($js,'rule_version:state.reservationRules.version'),'Existing Site selections and revision are reused');
});

$check('Reservation rules preserve flexible night blocks and holiday minimums independently from prices', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/place-pricing.php';
    $doc=llama_pricing_empty();
    $doc['holidays']=[['id'=>'memorial','name'=>'Memorial weekend','start'=>'2027-05-28','end'=>'2027-05-30','recurring'=>false]];
    $doc['reservation_rules']=[
        ['id'=>'fri','name'=>'Friday and Saturday','when'=>'weekdays','weekdays'=>[5,6],'require_together'=>true,'site_ids'=>[11,12]],
        ['id'=>'sat','name'=>'Saturday and Sunday','when'=>'weekdays','weekdays'=>[6,7],'require_together'=>true,'site_ids'=>[13]],
        ['id'=>'full','name'=>'Three-night weekend','when'=>'weekdays','weekdays'=>[5,6,7],'require_together'=>true,'minimum_nights'=>3,'season_ids'=>[2]],
        ['id'=>'cross','name'=>'Sunday and Monday','when'=>'weekdays','weekdays'=>[1,7],'require_together'=>true],
        ['id'=>'holiday-min','name'=>'Holiday minimum','when'=>'holiday','holiday_ids'=>['memorial'],'minimum_nights'=>2],
        ['id'=>'holiday-block','name'=>'Holiday block','when'=>'holiday','holiday_ids'=>['memorial'],'require_together'=>true],
        ['id'=>'event','name'=>'Event','when'=>'dates','period'=>['start'=>'2027-09-01','end'=>'2027-09-05'],'minimum_nights'=>3,'trigger'=>'arrival'],
        ['id'=>'long','name'=>'Monthly stay minimum','minimum_nights'=>30]
    ];
    $clean=llama_pricing_validate($doc);
    $assert(count($clean['reservation_rules'])===8,'All rule types must survive validation');
    $assert($clean['weekend_days']===[5,6],'Reservation nights must not change weekend pricing');
    $assert(llama_pricing_decode(json_encode($clean,JSON_THROW_ON_ERROR))===$clean,'Rule document must round-trip');
    $assert(str_contains(llama_reservation_rule_description($clean['reservation_rules'][3],$clean['holidays']),'Sunday, Monday nights must be reserved together'),'Cross-week blocks must read in chronological order');
    $assert(str_contains(llama_reservation_rule_description($clean['reservation_rules'][4],$clean['holidays']),'Minimum 2 consecutive nights'),'Holiday minimum is not hardcoded');
    $assert(str_contains(llama_reservation_rule_description($clean['reservation_rules'][5],$clean['holidays']),'All nights'),'Required holiday block is distinct from minimum stay');
    $assert(!array_key_exists('reservation_rules',llama_pricing_validate(llama_pricing_empty())),'Old documents retain their original structure');
    foreach ([
        ['name'=>'Bad block','when'=>'weekdays','weekdays'=>[2,5],'require_together'=>true],
        ['name'=>'Missing holiday','when'=>'holiday','holiday_ids'=>['missing'],'minimum_nights'=>2],
        ['name'=>'Bad Site','site_ids'=>[-1],'minimum_nights'=>2],
        ['name'=>'No requirement'],
        ['name'=>'Zero minimum','minimum_nights'=>0]
    ] as $bad) {
        $invalid=$doc;
        $invalid['reservation_rules']=[$bad];
        $rejected=false;
        try { llama_pricing_validate($invalid); } catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Invalid reservation rule was accepted: '.$bad['name']);
    }
    $missing=$clean;
    $missing['holidays']=[];
    $rejected=false;
    try { llama_pricing_validate($missing); } catch (InvalidArgumentException) { $rejected=true; }
    $assert($rejected,'Deleting a referenced holiday must not silently discard restrictions');
});

$check('Managed calendar replaces only duplicate public dates and preserves legacy fallback', static function () use ($assert): void {
    $root = dirname(__DIR__);
    require_once $root . '/app/operating-calendar.php';
    $assert(!llama_operating_calendar_has_dated_seasons([]), 'No seasons must retain legacy dates');
    $assert(!llama_operating_calendar_has_dated_seasons([['id'=>1,'is_active'=>1,'is_recurring'=>1]]), 'Undated manual season must retain legacy dates');
    $assert(!llama_operating_calendar_has_dated_seasons([['id'=>1,'is_active'=>0,'start_mmdd'=>'04-01','end_mmdd'=>'10-31']]), 'Archived dates must not replace legacy dates');
    $assert(llama_operating_calendar_has_dated_seasons([['id'=>1,'start_mmdd'=>'04-01','end_mmdd'=>'10-31']]), 'Recurring dates establish managed schedule');
    $assert(llama_operating_calendar_has_dated_seasons([['id'=>1,'is_recurring'=>0,'starts_on'=>'2027-04-01','ends_on'=>'2027-10-31']]), 'Year-specific dates establish managed schedule');
    $report = file_get_contents($root . '/partials/place-report/read-only.php');
    $assert(str_contains($report, "&& !empty(\$placeManagedOperatingCalendar)") && str_contains($report, "['seasonal_closure', 'season_begins', 'season_ends']"), 'Only managed calendar suppresses duplicate public fields');
});

$check('Operating calendar palette distinguishes reported booking methods and closures', static function () use ($assert): void {
    $root=dirname(__DIR__);
    $css=file_get_contents($root.'/css/site/features/operating-calendar.css');
    foreach (['.oc-scheduled, .oc-reservable'=>'#4E8B68','.oc-first_come'=>'#C68A2B',
        '.oc-verified_closed'=>'#C65454','.oc-season_closed'=>'#5B616E', '.oc-peak'=>'#4E8B68', '.oc-off_peak'=>'#4685A8', '.oc-fcfs'=>'#C68A2B'] as $selector=>$color) {
        $assert(str_contains($css,$selector.' { fill:'.$color.'; background:'.$color.'; }'),
            'Calendar timeline and legend must share the approved color for '.$selector);
    }
    require_once $root.'/app/operating-calendar.php';
    $seasons=[
        ['id'=>1,'name'=>'Closed','is_active'=>1,'is_recurring'=>0,'starts_on'=>'2027-01-01','ends_on'=>'2027-04-29'],
        ['id'=>2,'name'=>'Peak Season','is_active'=>1,'is_recurring'=>0,'starts_on'=>'2027-04-30','ends_on'=>'2027-10-10'],
    ];
    $calendar=llama_operating_calendar_year($seasons,[1=>['method'=>'first_come'],2=>['method'=>'reservable']],null,2027,'2027-01-01');
    $assert($calendar['segments'][0]['state']==='season_closed' && $calendar['segments'][0]['method']===null,
        'Closed closes even when an old booking method exists');
    $assert($calendar['segments'][1]['type']==='peak' && $calendar['segments'][1]['method']==='reservable','Peak season keeps explicit booking facts');
    $plain=llama_operating_calendar_year($seasons,[],null,2027,'2027-01-01');
    $assert($plain['first']==='2027-04-30' && $plain['scheduled_days']===164, 'Only open days are counted');
    $assert($plain['segments'][2]['state']==='season_closed' && $plain['segments'][2]['name']==='No published season', 'Managed gaps are closed');
    $fcfs=$seasons;
    $fcfs[1]['name']='FCFS Season';
    $result=llama_operating_calendar_year($fcfs,[],null,2027,'2027-01-01');
    $assert($result['segments'][1]['type']==='fcfs' && $result['segments'][1]['method']==='first_come','Canonical FCFS needs no extra booking answer');
    $offPeak=$seasons;
    $offPeak[1]['name']='Off-Peak Season';
    $offPeakCalendar=llama_operating_calendar_year($offPeak,[2=>['method'=>'reservable']],null,2027,'2027-01-01');
    $assert($offPeakCalendar['segments'][1]['type']==='off_peak' && $offPeakCalendar['segments'][1]['state']==='scheduled' && $offPeakCalendar['segments'][1]['method']==='reservable','Off-Peak stays open and keeps booking policy');
    $assert($offPeakCalendar['scheduled_days']===$calendar['scheduled_days'],'Off-Peak and Peak count equally as operating days');
    $assert(llama_season_effective_site_status($offPeak[1],true,'open')==='open','Off-Peak does not close Sites');
    $assert(llama_season_operating_type(['name'=>'Operating season'])===null,'Legacy imports must not invent a booking method');
    $assert(llama_season_operating_type(['name'=>'  CLOSED  ' ])==='closed','Normalize existing case and whitespace');
});

$check('Operating calendar preserves gaps, verified closure precedence, and Place scope', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/operating-calendar.php';
    $seasons = [
        ['id'=>1,'name'=>'Early','is_active'=>1,'is_recurring'=>0,'starts_on'=>'2027-04-23','ends_on'=>'2027-05-06'],
        ['id'=>2,'name'=>'Peak','is_active'=>1,'is_recurring'=>0,'starts_on'=>'2027-05-09','ends_on'=>'2027-10-31'],
        ['id'=>3,'name'=>'Winter closure','is_active'=>1,'is_recurring'=>0,'starts_on'=>'2027-11-01','ends_on'=>'2027-12-31'],
    ];
    $facts=[1=>['method'=>'first_come'],2=>['method'=>'reservable'],3=>['closed'=>true]];
    $closure=['status'=>'temporary','closure_began'=>'2027-07-01','expected_reopening'=>'2027-07-04'];
    $calendar=llama_operating_calendar_year($seasons,$facts,$closure,2027,'2027-06-01');
    $assert($calendar['first']==='2027-04-23' && $calendar['last']==='2027-10-31','Operating window uses saved seasons, not questionnaire dates');
    $assert($calendar['scheduled_days']===190,'Scheduled count must exclude gaps and normally closed seasons');
    $segments=$calendar['segments'];
    $gap=array_values(array_filter($segments,static fn($s)=>$s['start']==='2027-05-07'));
    $assert(count($gap)===1 && $gap[0]['state']==='season_closed' && $gap[0]['days']===2,'Gaps in a managed operating calendar are closed');
    $verified=array_values(array_filter($segments,static fn($s)=>$s['state']==='verified_closed'));
    $assert(count($verified)===1 && $verified[0]['days']===3 && $verified[0]['end']==='2027-07-03','Verified closure overrides normal operations; reopening day excluded');
    $assert(array_sum(array_column($segments,'days'))===365,'No missing calendar days');
    $winter=[['id'=>4,'name'=>'Winter','is_active'=>1,'is_recurring'=>1,'start_mmdd'=>'11-01','end_mmdd'=>'02-29']];
    $leap=llama_operating_calendar_year($winter,[],null,2028,'2028-01-01');
    $assert($leap['days']===366 && $leap['scheduled_days']===121,'Recurring winter season crosses New Year and includes leap day');
    $unknown=llama_operating_calendar_year([],[],null,2027,'2027-01-01');
    $assert($unknown['first']===null && $unknown['segments'][0]['state']==='unreported','Unpublished calendar does not imply closure');
    $undated=llama_operating_calendar_year([],[],['status'=>'permanent'],2027,'2027-07-01');
    $assert($undated['segments'][0]['state']==='unreported' && $undated['segments'][1]['start']==='2027-07-01','Undated closure must not invent historical start');
});

$check('Map operating status follows the same Place calendar as Rates & Closures', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/closure-map-status.php';
    $seasons=[
        ['id'=>1,'name'=>'FCFS Season','is_active'=>1,'start_mmdd'=>'05-01','end_mmdd'=>'05-14'],
        ['id'=>2,'name'=>'Peak Season','is_active'=>1,'start_mmdd'=>'05-15','end_mmdd'=>'09-15'],
        ['id'=>3,'name'=>'FCFS Season','is_active'=>1,'start_mmdd'=>'09-16','end_mmdd'=>'10-31'],
        ['id'=>4,'name'=>'Closed','is_active'=>1,'start_mmdd'=>'11-01','end_mmdd'=>'12-31'],
    ];
    $assert(llama_closure_map_schedule_status($seasons,[],'2026-12-08')==='seasonal','Closed closes map Place');
    $assert(llama_closure_map_schedule_status($seasons,[],'2027-04-30')==='seasonal','Managed gap closes map Place');
    $assert(llama_closure_map_schedule_status($seasons,[],'2027-05-01')==='open','FCFS operating season opens schedule, not vacancy');
    $assert(llama_closure_map_schedule_status($seasons,[],'2027-09-16')==='open','Second FCFS period');
    $assert(llama_closure_map_schedule_status($seasons,[2=>['closed'=>true]],'2027-07-01')==='seasonal','Explicit seasonal Place closure');
    $assert(llama_closure_map_schedule_status([],[],'2026-12-08')==='unknown','No schedule is unknown, not open or closed');
    $assert(llama_closure_map_schedule_status([['id'=>5,'name'=>'Peak Season','is_active'=>1]],[],'2026-12-08')==='unknown','Undated report view does not establish closure');
    $dated=[['id'=>6,'name'=>'Peak Season','is_active'=>1,'is_recurring'=>0,'starts_on'=>'2027-06-01','ends_on'=>'2027-08-31']];
    $assert(llama_closure_map_schedule_status($dated,[],'2027-06-01')==='open' && llama_closure_map_schedule_status($dated,[],'2027-09-01')==='seasonal','Year-specific dates');
    $src=file_get_contents(dirname(__DIR__).'/app/closure-map-status.php');
    $assert(strpos($src,'foreach (llama_closure_map_schedules')<strpos($src,'SELECT c.place_id'),'Verified closure overlay comes after schedule');
});

$check('Closed Places uses managed calendars and next published opening', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/closure-map-status.php';
    $seasons=[
        ['id'=>1,'name'=>'FCFS Season','is_active'=>1,'start_mmdd'=>'04-01','end_mmdd'=>'04-30'],
        ['id'=>2,'name'=>'Peak Season','is_active'=>1,'start_mmdd'=>'05-01','end_mmdd'=>'09-30'],
        ['id'=>3,'name'=>'Closed','is_active'=>1,'start_mmdd'=>'10-01','end_mmdd'=>'03-31'],
    ];
    $assert(llama_closure_map_next_scheduled_open($seasons,[],'2026-12-08')==='2027-04-01','Winter gap leads to next FCFS season');
    $assert(llama_closure_map_next_scheduled_open($seasons,[1=>['closed'=>true]],'2026-12-08')==='2027-05-01','Skip explicitly closed shoulder season');
    $assert(llama_closure_map_next_scheduled_open($seasons,[],'2027-04-01')===null,'Open schedule not a closure');
    $assert(llama_closure_map_next_scheduled_open([],[],'2026-12-08')===null,'Unknown schedule does not invent reopening');
    $dated=[['id'=>4,'name'=>'Peak Season','is_active'=>1,'is_recurring'=>0,'starts_on'=>'2028-06-01','ends_on'=>'2028-08-31']];
    $assert(llama_closure_map_next_scheduled_open($dated,[],'2026-12-08')==='2028-06-01','Future dated season');
    $assert(llama_closure_map_next_scheduled_open($dated,[],'2028-09-01')===null,'Do not turn a single published year into a repeating schedule');
    $page=file_get_contents(dirname(__DIR__).'/admin/closed-places.php');
    $assert(str_contains($page,'llama_closure_admin_calendar_list') && str_contains($page,'Next scheduled opening'),'Admin page uses shared calendar');
    $assert(str_contains($page,'Verified closure windows ended'),'Ending an exception does not promise reopening');
    $rows=[
        ['place_id'=>1,'place_name'=>'A Later Place','next_open'=>'2028-01-01','verified_override'=>false],
        ['place_id'=>2,'place_name'=>'A Unknown Place','next_open'=>null,'verified_override'=>false],
        ['place_id'=>3,'place_name'=>'Zulu Camp','next_open'=>'2027-12-31','verified_override'=>true],
        ['place_id'=>4,'place_name'=>'Alpha Camp','next_open'=>'2027-12-31','verified_override'=>false],
        ['place_id'=>5,'place_name'=>'Spring Camp','next_open'=>'2027-04-01','verified_override'=>false],
        ['place_id'=>6,'place_name'=>'Zulu Unknown','next_open'=>null,'verified_override'=>false],
        ['place_id'=>7,'place_name'=>'Alpha Camp','next_open'=>'2027-12-31','verified_override'=>false],
    ];
    $sorted=llama_closure_admin_calendar_sort($rows);
    $assert(array_column($sorted,'place_id')===[5,4,7,3,1,2,6],'Earliest published opening first across years, same-date names/IDs, unknown dates last');
    $assert($sorted[3]['verified_override']===true,'Verified closure warning preserved');
    $editor=strpos($page,'aria-labelledby="closure-editor-title"');
    $verified=strpos($page,'aria-labelledby="closure-review-title"');
    $seasonal=strpos($page,'aria-labelledby="calendar-closed-title"');
    $assert($editor!==false&&$verified!==false&&$seasonal!==false&&$editor<$verified&&$verified<$seasonal,
        'Seasonally closed Places appear below the editor and all verified closures');
});

$check('Operating calendar replaces duplicate editable closure questions without deleting legacy answers', static function () use ($assert): void {
    $root=dirname(__DIR__);
    require_once $root.'/app/place-report/single-target-new-place.php';
    require_once $root.'/app/place-update.php';
    require_once $root.'/app/research-scout-pilot.php';
    $legacy=['seasonal_closure','season_begins','season_ends'];
    $input=['name'=>'Legacy seasonal closure fixture','type'=>'developed-campground','seasonal_closure'=>'1','season_begins'=>'05-01','season_ends'=>'10-31'];
    $data=llama_place_report_build_data($input);
    $placeFields=llama_new_place_completion_fields();
    $items=llama_place_report_completion_items($input);
    $completionFields=[];
    foreach ($items as $item) $completionFields=array_merge($completionFields,$item['fields']);
    foreach ($legacy as $key) {
        $field=llama_report_question($key);
        $assert(is_array($field) && !empty($field['pricing_managed']) && empty($field['derived']),
            'Retain legacy definition for reads: '.$key);
        $assert(empty($field['counts_toward_completion']) && empty($field['points_categories']) && !isset($placeFields[$key])
            && !in_array($key,$completionFields,true),'Do not penalize skipped legacy dates: '.$key);
        $assert(!llama_place_update_allows_field($field),'Exclude duplicate Update field: '.$key);
        $assert(llama_research_inventory_question($field,'place',true)===null,'Do not pay to research legacy dates: '.$key);
        $assert(llama_place_report_answer_state($data,$key)==='answered','Legacy date remains readable: '.$key);
    }
    $assert(in_array('season_begins',llama_report_public_question_groups()['seasonal_access'][1],true),
        'Retain public legacy dates when no managed calendar is available');
    $form=file_get_contents($root.'/partials/place-report/form.php');
    $assert(str_contains($form,"empty(\$field['pricing_managed'])"),'Shared form excludes calendar-managed fields');
    $pricing=file_get_contents($root.'/js/admin/campsite-pricing.js');
    $assert(str_contains($pricing,'Earlier Scout Report dates'),'Rates & Closures retains old date references');
});

$check('Rates & Closures inherits normal Site booking facts without creating seasonal answers', static function () use ($assert): void {
    $root=dirname(__DIR__);
    require_once $root.'/app/place-report/season-public.php';
    $peak=['name'=>'Peak Season'];
    $fcfs=['name'=>'FCFS Season'];
    $off=['name'=>'Closed'];
    $answered=static fn($value)=>['state'=>'answered','value'=>$value];
    $assert(llama_season_booking_status($peak,null,null,'first_come')==='fcfs','Existing FCFS answer carries forward');
    $assert(llama_season_booking_status($peak,null,null,'reservable')==='reservable','Positive normal booking method carries forward without inventing required or optional');
    foreach (['reservation_required','reservation_optional'] as $method) {
        $field=llama_season_question_for_scope('site_reservation_method','site');
        $assert(llama_place_report_parse_answer($field,$method)['value']===$method,'New explicit method validates in canonical seasonal field');
        $assert(llama_site_booking_method_label($method)===$method,'Public booking label preserves explicit requirement');
        $assert(llama_season_booking_status($peak,null,$answered($method),'reservable')===$method,'Explicit seasonal method wins over imported reservable');
        $assert(llama_season_booking_status($peak,null,null,$method)===$method,'Normal explicit method inherits');
        $assert(llama_season_booking_status($fcfs,null,$answered($method),null)==='fcfs','FCFS season policy remains authoritative');
        $assert(llama_season_booking_status($peak,'closed',$answered($method),null)==='unavailable','Closure wins');
    }
    $assert(llama_season_booking_status($peak,null,$answered('first_come'),'reservable')==='fcfs','Explicit seasonal override wins');
    $assert(llama_season_booking_status($peak,null,['state'=>'unknown','value'=>null],'reservable')==='unknown','Explicit unknown blocks normal answer');
    $assert(llama_season_booking_status($peak,'open',null,null)==='unknown','Open does not prove a booking method');
    $assert(llama_season_booking_status($peak,null,$answered('not_reservable'),'reservable')==='available','Explicit not reservable retained');
    $assert(llama_season_booking_status($fcfs,null,null,'reservable')==='fcfs','FCFS Season is authoritative');
    $assert(llama_season_booking_status($fcfs,'closed',null,'reservable')==='unavailable','Explicit closed Site wins');
    $assert(llama_season_booking_status($off,'open',$answered('reservable'),null)==='unavailable','Closed closes Place');
    $assert(llama_season_booking_status($peak,null,null,'first_come',['method'=>'reservable'])==='reservable','Explicit Place seasonal booking policy');
    $assert(llama_season_booking_status($peak,'open',null,'reservable',['closed'=>true])==='unavailable','Explicit seasonal Place closure');
    $service=file_get_contents($root.'/app/admin-campsite-pricing.php');
    $assert(str_contains($service,'llama_season_booking_status(') && str_contains($service,'normal_booking'), 'Single editor inherits method with stale revision protection');
    $assert(str_contains($service,'llama_season_site_reservation_snapshot('),'Bulk picker uses shared snapshot');
});

$check('Daily Operating Hours combines Place answers without changing their meaning', static function () use ($assert): void {
    $root=dirname(__DIR__);
    $def=llama_place_report_approved_compound_questions()['daily_operating_hours'];
    $keys=array_keys($def['components']);
    $fields=array_intersect_key(llama_report_questions(),array_flip($keys));
    $assert(count($fields)===3,'One card contains exactly three daily-hours facts');
    foreach ($fields as $field) {
        $assert(($field['report_scopes']??[])===['place'] && $field['approved_visibility']==='public',
            'Combined Place card retains common scope and visibility');
    }
    $data=['rules'=>['place_open_24_hours'=>false,'place_opening_time'=>'09:00','place_closing_time'=>'18:00']];
    $summary=llama_place_report_daily_hours_card($data,$fields);
    $assert($summary['value']==='9 AM to 6 PM' && $summary['state']==='answered' && $summary['keys']===$keys,'Complete daily range');
    $data['rules']['place_open_24_hours']=true;
    $summary=llama_place_report_daily_hours_card($data,$fields);
    $assert($summary['value']==='Open 24 hours' && $summary['keys']===['place_open_24_hours'],'Do not show stale times on 24-hour Place');
    $data['rules']['place_open_24_hours']=false;
    unset($data['rules']['place_closing_time']);
    $summary=llama_place_report_daily_hours_card($data,$fields);
    $assert($summary['value']==='Opens 9 AM · Closing time not provided' && $summary['state']==='unanswered','Do not invent missing time');
    unset($data['rules']['place_open_24_hours']);
    $assert(llama_place_report_daily_hours_card($data,$fields)['value']==='Not provided','Missing parent does not activate stale hours');
    $data=['rules'=>['place_open_24_hours'=>false,'place_opening_time'=>'sunrise','place_closing_time'=>'sunset']];
    $assert(llama_place_report_daily_hours_card($data,$fields)['value']==='Sunrise to Sunset','Support daylight schedules');
    $data['rules']['place_opening_time']='18:00';
    $data['rules']['place_closing_time']='06:00';
    $assert(llama_place_report_daily_hours_card($data,$fields)['value']==='6 PM to 6 AM','Overnight range retains order');
    $view=file_get_contents($root.'/partials/place-report/read-only.php');
    $form=file_get_contents($root.'/partials/place-report/form.php');
    $assert(str_contains($view,'llama_place_report_daily_hours_card(') && !str_contains($view,'Unknown month'),'Reuse shared card renderer; obsolete month/day renderer removed');
    $assert(!str_contains($form,'$renderCompoundField') && str_contains($form,'$renderField($field)'),'Input retains ordinary canonical controls and dependencies');
    $assert(!isset(llama_place_report_approved_compound_component_lookup()['stay_limit_days']),'Stay Limit remains independent');
});

$check('Place Gate Access combines normal access policy and scheduled hours', static function () use ($assert): void {
    $def=llama_place_report_approved_compound_questions()['place_gate_access'];
    $keys=array_keys($def['components']);
    $fields=array_intersect_key(llama_report_questions(),array_flip($keys));
    $assert(count($fields)===4,'One Place gate card contains the four canonical facts');
    foreach ($fields as $field) {
        $assert(($field['report_scopes']??[])===['place'] && $field['approved_visibility']==='public',
            'Gate access retains Place ownership and public visibility');
    }
    $data=['rules'=>['place_entrance_gate'=>true,'place_gate_access_type'=>'scheduled',
        'place_gate_opening_time'=>'07:00','place_gate_closing_time'=>'22:00']];
    $summary=llama_place_report_gate_access_card($data,$fields,$def);
    $assert($summary['value']==='7 AM to 10 PM' && $summary['state']==='answered' && $summary['keys']===$keys,'Scheduled gate range');
    foreach (['always_open'=>'Normally left open','seasonally_closed'=>'Seasonally closed','unlocked'=>'Gate unlocked','code_key'=>'Code or key required','staff'=>'Staff-controlled'] as $mode=>$label) {
        $data['rules']['place_gate_access_type']=$mode;
        $summary=llama_place_report_gate_access_card($data,$fields,$def);
        $assert($summary['value']===$label && $summary['keys']===array_slice($keys,0,2),'Non-scheduled policy hides dormant times: '.$mode);
    }
    $gateField=$fields['place_gate_access_type'];
    $assert(!isset($gateField['options']['closed'],$gateField['options']['locked']) && !array_key_exists('closed',$gateField['options']) && !array_key_exists('locked',$gateField['options']),'Remove ambiguous and redundant gate options');
    foreach (['seasonally_closed','unlocked'] as $mode) {
        $assert(llama_place_report_parse_answer($gateField,$mode)['value']===$mode,
            'New access type is a valid canonical answer: '.$mode);
    }
    $data['rules']['place_gate_access_type']='closed';
    $summary=llama_place_report_gate_access_card($data,$fields,$def);
    $assert($summary['state']==='unanswered' && $summary['value']==='Gated; access type not provided',
        'Do not infer an unlocked gate from the obsolete ambiguous answer');
    $data['rules']['place_entrance_gate']=false;
    $summary=llama_place_report_gate_access_card($data,$fields,$def);
    $assert($summary['value']==='No entrance gate' && $summary['keys']===[$keys[0]],'No gate suppresses stale access and hours');
    unset($data['rules']['place_entrance_gate']);
    $assert(llama_place_report_gate_access_card($data,$fields,$def)['value']==='Not provided','Unreported gate does not imply no gate');
    $data['rules']['place_entrance_gate']=true;
    $data['rules']['place_gate_access_type']='scheduled';
    unset($data['rules']['place_gate_closing_time']);
    $summary=llama_place_report_gate_access_card($data,$fields,$def);
    $assert($summary['value']==='Opens 7 AM · Closing time not provided' && $summary['state']==='unanswered','Partial range preserves known hours');
    unset($data['rules']['place_gate_access_type']);
    $assert(llama_place_report_gate_access_card($data,$fields,$def)['value']==='Gated; access type not provided','Missing access type');
    $view=file_get_contents(dirname(__DIR__).'/partials/place-report/read-only.php');
    $assert(str_contains($view,'llama_place_report_gate_access_card('),'Reuse existing card and provenance renderer');
    $assert(llama_place_report_approved_compound_component_lookup()['approach_gate_present']['compound_key']==='approach_road_gate_access','Approach road gate remains separate from entrance gate');
});

$check('Approach Road Gate Access reuses the gate card without merging Place gate facts', static function () use ($assert): void {
    $def=llama_place_report_approved_compound_questions()['approach_road_gate_access'];
    $keys=array_keys($def['components']);
    $fields=array_intersect_key(llama_report_questions(),array_flip($keys));
    $assert(count($fields)===4,'All four approach gate components exist');
    foreach ($fields as $field) {
        $assert(($field['report_scopes']??[])===['place'] && $field['approved_visibility']==='community',
            'Road gate retains its existing ownership and member visibility');
    }
    $data=['details'=>['approach_gate_present'=>true,'approach_gate_access_type'=>'scheduled',
        'approach_gate_opens'=>'7','approach_gate_closes'=>'22'],
        'rules'=>['place_entrance_gate'=>false]];
    $summary=llama_place_report_gate_access_card($data,$fields,$def);
    $assert($summary['value']==='7 AM to 10 PM' && $summary['state']==='answered' && $summary['keys']===$keys,'Use road clock options and road facts only');
    $assert(llama_place_report_parse_answer($fields['approach_gate_opens'],'7')['value']==='07:00','Legacy road hour retains its meaning');
    $assert(llama_place_report_parse_answer($fields['approach_gate_opens'],'07:23')['value']==='07:23','New minute precision round trips');
    $minuteData=$data; $minuteData['details']['approach_gate_opens']='07:23';
    $assert(llama_place_report_gate_access_card($minuteData,$fields,$def)['value']==='7:23 AM to 10 PM','Public road card preserves minutes');
    $gate=$fields['approach_gate_access_type'];
    $assert(count($gate['options'])===6 && !isset($gate['options']['locked']) && !isset($gate['options']['closed']),
        'Six distinct gate options; no redundant or ambiguous answer');
    $assert(llama_place_report_parse_answer($gate,'unlocked')['value']==='unlocked','Unlocked is a valid road gate answer');
    foreach (['always_open'=>'Always open','seasonally_closed'=>'Seasonally Closed','unlocked'=>'Gate unlocked',
        'code_key'=>'Code or key required','staff'=>'Staff-controlled'] as $mode=>$label) {
        $data['details']['approach_gate_access_type']=$mode;
        $summary=llama_place_report_gate_access_card($data,$fields,$def);
        $assert($summary['value']===$label && $summary['keys']===array_slice($keys,0,2),'Dormant scheduled hours omitted: '.$mode);
    }
    $data['details']['approach_gate_present']=false;
    $summary=llama_place_report_gate_access_card($data,$fields,$def);
    $assert($summary['value']==='No road gate' && $summary['keys']===[$keys[0]],'No road gate suppresses child answers');
    unset($data['details']['approach_gate_present']);
    $assert(llama_place_report_gate_access_card($data,$fields,$def)['value']==='Not provided','Missing gate presence does not imply no gate');
    $data['details']['approach_gate_present']=true;
    $data['details']['approach_gate_access_type']='scheduled';
    unset($data['details']['approach_gate_closes']);
    $assert(llama_place_report_gate_access_card($data,$fields,$def)['value']==='Opens 7 AM · Closing time not provided','Incomplete road hours are not invented');
    $data['details']['approach_gate_opens']='0';
    $data['details']['approach_gate_closes']='6';
    $assert(llama_place_report_gate_access_card($data,$fields,$def)['value']==='12 AM to 6 AM','Midnight is an answered time, not a blank');
    $view=file_get_contents(dirname(__DIR__).'/partials/place-report/read-only.php');
    $assert(str_contains($view,"'place_gate_access', 'approach_road_gate_access'") && str_contains($view,'$compoundLocked'),
        'One shared renderer with existing membership access checks');
});

$check('Quiet Hours is one card with selected Site overrides and conditional sources', static function () use ($assert): void {
    $def=llama_place_report_approved_compound_questions()['quiet_hours'];
    $keys=array_keys($def['components']);
    $fields=array_intersect_key(llama_report_questions(),array_flip($keys));
    $assert(count($fields)===3,'Quiet hours uses three independent facts');
    foreach ($fields as $field) {
        $assert(in_array('place',$field['report_scopes'],true) && in_array('site',$field['report_scopes'],true)
            && $field['approved_visibility']==='public','Quiet hours keeps public inherited rule scope');
    }
    $values=array_combine($keys,['Yes','10 PM','6 AM']);
    $summary=llama_place_report_quiet_hours_card($values,$def);
    $assert($summary['value']==='10 PM to 6 AM' && $summary['keys']===$keys,'Combine an overnight quiet period');
    $values[$keys[0]]='No';
    $assert(llama_place_report_quiet_hours_card($values,$def)===['state'=>'answered','value'=>'No quiet hours','keys'=>[$keys[0]]],
        'No quiet hours suppresses dormant times');
    $values[$keys[0]]='Yes';
    unset($values[$keys[2]]);
    $summary=llama_place_report_quiet_hours_card($values,$def);
    $assert($summary['value']==='Begins 10 PM · End time not provided' && $summary['state']==='unanswered','Do not invent a missing end');
    $assert(llama_place_report_quiet_hours_card([],$def)['value']==='Not provided','Unreported is not No');
    $answer=static fn($value,$inherited=false)=>['recorded'=>true,'state'=>'answered','value'=>$value,'inherited'=>$inherited,'origin'=>['origin_type'=>'scoped_override']];
    $target=['scope'=>'site','source'=>'campsite_record','id'=>12];
    $answers=[$keys[0]=>$answer(true,true),$keys[1]=>$answer('22:00',true),$keys[2]=>$answer('07:00')];
    $projection=llama_public_scoped_report_projection($answers,$target,'developed-campground');
    $summary=((array)$projection['report_compound_cards'])['quiet_hours']??null;
    $assert($summary!==null && $summary['value']==='10 PM to 7 AM','Selected Site inherits start and uses its own end');
    $answers[$keys[0]]=$answer(false);
    $projection=llama_public_scoped_report_projection($answers,$target,'developed-campground');
    $summary=((array)$projection['report_compound_cards'])['quiet_hours']??null;
    $assert($summary!==null && $summary['value']==='No quiet hours' && $summary['keys']===[$keys[0]],'Site No overrides Place hours');
    $assert(!isset($projection['report_effective_values'][$keys[1]],$projection['report_effective_values'][$keys[2]]),'Inapplicable times remain hidden');
    $browser=file_get_contents(dirname(__DIR__).'/js/place-campsites.js');
    $assert(str_contains($browser,'site.report_compound_cards?.[compoundKey]') && str_contains($browser,'saved.compoundMarkup'),'Site selection and return-to-Place share the card');
    $assert(llama_place_report_approved_compound_component_lookup()['generator_quiet_hours']['compound_key']==='generator_quiet_hours','Generator quiet hours has its own independent card');
});

$check('Remaining hours cards preserve independent arrival and generator rules', static function () use ($assert): void {
    $defs=llama_place_report_approved_compound_questions();
    foreach (['generator_quiet_hours','check_in','check_out'] as $id) {
        $def=$defs[$id];
        $keys=array_keys($def['components']);
        foreach ($keys as $key) {
            $field=llama_report_question($key);
            $assert($field!==null && in_array('place',$field['report_scopes'],true)
                && in_array('site',$field['report_scopes'],true)
                && $field['approved_visibility']==='public','Preserve scopes and visibility: '.$key);
            $assert(llama_place_report_approved_compound_component_lookup()[$key]['compound_key']===$id,'One card owner: '.$key);
        }
    }
    $generator=$defs['generator_quiet_hours'];
    $keys=array_keys($generator['components']);
    $values=array_combine($keys,['Yes','Sunset','Sunrise']);
    $assert(llama_place_report_scoped_compound_card($values,$generator)['value']==='Sunset to Sunrise','Generator solar hours');
    $values[$keys[0]]='No';
    $assert(llama_place_report_scoped_compound_card($values,$generator)===['state'=>'answered','value'=>'No generator quiet hours','keys'=>[$keys[0]]],'Suppress inactive generator times');
    foreach (['check_in'=>'From 3 PM','check_out'=>'By 11 AM'] as $id=>$label) {
        $def=$defs[$id];
        [$mode,$time]=array_keys($def['components']);
        $clock=$id==='check_in'?'3 PM':'11 AM';
        $assert(llama_place_report_scoped_compound_card([$mode=>'Yes',$time=>$clock],$def)===['state'=>'answered','value'=>'Required · '.$label,'keys'=>[$mode,$time]],'Required time: '.$id);
        $assert(llama_place_report_scoped_compound_card([$mode=>'Yes',$time=>'Anytime'],$def)['value']==='Required · Anytime','Anytime is not optional');
        $assert(llama_place_report_scoped_compound_card([$mode=>'No',$time=>$clock],$def)===['state'=>'answered','value'=>'Not required','keys'=>[$mode]],'Ignore dormant time');
        $assert(llama_place_report_scoped_compound_card([$mode=>'Yes'],$def)['state']==='unanswered','Missing time stays missing');
        $assert(llama_place_report_scoped_compound_card([$mode=>'Yes',$time=>'Unknown'],$def)['state']==='unknown','Unknown time stays unknown');
        $assert(llama_place_report_scoped_compound_card([],$def)['value']==='Not provided','No invented requirement');
    }
    $answer=static fn($value,$inherited=false)=>['recorded'=>true,'state'=>'answered','value'=>$value,'inherited'=>$inherited,'origin'=>['origin_type'=>'scoped_override']];
    $target=['scope'=>'site','source'=>'campsite_record','id'=>12];
    $answers=['generator_restrictions'=>$answer(true,true),'generator_prohibited'=>$answer(false,true),
        'generator_quiet_hours'=>$answer(true,true),
        'generator_quiet_hours_begin'=>$answer('sunset',true),'generator_quiet_hours_end'=>$answer('07:00'),
        'check_in_required'=>$answer(true,true),'check_in_begins'=>$answer('15:00'),
        'check_out_required'=>$answer(false),'checkout_ends'=>$answer('11:00',true)];
    $projection=llama_public_scoped_report_projection($answers,$target,'developed-campground');
    $cards=(array)$projection['report_compound_cards'];
    $assert(($cards['generator_quiet_hours']['value']??null)==='Sunset to 7 AM','Generator Site override');
    $assert(($cards['check_in']['value']??null)==='Required · From 3 PM','Check-in Site override');
    $assert(($cards['check_out']['value']??null)==='Not required','Check-out independent of check-in');
    $answers['generator_prohibited']=$answer(true);
    $projection=llama_public_scoped_report_projection($answers,$target,'developed-campground');
    $assert(!isset(((array)$projection['report_compound_cards'])['generator_quiet_hours']),'Prohibited generators have no quiet-hours card');
    $answers['generator_prohibited']=$answer(false);
    $answers['generator_restrictions']=$answer(false);
    $projection=llama_public_scoped_report_projection($answers,$target,'developed-campground');
    $assert(!isset(((array)$projection['report_compound_cards'])['generator_quiet_hours']),'Inapplicable generator rule omitted');
});

$check('Site and tent pad dimensions share one length-first card without losing partial measurements', static function () use ($assert): void {
    $defs=llama_place_report_approved_compound_questions();
    foreach (['site_dimensions','tent_pad_dimensions'] as $id) {
        $def=$defs[$id];
        [$length,$width]=array_keys($def['components']);
        foreach ([$length,$width] as $key) {
            $field=llama_report_question($key);
            $assert($field!==null && $field['report_scopes']===['site']
                && $field['approved_visibility']==='community','Preserve Site-only ownership and access: '.$key);
            $assert(llama_place_report_approved_compound_component_lookup()[$key]['compound_key']===$id,'One card owner: '.$key);
        }
        $assert(llama_place_report_scoped_compound_card([$length=>'50 ft',$width=>'25 ft'],$def)===['state'=>'answered','value'=>'50′ L × 25′ W','keys'=>[$length,$width]],'Length first, with labels');
        $assert(llama_place_report_scoped_compound_card([$length=>'50.5 ft'],$def)===['state'=>'answered','value'=>'50.5′ L × ?′ W','keys'=>[$length]],'Partial length uses normal answer styling');
        $assert(llama_place_report_scoped_compound_card([$width=>'12 ft'],$def)===['state'=>'answered','value'=>'?′ L × 12′ W','keys'=>[$width]],'Partial width uses normal answer styling');
        $assert(llama_place_report_scoped_compound_card([],$def)===['state'=>'unanswered','value'=>'Not provided','keys'=>[]],'Both missing');
    }
    $answer=static fn($value)=>['recorded'=>true,'state'=>'answered','value'=>$value,'inherited'=>false,'origin'=>['origin_type'=>'scoped_override']];
    $target=['scope'=>'site','source'=>'campsite_record','id'=>12];
    $answers=['site_length_feet'=>$answer('50'),'site_width_feet'=>$answer('25'),
        'tent_pad'=>$answer(true),'tent_pad_width_feet'=>$answer('12')];
    $projection=llama_public_scoped_report_projection($answers,$target,'developed-campground');
    $cards=(array)$projection['report_compound_cards'];
    $assert(($cards['site_dimensions']['value']??null)==='50′ L × 25′ W','Site measurement projection');
    $assert(($cards['tent_pad_dimensions']['value']??null)==='?′ L × 12′ W' && ($cards['tent_pad_dimensions']['state']??null)==='answered','Partial pad projection uses normal answer styling, length first');
    $answers['tent_pad']=$answer(false);
    $projection=llama_public_scoped_report_projection($answers,$target,'developed-campground');
    $assert(!isset(((array)$projection['report_compound_cards'])['tent_pad_dimensions']),'No pad hides dormant measurements');
    $catalog=llama_place_report_catalog_dimension_cards(['site_width_feet'=>'25 ft','tent_pad_width_feet'=>'12 ft'],'developed-campground');
    $assert(($catalog['site_dimensions']['value']??null)==='?′ L × 25′ W' && ($catalog['site_dimensions']['state']??null)==='answered' && !isset($catalog['tent_pad_dimensions']),'Public partial width uses normal answer styling; no inferred pad');
    $catalog=llama_place_report_catalog_dimension_cards(['tent_pad'=>'Available','tent_pad_width_feet'=>'12 ft'],'developed-campground');
    $assert(($catalog['tent_pad_dimensions']['value']??null)==='?′ L × 12′ W','Public official pad and width');
    $assert(llama_place_report_catalog_dimension_cards([],'developed-campground')===[],'No public compound without official measurements');
    $api=file_get_contents(dirname(__DIR__).'/api/place-campsites.php');
    $assert(str_contains($api,'llama_place_report_catalog_dimension_cards(') && str_contains($api,'foreach ($officialDetails as $detail)'),'Public summary consumes whitelisted official details only');
});

$check('Logged UI defects: icon rendering, Knowledge Base links, shared assets and 401 routing', static function () use ($assert): void {
    $root = dirname(__DIR__);
    require_once $root . '/app/icons.php';
    require_once $root . '/app/knowledge-base.php';
    foreach (['arrow-up-right','phone','globe'] as $icon) {
        $assert(str_contains(llama_icon($icon), '<svg'), 'Missing rendered icon: ' . $icon);
    }
    // Turn PCRE warnings into failures, while allowing unrelated PHP deprecations.
    set_error_handler(static function(int $severity,string $message): bool {
        throw new RuntimeException($message);
    }, E_WARNING);
    try {
        $html = llama_kb_public_sanitize_html('<p><a href="https://example.com">web</a> <a href="mailto:help@example.com">email</a> <a href="tel:1234">phone</a> <a href="/help.php">local</a> <a href="#section">anchor</a> <a href="javascript:alert(1)">bad</a></p>');
    } finally {
        restore_error_handler();
    }
    if (class_exists('DOMDocument')) {
        foreach (['https://example.com','mailto:help@example.com','tel:1234','/help.php','#section'] as $href) {
            $assert(str_contains($html, 'href="'.$href.'"'), 'Allowed KB link removed: ' . $href);
        }
        $assert(!str_contains($html, 'javascript:'), 'Unsafe KB scheme retained');
    }
    $form = file_get_contents($root.'/partials/place-report/form.php');
    $presentation = file_get_contents($root.'/js/place-report-presentation.js');
    $footer = file_get_contents($root.'/admin/_footer.php');
    $assert(str_contains($form, 'https://llamascout.com/js/place-report-road-hazards.js?v=') && is_file($root.'/js/place-report-road-hazards.js'), 'Shared hazards script must load from public origin');
    $assert(str_contains($presentation,'https://llamascout.com/css/site/features/place-report-presentation.css') && is_file($root.'/css/site/features/place-report-presentation.css'), 'Presentation CSS must load from public origin');
    $assert(!str_contains($footer,'admin-place-campsite-link.js'), 'Retired campsite script must not be requested');
    foreach (['admin','account'] as $section) {
        $assert(str_contains(file_get_contents($root.'/'.$section.'/.htaccess'), 'ErrorDocument 401 default'), 'Subdomain 401 must not redirect externally');
    }
});

$check('RIDB linked-source plan and Site collision screening preserve canonical identities', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/ridb-safe-sync.php';
    $a = ['ridb_facility_id'=>'123','facility_name'=>'Bonito Campground','state_code'=>'AZ',
        'latitude'=>'35.37','longitude'=>'-111.54','cached_campsite_count'=>0,
        'linked_place'=>['place_id'=>'42','name'=>'Bonito Campground','status'=>'active']];
    $b = ['ridb_facility_id'=>'456','facility_name'=>'BONITO CAMPGROUND','state_code'=>'AZ',
        'latitude'=>null,'longitude'=>null,'cached_campsite_count'=>44,'linked_place'=>null];
    $plan = llama_ridb_link_plan($a,$b);
    $assert($plan !== null && $plan['place_id'] === 42 && $plan['incoming_id'] === '456'
        && $plan['linked_id'] === '123', 'Complementary source must target the existing Place');
    $assert(llama_ridb_link_plan($b,$a) === $plan, 'Link plan must work in either direction');
    $decorated = $b + ['assessment'=>llama_ridb_duplicate_compare($a,$b),'manual'=>true];
    $assert(llama_ridb_link_plan($a,$decorated) === $plan, 'UI-only keys must not invalidate reviewed fingerprint');
    $changed = $b; $changed['cached_campsite_count'] = 45;
    $assert(llama_ridb_link_plan($a,$changed)['fingerprint'] !== $plan['fingerprint'], 'Changed cached coverage must invalidate review');
    $changed = $b; $changed['linked_place'] = ['place_id'=>43,'name'=>'Other','status'=>'active'];
    $assert(llama_ridb_link_plan($a,$changed) === null, 'Two imported Places must not be merged');
    $changed = $b; $changed['state_code'] = 'TX';
    $assert(llama_ridb_link_plan($a,$changed) === null, 'Conflicting source records must be blocked');
    $changed = $a; $changed['linked_place']['status'] = 'archived';
    $assert(llama_ridb_link_plan($changed,$b) === null, 'Archived destination must not be linked');
    $unlinked = $a; $unlinked['linked_place'] = null;
    $pair = llama_ridb_pair_import_plan($unlinked,$b);
    $assert($pair !== null && $pair['primary_id'] === '123' && $pair['secondary_id'] === '456',
        'Coordinate-bearing source must be imported first');
    $assert(llama_ridb_pair_import_plan($b,$unlinked) === $pair,'Pair import must be independent of anchor order');
    $assert(llama_ridb_pair_import_plan($a,$b) === null,'Already linked records must not enter new-pair import');
    $changed = $b; $changed['state_code'] = 'TX';
    $assert(llama_ridb_pair_import_plan($unlinked,$changed) === null,'Conflicting pairs cannot be imported as one');
    $changed = $b; $changed['cached_campsite_count'] = 45;
    $assert(llama_ridb_pair_import_plan($unlinked,$changed)['fingerprint'] !== $pair['fingerprint'],
        'Changed cached coverage invalidates pair confirmation');
    $existing = [
        ['site_name'=>'Site 001','site_code'=>'001','source_provider'=>'ridb','source_external_id'=>'10'],
        ['site_name'=>'Campsite 12','site_code'=>'12','source_provider'=>'manual','source_external_id'=>null],
    ];
    $assert(llama_ridb_link_site_decision($existing,'10',['site_name'=>'Renamed']) === 'existing', 'Same Site source ID must be retained');
    $assert(llama_ridb_link_site_decision($existing,'11',['site_name'=>'1']) === 'review', 'Padded Site number collision must be held');
    $assert(llama_ridb_link_site_decision($existing,'12',['site_name'=>'Site 12']) === 'review', 'Manual Site collision must be held');
    $assert(llama_ridb_link_site_decision($existing,'13',['site_name'=>'Site 13']) === 'new', 'Distinct new Site should be imported');
    $assert(llama_ridb_link_site_decision($existing,'14',[]) === 'review', 'Unnamed Site needs review');
    $root = dirname(__DIR__);
    $link = file_get_contents($root.'/app/ridb-linked-sync.php');
    $page = file_get_contents($root.'/admin/ridb-duplicates.php');
    $safe = file_get_contents($root.'/app/ridb-safe-sync.php');
    $direct = file_get_contents($root.'/app/ridb-import.php');
    $assert(str_contains($link,'INSERT INTO place_external_sources') && str_contains($link,'FOR UPDATE')
        && str_contains($link,'$db->rollBack()') && str_contains($link,'admin_users_audit('), 'Link transaction or audit missing');
    $assert(!str_contains($link,'llama_ridb_import_facility_facts(') && !str_contains($link,'llama_ridb_canonical_sync_place('),
        'Linked imports must not replace shared facility or canonical report data');
    $assert(strpos($page,'moderation_verify_csrf(') < strpos($page,'llama_ridb_link_confirm(')
        && str_contains($page,"(\$_POST['confirm_same_place'] ?? '') !== '1'"), 'Explicit confirmation and CSRF required');
    $assert(str_contains($safe,'return llama_ridb_link_sync(') && str_contains($direct,'llama_ridb_import_source_count($mainDb,$placeId) > 1'),
        'Future reimports must respect linked-source mode');
});

$check('RIDB duplicate review recognizes complementary records without treating names as identity', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/ridb-duplicate-review.php';
    $description = 'A wooded campground with designated individual campsites and a paved access road near the river. Visitors can enjoy hiking and wildlife watching.';
    $a = ['facility_name'=>'BONITO Campground (AZ)','description'=>'<p>'.$description.'</p>',
        'latitude'=>'35.37','longitude'=>'-111.54','state_code'=>'AZ','city'=>'Flagstaff',
        'parent_rec_area_id'=>'12','facility_type_description'=>'Campground','cached_campsite_count'=>0];
    $b = $a;
    $b['facility_name'] = 'Bonito campground, AZ';
    $b['latitude'] = null; $b['longitude'] = null; $b['cached_campsite_count'] = 44;
    $result = llama_ridb_duplicate_compare($a,$b);
    $assert($result['candidate'] && $result['level'] === 'strong' && $result['complementary']
        && $result['distance_km'] === null && !$result['conflicts'], 'Complementary records not recognized');
    $assert(llama_ridb_duplicate_compare($b,$a)['complementary'], 'Complementary coverage must be symmetric');
    $unrelated = $b;
    $unrelated['state_code'] = 'TX'; $unrelated['description'] = 'Different campground';
    $unrelated['latitude'] = '31.25'; $unrelated['longitude'] = '-99.5';
    $result = llama_ridb_duplicate_compare($a,$unrelated);
    $assert($result['level'] === 'conflict' && count($result['conflicts']) >= 2, 'Same-name geographic conflicts must be visible');
    $generic = ['facility_name'=>'Campground','description'=>'','cached_campsite_count'=>0,'latitude'=>null,'longitude'=>null];
    $assert(llama_ridb_duplicate_token('Campground') === null
        && !llama_ridb_duplicate_compare($generic,$generic)['candidate'], 'Generic names cannot establish a match');
    $near = $a; $near['longitude'] = '-111.541';
    $assert(llama_ridb_duplicate_distance($a,$near) < 1, 'Nearby point distance is incorrect');
    $other = ['facility_name'=>'Different campground','description'=>'','latitude'=>null,'longitude'=>null,'cached_campsite_count'=>44];
    $result = llama_ridb_duplicate_compare($a,$other);
    $assert($result['complementary'] && !$result['candidate'], 'Complementary coverage alone cannot establish identity');
    $source = file_get_contents(dirname(__DIR__).'/app/ridb-duplicate-review.php');
    $page = file_get_contents(dirname(__DIR__).'/admin/ridb-duplicates.php');
    $assert(!preg_match('/\b(?:INSERT INTO|UPDATE\s+\w+\s+SET|DELETE FROM)\b/i',$source)
        && !str_contains($page,'llama_ridb_import_facility('), 'Review must be read-only');
    $assert(str_contains($source,'LIMIT 201') && str_contains($source,'array_slice($candidates,0,30,true)'),
        'Search must be bounded');
    $assert(strpos($page,'moderation_require_admin()') < strpos($page,'llama_ridb_duplicate_review('),
        'Duplicate review must be Admin-only');
});

$check('RIDB state browsing uses complete choices and repairs missing cached address state codes', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/ridb-catalog.php';
    $states=llama_ridb_catalog_state_options();
    $assert(count($states)===56 && $states['CO']==='Colorado' && $states['AR']==='Arkansas'
        && $states['AZ']==='Arizona' && $states['DC']==='District of Columbia',
        'State choices must not depend on cached state counts');
    $assert(llama_ridb_catalog_state_code(' Colorado ')==='CO'
        && llama_ridb_catalog_state_code('ar')==='AR'
        && llama_ridb_catalog_state_code('unknown')===''
        && llama_ridb_catalog_filter(['state'=>'Colorado'])['state']==='CO',
        'Normalize full state names and postal codes for browsing');
    $root=dirname(__DIR__);
    $source=file_get_contents($root.'/app/ridb-catalog.php');
    $page=file_get_contents($root.'/admin/ridb.php');
    $status=file_get_contents($root.'/app/ridb-status.php');
    $assert(str_contains($source,'FROM ridb_facility_addresses a')
        && str_contains($source,"a.feed='facility_addresses'")
        && str_contains($source,'HAVING COUNT(DISTINCT code)=1')
        && str_contains($source,"WHERE TRIM(COALESCE(f.state_code,''))=''"),
        'Repair both address sources, leave conflicts and existing states alone');
    $assert(str_contains($page,'$states = llama_ridb_catalog_state_options();')
        && str_contains($page,'value="repair_state_index"')
        && str_contains($status,'UPPER(TRIM(f.state_code)) IN (?, ?)'),
        'Complete state selector, guarded repair and state filter must be wired into the real importer');
});

$check('Research direct save selects only requested and unsaved suggestions', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/research-scout-direct-save.php';
    $a=str_repeat('a',64); $b=str_repeat('b',64); $c=str_repeat('c',64); $d=str_repeat('d',64);
    $items=[$a=>['scope'=>'place'],$b=>['scope'=>'site'],$c=>['scope'=>'place'],$d=>['scope'=>'site']];
    $states=[$b=>['decision'=>'approved'],$c=>['decision'=>'rejected'],$d=>['decision'=>'approved','applied_at'=>'2026-12-02']];
    $assert(llama_research_direct_selection($items,$states,[],true)===[$a,$b],
        'Save all includes pending and approved but never rejected or applied');
    $assert(llama_research_direct_selection($items,$states,[$b],false)===[$b],
        'Save selected does not include unrelated approved answers');
    $blocked=false;
    try { llama_research_direct_selection($items,$states,[$d],false); } catch (InvalidArgumentException $e) { $blocked=true; }
    $assert($blocked,'Applied answers cannot be replayed');
    $root=dirname(__DIR__);
    $source=file_get_contents($root.'/app/research-scout-direct-save.php');
    $page=file_get_contents($root.'/admin/research-review.php');
    $assert(str_contains($source,'llama_research_apply_place($db,$placeId,$runId,$actor,$plan[\'version\'],true,false,$placeHashes)')
        && str_contains($source,'llama_research_apply_sites($db,$placeId,$runId,$actor,$plan[\'version\'],true,false,$siteHashes)'),
        'Direct save must invoke both existing protected questionnaire writers');
    $partial=file_get_contents($root.'/admin/partials/research-answer-results.php');
    $assert(str_contains($page,'/partials/research-answer-results.php')
        && str_contains($partial,'value="save_selected"') && str_contains($partial,'value="save_all"')
        && str_contains($partial,'name="selected[]"')
        && strpos($page,'moderation_verify_csrf(')<strpos($page,'llama_research_direct_save('),
        'Actual save actions are available through the shared authorized review screen');
});

$check('RIDB catalog browsing filters and direct navigation preserve selected search context', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/ridb-status.php';
    $default=llama_ridb_browse_filters([]);
    $assert($default===['letter'=>'','per_page'=>50,'show_hidden'=>false,'with_sites'=>false],
        'Normal catalog browsing hides disabled and unnamed records without requiring cached Sites');
    [$where,$params]=llama_ridb_browse_conditions($default);
    $sql=implode(' AND ',$where);
    $assert(str_contains($sql,'f.enabled IS NULL') && str_contains($sql,"TRIM(COALESCE(f.facility_name,''))")
        && str_contains($sql,"CONCAT('RIDB ',f.ridb_facility_id)") && str_contains($sql,'(deactivated)')
        && !$params && !str_contains($sql,'ridb_campsites'),'Unknown enabled state and legitimate zero-Site facilities remain discoverable');
    $custom=llama_ridb_browse_filters(['letter'=>'b','per_page'=>'100','show_hidden'=>'1','with_sites'=>'1']);
    [$where,$params]=llama_ridb_browse_conditions($custom);
    $assert(count($where)===2 && str_contains($where[0],'EXISTS') && $params===['B'],
        'Opt-in records, cached Site filter and alphabet selection must compose');
    $assert(llama_ridb_browse_filters(['letter'=>'%','per_page'=>999])===$default,'Invalid filters must fall back safely');
    $assert(llama_ridb_browse_page_numbers(150,309)===[1,148,149,150,151,152,309]
        && llama_ridb_browse_page_numbers(1,2)===[1,2]
        && llama_ridb_browse_page_numbers(999,3)===[1,2,3],'Numbered pages include endpoints and nearby pages');
    $url=llama_ridb_status_catalog_url($custom+['q'=>'Bear Creek','state'=>'CO','type'=>'Campground','reservable'=>'yes','status'=>'not_imported','page'=>150]);
    parse_str((string)parse_url($url,PHP_URL_QUERY),$query);
    foreach (['q'=>'Bear Creek','state'=>'CO','type'=>'Campground','reservable'=>'yes','status'=>'not_imported',
        'page'=>'150','letter'=>'B','per_page'=>'100','show_hidden'=>'1','with_sites'=>'1'] as $key=>$value)
        $assert(($query[$key]??null)===$value,'Navigation lost filter '.$key);
    $root=dirname(__DIR__);
    $page=file_get_contents($root.'/admin/ridb.php');
    $inspect=file_get_contents($root.'/admin/ridb-facility.php');
    $import=file_get_contents($root.'/admin/ridb-import.php');
    $source=file_get_contents($root.'/app/ridb-status.php');
    $assert(strpos($page,'id="ridb-catalog"')<strpos($page,'id="ridb-maintenance"')
        && substr_count($page,"'/partials/ridb-catalog-pagination.php'")===2
        && str_contains($page,'target="_blank" rel="noopener"'),'Catalog first, pagination at both ends and separate inspection tab');
    $assert(str_contains($inspect,'action="/ridb-import.php"') && str_contains($inspect,'name="facility_ids[]"')
        && str_contains($inspect,'name="csrf_token"') && str_contains($inspect,'$inspectionReturn')
        && str_contains($import,'Back to facility inspection'),'Inspector must reuse authorized production import and preserve navigation');
    $assert(strpos($source,'[$browseWhere,$params] = llama_ridb_browse_conditions($filters)')
        < strpos($source,'$countStmt =',strpos($source,'function llama_ridb_status_catalog_facilities(')),
        'Filtering must happen before catalog counts and pagination');
});

$check('RIDB imports reject incomplete and malformed coordinate pairs', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/ridb-import.php';
    $assert(llama_ridb_import_coordinate_pair('37.25','-107.88') === [37.25,-107.88], 'Valid point rejected');
    foreach ([[null,-107.88],[37.25,null],['unknown',-107.88],['37 degrees',-107.88],
        [0,0],[91,-107],[-91,107],[37,-181],[37,181],[INF,-107],[NAN,10]] as [$lat,$lng]) {
        $assert(llama_ridb_import_coordinate_pair($lat,$lng) === [null,null], 'Invalid or partial point accepted');
    }
    $assert(llama_ridb_import_coordinate_pair(0,10) === [0.0,10.0], 'Valid equatorial coordinates rejected');
    $payload = llama_ridb_import_site_payload(['CampsiteLatitude'=>'37.2 bad','CampsiteLongitude'=>'-107.8'],[]);
    $assert($payload['identity']['latitude'] === null && $payload['identity']['longitude'] === null,
        'Site payload must not coerce malformed coordinate strings');
    $payload = llama_ridb_import_site_payload(['CampsiteLatitude'=>'37.2','CampsiteLongitude'=>'-107.8'],[]);
    $assert($payload['identity']['latitude'] === 37.2 && $payload['identity']['longitude'] === -107.8,
        'Site payload lost valid coordinates');
});

$check('RIDB reimport contracts retain existing Places and Sites', static function () use ($assert): void {
    $root = dirname(__DIR__);
    $direct = file_get_contents($root.'/app/ridb-import.php');
    $safe = file_get_contents($root.'/app/ridb-safe-sync.php');
    $complete = file_get_contents($root.'/app/ridb-complete-import.php');
    $public = file_get_contents($root.'/app/ridb-public-presentation.php');
    foreach ([$direct,$safe] as $source) {
        $assert(!preg_match('/UPDATE\s+place_campsites\s+SET\s+is_active\s*=\s*0/i',$source),
            'Missing imported Sites cannot deactivate existing Sites');
    }
    $assert(str_contains($safe,'llama_ridb_import_update_place($mainDb,$placeId,$facility,$address)'),
        'Both import paths must share a fill-only Place core update');
    $assert(str_contains($direct,'WHERE id = ? AND latitude IS NULL AND longitude IS NULL'),
        'Place pin fill must require a wholly missing pair');
    $start = strpos($direct,'function llama_ridb_import_upsert_site(');
    $end = strpos($direct,'function llama_ridb_import_upsert_site_facts(');
    $site = substr($direct,$start,$end-$start);
    $assert(str_contains($site,'id = id') && !str_contains($site,'place_id = VALUES(place_id)')
        && !str_contains($site,'is_active = 1') && !str_contains($site,'latitude = VALUES(latitude)'),
        'Duplicate Site must retain its identity, parent, active state and pin');
    $assert(str_contains($site,'place_id <> ?') && str_contains($site,'AND latitude IS NULL AND longitude IS NULL'),
        'Site owner and point guards missing');
    $assert(str_contains($direct,"COALESCE(\x60' . \$column . '\x60, VALUES("), 'Site fact upsert must fill nulls only');
    $assert(str_contains($direct,'official_phone = COALESCE(official_phone, VALUES(official_phone))'),
        'Incomplete official facts must not erase existing values');
    $assert(!str_contains($safe,'llama_ridb_public_clean_site_names('),
        'Existing Site names must not be normalized again during sync');
    $assert(str_contains($public,"if (\$placeId < 1 || empty(\$result['created']))"),
        'Public initial-import normalization must not rewrite existing Places');
    $metadata = substr($complete,strpos($complete,'function llama_ridb_complete_site_metadata('));
    $assert(strpos($metadata,'if (!$rows) return 0;') < strpos($metadata,'DELETE FROM place_campsite_features'),
        'Empty supplemental metadata must not delete existing metadata');
    $media = substr($complete,strpos($complete,'function llama_ridb_complete_site_media('));
    $assert(strpos($media,'if (!$records)') < strpos($media,'DELETE FROM place_campsite_images'),
        'Empty or unusable media must not delete existing images');
});

$check('Research Scout combines linked RIDB evidence without losing source identity', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/research-scout-pilot.php';
    $records = [
        '123'=>['cached'=>['FacilityDescription'=>'Flush toilets are provided.','FacilityDirections'=>'Follow the paved road.',
            'private_key'=>'not-public'],'fresh'=>['FacilityImportantNotices'=>'Dogs must be leashed.']],
        '456'=>['cached'=>['FacilityDescription'=>'Flush toilets are provided.',
            'FacilityUseFeeDescription'=>'Extra vehicles cost $10 per night.'],'fresh'=>[]],
    ];
    $evidence = llama_research_pilot_linked_sources(['description'=>'Campground description.'],[],$records);
    $texts = array_column($evidence['sources'],'text');
    $assert(count(array_keys($texts,'Flush toilets are provided.',true)) === 1,'Duplicate passage must appear once');
    $labels = array_column($evidence['sources'],'label','text');
    $assert(str_contains($labels['Flush toilets are provided.'],'#123')
        && str_contains($labels['Flush toilets are provided.'],'#456'),'Deduplication must retain both facility IDs');
    $assert(str_contains($labels['Dogs must be leashed.'],'Fresh RIDB')
        && str_contains($labels['Extra vehicles cost $10 per night.'],'#456')
        && !str_contains(implode("\n",$texts),'not-public'),'Fresh and cached official evidence must remain attributable');
    $long = str_repeat('Long description. ',3000);
    $bounded = llama_research_pilot_linked_sources(['description'=>$long],[],[
        '123'=>['cached'=>['FacilityDescription'=>$long]],
        '456'=>['cached'=>['FacilityImportantNotices'=>'Pets must be leashed.','FacilityDescription'=>str_repeat('Different description. ',3000)]],
    ]);
    $assert(array_sum(array_map('strlen',array_column($bounded['sources'],'text'))) <= 42000
        && $bounded['truncated'] && in_array('Pets must be leashed.',array_column($bounded['sources'],'text'),true),
        'A long first record must not crowd out the later facility notice');
    $ctx = ['name'=>'Fixture','source'=>implode("\n",$texts),'sources'=>$evidence['sources'],'ridb_ids'=>['123','456'],
        'fields'=>['amenity_toilets'=>llama_research_pilot_question(llama_report_question('amenity_toilets'),'place')]];
    $payload = json_decode(llama_research_pilot_payload($ctx)['input'],true);
    $assert($payload['ridb_ids'] === ['123','456'],'All associated IDs must reach the model');
    $proposals = llama_research_pilot_validate($ctx,['proposals'=>[
        ['key'=>'amenity_toilets','value'=>'flush','evidence'=>'Flush toilets are provided.'],
    ]]);
    $assert(count($proposals) === 1 && str_contains($proposals[0]['source_label'],'#456'),'Proposal lost linked source attribution');
    $source = file_get_contents(dirname(__DIR__).'/app/research-scout-pilot.php');
    $page = file_get_contents(dirname(__DIR__).'/admin/research-place.php');
    $assert(str_contains($source,'SELECT DISTINCT source_external_id FROM place_external_sources')
        && str_contains($page,"in_array(\$refreshId,\$context['ridb_ids'],true)"),'Authoritative associations must control lookup and refresh');
});

$check('Expanded Research Scout separates universal Site facts and named RIDB evidence', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/research-scout-pilot.php';
    $sources = llama_research_pilot_sources(
        ['description'=>'<h2>Facilities</h2><p>Each site has picnic tables &amp; fire rings.</p><p>The campground has 44 sites.</p>'],
        ['source_provider'=>'Recreation.gov / RIDB','fee_description'=>'Extra vehicles cost $10 per night.'],
        ['FacilityDescription'=>'<p>Flush toilets are provided.</p>','FacilityDirections'=>'Follow the paved road.',
            'private_key'=>'not-public'],
        ['FacilityImportantNotices'=>'Each site has a grill.']
    );
    $joined = implode("\n",array_column($sources,'text'));
    $assert(str_contains($joined,'picnic tables & fire rings.') && !str_contains($joined,'<p>'), 'HTML must be readable plain text');
    $assert(str_contains($joined,'Extra vehicles cost $10 per night.') && str_contains($joined,'Follow the paved road.')
        && str_contains($joined,'Each site has a grill.') && !str_contains($joined,'not-public'), 'Public-source allowlist failed');
    $siteFields = llama_research_pilot_site_fields();
    $assert(isset($siteFields['all_sites:amenity_picnic_table'],$siteFields['all_sites:amenity_fire_ring'],$siteFields['all_sites:amenity_grill'])
        && !isset($siteFields['amenity_picnic_table'],$siteFields['all_sites:site_rating']), 'Site scope separation failed');
    $context = ['name'=>'Fixture Campground','source'=>$joined,'sources'=>$sources,'fields'=>[
        'all_sites:amenity_picnic_table'=>$siteFields['all_sites:amenity_picnic_table'],
        'all_sites:amenity_grill'=>$siteFields['all_sites:amenity_grill'],
        'campsite_count'=>llama_research_pilot_question(llama_report_question('campsite_count'),'place'),
        'amenity_toilets'=>llama_research_pilot_question(llama_report_question('amenity_toilets'),'place'),
    ]];
    $results = llama_research_pilot_validate($context,['proposals'=>[
        ['key'=>'all_sites:amenity_picnic_table','value'=>'1','evidence'=>'Each site has picnic tables & fire rings.'],
        ['key'=>'all_sites:amenity_grill','value'=>'1','evidence'=>'Each site has a grill.'],
        ['key'=>'campsite_count','value'=>'44','evidence'=>'The campground has 44 sites.'],
        ['key'=>'amenity_toilets','value'=>'flush','evidence'=>'Flush toilets are provided.'],
        ['key'=>'amenity_picnic_table','value'=>'1','evidence'=>'Each site has picnic tables & fire rings.'],
        ['key'=>'campsite_count','value'=>'-100','evidence'=>'The campground has 44 sites.'],
    ]]);
    $byKey = array_column($results,null,'key');
    $assert(count($results) === 4 && $byKey['amenity_picnic_table']['scope'] === 'all_sites'
        && $byKey['campsite_count']['scope'] === 'place' && $byKey['campsite_count']['value'] === '44',
        'Universal and Place numeric proposals did not validate');
    $assert(str_contains($byKey['amenity_grill']['source_label'],'Fresh RIDB')
        && str_contains($byKey['amenity_toilets']['source_label'],'Cached RIDB'), 'Evidence attribution lost');
    $assert(!llama_research_pilot_validate($context,['proposals'=>[
        ['key'=>'amenity_toilets','value'=>'flush','evidence'=>'Extra vehicles cost $10 per night.'."\n".'Flush toilets are provided.'],
    ]]), 'Evidence may not span source passages');
    $payload = llama_research_pilot_payload($context);
    $assert(!isset($payload['tools']) && str_contains($payload['input'],'Fresh RIDB'), 'Source expansion must not enable paid tools');
});

$check('Research Scout extraction pilot validates evidence and bounds paid calls', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/research-scout-pilot.php';
    $context = ['name'=>'Test Campground','source'=>'Flush toilets are provided. Drinking water is seasonal.',
        'fields'=>[
            'amenity_toilets'=>['label'=>'Toilets','options'=>['flush'=>'Flush toilet','no'=>'No toilets']],
            'amenity_potable_water'=>['label'=>'Potable water','options'=>['1'=>'Yes','0'=>'No','2'=>'Seasonal']],
        ]];
    $validated = llama_research_pilot_validate($context,['proposals'=>[
        ['key'=>'amenity_toilets','value'=>'flush','evidence'=>'Flush toilets are provided.'],
        ['key'=>'amenity_potable_water','value'=>'2','evidence'=>'Drinking water is seasonal.'],
        ['key'=>'amenity_wifi','value'=>'1','evidence'=>'Flush toilets are provided.'],
        ['key'=>'amenity_toilets','value'=>'invalid','evidence'=>'Flush toilets are provided.'],
        ['key'=>'amenity_toilets','value'=>'no','evidence'=>'Invented evidence'],
    ]]);
    $assert(count($validated) === 2, 'Only eligible choices with literal source evidence may survive');
    $assert($validated[0]['value'] === 'flush' && $validated[1]['value'] === '2', 'Valid facts were lost');
    $duplicates = llama_research_pilot_validate($context,['proposals'=>[
        ['key'=>'amenity_toilets','value'=>'flush','evidence'=>'Flush toilets are provided.'],
        ['key'=>'amenity_toilets','value'=>'no','evidence'=>'Flush toilets are provided.'],
    ]]);
    $assert(!$duplicates, 'Conflicting proposals must be excluded');
    $payload = llama_research_pilot_payload($context);
    $assert($payload['model'] === 'gpt-6-luna' && $payload['max_output_tokens'] === 8192 && $payload['reasoning']['effort'] === 'medium'
        && $payload['store'] === false && !isset($payload['tools']), 'Unexpected pilot model or tool use');
    $assert(llama_research_pilot_cost(8000,1000) === 1500, 'Incorrect conservative cost estimate');
    $assert(llama_research_pilot_cost(1050000,8192) <= llama_research_pilot_reservation(), 'Maximum context cost exceeds reservation');
    $source = file_get_contents(dirname(__DIR__) . '/app/research-scout-pilot.php');
    $reserveAt = strpos($source,'$id = llama_research_budget_reserve(');
    $detachAt = strpos($source,'$http = llama_database_wait_without_idle_primary(');
    $httpAt = strpos($source,'curl_exec($curl)');
    $finishAt = strpos($source,'llama_research_budget_finish($db,$id,$cost');
    $assert($reserveAt !== false && $detachAt !== false && $httpAt !== false && $finishAt !== false
        && $reserveAt < $detachAt && $detachAt < $httpAt && $httpAt < $finishAt,
        'Paid call must follow committed budget reservation and reconnect before settlement');
    $assert(!str_contains($source, 'llama_place_report_publish_data('), 'Pilot must not publish answers');
    $page = file_get_contents(dirname(__DIR__) . '/admin/research-place.php');
    $paidEntry = strpos($page, '$result = llama_research_run_execute(');
    $runStart = strpos($page, '$runId = llama_research_run_start(');
    $adminGuard = strpos($page, 'moderation_require_admin()');
    $nonceCheck = strpos($page, 'hash_equals($pending[\'token\'],$nonce)');
    $csrfGuard = strpos($page, 'moderation_verify_csrf(', strpos($page, '$pending ='));
    $nonceConsume = strpos($page, "unset(\$_SESSION['research_pilot_nonce'])", strpos($page, '$pending ='));
    $assert($paidEntry !== false && $runStart !== false && $adminGuard !== false
        && $nonceCheck !== false && $csrfGuard !== false && $nonceConsume !== false
        && $adminGuard < $csrfGuard && $csrfGuard < $nonceCheck && $nonceCheck < $nonceConsume
        && $nonceConsume < $runStart && $runStart < $paidEntry
        && !str_contains($page, 'llama_research_pilot_run(')
        && !str_contains($page, 'llama_research_pilot_run_workflow('),
        'Paid pilot must require admin, CSRF, one-time submission and durable run initialization');
    $runs = file_get_contents(dirname(__DIR__) . '/app/research-scout-runs.php');
    $assert(str_contains($runs, 'llama_research_pilot_run($db,$input,$search)')
        && str_contains($runs, 'llama_research_pilot_run_workflow($db,$context,$checkpoint)'),
        'Saved-run executor must delegate to the budget-protected pilot');
});

$check('Research Scout expands factual questions from the current form and validates multi-choice answers', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/research-scout-apply-place.php';
    require_once dirname(__DIR__).'/app/research-scout-individual-fields.php';
    $base = ['name'=>'Fixture','type'=>'developed-campground','_answer_state'=>[]];
    $fields = llama_research_pilot_fields($base,[]);
    $assert(isset($fields['amenity_dishwashing_station'],$fields['amenity_campground_host']),
        'Previously omitted campground amenities must be research candidates');
    $assert(!isset($fields['name'],$fields['latitude'],$fields['visited_at'],$fields['nearest_fuel']),
        'Identity, calculated services and invented visit history must stay out');
    $site = llama_research_individual_site_fields();
    $assert(isset($site['step_free_access'],$site['flat_walking_surface']),
        'Site research must include explicit access details');
    $assert(!isset($site['connectivity_overall'],$site['sensory_strong_odors'],$site['site_rating']),
        'Do not manufacture subjective or cellular ratings from official text');
    $child = llama_report_question('dogs_required_to_be_leashed');
    $assert(llama_research_question_may_apply(['type'=>'developed-campground'],$child),
        'A missing parent must not hide a potentially applicable child from research');
    $assert(!llama_research_question_may_apply(['type'=>'developed-campground','pets_allowed'=>'0'],$child),
        'A known contrary parent must not be replaced');
    $field = llama_report_question('landscape_views');
    $question = llama_research_pilot_question($field,'site');
    $assert($question['type'] === 'multiselect','Research supports list fields from the questionnaire');
    $value = '["forest-woodland","water"]';
    $parsed = llama_place_report_parse_answer($field,llama_research_proposal_input($field,$value));
    $assert($parsed['value'] === ['forest-woodland','water']
        && llama_research_proposal_label($field,$parsed['value'],$value) !== '',
        'List answers must become actual questionnaire choices');
    $bad = false;
    try { llama_research_proposal_input($field,'[]'); } catch (InvalidArgumentException $e) { $bad = true; }
    $assert($bad,'Missing evidence must not turn into an empty list answer');
    $bad = false;
    try { llama_place_report_parse_answer($field,llama_research_proposal_input($field,'["invalid-choice"]')); }
    catch (InvalidArgumentException $e) { $bad = true; }
    $assert($bad,'Invented list choices must be rejected');
});

$check('Research Scout accounts for every eligible question and serializes numeric choice keys', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/research-scout-pilot.php';
    $context = ['name'=>'Fixture','source'=>'Each site has a picnic table. Flush toilets are provided.',
        'fields'=>[
            'all_sites:amenity_picnic_table'=>llama_research_pilot_question(llama_report_question('amenity_picnic_table'),'all_sites'),
            'amenity_toilets'=>llama_research_pilot_question(llama_report_question('amenity_toilets'),'place'),
            'amenity_potable_water'=>llama_research_pilot_question(llama_report_question('amenity_potable_water'),'place'),
            'amenity_showers'=>llama_research_pilot_question(llama_report_question('amenity_showers'),'place'),
            'amenity_laundry'=>llama_research_pilot_question(llama_report_question('amenity_laundry'),'place'),
        ]];
    $payload = json_decode(llama_research_pilot_payload($context)['input'],true);
    $choices = $payload['questions'][0]['options'];
    $assert(in_array(['value'=>'1','label'=>'Yes'],$choices,true)
        && in_array(['value'=>'0','label'=>'No'],$choices,true), 'Binary values must be explicit strings');
    $diagnostics = null;
    $proposals = llama_research_pilot_validate($context,['proposals'=>[
        ['key'=>'all_sites:amenity_picnic_table','value'=>'1','evidence'=>'Each site has a picnic table.'],
        ['key'=>'all_sites:amenity_picnic_table','value'=>'1','evidence'=>'Each site has a picnic table.'],
        ['key'=>'amenity_toilets','value'=>'Flush toilet','evidence'=>'Flush toilets are provided.'],
        ['key'=>'amenity_potable_water','value'=>'','evidence'=>''],
        ['key'=>'amenity_showers','value'=>'1','evidence'=>'Invented evidence.'],
        ['key'=>'not_eligible','value'=>'1','evidence'=>'Each site has a picnic table.'],
    ]],$diagnostics);
    $assert(count($proposals) === 1 && $diagnostics['unrecognized'] === 1
        && $diagnostics['counts'] === ['accepted'=>1,'choice_rejected'=>1,'unsupported'=>1,'evidence_rejected'=>1,'omitted'=>1],
        'Coverage must distinguish valid, rejected, unsupported and omitted questions');
});

$check('Research Scout selected Site pricing and seasonal operations preserve exact scope', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/research-scout-selected-rates.php';
    $season=['id'=>12,'is_active'=>1,'is_recurring'=>1,'start_mmdd'=>'05-01','end_mmdd'=>'09-30'];
    $item=['kind'=>'rate','scope'=>'site_group','target'=>'Reservable sites','fee_kind'=>'camping',
        'amount_min'=>'15','amount_max'=>'15','unit'=>'night','date_kind'=>'none','start'=>'','end'=>'',
        'reservation_method'=>'none','qualifiers'=>'','source_index'=>0,'source_label'=>'RIDB fixture',
        'evidence'=>'Reservable sites cost $15 per night.'];
    $operation=llama_research_selected_operation($item,$season);
    $doc=llama_pricing_empty();
    $new=llama_research_selected_rate_document($doc,$operation,[4,9],12,str_repeat('a',64),$item);
    $row=$new['rows'][0];
    $assert($row['match']['site_ids']===[4,9] && $row['match']['site_selection']
        && $row['price']===null && $row['seasons'][0]['season_id']===12
        && $row['seasons'][0]['price']===15.0,'Selected Site and season pricing must not become a universal rate');
    $assert($new['profile']===$doc['profile'],'Existing profile must not change');
    $assert(llama_research_selected_rate_conflict($new,['id'=>4],12,'night')
        && !llama_research_selected_rate_conflict($new,['id'=>5],12,'night')
        && !llama_research_selected_rate_conflict($new,['id'=>4],13,'night'),
        'Existing selected Site prices block overlapping writes but not other Sites or seasons');
    $extra=array_replace($item,['fee_kind'=>'extra_vehicle','unit'=>'vehicle_night','amount_min'=>'5','amount_max'=>'5',
        'evidence'=>'Extra vehicles cost $5 per night.']);
    $assert(llama_research_selected_operation($extra,$season)['unit']==='vehicle_night','Extra vehicle charge remains separate');
    $booking=array_replace($item,['kind'=>'reservation','fee_kind'=>'none','unit'=>'none','amount_min'=>'','amount_max'=>'',
        'reservation_method'=>'first_come','evidence'=>'Sites 1 and 3 are first-come, first-served.']);
    $assert(llama_research_selected_operation($booking,$season)===['type'=>'reservation','method'=>'first_come'],
        'Explicit FCFS is a booking method, not an open status');
    $closed=array_replace($booking,['kind'=>'closure','reservation_method'=>'none','date_kind'=>'annual',
        'start'=>'05-01','end'=>'09-30','evidence'=>'Sites 1 and 3 are closed annually May 1 through September 30.']);
    $assert(llama_research_selected_operation($closed,$season)===['type'=>'closure'],'Exact seasonal closure is separate from booking');
    foreach ([
        array_replace($item,['amount_max'=>'25']),
        array_replace($item,['date_kind'=>'annual','start'=>'05-01','end'=>'09-29']),
        array_replace($item,['evidence'=>'Weekends cost $15 per night.']),
        array_replace($booking,['reservation_method'=>'mixed']),
        array_replace($booking,['reservation_method'=>'reservable','evidence'=>'Sites are not reservable.']),
        array_replace($closed,['date_kind'=>'none','start'=>'','end'=>'']),
        array_replace($closed,['evidence'=>'The road is closed annually May 1 through September 30.']),
        array_replace($closed,['evidence'=>'Sites may be closed annually May 1 through September 30.']),
        array_replace($closed,['evidence'=>'Sites are not closed annually May 1 through September 30.']),
    ] as $invalid) {
        $blocked=false;
        try { llama_research_selected_operation($invalid,$season); }
        catch (InvalidArgumentException $e) { $blocked=true; }
        $assert($blocked,'Unclear rates, methods or closure dates must remain manual');
    }
    $source=file_get_contents(dirname(__DIR__).'/app/research-scout-selected-rates.php');
    $page=file_get_contents(dirname(__DIR__).'/admin/research-selected-rates.php');
    $assert(str_contains($source,"['site_reservation_method'=>'answer'],['site_reservation_method'=>\$operation['method']],null")
        && str_contains($source,"llama_season_save_target_answers(\$db,\$placeId,\$seasonId,\$target,\$actor,[],[],'closed')")
        && str_contains($source,'admin_cpr_insert_research_document('),'Canonical writers must separate booking, closure and price');
    $assert(str_contains($source,'$ready===$ids') && str_contains($source,'$db->rollBack()')
        && strpos($page,'moderation_verify_csrf(')<strpos($page,'llama_research_selected_rates_apply('),
        'Selection must be all-or-nothing, authorized and atomic');
});

$check('Published Standard Electric and Standard Nonelectric rates stay separate in one dated season', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/research-scout-apply-rates.php';
    $base=['kind'=>'rate','scope'=>'site_group','target'=>'Standard Electric','fee_kind'=>'camping',
        'amount_min'=>'24','amount_max'=>'24','unit'=>'night','date_kind'=>'dated','start'=>'2027-05-15','end'=>'2027-09-14',
        'reservation_method'=>'none','qualifiers'=>'','source_index'=>0,'source_label'=>'Official fixture',
        'evidence'=>'Standard Electric $24 per night May 15 through September 14, 2027.'];
    $other=array_replace($base,['target'=>'Standard Nonelectric','amount_min'=>'18','amount_max'=>'18',
        'evidence'=>'Standard Nonelectric $18 per night May 15 through September 14, 2027.']);
    $season=['id'=>9,'is_active'=>1,'is_recurring'=>0,'starts_on'=>'2027-05-15','ends_on'=>'2027-09-14'];
    $rows=llama_research_rates_review_proposals(['rate_closure_proposals'=>[$base,$other]]);
    $hashes=array_keys($rows);
    $states=array_fill_keys($hashes,['decision'=>'approved']);
    $coverage=['standard_electric'=>['ids'=>[1],'uncertain'=>0],'standard_nonelectric'=>['ids'=>[2],'uncertain'=>0]];
    $doc=llama_pricing_empty();
    $plan=llama_research_rates_apply_plan($rows,$states,$doc,[$season],[],[],$coverage,true);
    $assert($plan['rows'][$hashes[0]]['action'] && $plan['rows'][$hashes[1]]['action'],'Disjoint electrical groups must not conflict');
    $doc=$plan['rows'][$hashes[0]]['action']['document'];
    $plan=llama_research_rates_apply_plan($rows,$states,$doc,[$season],[],[],$coverage,true);
    $doc=$plan['rows'][$hashes[1]]['action']['document'];
    $assert($doc['rows'][0]['match']['raw_type']==='STANDARD ELECTRIC'
        && $doc['rows'][1]['match']['raw_type']==='STANDARD NONELECTRIC'
        && $doc['rows'][0]['seasons'][0]['price']===24.0
        && $doc['rows'][1]['seasons'][0]['price']===18.0,'Exact Site type and published seasonal price must be preserved');
    $coverage['standard_nonelectric']['uncertain']=1;
    $plan=llama_research_rates_apply_plan($rows,$states,llama_pricing_empty(),[$season],[],[],$coverage,true);
    $assert(!$plan['rows'][$hashes[1]]['action'],'Ambiguous Site coverage remains an exception');
});

$check('Official web pricing binds evidence to exact campground and preserves disagreements', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/research-scout-batch.php';
    $url='https://www.recreation.gov/camping/campgrounds/123';
    $agency='https://www.fs.usda.gov/r02/example/recreation/fixture-campground';
    $seasonsUrl=$url.'?tab=seasons';
    $pages=llama_research_rates_official_pages(['123'],[['url'=>$agency]]);
    $assert($pages===[$seasonsUrl,$agency],'Open exact Seasons & Fees tab before agency sources');
    $assert(llama_research_rates_official_pages(['10054678'],[])===['https://www.recreation.gov/camping/campgrounds/10054678?tab=seasons'],'Cherokee uses the exact consumer tab URL');
    $context=['name'=>'Fixture Campground','locality'=>'Colorado','sources'=>[],
        'ridb_ids'=>['123'],'official_web_pages'=>[['url'=>$agency]],'official_pages'=>$pages];
    $item=['kind'=>'rate','scope'=>'whole_place','target'=>'All campsites','fee_kind'=>'camping',
        'amount_min'=>'18','amount_max'=>'18','unit'=>'night','date_kind'=>'none','start'=>'','end'=>'',
        'reservation_method'=>'none','qualifiers'=>'','source_index'=>-1,'evidence'=>'All campsites cost $18 per night.',
        'source_url'=>$url];
    $payload=llama_research_rates_ai_payload($context,true);
    $assert(isset($payload['tools']) && in_array('source_url',$payload['text']['format']['schema']['properties']['proposals']['items']['required'],true),
        'Web mode requires consulted source URLs and budgeted search');
    $valid=llama_research_rates_ai_validate($context,['proposals'=>[$item]],true,[$url=>true]);
    $assert(count($valid['items'])===1 && llama_research_batch_rate_eligible($valid['items'][0],['123']),
        'Exact consulted official page may support an automatic rate');
    $tabItem=array_replace($item,['source_url'=>$seasonsUrl]);
    $tabResult=llama_research_rates_ai_validate($context,['proposals'=>[$tabItem]],true,[$seasonsUrl=>true]);
    $assert(count($tabResult['items'])===1 && llama_research_batch_rate_eligible($tabResult['items'][0],['123']),
        'Consulted exact Seasons & Fees tab qualifies at extraction and application');
    $assert(!llama_research_rate_source_bound($url.'?tab=reviews',['123'],[])
        && !llama_research_rate_source_bound($url.'?tab=seasons&extra=1',['123'],[])
        && !llama_research_rate_source_bound('https://www.recreation.gov/camping/campgrounds/124?tab=seasons',['123'],[]),
        'Unrelated tabs, query parameters and other campgrounds cannot qualify');
    $assert(!llama_research_rates_ai_validate($context,['proposals'=>[$item]],true,[])['items'],
        'Unconsulted URL must not qualify');
    foreach (['https://www.recreation.gov/camping/campgrounds/124','https://www.recreation.gov/camping/campsites/123',
        'https://www.fs.usda.gov/r02/example','https://thedyrt.com/camping/fixture'] as $wrong) {
        $assert(!llama_research_rates_ai_validate($context,['proposals'=>[array_replace($item,['source_url'=>$wrong])]],true,[$wrong=>true])['items'],
            'Wrong Place or unapproved domain must not qualify');
    }
    $assert(llama_research_rate_source_bound($agency,['123'],$context['official_web_pages'])
        && !llama_research_rate_source_bound($agency,['123'],[]),
        'Agency URL must still be bound to the Place at application');
    $local=llama_research_batch_empty();
    $cached=$item; unset($cached['source_url']); $cached['source_index']=0; $cached['source_label']='Cached RIDB facility fees';
    $local['rate_closure_proposals']=[$cached];
    $web=llama_research_batch_empty();
    $web['rate_closure_proposals']=[$valid['items'][0],array_replace($valid['items'][0],
        ['amount_min'=>'20','amount_max'=>'20','evidence'=>'All campsites cost $20 per night.'])];
    $combined=llama_research_batch_merge_rates($local,$web);
    $assert(count($combined['rate_closure_proposals'])===2 && $combined['web_mode'],
        'Identical evidence is deduplicated; contradictory prices survive');
    $rows=llama_research_rates_review_proposals($combined);
    $hash=array_key_first($rows);
    $plan=llama_research_rates_apply_plan($rows,[$hash=>['decision'=>'approved']],llama_pricing_empty(),[],[],[],
        [''=>['ids'=>[1],'uncertain'=>0]],true);
    $assert(!$plan['rows'][$hash]['action'],'Disagreement must prevent automatic price application');
});

$check('Resource-first reconciliation uses original source identity and explicit co-located Services', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/resource-reconciliation.php';
    $base=['name'=>'RV dump station','osm_type'=>'node','osm_id'=>12410159151,'latitude'=>34.005,'longitude'=>-112.005];
    $r=['name'=>'RV dump station (Arizona node 12410159151)','source_external_id'=>'node/12410159151',
        'source_provider'=>'OpenStreetMap','latitude'=>'34.0050000','longitude'=>'-112.0050000',
        'is_active'=>1,'verified_at'=>null,'parent_place_id'=>null];
    $assert(llama_resource_reconcile_name($r,$base,['name'=>'Speedway #1234'])==='Speedway #1234',
        'An actual source name replaces an import-generated title');
    $assert(llama_resource_reconcile_name(array_replace($r,['name'=>'Curated facility']),$base,['name'=>'Speedway #1234'])===null,
        'Curated title is preserved');
    $assert(llama_resource_reconcile_name($r,$base,['brand'=>'Speedway'])===null,
        'A brand alone does not establish the actual location identity');
    $assert(llama_resource_reconcile_name($r,$base,['addr:street'=>'Main Street','addr:housenumber'=>'123','addr:city'=>'Example'])===
        'RV dump station - Main Street','Road only, not full address');
    $assert(llama_resource_reconcile_name(array_replace($r,['street_address'=>'123 County Road 250','city'=>'Durango','state_region'=>'Colorado']),$base,[])===
        'RV dump station - County Road 250','House numbers removed, numbered roads retained');
    $assert(llama_resource_reconcile_name(array_replace($r,['street_address'=>'25 Road']),$base,[])==='RV dump station - 25 Road',
        'Numbered road itself must not be stripped');
    $assert(llama_resource_reconcile_name($r,$base,['addr:city'=>'Example'])===null,
        'No invented street or city-only title');
    $legacy=array_replace($r,['name'=>'RV dump station - 123 Main Street, Example, Colorado','street_address'=>'123 Main Street','city'=>'Example','state_region'=>'Colorado']);
    $assert(llama_resource_reconcile_name($legacy,$base,[])==='RV dump station - Main Street',
        'Prior automatically generated full-address title can be shortened');
    $assert(llama_resource_reconcile_name(array_replace($legacy,['name'=>'RV dump station - Georges Park']),$base,[])===null,
        'Manually assigned Place context remains untouched');
    foreach (['Drinking water','Public Toilet','Public Shower'] as $label) {
        $b=array_replace($base,['name'=>$label]);
        $row=array_replace($r,['name'=>$label.' (Arizona node 12410159151)']);
        $tags=['addr:street'=>'Malibu Road'];
        $name=llama_resource_reconcile_name($row,$b,$tags);
        $assert($name===$label.' - Malibu Road','Generic water, toilet and shower labels are covered');
        $candidates=llama_resource_reconcile_road_candidates($name,$b,$row,$tags);
        $assert(array_slice($candidates,0,3)===[$label.' - Malibu Road',$label.' A - Malibu Road',$label.' B - Malibu Road'],
            'Readable collision suffixes retain the source service label');
    }
    $toiletBase=array_replace($base,['name'=>'Public Toilet']);
    $toilet=array_replace($r,['name'=>'Public Toilet (Arizona node 12410159151)']);
    $assert(llama_resource_reconcile_name_reason($toilet,$toiletBase,[])==='No road name in saved address or OSM tags',
        'A generic public toilet without a road has an actionable blocker');
    $lookup=['latitude'=>$toilet['latitude'],'longitude'=>$toilet['longitude'],'status'=>'partial',
        'candidate'=>json_encode(['automatic'=>['street_address'=>'123 Malibu Road'],'reason'=>'Street address is unconfirmed or unavailable'])];
    $recovered=llama_resource_reconcile_cached_address($toilet,$lookup);
    $assert(llama_resource_reconcile_name($recovered,$toiletBase,[])==='Public Toilet - Malibu Road',
        'Previously retrieved road context is reused without a new provider request');
    $assert(llama_resource_reconcile_cached_address($toilet,array_replace($lookup,['latitude'=>'35']))===$toilet,
        'Stale coordinate lookup cannot rename a Resource');
    $assert(llama_resource_reconcile_cached_address($toilet,array_replace($lookup,['candidate'=>json_encode(['automatic'=>['street_address'=>'Wrong Road'],'reason'=>'Country or state mismatch'])]))===$toilet,
        'Rejected geographic lookup cannot rename a Resource');
    $assert(llama_resource_reconcile_source_reason(array_replace($toilet,['verified_at'=>'2026-12-06']),$toiletBase,[])==='Verified Resource; automatic changes protected',
        'Verified records explain their protection');
    $assert(llama_resource_reconcile_source_reason(array_replace($toilet,['latitude'=>'35']),$toiletBase,[])==='Coordinates changed since import',
        'Edited coordinates explain the blocker');
    $assert(llama_resource_cleanup_relevance($r,['access'=>'private'])==='Restricted access'
        && llama_resource_cleanup_relevance($r,['tourism'=>'zoo'])==='Potentially unsuitable venue'
        && llama_resource_cleanup_relevance($r,['highway'=>'path'])==='Possible pedestrian-only access'
        && llama_resource_cleanup_relevance($r,[])==='','Explicit evidence flags review without treating missing data as restricted');
    $assert(llama_resource_cleanup_token($r)!==llama_resource_cleanup_token(array_replace($r,['name'=>'Edited'])),
        'Changed Resource snapshots cannot be archived using stale preview tokens');
    $services=llama_resource_reconcile_services(['drinking_water'=>'yes','toilets'=>'yes','shower'=>'no','sanitary_dump_station'=>'yes','fuel:propane'=>'yes'],
        ['dump_station'=>true,'toilet'=>true]);
    $assert($services===['potable_water'=>'drinking_water','propane'=>'fuel:propane'],
        'Only explicit positive same-object tags add Services; existing and inactive rows are protected');
    $assert(llama_resource_reconcile_source_valid($r,$base,[])
        && !llama_resource_reconcile_source_valid(array_replace($r,['latitude'=>'35.0']),$base,[])
        && !llama_resource_reconcile_source_valid($r,$base,['access'=>'private'])
        && !llama_resource_reconcile_source_valid(array_replace($r,['verified_at'=>'2026-12-02']),$base,[]),
        'Changed, verified and restricted records are not automatically edited');
    $source=file_get_contents(dirname(__DIR__).'/app/resource-reconciliation.php');
    $assert(str_contains($source,'r.id>?') && str_contains($source,'ORDER BY r.id LIMIT ') && str_contains($source,'min(25,$limit)')
        && str_contains($source,'llama_research_resource_link_mapped(')
        && str_contains($source,'INSERT INTO resource_services')
        && !str_contains($source,'DELETE FROM resource_services'),'Bounded batch reuses existing records and never replaces Services');
});

$check('Campground Resource reconciliation preserves distinct mapped facilities and rejects ambiguous ownership', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/research-scout-resource-matching.php';
    $ring=[[-112.01,34],[-112,34],[-112,34.01],[-112.01,34.01],[-112.01,34]];
    $assert(llama_research_resource_strict_interior($ring,34.005,-112.005)
        && !llama_research_resource_strict_interior($ring,34.005,-112)
        && !llama_research_resource_strict_interior($ring,34.005,-111.999)
        && !llama_research_resource_strict_interior($ring,34.005,-112.000005),
        'Strict interior test rejects coincident and near-boundary points');
    $candidate=['service'=>'dump_station'];
    $row=['id'=>12,'name'=>'RV dump station (Arizona node 12410159151)','source_external_id'=>'node/12410159151',
        'source_provider'=>'OpenStreetMap','latitude'=>'35.1234567','longitude'=>'-112.1234567',
        'is_active'=>1,'service_active'=>1,'service_type'=>'dump_station','inside_place'=>1,'other_place'=>0,
        'verified_at'=>null,'parent_place_id'=>null,'access_policy'=>'unknown'];
    $assert(llama_research_resource_match_decision($row,$candidate)==='link','Exact interior and generic service match qualifies');
    foreach ([['inside_place'=>0],['other_place'=>1],['verified_at'=>'2026-12-01'],['is_active'=>0],
        ['service_active'=>0],['name'=>'Speedway #1234'],['access_policy'=>'public'],['source_provider'=>'Manual']] as $change) {
        $assert(llama_research_resource_match_decision(array_replace($row,$change),$candidate)==='review',
            'Uncertain ownership and existing curated data must not be moved automatically');
    }
    $assert(llama_research_resource_match_decision(array_replace($row,['service_type'=>'toilet']),$candidate)==='unrelated',
        'Matching must use individual Services');
    $other=array_replace($row,['id'=>13,'source_external_id'=>'node/13','name'=>'RV dump station','longitude'=>'-112.1235000']);
    $matches=llama_research_resource_match_findings(['dump'=>$candidate],['rows'=>[$row,$other],'complete'=>true]);
    $assert(count($matches['dump']['mapped_matches'])===2,'Separate physical points remain separate records');
    $assert(llama_research_resource_generic_name('RV dump station (Arizona node 12410159151)','dump_station','node/12410159151')
        && !llama_research_resource_generic_name('Speedway #1234','dump_station','node/12410159151'),
        'Only generic imported names are replaced');
    $source=file_get_contents(dirname(__DIR__).'/app/research-scout-resource-matching.php');
    $apply=file_get_contents(dirname(__DIR__).'/app/research-scout-resources.php');
    $assert(str_contains($source,'ST_Contains(') && str_contains($source,'ST_Intersects(')
        && str_contains($source,'UPDATE resources SET parent_place_id=?,name=?,slug=?,updated_by=?'),
        'Boundary matching and narrow writes preserve the existing identity and service data');
    $assert(strpos($apply,'llama_research_resource_link_mapped(')<strpos($apply,'admin_resource_save(')
        && str_contains($apply,'no duplicate created.'),'Existing mapped Resources must be considered before creation');
});

$check('Research Scout creates only supported shared Resource candidates without invented GPS', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/research-scout-batch.php';
    $answer=static fn($value):array=>['recorded'=>true,'state'=>'answered','value'=>$value];
    $current=['amenity_toilets'=>$answer('pit'),'amenity_potable_water'=>$answer(2),
        'amenity_water_filling_station'=>$answer(true),'amenity_showers'=>$answer(false),
        'amenity_wifi'=>['recorded'=>true,'state'=>'unknown','value'=>null],
        'amenity_laundry'=>$answer(true),'amenity_camp_store'=>$answer(true),
        'amenity_fire_ring'=>$answer(true)];
    $proposed=['amenity_wifi'=>['value'=>'1','source_label'=>'Example','source_url'=>'','evidence'=>'WiFi provided.'],
        'amenity_dump_station'=>['value'=>'1','source_label'=>'Example','source_url'=>'','evidence'=>'Shared dump station.']];
    $candidates=llama_research_resource_candidates($current,$proposed);
    $assert(isset($candidates['amenity_toilets'],$candidates['amenity_potable_water'],$candidates['amenity_water_filling_station'],
        $candidates['amenity_laundry'],$candidates['amenity_dump_station']),'Confirmed shared services and unrecorded research findings are discoverable');
    $assert(!isset($candidates['amenity_showers'],$candidates['amenity_wifi'],$candidates['amenity_camp_store'],$candidates['amenity_fire_ring']),
        'No, recorded Unknown, unspecified retail services and Site equipment cannot become new Resources');
    $assert($candidates['amenity_potable_water']['status']==='seasonal' && !$candidates['amenity_dump_station']['confirmed'],
        'Seasonal water and unapplied proposals retain their distinct states');
    $assert(llama_research_resource_candidates($current+['amenity_none'=>$answer(true)],$proposed)===[],
        'Contradictory no-shared-amenities answer blocks creation');
    $existing=[['id'=>10,'name'=>'Bathhouse','resource_type'=>'restroom_facility','service_type'=>'toilet'],
        ['id'=>11,'name'=>'Water spigot','resource_type'=>'water_station','service_type'=>'potable_water']];
    $assert(llama_research_resource_duplicate($candidates['amenity_toilets'],$existing)
        && llama_research_resource_duplicate($candidates['amenity_potable_water'],$existing)
        && !llama_research_resource_duplicate($candidates['amenity_water_filling_station'],$existing),
        'Existing services are preserved without suppressing a distinct filling service');
    foreach (llama_research_resource_definitions() as $def) {
        $assert(isset(llama_resource_types()[$def['type']],llama_resource_service_types()[$def['service']]),'Resource discovery uses actual type and service choices');
    }
    $source=file_get_contents(dirname(__DIR__).'/app/research-scout-resources.php');
    $writer=file_get_contents(dirname(__DIR__).'/app/admin-resources.php');
    $batch=file_get_contents(dirname(__DIR__).'/app/research-scout-batch.php');
    $assert(str_contains($source,'admin_resource_save(') && str_contains($source,"'coordinates'=>''")
        && str_contains($source,'FOR UPDATE') && str_contains($source,'$db->rollBack()')
        && str_contains($writer,'$allowUnmappedLinkedCreate && $resourceId === 0 && $parentPlaceId > 0'),
        'Only the explicit linked creator permits missing GPS; use locked existing writer');
    $assert(str_contains($batch,'$queue[] = -2;') && str_contains($batch,'llama_research_resource_apply('),
        'Resource discovery and application must be part of the campground run');
});

$check('Campground research automatically saves only eligible cached official rate findings', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/research-scout-batch.php';
    $item=['kind'=>'rate','scope'=>'whole_place','target'=>'All campsites','fee_kind'=>'camping',
        'amount_min'=>'18','amount_max'=>'18','unit'=>'night','date_kind'=>'none','start'=>'','end'=>'',
        'reservation_method'=>'none','qualifiers'=>'','source_index'=>0,'evidence'=>'All campsites cost $18 per night.',
        'source_label'=>'Cached RIDB facility fees (facility #123)'];
    $assert(llama_research_batch_rate_eligible($item),'Exact official nightly price qualifies for the guarded writer');
    foreach ([['source_label'=>'Existing Place description'],['amount_max'=>'25'],['unit'=>'day'],
        ['qualifiers'=>'weekends'],['scope'=>'individual_sites','target'=>'Site 2'],['fee_kind'=>'extra_vehicle']] as $change) {
        $assert(!llama_research_batch_rate_eligible(array_replace($item,$change)),
            'Unverified source, ambiguous price or unsupported scope must remain an exception');
    }
    $season=array_replace($item,['kind'=>'operating_season','target'=>'','fee_kind'=>'none','unit'=>'none',
        'amount_min'=>'','amount_max'=>'','date_kind'=>'annual','start'=>'04-01','end'=>'10-31',
        'evidence'=>'Open annually from April 1 through October 31.']);
    $assert(llama_research_batch_rate_eligible($season)
        && !llama_research_batch_rate_eligible(array_replace($season,['kind'=>'closure'])),
        'Operating season is distinct from a closure notice');
    $reservation=array_replace($item,['kind'=>'reservation','fee_kind'=>'none','unit'=>'none',
        'amount_min'=>'','amount_max'=>'','reservation_method'=>'required','evidence'=>'All campsites require reservations.']);
    $assert(llama_research_batch_rate_eligible($reservation)
        && !llama_research_batch_rate_eligible(array_replace($reservation,['reservation_method'=>'mixed'])),
        'Mixed booking methods require exact Site matching, not universal changes');
    $result=llama_research_batch_empty();
    $result['rate_closure_proposals']=[$item,$season,$reservation];
    $hashes=array_keys(llama_research_rates_review_proposals($result));
    $parent=llama_research_batch_empty();
    $parent['campground_batch']=['queue'=>[0,11,-1],'cursor'=>3,'auto_apply'=>true,
        'pending_apply'=>['run_id'=>str_repeat('a',32),'site_id'=>-1,'hashes'=>$hashes]];
    $assert(json_decode(llama_research_run_encode($parent),true,512,JSON_THROW_ON_ERROR)['campground_batch']
        === $parent['campground_batch'],'Final rates application must survive interrupted processing');
    $source=file_get_contents(dirname(__DIR__).'/app/research-scout-batch.php');
    $assert(str_contains($source,'$queue[] = -1;')
        && str_contains($source,'llama_research_batch_rates_target($db,$placeId,$mode)')
        && str_contains($source,'llama_research_rates_apply_preview($db,$placeId,$id)')
        && str_contains($source,'llama_research_rates_apply($db,$placeId,$id,$actor,$hash,$plan[\'version\'],true,true)'),
        'Rate research must follow Sites and reuse the guarded pricing application path');
});

$check('Research Scout approved pricing application preserves existing rates and calendar scope', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/research-scout-apply-rates.php';
    $item=['kind'=>'rate','scope'=>'whole_place','target'=>'All campsites','fee_kind'=>'camping',
        'amount_min'=>'15','amount_max'=>'15','unit'=>'night','date_kind'=>'none','start'=>'','end'=>'',
        'reservation_method'=>'none','qualifiers'=>'','source_index'=>0,'evidence'=>'All campsites cost $15 per night.',
        'source_label'=>'RIDB fixture'];
    $rows=llama_research_rates_review_proposals(['rate_closure_proposals'=>[$item]]);
    $hash=array_key_first($rows);
    $states=[$hash=>['decision'=>'approved']];
    $doc=llama_pricing_empty();
    $coverage=[''=>['ids'=>[1,2],'uncertain'=>0],'single'=>['ids'=>[1],'uncertain'=>0],
        'group'=>['ids'=>[2],'uncertain'=>0]];
    $plan=llama_research_rates_apply_plan($rows,$states,$doc,[],[],[],$coverage,true);
    $action=$plan['rows'][$hash]['action'];
    $assert($action['type']==='rate' && $action['document']['rows'][0]['price']===15.0
        && $action['site_ids']===[1,2],'Exact nightly rate must reach the canonical document and coverage preview');
    $assert($action['document']['profile']===$doc['profile'],'Pricing profile must be preserved');
    $existing=$action['document'];
    $blocked=llama_research_rates_apply_plan($rows,$states,$existing,[],[],[],$coverage,true);
    $assert(!$blocked['rows'][$hash]['action'] && $blocked['version']!==$plan['version'],'Existing overlapping price must block application');
    $pending=llama_research_rates_apply_plan($rows,[],$doc,[],[],[],$coverage,true);
    $assert(!$pending['rows'][$hash]['action'],'Approval is required');
    $other=array_replace($item,['amount_min'=>'20','amount_max'=>'20','evidence'=>'All campsites cost $20 per night.']);
    $both=llama_research_rates_review_proposals(['rate_closure_proposals'=>[$item,$other]]);
    $conflict=llama_research_rates_apply_plan($both,$states,$doc,[],[],[],$coverage,true);
    $assert(!$conflict['rows'][$hash]['action'],'Unresolved competing rates must block automatic application');
    foreach ([['amount_max'=>'30'],['unit'=>'day'],['qualifiers'=>'weekends'],['scope'=>'individual_sites','target'=>'Site 1'],
        ['date_kind'=>'unspecified']] as $change) {
        $failed=false;
        try { llama_research_rates_rate_row(array_replace($item,$change),$doc,[]); }
        catch (InvalidArgumentException $e) { $failed=true; }
        $assert($failed,'Ranges, unmatched dates, day rates and uncertain scope must stay manual');
    }
    $season=array_replace($item,['kind'=>'operating_season','fee_kind'=>'none','unit'=>'none','amount_min'=>'','amount_max'=>'',
        'target'=>'','date_kind'=>'annual','start'=>'05-01','end'=>'09-30','evidence'=>'Open annually from May 1 through September 30.']);
    $seasonRows=llama_research_rates_review_proposals(['rate_closure_proposals'=>[$season]]);
    $seasonHash=array_key_first($seasonRows);
    $seasonPlan=llama_research_rates_apply_plan($seasonRows,[$seasonHash=>['decision'=>'approved']],$doc,[],[],[],$coverage,true);
    $assert($seasonPlan['rows'][$seasonHash]['action']['season']['start_mmdd']==='05-01','Explicit operating dates must remain annual');
    $duplicate=llama_research_rates_apply_plan($seasonRows,[$seasonHash=>['decision'=>'approved']],$doc,
        [$seasonPlan['rows'][$seasonHash]['action']['season']],[],[],$coverage,true);
    $assert(!$duplicate['rows'][$seasonHash]['action'],'Existing season must be preserved');
    $closure=array_replace($season,['kind'=>'closure']);
    $closureRows=llama_research_rates_review_proposals(['rate_closure_proposals'=>[$closure]]);
    $closureHash=array_key_first($closureRows);
    $closurePlan=llama_research_rates_apply_plan($closureRows,[$closureHash=>['decision'=>'approved']],$doc,[],[],[],$coverage,true);
    $assert(!$closurePlan['rows'][$closureHash]['action'],'Closure notice must not automatically change status');
    $source=file_get_contents(dirname(__DIR__).'/app/research-scout-apply-rates.php');
    $page=file_get_contents(dirname(__DIR__).'/admin/research-rates-review.php');
    $writer=file_get_contents(dirname(__DIR__).'/app/admin-campsite-pricing.php');
    $assert(str_contains($source,'admin_cpr_insert_research_document(') && str_contains($source,'llama_season_save(')
        && str_contains($source,'hash_equals($plan[\'version\'],$version)') && str_contains($source,'$db->rollBack()')
        && str_contains($writer,'Existing pricing cannot be changed by research.'),'Writes must use guarded canonical storage');
    $assert(strpos($page,'moderation_require_admin()')<strpos($page,'llama_research_rates_apply(')
        && strpos($page,'moderation_verify_csrf(')<strpos($page,'llama_research_rates_apply('),
        'Application requires Admin and CSRF');
});

$check('Research Scout structured rates extraction preserves scope, amounts and dated restrictions', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/research-scout-rates-ai.php';
    $fees = 'Single Sites cost $15 per night; group Sites cost $30-$40 per night. Extra vehicles cost $5 per day.';
    $closure = 'Campground closed December 1, 2026 through March 1, 2027, subject to weather.';
    $season = 'Open annually from May 1 through September 30.';
    $context = ['id'=>42,'name'=>'Fixture','rates_ai'=>true,'fields'=>['rates_ai'=>true],
        'sources'=>[
            ['index'=>0,'label'=>'RIDB #123 fees','text'=>$fees],
            ['index'=>1,'label'=>'RIDB #456 notice','text'=>$closure],
            ['index'=>2,'label'=>'RIDB #456 description','text'=>$season],
        ]];
    $base = ['kind'=>'rate','scope'=>'site_group','target'=>'Single Sites','fee_kind'=>'camping',
        'amount_min'=>'15','amount_max'=>'15','unit'=>'night','date_kind'=>'none','start'=>'','end'=>'',
        'reservation_method'=>'none','qualifiers'=>'','source_index'=>0,'evidence'=>$fees];
    $group = array_replace($base,['target'=>'group Sites','amount_min'=>'30','amount_max'=>'40']);
    $extra = array_replace($base,['scope'=>'unspecified','target'=>'','fee_kind'=>'extra_vehicle',
        'amount_min'=>'5','amount_max'=>'5','unit'=>'day']);
    $closed = array_replace($base,['kind'=>'closure','scope'=>'whole_place','target'=>'Campground',
        'fee_kind'=>'none','amount_min'=>'','amount_max'=>'','unit'=>'none','date_kind'=>'dated',
        'start'=>'2026-12-01','end'=>'2027-03-01','source_index'=>1,'evidence'=>$closure,'qualifiers'=>'subject to weather']);
    $annual = array_replace($closed,['kind'=>'operating_season','target'=>'','date_kind'=>'annual',
        'start'=>'05-01','end'=>'09-30','source_index'=>2,'evidence'=>$season,'qualifiers'=>'']);
    $result = llama_research_rates_ai_validate($context,['proposals'=>[$base,$group,$extra,$closed,$annual,$base]]);
    $assert(count($result['items'])===5 && $result['rejected']===0,'Valid separate proposals must survive; exact duplicates deduplicate');
    $assert($result['items'][1]['amount_max']==='40' && $result['items'][1]['scope']==='site_group'
        && $result['items'][2]['unit']==='day' && $result['items'][2]['fee_kind']==='extra_vehicle',
        'Range, Site group and fee unit must be retained');
    $assert($result['items'][3]['end']==='2027-03-01' && $result['items'][3]['source_label']==='RIDB #456 notice'
        && $result['items'][4]['date_kind']==='annual','Dated closure and annual operation must remain distinct');
    $bad = [
        array_replace($base,['amount_min'=>'99','amount_max'=>'99']),
        array_replace($base,['target'=>'RV Sites']),
        array_replace($base,['evidence'=>'Invented quote']),
        array_replace($base,['source_index'=>99]),
        array_replace($base,['amount_min'=>'0','amount_max'=>'0']),
        array_replace($closed,['start'=>'2028-12-01']),
        array_replace($closed,['end'=>'2027-03-02']),
        array_replace($closed,['date_kind'=>'annual','start'=>'12-01','end'=>'03-01']),
        array_replace($closed,['date_kind'=>'unspecified','start'=>'2026-12-01']),
        array_replace($base,['scope'=>'individual_sites','target'=>'']),
        array_replace($base,['amount_min'=>'40','amount_max'=>'30']),
    ];
    $rejected = llama_research_rates_ai_validate($context,['proposals'=>$bad]);
    $assert(!$rejected['items'] && $rejected['rejected']===count($bad),'Invented dates, prices and target wording must be rejected');
    $payload = llama_research_rates_ai_payload($context);
    $assert($payload['model']==='gpt-6-luna' && $payload['store']===false && !isset($payload['tools'])
        && $payload['max_output_tokens']===8192,'Rates extraction must use the existing bounded local model');
    $stored = json_decode(llama_research_run_encode(['proposals'=>[],'diagnostics'=>['questions'=>[]],
        'rate_closure_proposals'=>$result['items'],'rate_closure_evidence_run'=>str_repeat('a',32)]),true,512,JSON_THROW_ON_ERROR);
    $assert($stored['rate_closure_proposals']===$result['items'],'Structured rate proposals must survive saving');
    $page = file_get_contents(dirname(__DIR__).'/admin/research-rates-ai.php');
    $source = file_get_contents(dirname(__DIR__).'/app/research-scout-rates-ai.php');
    $call = strpos($page,'llama_research_rates_ai_run(');
    $assert($call!==false && strpos($page,'moderation_require_admin()')<$call
        && strpos($page,'moderation_verify_csrf(')<$call
        && strpos($page,"unset(\$_SESSION['research_rates_ai_nonce'])")<$call
        && strpos($source,'llama_research_run_start(')<strpos($source,'llama_research_pilot_run('),
        'Paid rates extraction requires admin, one-time confirmation and durable run initialization');
    $assert(!str_contains($source,'admin_cpr_save_') && !str_contains($source,'llama_place_report_publish_data('),
        'Extraction may not publish pricing or availability');
});

$check('Screenshot rate drafts preserve duplicate categories and explicit reservation rules without publishing', static function () use ($assert):void {
    require_once dirname(__DIR__).'/app/research-scout-rates-ai.php';
    $context=['name'=>'Arroyo Seco','screenshot_images'=>[
        ['mime'=>'image/png','base64'=>'fixture-image-one','sha256'=>'one'],
        ['mime'=>'image/jpeg','base64'=>'fixture-image-two','sha256'=>'two']]];
    $payload=llama_research_rates_screenshot_payload($context);
    $assert($payload['store']===false && !isset($payload['tools']) && $payload['max_output_tokens']===8192,'One bounded request without web tools');
    $assert($payload['input'][0]['content'][2]['image_url']==='data:image/png;base64,fixture-image-one'
        && $payload['input'][0]['content'][4]['image_url']==='data:image/jpeg;base64,fixture-image-two','Both images are supplied in order');
    $base=['kind'=>'rate','target'=>'Standard Nonelectric','capacity'=>'unspecified','season_name'=>'Peak Season',
        'start'=>'2027-01-01','end'=>'2027-12-31','date_kind'=>'dated','unit'=>'night','base'=>'42.00',
        'weekend'=>'2.00','weekend_mode'=>'additional','holiday'=>'2.00','holiday_mode'=>'additional',
        'maximum_nights'=>null,'maximum_reservations'=>null,'weekdays'=>[],'holiday_events'=>[],
        'holiday_block'=>'unspecified','effective_from'=>'','effective_through'=>'','source_index'=>0,
        'evidence'=>'Standard Nonelectric $42.00 $2.00/weekend additional $2.00/holiday additional','notes'=>''];
    $higher=array_replace($base,['base'=>'82','weekend'=>'4','holiday'=>'4','evidence'=>'Standard Nonelectric $82.00 $4.00/weekend additional $4.00/holiday additional']);
    $rule=array_replace($base,['kind'=>'holiday_block','target'=>'','season_name'=>'','start'=>'','end'=>'','date_kind'=>'unspecified','unit'=>'unspecified',
        'base'=>'','weekend'=>'','weekend_mode'=>'unspecified','holiday'=>'','holiday_mode'=>'unspecified','holiday_events'=>['memorial_day','independence_day'],
        'holiday_block'=>'three_night_weekend','effective_from'=>'2015-04-17','effective_through'=>'2050-12-31','source_index'=>1,
        'evidence'=>'Three Night Holiday Weekend Minimum; Friday or Saturday: Thursday, Friday and Saturday. Sunday or Monday: Friday, Saturday and Sunday.']);
    $unknown=array_replace($base,['weekend'=>'','weekend_mode'=>'unspecified','holiday'=>'0','holiday_mode'=>'additional']);
    $result=llama_research_rates_screenshot_validate($context,['rows'=>[$base,$higher,$rule,$unknown,
        array_replace($base,['base'=>'42.001']),array_replace($base,['source_index'=>3]),array_replace($rule,['holiday_events'=>['not_a_holiday']])]]);
    $rows=$result['rows'];
    $assert(count($rows)===4 && $result['rejected']===3,'Reject invalid values or image references');
    $assert($rows[0]['weekday_total']==='42.00' && $rows[0]['weekend_total']==='44.00' && $rows[0]['holiday_total']==='44.00','Compute surcharge totals in integer cents');
    $assert($rows[1]['weekday_total']==='82.00' && $rows[1]['weekend_total']==='86.00' && $rows[0]['capacity']==='single' && $rows[1]['capacity']==='double' && $rows[1]['capacity_source']==='inferred_rate_pair','Classify comparable near-double rates automatically');
    $classify=static fn(array $items):array=>llama_research_rates_screenshot_validate($context,['rows'=>$items])['rows'];
    $tent=$classify([array_replace($base,['target'=>'Tent Only Nonelectric','base'=>'37']),array_replace($higher,['target'=>'Tent Only Nonelectric','base'=>'72'])]);
    $assert(array_column($tent,'capacity')===['single','double'],'Tent only near-double rates');
    $different=$classify([$base,array_replace($higher,['base'=>'60','weekend'=>'2','holiday'=>'2'])]);
    $assert(array_column($different,'capacity')===['single','unspecified'],'Lower comparable rate is single; uncertain higher rate remains unresolved');
    $assert($different[1]['capacity_source']==='unresolved','Ambiguous rate flagged');
    foreach ([
        [$base,array_replace($higher,['target'=>'Standard Electric'])],
        [$base,array_replace($higher,['start'=>'2028-01-01','end'=>'2028-12-31'])],
        [$base,array_replace($higher,['unit'=>'day'])],
        [$base,$higher,array_replace($higher,['base'=>'120'])],
        [$base,array_replace($higher,['capacity'=>'single'])],
    ] as $pair) {
        $classified=$classify($pair);
        $assert(!in_array('inferred_rate_pair',array_column($classified,'capacity_source'),true),'Do not infer from incomparable or conflicting rates');
    }
    $explicit=$classify([array_replace($base,['target'=>'Single Standard Nonelectric','capacity'=>'single']),$higher]);
    $assert($explicit[0]['capacity_source']==='published' && $explicit[1]['capacity']==='double','Respect explicit single label and classify comparable double');
    $group=$classify([array_replace($base,['target'=>'Group Nonelectric','base'=>'150'])]);
    $assert($group[0]['capacity']==='group' && $group[0]['capacity_source']==='published','Explicit group remains group');
    $contradict=$classify([$base,array_replace($higher,['weekend'=>'0','weekend_mode'=>'total'])]);
    $assert($contradict[1]['capacity']==='unspecified','Contradictory weekend prices prevent double inference');
    $assert($rows[2]['holiday_block']==='three_night_weekend' && $rows[2]['effective_through']==='2050-12-31','Keep structured holiday policy');
    $assert($rows[3]['weekend_total']===null && $rows[3]['holiday_total']==='42.00','Distinguish absent and zero surcharges');
    $assert(!array_filter($rows,static fn($r)=>empty($r['needs_review'])),'All image-derived rows require review');
    $snapshot=llama_research_run_encode(['proposals'=>[],'diagnostics'=>['questions'=>[]],'rate_screenshot_draft'=>$rows,'screenshot_images'=>$context['screenshot_images']]);
    $assert(json_decode($snapshot,true)['rate_screenshot_draft']===$rows && !str_contains($snapshot,'fixture-image-one'),'Save only drafts, not images');
    $page=file_get_contents(dirname(__DIR__).'/admin/research-rates-ai.php');
    $page.=file_get_contents(dirname(__DIR__).'/admin/partials/research-rate-draft-results.php');
    $assert(str_contains($page,'multipart/form-data') && str_contains($page,'name="screenshots[]"') && str_contains($page,'rate_screenshot_draft'),'Existing upload and results page wired');
});

$check('Overnight permission defaults from existing Site use and finite stay limits', static function () use ($assert):void {
    foreach ([
        [['site_type_of_use'=>'OVERNIGHT'],'1'],
        [['site_type_of_use'=>'DAY-USE AND OVERNIGHT'],'1'],
        [['site_type_of_use'=>'DAY-USE','stay_limit_days'=>'14 nights'],'0'],
        [['site_type_of_use'=>'MANAGEMENT','stay_limit_days'=>14],null],
        [['stay_limit_days'=>'14 nights'],'1'],
        [['stay_limit_days'=>14],'1'],
        [['stay_limit_days'=>'permit-limit'],null],
        [[],null],
    ] as [$values,$expected]) $assert(llama_place_report_overnight_default($values)===$expected,'Correct overnight default');
    $page=file_get_contents(dirname(__DIR__).'/admin/research-rates-ai.php');
    $page.=file_get_contents(dirname(__DIR__).'/admin/partials/research-rate-draft-results.php');
    $assert(str_contains($page,'confirm_rates_with_setup')&&str_contains($page,'#screenshot-rate-review')&&str_contains($page,'nightly rate groups saved'),'Rate save continuation is explicit');
});

$check('Screenshot Group Standard rates match overnight Group Sites without guessing electrical service', static function () use ($assert):void {
    require_once dirname(__DIR__).'/app/research-scout-rates-ai.php';
    $row=['kind'=>'rate','target'=>'Group Standard Nonelectric','capacity'=>'group','capacity_source'=>'published',
        'season_name'=>'Peak Season','date_kind'=>'dated','start'=>'2027-01-01','end'=>'2027-12-31',
        'unit'=>'night','weekday_total'=>'150.00','weekend_total'=>'152.00','holiday_total'=>'152.00'];
    $sites=[
        ['id'=>1,'site_code'=>'Group','raw_site_type'=>'GROUP STANDARD NONELECTRIC','pricing_category'=>'group'],
        ['id'=>2,'site_code'=>'Group B','raw_site_type'=>'GROUP','pricing_category'=>'group','electric_hookup'=>false],
        ['id'=>3,'raw_site_type'=>'GROUP','pricing_category'=>'group'],
        ['id'=>4,'raw_site_type'=>'GROUP STANDARD ELECTRIC','pricing_category'=>'group'],
        ['id'=>5,'raw_site_type'=>'GROUP PICNIC','pricing_category'=>'group'],
        ['id'=>6,'raw_site_type'=>'STANDARD NONELECTRIC','pricing_category'=>'single'],
        ['id'=>7,'raw_site_type'=>'STANDARD NONELECTRIC','pricing_category'=>'group'],
        ['id'=>8,'site_type'=>'group_site','pricing_category'=>'group','electric_hookup'=>false],
    ];
    $seasons=[['id'=>27,'name'=>'Peak Season','is_active'=>1,'is_recurring'=>0,'starts_on'=>'2027-01-01','ends_on'=>'2027-12-31']];
    $plan=llama_research_screenshot_match_plan([$row],$sites,$seasons,llama_pricing_empty());
    $assert($plan['rows'][0]['matched']===[1,2,7,8]&&$plan['rows'][0]['uncertain']===[3],'Group Standard matches confirmed Group capacity and nonelectric status');
    $assert($plan['rows'][0]['ready']&&!isset($plan['labels'][5]),'Group picnic excluded and unknown electrical status held for review');
    $assert(llama_research_screenshot_category('Group Tent Only Nonelectric')==='group tent only nonelectric','Do not collapse other group types');
    $other=array_replace($row,['start'=>'2026-01-01','end'=>'2026-12-31']);
    $separate=llama_research_screenshot_match_plan([$other,$row],$sites,$seasons,llama_pricing_empty());
    $assert(!$separate['rows'][0]['saveable']&&$separate['rows'][1]['ready']&&!$separate['rows'][1]['overlap'],'Prior-year group rate cannot block current season');
});

$check('Screenshot drafts match existing listed Site capacity and provider category without writing rates', static function () use ($assert):void {
    require_once dirname(__DIR__).'/app/research-scout-rates-ai.php';
    $base=['kind'=>'rate','target'=>'Standard Nonelectric','capacity'=>'single','capacity_source'=>'inferred_rate_pair',
        'season_name'=>'Peak Season','date_kind'=>'dated','start'=>'2027-01-01','end'=>'2027-12-31',
        'unit'=>'night','weekday_total'=>'42.00','weekend_total'=>'44.00','holiday_total'=>'44.00'];
    $rows=[$base,array_replace($base,['capacity'=>'double','weekday_total'=>'82.00']),
        array_replace($base,['target'=>'Tent Only Nonelectric','weekday_total'=>'37.00']),
        array_replace($base,['target'=>'Walk-to','capacity'=>'unspecified','capacity_source'=>'unresolved']),
        array_replace($base,['target'=>'Group Nonelectric','capacity'=>'group','capacity_source'=>'published'])];
    $site=static fn(int $id,string $raw,string $capacity,array $extra=[]):array=>array_replace(
        ['id'=>$id,'site_code'=>str_pad((string)$id,3,'0',STR_PAD_LEFT),'raw_site_type'=>$raw,
            'pricing_category'=>$capacity,'is_active'=>1],$extra);
    $sites=[
        $site(1,'STANDARD NONELECTRIC','single'),$site(2,'STANDARD NONELECTRIC','double'),
        $site(3,'TENT ONLY NONELECTRIC','single'),$site(4,'WALK TO','single'),
        $site(5,'GROUP NONELECTRIC','group'),$site(6,'STANDARD ELECTRIC','single'),
        $site(7,'STANDARD NONELECTRIC',''),$site(8,'STANDARD NONELECTRIC','single',['is_active'=>0]),
        $site(9,'GROUP PICNIC','group'),$site(10,'STANDARD NONELECTRIC','single',['electric_hookup'=>true]),
        $site(11,'','single',['site_type'=>'mixed_site']),$site(12,'STANDARD NONELECTRIC','single'),
    ];
    $seasons=[['id'=>27,'name'=>'Peak Season','is_active'=>1,'is_recurring'=>0,'starts_on'=>'2027-01-01','ends_on'=>'2027-12-31']];
    $doc=llama_pricing_empty();
    $doc['rows']=[['id'=>'existing','match'=>['site_ids'=>[12]],'unit'=>'night','seasons'=>[['season_id'=>27,'price'=>35]]]];
    $doc=llama_pricing_validate($doc);
    $plan=llama_research_screenshot_match_plan($rows,$sites,$seasons,$doc);
    $assert($plan['rows'][0]['matched']===[1,12] && $plan['rows'][0]['uncertain']===[7,11],'Exact category and capacity match, missing details remain uncertain');
    $assert($plan['rows'][0]['existing']===[12]&&$plan['rows'][0]['ready']&&$plan['rows'][0]['eligible_matched']===[1],'Protect existing Site rates without blocking definite unpriced matches');
    $assert($plan['rows'][1]['matched']===[2] && $plan['rows'][2]['matched']===[3],'Double and tent-only rates remain separate');
    $assert($plan['rows'][3]['capacity']==='single' && $plan['rows'][3]['capacity_source']==='inventory' && $plan['rows'][3]['matched']===[4],'Lone walk-to rate uses homogeneous known inventory');
    $assert($plan['rows'][4]['matched']===[5],'Group overnight only, never group picnic');
    $assert(!isset($plan['labels'][8],$plan['labels'][9]) && in_array(6,$plan['unmatched'],true)&&in_array(10,$plan['unmatched'],true),'Exclude hidden/day-use and protect effective utility answers');
    $assert($plan['rows'][0]['season_ids']===[27] && $plan['rows'][3]['ready'],'Exact existing dated season');
    $dup=$rows;$dup[]=$base;
    $duplicate=llama_research_screenshot_match_plan($dup,$sites,$seasons,$doc);
    $assert(!$duplicate['rows'][0]['overlap']&&$duplicate['rows'][0]['ready']&&$duplicate['rows'][5]['duplicate_of']===0&&!$duplicate['rows'][5]['saveable'],'Identical rate evidence is held as a duplicate');
    $dup[5]['weekday_total']='43.00';
    $different=llama_research_screenshot_match_plan($dup,$sites,$seasons,$doc);
    $assert($different['rows'][0]['overlap']===[1,12]&&!$different['rows'][5]['ready'],'Different overlapping prices still require review');
    $other=array_replace($base,['start'=>'2028-01-01','end'=>'2028-12-31']);
    $separate=llama_research_screenshot_match_plan([$base,$other],$sites,$seasons,$doc);
    $assert(!$separate['rows'][0]['overlap']&&!$separate['rows'][1]['season_ids']&&!$separate['rows'][1]['ready'],'Separate year not a conflict and no inferred recurring season');
    $ambiguous=array_replace($base,['capacity'=>'unspecified','capacity_source'=>'unresolved','weekday_total'=>'60.00']);
    $uncertain=llama_research_screenshot_match_plan([$base,$ambiguous],$sites,$seasons,$doc);
    $assert(!$uncertain['rows'][1]['matched'] && $uncertain['rows'][1]['uncertain'],'Higher ambiguous rate cannot inherit the single classification');
    $page=file_get_contents(dirname(__DIR__).'/admin/research-rates-ai.php');
    $page.=file_get_contents(dirname(__DIR__).'/admin/partials/research-rate-draft-results.php');
    $assert(str_contains($page,'llama_research_screenshot_match_preview(')&&str_contains($page,'Sites without a definite or suggested rate match')&&str_contains($page,'Saved matches')&&str_contains($page,'Protected / verify'),'Saved drafts show current inventory review');
});

$check('Screenshot rate review groups conflicting electric prices, deduplicates RV rates and preserves day-use pricing', static function () use ($assert):void {
    require_once dirname(__DIR__).'/app/research-scout-rates-ai.php';
    $base=['kind'=>'rate','target'=>'Standard Electric','capacity'=>'unspecified','capacity_source'=>'unresolved',
        'season_name'=>'Peak Season','date_kind'=>'dated','start'=>'2027-05-01','end'=>'2027-09-14','unit'=>'night',
        'weekday_total'=>'23.00','weekend_total'=>null,'holiday_total'=>null,'evidence'=>'Published rate'];
    $rows=[$base,array_replace($base,['weekday_total'=>'25.00']),array_replace($base,['weekday_total'=>'36.00']),
        array_replace($base,['weekday_total'=>'38.00']),array_replace($base,['target'=>'Standard Nonelectric','weekday_total'=>'16.00','capacity'=>'single']),
        array_replace($base,['target'=>'RV Electric','weekday_total'=>'25.00']),
        array_replace($base,['target'=>'Group Shelter Electric','weekday_total'=>'50.00','capacity'=>'group'])];
    $rows[]=$rows[5];
    $site=static fn(int $id,string $raw,string $cap,?bool $water,string $electric):array=>[
        'id'=>$id,'raw_site_type'=>$raw,'pricing_category'=>$cap,'water_hookup'=>$water,'electric_service'=>$electric,'is_active'=>1];
    $sites=[$site(1,'STANDARD ELECTRIC','single',false,'30a'),$site(2,'STANDARD ELECTRIC','single',true,'50a'),
        $site(3,'STANDARD ELECTRIC','double',false,'30a'),$site(4,'STANDARD ELECTRIC','double',true,'50a'),
        $site(5,'STANDARD NONELECTRIC','single',false,'none'),$site(6,'RV ELECTRIC','single',true,'50a'),
        $site(7,'GROUP SHELTER ELECTRIC','group',null,'20a'),$site(8,'STANDARD ELECTRIC','single',null,'30a'),
        $site(9,'STANDARD ELECTRIC','single',false,'30a'),$site(10,'STANDARD ELECTRIC','single',false,'30a')];
    $seasons=[['id'=>27,'name'=>'Peak Season','is_active'=>1,'is_recurring'=>0,'starts_on'=>'2027-05-01','ends_on'=>'2027-09-14']];
    $doc=llama_pricing_empty();
    $doc['rows']=[['id'=>'existing','match'=>['site_ids'=>[9]],'unit'=>'night','price'=>24]];
    $doc=llama_pricing_validate($doc);
    $plan=llama_research_screenshot_match_plan($rows,$sites,$seasons,$doc);
    $assert(!$plan['rows'][0]['matched']&&count($plan['rows'][0]['groups'])===5,'Four competing prices require explicit group assignments; unknown water is separate');
    $assert($plan['rows'][0]['existing']===[9]&&$plan['rows'][0]['ready']===false,'Protected price is excluded from group assignments');
    $assert($plan['rows'][5]['eligible_matched']===[6]&&$plan['rows'][7]['duplicate_of']===5&&!$plan['rows'][7]['saveable'],'Duplicate RV price does not block lone rate');
    $assert($plan['rows'][6]['unit']==='day'&&$plan['rows'][6]['eligible_matched']===[7],'Shelter matches only daily inventory');
    $choices=[];
    foreach (range(0,6) as $i) {
        $choices[$i]=['weekday'=>$rows[$i]['weekday_total'],'weekend'=>'','holiday'=>''];
        if ($i<4) {
            foreach ($plan['rows'][$i]['groups'] as $key=>$group) {
                $assert(!in_array(9,$group['site_ids'],true),'Protected Site never in a selectable group');
                if (in_array($i+1,$group['site_ids'],true)) $choices[$i]['groups']=[$key];
            }
        } else $choices[$i]['matched']='1';
    }
    $run=str_repeat('b',32);
    $batch=llama_research_screenshot_rate_batch($doc,$rows,$plan,range(0,6),$choices,$run);
    $after=$batch['document'];$after['_season_id']=27;
    foreach ([23.0,25.0,36.0,38.0,16.0,25.0,50.0] as $i=>$amount) {
        $unit=$i===6?'day':'night';
        $assert(llama_pricing_for_site($after,$sites[$i],'2027-06-01',$unit)['amount']===$amount,'Reviewed group amount through canonical resolver');
    }
    $assert(llama_pricing_for_site($after,$sites[9],'2027-06-01')['amount']===23.0,'All Sites in approved group saved');
    $assert(llama_pricing_for_site($after,$sites[6],'2027-06-01','night')['amount']===null,'Shelter never gets an overnight price');
    $assert(llama_pricing_for_site($after,$sites[8],'2027-06-01')['amount']===24.0,'Existing Site price unchanged');
    $overlap=$choices;$overlap[1]['groups']=$choices[0]['groups'];
    $tampered=$choices;$tampered[0]['groups']=['nonexistent'];
    foreach ([ [[0,1],$overlap], [[0],$tampered], [[7],$choices] ] as [$selected,$input]) {
        $rejected=false;try {llama_research_screenshot_rate_batch($doc,$rows,$plan,$selected,$input,$run);} catch(InvalidArgumentException) {$rejected=true;}
        $assert($rejected,'Reject overlapping, invalid or duplicate group assignments');
    }
});

$check('Aunts Creek saved descriptive and provider rate rows reconcile into seven prices for 53 Sites', static function () use ($assert):void {
    require_once dirname(__DIR__).'/app/research-scout-rates-ai.php';
    $base=['kind'=>'rate','target'=>'Standard Electric','capacity'=>'unspecified','capacity_source'=>'unresolved',
        'season_name'=>'Peak Season','date_kind'=>'dated','start'=>'2027-05-01','end'=>'2027-09-14','unit'=>'night',
        'weekday_total'=>'23.00','weekend_total'=>null,'holiday_total'=>null,'evidence'=>'Provider price','notes'=>''];
    // The explanatory table contains no dates while the provider table gives
    // the exact rate season. All seven amounts and both sets of labels are
    // from the reported screenshot. The synthetic inventory tests matching.
    $explain=array_replace($base,['season_name'=>'','date_kind'=>'unspecified','start'=>'','end'=>'','evidence'=>'Supplied explanatory table']);
    $rows=[];
    foreach ([
        ['Single, no hookups','single','16.00','night'],['Single, electric','single','23.00','night'],
        ['Single, electric + water','single','25.00','night'],['Double, electric','double','36.00','night'],
        ['Double, electric + water','double','38.00','night'],['RV Electric','unspecified','25.00','night'],
        ['Group picnic shelter (day use)','group','50.00','day'],
    ] as [$target,$capacity,$rate,$unit]) $rows[]=array_replace($explain,['target'=>$target,'capacity'=>$capacity,'weekday_total'=>$rate,'unit'=>$unit,'capacity_source'=>$capacity==='unspecified'?'unresolved':'published']);
    foreach ([['Standard Electric','unspecified','23.00'],['Standard Electric','unspecified','25.00'],
        ['Standard Electric','unspecified','36.00'],['Standard Electric','unspecified','38.00'],
        ['Standard Nonelectric','single','16.00'],['Rv Electric','unspecified','25.00'],
        ['Group Shelter Electric','group','50.00']] as [$target,$capacity,$rate]) {
        $rows[]=array_replace($base,['target'=>$target,'capacity'=>$capacity,'weekday_total'=>$rate,'capacity_source'=>$capacity==='unspecified'?'unresolved':'published']);
    }
    $sites=[];
    for ($i=1;$i<=48;$i++) {
        $sites[]=['id'=>$i,'raw_site_type'=>'STANDARD ELECTRIC','pricing_category'=>$i<=24?'single':'double',
            'electric_hookup'=>true,'water_hookup'=>(($i-1)%24)>=12,'electric_service'=>'30a','is_active'=>1];
    }
    for ($i=49;$i<=51;$i++) $sites[]=['id'=>$i,'raw_site_type'=>'STANDARD NONELECTRIC','pricing_category'=>'single','electric_hookup'=>false,'is_active'=>1];
    $sites[]=['id'=>52,'raw_site_type'=>'RV ELECTRIC','pricing_category'=>'','electric_hookup'=>true,'is_active'=>1];
    $sites[]=['id'=>53,'raw_site_type'=>'GROUP SHELTER ELECTRIC','pricing_category'=>'group','electric_hookup'=>true,'is_active'=>1];
    $seasons=[['id'=>27,'name'=>'Peak Season','is_active'=>1,'is_recurring'=>0,'starts_on'=>'2027-05-01','ends_on'=>'2027-09-14']];
    $doc=llama_pricing_empty();
    $plan=llama_research_screenshot_match_plan($rows,$sites,$seasons,$doc);
    $assert(count($plan['ready_rows'])===7&&!$plan['unmatched'],'All 53 synthetic Sites match seven dated provider prices with explicit explanatory evidence');
    foreach ([range(1,12),range(13,24),range(25,36),range(37,48),range(49,51),[52],[53]] as $offset=>$ids)
        $assert($plan['rows'][$offset+7]['matched']===$ids&&!$plan['rows'][$offset+7]['overlap'],'Distinct Site IDs matched to the correct price, no overlapping drafts');
    for ($i=0;$i<7;$i++) $assert($plan['rows'][$i]['duplicate_of']!==null&&!$plan['rows'][$i]['saveable'],'Supplemental rows not independently published');
    $choices=[];
    foreach ($plan['ready_rows'] as $i) $choices[$i]=['matched'=>'1','weekday'=>$rows[$i]['weekday_total'],'weekend'=>'','holiday'=>''];
    $after=llama_research_screenshot_rate_batch($doc,$rows,$plan,$plan['ready_rows'],$choices,str_repeat('c',32))['document'];
    $after['_season_id']=27;
    foreach ([1=>23.0,13=>25.0,25=>36.0,37=>38.0,49=>16.0,52=>25.0,53=>50.0] as $id=>$amount)
        $assert(llama_pricing_for_site($after,$sites[$id-1],'2027-06-01',$id===53?'day':'night')['amount']===$amount,'Prices saved through canonical per-Site resolver');
    $sites[0]['water_hookup']=null;
    $unknown=llama_research_screenshot_match_plan($rows,$sites,$seasons,$doc);
    $assert(in_array(1,$unknown['unmatched'],true)&&in_array(1,$unknown['rows'][7]['uncertain'],true)&&in_array(1,$unknown['rows'][8]['uncertain'],true),'Unknown water stays reviewable, never guessed');
    $ambiguous=$rows;$ambiguous[]=array_replace($rows[7],['start'=>'2028-05-01','end'=>'2028-09-14']);
    $ambiguousPlan=llama_research_screenshot_match_plan($ambiguous,$sites,$seasons,$doc);
    $assert($ambiguousPlan['rows'][1]['duplicate_of']===null&&!$ambiguousPlan['rows'][7]['ready'],'Undated qualifier cannot select between two identical prices from different seasons');
    $conflict=$rows;$conflict[]=array_replace($rows[1],['target'=>'Double, electric','capacity'=>'double']);
    $conflicting=llama_research_screenshot_match_plan($conflict,$sites,$seasons,$doc);
    $assert(!$conflicting['rows'][7]['ready'],'Contradictory descriptions cannot decide a price');
});

$check('Screenshot batch publishes only approved Site-season rates and preserves existing pricing', static function () use ($assert):void {
    require_once dirname(__DIR__).'/app/research-scout-rates-ai.php';
    $row=['kind'=>'rate','target'=>'Standard Nonelectric','capacity'=>'single','capacity_source'=>'inferred_rate_pair',
        'season_name'=>'Peak Season','date_kind'=>'dated','start'=>'2027-01-01','end'=>'2027-12-31',
        'unit'=>'night','weekday_total'=>'42.00','weekend_total'=>'44.00','holiday_total'=>'44.00','source_label'=>'Screenshot 1','evidence'=>'Standard Nonelectric $42 + $2 weekend'];
    $rows=[$row,array_replace($row,['capacity'=>'double','weekday_total'=>'82.00','weekend_total'=>'86.00','holiday_total'=>'86.00']),
        array_replace($row,['start'=>'2028-01-01','end'=>'2028-12-31'])];
    $sites=[];
    foreach ([1=>'single',2=>'double',3=>'single',4=>'',5=>'single'] as $id=>$cap)
        $sites[]=['id'=>$id,'site_code'=>(string)$id,'raw_site_type'=>'STANDARD NONELECTRIC','pricing_category'=>$cap,'is_active'=>1];
    $seasons=[['id'=>27,'name'=>'Peak Season','is_active'=>1,'is_recurring'=>0,'starts_on'=>'2027-01-01','ends_on'=>'2027-12-31'],
        ['id'=>28,'name'=>'Peak Season','is_active'=>1,'is_recurring'=>0,'starts_on'=>'2028-01-01','ends_on'=>'2028-12-31']];
    $doc=llama_pricing_empty();
    $doc['holidays']=[['id'=>'memorial','calendar_event'=>'memorial_day']];
    $doc['rows']=[['id'=>'existing','match'=>['site_ids'=>[3]],'unit'=>'night','price'=>35],
        ['id'=>'tiered','match'=>['site_ids'=>[5]],'unit'=>'night','occupancy_tiers'=>[['min_people'=>1,'max_people'=>null,'price'=>50]]]];
    $doc=llama_pricing_validate($doc);
    $plan=llama_research_screenshot_match_plan($rows,$sites,$seasons,$doc);
    $assert($plan['rows'][0]['eligible_matched']===[1]&&$plan['rows'][0]['existing']===[3,5],'Protect flat and occupancy-tier prices');
    $assert($plan['rows'][0]['eligible_uncertain']===[4]&&$plan['rows'][0]['saveable'],'Allow explicit review without blocking confirmed matches');
    $choices=[
        ['matched'=>'1','weekday'=>'42','weekend'=>'44','holiday'=>'44'],
        ['matched'=>'1','weekday'=>'82','weekend'=>'86','holiday'=>'86'],
        ['matched'=>'1','weekday'=>'43','weekend'=>'45','holiday'=>'45'],
    ];
    $run=str_repeat('a',32);
    $batch=llama_research_screenshot_rate_batch($doc,$rows,$plan,['0','1','2'],$choices,$run);
    $after=$batch['document'];
    $assert($batch['added_rows']===2&&count($batch['applied'])===3,'Same Site selection across years grouped into one row');
    $assert(array_slice($after['rows'],0,2)===$doc['rows']&&$after['holidays']===$doc['holidays']&&$after['profile']===$doc['profile'],'Existing document remains intact');
    $assert($after['rows'][2]['match']['site_ids']===[1]&&$after['rows'][3]['match']['site_ids']===[2],'No automatic selection of uncertain Sites');
    $after['_season_id']=27;
    $assert(llama_pricing_for_site($after,$sites[0],'2027-05-28')['amount']===44.0,'Weekend rate visible through canonical resolver');
    $assert(llama_pricing_for_site($after,$sites[0],'2027-05-31')['amount']===44.0,'Holiday rate visible through canonical resolver');
    $assert(llama_pricing_for_site($after,$sites[1],'2027-05-27')['amount']===82.0,'Double price correctly published');
    $after['_season_id']=28;
    $assert(llama_pricing_for_site($after,$sites[0],'2028-05-25')['amount']===43.0,'Reviewed amount and other season preserved');
    $manual=$choices;$manual[0]['include']=['4'];$manual[0]['exclude']=['1'];
    $picked=llama_research_screenshot_rate_batch($doc,$rows,$plan,['0'],$manual,$run);
    $assert($picked['document']['rows'][2]['match']['site_ids']===[4],'Explicit include/exclude selection respected');
    foreach ([
        [['0'],[array_replace($choices[0],['include'=>['3']])]],
        [['0'],[array_replace($choices[0],['include'=>['999']])]],
        [['0'],[array_replace($choices[0],['weekday'=>''])]],
        [['0'],[array_replace($choices[0],['weekday'=>'-1'])]],
        [['0','0'],$choices],
        [['0','1'],[array_replace($choices[0],['include'=>['4']]),array_replace($choices[1],['include'=>['4']])]],
    ] as [$selection,$input]) {
        $rejected=false;try {llama_research_screenshot_rate_batch($doc,$rows,$plan,$selection,$input,$run);} catch(InvalidArgumentException) {$rejected=true;}
        $assert($rejected,'Reject invalid or overlapping selected Site rates');
    }
    unset($after['_season_id']);
    $replay=llama_research_screenshot_match_plan($rows,$sites,$seasons,$after);
    $assert(!$replay['rows'][0]['eligible_matched']&&!$replay['rows'][1]['eligible_matched'],'Saved prices protected on repeat review');
    $page=file_get_contents(dirname(__DIR__).'/admin/research-rates-ai.php');
    $page.=file_get_contents(dirname(__DIR__).'/admin/partials/research-rate-draft-results.php');
    $assert(str_contains($page,'name="form_complete"')&&str_contains($page,'moderation_verify_csrf(')&&str_contains($page,'Save selected rates'),'Batch review has confirmation and truncation guard');
    $source=file_get_contents(dirname(__DIR__).'/app/research-scout-rates-ai.php');
    $apply=substr($source,strpos($source,'function llama_research_screenshot_apply('));
    $assert(strpos($apply,'FOR UPDATE')<strpos($apply,'hash_equals(')&&strpos($apply,'hash_equals(')<strpos($apply,'admin_cpr_insert_research_document(')&&strpos($apply,'admin_cpr_insert_research_document(')<strpos($apply,'$db->commit()'),'Locked fresh version before single canonical write and commit');
});

$check('Screenshot calendar setup preserves existing data and imports selected seasons and reservation requirements', static function () use ($assert):void {
    require_once dirname(__DIR__).'/app/research-scout-rates-ai.php';
    require_once dirname(__DIR__).'/app/stay-estimator.php';
    $rate=['kind'=>'rate','season_name'=>'Peak Season','date_kind'=>'dated','start'=>'2027-01-01','end'=>'2027-12-31',
        'evidence'=>'2027 Peak Season','source_label'=>'Screenshot 1'];
    $rows=[$rate,$rate,array_replace($rate,['kind'=>'season']),
        ['kind'=>'maximum_stay','maximum_nights'=>14,'effective_from'=>'2027-01-01','effective_through'=>'2050-12-31','evidence'=>'Maximum 14 nights'],
        ['kind'=>'weekend_block','weekdays'=>[5,6],'evidence'=>'Friday and Saturday nights together'],
        ['kind'=>'holiday_block','holiday_block'=>'three_night_weekend','holiday_events'=>['memorial_day'],'evidence'=>'Three nights on holiday weekends'],
        ['kind'=>'reservation_limit','maximum_reservations'=>4,'evidence'=>'Four reservations per transaction']];
    $doc=llama_pricing_validate(array_replace(llama_pricing_empty(),['rows'=>[['id'=>'old','unit'=>'night','price'=>20]],
        'holidays'=>[['id'=>'old-holiday','calendar_event'=>'labor_day']]]));
    $plan=llama_research_screenshot_setup_plan($rows,[],$doc);
    $assert(count($plan['seasons'])===1&&reset($plan['seasons'])['kind']==='season','Duplicate seasonal rate windows are one explicit candidate');
    $assert(array_keys($plan['rules'])===[4,5]&&$plan['suggested']===['memorial_day']&&$plan['stay_limits'][3]['value']==='14 nights','Stay limit uses questionnaire, not another rule');
    $batch=llama_research_screenshot_setup_document($doc,$plan,['memorial_day','labor_day'],['4','5'],[5=>['memorial_day']],false);
    $after=$batch['document'];
    $assert($batch['holidays']===1&&$batch['rules']===2,'Reuse existing named holiday and append reviewed rules');
    $assert($after['rows']===$doc['rows']&&$after['holidays'][0]===$doc['holidays'][0],'Existing prices and calendar records unchanged');
    $assert(llama_pricing_validate($after)===$after,'Round-trip through canonical pricing validation');
    $field=llama_report_question('stay_limit_days');
    $assert(llama_place_report_parse_answer($field,'14 nights')['value']==='14 nights','Night count validated by existing question');
    $assert(llama_place_report_parse_answer($field,'14')['value']===14,'Existing day count remains numeric');
    $assert(llama_place_report_parse_answer($field,'permit-limit')['value']==='permit-limit','Existing special choice preserved');
    $assert(!llama_place_report_values_equal('14 nights',14,$field),'Days and nights are distinct');
    $assert(count(llama_reservation_public_requirements($after,[],1))===2,'No duplicate maximum stay rule');
    $nights=[];for ($d=new DateTimeImmutable('2027-06-01');$d<new DateTimeImmutable('2027-06-16');$d=$d->modify('+1 day')) $nights[]=['date'=>$d->format('Y-m-d'),'values'=>['stay_limit_days'=>'14 nights'],'operating_status'=>'open','season_id'=>null];
    $estimate=llama_stay_estimate($after,['id'=>1],'2027-06-01','2027-06-16',2,1,$nights);
    $assert((bool)array_filter($estimate['restrictions'],static fn($r)=>str_contains($r,'14-night stay limit')),'Estimator enforces maximum nights');
    $again=llama_research_screenshot_setup_plan($rows,[],$after);
    $repeat=llama_research_screenshot_setup_document($after,$again,['memorial_day'],['4','5'],[5=>['memorial_day']],false);
    $assert($repeat['holidays']===0&&$repeat['rules']===0&&$repeat['document']===$after,'Re-review does not duplicate existing settings');
    $season=reset($plan['seasons'])['season'];$season['id']=22;
    $matched=llama_research_screenshot_setup_plan($rows,[$season],$doc);
    $assert(reset($matched['seasons'])['status']==='existing','Existing season cannot be recreated');
    $season['starts_on']='2027-02-01';$season['start_mmdd']='02-01';
    $overlap=llama_research_screenshot_setup_plan($rows,[$season],$doc);
    $assert(reset($overlap['seasons'])['status']==='overlap','Existing overlap blocked');
    $onlyRate=llama_research_screenshot_setup_plan([$rate],[],$doc);
    $assert(reset($onlyRate['seasons'])['kind']==='rate','Rate-only window requires schedule confirmation');
    $priced=$doc;$priced['rows'][0]['holiday_price']=30.0;
    $priced=llama_pricing_validate($priced);
    $pricedPlan=llama_research_screenshot_setup_plan($rows,[],$priced);
    foreach ([
        static fn()=>llama_research_screenshot_setup_document($priced,$pricedPlan,['memorial_day'],[],[],false),
        static fn()=>llama_research_screenshot_setup_document($doc,$plan,[],['5'],[5=>['memorial_day']],false),
        static fn()=>llama_research_screenshot_setup_document($doc,$plan,[],['6'],[],false),
        static fn()=>llama_place_report_parse_answer(llama_report_question('stay_limit_days'),'14.5 nights'),
    ] as $invalid) {
        $rejected=false;try {$invalid();} catch(InvalidArgumentException) {$rejected=true;}
        $assert($rejected,'Reject unsupported rules, missing holidays or unconfirmed pricing impact');
    }
    $page=file_get_contents(dirname(__DIR__).'/admin/research-rates-ai.php');
    $page.=file_get_contents(dirname(__DIR__).'/admin/partials/research-rate-draft-results.php');
    $assert(str_contains($page,'apply_screenshot_setup')&&str_contains($page,'name="confirm_setup"')&&str_contains($page,'name="setup_version"'),'Calendar review requires explicit confirmation and revision');
});

$check('Research Scout Rates and Closures evidence preserves mixed scope and quoted prices', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/research-scout-rates.php';
    $mixed = 'Single sites cost $15 per night; group sites cost $30-$40 per night. Extra vehicles are $5 per day. Some sites are reservable and others are first-come, first-served.';
    $closure = 'Closed December 1, 2026 through March 1, 2027. Dates may change with weather.';
    $scan = llama_research_rates_findings([
        ['label'=>'Cached RIDB facility #123','text'=>$mixed],
        ['label'=>'Cached RIDB facility #456','text'=>$mixed],
        ['label'=>'Cached RIDB notices #123','text'=>$closure],
        ['label'=>'Existing Place description','text'=>'Views of the mountain and river.'],
    ]);
    $assert(count($scan['findings']) === 2,'Only matching passages should be retained and duplicates combined');
    $fee = $scan['findings'][0];
    $assert($fee['evidence'] === $mixed && in_array('fees',$fee['tags'],true)
        && in_array('reservations',$fee['tags'],true),'Mixed fees and reservation qualifiers must remain together');
    foreach (['$15 per night','$30-$40 per night','$5 per day'] as $amount) {
        $assert(in_array($amount,$fee['amounts'],true),'Quoted price expression lost: '.$amount);
    }
    $assert(str_contains($fee['source_label'],'#123') && str_contains($fee['source_label'],'#456'),
        'Identical passages retain both source identities');
    $assert($scan['findings'][1]['evidence'] === $closure && in_array('closures',$scan['findings'][1]['tags'],true),
        'Dated closure qualifiers must be preserved verbatim');
    $assert(!isset($fee['price'],$fee['scope'],$scan['findings'][1]['is_closed']),
        'Evidence must not become a universal rate or live closure status');
    $assert(llama_research_rates_findings([['text'=>'No relevant information.']])['findings'] === [],
        'Missing evidence cannot establish a free rate or open status');
    $large = llama_research_rates_findings([['label'=>'Fixture','text'=>str_repeat('Camping fee $15. ',3000)]]);
    $assert($large['omitted'] && !$large['findings'],'Oversized passages must be omitted, not misleadingly shortened');
    $result = json_decode(llama_research_run_encode(['proposals'=>[],'diagnostics'=>['questions'=>[]],
        'rate_closure_findings'=>$scan['findings'],'rate_closure_omitted'=>false,'rate_closure_cache_status'=>'Cached',
        'estimated_microusd'=>0,'raw_provider_body'=>'do not save']),true,512,JSON_THROW_ON_ERROR);
    $assert($result['rate_closure_findings'] === $scan['findings'] && !isset($result['raw_provider_body']),
        'Free findings must persist through the existing saved-run envelope');
    $source = file_get_contents(dirname(__DIR__).'/app/research-scout-rates.php');
    $page = file_get_contents(dirname(__DIR__).'/admin/research-rates.php');
    $assert(!str_contains($source,'llama_research_pilot_run(')
        && !str_contains($source,'admin_cpr_save_rate_group(')
        && !str_contains($source,'admin_cpr_save_season(')
        && !str_contains($source,'admin_cpr_save_profile('),'Evidence scan must not charge credits or publish rates');
    $assert(strpos($page,'moderation_require_admin()') < strpos($page,'llama_research_rates_save(')
        && strpos($page,'moderation_verify_csrf(') < strpos($page,'llama_research_rates_save('),
        'Saved evidence writes must require Admin and CSRF');
});

$check('Research Scout uses exact imported agency campground pages, not entire agency domains', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/research-scout-batch.php';
    $url = 'https://www.fs.usda.gov/r02/sanjuan/recreation/junction-creek-campground';
    $nps = 'https://www.nps.gov/example/planyourvisit/junction-creek-campground.htm';
    $pages = llama_research_linked_agency_pages('Junction Creek Campground',['links'=>[
        ['url'=>$url,'title'=>'Official website'],
        ['url'=>$nps,'title'=>'Campground information'],
        ['url'=>'https://www.fs.usda.gov/r02/sanjuan','title'=>'San Juan National Forest'],
        ['url'=>'https://www.nps.gov/','title'=>'Junction Creek Campground'],
        ['url'=>'https://www.fs.usda.gov.evil.example/junction-creek-campground','title'=>'Junction Creek Campground'],
        ['url'=>'https://thedyrt.com/camping/junction-creek-campground','title'=>'Junction Creek Campground'],
    ]]);
    $assert(array_column($pages,'url') === [$url,$nps],'Only exact imported official campground links qualify');
    $item = ['scope'=>'place','key'=>'amenity_wifi','value'=>'1','evidence'=>'Wi-Fi is provided.',
        'external'=>true,'source_url'=>$url];
    $assert(llama_research_auto_eligible($item,[],$pages),'Bound agency Place fact can be saved automatically');
    $assert(llama_research_auto_eligible(array_replace($item,['source_url'=>$url.'#amenities']),[],$pages),
        'Same page fragment is not a different facility');
    $assert(!llama_research_auto_eligible(array_replace($item,['source_url'=>$url.'?id=123']),[],$pages)
        && !llama_research_auto_eligible(array_replace($item,['source_url'=>'https://www.fs.usda.gov/r02/sanjuan']),[],$pages),
        'Different or unbound page stays a review candidate');
    $assert(!llama_research_auto_eligible(array_replace($item,['scope'=>'site','ridb_site_id'=>'123','ridb_facility_id'=>'456']),['456'],$pages),
        'Place-level agency links must not authorize individual Site facts');
});

$check('Research Scout fills only jurisdiction-bound current fire restrictions links automatically', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/research-scout-batch.php';
    $agency=[['url'=>'https://www.fs.usda.gov/r02/arp/recreation/arapaho-bay-campground']];
    $url='https://www.fs.usda.gov/r02/arp/alerts';
    $item=['key'=>'current_fire_restrictions_url','scope'=>'place','value'=>$url,'source_url'=>$url,'external'=>true,
        'evidence'=>'Arapaho and Roosevelt National Forests official alerts include fire restrictions.'];
    $assert(llama_research_fire_restrictions_url($url) && llama_research_auto_eligible($item,['231860'],$agency),'Actual matching forest restrictions index can be saved');
    $assert(!llama_research_auto_eligible($item,['231860'],[]),'Unbound forest page stays for review');
    $wrong='https://www.fs.usda.gov/r02/sanjuan/alerts';
    $assert(!llama_research_auto_eligible(array_replace($item,['value'=>$wrong,'source_url'=>$wrong]),['231860'],$agency),'Different forest rejected for automatic application');
    $assert(!llama_research_auto_eligible($item,['231860'],array_merge($agency,[['url'=>$wrong]])),'Conflicting jurisdiction evidence requires review');
    $assert(!llama_research_auto_eligible(array_replace($item,['source_url'=>$wrong]),['231860'],$agency),'Value must be the consulted page');
    $assert(!llama_research_fire_restrictions_url('https://www.fs.usda.gov/r02/arp')
        && !llama_research_fire_restrictions_url('https://www.fs.usda.gov/r02/arp/alerts/order.pdf')
        && !llama_research_fire_restrictions_url('https://www.fs.usda.gov.evil.example/r02/arp/alerts'),'Homepage, old order PDF and deceptive host are not accepted');
    $field=llama_report_question('current_fire_restrictions_url');
    $assert(is_array($field) && llama_research_inventory_question($field,'place')!==null,'Fire restrictions is an active Place research question');
    $payload=llama_research_pilot_payload(['name'=>'Arapaho Bay','fields'=>['current_fire_restrictions_url'=>llama_research_inventory_question($field,'place')],'source'=>''],true);
    $assert(str_contains($payload['instructions'],'Prioritize the missing current_fire_restrictions_url'),'Official web research explicitly prioritizes missing restrictions URL');
});

$check('Research Scout auto enrichment accepts scoped factual sources and preserves application checkpoints', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/research-scout-batch.php';
    $item = ['scope'=>'site','key'=>'step_free_access','value'=>'0','evidence'=>'Access is by steps.',
        'external'=>true,'source_url'=>'https://www.recreation.gov/camping/campsites/456',
        'site_id'=>11,'ridb_site_id'=>'456','ridb_facility_id'=>'123'];
    $assert(llama_research_auto_eligible($item,['123']), 'Exact linked Site facts can enrich automatically');
    $assert(!llama_research_auto_eligible($item,['124']), 'Unlinked facility cannot enrich');
    $assert(!llama_research_auto_eligible(array_replace($item,['source_url'=>'https://www.recreation.gov/camping/campsites/457']),['123']),
        'Wrong Site source cannot enrich');
    $place = ['scope'=>'place','key'=>'amenity_wifi','value'=>'1','evidence'=>'Wi-Fi is available.',
        'external'=>true,'source_url'=>'https://www.recreation.gov/camping/campgrounds/123'];
    $assert(llama_research_auto_eligible($place,['123']), 'Exact linked campground page can enrich automatically');
    $assert(!llama_research_auto_eligible(array_replace($place,['source_url'=>'https://www.recreation.gov/camping/campgrounds/124']),['123'])
        && !llama_research_auto_eligible(array_replace($place,['source_url'=>'https://www.fs.usda.gov/other']),['123']),
        'Unbound official URLs remain exceptions');
    $assert(llama_research_auto_eligible(array_replace($place,['external'=>false,'source_url'=>'']),['123'])
        && !llama_research_auto_eligible(array_replace($place,['scope'=>'all_sites']),['123'])
        && !llama_research_auto_eligible(array_replace($place,['evidence'=>'']),['123']),
        'Automatic enrichment uses supported factual scope, not guesses or universal assumptions');
    $parent = llama_research_batch_empty();
    $parent['campground_batch'] = ['mode'=>'web','queue'=>[0,11],'cursor'=>2,'revision'=>4,'auto_apply'=>true,
        'pending_apply'=>['run_id'=>str_repeat('a',32),'site_id'=>11,'hashes'=>[str_repeat('b',64)]],
        'inflight'=>null,'statuses'=>[],'review_runs'=>[str_repeat('a',32)],'paused'=>'','applications'=>[]];
    $assert(json_decode(llama_research_run_encode($parent),true,512,JSON_THROW_ON_ERROR)['campground_batch'] === $parent['campground_batch'],
        'Pending application survives a reload even after last research target');
    $source = file_get_contents(dirname(__DIR__).'/app/research-scout-batch.php');
    $page = file_get_contents(dirname(__DIR__).'/admin/research-campground.php');
    $assert(str_contains($source,'llama_research_apply_place($db,')
        && str_contains($source,'llama_research_apply_sites($db,')
        && str_contains($source,"empty(\$batch['pending_apply'])")
        && str_contains($source,"(\$states[\$hash]['decision'] ?? 'pending') === 'pending'"),
        'Automatic application must reuse guarded canonical writers and protect decisions');
    $assert(strpos($page,'llama_research_batch_apply($db,') < strpos($page,'llama_research_batch_target($db,')
        && str_contains($page,"(\$_POST['auto_apply'] ?? '') === '1'"),
        'Persisted automatic enrichment authorization and no-charge application branch required');
});

$check('Research Scout campground queue groups preserve exact Site identities and budget checkpoints', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/research-scout-batch.php';
    $item = static fn(int $id): array => ['key'=>'step_free_access','scope'=>'site','label'=>'Step-free access?',
        'value'=>'0','answer_label'=>'No','evidence'=>'Official Site access description','source_label'=>'Official Site',
        'source_url'=>'https://www.recreation.gov/camping/campsites/'.$id,'external'=>true,
        'site_id'=>$id,'site_label'=>'Site '.$id,'ridb_site_id'=>(string)$id,'ridb_facility_id'=>'123'];
    $first = llama_research_batch_empty();
    $first['proposals'] = [$item(11)];
    $first['diagnostics']['questions'] = ['step_free_access'=>['label'=>'Step-free access?','status'=>'web_review']];
    $first['estimated_microusd'] = 123; $first['request_ids'] = ['first'];
    $second = $first; $second['proposals'] = [$item(12)]; $second['estimated_microusd'] = 456; $second['request_ids'] = ['second'];
    $combined = llama_research_batch_merge(llama_research_batch_merge(llama_research_batch_empty(),$first,11),$second,12);
    $assert(array_column($combined['proposals'],'site_id') === [11,12] && count(llama_research_review_proposals($combined)) === 2,
        'Review group must keep exact distinct Site identities');
    $assert($combined['estimated_microusd'] === 579 && $combined['request_ids'] === ['first','second']
        && array_keys($combined['diagnostics']['questions']) === ['11:step_free_access','12:step_free_access'],
        'Group must preserve cost and independent Site diagnostics');
    $parent = llama_research_batch_empty();
    $parent['campground_batch'] = ['mode'=>'web','queue'=>[0,11,12],'cursor'=>1,'revision'=>2,
        'inflight'=>null,'statuses'=>[],'review_runs'=>[],'paused'=>''];
    $assert(json_decode(llama_research_run_encode($parent),true,512,JSON_THROW_ON_ERROR)['campground_batch'] === $parent['campground_batch'],
        'Queue state survives durable saved research encoding');
    $source = file_get_contents(dirname(__DIR__).'/app/research-scout-batch.php');
    $page = file_get_contents(dirname(__DIR__).'/admin/research-campground.php');
    $assert(str_contains($source,'FOR UPDATE') && str_contains($source,"count(\$candidate['proposals'])<=500")
        && str_contains($source,'llama_research_budget_snapshot(') && str_contains($source,'llama_research_individual_preview('),
        'Queue must lock claims, split review groups, and scan cached evidence before paid research');
    $assert(strpos($page,'moderation_require_admin()') < strpos($page,'llama_research_batch_start(')
        && strpos($page,'moderation_verify_csrf(') < strpos($page,'llama_research_batch_claim(')
        && strpos($page,'llama_research_batch_claim(') < strpos($page,'llama_research_batch_target('),
        'Admin, CSRF and committed claim must precede processing');
});

$check('Research Scout AI Site extraction excludes free facts and binds results to one verified Site', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/research-scout-site-ai.php';
    $identity = ['site_id'=>11,'site_label'=>'Site 7','ridb_site_id'=>'456','ridb_facility_id'=>'123'];
    $attr = static fn(string $name,string $value): array => ['attribute_name'=>$name,'attribute_value'=>$value];
    $raw = ['CampsiteID'=>'456','CampsiteDescription'=>'This site has a picnic table and a fire ring.',
        'PrivateNote'=>'secret fixture'];
    $fields = llama_research_individual_site_fields();
    $evidence = llama_research_site_ai_evidence($raw,[
        $attr('Picnic Table','Yes'),$attr('Site Length','40 ft'),
        $attr('Driveway Surface','Gravel'),$attr('Driveway Surface','Dirt'),
        $attr('Water Hookup','Unknown'),$attr('Site Notes','Fire ring is provided at this site.'),
        $attr('Internal Note','private fixture')],$fields,$identity);
    foreach (['amenity_picnic_table','site_length_feet','parking_surface','hookup_water'] as $key) {
        $assert(!isset($evidence['fields'][$key]),'Structured, conflicting and Unknown attributes must be excluded: '.$key);
    }
    $assert(isset($evidence['fields']['amenity_fire_ring']),'Remaining Site fact is eligible');
    $text = implode("\n",array_column($evidence['sources'],'text'));
    $assert(str_contains($text,'Fire ring is provided at this site.') && !str_contains($text,'secret fixture')
        && !str_contains($text,'private fixture'),'Only explicit public source fields may reach the model');
    $context = ['id'=>42,'name'=>'Fixture','individual_site'=>$identity,'source'=>$text,'sources'=>$evidence['sources'],
        'fields'=>['amenity_fire_ring'=>$evidence['fields']['amenity_fire_ring']]];
    $payload = llama_research_pilot_payload($context,false);
    $input = json_decode($payload['input'],true,512,JSON_THROW_ON_ERROR);
    $assert($input['site']['ridb_site_id'] === '456' && !isset($payload['tools'])
        && str_contains($payload['instructions'],'exact individual Site'),'AI request must identify one Site and use no web tools');
    $diag = null;
    $result = llama_research_pilot_validate($context,['proposals'=>[
        ['key'=>'amenity_fire_ring','value'=>'1','evidence'=>'Fire ring is provided at this site.','site_id'=>999],
    ]],$diag);
    $assert(count($result) === 1 && $result[0]['site_id'] === 11 && $result[0]['scope'] === 'site'
        && $result[0]['ridb_site_id'] === '456','The server, never model output, chooses target identity');
    $bad = llama_research_pilot_validate($context,['proposals'=>[
        ['key'=>'amenity_fire_ring','value'=>'1','evidence'=>'Invented evidence'],
    ]],$diag);
    $assert(!$bad,'Verbatim evidence must be verified');
    $webPayload = llama_research_pilot_payload($context,true);
    $webInput = json_decode($webPayload['input'],true,512,JSON_THROW_ON_ERROR);
    $url = 'https://www.recreation.gov/camping/campsites/456';
    $assert($webInput['site']['official_page'] === $url && isset($webPayload['tools'])
        && str_contains($webPayload['instructions'],'do not use visitor reviews'),'Web research must use the exact official Site');
    $webProposal = ['key'=>'amenity_fire_ring','value'=>'1','evidence'=>'Official details list a fire ring.','source_url'=>$url];
    $accepted = llama_research_pilot_validate($context,['proposals'=>[$webProposal]],$diag,[$url=>true]);
    $assert(count($accepted) === 1 && $accepted[0]['site_id'] === 11 && $accepted[0]['external'],
        'Exact consulted Site source must bind to the server-verified Site');
    foreach (['https://www.recreation.gov/camping/campsites/457','https://www.recreation.gov/camping/campgrounds/123',
        'https://www.recreation.gov/camping/campsites/456?tab=reviews'] as $wrong) {
        $webProposal['source_url'] = $wrong;
        $assert(!llama_research_pilot_validate($context,['proposals'=>[$webProposal]],$diag,[$wrong=>true]),
            'Wrong Site, campground and review URLs cannot support Site proposals');
    }
    $page = file_get_contents(dirname(__DIR__).'/admin/research-site-ai.php');
    $source = file_get_contents(dirname(__DIR__).'/app/research-scout-site-ai.php');
    $run = strpos($page,'llama_research_site_ai_run(');
    $assert($run !== false && strpos($page,'moderation_require_admin()') < $run
        && strpos($page,'moderation_verify_csrf(') < $run
        && strpos($page,"unset(\$_SESSION['research_site_ai_nonce'])") < $run
        && str_contains($page,'llama_research_pilot_reservation()')
        && strpos($source,'llama_research_run_start(') < strpos($source,'llama_research_pilot_run('),
        'Paid Site research requires authorization, nonce, budget and durable run initialization');
});

$check('Stored RIDB Site amenities translate into normal questionnaire without research or new storage', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/ridb-import.php';
    require_once dirname(__DIR__) . '/app/place-report/campsite-baseline.php';
    $source = [
        ['Picnic Table','Yes'], ['Accessible Picnic Table','Yes'],
        ['Grill','No'], ['Food Locker','Y'], ['Lantern Post','Yes'],
        ['Potable Water (Seasonal)','Yes'], ['Direct Lake Access','Yes'],
        ['Direct River Access','No'], ['Direct Trail Access','Yes'],
        ['Campfire Rings','Yes'],
    ];
    $attrs = array_map(static fn($a)=>['AttributeName'=>$a[0],'AttributeValue'=>$a[1]],$source);
    $payload = llama_ridb_import_site_payload(['CampsiteName'=>'25'], $attrs);
    // Exact shape stored by the normal importer and read by the Site catalog.
    $features = array_map(static fn($f)=>$f+['source_provider'=>'Recreation.gov / RIDB','is_active'=>1],$payload['features']);
    $site = ['source_provider'=>'ridb','features'=>$features];
    $answers = llama_place_report_campsite_imported_form_values($site);
    $expected = ['amenity_picnic_table'=>'1','accessible_picnic_table'=>'1',
        'amenity_grill'=>'0','amenity_bear_box'=>'1','amenity_lantern_post'=>'1',
        'site_potable_water'=>'2','site_lake_access'=>'1','site_river_access'=>'0',
        'site_trail_access'=>'1','amenity_fire_ring'=>'1'];
    $cached = llama_ridb_site_answer_extract([['attrs'=>array_map(static fn($a)=>
        ['attribute_name'=>$a[0],'attribute_value'=>$a[1]],$source)]]);
    foreach ($expected as $key=>$value) {
        $assert(($answers[$key]??null)===$value,'Normal Site baseline failed: '.$key);
        $assert(($cached['facts'][$key]['value']??null)===$value,'Cached extractor disagrees: '.$key);
        $field=llama_report_question($key);
        $assert(in_array('site',(array)($field['report_scopes']??[]),true),'Wrong destination scope: '.$key);
    }
    $assert(llama_place_report_campsite_answers($site,['amenity_picnic_table'=>'0'])['amenity_picnic_table']==='0','Direct answer overrides imported evidence');
    // Real RIDB names (including singular variants) must resolve through
    // both stored features and the cached-source coverage translator.
    foreach (['Fire Ring','Fire Rings','Campfire Ring','CAMPFIRE RINGS','Metal Fire Ring',
        'Metal Campfire Rings','Fire Pit','Fire Pits','Campfire Pit'] as $name) {
        foreach (['Yes'=>'1','No'=>'0','Unknown'=>null] as $raw=>$expectedRing) {
            $ringPayload=llama_ridb_import_site_payload(['CampsiteName'=>'26'],
                [['AttributeName'=>$name,'AttributeValue'=>$raw]]);
            $ringSite=['source_provider'=>'ridb','features'=>array_map(
                static fn($f)=>$f+['source_provider'=>'Recreation.gov / RIDB','is_active'=>1],$ringPayload['features'])];
            $ringAnswers=llama_place_report_campsite_imported_form_values($ringSite);
            $assert(($ringAnswers['amenity_fire_ring']??null)===$expectedRing,'Stored ring answer failed: '.$name.' '.$raw);
            $assert((llama_ridb_site_answer_entries($name,$raw)['amenity_fire_ring']??null)===$expectedRing,
                'Cached ring mapping differs: '.$name.' '.$raw);
        }
    }
    $assert(llama_ridb_site_answer_entries('Campfires Allowed','Yes')===['campfire_allowed'=>'1'],
        'Campfire permission is not ring presence');
    $assert(llama_place_report_campsite_answers($site,['amenity_fire_ring'=>'0'])['amenity_fire_ring']==='0',
        'Manual ring answer overrides provider evidence');

    $fixture = static fn($key,$name,$value,$provider='Recreation.gov / RIDB',$active=1)=>
        ['feature_key'=>$key,'qualifier'=>$name,'feature_value'=>$value,'source_provider'=>$provider,'is_active'=>$active];
    $bad = ['features'=>[
        $fixture('picnic_table','Picnic Table','No'),
        $fixture('source_attribute','Accessible Picnic Table','Yes'),
        $fixture('fire_ring','Fire Pit','Yes'),
        $fixture('fire_ring','Campfire Rings','No'),
        $fixture('potable_water','Water','Yes'),
        $fixture('grill','Grill','Yes','OpenStreetMap'),
        $fixture('lantern_post','Lantern Post','Yes','Recreation.gov / RIDB',0),
    ]];
    $out=llama_ridb_site_feature_answers($bad);
    $assert(isset($out['blocked']['amenity_picnic_table'],$out['blocked']['accessible_picnic_table'],$out['blocked']['amenity_fire_ring']),
        'Conflicting or ambiguous source evidence must be held');
    $assert(!$out['facts'],'Do not guess water type, override conflicting rings, or import unrelated/inactive feature rows');
    $assert(($out['reasons']['amenity_picnic_table']??null)==='conflicting_values','Conflict diagnostic must be explicit');
});

$check('Normal RIDB import projects the full Site amenity set and accessible designation defaults', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/ridb-import.php';
    require_once dirname(__DIR__).'/app/admin-place-sites.php';
    require_once dirname(__DIR__).'/app/place-report/target-model.php';
    require_once dirname(__DIR__).'/app/ridb-answer-coverage.php';
    $raw=['CampsiteName'=>'27','CampsiteAccessible'=>true,'CampsiteType'=>'STANDARD ELECTRIC',
        'ATTRIBUTES'=>[
            ['AttributeName'=>'Picnic Tables','AttributeValue'=>2],
            ['AttributeName'=>'Campfire Rings','AttributeValue'=>true],
            ['AttributeName'=>'Bear Lockers','AttributeValue'=>'Y'],
            ['AttributeName'=>'Drinking Water (Peak Season)','AttributeValue'=>'Yes'],
            ['AttributeName'=>'Tent Platform','AttributeValue'=>'Yes'],
            ['AttributeName'=>'Electric Hookup','AttributeValue'=>'30 amp'],
            ['AttributeName'=>'Water Hookup','AttributeValue'=>'Yes'],
            ['AttributeName'=>'Sewer Hookup','AttributeValue'=>false],
            ['AttributeName'=>'Lake Access','AttributeValue'=>'Yes'],
            ['AttributeName'=>'River Access','AttributeValue'=>'No'],
            ['AttributeName'=>'Trail Access','AttributeValue'=>'Yes'],
            ['AttributeName'=>'Accessible Pit Toilets','AttributeValue'=>'Yes'],
        ]];
    $rows=[
        ['attribute_name'=>'Picnic Tables','attribute_value'=>'2'],
        ['attribute_name'=>'Barbecue Grill','attribute_value'=>'Yes'],
        ['attribute_name'=>'Lantern Poles','attribute_value'=>'Yes'],
    ];
    $make=static function(array $raw,array $rows):array {
        $p=llama_ridb_import_site_payload($raw,$rows);
        return $p['identity']+$p['facts']+['id'=>27,'source_provider'=>'ridb','source_external_id'=>'270',
            'features'=>array_map(static fn($f)=>$f+['source_provider'=>'Recreation.gov / RIDB','is_active'=>1],$p['features'])];
    };
    $site=$make($raw,$rows);
    $admin=admin_place_campsite_imported_form_values($site);
    $public=llama_place_report_with_campsite_baseline(['direct'=>[]],$site);
    $expected=['site_accessible'=>'1','wheelchair_friendly'=>'1','step_free_access'=>'1',
        'amenity_picnic_table'=>'1','accessible_picnic_table'=>'1','amenity_fire_ring'=>'1',
        'amenity_grill'=>'1','amenity_bear_box'=>'1','amenity_lantern_post'=>'1',
        'site_potable_water'=>'2','tent_pad'=>'1','site_hookups_available'=>'1',
        'hookup_electric_service'=>'30a','hookup_water'=>'1','hookup_sewer'=>'0',
        'site_lake_access'=>'1','site_river_access'=>'0','site_trail_access'=>'1'];
    // Accessible toilet is a legacy Site field, not an approved question.
    // Preserve the evidence without reviving an obsolete questionnaire card
    // or claiming that an individual Site has a shared Place restroom.
    $assert(($admin['accessible_toilet']??null)==='1' && llama_report_question('accessible_toilet')===null,
        'Legacy toilet evidence must not masquerade as an approved Site question');
    foreach ($expected as $key=>$value) {
        $assert(($admin[$key]??null)===$value,'Admin import missing '.$key);
        $assert(($public['values'][$key]??null)===$value,'Public Site model missing '.$key);
        $field=llama_report_question($key);
        $assert(in_array('site',(array)($field['report_scopes']??[]),true),'Wrong Site scope: '.$key);
        $assert(llama_ridb_coverage_value($field,$value)['state']==='answered','Question rejects imported value: '.$key);
    }
    $cached=llama_ridb_site_answer_extract([['raw'=>$raw,'attrs'=>$rows]]);
    foreach (['amenity_picnic_table','amenity_fire_ring','amenity_grill','amenity_bear_box',
        'amenity_lantern_post','wheelchair_friendly','step_free_access','accessible_picnic_table',
        'site_potable_water','accessible_toilet','site_lake_access','site_river_access','site_trail_access'] as $key) {
        $assert(($cached['facts'][$key]['value']??null)===$admin[$key],'Cache and Site disagree: '.$key);
    }
    $assert(count(llama_ridb_site_attribute_rows($raw,$rows))===14,'Embedded and normalized rows deduplicate');
    $explicit=$rows;
    $explicit[]=['AttributeName'=>'Wheelchair Accessible','AttributeValue'=>false];
    $explicit[]=['AttributeName'=>'Step-Free Access','AttributeValue'=>'No'];
    $explicit[]=['AttributeName'=>'Accessible Picnic Table','AttributeValue'=>'No'];
    $answers=admin_place_campsite_imported_form_values($make($raw,$explicit));
    foreach (['wheelchair_friendly','step_free_access','accessible_picnic_table'] as $key)
        $assert($answers[$key]==='0','Explicit accessibility fact must beat default: '.$key);
    $answers=admin_place_campsite_imported_form_values($make(['CampsiteAccessible'=>true],[]));
    $assert(!isset($answers['accessible_picnic_table'],$answers['amenity_picnic_table'],$answers['accessible_toilet']),
        'Do not fabricate a table or toilet from an accessible designation alone');
    $answers=admin_place_campsite_imported_form_values($make(['CampsiteAccessible'=>false],
        [['AttributeName'=>'Picnic Table','AttributeValue'=>'Yes']]));
    $assert($answers['amenity_picnic_table']==='1' && !isset($answers['wheelchair_friendly'],$answers['step_free_access'],$answers['accessible_picnic_table']),
        'Not designated accessible is not evidence of physical inaccessibility');
    $conflict=$rows;
    $conflict[]=['AttributeName'=>'Picnic Table','AttributeValue'=>'No'];
    $answers=admin_place_campsite_imported_form_values($make($raw,$conflict));
    $assert(!isset($answers['amenity_picnic_table'],$answers['accessible_picnic_table']),'Conflicting table evidence held across embedded and normalized records');
    $overrides=admin_place_apply_site_overrides($admin,['wheelchair_friendly'=>false,'amenity_picnic_table'=>false]);
    $assert($overrides['wheelchair_friendly']==='0' && $overrides['amenity_picnic_table']==='0','Manual answers retain precedence');
});

$check('Research Scout individual RIDB facts preserve target identity and reject ambiguous attributes', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/research-scout-individual-sites.php';
    $attr = static fn(string $name,string $value): array => ['attribute_name'=>$name,'attribute_value'=>$value];
    $facts = llama_research_individual_extract([
        $attr('Picnic Table','Yes'),$attr('Fire Ring','No'),$attr('Fire Rings','Yes'),
        $attr('Site Length','40 ft'),$attr('Max Num of Vehicles','2'),
        $attr('Driveway Surface','gravel and dirt'),$attr('Electric Hookup','Yes'),
        $attr('Tent Pad','Unknown'),$attr('Site Width','10-20 feet'),
    ],['CampsiteAccessible'=>false]);
    $assert(($facts['amenity_picnic_table']['value'] ?? null) === '1'
        && ($facts['site_length_feet']['value'] ?? null) === '40'
        && ($facts['vehicle_capacity']['value'] ?? null) === '2'
        && ($facts['site_accessible']['value'] ?? null) === '0','Explicit structured facts must survive');
    $assert(($facts['hookup_electric_service']['value']??null)==='unspecified','Confirmed electricity without reported amperage remains an answer');
    foreach (['amenity_fire_ring','parking_surface','tent_pad','site_width_feet'] as $key) {
        $assert(!isset($facts[$key]),'Conflicting or ambiguous structured fact must be omitted: '.$key);
    }
    $assert(llama_ridb_site_answer_value('feet','12 m') === null
        && llama_ridb_site_answer_value('electric','20/50 amp') === '20-50a'
        && llama_ridb_site_answer_value('bool','sometimes') === null,'Do not guess units, amperage or presence');
    $assert(llama_ridb_site_answer_value('electric','30 amp') === '30a'
        && llama_ridb_site_answer_value('electric','30/50 amp') === '30-50a'
        && llama_ridb_site_answer_value('electric','20, 30, 50 amps') === '20-30-50a',
        'Explicit supported amperage values must survive validation');
    $item = ['key'=>'amenity_picnic_table','scope'=>'site','label'=>'Picnic Table','value'=>'1',
        'answer_label'=>'Yes','evidence'=>'Picnic Table: Yes','source_label'=>'Cached RIDB facility #123 / Site #456',
        'source_url'=>'','external'=>false,'site_id'=>11,'site_label'=>'Site 1',
        'ridb_site_id'=>'456','ridb_facility_id'=>'123'];
    $proposals = llama_research_review_proposals(['proposals'=>[$item]]);
    $hash = array_key_first($proposals);
    $states = [$hash=>['decision'=>'approved']];
    $empty = ['values'=>[],'overrides'=>[],'baseline'=>[],'imported'=>[],
        'place_type'=>'developed-campground','ridb_site_id'=>'456','ridb_facility_ids'=>['123']];
    $models = [11=>$empty,12=>array_replace($empty,['ridb_site_id'=>'789'])];
    $plan = llama_research_apply_site_plan($models,$proposals,$states);
    $assert($plan['write_count'] === 1 && isset($plan['writes'][11]['amenity_picnic_table'])
        && !isset($plan['writes'][12]),'Individual facts cannot spread to another Site');
    $models[11]['ridb_site_id'] = '999';
    $changed = llama_research_apply_site_plan($models,$proposals,$states);
    $assert(!$changed['write_count'] && $changed['rows'][$hash]['status'] === 'target_changed',
        'A changed source identity must block the write');
    $models[11] = $empty;
    $models[11]['values']['amenity_picnic_table'] = false;
    $recorded = llama_research_apply_site_plan($models,$proposals,$states);
    $assert(!$recorded['write_count'] && $recorded['rows'][$hash]['recorded'] === 1,
        'Individual research cannot overwrite existing No');
    $invalid = $item;
    unset($invalid['ridb_site_id']);
    $rejected = false;
    try { llama_research_review_proposals(['proposals'=>[$invalid]]); }
    catch (RuntimeException $e) { $rejected = true; }
    $assert($rejected,'Individual proposals require exact source identity');
    $source = file_get_contents(dirname(__DIR__).'/app/research-scout-individual-sites.php');
    $page = file_get_contents(dirname(__DIR__).'/admin/research-individual-sites.php');
    $assert(str_contains($source,'WHERE ridb_campsite_id=? LIMIT 2')
        && str_contains($source,"in_array((string)\$record['ridb_facility_id'],\$linked,true)")
        && str_contains($source,"'ridb-structured'") && !str_contains($source,'llama_research_pilot_run('),
        'Free scan must use exact linked cache records and never invoke the model');
    $assert(strpos($page,'moderation_require_admin()') < strpos($page,'llama_research_individual_save(')
        && strpos($page,'moderation_verify_csrf(') < strpos($page,'llama_research_individual_save('),
        'Persisting a free scan still requires Admin and CSRF');
});

$check('Research Scout Site application fills only eligible unanswered campsite facts', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/research-scout-apply-sites.php';
    $proposal = static fn(string $key,string $value,string $scope='all_sites'): array =>
        ['key'=>$key,'scope'=>$scope,'label'=>$key,'value'=>$value,'answer_label'=>$value,
            'evidence'=>'Fixture evidence','source_label'=>'RIDB','source_url'=>'','external'=>false];
    $proposals = ['picnic'=>$proposal('amenity_picnic_table','1'),
        'fire'=>$proposal('amenity_fire_ring','1'),'water'=>$proposal('hookup_water','0'),
        'place'=>$proposal('amenity_toilets','flush','place')];
    $states = ['picnic'=>['decision'=>'approved'],'fire'=>['decision'=>'rejected'],
        'water'=>['decision'=>'pending'],'place'=>['decision'=>'approved']];
    $empty = ['values'=>[],'overrides'=>[],'baseline'=>[],'imported'=>[],'place_type'=>'developed-campground'];
    $models = [1=>$empty,2=>array_replace($empty,['values'=>['amenity_picnic_table'=>false],
        'overrides'=>['amenity_picnic_table'=>false]]),
        3=>array_replace($empty,['values'=>['amenity_picnic_table'=>llama_place_report_unknown_token()]]),
        4=>array_replace($empty,['baseline'=>['amenity_picnic_table'=>true]]),
        5=>array_replace($empty,['imported'=>['amenity_picnic_table'=>'0']]),
        6=>array_replace($empty,['place_type'=>'public-parking'])];
    $plan = llama_research_apply_site_plan($models,$proposals,$states);
    $assert($plan['write_count'] === 1 && $plan['writes'][1]['amenity_picnic_table']['value'] === '1'
        && $plan['rows']['picnic']['recorded'] === 4 && $plan['rows']['picnic']['inapplicable'] === 1,
        'Only one eligible Site should receive the approved answer');
    $assert(!isset($plan['rows']['place']) && $plan['rows']['fire']['status'] === 'not_approved'
        && $plan['rows']['water']['status'] === 'not_approved','Place, rejected and pending proposals excluded');
    $models[1]['values']['amenity_picnic_table'] = true;
    $new = llama_research_apply_site_plan($models,$proposals,$states);
    $assert($new['write_count'] === 0 && $new['version'] !== $plan['version'],'New existing answer invalidates application preview');
    $models[1] = $empty;
    $states['picnic']['applied_at'] = '2026-12-02 00:00:00';
    $repeat = llama_research_apply_site_plan($models,$proposals,$states);
    $assert($repeat['write_count'] === 0 && $repeat['rows']['picnic']['status'] === 'applied','Previously applied proposal must not replay');
    unset($states['picnic']['applied_at']);
    $proposals['duplicate'] = $proposal('amenity_picnic_table','0');
    $states['duplicate'] = ['decision'=>'approved'];
    $conflict = llama_research_apply_site_plan($models,$proposals,$states);
    $assert($conflict['write_count'] === 0 && $conflict['rows']['picnic']['status'] === 'conflicting','Duplicate approved proposals must not compete');
    $source = file_get_contents(dirname(__DIR__).'/app/research-scout-apply-sites.php');
    $page = file_get_contents(dirname(__DIR__).'/admin/research-apply-sites.php');
    $save = strpos($source,'llama_scoped_report_save($db,$placeId,');
    $assert($save !== false && strpos($source,'SELECT id FROM places WHERE id=? FOR UPDATE') < $save
        && strpos($source,'hash_equals($plan[\'version\'],$version)') < $save
        && str_contains($source,'Site answer verification failed.') && str_contains($source,'$db->rollBack()')
        && str_contains($source,'admin_users_audit('),'Site writes must be locked, verified and audited');
    $assert(strpos($page,'moderation_require_admin()') < strpos($page,'llama_research_apply_sites(')
        && strpos($page,'moderation_verify_csrf(') < strpos($page,'llama_research_apply_sites(')
        && !str_contains($source,'llama_research_pilot_run('),'Application must be authorized and not use paid research');
});

$check('Research Scout Place application protects recorded answers and requires approved applicable facts', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/research-scout-apply-place.php';
    $base = ['name'=>'Fixture Campground','type'=>'developed-campground','_answer_state'=>[]];
    $item = static function(string $key,string $value,string $scope='place'): array {
        return ['key'=>$key,'scope'=>$scope,'label'=>$key,'value'=>$value,'answer_label'=>$value,
            'evidence'=>'Fixture evidence','source_label'=>'Cached RIDB','source_url'=>'','external'=>false];
    };
    $proposals = [
        'toilet'=>$item('amenity_toilets','flush'),
        'water'=>$item('amenity_potable_water','1'),
        'trash'=>$item('amenity_trash','1'),
        'leash'=>$item('dogs_required_to_be_leashed','1'),
        'wifi'=>$item('amenity_wifi','1'),
        'site'=>$item('amenity_picnic_table','1','all_sites'),
        'invalid'=>$item('amenity_showers','bogus'),
    ];
    $states = [];
    foreach ($proposals as $hash=>$proposal) $states[$hash] = ['decision'=>'approved'];
    $states['wifi']['decision'] = 'rejected';
    $current = [
        'amenity_potable_water'=>['recorded'=>true,'state'=>'unknown','value'=>null],
        'amenity_trash'=>['recorded'=>true,'state'=>'answered','value'=>false],
        'pets_allowed'=>['recorded'=>true,'state'=>'answered','value'=>false],
    ];
    $plan = llama_research_apply_place_plan($base,$current,$proposals,$states);
    $assert($plan['input'] === ['amenity_toilets'=>'flush'],'Only an approved, unanswered, valid Place field should be ready');
    $assert($plan['rows']['water']['status'] === 'already_recorded' && $plan['rows']['trash']['status'] === 'already_recorded',
        'Explicit Unknown and No must be protected');
    $assert($plan['rows']['leash']['status'] === 'not_eligible' && $plan['rows']['wifi']['status'] === 'not_approved'
        && !isset($plan['rows']['site']),'Inapplicable, rejected and Site proposals must not be written');
    $assert($plan['rows']['invalid']['status'] === 'invalid_value' || $plan['rows']['invalid']['status'] === 'not_eligible',
        'Invalid canonical value must not be written');
    $now = $current;
    $now['amenity_toilets'] = ['recorded'=>true,'state'=>'answered','value'=>'pit'];
    $changed = llama_research_apply_place_plan($base,$now,$proposals,$states);
    $assert(!$changed['input'] && $changed['version'] !== $plan['version'],'Newly recorded answer must invalidate the apply preview');
    $applied = $states;
    $applied['toilet']['applied_at'] = '2026-12-02 00:00:00';
    $repeat = llama_research_apply_place_plan($base,$current,$proposals,$applied);
    $assert(!$repeat['input'] && $repeat['rows']['toilet']['status'] === 'applied','Applied proposal cannot be replayed even if answer is cleared');
    $conflict = $proposals;
    $conflict['other_toilet'] = $item('amenity_toilets','pit');
    $states['other_toilet'] = ['decision'=>'approved'];
    $duplicate = llama_research_apply_place_plan($base,$current,$conflict,$states);
    $assert(!$duplicate['input'] && $duplicate['rows']['toilet']['status'] === 'conflicting'
        && $duplicate['rows']['other_toilet']['status'] === 'conflicting','Competing approved values must be skipped');
    $source = file_get_contents(dirname(__DIR__).'/app/research-scout-apply-place.php');
    $page = file_get_contents(dirname(__DIR__).'/admin/research-apply.php');
    $reviews = file_get_contents(dirname(__DIR__).'/app/research-scout-reviews.php');
    $save = strpos($source,'admin_place_save_shared_report($db,$actor,$placeId,$plan[\'input\'])');
    $assert($save !== false && strpos($source,'SELECT id FROM places WHERE id=? FOR UPDATE') < $save
        && strpos($source,'hash_equals($plan[\'version\'],$version)') < $save
        && str_contains($source,'llama_report_current_store_available($db)')
        && str_contains($source,'Canonical answer verification failed.')
        && str_contains($source,'$db->rollBack()')
        && str_contains($source,'admin_users_audit('),'Application must use locked canonical save, verify and audit or roll back');
    $assert(str_contains($reviews,'An applied proposal cannot be returned to pending or rejected')
        && strpos($page,'moderation_require_admin()') < strpos($page,'llama_research_apply_place(')
        && strpos($page,'moderation_verify_csrf(') < strpos($page,'llama_research_apply_place(')
        && !str_contains($source,'llama_research_pilot_run('),'Review history must be preserved, authorized and free of paid calls');
});

$check('Research Scout review decisions bind to exact evidence and require explicit approval', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/research-scout-reviews.php';
    $item = ['key'=>'amenity_toilets','scope'=>'place','label'=>'Toilets','value'=>'flush',
        'answer_label'=>'Flush','evidence'=>'Flush toilets are provided.','source_label'=>'RIDB #123',
        'source_url'=>'','external'=>false];
    $second = ['key'=>'amenity_picnic_table','scope'=>'all_sites','label'=>'Picnic table','value'=>'1',
        'answer_label'=>'Yes','evidence'=>'Each campsite has a picnic table.','source_label'=>'Official web source',
        'source_url'=>'https://www.recreation.gov/camping/campgrounds/123','external'=>true];
    $proposals = llama_research_review_proposals(['proposals'=>[$item,$second]]);
    $keys = array_keys($proposals);
    $assert(count($keys) === 2 && strlen($keys[0]) === 64,'Each exact proposal needs a durable identity');
    $updated = $item;
    $updated['evidence'] = 'Flush toilets are available in summer.';
    $changed = llama_research_review_proposals(['proposals'=>[$updated,$second]]);
    $assert(!isset($changed[$keys[0]]) && isset($changed[$keys[1]]),'A changed proposal cannot inherit approval');
    $states = [$keys[0]=>['proposal_hash'=>$keys[0],'decision'=>'approved','reviewer_user_id'=>42,'reviewed_at'=>'2026-12-02 00:00:00']];
    $assert(llama_research_review_version($proposals,[]) !== llama_research_review_version($proposals,$states),
        'Concurrent decisions must invalidate old forms');
    $assert(llama_research_review_selection($proposals,[$keys[0],$keys[0]],'approved',true) === [$keys[0]],
        'Repeated selections should be deduplicated');
    $assert(llama_research_review_selection($proposals,[$keys[1]],'rejected',false) === [$keys[1]],
        'Rejecting should not require approval confirmation');
    foreach ([[[$keys[0]],'approved',false],[[str_repeat('a',64)],'rejected',false],
        [[$keys[0]],'published',true],[[],'approved',true]] as [$selected,$decision,$confirmed]) {
        $failed = false;
        try { llama_research_review_selection($proposals,$selected,$decision,$confirmed); }
        catch (InvalidArgumentException $e) { $failed = true; }
        $assert($failed,'Invalid or unconfirmed decision must be blocked');
    }
    $bad = $second; $bad['source_url'] = 'https://untrusted.example/campground';
    $failed = false;
    try { llama_research_review_proposals(['proposals'=>[$bad]]); }
    catch (RuntimeException $e) { $failed = true; }
    $assert($failed,'Unsafe saved web source must be rejected');
    $source = file_get_contents(dirname(__DIR__).'/app/research-scout-reviews.php');
    $page = file_get_contents(dirname(__DIR__).'/admin/research-review.php');
    $assert(str_contains($source,'WHERE run_id=? AND place_id=? FOR UPDATE')
        && str_contains($source,'hash_equals(llama_research_review_version(')
        && str_contains($source,'admin_users_audit(') && str_contains($source,'$db->rollBack()'),
        'Review must lock, revalidate and audit its transaction');
    $assert(!str_contains($source,'llama_place_report_publish_data(')
        && !str_contains($source,'llama_scoped_report_save(')
        && !str_contains($page,'llama_research_run_execute('),'Review must not publish answers or start paid research');
    $assert(strpos($page,'moderation_require_admin()') < strpos($page,'llama_research_review_save(')
        && strpos($page,'moderation_verify_csrf(') < strpos($page,'llama_research_review_save('),
        'Review writes must require admin and CSRF validation');
});

$check('Research Scout snapshots retain validated proposals and checkpoint before web calls', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/research-scout-runs.php';
    $context = ['id'=>42,'site_count'=>44,'source'=>'Flush toilets are provided.',
        'fields'=>['amenity_toilets'=>['label'=>'Toilets','scope'=>'place'],
            'amenity_potable_water'=>['label'=>'Water','scope'=>'place']]];
    $local = ['proposals'=>[['key'=>'amenity_toilets','scope'=>'place','value'=>'flush','evidence'=>'Flush toilets are provided.']],
        'diagnostics'=>['returned'=>2,'unrecognized'=>0,'questions'=>[
            'amenity_toilets'=>['status'=>'accepted'],'amenity_potable_water'=>['status'=>'unsupported']],
            'counts'=>['accepted'=>1,'unsupported'=>1]],
        'input_tokens'=>100,'output_tokens'=>50,'estimated_microusd'=>40,'web_calls'=>0,'web_mode'=>false,
        'request_ids'=>[str_repeat('a',32)],'raw_provider_body'=>'must not persist','api_key'=>'must not persist'];
    $stored = json_decode(llama_research_run_encode($local),true,512,JSON_THROW_ON_ERROR);
    $assert($stored['proposals'] === $local['proposals'] && $stored['request_ids'] === $local['request_ids']
        && !isset($stored['raw_provider_body'],$stored['api_key']), 'Saved snapshot must retain validated evidence and exclude raw provider data');
    $changed = $context; $changed['site_count']++;
    $assert(llama_research_run_hash($context) !== llama_research_run_hash($changed),'Changed context must invalidate old preview hash');
    // In-memory statement double, no database or paid requests.
    $db = new class extends PDO {
        public array $events = [];
        public bool $failSave = false;
        public function __construct() {}
        public function prepare(string $query,array $options=[]): PDOStatement|false {
            return new class($this,$query) extends PDOStatement {
                public function __construct(private PDO $db,private string $sql) {}
                public function execute(?array $params=null): bool {
                    if ($this->db->failSave) throw new RuntimeException('Fixture storage unavailable');
                    $this->db->events[] = ['save',$params[2] ?? '',$params[3] ?? '',$params[4] ?? 0];
                    return true;
                }
                public function rowCount(): int { return 1; }
            };
        }
    };
    $id = str_repeat('b',32);
    $runner = static function(array $input,bool $web) use ($db,$local): array {
        $db->events[] = $web ? 'web' : 'local';
        if ($web) throw new RuntimeException('Fixture web failure');
        return $local;
    };
    $result = llama_research_run_execute($db,42,$id,$context,true,$runner);
    $assert($db->events === ['local',['save','partial',$id,42],'web']
        && $result['proposals'] === $local['proposals'] && $result['web_error'] !== '',
        'Local evidence must be saved before web starts and retained on web failure');
    $db->events = []; $db->failSave = true; $failed = false;
    try { llama_research_run_execute($db,42,$id,$context,true,$runner); }
    catch (RuntimeException $e) { $failed = true; }
    $assert($failed && $db->events === ['local'],'Failed checkpoint must stop a second paid request');
    $source = file_get_contents(dirname(__DIR__).'/app/research-scout-runs.php');
    $page = file_get_contents(dirname(__DIR__).'/admin/research-place.php');
    $assert(str_contains($source,'WHERE run_id=? AND place_id=?')
        && str_contains($source,"status='running' AND result_json IS NULL"),'History must be Place-scoped and failure must not erase checkpoints');
    $assert(strpos($page,'llama_research_run_start(') < strpos($page,'llama_research_run_execute(')
        && str_contains($page,'$storageReady &&') && str_contains($page,'true,303'),
        'Paid calls must require storage and redirect to a saved GET result');
});

$check('Research Scout combined mode preserves local answers and searches only remaining questions', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/research-scout-pilot.php';
    $context = ['source'=>'Fixture description','fields'=>[
        'amenity_toilets'=>['label'=>'Toilets','scope'=>'place'],
        'all_sites:amenity_picnic_table'=>['label'=>'Picnic Table','scope'=>'all_sites'],
        'amenity_potable_water'=>['label'=>'Water','scope'=>'place'],
    ]];
    $local = ['proposals'=>[
        ['key'=>'amenity_toilets','scope'=>'place','value'=>'flush'],
        ['key'=>'amenity_picnic_table','scope'=>'all_sites','value'=>'1'],
    ],'diagnostics'=>['returned'=>3,'unrecognized'=>0,'questions'=>[
        'amenity_toilets'=>['status'=>'accepted'],
        'all_sites:amenity_picnic_table'=>['status'=>'accepted'],
        'amenity_potable_water'=>['status'=>'unsupported'],
    ],'counts'=>['accepted'=>2,'unsupported'=>1]],'input_tokens'=>100,'output_tokens'=>50,
        'estimated_microusd'=>40,'web_calls'=>0,'web_mode'=>false];
    $remaining = llama_research_pilot_remaining($context,$local);
    $assert(array_keys($remaining['fields']) === ['amenity_potable_water'], 'Resolved Place and universal Site keys must not reach web pass');
    $assert(count($context['fields']) === 3, 'Original context must be preserved');
    // No database or network calls: inject deterministic pass fixtures.
    $db = new class extends PDO { public function __construct() {} };
    $calls = [];
    $runner = static function (array $input,bool $web) use (&$calls,$local,$assert): array {
        $calls[] = $web;
        if (!$web) return $local;
        $assert(array_keys($input['fields']) === ['amenity_potable_water'], 'Web pass must use reduced context');
        return ['proposals'=>[['key'=>'amenity_potable_water','scope'=>'place','value'=>'1']],
            'diagnostics'=>['returned'=>1,'unrecognized'=>0,'questions'=>['amenity_potable_water'=>['status'=>'web_review']],'counts'=>['web_review'=>1]],
            'input_tokens'=>200,'output_tokens'=>60,'estimated_microusd'=>10060,'web_calls'=>1,'web_mode'=>true];
    };
    $result = llama_research_pilot_run_workflow($db,$context,$runner);
    $assert($calls === [false,true] && count($result['proposals']) === 3
        && $result['estimated_microusd'] === 10100 && $result['web_calls'] === 1
        && $result['diagnostics']['counts'] === ['accepted'=>2,'web_review'=>1], 'Combined results or usage incorrect');
    $failed = llama_research_pilot_run_workflow($db,$context,static function (array $input,bool $web) use ($local): array {
        if ($web) throw new RuntimeException('fixture failure');
        return $local;
    });
    $assert($failed['proposals'] === $local['proposals'] && $failed['web_error'] !== '', 'Web failure must preserve local results');
    $onlyLocal = $context;
    unset($onlyLocal['fields']['amenity_potable_water']);
    $calls = [];
    $result = llama_research_pilot_run_workflow($db,$onlyLocal,$runner);
    $assert($calls === [false] && !$result['web_attempted'], 'No web call when all fields are resolved');
    $assert(llama_research_pilot_workflow_reservation(true) === 1470000
        && llama_research_pilot_workflow_reservation(false) === 1200000, 'Combined preflight budget incorrect');
});

$check('Research Scout official web mode bounds tool costs and requires consulted official URLs', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/research-scout-pilot.php';
    $context = ['name'=>'Fixture Campground','locality'=>'Flagstaff, Arizona','ridb_id'=>'123',
        'source'=>'Flush toilets are provided.',
        'fields'=>[
            'amenity_toilets'=>llama_research_pilot_question(llama_report_question('amenity_toilets'),'place'),
            'amenity_potable_water'=>llama_research_pilot_question(llama_report_question('amenity_potable_water'),'place'),
        ]];
    $local = llama_research_pilot_payload($context);
    $web = llama_research_pilot_payload($context,true);
    $assert(!isset($local['tools']) && $web['max_tool_calls'] === 3
        && $web['tools'][0]['type'] === 'web_search'
        && in_array('recreation.gov',$web['tools'][0]['filters']['allowed_domains'],true)
        && in_array('web_search_call.action.sources',$web['include'],true), 'Official search must be explicitly bounded');
    $assert(llama_research_pilot_web_cost(4200000,8192,3) <= llama_research_pilot_reservation(true),
        'Maximum modeled web cost exceeds reservation');
    $assert(llama_research_pilot_web_cost(10000,1000,2) === 23250,'Tool charges must be accounted for');
    $url = 'https://www.recreation.gov/camping/campgrounds/123';
    foreach (['http://recreation.gov/','https://recreation.gov.evil.example/','https://recreation.gov@evil.example/',
        'https://evil.example/?url=https://recreation.gov','https://www.recreation.gov:8080/'] as $bad) {
        $assert(!llama_research_pilot_web_url($bad),'Unapproved URL accepted');
    }
    $sources = llama_research_pilot_web_sources(['output'=>[
        ['type'=>'web_search_call','action'=>['sources'=>[['url'=>$url],['url'=>'https://evil.example/']]]],
    ]]);
    $assert(isset($sources[$url]) && count($sources) === 1,'Consulted URL allowlist failed');
    $input = ['proposals'=>[
        ['key'=>'amenity_toilets','value'=>'flush','evidence'=>'Flush toilets are provided.','source_url'=>''],
        ['key'=>'amenity_potable_water','value'=>'1','evidence'=>'Drinking water is available.','source_url'=>$url],
    ]];
    $diagnostics = null;
    $proposals = llama_research_pilot_validate($context,$input,$diagnostics,$sources);
    $assert(count($proposals) === 2 && $diagnostics['counts'] === ['accepted'=>1,'web_review'=>1]
        && $proposals[1]['source_url'] === $url && $proposals[1]['external'], 'Web evidence must remain distinct from verified local excerpts');
    $assert(count(llama_research_pilot_validate($context,$input,$diagnostics)) === 1, 'Unconsulted web evidence cannot pass');
    $input['proposals'][1]['source_url'] = 'https://www.recreation.gov/camping/campgrounds/999';
    $assert(count(llama_research_pilot_validate($context,$input,$diagnostics,$sources)) === 1, 'Invented official URL accepted');
});

$check('Research Scout pilot budget uses exact money and protects outstanding requests', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/research-scout-budget.php';
    foreach (['0'=>0, '5'=>5000000, '5.01'=>5010000, '0.09'=>90000, '1000.00'=>1000000000] as $input=>$expected) {
        $assert(llama_research_budget_parse((string)$input) === $expected, 'Incorrect microdollar conversion');
    }
    foreach (['-1','1.001','1e2','1000.01','10000','1x50',''] as $input) {
        $rejected = false;
        try { llama_research_budget_parse($input); }
        catch (InvalidArgumentException $e) { $rejected = true; }
        $assert($rejected, 'Invalid budget accepted: ' . $input);
    }
    $assert(llama_research_budget_available(5000000,1000000,500000) === 3500000, 'Reservations must reduce remaining funds');
    $assert(llama_research_budget_available(0,1000000,0) === 0, 'Zero budget must prevent new paid requests');
    $assert(llama_research_budget_available(5000000,5100000,100000) === 0, 'Overrun cannot grant credit');
    $source = file_get_contents(dirname(__DIR__) . '/app/research-scout-budget.php');
    $assert(str_contains($source, 'FOR UPDATE') && str_contains($source, "status IN ('reserved','uncertain')"), 'Budget must serialize reservations and retain uncertain costs');
    $assert(!str_contains($source, 'curl_exec') && !str_contains($source, '/v1/responses'), 'Budget stage must not run inference');
});

$check('Research Scout discovery protects credentials and never runs inference', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/research-scout-openai.php';
    $assert(llama_research_openai_key([]) === null, 'Missing key must disable discovery');
    $assert(llama_research_openai_key(['openai'=>['api_key'=>"fake\r\nheader"]]) === null, 'Reject header injection');
    $assert(llama_research_openai_key(['openai'=>['api_key'=>' fake-test-key ']]) === 'fake-test-key', 'Read private key format');
    $ok = llama_research_openai_discovery_result(200, '{"object":"list","data":[{"id":"gpt-6-luna"},{"id":"unlisted-model"},{"id":"gpt-6-luna"}]}');
    $assert($ok['ok'] && $ok['count'] === 2 && array_keys($ok['models']) === ['gpt-6-luna'], 'Curated model discovery failed');
    $empty = llama_research_openai_discovery_result(200, '{"object":"list","data":[]}');
    $assert($empty['ok'] && !$empty['models'], 'Empty valid list must not fabricate model access');
    foreach ([401,403,429,500,0] as $status) {
        $failure = llama_research_openai_discovery_result($status, 'secret-provider-error');
        $assert(!$failure['ok'] && !str_contains(json_encode($failure), 'secret-provider-error'), 'Provider body leaked');
    }
    foreach (['not json','{"object":"list","data":{"named":{"id":"gpt-6-luna"}}}','{"object":"list","data":[{"id":null}]}'] as $body) {
        $assert(!llama_research_openai_discovery_result(200, $body)['ok'], 'Malformed provider reply accepted');
    }
    $source = file_get_contents(dirname(__DIR__) . '/app/research-scout-openai.php');
    $page = file_get_contents(dirname(__DIR__) . '/admin/research-scout.php');
    $assert(str_contains($source, 'https://api.openai.com/v1/models') && !str_contains($source, '/v1/responses'), 'Phase one must be discovery only');
    $assert(str_contains($source, 'CURLOPT_FOLLOWLOCATION => false') && str_contains($source, 'CURLOPT_SSL_VERIFYPEER => true'), 'Unsafe transport options');
    $assert(strpos($page, 'moderation_require_admin()') < strpos($page, 'llama_research_openai_test()')
        && strpos($page, 'moderation_verify_csrf(') < strpos($page, 'llama_research_openai_test()'), 'Discovery must require admin and CSRF');
});

$fields = llama_place_report_fields();
$check('Published long Place descriptions remain readable without weakening submission validation', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/place-report/current-answers.php';
    $field = llama_report_question('description');
    $assert((int) $field['maxlength'] === 16000, 'Explicit description limit');
    $imported = str_repeat('A detailed campground description. ', 700) . 'End of official description.';
    $assert(mb_strlen($imported, 'UTF-8') > $field['maxlength'], 'Fixture exceeds contribution limit');
    $target = ['scope'=>'place', 'source'=>'place', 'id'=>21];
    $answer = llama_place_report_current_answer_envelope($field, true, $imported, $target);
    $assert($answer['state'] === 'answered' && $answer['value'] === $imported, 'Preserve the entire stored description');
    $assert(llama_place_report_current_answer_value($field, $imported, 'unknown') === null, 'Unknown semantics preserved');
    $assert(llama_place_report_current_answer_value($field, $imported, 'unanswered') === null, 'Unanswered semantics preserved');
    $assert(llama_place_report_parse_answer($field, str_repeat('a', 6000))['state'] === 'answered', 'Detailed new descriptions accepted');
    $rejected = false;
    try { llama_place_report_parse_answer($field, $imported); }
    catch (InvalidArgumentException $e) { $rejected = str_contains($e->getMessage(), 'too long'); }
    $assert($rejected, 'New submissions still enforce the explicit limit');
    $shortField = ['key'=>'name','label'=>'Name','type'=>'text','maxlength'=>200];
    $rejected = false;
    try { llama_place_report_current_answer_value($shortField, str_repeat('a',201), 'answered'); }
    catch (InvalidArgumentException $e) { $rejected = true; }
    $assert($rejected, 'Other field validation is unchanged');
    $base = ['name'=>'Mather Campground','description'=>$imported,'_answer_state'=>[]];
    $saved = llama_place_report_build_data(['description'=>$imported,'name'=>'Mather Campground updated'], $base);
    $assert($saved['description'] === $imported && $saved['name'] === 'Mather Campground updated', 'Unchanged imported text does not block unrelated edits');
});
$check('Contributor galleries use a 15-photo limit and staff staging is uncapped', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/location-photo-policy.php';
    require_once dirname(__DIR__) . '/app/photo-staging.php';
    foreach (['place', 'site', 'area', 'resource'] as $scope) {
        $assert(llama_location_gallery_photo_limit($scope) === 15,
            'Gallery photo limit changed for ' . $scope);
    }
    foreach (['add-place', 'add-site', 'add-resource', 'update-resource'] as $context) {
        $assert((int) llama_photo_context_config($context)['max'] === 15,
            'Staging cap does not match the gallery cap: ' . $context);
    }
    foreach (['admin-place','admin-resource'] as $context) {
        $assert(llama_photo_context_config($context)['max'] === null, 'Admin staging must have no photo count cap.');
    }
    llama_location_gallery_assert_room('place', 14, 1);
    llama_location_gallery_assert_room('place', 25, 0);
    $full = false;
    try { llama_location_gallery_assert_room('place', 15, 1); } catch (InvalidArgumentException $e) { $full = true; }
    $assert($full, 'Contributors cannot exceed the gallery cap.');
    $rejected = false;
    try {
        llama_location_gallery_photo_limit('unknown');
    } catch (InvalidArgumentException $exception) {
        $rejected = true;
    }
    $assert($rejected, 'Unsupported photo owners should not inherit the Place cap');

    $resourceMedia = file_get_contents(dirname(__DIR__) . '/app/resource-media.php');
    $adminResources = file_get_contents(dirname(__DIR__) . '/app/admin-resources.php');
    $adminPlaces = file_get_contents(dirname(__DIR__) . '/app/admin-place-report.php');
    $assert(is_string($resourceMedia) && str_contains($resourceMedia, "llama_location_gallery_photo_limit('resource')"),
        'Resource DB insert does not enforce shared photo cap');
    $assert(is_string($adminResources) && str_contains($adminResources, 'admin_resource_attach_staged_photos'),
        'Resource admin attachment is available');
    $assert(is_string($adminPlaces) && str_contains($adminPlaces, 'admin_place_promote_site_photo'),
        'Admin Site promotion is available');
});

$check('Resource contributor photos use moderated evidence and existing fifteen-photo gallery', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/resource-submission-photos.php';

    $assert((int) llama_photo_context_config('add-resource')['max'] === 15,
        'New Resource staging must support 15 photos');
    $assert((int) llama_photo_context_config('update-resource')['max'] === 15,
        'Resource Update staging must support 15 photos');

    $first = '/uploads/resource-submissions/42/example-1.jpg';
    $second = '/uploads/resource-submissions/42/example-2.jpg';
    $photos = llama_resource_submission_photos([
        '_photos' => [
            ['path' => $first, 'alt' => 'Pump and water station'],
            ['path' => $second, 'alt' => 'Bathroom'],
        ],
    ], 42);
    $assert(count($photos) === 2 && $photos[0]['alt'] === 'Pump and water station',
        'Resource contributor photo evidence did not preserve captions');
    $chosen = llama_resource_review_selected_photos($photos, [$second]);
    $assert(count($chosen) === 1 && $chosen[0]['path'] === $first,
        'Moderation cannot exclude selected Resource photos');

    foreach ([
        ['_photos' => [['path' => '/uploads/places/42/unreviewed.jpg']]],
        ['_photos' => [['path' => '/uploads/resource-submissions/43/other.jpg']]],
        ['_photos' => [['path' => '/uploads/resource-submissions/42/../path.jpg']]],
        ['_photos' => [['path' => $first], ['path' => $first]]],
        ['_photos' => array_fill(0, 11, ['path' => $first])],
    ] as $bad) {
        $rejected = false;
        try {
            llama_resource_submission_photos($bad, 42);
        } catch (InvalidArgumentException $exception) {
            $rejected = true;
        }
        $assert($rejected, 'Unsafe or oversized Resource photo evidence was accepted');
    }

    $invalidSelection = false;
    try {
        llama_resource_review_selected_photos($photos, ['/uploads/other.jpg']);
    } catch (InvalidArgumentException $exception) {
        $invalidSelection = true;
    }
    $assert($invalidSelection, 'Moderator could exclude an unrelated photo path');

    $contribution = file_get_contents(dirname(__DIR__) . '/partials/resources/contribution.php');
    $memberUploader = file_get_contents(dirname(__DIR__) . '/partials/resources/contributor-photos.php');
    $moderation = file_get_contents(dirname(__DIR__) . '/admin/resources.php');
    $model = file_get_contents(dirname(__DIR__) . '/app/resource-submissions.php');
    $assert(str_contains((string) $contribution, "require __DIR__ . '/contributor-photos.php'"),
        'Resource contributor form does not use shared photo uploader');
    $assert(str_contains((string) $memberUploader, 'data-photo-uploader')
        && str_contains((string) $memberUploader, 'resource_photos_json'),
        'Resource member photo staging is not wired into the shared component');
    $assert(str_contains((string) $moderation, 'exclude_resource_photos[]')
        && str_contains((string) $moderation, 'resourceReviewPhotos'),
        'Moderator cannot inspect and select submitted Resource photos');
    $assert(str_contains((string) $model, 'llama_resource_publish_submission_photos(')
        && str_contains((string) $model, "'_photos'"),
        'Approved Resource photos do not reach the existing Resource gallery');
});

$check('First Site photos remain separate from new Place photo evidence', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/place-report/site-submission-photos.php';
    require_once dirname(__DIR__) . '/app/photo-staging.php';
    require_once dirname(__DIR__) . '/app/place-drafts.php';

    $assert((int) llama_photo_context_config('add-site')['max'] === 15,
        'The first Site staging context must allow 15 photos');
    $assert((int) llama_photo_context_config('add-place')['max'] === 15,
        'The Place uploader must allow 15 photos');
    $sitePhoto = '/uploads/place-submissions/42/site-photos/one.jpg';
    $photos = llama_place_report_first_site_photos([
        'photos' => [['path' => '/uploads/place-submissions/42/place.jpg']],
        'site_photos' => [['path' => $sitePhoto, 'alt' => 'Vehicle setup']],
    ], 42);
    $assert(count($photos) === 1 && ($photos[0]['alt'] ?? '') === 'Vehicle setup',
        'Site photo attribution was lost');
    $assert(llama_place_report_first_site_photos([], 42) === [],
        'Old Place submissions must remain valid without Site photos');

    $atLimit = array_map(static fn (int $i): array => [
        'path' => '/uploads/place-submissions/42/site-photos/photo-' . $i . '.jpg',
    ], range(1, 15));
    $assert(count(llama_place_report_first_site_photos(['site_photos' => $atLimit], 42)) === 15,
        'Fifteen distinct Site photos must be accepted');
    $overLimit = array_merge($atLimit, [['path' => '/uploads/place-submissions/42/site-photos/photo-16.jpg']]);
    foreach ([
        [['path' => '/uploads/place-submissions/42/place.jpg']],
        [['path' => '/uploads/place-submissions/43/site-photos/one.jpg']],
        [['path' => '/uploads/place-submissions/42/site-photos/../place.jpg']],
        [['path' => $sitePhoto], ['path' => $sitePhoto]],
        $overLimit,
    ] as $invalidPhotos) {
        $rejected = false;
        try {
            llama_place_report_first_site_photos(['site_photos' => $invalidPhotos], 42);
        } catch (InvalidArgumentException $exception) {
            $rejected = true;
        }
        $assert($rejected, 'First Site accepted unsafe or oversized photo evidence');
    }

    $emptySiteDraft = llama_place_draft_restore_photos(
        13, 42, [], 'add-site', 'site'
    );
    $assert($emptySiteDraft === ['token' => '', 'photos' => []],
        'Site draft restore did not preserve empty photo state');
    $rejectedWrongOwner = false;
    try {
        llama_place_draft_restore_photos(13, 42, [], 'add-site', '');
    } catch (InvalidArgumentException $exception) {
        $rejectedWrongOwner = true;
    }
    $assert($rejectedWrongOwner, 'A Site draft could write into Place photo storage');

    $reportForm = file_get_contents(dirname(__DIR__) . '/partials/place-report/form.php');
    $placeRuntime = file_get_contents(dirname(__DIR__) . '/app/place-report/runtime.php');
    $moderation = file_get_contents(dirname(__DIR__) . '/app/moderation.php');
    $history = file_get_contents(dirname(__DIR__) . '/app/place-report/immutable-history.php');
    $assert(str_contains((string) $reportForm, 'data-photo-context="add-site"')
        && str_contains((string) $reportForm, 'data-photo-field="site_photos_json"'),
        'Add Place lacks a Site-specific photo uploader');
    $assert(str_contains((string) $placeRuntime, "'add-site'")
        && str_contains((string) $placeRuntime, "'site_photos'"),
        'First Site photo evidence is not saved with the submission');
    $assert(str_contains((string) $moderation, 'llama_place_campsite_image_insert(')
        && str_contains((string) $moderation, 'moderation_attach_first_site_photos_transactional('),
        'Approval does not attach photos to the actual Site record');
    $assert(str_contains((string) $history, '$submittedSitePhotos')
        && str_contains((string) $history, '$permanentSitePhotoPaths'),
        'First Site photos are not included in immutable Site report history');
});

$check('Official Place contact values prefill without becoming new Scout answers', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/place-report/contact-links.php';
    $official = [
        'address' => 'P.O. Box 129 · Idaho City, ID · 83631',
        'phone' => '208-392-6681',
        'email' => 'ranger@example.gov',
        'reservation_url' => 'https://www.recreation.gov/camping/campgrounds/123',
        'source_provider' => 'Recreation.gov / RIDB',
        'source_updated_at' => '2026-09-14',
        'links' => [
            ['url' => 'https://example.gov/forest', 'title' => 'Official Website'],
            ['url' => 'https://example.gov/alerts', 'title' => 'Alerts and Notices'],
        ],
    ];
    $source = llama_place_report_official_contact_baselines($official);
    $assert($source['contact_phone'] === '208-392-6681'
        && $source['contact_email'] === 'ranger@example.gov'
        && $source['contact_mailing_address'] === $official['address'],
        'Official contact fields are not available as form fallbacks');
    $assert($source['contact_website_url'] === 'https://example.gov/forest',
        'Website fallback must require an explicitly titled homepage');
    $assert($source['contact_related_links'] === "https://example.gov/forest\nhttps://example.gov/alerts",
        'Official named link URLs did not prefill related links');
    $projection = llama_place_report_contact_editor_projection([], $official);
    $assert($projection['values']['contact_phone'] === $official['phone'],
        'Admin editor did not prefill sourced phone number');
    $assert(str_contains($projection['sources']['contact_phone'], 'Recreation.gov / RIDB'),
        'Source attribution disappeared from the editor');
    $submitted = array_merge($projection['values'], ['name' => 'Another Name']);
    $untouched = llama_place_report_contact_strip_unchanged_official($submitted, [], $official);
    $assert($untouched === ['name' => 'Another Name'],
        'Saving unrelated Place fields must not create new Scout contact answers');

    $corrected = array_merge($projection['values'], [
        'contact_phone' => '208-111-2222',
        'contact_mailing_address' => 'New P.O. Box 77',
        'contact_related_links' => 'https://example.gov/alerts',
    ]);
    $changes = llama_place_report_contact_strip_unchanged_official($corrected, [], $official);
    $assert(count($changes) === 3 && $changes['contact_phone'] === '208-111-2222',
        'Actual Admin corrections were incorrectly stripped');
    $public = llama_place_report_public_contact_cards($official, [
        'contact' => [
            'phone' => $changes['contact_phone'],
            'mailing_address' => $changes['contact_mailing_address'],
            'related_links' => $changes['contact_related_links'],
        ],
    ]);
    $assert($public['items']['Phone Number']['value'] === '208-111-2222'
        && $public['items']['Official Address']['value'] === 'New P.O. Box 77',
        'Newer approved contact answers did not take public precedence');
    $assert(count($public['links']) === 1
        && $public['links'][0]['title'] === 'Alerts and Notices',
        'Edited related links still include obsolete official URLs or lose matching titles');

    $unchangedPublic = llama_place_report_public_contact_cards($official, []);
    $assert($unchangedPublic['items']['Phone Number']['value'] === $official['phone']
        && $unchangedPublic['items']['Website']['value'] === 'https://example.gov/forest'
        && count($unchangedPublic['links']) === 1
        && $unchangedPublic['links'][0]['url'] === 'https://example.gov/alerts',
        'Official homepage and named links must stay visible once each without a Scout correction');

    $recorded = llama_place_report_contact_editor_projection(
        ['contact_phone' => '208-111-2222'], $official
    );
    $assert($recorded['values']['contact_phone'] === '208-111-2222'
        && $recorded['sources']['contact_phone'] === 'Recorded Llama Scout answer',
        'Editor failed to reload an approved correction over official facts');

    $correctedWebsite = llama_place_report_public_contact_cards($official, [
        'contact' => ['website_url' => 'https://example.gov/updated'],
    ]);
    $assert(($correctedWebsite['items']['Website']['value'] ?? '') === 'https://example.gov/updated'
        && count($correctedWebsite['links']) === 1
        && $correctedWebsite['links'][0]['url'] === 'https://example.gov/alerts',
        'An outdated official homepage was still shown beside a corrected Website URL');

    $noHomepage = llama_place_report_official_contact_baselines([
        'links' => [['title' => 'Forest alerts', 'url' => 'https://example.gov/alerts']],
    ]);
    $assert($noHomepage['contact_website_url'] === '',
        'An unrelated official link must not be mistaken for the homepage');
    $assert(isset(llama_report_questions()['contact_mailing_address']),
        'Address correction must use the canonical question registry');
    $editorSource = file_get_contents(dirname(__DIR__) . '/app/admin-place-report.php');
    $assert(str_contains((string) $editorSource, 'llama_place_report_contact_strip_unchanged_official(')
        && str_contains((string) $editorSource, 'llama_place_report_current_place_answers('),
        'Admin contact loading/saving does not honor canonical current answers');
    $assert(str_contains((string) $editorSource, "'field_keys' => \$changedKeys"),
        'Admin audit should attribute only truly changed values');
});

$check('One owner-verified photo gallery editor for Places, Sites and Resources', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/photo-gallery-management.php';
    $rows = [
        ['id' => 12, 'alt_text' => 'Entrance'],
        ['id' => 13, 'alt_text' => 'Forest'],
    ];
    $raw = json_encode([
        'target' => 'place:place:42',
        'items' => [
            ['id' => 13, 'alt' => 'New hero'],
            ['id' => 12, 'alt' => 'Entrance'],
        ],
    ], JSON_THROW_ON_ERROR);
    $validated = llama_photo_gallery_validate_snapshot($raw, 'place:place:42', $rows);
    $assert($validated[0]['id'] === 13 && $validated[0]['alt'] === 'New hero',
        'Reordering the first image must be preserved as the new hero');
    $assert(llama_photo_gallery_validate_snapshot('', 'place:place:42', $rows) === null,
        'Untouched galleries must not write updates');
    foreach ([
        [str_replace('place:place:42', 'site:campsite_record:9', $raw), 'place:place:42'],
        [$raw, 'resource:resource:42'],
        [json_encode(['target' => 'place:place:42', 'items' => [
            ['id' => 12, 'alt' => 'Duplicate'],
            ['id' => 12, 'alt' => 'Duplicate'],
        ]], JSON_THROW_ON_ERROR), 'place:place:42'],
        [json_encode(['target' => 'place:place:42', 'items' => [
            ['id' => 12, 'alt' => 'Entrance'],
        ]], JSON_THROW_ON_ERROR), 'place:place:42'],
        [json_encode(['target' => 'place:place:42', 'items' => [
            ['id' => 12, 'alt' => 'Entrance'],
            ['id' => 14, 'alt' => 'Other gallery'],
        ]], JSON_THROW_ON_ERROR), 'place:place:42'],
    ] as [$bad, $owner]) {
        $rejected = false;
        try {
            llama_photo_gallery_validate_snapshot($bad, $owner, $rows);
        } catch (InvalidArgumentException $exception) {
            $rejected = true;
        }
        $assert($rejected, 'Photo editor accepted an invalid owner, stale list or duplicate image');
    }
    foreach ([
        'app/admin-place-report.php' => 'llama_photo_gallery_validate_snapshot(',
        'app/admin-resources.php' => 'llama_photo_gallery_validate_snapshot(',
        'app/admin-place-actions.php' => 'admin_place_report_photo_target_from_owner(',
        'js/admin/place-report-photos.js' => 'admin_photo_owner',
        'js/admin/resources.js' => 'LlamaPhotoGallery.mount(',
        'partials/resources/photo-uploader.php' => 'data-resource-photo-gallery',
        'admin/place.php' => 'js/photo-gallery-editor.js',
        'admin/_footer.php' => 'js/photo-gallery-editor.js',
    ] as $filename => $required) {
        $contents = file_get_contents(dirname(__DIR__) . '/' . $filename);
        $assert(is_string($contents) && str_contains($contents, $required),
            'Shared gallery missing from ' . $filename);
    }
    $resourcePage = file_get_contents(dirname(__DIR__) . '/admin/resources.php');
    $assert(is_string($resourcePage) && !str_contains($resourcePage, 'Make hero'),
        'Legacy Resource hero buttons must not duplicate the gallery editor');
});

$check('RIDB Site rules, exact times and reservation evidence reach normal answers', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/ridb-import.php';
    require_once dirname(__DIR__).'/app/ridb-canonical.php';
    require_once dirname(__DIR__).'/app/place-report/campsite-baseline.php';
    $attrs=array_map(static fn($row)=>['AttributeName'=>$row[0],'AttributeValue'=>$row[1]],[
        ['Pets Allowed','Yes'],['Campfires Allowed','No'],['Food Locker','Yes'],
        ['Food Storage Required','No'],['Check-in Time','2:30 PM'],['Check-out Time','11 AM'],
    ]);
    $p=llama_ridb_import_site_payload(['CampsiteName'=>'25'],$attrs);
    $site=$p['identity']+$p['facts']+['source_provider'=>'ridb',
        'features'=>array_map(static fn($f)=>$f+['source_provider'=>'Recreation.gov / RIDB'],$p['features'])];
    $site['features'][]=['feature_key'=>'ridb_reservable','feature_value'=>'Yes','source_provider'=>'Recreation.gov / RIDB'];
    $v=llama_place_report_campsite_imported_form_values($site);
    foreach (['pets_allowed'=>'1','campfire_allowed'=>'0','food_storage_required'=>'0',
        'amenity_bear_box'=>'1','check_in_begins'=>'14:30','checkout_ends'=>'11:00',
        'check_in_required'=>'1','check_out_required'=>'1','site_reservation_method'=>'reservable'] as $key=>$value) {
        $assert(($v[$key]??null)===$value,'Incorrect imported Site rule: '.$key);
    }
    $assert(!isset($v['reservation_required']),'Reservable does not mean required');
    $assert(llama_place_report_campsite_answers($site,['pets_allowed'=>'0'])['pets_allowed']==='0','Direct answer wins');
    $x=llama_ridb_site_answer_extract([['attrs'=>[['attribute_name'=>'Food Locker','attribute_value'=>'Yes']],
        'raw'=>['CampsiteReservable'=>false]]]);
    $assert(!isset($x['facts']['food_storage_required']) && $x['facts']['site_reservation_method']['value']==='not_reservable','Do not infer mandatory storage or FCFS');
    $x=llama_ridb_site_answer_extract([['attrs'=>[
        ['attribute_name'=>'Checkin Time','attribute_value'=>'2 PM'],
        ['attribute_name'=>'Check-in Time','attribute_value'=>'3 PM']],'raw'=>['CampsiteReservable'=>true]],
        ['raw'=>['CampsiteReservable'=>false]]]);
    $assert(isset($x['blocked']['check_in_begins'],$x['blocked']['site_reservation_method']) && !isset($x['facts']['check_in_required']),'Conflicting rules withheld');
    $assert(llama_ridb_exact_time('25:00')===null && llama_ridb_exact_time('12:75 PM')===null
        && llama_ridb_exact_time('12 AM')==='00:00' && llama_ridb_exact_time('12 PM')==='12:00'
        && llama_ridb_exact_time('0:00 AM')==='00:00' && llama_ridb_exact_time('00:30 AM')==='00:30'
        && llama_ridb_exact_time('6:00 PM')==='18:00' && llama_ridb_exact_time('0:00 PM')===null
        && llama_ridb_exact_time('18:00 AM')===null,'Exact clock parsing');
    $assert(llama_ridb_canonical_consistent_time([['value'=>'2 PM'],['value'=>'25:00']])===null,'Invalid Place source cannot be ignored');
    $assert(llama_ridb_site_consensus([['value'=>'Yes'],['value'=>'No']],'reservation')===null,'Conflicting booking flags held');
    $legacy=llama_place_report_campsite_imported_form_values(['source_provider'=>'ridb','checkin_time'=>'15:00:00']);
    $assert(($legacy['check_in_begins']??null)==='15:00','Existing stored clock recovered');
});

$check('RIDB environmental and accessibility facts retain source meaning without invented ratings', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/ridb-import.php';
    require_once dirname(__DIR__).'/app/place-report/campsite-baseline.php';
    require_once dirname(__DIR__).'/app/place-report/target-model.php';
    $make=static function(array $rows,array $raw=[]):array {
        $attrs=array_map(static fn($a)=>['AttributeName'=>$a[0],'AttributeValue'=>$a[1]],$rows);
        $p=llama_ridb_import_site_payload($raw+['CampsiteName'=>'25'],$attrs);
        return $p['identity']+$p['facts']+['source_provider'=>'ridb','source_external_id'=>'123','id'=>25,
            'features'=>array_map(static fn($f)=>$f+['source_provider'=>'Recreation.gov / RIDB'],$p['features'])];
    };
    $site=$make([['Shade','Full'],['Privacy','Yes'],['Quiet Area','Yes'],['Proximity to Water','Near'],
        ['Wheelchair Accessible','Yes'],['Step Free Access','No'],['Flat Walking Surface','Yes'],
        ['Outdoor Mobility Device Friendly','No'],['Accessible Toilet at Site','Yes'],
        ['Walking Distance from Vehicle','20 m']],['CampsiteAccessible'=>false]);
    $v=llama_place_report_campsite_imported_form_values($site);
    foreach (['environment_shade'=>'5','wheelchair_friendly'=>'1','step_free_access'=>'0','flat_walking_surface'=>'1',
        'mobility_device_friendly'=>'0','accessible_toilet'=>'1','walking_distance_from_vehicle'=>'50-100-ft',
        'site_accessible'=>'0'] as $key=>$value) {
        $assert(($v[$key]??null)===$value,'Incorrect imported environmental/accessibility fact: '.$key);
    }
    foreach (['daytime_privacy','nighttime_privacy','daytime_noise','nighttime_noise','site_lake_access','site_river_access','tree_cover'] as $key)
        $assert(!isset($v[$key]),'Do not infer '.$key);
    $resolved=llama_place_report_with_campsite_baseline(['direct'=>[]],$site);
    $assert(($resolved['provenance']['environment_shade']['imported']??false)===true,'Shade remains provider-attributed baseline, not a Scout rating');
    $assert(llama_place_report_campsite_answers($site,['environment_shade'=>'2'])['environment_shade']==='2','Direct Scout/Admin answer takes precedence');
    $v=llama_place_report_campsite_imported_form_values($make([['Shade','No'],['Accessibility','Yes'],['Hike In Distance to Site','75 ft']],['CampsiteAccessible'=>true]));
    $assert($v['environment_shade']==='0' && $v['site_accessible']==='1','Explicit no shade and official ADA preserved');
    $assert($v['wheelchair_friendly']==='1' && $v['step_free_access']==='1' && !isset($v['walking_distance_from_vehicle']), 'Accessible designation supplies defaults; hike distance is not vehicle distance');
    $v=llama_place_report_campsite_imported_form_values($make([['Shade','Full'],['Shade','None'],['Step Free Access','Yes'],['Step Free Access','No']]));
    $assert(!isset($v['environment_shade'],$v['step_free_access']),'Contradictory environmental attributes withheld');
    foreach (['Yes','Partial','Unknown','Some'] as $shade)
        $assert(!isset(llama_place_report_campsite_imported_form_values($make([['Shade',$shade]]))['environment_shade']),'Ambiguous shade not assigned a score');
    $legacy=llama_place_report_campsite_imported_form_values(['source_provider'=>'ridb','shade_source_value'=>'Full']);
    $assert(($legacy['environment_shade']??null)==='5','Existing stored shade recovered without reimport');
    $assert(llama_ridb_site_walking_distance('50-100 ft')===null && llama_ridb_site_walking_distance('75')===null
        && llama_ridb_site_walking_distance('0 ft')==='at-vehicle','Walking distances require an exact unit');
});

$check('RIDB raw attribute audit accounts for distinct cached evidence', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/ridb-answer-coverage.php';
    $records=['site:1'=>['ATTRIBUTES'=>[['AttributeName'=>'Picnic Table','AttributeValue'=>'Yes']]],'site:2'=>[],'site:3'=>[],'site:4'=>[]];
    $row=static fn($n,$v)=>['attribute_name'=>$n,'attribute_value'=>$v];
    $attrs=['site:1'=>[$row('Picnic Table','Yes'),$row('Picnic Table','Yes'),$row('Privacy','Yes'),$row('Unmapped Example','Something'),$row('Grill',''),$row('Accessible Picnic Table','Yes')],
        'site:2'=>[$row('Picnic Table','No')],'site:3'=>[$row('Grill','Yes')],'site:4'=>[$row('Grill','Yes')]];
    $report=llama_ridb_coverage_raw_summary($records,$attrs,['site:1'=>10],
        [10=>['amenity_picnic_table'=>'matched','accessible_picnic_table'=>'missing']],
        ['site:1'=>'current','site:2'=>'retired','site:3'=>'non_site']);
    $assert($report['total']===8 && array_sum($report['counts'])===8,'Each distinct attribute counted exactly once');
    foreach (['matched','recognized_not_compared','unmapped','empty','mixed','retired','non_site','identity_held'] as $status)
        $assert(($report['counts'][$status]??0)===1,'Expected audit outcome: '.$status);
});
 
$check('RIDB coverage verifies canonical answers rather than counting cached attributes', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/ridb-answer-coverage.php';
    $field=llama_report_question('amenity_picnic_table');
    $facts=['amenity_picnic_table'=>['value'=>'0']];
    $key='amenity_picnic_table';
    $compare=static fn($local,$override=[],$blocked=[])=>llama_ridb_coverage_compare($field,$facts,$blocked,$local,$override,$key);
    $assert($compare([$key=>false])==='matched','Explicit negative is an answer');
    $assert($compare([$key=>'0'])==='matched','Canonical boolean comparison');
    $assert($compare([$key=>'1'])==='different','Source differs from stored baseline');
    $assert($compare([])==='missing','Missing destination identified');
    $assert($compare([$key=>'invalid'])==='stored_invalid','Invalid stored answer identified');
    $assert($compare([$key=>'1'],[$key=>'1'])==='override_preserved','Manual override preserved');
    $assert($compare([],[],[$key=>true])==='source_held','Conflicting source held');
    $assert(llama_ridb_coverage_compare(null,$facts,[],[],[],$key)==='no_destination','Unregistered destination not counted as matched');
    $rating=null;
    foreach (llama_report_questions_for_scope('site',true) as $candidate) {
        if (($candidate['type']??'')==='rating') { $rating=$candidate;break; }
    }
    $assert(is_array($rating),'An approved rating question exists');
    $min=(string)llama_place_report_rating_min();
    $assert(llama_ridb_coverage_value($rating,$min)['state']==='answered','Minimum rating on the configured scale is a valid answer');
});

$check('RIDB capacity and hookups use exact source consensus and equipment permissions', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/ridb-import.php';
    require_once dirname(__DIR__).'/app/place-report/campsite-baseline.php';
    $make=static function(array $rows,string $type='STANDARD ELECTRIC'): array {
        $attrs=array_map(static fn($row)=>['AttributeName'=>$row[0],'AttributeValue'=>$row[1]],$rows);
        $payload=llama_ridb_import_site_payload(['CampsiteName'=>'25','CampsiteType'=>$type,'CampsiteAccessible'=>'false'],$attrs);
        $site=$payload['identity']+$payload['facts']+['source_provider'=>'ridb',
            'features'=>array_map(static fn($f)=>$f+['source_provider'=>'Recreation.gov / RIDB'],$payload['features'])];
        return [$payload,llama_place_report_campsite_imported_form_values($site),$site];
    };
    [$p,$v]=$make([['Electric Hookup','Yes'],['Electric Hookups','30/50 amp'],
        ['Water Hookup','No'],['Sewer Hookup','No'],['Max Num of People','6'],
        ['Maximum Number of People','6'],['Max Num of Vehicles','12'],['Site Width','14.5 ft'],
        ['Site Length','30-40 feet'],['Driveway Length','12 m']]);
    $assert($p['facts']['max_people']===6 && $v['vehicle_capacity']==='12','Exact capacity survives without cap');
    $assert($v['site_width_feet']==='14.5' && !isset($v['site_length_feet'],$v['parking_length_feet']),'Ranges and wrong units are not exact lengths');
    $assert($v['site_hookups_available']==='1' && $v['hookup_electric_service']==='30-50a'
        && $v['hookup_water']==='0' && $v['hookup_sewer']==='0','Electric presence and explicit amperage agree');
    $assert($v['site_accessible']==='0','String false does not designate accessible');
    [$p,$v]=$make([['Electric Hookup','No'],['Max Num of People','4'],['Maximum Number of People','6']]);
    $assert($p['facts']['max_people']===null && !isset($v['max_people'],$v['hookup_electric_service'],$v['site_hookups_available']),'Conflict must survive importer and baseline');
    [$p,$v]=$make([], 'STANDARD ELECTRIC');
    $assert($v['site_hookups_available']==='1' && $v['hookup_electric_service']==='unspecified' && !isset($v['hookup_water'],$v['hookup_sewer']),'Electric classification does not invent amps or other hookups');
    [$p,$v]=$make([], 'STANDARD NONELECTRIC');
    $assert($v['hookup_electric_service']==='none' && !isset($v['site_hookups_available']),'Nonelectric alone does not rule out water or sewer');
    [$p,$v]=$make([['Full Hookup','Yes']],'STANDARD');
    $assert($v['site_hookups_available']==='1' && $v['hookup_water']==='1' && $v['hookup_sewer']==='1' && $v['hookup_electric_service']==='unspecified','Full hookup does not invent amps');
    [$p,$v]=$make([['Sewer Hookup','Yes']],'STANDARD');
    $assert($v['site_hookups_available']==='1','Sewer-only evidence is still a hookup');
    $equipment=static fn($name)=>['feature_key'=>'permitted_equipment','feature_value'=>$name,'source_provider'=>'Recreation.gov / RIDB'];
    $site=['site_type'=>'group_site','features'=>[$equipment('Motorhome'),$equipment('Travel Trailer')]];
    $v=llama_place_report_campsite_imported_form_values($site);
    $assert($v['rv_suitable']==='1' && $v['site_allowed_setups']===['motorhome','travel_trailer'] && !isset($v['tent_camping_suitable'],$v['trailer_suitable']),'Equipment permissions are independent and positive only');
    $assert(llama_place_report_campsite_answers($site,['rv_suitable'=>'0'])['rv_suitable']==='0','Direct answer remains authoritative');
});

$check('RIDB equipment and hookup evidence reach the approved questionnaire together', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/ridb-import.php';
    require_once dirname(__DIR__).'/app/admin-place-sites.php';
    require_once dirname(__DIR__).'/app/place-report/target-model.php';
    require_once dirname(__DIR__).'/app/ridb-answer-coverage.php';
    $raw=['CampsiteName'=>'25','CampsiteType'=>'STANDARD ELECTRIC','PERMITTEDEQUIPMENT'=>array_map(
        static fn($name)=>['EquipmentName'=>$name,'MaxLength'=>25],
        ['Tent','Roof Top Tent','Car / SUV','Van','Truck Camper','RV/Motorhome','Travel Trailer','Fifth Wheel','Pop up','Travel Trailer'])];
    $attrs=[['AttributeName'=>'Electricity Hookup','AttributeValue'=>'Yes'],
        ['AttributeName'=>'Amperage','AttributeValue'=>'20 amp + 50 amps'],
        ['AttributeName'=>'Water Hookup','AttributeValue'=>'Yes'],
        ['AttributeName'=>'Sewer Hookup','AttributeValue'=>'No']];
    $payload=llama_ridb_import_site_payload($raw,$attrs);
    $site=$payload['identity']+$payload['facts']+['id'=>25,'source_provider'=>'Recreation.gov / RIDB',
        'features'=>array_map(static fn($f)=>$f+['source_provider'=>'Recreation.gov / RIDB','is_active'=>1],$payload['features'])];
    $answers=admin_place_campsite_imported_form_values($site);
    $public=llama_place_report_with_campsite_baseline(['direct'=>[]],$site);
    $setups=array_keys(llama_report_question('site_allowed_setups')['options']);
    $setups=array_values(array_diff($setups,['not_applicable']));sort($setups,SORT_STRING);
    $expected=['site_allowed_setups'=>$setups,'site_hookups_available'=>'1','hookup_electric_service'=>'20-50a',
        'hookup_water'=>'1','hookup_sewer'=>'0'];
    $cached=llama_ridb_site_answer_extract([['raw'=>$raw,'attrs'=>$attrs]]);
    foreach ($expected as $key=>$value) {
        $assert(($answers[$key]??null)===$value,'Admin missing '.$key);
        $assert(($public['values'][$key]??null)===$value,'Public model missing '.$key);
        $assert(llama_ridb_coverage_compare(llama_report_question($key),$cached['facts'],$cached['blocked'],$answers,[],$key)==='matched','Coverage differs '.$key);
    }
    $assert(llama_place_report_campsite_answers($site,['site_allowed_setups'=>['ground_tent']])['site_allowed_setups']===['ground_tent'],'Manual setup selection wins');
    $assert(llama_ridb_site_answer_value('electric','30amp / 50A')==='30-50a','Repeated unit notation');
    $assert(llama_ridb_site_answer_value('electric','20-30-50a')==='20-30-50a','Canonical service notation');
    $assert(llama_ridb_site_answer_value('electric','20 minutes from highway')===null,'Do not parse prose as electrical service');
    $none=llama_ridb_import_site_payload(['CampsiteType'=>'STANDARD'],[['AttributeName'=>'Hookups','AttributeValue'=>'No']]);
    $assert($none['identity']['hookup_status']==='none','Explicit no hookups establishes no utilities');
});

$check('RIDB length limits use distinct exact source measurements', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/place-report/campsite-baseline.php';
    $ridb='Recreation.gov / RIDB';
    $equipment=static fn (string $name,string $length):array=>[
        'feature_key'=>'permitted_equipment','feature_value'=>$name,
        'qualifier'=>'Maximum length: '.$length.' ft','source_provider'=>$ridb,'is_active'=>1];
    $site=['source_provider'=>$ridb,'max_vehicle_length_ft'=>'35.5','driveway_length_ft'=>60,'features'=>[
        $equipment('RV/Motorhome','30'),$equipment('Trailer','22'),
        $equipment('Fifth Wheel','25'),$equipment('RV','50'),
    ]];
    $expected=['max_combined_length_feet'=>'35.5','max_motorhome_length_feet'=>'30','max_trailer_length_feet'=>'22'];
    $assert(llama_place_report_campsite_length_values($site)===$expected,'Existing source facts project independently without rounding or driveway inference');
    $baseline=llama_place_report_campsite_imported_form_values($site);
    $assert(array_intersect_key($baseline,$expected)===$expected,'Imported baseline uses the three explicit limits');
    $fresh=$site;
    $fresh['features'][]=['feature_key'=>'max_vehicle_length','qualifier'=>'Max Vehicle Length','feature_value'=>'40 ft','source_provider'=>$ridb];
    $assert(llama_place_report_campsite_length_values($fresh)['max_combined_length_feet']==='40','Current source length takes precedence over the legacy summary');
    $fresh['features'][]=['feature_key'=>'max_vehicle_length','qualifier'=>'Max Vehicle Length','feature_value'=>'30-40 ft','source_provider'=>$ridb];
    $assert(!isset(llama_place_report_campsite_length_values($fresh)['max_combined_length_feet']),'Untranslatable current length does not revive a stale summary');
    $assert(llama_place_report_campsite_answers($site,['max_motorhome_length_feet'=>28])['max_motorhome_length_feet']===28,'Curated answer overrides import');
    $site['features'][]=$equipment('Motorhome','29');
    $assert(!isset(llama_place_report_campsite_length_values($site)['max_motorhome_length_feet']),'Conflicting motorhome evidence omitted');
    $assert(llama_place_report_campsite_length_values(['source_provider'=>'Llama Scout','max_vehicle_length_ft'=>35,'driveway_length_ft'=>40])===[],'Ambiguous non-RIDB raw value not reinterpreted');
    $assert(llama_place_report_campsite_length_values(['features'=>[$equipment('RV','50'),$equipment('Fifth Wheel','25'),$equipment('Pop up','18')]])===[],'Generic RV and specialized trailer equipment not treated as broad limits');
    $assert(llama_ridb_combined_length([['value'=>'35 ft'],['value'=>'35']])===35.0,'Identical source values accepted');
    $assert(llama_ridb_combined_length([['value'=>'35'],['value'=>'30']])===null,'Conflicting combined limits omitted');
    $assert(llama_ridb_length_feet('30 to 40 ft')===null && llama_ridb_length_feet('30 m')===null,'Ranges and incorrect units not parsed as exact feet');
    $assert(llama_place_report_campsite_length_values(['features'=>[['feature_key'=>'source_attribute','qualifier'=>'Max Trailer Length','feature_value'=>'23 ft','source_provider'=>$ridb]]])===['max_trailer_length_feet'=>'23'],'Existing retained explicit source attributes are recovered');
});

$check('Length inputs enforce two decimal places on the server', static function () use ($assert): void {
    $fields=llama_place_report_fields();
    foreach (['max_combined_length_feet','max_motorhome_length_feet','max_trailer_length_feet'] as $key) {
        foreach (['27'=>27,'27.5'=>27.5,'27.54'=>27.54,'0.01'=>0.01,'1000'=>1000] as $raw=>$expected) {
            $answer=llama_place_report_parse_answer($fields[$key],(string)$raw);
            $assert($answer['value']===$expected,'Valid length accepted: '.$key.' '.$raw);
        }
        foreach (['27.54321987654321','27.541','0','1000.01'] as $raw) {
            $rejected=false;
            try { llama_place_report_parse_answer($fields[$key],$raw); }
            catch (InvalidArgumentException $e) { $rejected=true; }
            $assert($rejected,'Invalid length rejected: '.$key.' '.$raw);
        }
    }
});

$check('Registry loaded', static function () use ($fields, $assert): void {
    $assert(count($fields) > 100, 'Expected canonical field inventory');
    $assert(isset($fields['daytime_noise'], $fields['nighttime_noise'], $fields['site_length_feet']), 'Missing core questions');
});
$check('Only approved questions appear in the shared catalog', static function () use ($fields, $assert): void {
    $catalog = llama_report_questions();
    $assert(isset($catalog['max_combined_length_feet'], $catalog['max_motorhome_length_feet'], $catalog['max_trailer_length_feet']), 'Three explicit length limits are required');
    $assert(isset($catalog['rv_suitable'], $catalog['tent_camping_suitable']),
        'Approved Site suitability questions are missing');
    $assert(!isset($catalog['max_vehicle_length_feet']) && !isset($catalog['max_rv_length_feet']), 'Ambiguous length questions are retired');
    $assert(!isset($catalog['trailer_suitable']), 'Unapproved trailer suitability is visible');
    foreach ($catalog as $key => $field) {
        $assert(!empty($field['approved_question']) && empty($field['derived']),
            "Non-approved question in catalog: $key");
    }
    foreach (llama_report_group_selected_questions($fields) as $group => $definition) {
        $assert($group !== 'additional_questions', 'Extra question group was returned');
        foreach ($definition['fields'] as $key => $_field) {
            $assert(isset($catalog[$key]), "Unapproved grouped question: $key");
        }
    }
});
$check('Reported Total Sites is a shared Place question', static function () use ($assert): void {
    $catalog = llama_report_questions();
    $field = $catalog['campsite_count'] ?? null;
    $assert(is_array($field), 'Reported Total Sites is missing from the canonical catalog');
    $assert(($field['label'] ?? '') === 'Reported Total Sites', 'Site count label is incorrect');
    $assert(($field['storage'] ?? '') === 'details.campsite_count', 'Site count storage was duplicated or changed');
    $assert(($field['type'] ?? '') === 'number', 'Reported Total Sites is not numeric');
    $assert(in_array('place', (array) ($field['report_scopes'] ?? []), true), 'Reported Total Sites is not Place-owned');
    $assert(!in_array('site', (array) ($field['report_scopes'] ?? []), true), 'Reported Total Sites leaked into individual Sites');
    $assert(($field['approved_report_page'] ?? '') === 'place', 'Reported Total Sites is missing from the Place page');
    $assert(($field['layout_section'] ?? '') === 'place' && ($field['layout_group'] ?? '') === 'information_location', 'Reported Total Sites is not routed to Place information');
    // Owner matrix row 8 supersedes the earlier all-type requirement.
    $assert(llama_place_report_question_applicable(['type' => 'day-use'], 'campsite_count'), 'Day-use must allow Reported Total Sites');
    $assert(!llama_place_report_question_applicable(['type' => 'truck-stop'], 'campsite_count'), 'Truck stop must not ask Reported Total Sites');
    $assert(array_slice((array) (llama_place_report_approved_question_groups()['basic'][1] ?? []), 0, 3) === ['type', 'name', 'campsite_count'], 'Reported Total Sites must remain after Place name');
    $assert(llama_place_report_approved_registry_issues() === [], 'Approved question inventory integrity failed');
});
$check('Place Contact and Links use the canonical Place report', static function () use ($assert, $assertNoAnswerDependencies): void {
    $catalog = llama_report_questions();
    $keys = [
        'contact_phone',
        'contact_email',
        'contact_website_url',
        'facility_map_url',
        'contact_reservations_url',
        'contact_related_links',
    ];
    $groups = llama_place_report_approved_question_groups();
    $basic = (array) $groups['basic'][1];

    foreach ($keys as $key) {
        $field = $catalog[$key] ?? null;
        $assert(is_array($field), 'Missing Place Contact question: ' . $key);
        $assert(($field['approved_question_group'] ?? '') === 'basic',
            'Contact question not in Basic: ' . $key);
        $assert(($field['approved_visibility'] ?? '') === 'public',
            'Contact question not public: ' . $key);
        $assert(($field['report_scopes'] ?? []) === ['place'],
            'Contact question is not Place-only: ' . $key);
        $assert(($field['layout_section'] ?? '') === 'place'
            && ($field['layout_group'] ?? '') === 'information_location',
            'Contact question uses a parallel layout: ' . $key);
        // The owner matrix now explicitly limits contact fields by Place type.
        // Exact type masks are tested in the Basic/Location/Amenities matrix
        // check below; contact fields must not acquire answer dependencies.
        $assertNoAnswerDependencies($field,
            'Contact question incorrectly depends on another answer: ' . $key);
        $assert(array_search($key, $basic, true) < array_search('description', $basic, true),
            'Contact question must precede Description: ' . $key);
        $assert(empty($field['counts_toward_completion']),
            'Optional contact question should not block completion: ' . $key);
    }

    $assert(($catalog['facility_map_url']['storage'] ?? '') === 'details.facility_map_url',
        'Existing facility map path was duplicated or migrated');
    $assert(($catalog['contact_website_url']['storage'] ?? '') === 'contact.website_url',
        'Contributed website must use the canonical V3 answer store');
    $assert(($catalog['contact_reservations_url']['storage'] ?? '') === 'contact.reservations_url',
        'Place reservations must not overwrite Site booking URLs');
    $assert(llama_place_report_approved_registry_issues() === [],
        'Approved Contact question inventory has validation issues');

    $email = llama_place_report_parse_answer($catalog['contact_email'], 'contact@example.com');
    $assert(($email['value'] ?? '') === 'contact@example.com', 'Valid contact email rejected');

    foreach ([
        ['contact_email', 'not-an-email'],
        ['contact_website_url', 'javascript:alert(1)'],
        ['contact_related_links', implode(chr(10), ['https://ok.example', 'javascript:alert(1)'])],
    ] as [$key, $value]) {
        $rejected = false;
        try {
            llama_place_report_parse_answer($catalog[$key], $value);
        } catch (InvalidArgumentException $exception) {
            $rejected = true;
        }
        $assert($rejected, 'Invalid contact value accepted: ' . $key);
    }
});

$check('Published fees use a single full-width card between activities and description', static function () use ($assert): void {
    $root = dirname(__DIR__);
    require_once $root . '/app/place-report/contact-links.php';
    $fees = "Nightly fee: $20\nExtra vehicle: $5";
    $display = llama_place_report_public_contact_cards(['fee_description' => $fees], []);
    $assert($display['items']['Published Fees']['value'] === $fees, 'Original published fee text remains available');
    $template = file_get_contents($root . '/partials/place-report/read-only.php');
    $assert(str_contains($template, "'activities',\n        'description',"), 'Activities precede description');
    $assert(str_contains($template, "unset(\$officialContact['Published Fees']);"), 'Fees removed from the paired contact cards');
    $assert(str_contains($template, "\$key === 'description' && !empty(\$publishedFees['value'])"), 'Fees inserted before description only when present');
    $assert(str_contains($template, 'scout-report-item-wide scout-report-long-text" data-published-fees'), 'Fees span the full grid and use readable long-text styling');
    $assert(substr_count($template, 'data-published-fees') === 1, 'Only one published fee card is rendered');
});

$check('Official contact is preserved while approved overrides take precedence and links deduplicate', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/place-report/contact-links.php';
    $display = llama_place_report_public_contact_cards([
        'phone' => '(407) 555-0100',
        'email' => '',
        'reservation_url' => 'https://official.example/book',
        'links' => [
            ['url' => 'https://operator.example', 'title' => 'Operator website'],
        ],
    ], [
        'contact' => [
            'phone' => '(407) 555-0900',
            'email' => 'hello@camp.example',
            'website_url' => 'https://operator.example',
            'reservations_url' => 'https://community.example/book',
            'related_links' => implode(chr(10), [
                'https://operator.example',
                'https://rules.example',
                'javascript:alert(1)',
            ]),
        ],
        'details' => ['facility_map_url' => 'https://maps.example/map.pdf'],
    ]);
    $assert(($display['items']['Phone Number']['value'] ?? '') === '(407) 555-0900',
        'Approved phone correction did not take precedence over imported phone');
    $assert(($display['items']['Email Address']['value'] ?? '') === 'hello@camp.example',
        'Missing official email did not fall back to approved report');
    $assert(($display['items']['Reservations']['value'] ?? '') === 'https://community.example/book',
        'Approved reservation correction did not take precedence over imported URL');
    $assert(($display['items']['Official Map']['value'] ?? '') === 'https://maps.example/map.pdf',
        'Existing facility map not shown as contact link');
    $assert(count($display['links']) === 1
        && ($display['links'][0]['url'] ?? '') === 'https://rules.example',
        'Duplicate or unsafe related link leaked into the public projection');

    $fallback = llama_place_report_public_contact_cards([], [
        'contact' => [
            'phone' => '555-123-4567',
            'reservations_url' => 'https://community.example/book',
        ],
    ]);
    $assert(($fallback['items']['Phone Number']['value'] ?? '') === '555-123-4567',
        'Approved community phone was not used as fallback');
    $assert(($fallback['items']['Reservations']['value'] ?? '') === 'https://community.example/book',
        'Approved community reservations URL was not used as fallback');
});

$check('Site accommodation and guest setups use one scoped canonical catalog', static function () use ($assert): void {
    $catalog = llama_report_questions();
    $site = llama_report_questions_for_scope('site');
    $place = llama_report_questions_for_scope('place');
    $area = llama_report_questions_for_scope('area');
    $published = llama_report_public_question_groups();
    $siteInfo = (array) ($published['site_info'][1] ?? []);

    foreach (['site_accommodation_type', 'site_allowed_setups'] as $key) {
        $field = $catalog[$key] ?? null;
        $assert(is_array($field), 'Accommodation question not registered: ' . $key);
        $assert(isset($site[$key]) && !isset($place[$key]) && !isset($area[$key]),
            'Accommodation question is not Site-only: ' . $key);
        $assert(($field['report_scope_group'] ?? '') === 'site'
            && ($field['report_scopes'] ?? []) === ['site'],
            'Accommodation ownership disagrees with the canonical scope engine: ' . $key);
        $assert(($field['approved_question_group'] ?? '') === 'site_info'
            && ($field['approved_report_page'] ?? '') === 'site',
            'Accommodation is missing from the Site Info page: ' . $key);
        $assert(($field['layout_section'] ?? '') === 'site'
            && ($field['layout_group'] ?? '') === 'selection_type',
            'Accommodation form uses an alternate layout: ' . $key);
        $assert(($field['approved_visibility'] ?? '') === 'public',
            'Accommodation question is not available on authorized public Site reports: ' . $key);
        $assert(($field['applicable_if'] ?? []) === [],
            'Accommodation is incorrectly tied to Place Type or another parent: ' . $key);
        $assert(!empty($field['scoped_only_storage'])
            && llama_place_report_storage_definition($field) === null,
            'Accommodation requires a duplicate legacy SQL column: ' . $key);
        $assert(empty($field['counts_toward_completion']),
            'Optional accommodation question changed the completion denominator: ' . $key);
        $assert(count(array_keys($siteInfo, $key, true)) === 1,
            'Public Site Info must contain the accommodation exactly once: ' . $key);
    }
    $assert(($catalog['site_accommodation_type']['type'] ?? '') === 'select',
        'Accommodation type must be a single choice');
    $assert(($catalog['site_allowed_setups']['type'] ?? '') === 'multiselect',
        'Allowed camping setups must be multiple choice');
    $assert(array_search('site_accommodation_type', $siteInfo, true)
        < array_search('site_allowed_setups', $siteInfo, true),
        'Accommodation Type must precede Allowed Camping Setups');
    $assert(($catalog['site_type_of_use']['storage'] ?? '') === 'details.site_type_of_use',
        'Existing RIDB Type of Use storage was changed');
    $assert(($catalog['site_reservation_method']['storage'] ?? '') === 'details.site_reservation_method',
        'Existing Site booking method storage was changed');
    $assert(llama_place_report_approved_registry_issues() === [],
        'Approved PDF registry was inadvertently changed');
});

$check('Mixed accommodation answers preserve Unknown and explicit guest permissions', static function () use ($assert): void {
    $type = llama_report_question('site_accommodation_type');
    $setups = llama_report_question('site_allowed_setups');
    $assert(is_array($type) && is_array($setups), 'Missing new canonical Site questions');

    foreach (['rv_space', 'tent_campsite', 'cabin', 'yurt', 'glamping_tent', 'tiny_home',
        'treehouse', 'vehicle_van_space', 'mixed_campsite'] as $kind) {
        $parsed = llama_place_report_parse_answer($type, $kind);
        $assert(($parsed['state'] ?? '') === 'answered' && ($parsed['value'] ?? '') === $kind,
            'Accommodation option failed validation: ' . $kind);
    }
    $rvAndVan = llama_place_report_parse_answer($setups, ['campervan', 'motorhome', 'ground_tent']);
    $assert(($rvAndVan['state'] ?? '') === 'answered'
        && ($rvAndVan['value'] ?? []) === ['campervan', 'motorhome', 'ground_tent'],
        'Mixed RV/van/tent permissions lost their distinct answers');
    $providedLodging = llama_place_report_parse_answer($setups, ['not_applicable']);
    $assert(($providedLodging['value'] ?? []) === ['not_applicable'],
        'Provided lodging cannot explicitly rule out guest camping setups');
    $empty = llama_place_report_parse_answer($setups, []);
    $assert(($empty['state'] ?? '') === 'answered' && ($empty['value'] ?? null) === [],
        'An explicit empty setup list must remain distinguishable from unanswered');
    $unknown = llama_place_report_parse_answer($setups, llama_place_report_unknown_token());
    $assert(($unknown['state'] ?? '') === 'unknown',
        'Unknown is not preserved for allowed camping setups');
    $unanswered = llama_place_report_parse_answer($setups, null);
    $assert(($unanswered['state'] ?? '') === 'unanswered',
        'Unanswered is incorrectly interpreted as Not applicable');

    foreach ([
        [$type, 'RV ONLY'],
        [$type, 'not-a-site-type'],
        [$setups, ['unrecognized-rig']],
        [$setups, ['not_applicable', 'campervan']],
    ] as [$field, $value]) {
        $rejected = false;
        try {
            llama_place_report_parse_answer($field, $value);
        } catch (InvalidArgumentException $exception) {
            $rejected = true;
        }
        $assert($rejected, 'Invalid Site classification was accepted');
    }

    // Imported RIDB raw/normalized types remain baseline facts. No cabin
    // classification should be invented from a broad RV/tent source label.
    require_once dirname(__DIR__) . '/app/place-report/campsite-baseline.php';
    $source = [
        'site_type' => 'rv_site',
        'raw_site_type' => 'RV ONLY',
        'site_code' => 'RV 7',
    ];
    $rawValues = llama_place_report_campsite_answers($source);
    $assert(!array_key_exists('site_accommodation_type', $rawValues)
        && !array_key_exists('site_allowed_setups', $rawValues),
        'Imported RV Site silently acquired unverified accommodation answers');
    $overridden = llama_place_report_campsite_answers($source, [
        'site_accommodation_type' => 'cabin',
    ]);
    $assert(($overridden['site_accommodation_type'] ?? '') === 'cabin',
        'Explicit Site accommodation observation was not preserved');
});

$check('Normal reviewed applicability is active', static function () use ($assert): void {
    $assert(!llama_place_report_full_inventory_review_enabled(),
        'Temporary inventory review bypass is still enabled');

    $catalog = llama_report_questions();
    foreach (['heat_season_risk', 'tornado_risk', 'amenity_river_access', 'amenity_lake_access',
        'amenity_campground_host', 'site_hookups_available', 'hookup_electric_service'] as $key) {
        $assert(isset($catalog[$key]), 'Missing approved question after review mode: ' . $key);
    }

    $assert(($catalog['hookup_electric_service']['applicable_if'][0] ?? []) === [
        'field' => 'site_hookups_available',
        'operator' => 'equals',
        'value' => '1',
    ], 'Electrical Service dependency is not active');

    $assert(($catalog['tent_pad_width_feet']['applicable_if'][0] ?? []) === [
        'field' => 'tent_pad',
        'operator' => 'equals',
        'value' => '1',
    ], 'Tent Pad Width dependency is not active');

    // Preserve the approved type restriction across the three length limits.
    foreach (['max_combined_length_feet','max_motorhome_length_feet','max_trailer_length_feet'] as $key) {
        $assert(($catalog[$key]['applicable_if'] ?? []) === [[
            'field' => 'type',
            'operator' => 'in',
            'value' => array_values(array_diff(array_keys(llama_place_report_place_types()), ['dispersed-camping'])),
        ]], 'Length limit should have only the approved type restriction: '.$key);
    }

    $groups = llama_place_report_approved_question_groups();
    $seasonal = (array) $groups['seasonal_access'][1];
    $expectedSeasonal = [
        'best_months',
        'seasonal_closure',
        'season_begins',
        'season_ends',
        'heat_season_risk',
        'hurricane_risk',
        'monsoon_risk',
        'tornado_risk',
        'mud_season_risk',
        'snow_risk',
        'approach_winter_maintenance',
        'approach_snow_chains',
    ];
    $assert($seasonal === $expectedSeasonal,
        'Seasonal Access order does not match the reviewed inventory');

    $seasonFields = llama_report_questions();
    $assert(($seasonFields['best_months']['label'] ?? '') === 'Best Seasons',
        'Best Months was not renamed to Best Seasons');
    $assert(($seasonFields['season_begins']['label'] ?? '') === 'Closure Ends',
        'Season Begins was not renamed to Closure Ends');
    $assert(($seasonFields['season_ends']['label'] ?? '') === 'Closure Begins',
        'Season Ends was not renamed to Closure Begins');
    $assert(($seasonFields['monsoon_risk']['label'] ?? '') === 'Monsoon Season Risk',
        'Monsoon Risk was not renamed');
    $assert(($seasonFields['approach_winter_maintenance']['options'] ?? []) === [
        'not_applicable' => 'Not Applicable',
        'occasional' => 'Occasionally Plowed',
        'regular' => 'Frequently Plowed',
        'none' => 'Not Maintained',
    ], 'Winter Road Maintenance answers do not match the reviewed set');
    $assert(($seasonFields['approach_snow_chains']['options'] ?? []) === [
        'not_applicable' => 'Not Applicable',
        'no' => 'No',
        'conditional' => 'Recommended',
        'required' => 'Required',
    ], 'Snow Chains answers do not match the reviewed set');
    $setting = (array) $groups['setting'][1];
    $expectedSetting = [
        'landscape_primary',
        'environment_water_nearby',
        'landscape_details',
        'landscape_views',
        'environment_wildlife_activity',
        'critter_activity',
        'environment_bug_nuisance',
        'environment_open_sky',
        'environment_sun_exposure',
        'environment_shade',
        'tree_cover',
        'environment_notes',
    ];
    $assert($setting === $expectedSetting,
        'Setting and Environment order does not match the reviewed inventory');

    $settingFields = llama_report_questions();
    $expectedSettingLabels = [
        'landscape_primary' => 'Primary Setting',
        'environment_water_nearby' => 'Water Nearby',
        'landscape_details' => 'Setting Details',
        'landscape_views' => 'Views',
        'environment_wildlife_activity' => 'Wildlife Activity',
        'critter_activity' => 'Critter Activity',
        'environment_bug_nuisance' => 'Bug Nuisance',
        'environment_open_sky' => 'Open Sky',
        'environment_sun_exposure' => 'Sun Exposure',
        'environment_shade' => 'Environmental Shade',
        'tree_cover' => 'Tree Cover',
        'environment_notes' => 'Environmental Notes',
    ];
    foreach ($expectedSettingLabels as $key => $label) {
        $assert(($settingFields[$key]['label'] ?? '') === $label,
            'Unexpected Setting and Environment label for ' . $key);
    }
    foreach ([
        'environment_wildlife_activity',
        'critter_activity',
        'environment_bug_nuisance',
        'environment_open_sky',
        'environment_sun_exposure',
        'environment_shade',
        'tree_cover',
    ] as $key) {
        $assert(($settingFields[$key]['type'] ?? '') === 'rating',
            $key . ' must use the 1-5 rating scale');
    }
    $assert(!isset($settingFields['environment_wildlife']),
        'Historical Wildlife Common Yes/No question is still approved');
    $assert(!isset($settingFields['environment_bugs']),
        'Historical Bugs Significant Yes/No question is still approved');
    $assert(isset($settingFields['environment_notes']),
        'Environmental Notes is missing from Setting and Environment');

    $roadFields = llama_report_questions();
    $roadTypeOptions = (array) ($roadFields['approach_road_type']['options'] ?? []);
    $assert(($roadTypeOptions['tribal'] ?? '') === 'Native/Tribal road',
        'Access Road Type is missing Native/Tribal road');

    $hazardField = $roadFields['approach_road_hazards'] ?? [];
    $expectedHazards = [
        'approach_deep_ruts' => 'Deep ruts',
        'rocks' => 'Rocks',
        'washboards' => 'Washboards',
        'potholes' => 'Potholes',
        'mud_risk' => 'Mud',
        'sand_depth' => 'Sand',
        'steep_grades' => 'Steep grades',
        'drop_off_exposure' => 'Drop-offs',
        'water_crossings' => 'Water crossings',
        'downed_tree_risk' => 'Downed Tree Risk',
        'none' => 'None',
        'unknown' => 'Unknown',
    ];
    $assert(($hazardField['options'] ?? []) === $expectedHazards,
        'Road Hazards Present pill order or wording does not match the reviewed set');
    $assert(empty($hazardField['allow_unknown']),
        'Road Hazards Present must use only the Unknown pill, not the extra Unknown checkbox');

    $assert(!isset($roadFields['water_crossings']),
        'Duplicate Water Crossings follow-up question is still approved');
    $assert(!isset($roadFields['downed_tree_risk']),
        'Duplicate Downed Tree Risk follow-up question is still approved');
    foreach ([
        'approach_deep_ruts'=>'approach_deep_ruts', 'rocks'=>'rocks',
        'washboards'=>'washboards', 'potholes'=>'potholes', 'mud_risk'=>'mud_risk',
        'sand_depth'=>'sand_depth', 'steep_grades'=>'steep_grades',
        'drop_off_exposure'=>'drop_off_exposure', 'water_crossing_depth'=>'water_crossings',
        'downed_tree_severity'=>'downed_tree_risk',
    ] as $key=>$pill) {
        $field = $roadFields[$key] ?? [];
        $assert(($field['type'] ?? '') === 'rating', $key . ' must use a 1–5 rating');
        $assert(in_array('place', $field['report_scopes'] ?? [], true), $key . ' must belong to Place');
        $input = ['type'=>'developed-campground', 'approach_road_hazards'=>[$pill]];
        $assert(llama_place_report_question_applicable($input, $key), $key . ' must appear when its pill is selected');
        foreach ([['none'], ['unknown'], []] as $selection) {
            $input['approach_road_hazards'] = $selection;
            $assert(!llama_place_report_question_applicable($input, $key), $key . ' must hide without its pill');
        }
        foreach (['1','5'] as $rating) {
            $assert(llama_place_report_parse_answer($field, $rating)['value'] === (int) $rating, $key . ' rating must parse');
        }
    }


    $assert(($roadFields['approach_fee_required']['label'] ?? '') === 'Road access/Parking fee?',
        'Road access/Parking fee question label does not match');
    $assert(($roadFields['approach_road_fee']['label'] ?? '') === 'Road access/Parking fee ($)',
        'Road access/Parking fee amount label does not match');

    $amenities = (array) $groups['amenities'][1];
    $pier = array_search('amenity_fishing_pier', $amenities, true);
    $assert($amenities[$pier - 2] === 'amenity_river_access'
        && $amenities[$pier - 1] === 'amenity_lake_access',
        'River/Lake Access must appear immediately before Fishing Pier');
});

$check('Getting There parent-child rules are declared beneath inventory review', static function () use ($assert): void {
    $makeCapture = static function (array &$captured): callable {
        return static function (
            string $key,
            string $label,
            string $section,
            string $type,
            string $storage,
            array $extra = []
        ) use (&$captured): void {
            $captured[$key] = array_merge([
                'key' => $key,
                'label' => $label,
                'section' => $section,
                'type' => $type,
                'storage' => $storage,
                'applicable_if' => [],
            ], $extra);
        };
    };

    $road = [];
    llama_place_report_add_road_restriction_questions($makeCapture($road));
    $assert(($road['approach_road_fee']['applicable_if'][0] ?? []) === [
        'field' => 'approach_fee_required',
        'operator' => 'equals',
        'value' => '1',
    ], 'Road access/Parking fee amount is not a child of the fee question');
    $assert(($road['approach_gate_access_type']['applicable_if'][0] ?? []) === [
        'field' => 'approach_gate_present',
        'operator' => 'equals',
        'value' => '1',
    ], 'Approach gate type is not a child of Road gated?');
    $assert(($road['approach_gate_access_type']['options']['seasonally_closed'] ?? '') === 'Seasonally Closed',
        'Approach gate type is missing the seasonal closure option');
    foreach (['approach_gate_opens', 'approach_gate_closes'] as $key) {
        $assert(($road[$key]['applicable_if'][0] ?? []) === [
            'field' => 'approach_gate_access_type',
            'operator' => 'equals',
            'value' => 'scheduled',
        ], $key . ' is not a child of scheduled gate access');
    }

    $seasonRaw = [];
    $seasonAdd = $makeCapture($seasonRaw);
    llama_place_report_add_season_fields($seasonRaw, $seasonAdd);
    foreach (['season_begins', 'season_ends'] as $key) {
        $assert(($seasonRaw[$key]['applicable_if'][0] ?? []) === [
            'field' => 'seasonal_closure',
            'operator' => 'equals',
            'value' => '1',
        ], $key . ' is not a child of Seasonal Closure');
    }

    $hazards = [];
    foreach ([
        'approach_deep_ruts',
        'rocks',
        'washboards',
        'mud_risk',
        'steep_grades',
        'drop_off_exposure',
    ] as $key) {
        $hazards[$key] = ['applicable_if' => []];
    }
    llama_place_report_apply_road_hazard_dependencies($hazards);
    foreach (array_keys($hazards) as $key) {
        $assert(($hazards[$key]['applicable_if'][0]['field'] ?? '') === 'approach_road_hazards',
            $key . ' is not a child of Road Hazards Present');
        $assert(($hazards[$key]['applicable_if'][0]['value'] ?? []) === [$key],
            $key . ' does not use its matching Road Hazards Present pill');
    }

    $operating = [];
    llama_place_report_add_operating_fields($makeCapture($operating));
    $assert(($operating['place_gate_access_type']['applicable_if'][0]['field'] ?? '') === 'place_entrance_gate',
        'Place Gate Access Type is not a child of Place Gated');
    foreach (['place_gate_opening_time', 'place_gate_closing_time'] as $key) {
        $conditions = (array) ($operating[$key]['applicable_if'] ?? []);
        $assert(count($conditions) === 2
            && ($conditions[0]['field'] ?? '') === 'place_entrance_gate'
            && ($conditions[1]['field'] ?? '') === 'place_gate_access_type'
            && ($conditions[1]['value'] ?? '') === 'scheduled',
            $key . ' is not restricted to a scheduled Place gate');
    }
});

$check('Getting There cleanup keeps only supported active questions', static function () use ($assert): void {
    $fields = llama_place_report_fields();
    foreach ([
        'approach_width_restricted',
        'approach_narrowest_width_feet',
        'road_overall_difficulty',
        'road_stress',
        'access_summary',
        'approach_restriction_details',
        'approach_access_info_url',
        'approach_year_round',
        'approach_seasonal_closure',
        'approach_closure_month',
        'approach_closure_day',
        'approach_reopening_month',
        'approach_reopening_day',
        'approach_seasonal_restrictions',
        'approach_road_conditions_url',
    ] as $key) {
        $assert(!isset($fields[$key]), 'Retired Getting There question is still active: ' . $key);
    }

    $groups = llama_place_report_approved_question_groups();
    $gateKeys = [
        'approach_gate_present',
        'approach_gate_access_type',
        'approach_gate_opens',
        'approach_gate_closes',
    ];
    $assert(!isset($groups['gate_access'])
        && !in_array('gate_access', llama_place_report_approved_pages()['place']['groups'], true),
        'Standalone Gate Access must be removed from the shared questionnaire and public report.');
    $assert(array_slice($groups['vehicle_access'][1], -4) === $gateKeys,
        'Road gate parent, type, and hours must be last in Vehicle Access.');
    foreach ($gateKeys as $key) {
        $assert(($fields[$key]['layout_section'] ?? '') === 'getting_there'
            && ($fields[$key]['layout_group'] ?? '') === 'vehicle_access'
            && ($fields[$key]['approved_question_group'] ?? '') === 'vehicle_access',
            'Road gate question must use Vehicle Access in every interface: ' . $key);
    }
    $vehicleKeys = array_keys(array_filter($fields,
        static fn(array $field): bool => ($field['layout_section'] ?? '') === 'getting_there'
            && ($field['layout_group'] ?? '') === 'vehicle_access'));
    $assert(array_slice($vehicleKeys, -4) === $gateKeys,
        'Shared editable field order must place the gate questions last.');
    $assert(array_slice(array_keys(llama_place_report_group_eligible_questions($fields)['vehicle_access']['fields']), -4) === $gateKeys,
        'Public and approved questionnaire order must place the gate questions last.');

    foreach ([
        'place_entrance_gate',
        'place_gate_access_type',
        'place_gate_opening_time',
        'place_gate_closing_time',
    ] as $key) {
        $assert(in_array($key, (array) $groups['operating'][1], true),
            'Operating Hours is missing moved Place gate question: ' . $key);
    }

    $layouts = llama_place_report_layout_groups();
    $assert(($layouts['place']['nearest_services'] ?? '') === 'Nearest Services',
        'Nearest Services is not its own Place category');
});

$check('Place Fees and Reservations dependencies match owner review', static function () use ($assert): void {
    $raw = [];
    $add = static function (
        string $key,
        string $label,
        string $section,
        string $type,
        string $storage,
        array $extra = []
    ) use (&$raw): void {
        $raw[$key] = array_merge([
            'key' => $key,
            'label' => $label,
            'section' => $section,
            'type' => $type,
            'storage' => $storage,
            'applicable_if' => [],
        ], $extra);
    };
    llama_place_report_add_rules_service_fields($add, ['0' => 'On site']);

    foreach ([
        'reservation_fee' => 'reservation_required',
        'membership_url' => 'membership_required',
        'membership_fee' => 'membership_required',
        'check_in_begins' => 'check_in_required',
        'checkout_ends' => 'check_out_required',
        'parking_entrance_fee' => 'parking_entrance_required',
    ] as $child => $parent) {
        $assert(($raw[$child]['applicable_if'][0] ?? []) === [
            'field' => $parent,
            'operator' => 'equals',
            'value' => '1',
        ], $child . ' is not a Yes-child of ' . $parent);
    }

    $discounts = $raw['discounts_available'] ?? [];
    $assert(($discounts['type'] ?? '') === 'multiselect',
        'Discounts Available is not a pill multiselect');
    $assert(($discounts['exclusive_options'] ?? []) === ['none', 'unknown'],
        'Discounts Available None/Unknown pills are not exclusive');
    $assert(($discounts['options'] ?? []) === [
        'senior' => 'Senior',
        'military_veteran' => 'Military/Veteran',
        'disability_access' => 'Disability/Access',
        'interagency_pass' => 'Interagency Pass',
        'annual_pass' => 'Annual Pass',
        'resident_local' => 'Resident/Local',
        'membership' => 'Membership',
        'first_responder' => 'First Responder',
        'other' => 'Other',
        'none' => 'None',
        'unknown' => 'Unknown',
    ], 'Discounts Available pill inventory changed unexpectedly');
});

$check('Stay Limit follows Overnight stay permitted and Place accessibility is retired', static function () use ($assert): void {
    $groups = llama_place_report_approved_question_groups();
    $assert(array_slice($groups['rules_public'][1], 0, 2) === ['overnight_camping_allowed', 'stay_limit_days'],
        'Stay Limit must immediately follow Overnight stay permitted');
    $assert(!in_array('stay_limit_days', (array) $groups['basic'][1], true),
        'Stay Limit is still in Basic Place info');
    $assert(!in_array('stay_limit_days', (array) $groups['fees'][1], true),
        'Stay Limit is still in Fees and Reservations');

    $layouts = llama_place_report_layout_groups();
    $assert(!isset($layouts['place']['place_accessibility']),
        'Place-level Accessibility layout group still exists');

    $fields = llama_place_report_fields();
    foreach ([
        'place_accessible',
        'shared_accessible_facilities',
        'shared_accessible_facility_types',
        'amenity_accessible_showers',
    ] as $key) {
        $assert(!isset($fields[$key]),
            'Retired Place accessibility question is still active: ' . $key);
    }

    $assert(isset($fields['amenity_accessible_restrooms'], $fields['accessibility_notes']),
        'Restroom accessibility and Site accessibility notes must remain available');
    $assert(($fields['amenity_accessible_restrooms']['report_scope_group'] ?? '') === 'place'
        && !isset(llama_report_questions()['accessible_toilet']),
        'Accessible restrooms must be Place-owned without reviving the old Site question');
    $assert(($fields['accessibility_notes']['report_scope_group'] ?? '') === 'site',
        'Accessibility Notes is not Site-only');
});

$check('Camping and Overnight Stays keeps only approved independent questions', static function () use ($assert, $assertNoAnswerDependencies): void {
    $fields = llama_place_report_fields();
    foreach ([
        'tent_camping_allowed',
        'rv_camping_allowed',
        'car_truck_camping',
        'overnight_restrictions',
        'camping_conditional_details',
        'overnight_vehicle_tent_permit_url',
    ] as $key) {
        $assert(!isset($fields[$key]),
            'Retired overnight question is still active: ' . $key);
    }

    foreach ([
        'overnight_camping_allowed',
        'dispersed_camping_allowed',
        'designated_sites_only',
    ] as $key) {
        $assert(isset($fields[$key]),
            'Approved overnight question is missing: ' . $key);
        $assertNoAnswerDependencies(
            $fields[$key],
            'Approved overnight question gained an answer dependency: ' . $key
        );
    }
});

$check('Rules and Restrictions parent-child rules match owner review', static function () use ($assert): void {
    $raw = [];
    $add = static function (
        string $key,
        string $label,
        string $section,
        string $type,
        string $storage,
        array $extra = []
    ) use (&$raw): void {
        $raw[$key] = array_merge([
            'key' => $key,
            'label' => $label,
            'section' => $section,
            'type' => $type,
            'storage' => $storage,
            'applicable_if' => [],
        ], $extra);
    };

    llama_place_report_add_rules_service_fields($add, ['0' => 'On site']);
    llama_place_report_add_flow_condition_fields($raw, $add);
    llama_place_report_add_permission_fields($raw, $add);
    llama_place_report_add_place_rules_fields($add);

    llama_place_report_apply_flow_conditions($raw);
    llama_place_report_apply_place_rules_metadata($raw);

    $assert(($raw['dogs_required_to_be_leashed']['applicable_if'][0] ?? []) === [
        'field' => 'pets_allowed',
        'operator' => 'equals',
        'value' => '1',
    ], 'Leash Required is not a child of Pets Allowed');

    $equals = static fn (string $field, string $value): array => [
        'field' => $field,
        'operator' => 'equals',
        'value' => $value,
    ];

    $assert(($raw['generator_prohibited']['applicable_if'] ?? []) === [
        $equals('generator_restrictions', '1'),
    ], 'Generators Prohibited is not a child of Generator Restrictions');

    foreach (['generator_quiet_hours', 'generator_run_restrictions'] as $key) {
        $assert(($raw[$key]['applicable_if'] ?? []) === [
            $equals('generator_restrictions', '1'),
            $equals('generator_prohibited', '0'),
        ], $key . ' does not require restrictions Yes and prohibited No');
    }

    foreach (['generator_quiet_hours_begin', 'generator_quiet_hours_end'] as $key) {
        $assert(($raw[$key]['applicable_if'] ?? []) === [
            $equals('generator_restrictions', '1'),
            $equals('generator_prohibited', '0'),
            $equals('generator_quiet_hours', '1'),
        ], $key . ' is not a child of Generator Quiet Hours');
    }

    $assert(($raw['generator_max_run_hours']['applicable_if'] ?? []) === [
        $equals('generator_restrictions', '1'),
        $equals('generator_prohibited', '0'),
        $equals('generator_run_restrictions', '1'),
    ], 'Run-Time Hours is not a child of Run-Time Restrictions');

    $assert(($raw['generator_restriction_details']['applicable_if'] ?? []) === [
        $equals('generator_restrictions', '1'),
    ], 'Restriction Details is not a child of Generator Restrictions');

    foreach (['place_quiet_hours_begin', 'place_quiet_hours_end'] as $key) {
        $assert(($raw[$key]['applicable_if'][0] ?? []) === [
            'field' => 'place_quiet_hours',
            'operator' => 'equals',
            'value' => '1',
        ], $key . ' is not a child of Quiet Hours');
    }

    $permitRules = (array) ($raw['fire_activity_permit_url']['applicable_if'][0]['rules'] ?? []);
    $permitParents = [];
    foreach ($permitRules as $rule) {
        $permitParents[(string) ($rule['field'] ?? '')] = $rule;
    }
    foreach ([
        'campfire_allowed',
        'collecting_firewood',
        'place_charcoal_grills_allowed',
        'place_propane_fire_pits_allowed',
        'drone_use_legal',
        'target_shooting_allowed',
    ] as $key) {
        $assert(($permitParents[$key]['operator'] ?? '') === 'equals'
            && ($permitParents[$key]['value'] ?? '') === '2',
            'Fire / Activity Permit URL is not tied to Permit Required for ' . $key);
    }

    $assert(($raw['current_fire_restrictions_url']['flow_independent_of'] ?? []) === [
        'campfire_allowed',
    ], 'Current Fire Restrictions URL is no longer independent of Campfires Allowed');
});

$check('Retired Rules helpers stay out of the active registry', static function () use ($assert): void {
    $fields = llama_place_report_fields();
    foreach ([
        'fire_activities_conditional_details',
        'camping_permit_url',
    ] as $key) {
        $assert(!isset($fields[$key]),
            'Retired Rules helper is still active: ' . $key);
    }
    $assert(isset($fields['fire_activity_permit_url']),
        'Approved Fire / Activity Permit URL was accidentally removed');
});

$check('Operating Hours and Place amenities match owner review', static function () use ($assert, $assertNoAnswerDependencies): void {
    $raw = [];
    $add = static function (
        string $key,
        string $label,
        string $section,
        string $type,
        string $storage,
        array $extra = []
    ) use (&$raw): void {
        $raw[$key] = array_merge([
            'key' => $key,
            'label' => $label,
            'section' => $section,
            'type' => $type,
            'storage' => $storage,
            'applicable_if' => [],
        ], $extra);
    };
    llama_place_report_add_operating_fields($add);

    foreach (['place_opening_time', 'place_closing_time'] as $key) {
        $assert(($raw[$key]['applicable_if'][0] ?? []) === [
            'field' => 'place_open_24_hours',
            'operator' => 'equals',
            'value' => '0',
        ], $key . ' is not a child of Normally open 24 hours? = No');
    }

    $assert(($raw['place_gate_access_type']['applicable_if'][0] ?? []) === [
        'field' => 'place_entrance_gate',
        'operator' => 'equals',
        'value' => '1',
    ], 'Place Gate Access Type is not a child of Place Gated');

    foreach (['place_gate_opening_time', 'place_gate_closing_time'] as $key) {
        $assert(($raw[$key]['applicable_if'] ?? []) === [
            ['field' => 'place_entrance_gate', 'operator' => 'equals', 'value' => '1'],
            ['field' => 'place_gate_access_type', 'operator' => 'equals', 'value' => 'scheduled'],
        ], $key . ' is not restricted to a scheduled Place gate');
    }

    $fields = llama_place_report_fields();
    foreach ([
        'amenity_none',
        'amenity_recycling',
        'amenity_electricity',
        'amenity_water_filling_station',
        'amenity_trailhead_parking',
    ] as $key) {
        $assert(!isset($fields[$key]), 'Retired Place amenity is still active: ' . $key);
    }

    $groups = llama_place_report_approved_question_groups();
    foreach ((array) $groups['amenities'][1] as $key) {
        $assert(isset($fields[$key]), 'Approved Place amenity is missing: ' . $key);
        if ($key === 'amenity_accessible_restrooms') {
            $assert(($fields[$key]['applicable_if'][0]['field'] ?? '') === 'amenity_toilets',
                'Accessible restrooms must depend on shared toilet presence');
        } else {
            $assertNoAnswerDependencies($fields[$key], 'Approved Place amenity gained an answer dependency: ' . $key);
        }
    }
});

$check('Official Site accessibility question is first in Accessibility', static function () use ($assert): void {
    $groups = llama_place_report_approved_question_groups();
    $assert(!in_array('site_accessible', (array) $groups['site_info'][1], true),
        'Official Site accessibility question is still in Site Info');
    $assert(((array) $groups['site_accessibility'][1])[0] === 'site_accessible',
        'Official Site accessibility question is not first in Accessibility');

    $fields = llama_place_report_fields();
    $assert(($fields['site_accessible']['label'] ?? '') === 'Officially marked accessible Site?',
        'Official Site accessibility label changed unexpectedly');
    $assert(($fields['site_accessible']['approved_question_group'] ?? '') === 'site_accessibility',
        'Official Site accessibility question is not assigned to Accessibility');
    $assert(($fields['site_accessible']['layout_group'] ?? '') === 'site_accessibility',
        'Official Site accessibility question is not in the Site Accessibility layout');
    $assert(($fields['site_accessible']['report_scope_group'] ?? '') === 'site',
        'Official Site accessibility question is not Site-scoped');
});

$check('Site overhead clearance supports Unlimited', static function () use ($assert): void {
    $fields = llama_place_report_fields();
    $field = $fields['overhead_clearance_feet'] ?? null;

    $assert(is_array($field), 'Overhead Clearance question is missing');
    $options = (array) ($field['options'] ?? []);
    $assert(($options['30'] ?? '') === '30 ft',
        '30 ft option changed unexpectedly');
    $assert(($options['unlimited'] ?? '') === 'Unlimited',
        'Unlimited is not the final overhead clearance option');
    $assert(array_key_last($options) === 'unlimited',
        'Unlimited is not the last overhead clearance option');

    $parsed = llama_place_report_parse_answer($field, 'unlimited');
    $assert(($parsed['state'] ?? '') === 'answered'
        && ($parsed['value'] ?? null) === 'unlimited',
        'Unlimited overhead clearance does not persist distinctly');
});

$check('Parking and Maneuvering keeps only approved independent questions', static function () use ($assert, $assertNoAnswerDependencies): void {
    $fields = llama_place_report_fields();
    foreach ([
        'double_driveway',
        'hike_in_distance_feet',
        'site_access_difficulty',
        'trailer_suitable',
    ] as $key) {
        $assert(!isset($fields[$key]),
            'Retired Site parking question is still active: ' . $key);
    }

    $groups = llama_place_report_approved_question_groups();
    foreach ((array) $groups['parking'][1] as $key) {
        $assert(isset($fields[$key]), 'Approved parking question is missing: ' . $key);
        $assertNoAnswerDependencies(
            $fields[$key],
            'Approved parking question gained an answer dependency: ' . $key
        );
    }
});

$check('Site Amenities hookup dependencies match owner review', static function () use ($assert): void {
    $raw = [];
    $add = static function (
        string $key,
        string $label,
        string $section,
        string $type,
        string $storage,
        array $extra = []
    ) use (&$raw): void {
        $raw[$key] = array_merge([
            'key' => $key,
            'label' => $label,
            'section' => $section,
            'type' => $type,
            'storage' => $storage,
            'applicable_if' => [],
        ], $extra);
    };

    llama_place_report_add_site_fields($add);
    llama_place_report_apply_site_equipment_metadata($raw);

    $fields = llama_place_report_fields();
    $assert(!isset($fields['hookup_electric']),
        'Retired hidden electric hookup question is still active');

    foreach (['hookup_electric_service', 'hookup_water', 'hookup_sewer'] as $key) {
        $assert(($raw[$key]['applicable_if'][0] ?? []) === [
            'field' => 'site_hookups_available',
            'operator' => 'equals',
            'value' => '1',
        ], $key . ' is not a child of Hookups = Yes');
    }

    $assert(($raw['hookup_electric_service']['options']['none'] ?? '') === 'None',
        'Electrical Service is missing the None option');

    foreach (['tent_pad_width_feet', 'tent_pad_length_feet'] as $key) {
        $assert(($raw[$key]['applicable_if'][0] ?? []) === [
            'field' => 'tent_pad',
            'operator' => 'equals',
            'value' => '1',
        ], $key . ' is not a child of Tent Pad = Yes');
    }
});

$check('Site Accessibility dependencies match owner review', static function () use ($assert): void {
    $raw = [];

    foreach ([
        'site_accessible',
        'amenity_picnic_table',
        'amenity_toilets',
        'accessible_picnic_table',
        'accessible_toilet',
        'wheelchair_friendly',
        'mobility_device_friendly',
        'step_free_access',
        'flat_walking_surface',
        'walking_distance_from_vehicle',
        'accessibility_notes',
    ] as $key) {
        $raw[$key] = [
            'key' => $key,
            'label' => $key,
            'applicable_if' => [],
        ];
    }

    llama_place_report_apply_site_accessibility_metadata($raw);

    $assert(($raw['accessible_picnic_table']['applicable_if'][0] ?? []) === [
        'field' => 'amenity_picnic_table',
        'operator' => 'equals',
        'value' => '1',
    ], 'Accessible picnic table is not a child of Picnic Table = Yes');

    $assert(($raw['accessible_toilet']['applicable_if'][0] ?? []) === [
        'field' => 'amenity_toilets',
        'operator' => 'in',
        'value' => ['pit', 'flush', 'portable', 'present_unknown_type'],
    ], 'Accessible Toilet is not limited to Places with toilets');

    foreach ([
        'site_accessible',
        'wheelchair_friendly',
        'mobility_device_friendly',
        'step_free_access',
        'flat_walking_surface',
        'walking_distance_from_vehicle',
        'accessibility_notes',
    ] as $key) {
        $assert((array) ($raw[$key]['applicable_if'] ?? []) === [],
            'Independent accessibility question unexpectedly became dependent: ' . $key);
    }
});

$check('Parking clearance Unlimited and public Scout Report section icons', static function () use ($assert): void {
    $fields = llama_place_report_fields();
    $parkingOptions = (array) ($fields['parking_clearance_feet']['options'] ?? []);
    $assert(($parkingOptions['unlimited'] ?? null) === 'Unlimited',
        'Parking clearance must offer Unlimited without changing its existing choices');
    $assert(($parkingOptions['30'] ?? null) === '30 ft',
        'Existing parking-clearance measurements must remain available');

    $publicSource = file_get_contents(dirname(__DIR__) . '/partials/place-report/read-only.php');
    $assert(is_string($publicSource), 'Public Scout Report renderer missing');
    $sectionIcons = [
        'basic' => 'info-circle',
        'location' => 'bullseye',
        'amenities' => 'toilet-paper',
        'operating' => 'clock',
        'pricing' => 'credit-card',
        'road_conditions' => 'road',
        'vehicle_access' => 'car',
        'seasonal_access' => 'snowflake',
        'rules_public' => 'file-text',
        'nearest_services' => 'wrench',
        'connectivity_public' => 'antenna-bars-5',
        'daytime' => 'sun',
        'nighttime' => 'moon-stars',
    ];
    foreach ($sectionIcons as $group => $icon) {
        $assert(str_contains($publicSource, "'" . $group . "' => '" . $icon . "'"),
            'Incorrect public icon mapping for ' . $group);
        $assetPath = dirname(__DIR__) . '/assets/icons/' . $icon . '.svg';
        $assert(is_file($assetPath), 'Missing SVG: ' . $icon);
        $asset = file_get_contents($assetPath);
        $assert(is_string($asset) && str_contains($asset, '<svg'),
            'Invalid SVG asset: ' . $icon);
    }
    foreach (['gate', 'wrench'] as $newIcon) {
        $asset = (string) file_get_contents(
            dirname(__DIR__) . '/assets/icons/' . $newIcon . '.svg'
        );
        $assert(str_contains($asset, 'fill="currentColor"'),
            'Uploaded icon does not inherit light/dark text color: ' . $newIcon);
        $assert(!preg_match('/fill=["\\x27](?:#000(?:000)?|black)["\\x27]/i', $asset),
            'Uploaded icon retains hardcoded black fill: ' . $newIcon);
    }
});

$check('Public Scout Report uses approved icons and note card widths', static function () use ($assert): void {
    $fields = llama_place_report_fields();
    $assert(empty($fields['connectivity_services_tested']['wide']),
        'Service Tested should use a standard-width public card');
    $assert(!empty($fields['site_amenities_notes']['wide']),
        'Amenities Notes should span the Scout Report row');
    $assert(!empty($fields['connectivity_starlink_note']['wide']),
        'Connectivity Notes should remain full width');

    foreach ([
        'connectivity_services_tested' => 'at-satellite-signal',
        'connectivity_starlink_note' => 'at-signal',
    ] as $key => $icon) {
        $assert(llama_place_report_field_icon($key, $fields[$key]) === $icon,
            'Incorrect public Scout field icon: ' . $key);
    }

    $publicSource = file_get_contents(dirname(__DIR__) . '/partials/place-report/read-only.php');
    $assert(is_string($publicSource), 'Public Scout Report template missing');
    foreach ([
        "'connectivity_public' => 'antenna-bars-5'",
        "'daytime' => 'sun'",
        "'nighttime' => 'moon-stars'",
    ] as $mapping) {
        $assert(str_contains($publicSource, $mapping),
            'Public Scout Report group icon mapping missing: ' . $mapping);
    }
    foreach (['antenna-bars-5', 'at-satellite-signal', 'at-signal', 'sun', 'moon-stars'] as $icon) {
        $assert(is_file(dirname(__DIR__) . '/assets/icons/' . $icon . '.svg'),
            'Requested icon asset is missing: ' . $icon);
    }
});

$check('Connectivity stays provider-neutral and notes stay independent', static function () use ($assert): void {
    $raw = [
        'connectivity_satellite' => [
            'label' => 'Satellite',
            'help' => '',
            'applicable_if' => [],
        ],
        'connectivity_other_cell' => [
            'label' => 'Other Cellular',
            'help' => '',
            'applicable_if' => [],
        ],
        'connectivity_starlink_note' => [
            'label' => 'Starlink Note',
            'help' => '',
            'applicable_if' => [[
                'field' => 'connectivity_services_tested',
                'operator' => 'contains',
                'value' => 'starlink',
            ]],
        ],
    ];

    llama_place_report_apply_flow_metadata($raw);

    $assert(($raw['connectivity_satellite']['label'] ?? '') === 'Satellite Service',
        'Satellite question is not provider-neutral');
    $assert(($raw['connectivity_other_cell']['label'] ?? '') === 'Other Cellular',
        'Other Cellular label changed unexpectedly');
    $assert(($raw['connectivity_starlink_note']['label'] ?? '') === 'Connectivity Notes',
        'Starlink Note was not renamed to Connectivity Notes');
    $assert((array) ($raw['connectivity_starlink_note']['applicable_if'] ?? []) === [],
        'Connectivity Notes is still conditional');

    $fields = llama_place_report_fields();
    $assert(($fields['connectivity_starlink_note']['label'] ?? '') === 'Connectivity Notes',
        'Final registry does not expose Connectivity Notes');
    $assert(($fields['connectivity_satellite']['label'] ?? '') === 'Satellite Service',
        'Final registry does not expose Satellite Service');
    $assert(isset($fields['connectivity_starlink_tested'], $fields['connectivity_amazon_leo_tested']),
        'Satellite tested-service inventory lost Starlink or Amazon Leo support');
});

$check('Connectivity is Site-only and does not inherit from Place', static function () use ($assert): void {
    $fields = llama_place_report_fields();

    foreach ([
        'connectivity_overall',
        'connectivity_att',
        'connectivity_t_mobile',
        'connectivity_verizon',
        'connectivity_other_cell',
        'connectivity_satellite',
        'connectivity_services_tested',
        'connectivity_starlink_note',
    ] as $key) {
        $assert(($fields[$key]['report_scope_group'] ?? '') === 'site',
            'Connectivity question is not Site-only: ' . $key);
        $assert(($fields[$key]['layout_section'] ?? '') === 'site',
            'Connectivity question is not laid out on the Site page: ' . $key);
        $assert(($fields[$key]['layout_group'] ?? '') === 'connectivity_services',
            'Connectivity question is not in the Site Connectivity group: ' . $key);
    }

    $groups = llama_place_report_approved_group_page_lookup();
    $assert(($groups['connectivity_public']['page'] ?? '') === 'site',
        'Approved Connectivity group is not assigned to the Site page');
});

$check('Approved sensory questions stay independent and legacy overlaps stay retired', static function () use ($assert, $assertNoAnswerDependencies): void {
    $fields = llama_place_report_fields();

    foreach (['sensory_road_noise', 'sensory_human_activity'] as $key) {
        $assert(!isset($fields[$key]),
            'Retired sensory question is still active: ' . $key);
    }

    $groups = llama_place_report_approved_question_groups();
    foreach (['daytime', 'nighttime', 'specific_sensory'] as $groupKey) {
        foreach ((array) $groups[$groupKey][1] as $key) {
            $assert(isset($fields[$key]),
                'Approved sensory question is missing: ' . $key);
            $assertNoAnswerDependencies(
                $fields[$key],
                'Approved sensory question gained an answer dependency: ' . $key
            );
        }
    }
});

$check('Safety and Hazards keeps only approved independent questions', static function () use ($assert, $assertNoAnswerDependencies): void {
    $fields = llama_place_report_fields();

    $assert(!isset($fields['warning_motorized_recreation_traffic']),
        'Retired motorized recreation warning unexpectedly became an active question');
    $assert(isset($fields['cliff_exposure']),
        'Cliff Exposure must be restored as an active Site safety question');
    $assert(($fields['cliff_exposure']['type'] ?? '') === 'tri'
        && ($fields['cliff_exposure']['storage'] ?? '') === 'details.cliff_exposure',
        'Cliff Exposure must reuse its original Yes/No/Unknown field and historical storage');

    $groups = llama_place_report_approved_question_groups();
    $assert(in_array('cliff_exposure', $groups['safety_public'][1] ?? [], true),
        'Cliff Exposure is missing from the canonical Safety and Hazards group');
    foreach ((array) $groups['safety_public'][1] as $key) {
        $assert(isset($fields[$key]), 'Approved safety question is missing: ' . $key);
        $assertNoAnswerDependencies(
            $fields[$key],
            'Approved safety question gained an answer dependency: ' . $key
        );
    }
});

$check('Community ratings distinguish observations, facts and derived values', static function () use ($assert): void {
    $fields = llama_place_report_fields();
    foreach (llama_report_community_rating_keys() as $key) {
        $assert(($fields[$key]['type'] ?? '') === 'rating', 'Community rating must be a registered rating: ' . $key);
    }
    $assert(llama_report_rating_aggregation_policy('max_people') === 'current', 'Capacity is a fact');
    foreach (['site_rating', 'condition_rating', 'location_rating'] as $key) {
        $assert(($fields[$key]['type'] ?? '') === 'select'
            && llama_report_rating_aggregation_policy($key) === 'current',
            'Official categorical classifications are not numeric community ratings: ' . $key);
    }
    $assert(llama_report_rating_aggregation_policy('connectivity_overall') === 'derived', 'Overall is derived');
    $assert(!isset(llama_report_questions()['connectivity_overall'])
        && !isset(llama_report_questions_for_scope('site')['connectivity_overall'])
        && isset(llama_report_display_questions()['connectivity_overall'])
        && in_array('connectivity_overall', llama_report_public_question_groups()['connectivity_public'][1], true),
        'Overall must be public display only, never writable');
    $assert(empty($fields['connectivity_overall']['counts_toward_completion'])
        && empty($fields['connectivity_overall']['points_categories']), 'Derived result earns no completion or points');
    $assert(!llama_place_report_question_applicable(['type'=>'developed-campground'],'connectivity_overall')
        && llama_place_report_question_applicable(['type'=>'developed-campground'],'connectivity_overall',true),
        'Derived applicability is explicit for presentation only');
    $row = static fn(string $key, int $user, mixed $value, string $date = '2026-12-04'): array => [
        'question_key'=>$key,'contributor_id'=>$user,'value_json'=>json_encode($value),
        'answer_state'=>'answered','visit_date'=>$date,
    ];
    $rows = [
        $row('connectivity_att',1,0), $row('connectivity_att',1,5,'2026-12-01'),
        $row('connectivity_att',2,2), $row('connectivity_t_mobile',1,0),
        $row('connectivity_verizon',3,1), $row('connectivity_satellite',4,5),
        $row('connectivity_other_cell',5,5), $row('connectivity_overall',6,5),
        $row('daytime_noise',1,5), $row('daytime_noise',2,2),
        $row('max_people',1,5), $row('nighttime_noise',1,'unknown'),
    ];
    $ratings = llama_report_summarize_community_ratings($rows,0);
    $assert($ratings['connectivity_att']['value'] == 1 && $ratings['connectivity_att']['user_count'] === 2,'Latest distinct users count once, including zero');
    $assert(abs($ratings['connectivity_overall']['value'] - 2/3) < 0.000001
        && $ratings['connectivity_overall']['user_count'] === 3
        && $ratings['connectivity_overall']['carrier_count'] === 3,'Equal carrier weight, unique users, no satellite or other carriers');
    $assert($ratings['daytime_noise']['value'] == 3.5 && !isset($ratings['max_people']) && !isset($ratings['nighttime_noise']),'Do not average facts or unknowns');
    $assert(!isset(llama_report_summarize_community_ratings([$row('connectivity_satellite',1,5)],0)['connectivity_overall']),'Missing cellular data cannot generate a score');
    $projection = ['report_answer_states'=>['connectivity_overall'=>'unanswered','connectivity_att'=>'answered',
        'connectivity_t_mobile'=>'unanswered','connectivity_verizon'=>'unanswered','max_people'=>'answered'],
        'report_effective_values'=>['connectivity_att'=>'5/5','max_people'=>'8'],
        'report_answer_sources'=>['connectivity_att'=>['kind'=>'member','label'=>'Original']]];
    $published = llama_report_apply_community_rating_projection($projection,$ratings);
    $assert($published['report_effective_values']['connectivity_overall']==='0.7/5'
        && $published['report_effective_values']['connectivity_att']==='1.0/5'
        && $published['report_answer_sources']['connectivity_att']['label']==='2 users'
        && $published['report_answer_states']['connectivity_overall']==='answered','Decimal projection and contributor count');
    $assert(!isset($published['report_effective_values']['connectivity_satellite'])
        && $published['report_effective_values']['max_people']==='8'
        && $projection['report_effective_values']['connectivity_att']==='5/5','Respect eligible keys and preserve current data');
    $seasonal = llama_report_apply_community_rating_projection($projection,$ratings,['connectivity_att'=>['kind'=>'season']]);
    $assert($seasonal['report_effective_values']['connectivity_att']==='5/5'
        && $seasonal['report_effective_values']['connectivity_overall']==='2.0/5'
        && $seasonal['report_answer_sources']['connectivity_overall']['label']==='3 carriers',
        'Seasonal carrier override contributes its displayed value, not all-season history');
    $legacy = llama_report_summarize_community_ratings([$row('connectivity_att',1,1)],1);
    $assert($legacy['connectivity_overall']['value'] == 1,'Legacy scale is not silently converted');

    // Regression: existing Rocky Camp-style Site with three published 4/5
    // carrier answers but no immutable observations must still show 4.0/5.
    require_once dirname(__DIR__) . '/app/place-report/scoped-warnings.php';
    $answer = static fn ($value): array => [
        'recorded'=>true,'state'=>'answered','value'=>$value,'inherited'=>false,
        'origin'=>['origin_type'=>'scoped_override'],
    ];
    $current = llama_public_scoped_report_projection([
        'connectivity_att'=>$answer(4),'connectivity_t_mobile'=>$answer(4),
        'connectivity_verizon'=>$answer(4),'connectivity_satellite'=>$answer(5),
        'connectivity_overall'=>$answer(1),
    ], ['scope'=>'site','source'=>'campsite_record','id'=>13], 'developed-campground');
    $assert(!isset($current['report_effective_values']['connectivity_overall']),
        'Canonical projection removes legacy manual overall');
    $current['report_effective_values']['connectivity_overall']='1/5';
    $score = null;
    $result = llama_report_apply_community_rating_projection($current,[],[],$score);
    $assert($score===4.0 && $result['report_effective_values']['connectivity_overall']==='4.0/5'
        && $result['report_answer_sources']['connectivity_overall']['label']==='3 carriers'
        && !isset($result['report_answer_sources']['connectivity_overall']['userCount']),
        'Existing published carriers calculate overall without inventing users or trusting manual overall');
    $current['report_effective_values']['connectivity_att']='0/5';
    $current['report_effective_values']['connectivity_t_mobile']='0/5';
    $current['report_effective_values']['connectivity_verizon']='1/5';
    $result=llama_report_apply_community_rating_projection($current,[],[],$score);
    $assert(abs($score-1/3)<0.000001 && $result['report_effective_values']['connectivity_overall']==='0.3/5'
        && isset(llama_scoped_report_quick_warnings([], 'developed-campground', $score)['warning_no_cell_service']),
        'Explicit zero counts, and the warning uses the same unrounded score');
    $current['report_answer_states']['connectivity_att']='unknown';
    $current['report_answer_states']['connectivity_t_mobile']='unanswered';
    $current['report_answer_states']['connectivity_verizon']='unanswered';
    $result=llama_report_apply_community_rating_projection($current,[],[],$score);
    $assert($score===null && !isset($result['report_effective_values']['connectivity_overall'])
        && $result['report_answer_states']['connectivity_overall']==='unanswered',
        'Missing carriers and a stale overall cannot generate a rating');
    unset($current['report_answer_states']['connectivity_overall']);
    $result=llama_report_apply_community_rating_projection($current,[],[],$score);
    $assert($score===null && !isset($result['report_answer_states']['connectivity_overall']),
        'Inapplicable Overall remains inapplicable');
    $assert(llama_report_catalog_cell_rating(['connectivity_att'=>4,'connectivity_t_mobile'=>4,'connectivity_verizon'=>4,'connectivity_overall'=>1],[],'developed-campground')===4.0,
        'Catalog derives existing carrier answers, never stale manual overall.');
    $assert(llama_report_catalog_cell_rating(['connectivity_overall'=>5],[],'developed-campground')===null,
        'No major carrier data means unknown, even with an obsolete manual value.');
    $assert(llama_report_catalog_cell_rating(['connectivity_att'=>1,'connectivity_t_mobile'=>3],[],'developed-campground')===2.0,
        'Catalog uses the same equal carrier weighting for partial coverage.');
    $assert(abs(llama_report_catalog_cell_rating([], $ratings,'developed-campground')-$ratings['connectivity_overall']['value'])<0.000001,
        'Catalog uses the same community averages as detail.');
    $assert(llama_report_catalog_cell_rating(['connectivity_att'=>5],[],'public-parking')===null,
        'Catalog must respect the existing question applicability mask.');
    $js = file_get_contents(dirname(__DIR__).'/js/place-campsites.js');
    $assert(str_contains($js,'rating >= 0 && rating <= 5') && str_contains($js,'length:5') && str_contains($js,'value.trim() !==') && str_contains($js,'Number.isFinite(rating)'),
        'Signal renderer accepts zero and fractional scores, while missing data stays unknown.');
    $css = file_get_contents(dirname(__DIR__).'/css/site/features/place-campsites.css');
    $assert(str_contains($css,'background:color-mix(in srgb,var(--cell-active-color,var(--text)) var(--cell-fill,0%)')
        && !preg_match('/\\.place-campsite-cell-signal[^{}]*\\{[^{}]*linear-gradient/s',$css),
        'Fractional Site signal bars must shade full height rather than create a shorter filled bar.');
    foreach ([2=>7,3=>10,4=>13,5=>16] as $bar=>$height) {
        $assert(str_contains($css,'.cell-bar:nth-child('.$bar.') {height:'.$height.'px;}'),
            'Site signal bars must retain increasing heights.');
    }
});

$check('Cliff Exposure and Limited Cell Service are derived into Site Quick Warnings', static function () use ($assert): void {
    $fields = llama_place_report_fields();

    $assert(($fields['cliff_exposure']['report_scope_group'] ?? '') === 'site'
        && in_array('site', (array) ($fields['cliff_exposure']['report_scopes'] ?? []), true),
        'Cliff Exposure should be reportable only for Sites');
    $assert(llama_place_report_field_icon('cliff_exposure', $fields['cliff_exposure']) === 'cliff-jumping',
        'Cliff Exposure must use the existing cliff-jumping icon');
    $assert(is_file(dirname(__DIR__) . '/assets/icons/cliff-jumping.svg'),
        'Cliff Exposure icon asset is missing');
    $assert(str_contains((string) ($fields['connectivity_overall']['help'] ?? ''), '1/5'),
        'Overall cell service should explain its No Cell Service warning trigger');

    $data = [
        'type' => 'developed-campground',
        'details' => ['cliff_exposure' => '1'],
        'connectivity' => ['overall' => 1, 'satellite' => 5],
    ];
    $assert(!isset(llama_place_report_quick_warnings($data)['warning_no_cell_service']), 'Old manual overall cannot trigger a warning');
    $warnings = llama_place_report_quick_warnings($data, 1.0);
    $assert(isset($warnings['cliff_exposure'])
        && $warnings['cliff_exposure']['icon'] === 'cliff-jumping',
        'An affirmative Cliff Exposure answer must create a cliff-jumping Quick Warning');
    $assert(isset($warnings['warning_no_cell_service'])
        && $warnings['warning_no_cell_service']['icon'] === 'antenna-bars-off'
        && $warnings['warning_no_cell_service']['label'] === 'Limited Cell Service',
        'Overall cell service 1/5 must create a Limited Cell Service Quick Warning even with satellite 5/5');
    $zero = llama_place_report_quick_warnings($data, 0.0);
    $assert(($zero['warning_no_cell_service']['label'] ?? null) === 'NO cell service'
        && ($zero['warning_no_cell_service']['icon'] ?? null) === 'antenna-bars-off',
        'Exact zero must show NO cell service with the existing warning icon');
    $low = llama_place_report_quick_warnings($data, 0.01);
    $assert(($low['warning_no_cell_service']['label'] ?? null) === 'Limited Cell Service',
        'Positive coverage that rounds to 0.0 must remain limited, not absent');

    $data['details']['cliff_exposure'] = '0';
    $data['connectivity']['overall'] = 1.5;
    $assert(!isset(llama_place_report_quick_warnings($data, 1.5)['warning_no_cell_service']),
        'Fractional average above 1 must not be truncated into a warning');
    $data['connectivity']['overall'] = 2;
    $warnings = llama_place_report_quick_warnings($data, 2.0);
    $assert(!isset($warnings['cliff_exposure'])
        && !isset($warnings['warning_no_cell_service']),
        'Cliff Exposure No and cellular ratings above 1/5 should not trigger those warnings');

    $data['details']['cliff_exposure'] = '1';
    unset($data['connectivity']['overall']);
    $warnings = llama_place_report_quick_warnings($data);
    $assert(isset($warnings['cliff_exposure'])
        && !isset($warnings['warning_no_cell_service']),
        'An unanswered cell rating must not be incorrectly treated as No Cell Service');

    $data['_answer_state'] = ['cliff_exposure', 'connectivity_overall'];
    $warnings = llama_place_report_quick_warnings($data);
    $assert(!isset($warnings['cliff_exposure'])
        && !isset($warnings['warning_no_cell_service']),
        'Explicit Unknown answers should not create Cliff Exposure or No Cell Service warnings');

    require_once dirname(__DIR__) . '/app/place-report/scoped-warnings.php';
    $scoped = llama_scoped_report_quick_warnings([
        'type' => 'developed-campground',
        'cliff_exposure' => '1',
        'connectivity_overall' => '1',
    ], null, 1.0);
    $assert(isset($scoped['cliff_exposure']) && isset($scoped['warning_no_cell_service']),
        'Scoped Site report warning generation must include both restored hazards');

    $excluded = [
        'type' => 'public-parking',
        'details' => ['cliff_exposure' => '1'],
        'connectivity' => ['overall' => 1],
    ];
    $warnings = llama_place_report_quick_warnings($excluded, 1.0);
    $assert(!isset($warnings['cliff_exposure']) && !isset($warnings['warning_no_cell_service']),
        'Inapplicable historical values must not generate public-parking warnings');
    $scoped = llama_scoped_report_quick_warnings([
        'type' => 'public-parking',
        'cliff_exposure' => '1',
        'connectivity_overall' => '1',
    ]);
    $assert(!isset($scoped['cliff_exposure']) && !isset($scoped['warning_no_cell_service']),
        'Scoped warnings must respect Place-type applicability');
});

$check('Experience and Recommendations keeps only approved independent questions', static function () use ($assert, $assertNoAnswerDependencies): void {
    $fields = llama_place_report_fields();

    foreach ([
        'experience_night_sky',
        'experience_overnight_comfort',
        'experience_extended_stay_comfort',
        'experience_remote_work',
        'recommended_quiet_evening',
        'recommended_sensory_retreat',
        'recommended_stargazing',
    ] as $key) {
        $assert(!isset($fields[$key]),
            'Retired experience question is still active: ' . $key);
    }

    $groups = llama_place_report_approved_question_groups();
    foreach ((array) $groups['experience_public'][1] as $key) {
        $assert(isset($fields[$key]), 'Approved experience question is missing: ' . $key);
        $assertNoAnswerDependencies(
            $fields[$key],
            'Approved experience question gained an answer dependency: ' . $key
        );
    }
});

$check('Scout Notes and Place History stay independent and moderator notes stay private', static function () use ($assert): void {
    $fields = llama_place_report_fields();
    $groups = llama_place_report_approved_question_groups();

    foreach (['notes_public', 'history_public'] as $groupKey) {
        foreach ((array) $groups[$groupKey][1] as $key) {
            $assert(isset($fields[$key]), 'Approved notes/history question is missing: ' . $key);
            $assert((array) ($fields[$key]['applicable_if'] ?? []) === [],
                'Approved notes/history question unexpectedly became dependent: ' . $key);
        }
    }

    $assert(isset($fields['contributor_notes']),
        'Moderator contributor_notes helper was accidentally retired');
    $assert(($fields['contributor_notes']['approved_question_group'] ?? null) === null,
        'Moderator contributor_notes leaked into the approved public questionnaire');
    $assert(!empty($fields['contributor_notes']['hide_public']),
        'Moderator contributor_notes is not hidden from public presentation');
    $assert(!empty($fields['contributor_notes']['moderation_only']),
        'Moderator contributor_notes is not explicitly marked moderation-only');
    $assert(empty($fields['contributor_notes']['counts_toward_completion']),
        'Moderator contributor_notes still counts toward Scout Report completion');
});

$check('Road Conditions approved inventory matches reviewed questions', static function () use ($assert): void {
    $fields = llama_place_report_fields();
    $groups = llama_place_report_approved_question_groups();
    $road = (array) $groups['road_conditions'][1];

    $assert(in_array('potholes', $road, true),
        'Approved Road Conditions inventory is missing Potholes');
    $assert(!in_array('approach_access_restrictions', $road, true),
        'Retired Access Restrictions remains in the approved Road Conditions inventory');
    $assert(!isset($fields['approach_access_restrictions']),
        'Retired Access Restrictions remains active');
});

$check('Fees and Reservations renders on Site with reviewed ownership preserved', static function () use ($assert): void {
    $fields = llama_place_report_fields();
    $groups = llama_place_report_approved_group_page_lookup();

    $assert(($groups['fees']['page'] ?? '') === 'site',
        'Approved Fees & Reservations group is not assigned to Site');

    foreach ((array) llama_place_report_approved_question_groups()['fees'][1] as $key) {
        $assert(($fields[$key]['layout_section'] ?? '') === 'site',
            'Fees & Reservations question is not rendered on Site: ' . $key);
        $assert(($fields[$key]['layout_group'] ?? '') === 'reservations_pricing',
            'Fees & Reservations question left the shared pricing layout group: ' . $key);
    }

    foreach (['reservation_url','extra_vehicle_fee'] as $retired) {
        $assert(!isset($fields[$retired]) && llama_report_question($retired)===null,'Retired duplicate is not an active question: '.$retired);
    }
    $assert(isset($fields['contact_reservations_url']),'Basic reservations link remains available');
    $assert(($fields['fee']['report_scope_group'] ?? '') === 'place',
        'Base Camping Fee should remain Place-only');
    foreach (['discounts_available', 'membership_required',
        'membership_fee', 'membership_url', 'parking_entrance_required', 'parking_entrance_fee'] as $key) {
        $assert(($fields[$key]['report_scopes'] ?? []) === ['site']
            && ($fields[$key]['scope_inheritance'] ?? '') === 'none',
            'Site-specific fees and discounts must not inherit a Place/Area answer: ' . $key);
    }
    foreach ([
        'reservation_required',
        'reservation_fee',
        'check_in_required',
        'check_in_begins',
        'check_out_required',
        'checkout_ends',
    ] as $key) {
        $assert(($fields[$key]['report_scope_group'] ?? '') === 'all',
            'Override-capable fee/reservation field lost inheritance: ' . $key);
    }
});

$check('Approved questions have shared layout metadata', static function () use ($assert): void {
    $layouts = llama_place_report_layout_groups();
    $missing = [];
    foreach (llama_report_questions() as $key => $field) {
        $section = (string) ($field['layout_section'] ?? '');
        $group = (string) ($field['layout_group'] ?? '');
        if (!isset($layouts[$section][$group])) {
            $missing[] = "$key ($section/$group)";
        }
    }
    $assert(!$missing, 'Approved questions missing layout: ' . implode(', ', $missing));
});
$check('Public questions and calculated results use one approved display catalog', static function () use ($assert): void {
    $catalog = llama_report_display_questions();
    foreach (llama_report_public_question_groups() as $definition) {
        foreach ($definition[1] as $key) {
            $assert(isset($catalog[$key]), "Public question absent from approved catalog: $key");
        }
    }
});

$check('Published Place uses latest canonical current answers', static function () use ($assert): void {
    $old = [
        'name' => 'Old name',
        'rules' => [
            'place_open_year_round' => '1',
            'season_begins' => '05-01',
        ],
    ];
    $current = [
        'name' => [
            'recorded' => true,
            'state' => 'answered',
            'value' => 'Latest approved name',
        ],
        'place_open_year_round' => [
            'recorded' => true,
            'state' => 'unknown',
            'value' => null,
        ],
        'season_begins' => [
            'recorded' => false,
            'state' => 'unanswered',
            'value' => null,
        ],
    ];
    $data = llama_place_report_project_current_place_answers($old, $current);
    $assert($data['name'] === 'Latest approved name', 'Old published name overrode current value');
    $assert(llama_place_report_get_path($data, 'rules.place_open_year_round') === null,
        'Unknown left behind the old Yes/No answer');
    $assert(in_array('place_open_year_round', $data['_answer_state'], true),
        'Explicit Unknown state was lost');
    $assert(llama_place_report_get_path($data, 'rules.season_begins') === null,
        'Unanswered question resurrected an old published value');
});

$check('Stored check-in, checkout and quiet-hours times remain readable and editable', static function () use ($assert): void {
    foreach (['check_in_begins', 'checkout_ends', 'generator_quiet_hours_begin', 'generator_quiet_hours_end'] as $key) {
        $field = llama_report_question($key);
        foreach (['11:00:00' => '11:00', '9:30' => '09:30', '10:15 AM' => '10:15',
            '12 PM' => '12:00', '12 AM' => '00:00', '11:45 pm' => '23:45',
            '08:30:15' => '08:30:15'] as $raw => $expected) {
            $assert(llama_place_report_parse_answer($field, $raw)['value'] === $expected, $key . ' clock parsing failed: ' . $raw);
            $assert(llama_place_report_current_answer_value($field, $raw, 'answered') === $expected, $key . ' stored read failed');
            $assert(llama_place_report_answer_form_value($field, $raw) === $expected, $key . ' form value failed');
            $assert(llama_place_report_values_equal($raw, $expected, $field), $key . ' equivalent time became an edit');
        }
        foreach (['25:00', '12:60', '08:00:99', 'not a time', '13 PM'] as $raw) {
            $rejected = false;
            try { llama_place_report_parse_answer($field, $raw); }
            catch (InvalidArgumentException $e) { $rejected = true; }
            $assert($rejected, $key . ' accepted malformed new time: ' . $raw);
        }
        $assert(llama_place_report_current_answer_value($field, 'Legacy unstructured time', 'answered') === 'Legacy unstructured time',
            'Malformed historical clock text must not crash a read or fabricate a time');
        $assert(llama_place_report_current_answer_value($field, '11:00:00', 'unknown') === null, 'Unknown clock state changed');
    }
    $checkout = llama_report_question('checkout_ends');
    $assert(llama_place_report_parse_answer($checkout, 'Anytime')['value'] === 'anytime', 'Anytime lost');
    $assert(llama_place_report_display_value(['rules'=>['checkout_ends'=>'10:30:00']], 'checkout_ends') === '10:30 AM',
        'Off-grid checkout time must display accurately');
    $assert(llama_place_report_parse_answer(llama_report_question('generator_quiet_hours_end'), 'Sunrise')['value'] === 'sunrise', 'Sunrise lost');
    $assert(!llama_place_report_values_equal('10:30', '11:00', $checkout), 'Different clock times treated as equivalent');
});

$check('Explicit unanswered is distinct from Unknown', static function () use ($fields, $assert): void {
    $u = llama_place_report_parse_answer($fields['daytime_noise'], llama_place_report_unknown_token());
    $n = llama_place_report_parse_answer($fields['daytime_noise'], llama_place_report_unanswered_token());
    $assert($u['state'] === 'unknown' && $n['state'] === 'unanswered', 'States were conflated');
});
$check('Answered rating retains value', static function () use ($fields, $assert): void {
    $a = llama_place_report_parse_answer($fields['daytime_noise'], '3');
    $assert($a['state'] === 'answered' && $a['value'] === 3, 'Rating was modified');
});
$check('Out-of-range rating rejected', static function () use ($fields, $assert): void {
    try { llama_place_report_parse_answer($fields['nighttime_noise'], '9'); }
    catch (InvalidArgumentException) { return; }
    $assert(false, 'Invalid rating was accepted');
});
$check('Reviewed observational groups are Site-only', static function () use ($assert): void {
    $fields = llama_place_report_fields();
    $groups = llama_place_report_approved_question_groups();

    foreach ([
        'setting',
        'parking',
        'daytime',
        'nighttime',
        'specific_sensory',
        'safety_public',
        'experience_public',
        'notes_public',
        'history_public',
    ] as $groupKey) {
        foreach ((array) $groups[$groupKey][1] as $key) {
            $assert(($fields[$key]['report_scope_group'] ?? '') === 'site',
                'Reviewed observational question is not Site-only: ' . $key);
        }
    }

    foreach ([
        'environment_notes',
        'emergency_access',
        'parking_surface',
        'ground_condition',
        'parking_grade',
    ] as $key) {
        $assert(($fields[$key]['report_scope_group'] ?? '') === 'site',
            'Reviewed Site observation still inherits from Place/Area: ' . $key);
    }

    $assert(($fields['contributor_notes']['report_scope_group'] ?? '') === 'all',
        'Private moderator notes unexpectedly lost multi-scope ownership');
});

$check('Quick Warnings lead the Site report without duplicate hazard cards', static function () use ($assert): void {
    $source = file_get_contents(dirname(__DIR__) . '/partials/place-report/read-only.php');
    $assert(is_string($source), 'Unable to inspect Scout Report read-only renderer');

    $warningPos = strpos($source, 'data-report-warnings');
    $firstSiteGatePos = strpos($source, "&& \$reportPageKey === 'site'");
    $safetyGatePos = strpos($source, '(string) $sectionKey === \'safety_public\'');
    $placeWarningText = 'Important conditions reported for this Place.';
    $siteWarningText = 'Important conditions reported for this Site.';

    $assert($warningPos !== false, 'Quick Warnings container is missing');
    $assert($firstSiteGatePos !== false && $firstSiteGatePos < $warningPos
        && $safetyGatePos !== false && $safetyGatePos > $warningPos,
        'Quick Warnings must precede the other Site sections, not wait for Safety and Hazards');
    $assert(strpos($source, 'data-report-page="site"') !== false,
        'Quick Warnings is not marked as Site presentation');
    $assert(strpos($source, 'data-report-scopes="site"') !== false,
        'Quick Warnings is not marked Site-only');
    $assert(strpos($source, $placeWarningText) === false,
        'Place-level Quick Warnings summary is still present');
    $assert(strpos($source, $siteWarningText) !== false,
        'Site-level Quick Warnings summary is missing');

    // Derived warnings appear first; the later public Safety section is
    // skipped so the same cards do not appear twice.
    $safetyRegion = substr($source, $safetyGatePos, 520);
    $assert(str_contains($safetyRegion, 'continue;'),
        'Public Safety and Hazards must not duplicate Quick Warnings');
    $assert(str_contains($safetyRegion, "\$placeReportReadMode === 'scout-report'"),
        'Only the public Scout Report should skip the raw hazard questions');

    // The source fields remain canonical and available to the Admin form,
    // and the JS warning UI only shows the section when there is a warning.
    $groups = llama_report_public_question_groups();
    $assert(!empty($groups['safety_public'][1]),
        'Safety and Hazards questions were removed from the canonical registry');
    $warningsJs = file_get_contents(dirname(__DIR__) . '/js/place-report-warnings.js');
    $assert(is_string($warningsJs)
        && str_contains($warningsJs, 'if (!items.length)')
        && str_contains($warningsJs, 'section.hidden'),
        'Empty Quick Warnings should remain hidden on the public page');
});

$check('Final Place Area Site ownership model matches owner review', static function () use ($assert): void {
    $fields = llama_place_report_fields();
    $pages = llama_place_report_approved_group_page_lookup();

    foreach ([
        'name',
        'amenity_wifi',
        'type',
        'description',
        'latitude',
        'longitude',
        'elevation_feet',
        'road',
        'city',
        'county',
        'state',
        'land_type',
        'land_manager',
        'region',
        'place_open_year_round',
        'place_open_24_hours',
        'place_opening_time',
        'place_closing_time',
        'place_entrance_gate',
        'place_gate_access_type',
        'place_gate_opening_time',
        'place_gate_closing_time',
        'road_surface',
        'road_width',
        'approach_road_condition',
        'approach_road_hazards',
        'approach_road_type',
        'approach_permit_required',
        'approach_fee_required',
        'approach_road_fee',
        'approach_gate_present',
        'approach_gate_access_type',
        'approach_gate_opens',
        'approach_gate_closes',
        'nearest_town',
        'nearest_fuel',
        'nearest_ev_charging',
        'nearest_propane',
        'nearest_alcohol_sales',
        'nearest_grocery',
        'nearest_water',
        'nearest_toilet',
        'nearest_hospital',
    ] as $key) {
        $assert(($fields[$key]['report_scope_group'] ?? '') === 'place',
            'Place-only question has wrong ownership: ' . $key);
    }

    foreach ([
        'season_begins',
        'season_ends',
        'best_months',
        'seasonal_closure',
        'snow_risk',
        'mud_season_risk',
        'monsoon_risk',
        'tornado_risk',
        'hurricane_risk',
        'heat_season_risk',
        'amenity_toilets',
        'amenity_potable_water',
        'amenity_trash',
        'amenity_dump_station',
        'amenity_showers',
        'amenity_picnic_shelter',
        'amenity_laundry',
        'amenity_dishwashing_station',
        'amenity_playground',
        'amenity_dog_park',
        'amenity_amphitheater',
        'amenity_campground_host',
        'amenity_camp_store',
        'amenity_trailhead',
        'amenity_river_access',
        'amenity_lake_access',
        'amenity_fishing_pier',
    ] as $key) {
        $assert(($fields[$key]['report_scope_group'] ?? '') === 'place_area',
            'Place/Area question has wrong ownership: ' . $key);
    }

    foreach ([
        'overnight_camping_allowed',
        'dispersed_camping_allowed',
        'designated_sites_only',
        'stay_limit_days',
        'pets_allowed',
        'dogs_required_to_be_leashed',
        'generator_restrictions',
        'generator_prohibited',
        'generator_quiet_hours',
        'generator_quiet_hours_begin',
        'generator_quiet_hours_end',
        'generator_run_restrictions',
        'generator_max_run_hours',
        'generator_restriction_details',
        'place_quiet_hours',
        'place_quiet_hours_begin',
        'place_quiet_hours_end',
        'campfire_allowed',
        'collecting_firewood',
        'place_charcoal_grills_allowed',
        'place_propane_fire_pits_allowed',
        'fire_activity_permit_url',
        'current_fire_restrictions_url',
        'food_storage_required',
        'pack_it_in_pack_it_out',
        'place_alcohol_permitted',
        'drone_use_legal',
        'target_shooting_allowed',
        'place_additional_rules',
    ] as $key) {
        $assert(($fields[$key]['report_scope_group'] ?? '') === 'all',
            'Place-first override-capable policy has wrong ownership: ' . $key);
    }

    // Rules now appear on the Site report page, but older Place-scoped
    // answers remain valid inherited defaults and must not be discarded.
    $assert(($pages['rules_public']['page'] ?? '') === 'site',
        'Rules & Restrictions must display under Site in the approved page map');

    foreach ((array) llama_place_report_approved_question_groups()['rules_public'][1] as $key) {
        $assert(in_array('place', (array) ($fields[$key]['report_scopes'] ?? []), true),
            'Rule cannot be recorded at Place scope: ' . $key);
        $assert(in_array('site', (array) ($fields[$key]['report_scopes'] ?? []), true),
            'Rule cannot provide a Site override: ' . $key);
    }

    $assert(($fields['road_exposure']['report_scope_group'] ?? '') === 'site',
        'Road Exposure should remain a Site sensory observation');
    $assert(($fields['road_exposure']['layout_section'] ?? '') === 'site',
        'Road Exposure leaked back into Getting There presentation');
});

$check('Place/Site field ownership enforced', static function () use ($assert): void {
    try { llama_scoped_report_field('site_length_feet', 'place'); }
    catch (InvalidArgumentException) { return; }
    $assert(false, 'Site field accepted as a Place scoped override');
});
$check('Invalid scoped target rejected', static function () use ($assert): void {
    try { llama_scoped_report_validate_target('site', 0); }
    catch (InvalidArgumentException) { return; }
    $assert(false, 'Zero Site ID accepted');
});
$check('Invalid scoped source rejected', static function () use ($assert): void {
    try { llama_scoped_report_validate_source('site', 'unknown'); }
    catch (InvalidArgumentException) { return; }
    $assert(false, 'Unknown source accepted');
});
$check('Unified Place map editor contract', static function () use ($assert): void {
    $page = file_get_contents(dirname(__DIR__) . '/place-map-editor.php');
    $endpoint = file_get_contents(dirname(__DIR__) . '/app/place-map-features-endpoint.php');
    $script = file_get_contents(dirname(__DIR__) . '/js/place-map-editor.js');

    $assert(is_string($page), 'Unable to inspect unified map editor page');
    $assert(is_string($endpoint), 'Unable to inspect map feature endpoint');
    $assert(is_string($script), 'Unable to inspect unified map editor script');
    $assert(str_contains($page,'data-osm-boundary-controls') && str_contains($page,'data-import-osm-boundary disabled') && str_contains($page,'data-osm-boundary-availability'), 'Boundary import must be visible outside the floating map toolbar');
    $assert(str_contains($script,'osmBoundaryButton.hidden=false') && str_contains($script,'Import will not overwrite it.'), 'Boundary import must explain saved boundary protection instead of disappearing');
    $assert(str_contains($page,'data-show-saved-boundary hidden') && str_contains($script,'const savedPlaceBoundaries=') && str_contains($script,'map.fitBounds(bounds,{padding:[35,35],maxZoom:20})'), 'Saved outline must have an independent zoom action');
    $assert(str_contains($script,"feature.feature_type!=='place_boundary' || (editorMode==='place' && geometry?.getShapeLayer())"), 'Saved Place outline must not disappear due to Site selection');

    foreach (['place', 'site', 'resource'] as $mode) {
        $assert(
            strpos($page, 'data-map-mode-button="' . $mode . '"') !== false,
            'Unified map editor is missing mode: ' . $mode
        );
    }

    $assert(
        strpos($page, 'data-site-point-panel') !== false
        && strpos($page, 'data-save-site-point') !== false,
        'Unified map editor is missing canonical Site point controls'
    );

    $assert(
        strpos($page, 'data-map-mode-button="area"') === false,
        'Legacy Area tab must not replace canonical Resource mode'
    );

    foreach (['data-resource-point-panel', 'data-resource-point-target', 'data-resource-map-pick',
        'data-resource-point-latitude', 'data-resource-point-longitude', 'data-resource-point-save',
        'data-resource-point-remove', 'data-resource-point-discard'] as $control) {
        $assert(strpos($page, $control) !== false, 'Unified map editor is missing Resource control: ' . $control);
    }

    $assert(
        strpos($endpoint, "'save_resource_point'") !== false
        && strpos($endpoint, "'clear_resource_point'") !== false
        && strpos($endpoint, 'llama_place_map_resource_pin(') !== false
        && strpos($endpoint, 'llama_place_map_resource_points(') !== false,
        'Map endpoint does not support canonical Resource point persistence and removal'
    );

    $assert(
        strpos($script, "editorMode === 'resource'") !== false
        && strpos($script, "'save_resource_point'") !== false
        && strpos($script, "'clear_resource_point'") !== false,
        'Resource mode is not wired to point persistence and removal'
    );

    $assert(
        strpos($page, 'Site pricing classes') === false
        && strpos($page, '<h2>Rates</h2>') === false
        && strpos($page, 'pricing-rates.js') === false
        && strpos($page, 'pricing-site-classes.js') === false,
        'Pricing controls are still exposed in the map editor'
    );

    $assert(
        strpos($endpoint, "if (\$action === 'save_site_point')") !== false
        && strpos($endpoint, 'llama_place_map_api_sites') !== false,
        'Map endpoint does not support canonical Site point persistence'
    );

    $assert(
        strpos($endpoint, "llama_place_map_features(\$db, \$placeId, true, true)") !== false
        && strpos($endpoint, "\$ratesInput = (array) (\$existingFeature['rates'] ?? [])") !== false
        && strpos($endpoint, "\$siteClassesInput = (array) (\$existingFeature['site_classes'] ?? [])") !== false,
        'Map save no longer preserves pricing that this editor does not control'
    );

    $assert(
        strpos($script, "'createPricing'") === false
        && strpos($script, "'createSiteFields'") === false,
        'Unified map editor still requires retired pricing/Site-polygon modules'
    );

    $assert(
        strpos($script, "editorMode === 'site'") !== false
        && strpos($script, "action:\n                            'save_site_point'") !== false,
        'Site mode is not wired to point persistence'
    );

    $assert(
        strpos($script, "editorMode === 'place'\n                                ? 'place_boundary'") !== false,
        'Place mode must save a Place boundary, never fallback to a Camping Area'
    );
});

$check('Armed map pin placement takes priority over saved shapes and markers', static function () use ($assert): void {
    $script = file_get_contents(dirname(__DIR__) . '/js/place-map-editor.js');
    $assert(is_string($script), 'Unable to inspect map editor click routing');

    $assert(
        strpos($script, "editorMode === 'site' && sitePicking") !== false
        && strpos($script, 'resourceMode() && resourcePicking') !== false
        && strpos($script, 'facilityMode() && facilityPicking') !== false
        && substr_count($script, 'L.DomEvent.stopPropagation(event);') >= 3,
        'Armed point placement must consume the click before object selection'
    );

    $guard = 'if (handlePointPlacement(event)) return;';
    $assert(
        substr_count($script, $guard) === 5
        && preg_match("/layer\\.on\\(\\s*'click',\\s*\\(event\\) => \\{\\s*if \\(handlePointPlacement\\(event\\)\\) return;/", $script) === 1
        && preg_match_all("/marker\\.on\\(\\s*'click',\\s*\\(event\\) => \\{\\s*if \\(handlePointPlacement\\(event\\)\\) return;/", $script) === 3
        && preg_match("/map\\.on\\(\\s*'click',\\s*\\(event\\) => \\{\\s*if \\(handlePointPlacement\\(event\\)\\) return;/", $script) === 1,
        'Boundary, Site, attached Resource, nearby Resource and background clicks must route placement before selection'
    );
});

$check('Place-linked Resources use compact cards below the Site browser', static function () use ($assert): void {
    $root = dirname(__DIR__);
    $page = file_get_contents($root . '/place.php');
    $stay = file_get_contents($root . '/partials/place/overnight-options.php');
    $cards = file_get_contents($root . '/partials/place/facilities.php');
    $css = file_get_contents($root . '/css/site/features/place-linked-facilities.css');
    $assert(is_string($page) && is_string($stay) && is_string($cards) && is_string($css),
        'Unable to inspect the linked Resource card layout');

    $resourceSection = strpos($stay, "'/facilities.php'");
    $siteSection = strpos($stay, 'data-stay-options-list');
    $assert(strpos($page, "'/partials/place/facilities.php'") === false
        && $siteSection !== false && $resourceSection !== false && $resourceSection > $siteSection,
        'Resources must appear below the Site browser, not above the Place gallery');
    $assert(strpos($cards, 'place-linked-facilities-grid place-campsites-list') !== false
        && strpos($cards, 'place-campsite-row place-linked-facility') !== false
        && strpos($cards, 'place-campsite-row-name') !== false
        && strpos($cards, 'place-campsite-row-summary') !== false
        && strpos($cards, '<img') === false
        && strpos($cards, 'data-explorer-resource=') !== false
        && strpos($cards, '&amp;resource=') !== false,
        'Resource cards must reuse the compact Site layout and select an inline Resource without large photos');
    $assert(strpos($page, 'site/features/place-linked-facilities.css') !== false
        && strpos($css, 'border-color: #9765cb') !== false,
        'Compact Resource cards must retain the purple Resource accent');
});

$check('Conditional Place explorer uses authorized inline Resources and independent panels', static function () use ($assert): void {
    $root = dirname(__DIR__);
    $stay = file_get_contents($root . '/partials/place/overnight-options.php');
    $tabs = file_get_contents($root . '/js/place-explorer-tabs.js');
    $resource = file_get_contents($root . '/resource.php');
    $map = file_get_contents($root . '/partials/place/map.php');
    $assert(is_string($stay) && is_string($tabs) && is_string($resource) && is_string($map),
        'Unable to inspect Place explorer tab contract');
    foreach (['place', 'sites', 'resources'] as $panel) {
        $assert(strpos($stay, 'data-explorer-panel="' . $panel . '"') !== false,
            'Missing explorer panel: ' . $panel);
    }
    $assert(strpos($tabs, 'catalogCount + mapped > 0') !== false
        && strpos($tabs, 'countResources > 0') !== false
        && strpos($tabs, 'data-explorer-tabs-report-hidden') !== false
        && strpos($tabs, 'request?.abort()') !== false,
        'Explorer tabs must be conditional and stale Resource loads must not replace the selected report');
    $assert(strpos($resource, 'hash_equals((string) $facilityParent') !== false
        && strpos($resource, "header('Location: /place.php?slug='") !== false
        && strpos($resource, 'llama_resource_report_read(db(), $resource)') !== false
        && strpos($map, 'data-explorer-resource=') !== false,
        'Linked Resource details must use the authorized Parent Place and canonical Resource report');
});

$check('Public map Place and Area colors match unified editor', static function () use ($assert): void {
    $css = file_get_contents(dirname(__DIR__) . '/css/site/features/place-map.css');
    $assert(is_string($css), 'Unable to inspect public Place map CSS');

    $assert(
        preg_match('/\\.place-map-feature--place-boundary\\s*\\{[^}]*stroke:\\s*#22c55e;[^}]*fill:\\s*#22c55e;/s', $css) === 1,
        'Public Place boundary is not green'
    );

    $assert(
        preg_match('/\\.place-map-feature--place-boundary\\s*\\{[^}]*stroke-dasharray:/s', $css) !== 1,
        'Public Place boundary still uses the old dashed treatment'
    );

    $assert(
        preg_match('/\\.place-map-feature--camping-area\\s*\\{[^}]*stroke:\\s*#9765cb;[^}]*fill:\\s*#9765cb;/s', $css) === 1,
        'Public Camping Area is not purple'
    );
    foreach (['parking-area', 'facility-area'] as $areaType) {
        $assert(
            preg_match('/\\.place-map-feature--' . $areaType . '\\s*\\{[^}]*stroke:\\s*#9765cb;[^}]*fill:\\s*#9765cb;/s', $css) === 1,
            'All Areas must retain the same purple color, including parking and facilities'
        );
    }
});

$check('M4-001 recurring Place seasons and overlap protection', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/place-report/season-definitions.php';
    $regular = llama_season_definition([
        'name' => 'Regular Season',
        'start_mmdd' => '03-20',
        'end_mmdd' => '11-15',
        'is_default' => 1,
    ]);
    $winter = llama_season_definition([
        'name' => 'Winter Season',
        'start_mmdd' => '11-16',
        'end_mmdd' => '03-19',
    ]);
    llama_seasons_validate_schedule([$regular, $winter]);
    $assert(!llama_seasons_overlap($regular, $winter), 'Adjacent seasons must not overlap');
    $assert(llama_season_contains($winter, '12-25'), 'Winter must cross New Year');
    $assert(llama_season_contains($winter, '01-01'), 'January must remain in winter');
    $assert(!llama_season_contains($winter, '03-20'), 'Winter must end before March 20');
    $assert(llama_season_for_date([$regular, $winter], '2027-01-01')['name'] === 'Winter Season', 'Wrong January season');
    $assert(llama_season_for_date([$regular, $winter], '2027-07-10')['name'] === 'Regular Season', 'Wrong July season');

    $manual = llama_season_definition(['name' => 'Weather dependent', 'is_active' => 1]);
    $assert(!llama_season_contains($manual, '12-01'), 'Undated seasons must be manual-only');
    llama_seasons_validate_schedule([$regular, $winter, $manual]);

    $rejectedOverlap = false;
    try {
        llama_seasons_validate_schedule([$regular, llama_season_definition([
            'name' => 'Conflicting winter', 'start_mmdd' => '11-10', 'end_mmdd' => '02-01',
        ])]);
    } catch (InvalidArgumentException) {
        $rejectedOverlap = true;
    }
    $assert($rejectedOverlap, 'Overlapping seasons must be rejected');

    $rejectedOneSided = false;
    try {
        llama_season_definition(['name' => 'Partial', 'start_mmdd' => '10-01']);
    } catch (InvalidArgumentException) {
        $rejectedOneSided = true;
    }
    $assert($rejectedOneSided, 'One-sided season dates must be rejected');

    $rejectedInvalidDate = false;
    try {
        llama_season_definition(['name' => 'Invalid', 'start_mmdd' => '02-30', 'end_mmdd' => '05-01']);
    } catch (InvalidArgumentException) {
        $rejectedInvalidDate = true;
    }
    $assert($rejectedInvalidDate, 'Impossible season dates must be rejected');

    $spring = llama_season_definition(['id'=>11, 'name'=>'FCFS Season', 'start_mmdd'=>'04-01', 'end_mmdd'=>'05-14']);
    $autumn = llama_season_definition(['id'=>12, 'name'=>'FCFS Season', 'start_mmdd'=>'10-01', 'end_mmdd'=>'10-31']);
    $peak = llama_season_definition(['id'=>13, 'name'=>'Peak Season', 'start_mmdd'=>'05-15', 'end_mmdd'=>'09-30']);
    llama_seasons_validate_schedule([$spring, $peak, $autumn]);
    $assert(llama_season_for_date([$spring, $peak, $autumn], '2027-04-10')['id'] === 11, 'Spring FCFS keeps its own record');
    $assert(llama_season_for_date([$spring, $peak, $autumn], '2027-10-10')['id'] === 12, 'Autumn FCFS keeps its own record');
    $rejectedDuplicateOverlap = false;
    try {
        llama_seasons_validate_schedule([$spring, array_replace($autumn, ['start_mmdd'=>'05-14'])]);
    } catch (InvalidArgumentException) {
        $rejectedDuplicateOverlap = true;
    }
    $assert($rejectedDuplicateOverlap, 'Same-name overlapping dates must still be rejected');
    $assert(llama_season_type_names() === ['peak'=>'Peak Season','off_peak'=>'Off-Peak Season','fcfs'=>'FCFS Season','closed'=>'Closed'], 'Exactly four editor choices');
    foreach (llama_season_type_names() as $name) {
        $assert(llama_season_editor_name($name) === $name, 'Canonical name is accepted');
    }
    foreach (['', 'Operating season', 'Peak Seaseon', null, ['Peak Season']] as $badName) {
        $rejected = false;
        try { llama_season_editor_name($badName); } catch (InvalidArgumentException) { $rejected = true; }
        $assert($rejected, 'Invalid editor season type is rejected');
    }
    $assert(llama_season_definition(['name'=>'Operating season'])['name']==='Operating season',
        'Legacy and evidence-backed import definitions remain readable');
});

$check('Seasonal overrides cannot change permanent Site facts', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/place-report/season-answer-contract.php';

    $assert(
        (llama_season_question_for_scope('amenity_toilets', 'place')['key'] ?? '') === 'amenity_toilets',
        'Shared toilets must support seasonal changes'
    );
    $assert(
        (llama_season_question_for_scope('amenity_showers', 'place')['key'] ?? '') === 'amenity_showers',
        'Shared showers must support seasonal changes'
    );
    $permanent = [
        'site_length_feet', 'site_width_feet', 'tent_pad_length_feet',
        'parking_surface', 'elevation_feet', 'latitude', 'longitude',
        'max_combined_length_feet', 'max_motorhome_length_feet', 'max_trailer_length_feet', 'site_number', 'site_type',
        'place_reported_operating_status', 'place_closure_began',
    ];
    foreach ($permanent as $key) {
        foreach (['place', 'area', 'site'] as $scope) {
            $blocked = false;
            try {
                llama_season_question_for_scope($key, $scope);
            } catch (InvalidArgumentException) {
                $blocked = true;
            }
            $assert($blocked, $key . ' cannot change in season ' . $scope);
        }
    }
    foreach (llama_season_allowed_question_keys() as $key) {
        $assert(
            isset(llama_report_questions()[$key]),
            'Seasonal contract refers to missing canonical question: ' . $key
        );
    }
});

$check('Campsite Pricing owns season editing outside the Place Scout Report', static function () use ($assert): void {
    $summary = file_get_contents(dirname(__DIR__) . '/admin/partials/place-summary-report.php');
    $controller = file_get_contents(dirname(__DIR__) . '/admin/campsite-pricing.php');
    $service = file_get_contents(dirname(__DIR__) . '/app/admin-campsite-pricing.php');
    $script = file_get_contents(dirname(__DIR__) . '/js/admin/campsite-pricing.js');
    $actions = file_get_contents(dirname(__DIR__) . '/app/admin-place-actions.php');
    $assert(is_string($summary) && is_string($controller) && is_string($service)
        && is_string($script) && is_string($actions), 'Active pricing/season components missing');
    $assert(str_contains($summary, '/campsite-pricing.php?place_id=')
        && !str_contains($summary, "place-report-seasons.php"),
        'Place Report must link to dedicated Campsite Pricing without embedding a retired season form');
    $assert(str_contains($controller, 'id="cpr-season-form"')
        && str_contains($controller, 'id="cpr-season-save"')
        && str_contains($controller, 'moderation_require_admin()')
        && str_contains($controller, 'moderation_verify_csrf('),
        'Dedicated season editor must have a Save form, Admin authorization, and CSRF validation');
    $assert(str_contains($controller, 'admin_cpr_save_season(')
        && str_contains($service, 'function admin_cpr_save_season(')
        && str_contains($service, 'llama_season_save(')
        && str_contains($service, 'hash_equals(admin_cpr_season_version('),
        'Season edits must pass through the locked, version-checked season service');
    $assert(str_contains($script, "action: 'save-season'")
        && str_contains($script, "csrf_token: $('csrf').value")
        && str_contains($script, 'season_version: state.seasonVersion'),
        'The active season editor must send a CSRF-checked, versioned save request');
    $assert(str_contains($actions, "if (\$action === 'save-season')") // historical route intentionally blocked
        && str_contains($actions, 'Season definitions are now edited under Admin'),
        'The retired Place Report season save must remain blocked');
});

$check('Named seasons edit only approved canonical amenities and fire rules', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/place-report/season-answer-contract.php';
    $groups = llama_season_question_groups('place');
    foreach (['campfire_allowed', 'place_charcoal_grills_allowed',
              'place_propane_fire_pits_allowed'] as $key) {
        $assert(isset($groups['Fire & cooking rules'][$key]),
            'Fire/cooking seasonal answer missing: ' . $key);
    }
    $assert(isset($groups['Services & amenities']['amenity_toilets'])
        && isset($groups['Services & amenities']['amenity_showers']),
        'Normal seasonal facilities missing');
    foreach (['site_length_feet', 'parking_surface',
              'amenity_fire_ring', 'amenity_grill', 'current_fire_restrictions_url'] as $key) {
        $assert(!in_array($key, llama_season_allowed_question_keys(), true),
            'Physical Site fact or live fire-restrictions URL cannot be seasonal: ' . $key);
    }
    $siteFields = llama_season_question_groups('site');
    $assert(isset($siteFields['Site reservations & services']['hookup_water']),
        'Individual Site seasonal water service missing');
});

$check('Dedicated Campsite Pricing controls seasonal Site availability', static function () use ($assert): void {
    $controller = file_get_contents(dirname(__DIR__) . '/admin/campsite-pricing.php');
    $service = file_get_contents(dirname(__DIR__) . '/app/admin-campsite-pricing.php');
    $script = file_get_contents(dirname(__DIR__) . '/js/admin/campsite-pricing.js');
    $actions = file_get_contents(dirname(__DIR__) . '/app/admin-place-actions.php');
    $assert(is_string($controller) && is_string($service) && is_string($script)
        && is_string($actions), 'Campsite pricing components missing');
    foreach (['available', 'reservable', 'reservation_required', 'reservation_optional', 'fcfs', 'unavailable'] as $availability) {
        $assert(str_contains($controller, 'data-availability="' . $availability . '"')
            && str_contains($service, "'" . $availability . "'"),
            'Missing current Site seasonal availability: ' . $availability);
    }
    $assert(str_contains($service, 'llama_season_save_target_answers(')
        && str_contains($service, 'site_reservation_method')
        && str_contains($service, "'campsite_record'")
        && str_contains($service, 'beginTransaction()')
        && str_contains($service, 'rollBack()'),
        'Site availability must use canonical Site identity and atomic seasonal persistence');
    $assert(str_contains($controller, 'admin_cpr_save(')
        && str_contains($controller, 'admin_cpr_save_profile('),
        'Rates & Closures must retain Site rate saves and support Place pricing profiles');
    foreach (['save', 'save-holidays', 'save-season', 'save-group', 'save-profile', 'save-report-facts', 'save-bulk-availability'] as $saveAction) {
        $assert(str_contains($controller, "'" . $saveAction . "'")
            && str_contains($script, "action: '" . $saveAction . "'"),
            'Missing Rates & Closures save action: ' . $saveAction);
    }
    $assert(!str_contains($controller, "'save-review'") && !str_contains($script, "action: 'save-review'"),
        'Retired per-Site review scheduling must not be exposed by Rates & Closures');
    $assert(str_contains($actions, 'Site availability is now managed in Campsite Pricing.')
        && str_contains($actions, 'Site availability and booking methods belong to Campsite Pricing.'),
        'Legacy Place Report forms must not overwrite dedicated Site availability');
    $assert(!str_contains($controller, 'place-season-builder.js')
        && !str_contains($controller, 'place-report-season-answers.php'),
        'Retired seasonal editor must not be loaded from Campsite Pricing');
});

$check('Rates & Closures keeps Site discounts out of the Place writer', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/admin-campsite-pricing.php';
    $fields = admin_cpr_report_fields();
    $discount = llama_report_question('discounts_available');
    $assert(is_array($discount) && $discount['type'] === 'multiselect'
        && !empty($discount['options']), 'Use the approved discounts catalog');
    foreach (['discounts_available','extra_vehicle_fee','membership_required','membership_fee','membership_url',
        'parking_entrance_required','parking_entrance_fee'] as $key) {
        $assert(!isset($fields[$key]), 'Site-only fee must not be editable through Place pricing facts: '.$key);
    }
    foreach (['reservation_required','reservation_fee'] as $key) {
        $assert(isset($fields[$key]), 'Expected approved Place fact missing: ' . $key);
    }
    $input = admin_cpr_report_input(['reservation_required' => ['state'=>'answered','value'=>false]]);
    $assert($input['reservation_required'] === false, 'Preserve explicit No');
    $assert(!isset($input['membership_fee']), 'Omitted answers must remain untouched');
    foreach ([
        ['discounts_available'=>['state'=>'answered','value'=>['senior']]],
        ['extra_vehicle_fee'=>['state'=>'answered','value'=>8]],
        ['membership_required'=>['state'=>'answered','value'=>false]],
        ['membership_fee'=>['state'=>'answered','value'=>20]],
        ['membership_url'=>['state'=>'answered','value'=>'https://example.org/membership']],
        ['parking_entrance_required'=>['state'=>'answered','value'=>false]],
        ['parking_entrance_fee'=>['state'=>'answered','value'=>5]],
        ['name'=>['state'=>'answered','value'=>'Not authorized']],
        ['reservation_url'=>['state'=>'answered','value'=>'javascript:alert(1)']],
    ] as $invalid) {
        $rejected = false;
        try { admin_cpr_report_input($invalid); } catch (InvalidArgumentException) { $rejected = true; }
        $assert($rejected, 'Reject noncanonical or unauthorized report changes');
    }
});

$check('Public seasonal answers preserve Site-specific rules and Unknown', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/place-report/season-public.php';

    $site = ['scope' => 'site', 'source' => 'campsite_record', 'id' => 25];
    $place = ['scope' => 'place', 'source' => 'place', 'id' => 12];
    $fire = llama_report_question('campfire_allowed');
    $assert(is_array($fire), 'Canonical campfire rule missing');
    $normal = [
        'campfire_allowed' => llama_place_report_current_answer_envelope(
            $fire, true, 1, $site,
            ['scope' => 'site', 'source' => 'campsite_record',
             'id' => 25, 'origin_type' => 'scoped_override']
        ),
    ];
    $placeSeason = [
        'scope' => 'place', 'target' => $place, 'answers' => [
            'campfire_allowed' => ['state' => 'answered', 'value' => 0,
                                   'approved_at' => '2026-11-05'],
        ],
    ];
    $unchanged = llama_public_season_overlay_answer_layers(
        $normal, [$placeSeason], $site
    );
    $assert($unchanged['answers']['campfire_allowed'] === $normal['campfire_allowed'],
        'Place season incorrectly erased a Site-specific normal rule');
    $assert(!isset($unchanged['sources']['campfire_allowed']),
        'Skipped override must not claim seasonal attribution');

    $siteSeason = [
        'scope' => 'site', 'target' => $site, 'answers' => [
            'campfire_allowed' => ['state' => 'answered', 'value' => 0,
                                   'approved_at' => '2026-11-05'],
        ],
    ];
    $changed = llama_public_season_overlay_answer_layers(
        $normal, [$placeSeason, $siteSeason], $site
    );
    $assert(
        ($changed['answers']['campfire_allowed']['origin']['origin_type'] ?? '') === 'seasonal_override'
        && ($changed['answers']['campfire_allowed']['origin']['scope'] ?? '') === 'site'
        && $changed['answers']['campfire_allowed']['value'] !== $normal['campfire_allowed']['value'],
        'Site season failed to override its own normal rule'
    );
    $assert(($changed['sources']['campfire_allowed']['label'] ?? '') === 'Seasonal conditions',
        'Seasonal attribution missing');

    $placeData = [
        'amenities' => ['showers' => true, 'toilet_type' => 'flush'],
        '_answer_state' => [],
    ];
    $winter = llama_public_season_project_place($placeData, [
        'amenity_showers' => ['state' => 'answered', 'value' => false],
        'amenity_toilets' => ['state' => 'answered', 'value' => 'pit'],
    ]);
    $assert(llama_place_report_get_path($winter, 'amenities.showers') === false,
        'Showers should be unavailable in winter');
    $assert(llama_place_report_get_path($winter, 'amenities.toilet_type') === 'pit',
        'Pit toilet override missing');
    $unknown = llama_public_season_project_place($winter, [
        'amenity_showers' => ['state' => 'unknown', 'value' => null],
    ]);
    $assert(in_array('amenity_showers', $unknown['_answer_state'], true),
        'Explicit seasonal Unknown not preserved');
});

$check('Season selector uses authorized existing Place and Site APIs', static function () use ($assert): void {
    $index = file_get_contents(dirname(__DIR__) . '/partials/place/scout-report/index.php');
    $catalog = file_get_contents(dirname(__DIR__) . '/api/place-campsites.php');
    $detail = file_get_contents(dirname(__DIR__) . '/api/place-campsite-detail.php');
    $browser = file_get_contents(dirname(__DIR__) . '/js/place-campsites.js');
    $assert(is_string($index) && is_string($catalog)
        && is_string($detail) && is_string($browser), 'Public season files missing');
    $calendar=file_get_contents(dirname(__DIR__).'/partials/place/operating-calendar.php');
    $yearApi=file_get_contents(dirname(__DIR__).'/api/place-operating-calendar.php');
    $assert(strpos($index,'data-scout-season-form')===false
        && strpos($index,'llama_public_season_project_place(')!==false
        && strpos($calendar,'data-calendar-season-link')!==false
        && strpos($calendar,'data-calendar-year-link')!==false,
        'Calendar must replace the report dropdown and preserve canonical projection');
    $assert(strpos($yearApi,'place_public_by_slug(')<strpos($yearApi,'/partials/place/operating-calendar.php'),
        'Calendar-only endpoint must enforce public Place visibility before rendering');
    $assert(strpos($catalog, 'llama_site_can_read(') !== false
        && strpos($catalog, 'llama_public_effective_site_schedule(') !== false,
        'Site catalog must apply visibility before seasonal status');
    $assert(strpos($detail, 'if (!$canRead)') !== false
        && strpos($detail, 'llama_public_season_site_answers(') !== false,
        'Site detail must remain Complete Access protected');
    $assert(strpos($browser, 'mode=report') !== false
        && strpos($browser, 'mode=catalog') !== false
        && strpos($browser, 'seasonQuery') !== false,
        'Site browser missing selected-season requests');
    $assert(strpos($browser, 'site?.is_closed !== true') !== false,
        'Verified Site closure precedence missing');
});

$check('Calendar date previews distinguish normal reports, closed gaps and dated seasons', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/place-report/season-public.php';
    require_once dirname(__DIR__).'/app/place-pricing.php';
    $seasons=[['id'=>22,'name'=>'Peak Season','is_active'=>1,'is_recurring'=>0,'starts_on'=>'2027-05-01','ends_on'=>'2027-10-15']];
    $today='2027-07-01';
    $normal=llama_public_season_from_schedule($seasons,'0',$today);
    $assert($normal['selected']===null && $normal['preview_date']===null,'Normal report must not auto-select a season');
    $gap=llama_public_season_from_schedule($seasons,'0',$today,'2027-01-01');
    $assert($gap['selected']===null && $gap['preview_date']==='2027-01-01'
        && llama_season_place_closed($gap['selected'],true),'Managed gap is normally closed, not a fabricated named season');
    $named=llama_public_season_from_schedule($seasons,'22',$today,'2027-05-01');
    $assert($named['selected']['id']===22 && $named['preview_date']==='2027-05-01','Named season calendar selection retains date');
    [$doc,$priceDay]=llama_pricing_public_night(llama_pricing_empty(),$named['selected'],'22',$named['preview_date']);
    $assert($priceDay==='2027-05-01' && $doc['_season_id']===22,'Selected calendar date drives published pricing');
    $invalid=llama_public_season_from_schedule($seasons,'22',$today,'2027-01-01');
    $assert($invalid['preview_date']===null && $invalid['selected']['id']===22,'Unrelated date cannot change the chosen season');
    $unknown=llama_public_season_from_schedule([],'0',$today,'2027-01-01');
    $assert(!llama_season_place_closed($unknown['selected'],false),'Unreported schedule is not an invented closure');
    $assert(llama_public_calendar_date('2027-02-30')===null && llama_public_calendar_date('2200-01-01')===null,'Reject invalid or out-of-range dates');
});

$check('Bulk Site season status accepts only selected canonical Site IDs', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/place-report/season-answers.php';

    $valid = llama_season_bulk_site_ids(['26', '14', '26', '15']);
    $assert($valid === [14, 15, 26],
        'Site status selection must sort and deduplicate real database IDs');
    $assert(llama_season_bulk_site_ids(range(1, 500)) === range(1, 500),
        'Accept 500 selected canonical Site IDs');
    foreach ([
        [], ['0'], ['-1'], ['1 OR 1=1'], [['1']], [1.2],
        array_fill(0, 501, '42'),
    ] as $bad) {
        $rejected = false;
        try {
            llama_season_bulk_site_ids($bad);
        } catch (InvalidArgumentException) {
            $rejected = true;
        }
        $assert($rejected, 'Invalid or oversized seasonal Site batch was accepted');
    }
    $source = file_get_contents(dirname(__DIR__) . '/app/place-report/season-answers.php');
    $assert(is_string($source)
        && strpos($source, 'function llama_season_bulk_site_statuses(') !== false,
        'Bulk Site status writer missing');
    $assert(strpos($source, 'FROM place_campsites') !== false
        && strpos($source, 'WHERE place_id = ? AND is_active = 1') !== false,
        'Bulk Site writer must verify active Place ownership');
    $assert(strpos($source, 'target_source = ? AND target_id IN (') !== false,
        'Bulk Site writer must target canonical Site records');
    $assert(strpos($source, "if (!in_array(\$status, ['open', 'closed', 'inherit'], true))") !== false,
        'Bulk status must reject arbitrary values');
});

$check('Site pills show only grounded booking evidence', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/place-report/site-booking.php';
    $assert(llama_site_booking_ridb_reservable('TRUE')
        && llama_site_booking_ridb_reservable('Yes'),
        'Positive RIDB CampsiteReservable must support a Reservable pill');
    $assert(!llama_site_booking_ridb_reservable('False')
        && !llama_site_booking_ridb_reservable('No'),
        'Negative RIDB reservations do not prove first-come-first-served');
    $assert(llama_site_booking_method_label('reservable') === 'reservable'
        && llama_site_booking_method_label('first_come') === 'first_come',
        'Explicit Site booking methods missing');
    $assert(llama_site_booking_method_label('not_reservable') === null
        && llama_site_booking_method_label('management_only') === null,
        'Unconfirmed booking method must not create an FCFS badge');

    $api = file_get_contents(dirname(__DIR__) . '/api/place-campsites.php');
    $browser = file_get_contents(dirname(__DIR__) . '/js/place-campsites.js');
    $assert(is_string($api) && is_string($browser)
        && strpos($api, 'llama_public_site_booking_methods(') !== false
        && strpos($api, 'llama_site_can_read(') !== false,
        'Booking pills must respect filtered visible Sites');
    foreach (['place-campsite-closed-badge', 'is-first-come',
              'is-reservable', 'is-accessible'] as $badge) {
        $assert(strpos($browser, $badge) !== false,
            'Missing Site selection pill: ' . $badge);
    }

    $map = file_get_contents(dirname(__DIR__) . '/js/admin/place-map.js');
    $mapPanel = file_get_contents(dirname(__DIR__) . '/admin/partials/place-map.php');
    $assert(is_string($map) && is_string($mapPanel), 'Admin map files missing');
    $assert(strpos($map, "place_boundary:\n                    '#22c55e'") !== false
        && strpos($map, "camping_area:\n                    resourceColor") !== false
        && strpos($map, "facility_area:\n                    resourceColor") !== false
        && strpos($map, "pointToLayer:") !== false
        && strpos($map, "sharedMarkers.featureIcon(L,feature,place)") !== false,
        'Admin Place boundary green, Area points/polygons purple contract failed');
    $assert(strpos($mapPanel, 'data-admin-site-location-form') === false
        && strpos($map, 'pickSiteLocation') === false,
        'Superseded individual Site GPS editor still on Admin Place page');
});

$check('RIDB Site Info uses one canonical Loop and Type of Use group', static function () use ($assert): void {
    $groups = llama_place_report_effective_report_groups(llama_report_questions());
    $siteInfo = (array) ($groups['site_info'][1] ?? []);
    $assert(array_slice($siteInfo, 0, 3) === [
        'site_number', 'site_loop', 'site_type_of_use',
    ], 'Site Info must begin with number, Loop and Type of Use');
    foreach (['site_loop', 'site_type_of_use'] as $key) {
        $field = llama_report_question($key);
        $assert(is_array($field)
            && in_array('site', (array) ($field['report_scopes'] ?? []), true)
            && !in_array('place', (array) ($field['report_scopes'] ?? []), true)
            && (string) ($field['approved_question_group'] ?? '') === 'site_info',
            $key . ' must be an approved Site-owned canonical question');
    }

    require_once dirname(__DIR__) . '/app/place-report/campsite-baseline.php';
    $imported = [
        'site_type' => 'rv_site',
        'raw_site_type' => 'RV ONLY',
        'tent_pad' => 'No',
        'features' => [
            ['feature_key' => 'ridb_loop', 'feature_value' => 'NORT',
                'source_provider' => 'Recreation.gov / RIDB'],
            ['feature_key' => 'ridb_type_of_use', 'feature_value' => 'OVERNIGHT',
                'source_provider' => 'Recreation.gov / RIDB'],
            ['feature_key' => 'permitted_equipment', 'feature_value' => 'Tent',
                'source_provider' => 'Recreation.gov / RIDB'],
        ],
    ];
    $values = llama_place_report_campsite_imported_form_values($imported);
    $assert(($values['site_loop'] ?? '') === 'NORT'
        && ($values['site_type_of_use'] ?? '') === 'OVERNIGHT',
        'Loop and Type of Use must come from existing RIDB feature rows');
    $use = llama_report_question('site_type_of_use');
    $assert(($use['type'] ?? '') === 'select'
        && ($use['options']['DAY-USE AND OVERNIGHT'] ?? '') === 'Day-Use and Overnight',
        'Type of Use must be a dropdown that supports mixed use');
    $assert(llama_place_report_parse_answer($use, 'Day Use')['value'] === 'DAY-USE',
        'Known older Type of Use spellings must still be accepted');
    $assert(llama_place_report_answer_form_value($use, 'Local custom label') === 'Local custom label',
        'Unrecognized historical Type of Use answers remain readable');
    $assert(($values['rv_suitable'] ?? '') === '1',
        'Imported RV suitability should not be lost');
    $assert(($values['tent_camping_suitable'] ?? '') === '1',
        'RIDB permitted Tent must mark tent suitability Yes even on an RV-classified Site');
    $withoutTent = $imported;
    $withoutTent['features'] = array_values(array_filter(
        $imported['features'],
        static fn (array $f): bool => (string) $f['feature_key'] !== 'permitted_equipment'
    ));
    $withoutTentValues = llama_place_report_campsite_imported_form_values($withoutTent);
    $assert(!array_key_exists('tent_camping_suitable', $withoutTentValues),
        'RV-only classification alone must not invent Tent suitability');

    $tentPadSite = $withoutTent;
    $tentPadSite['tent_pad'] = 'Yes';
    $assert(
        (llama_place_report_campsite_imported_form_values($tentPadSite)['tent_camping_suitable'] ?? '') === '1',
        'Officially recorded Tent pad must set Tent suitability Yes'
    );
    $standard = [
        'site_type' => 'rv_site',
        'raw_site_type' => 'STANDARD NONELECTRIC',
        'features' => [],
    ];
    $standardValues = llama_place_report_campsite_imported_form_values($standard);
    $assert(($standardValues['tent_camping_suitable'] ?? '') === '1'
        && ($standardValues['rv_suitable'] ?? '') === '1'
        && !isset($standardValues['trailer_suitable']),
        'Standard Nonelectric must support Tent, RV and Trailer');
    $tentOnly = [
        'site_type' => 'tent_site',
        'raw_site_type' => 'TENT ONLY - WALK IN',
        'features' => [],
    ];
    $tentValues = llama_place_report_campsite_imported_form_values($tentOnly);
    $assert(($tentValues['tent_camping_suitable'] ?? '') === '1'
        && ($tentValues['rv_suitable'] ?? '') === '0'
        && !isset($tentValues['trailer_suitable']),
        'Tent Only walk-in Site must not approve RV or Trailer');
    $assert(llama_place_report_campsite_answers(
        $imported, ['tent_camping_suitable' => '0']
    )['tent_camping_suitable'] === '0',
        'Explicit Site-specific Admin/Scout exception must override imported Yes');
    $unofficial = $withoutTent;
    $unofficial['features'][] = [
        'feature_key' => 'permitted_equipment', 'feature_value' => 'Tent',
        'source_provider' => 'Llama Scout',
    ];
    $assert(!llama_place_report_campsite_permits_tent($unofficial),
        'Only official RIDB Tent equipment should establish imported permission');
});

$check('Site preview has no duplicate official RIDB cards', static function () use ($assert): void {
    $preview = file_get_contents(dirname(__DIR__) . '/js/place-campsite-detail-media.js');
    $catalog = file_get_contents(dirname(__DIR__) . '/api/place-campsites.php');
    $detail = file_get_contents(dirname(__DIR__) . '/api/place-campsite-detail.php');
    $browser = file_get_contents(dirname(__DIR__) . '/js/place-campsites.js');
    $model = file_get_contents(dirname(__DIR__) . '/app/place-report/target-model.php');
    $assert(is_string($preview) && is_string($catalog)
        && is_string($detail) && is_string($browser) && is_string($model),
        'Site preview/report integration files missing');
    foreach (['Official site information', 'RIDB updated', 'sourceMarkup(',
              "'ridb_reservable'"] as $old) {
        $assert(strpos($preview, $old) === false,
            'Duplicated upper RIDB detail card remains: ' . $old);
    }
    $assert(strpos($preview, 'showEquipmentInScoutReport(') !== false
        && strpos($preview, 'galleryMarkup(') !== false
        && strpos($preview, 'data-campsite-report-field="site_allowed_setups"') !== false,
        'Site photos or the canonical RIDB equipment fallback is missing');
    $assert(strpos($catalog, "'ridb_loop' => 'site_loop'") !== false
        && strpos($catalog, "'ridb_type_of_use' => 'site_type_of_use'") !== false
        && strpos($catalog, "llama_site_can_read(") !== false,
        'Public Loop and Type of Use must use only visible Sites and official facts');
    $assert(strpos($model, "'site_loop' => 'ridb_loop'") !== false
        && strpos($model, "'site_type_of_use' => 'ridb_type_of_use'") !== false,
        'RIDB feature provenance must follow canonical Site questions');
    $assert(strpos($detail, 'llama_place_report_campsite_consistency_notices(') === false
        && strpos($browser, '.scout-report-answer-conflict') === false,
        'Retired Tent permission disclaimer and conflict notice must not remain');
    $assert(strpos($catalog, 'llama_place_report_campsite_permits_tent($site)') !== false
        && strpos($catalog, "'tent_camping_suitable'] = 'Yes'") !== false,
        'Public Site catalog must use official RIDB Tent permission as Yes');
});

$check('Parent-child visibility active across canonical forms and public Site report', static function () use ($assert): void {
    $fields = llama_report_questions();
    $assert(!llama_place_report_full_inventory_review_enabled(),
        'Inventory review must be off before evaluating conditional questions');
    foreach (['tent_pad_width_feet', 'hookup_electric_service',
              'generator_prohibited', 'generator_quiet_hours_begin'] as $key) {
        $assert(!empty($fields[$key]['applicable_if']),
            'Canonical dependency missing for ' . $key);
    }

    $base = ['type' => 'developed-campground'];
    $assert(!llama_place_report_question_applicable($base, 'tent_pad_width_feet'),
        'Tent pad dimensions should not appear without Tent Pad Yes');
    $assert(llama_place_report_question_applicable(
        $base + ['tent_pad' => '1'], 'tent_pad_width_feet'
    ), 'Tent Pad Yes should reveal dimensions');
    $assert(!llama_place_report_question_applicable(
        $base + ['tent_pad' => '0'], 'tent_pad_width_feet'
    ), 'Tent Pad No should hide dimensions');

    // Current approved Site Equipment metadata gates these utility detail
    // fields on the broad Site Hookups answer. Independently reported Site
    // suitability and amenities are not converted into inferred answers.
    $hookups = $base + ['site_hookups_available' => '1'];
    $assert(llama_place_report_question_applicable($hookups, 'hookup_electric_service'),
        'Hookups Yes should reveal the approved Electric Service question');
    $hookups['site_hookups_available'] = '0';
    $assert(!llama_place_report_question_applicable($hookups, 'hookup_electric_service'),
        'Hookups No should hide Electric Service');
    $hookups['site_hookups_available'] = llama_place_report_unknown_token();
    $assert(!llama_place_report_question_applicable($hookups, 'hookup_electric_service'),
        'Unknown Hookups cannot activate a Yes-only Site child');

    $generator = $base + [
        'generator_restrictions' => '1',
        'generator_prohibited' => '0',
        'generator_quiet_hours' => '1',
    ];
    $assert(llama_place_report_question_applicable($generator, 'generator_quiet_hours_begin'),
        'Generator restrictions Yes, prohibited No, quiet hours Yes show start time');
    $generator['generator_restrictions'] = '0';
    $assert(!llama_place_report_question_applicable($generator, 'generator_quiet_hours_begin'),
        'Stale generator values cannot reveal child of an inapplicable parent');

    $form = file_get_contents(dirname(__DIR__) . '/partials/place-report/form.php');
    $browser = file_get_contents(dirname(__DIR__) . '/js/place-report-form.js');
    $section = file_get_contents(dirname(__DIR__) . '/js/place-report-section-completion.js');
    $read = file_get_contents(dirname(__DIR__) . '/partials/place-report/read-only.php');
    $detail = file_get_contents(dirname(__DIR__) . '/api/place-campsite-detail.php');
    $sites = file_get_contents(dirname(__DIR__) . '/js/place-campsites.js');
    $assert(is_string($form) && is_string($browser) && is_string($section)
        && is_string($read) && is_string($detail) && is_string($sites),
        'Some shared applicability consumers could not be inspected');
    $assert(strpos($form, '$placeReportReconciliationMode ?? false') !== false,
        'Shared Add/Update form still defaults to all-question reconciliation mode');
    $assert(strpos($browser, 'fieldContextuallyApplicable(form, field, config)') !== false
        && strpos($browser, "wrapper.hidden = !allowed") !== false
        && strpos($browser, "visited.has(key)") !== false,
        'Editable form does not evaluate canonical nested dependencies');
    $assert(strpos($section, 'applicable(form, dependency, cfg, visited)') !== false,
        'Section completion can count stale children from inapplicable parents');
    $assert(strpos($read, 'llama_place_report_question_applicable(') !== false
        && strpos($read, 'data-campsite-report-conditional="1"') !== false,
        'Public Scout Report does not hide Place/Site conditional questions');
    $assert(strpos($detail, "report_inapplicable_keys") !== false
        && strpos($sites, "inapplicable.has(key)") !== false,
        'Site switching does not reevaluate canonical child question visibility');
});

$check('Owner matrix basic and nearest-service Place type applicability', static function () use ($assert): void {
    // Question Matrix rows 8, 20, 25 and 89–97; all 24 current types.
    $allTypes = array_keys(llama_place_report_place_types());
    $assert(count($allTypes) === 24, 'Review matrix when Place type taxonomy changes');
    $counts = ['dispersed-camping', 'developed-campground', 'camping-area',
        'rv-park-resort', 'day-use', 'fairgrounds', 'membership-host',
        'private-property', 'other'];
    $regions = ['dispersed-camping', 'developed-campground', 'camping-area',
        'vehicle-pulloff', 'trailhead', 'day-use', 'other'];
    $always = ['city', 'nearest_town', 'nearest_fuel', 'nearest_ev_charging',
        'nearest_propane', 'nearest_alcohol_sales', 'nearest_grocery',
        'nearest_water', 'nearest_toilet', 'nearest_hospital'];
    foreach ($allTypes as $type) {
        $input = ['type' => $type];
        foreach (['campsite_count' => $counts, 'region' => $regions] as $key => $allowed) {
            $assert(llama_place_report_question_applicable($input, $key) === in_array($type, $allowed, true),
                $key . ' does not match matrix for ' . $type);
        }
        foreach ($always as $key) {
            $assert(llama_place_report_question_applicable($input, $key),
                $key . ' must be applicable for ' . $type);
        }
    }
});

$check('Owner matrix Operating Hours and Getting There rows 45–88', static function () use ($assert): void {
    // Workbook columns N:AK, in their original order. Enable all parents
    // first so this tests type applicability independently of answer state.
    $types = [
        'dispersed-camping', 'developed-campground', 'camping-area', 'rv-park-resort',
        'rest-area', 'scenic-overlook', 'vehicle-pulloff', 'trailhead', 'day-use',
        'public-parking', 'travel-center', 'truck-stop', 'retail-parking',
        'restaurant-parking', 'casino-parking', 'medical-office-parking',
        'hospital-parking', 'church-parking', 'fairgrounds', 'street-parking',
        'other-parking', 'membership-host', 'private-property', 'other',
    ];
    $assert($types === array_keys(llama_place_report_place_types()), 'Matrix column order changed');
    $groups = [
        ['111111111111111111111111', [
            'place_open_year_round', 'approach_road_type', 'road_surface', 'road_width', 'approach_road_condition', 'approach_overhead_obstacles', 'sedan_accessible', 'high_clearance_recommended', 'four_wheel_drive_recommended', 'approach_turnaround_available', 'best_months', 'seasonal_closure', 'season_begins', 'season_ends', 'heat_season_risk', 'hurricane_risk', 'monsoon_risk', 'tornado_risk', 'mud_season_risk', 'snow_risk', 'approach_winter_maintenance', 'approach_snow_chains',
        ]],
        ['011111111111111111101111', [
            'place_open_24_hours', 'place_opening_time', 'place_closing_time',
        ]],
        ['111111011111111111101111', [
            'place_entrance_gate', 'place_gate_access_type', 'place_gate_opening_time', 'place_gate_closing_time',
        ]],
        ['111111110000000000111011', [
            'approach_permit_required',
        ]],
        ['111111110000000000111111', [
            'approach_fee_required', 'approach_road_fee',
        ]],
        ['111011110000000000111111', [
            'approach_road_hazards', 'approach_deep_ruts', 'rocks', 'washboards', 'potholes', 'mud_risk', 'steep_grades', 'drop_off_exposure',
        ]],
        ['111111111000000000000111', [
            'approach_gate_present', 'approach_gate_access_type', 'approach_gate_opens', 'approach_gate_closes',
        ]],
    ];
    $parents = [
        'place_open_24_hours' => '0',
        'place_entrance_gate' => '1',
        'place_gate_access_type' => 'scheduled',
        'approach_fee_required' => '1',
        'approach_road_hazards' => ['approach_deep_ruts', 'rocks', 'washboards',
            'potholes', 'mud_risk', 'steep_grades', 'drop_off_exposure'],
        'sedan_accessible' => '0',
        'seasonal_closure' => '1',
        'approach_gate_present' => '1',
        'approach_gate_access_type' => 'scheduled',
    ];
    foreach ($types as $index => $type) {
        $input = ['type' => $type] + $parents;
        foreach ($groups as [$mask, $keys]) {
            foreach ($keys as $key) {
                $assert(isset(llama_report_questions()[$key]), 'Missing matrix question: ' . $key);
                $assert(llama_place_report_question_applicable($input, $key) === ($mask[$index] === '1'),
                    $key . ' does not match workbook for ' . $type);
            }
        }
    }
    $base = ['type' => 'developed-campground'] + $parents;
    $cases = [
        ['place_open_24_hours', '1', ['place_opening_time', 'place_closing_time']],
        ['place_entrance_gate', '0', ['place_gate_access_type', 'place_gate_opening_time', 'place_gate_closing_time']],
        ['place_gate_access_type', 'always_open', ['place_gate_opening_time', 'place_gate_closing_time']],
        ['approach_fee_required', '0', ['approach_road_fee']],
        ['approach_road_hazards', ['none'], ['approach_deep_ruts', 'rocks', 'washboards', 'potholes', 'mud_risk', 'steep_grades', 'drop_off_exposure']],
        ['sedan_accessible', '1', ['high_clearance_recommended', 'four_wheel_drive_recommended']],
        ['seasonal_closure', '0', ['season_begins', 'season_ends']],
        ['approach_gate_present', '0', ['approach_gate_access_type', 'approach_gate_opens', 'approach_gate_closes']],
        ['approach_gate_access_type', 'always_open', ['approach_gate_opens', 'approach_gate_closes']],
    ];
    foreach ($cases as [$parent, $inactive, $children]) {
        foreach ([$inactive, '', llama_place_report_unknown_token()] as $value) {
            $input = $base;
            $input[$parent] = $value;
            foreach ($children as $child) {
                $assert(!llama_place_report_question_applicable($input, $child),
                    $child . ' visible after changing or clearing ' . $parent);
            }
        }
    }
});

$check('Owner matrix Basic, Location and Amenities rows 6–44', static function () use ($assert): void {
    // Column N through AK, in workbook order. These expected masks were
    // transcribed from the actual owner-completed spreadsheet.
    $types = [
        'dispersed-camping', 'developed-campground', 'camping-area', 'rv-park-resort',
        'rest-area', 'scenic-overlook', 'vehicle-pulloff', 'trailhead', 'day-use',
        'public-parking', 'travel-center', 'truck-stop', 'retail-parking',
        'restaurant-parking', 'casino-parking', 'medical-office-parking', 'hospital-parking',
        'church-parking', 'fairgrounds', 'street-parking', 'other-parking',
        'membership-host', 'private-property', 'other',
    ];
    $assert($types === array_keys(llama_place_report_place_types()), 'Matrix column order changed');
    $groups = [
        ['111111111111111111111111', [
            'type', 'name', 'description', 'latitude', 'longitude', 'elevation_feet', 'road',
            'city', 'county', 'state', 'land_type', 'land_manager',
        ]],
        ['111100001000000000100111', [
            'campsite_count',
        ]],
        ['111000111000000000000001', [
            'region',
        ]],
        ['011111011111111111100111', [
            'contact_phone', 'contact_email', 'contact_website_url',
        ]],
        ['011111001000000000100111', [
            'facility_map_url',
        ]],
        ['011101001000000000100111', [
            'contact_reservations_url',
        ]],
        ['011100001000000000100111', [
            'contact_related_links',
        ]],
        ['111111111000000000100111', [
            'activities',
        ]],
        ['011111011011000000000111', [
            'amenity_showers',
        ]],
        // Owner-approved correction.
        ['011111011011000000100111', [
            'amenity_toilets',
        ]],
        ['011111011111000000000111', [
            'amenity_potable_water', 'amenity_trash', 'amenity_dump_station',
            'amenity_picnic_shelter',
        ]],
        ['011111111111111111111111', [
            'amenity_wifi',
        ]],
        ['011111001011000000000111', [
            'amenity_laundry', 'amenity_dishwashing_station',
        ]],
        ['011111001111000000000111', [
            'amenity_playground', 'amenity_dog_park',
        ]],
        ['011111001000000000000111', [
            'amenity_amphitheater',
        ]],
        ['111100001000000000000111', [
            'amenity_campground_host',
        ]],
        ['111100000000000000000101', [
            'amenity_camp_store',
        ]],
        ['111111111111111111111111', [
            'amenity_trailhead', 'amenity_river_access', 'amenity_lake_access',
            'amenity_fishing_pier',
        ]],
    ];
    $catalog = llama_report_questions();
    foreach ($types as $index => $type) {
        foreach ($groups as [$mask, $keys]) {
            foreach ($keys as $key) {
                $assert(isset($catalog[$key]), 'Missing matrix question: ' . $key);
                $assert(llama_place_report_question_applicable(['type' => $type], $key) === ($mask[$index] === '1'),
                    $key . ' does not match workbook for ' . $type);
            }
        }
    }
});

$check('Owner matrix Site Info, Parking and Site Amenities', static function () use ($assert): void {
    // Excel columns N:AK; row 174 is deferred pending cross-scope parent checks.
    $types = [
        'dispersed-camping', 'developed-campground', 'camping-area', 'rv-park-resort',
        'rest-area', 'scenic-overlook', 'vehicle-pulloff', 'trailhead', 'day-use',
        'public-parking', 'travel-center', 'truck-stop', 'retail-parking',
        'restaurant-parking', 'casino-parking', 'medical-office-parking', 'hospital-parking',
        'church-parking', 'fairgrounds', 'street-parking', 'other-parking',
        'membership-host', 'private-property', 'other',
    ];
    $assert($types === array_keys(llama_place_report_place_types()), 'Matrix column order changed');
    $groups = [
        ['111110001000000000001111', [
            'site_number',
        ]],
        ['011100001000000000000111', [
            'site_loop', 'site_hookups_available', 'hookup_electric_service', 'hookup_water',
            'hookup_sewer',
        ]],
        ['111111111010000000001111', [
            'site_type_of_use',
        ]],
        ['111111111000000000100111', [
            'tent_camping_suitable',
        ]],
        ['111111111111111111111111', [
            'rv_suitable', 'ground_condition', 'levelness', 'parking_grade',
            'parking_surface', 'turnaround_space', 'parking_clearance_feet',
            'leveling_required', 'parking_notes',
        ]],
        ['111100101000000000101111', [
            'capacity_size_rating',
        ]],
        ['011100001000000000101111', [
            'max_people',
        ]],
        ['011100111000000000101111', [
            'vehicle_capacity',
        ]],
        ['111100111000000000101111', [
            'site_length_feet', 'site_width_feet',
        ]],
        ['111111111100000000111111', [
            'overhead_clearance_feet',
        ]],
        ['111111111111111111101111', [
            'back_in', 'pull_through',
        ]],
        ['111111111000000000001111', [
            'parking_size', 'parking_length_feet',
        ]],
        ['011111111111111111111111', [
            'max_combined_length_feet', 'max_motorhome_length_feet', 'max_trailer_length_feet',
        ]],
        ['111100001000000000000111', [
            'amenity_fire_ring', 'amenity_lantern_post', 'site_potable_water', 'tent_pad',
            'tent_pad_width_feet', 'tent_pad_length_feet',
        ]],
        ['111110001000000000000111', [
            'amenity_grill',
        ]],
        // Owner-approved correction.
        ['111111001000000000100111', [
            'amenity_picnic_table',
        ]],
        ['011101011000000000000111', [
            'amenity_bear_box',
        ]],
        ['111111111000000000000111', [
            'site_lake_access', 'site_river_access',
        ]],
        ['011111111000000000000111', [
            'site_trail_access', 'site_amenities_notes',
        ]],
    ];
    $catalog = llama_report_questions();
    foreach ($types as $index => $type) {
        $input = ['type' => $type, 'site_hookups_available' => '1', 'tent_pad' => '1'];
        foreach ($groups as [$mask, $keys]) {
            foreach ($keys as $key) {
                $assert(isset($catalog[$key]), 'Missing matrix question: ' . $key);
                $assert(llama_place_report_question_applicable($input, $key) === ($mask[$index] === '1'),
                    $key . ' does not match workbook for ' . $type);
            }
        }
    }
    foreach ([
        'tent_pad' => ['tent_pad_length_feet', 'tent_pad_width_feet'],
        'site_hookups_available' => ['hookup_electric_service', 'hookup_water', 'hookup_sewer'],
    ] as $parent => $children) {
        foreach (['0', '', llama_place_report_unknown_token()] as $value) {
            $input = ['type' => 'developed-campground', $parent => $value];
            foreach ($children as $child) {
                $assert(!llama_place_report_question_applicable($input, $child),
                    $child . ' visible after changing or clearing ' . $parent);
            }
        }
    }
});

$check('Owner matrix Fees and Reservations and Rules and Restrictions', static function () use ($assert): void {
    // Workbook rows 112–125 and 223–251, columns N:AK.
    $types = [
        'dispersed-camping', 'developed-campground', 'camping-area', 'rv-park-resort',
        'rest-area', 'scenic-overlook', 'vehicle-pulloff', 'trailhead', 'day-use',
        'public-parking', 'travel-center', 'truck-stop', 'retail-parking',
        'restaurant-parking', 'casino-parking', 'medical-office-parking', 'hospital-parking',
        'church-parking', 'fairgrounds', 'street-parking', 'other-parking',
        'membership-host', 'private-property', 'other',
    ];
    $assert($types === array_keys(llama_place_report_place_types()), 'Matrix column order changed');
    $groups = [
        ['111100011110000000101111', [
            'reservation_required', 'reservation_fee',
        ]],
        ['011100011010000000100101', [
            'membership_required', 'membership_fee', 'membership_url',
        ]],
        ['011111011110000000111111', [
            'parking_entrance_required', 'parking_entrance_fee',
        ]],
        ['011100001010000000100111', [
            'check_in_required', 'check_in_begins', 'check_out_required', 'checkout_ends',
        ]],
        ['011111011111000000100111', [
            'discounts_available',
        ]],
        ['111111111111111111111111', [
            'overnight_camping_allowed', 'stay_limit_days', 'pets_allowed',
            'dogs_required_to_be_leashed', 'current_fire_restrictions_url',
            'pack_it_in_pack_it_out', 'drone_use_legal', 'place_additional_rules',
        ]],
        ['111111111000000000100111', [
            'dispersed_camping_allowed',
        ]],
        ['111111011000000000100111', [
            'designated_sites_only',
        ]],
        ['111111111111000000001111', [
            'generator_restrictions', 'generator_prohibited', 'generator_quiet_hours',
            'generator_quiet_hours_begin', 'generator_quiet_hours_end',
            'generator_run_restrictions', 'generator_max_run_hours',
            'generator_restriction_details',
        ]],
        ['011111111111000000001111', [
            'place_quiet_hours', 'place_quiet_hours_begin', 'place_quiet_hours_end',
        ]],
        ['111100001000000000000111', [
            'campfire_allowed', 'collecting_firewood',
        ]],
        ['111111111000000000000111', [
            'place_charcoal_grills_allowed', 'place_propane_fire_pits_allowed',
        ]],
        ['111100111000000000000111', [
            'fire_activity_permit_url',
        ]],
        ['111111111000000000000001', [
            'food_storage_required',
        ]],
        ['111101111111111111111111', [
            'place_alcohol_permitted',
        ]],
        ['111100101000000000000111', [
            'target_shooting_allowed',
        ]],
    ];
    $catalog = llama_report_questions();
    $parents = [
        'reservation_required' => '1',
        'membership_required' => '1',
        'parking_entrance_required' => '1',
        'check_in_required' => '1',
        'check_out_required' => '1',
        'pets_allowed' => '1',
        'generator_restrictions' => '1',
        'generator_prohibited' => '0',
        'generator_quiet_hours' => '1',
        'generator_run_restrictions' => '1',
        'place_quiet_hours' => '1',
        'campfire_allowed' => '1',
        'drone_use_legal' => '2',
    ];
    foreach ($types as $index => $type) {
        $input = ['type' => $type] + $parents;
        foreach ($groups as [$mask, $keys]) {
            foreach ($keys as $key) {
                $assert(isset($catalog[$key]), 'Missing matrix question: ' . $key);
                $assert(llama_place_report_question_applicable($input, $key) === ($mask[$index] === '1'),
                    $key . ' does not match workbook for ' . $type);
            }
        }
    }
    $base = ['type' => 'developed-campground'] + $parents;
    $cases = [
        ['reservation_required', '0', ['reservation_fee']],
        ['membership_required', '0', ['membership_fee', 'membership_url']],
        ['parking_entrance_required', '0', ['parking_entrance_fee']],
        ['check_in_required', '0', ['check_in_begins']],
        ['check_out_required', '0', ['checkout_ends']],
        ['pets_allowed', '0', ['dogs_required_to_be_leashed']],
        ['generator_restrictions', '0', ['generator_prohibited', 'generator_quiet_hours',
            'generator_quiet_hours_begin', 'generator_quiet_hours_end', 'generator_run_restrictions',
            'generator_max_run_hours', 'generator_restriction_details']],
        ['generator_prohibited', '1', ['generator_quiet_hours', 'generator_quiet_hours_begin',
            'generator_quiet_hours_end', 'generator_run_restrictions', 'generator_max_run_hours']],
        ['generator_quiet_hours', '0', ['generator_quiet_hours_begin', 'generator_quiet_hours_end']],
        ['generator_run_restrictions', '0', ['generator_max_run_hours']],
        ['place_quiet_hours', '0', ['place_quiet_hours_begin', 'place_quiet_hours_end']],
        ['campfire_allowed', '0', ['collecting_firewood']],
    ];
    foreach ($cases as [$parent, $inactive, $children]) {
        foreach ([$inactive, '', llama_place_report_unknown_token()] as $value) {
            $input = $base;
            $input[$parent] = $value;
            foreach ($children as $child) {
                $assert(!llama_place_report_question_applicable($input, $child),
                    $child . ' visible after changing or clearing ' . $parent);
            }
        }
    }
    $input = $base;
    $input['campfire_allowed'] = '2';
    $assert(!llama_place_report_question_applicable($input, 'collecting_firewood'),
        'Permit required is not the explicit Yes trigger for collecting firewood');
    $input = $base;
    $input['drone_use_legal'] = '0';
    $assert(!llama_place_report_question_applicable($input, 'fire_activity_permit_url'),
        'Permit URL should remain hidden without a matching permit answer');
    $input['generator_prohibited'] = '1';
    $assert(llama_place_report_question_applicable($input, 'generator_restriction_details'),
        'Restriction details must remain available when generators are prohibited');
});

$check('Owner matrix Setting, Connectivity and Sensory rows 126–137 and 176–212', static function () use ($assert, $assertNoAnswerDependencies): void {
    // Transcribed from the owner-completed Question Matrix, columns N:AK.
    $types = [
        'dispersed-camping', 'developed-campground', 'camping-area', 'rv-park-resort',
        'rest-area', 'scenic-overlook', 'vehicle-pulloff', 'trailhead', 'day-use',
        'public-parking', 'travel-center', 'truck-stop', 'retail-parking',
        'restaurant-parking', 'casino-parking', 'medical-office-parking', 'hospital-parking',
        'church-parking', 'fairgrounds', 'street-parking', 'other-parking',
        'membership-host', 'private-property', 'other',
    ];
    $assert($types === array_keys(llama_place_report_place_types()), 'Matrix column order changed');
    $expectedGroups = [
        'setting' => [
            'landscape_primary', 'environment_water_nearby', 'landscape_details',
            'landscape_views', 'environment_wildlife_activity', 'critter_activity',
            'environment_bug_nuisance', 'environment_open_sky', 'environment_sun_exposure',
            'environment_shade', 'tree_cover', 'environment_notes',
        ],
        'connectivity_public' => [
            'connectivity_overall', 'connectivity_att', 'connectivity_t_mobile',
            'connectivity_verizon', 'connectivity_other_cell', 'site_wifi_rating', 'connectivity_satellite',
            'connectivity_services_tested', 'connectivity_starlink_note',
        ],
        'daytime' => [
            'daytime_social_interaction', 'daytime_noise', 'daytime_traffic',
            'daytime_crowds', 'daytime_privacy', 'daytime_light_pollution',
            'daytime_sensory_comfort', 'felt_safe_daytime_rating',
        ],
        'nighttime' => [
            'nighttime_social_interaction', 'nighttime_noise', 'nighttime_traffic',
            'nighttime_crowds', 'nighttime_privacy', 'nighttime_light_pollution',
            'nighttime_sensory_comfort', 'felt_safe_nighttime_rating',
        ],
        'specific_sensory' => [
            'sensory_dust_from_traffic', 'sensory_generator_noise', 'sensory_aircraft_noise',
            'sensory_train_noise', 'sensory_dog_barking', 'sensory_wildlife_noise',
            'sensory_wind_noise', 'sensory_strong_odors', 'sensory_smoke_risk',
            'road_exposure', 'sensory_visual_exposure', 'sensory_predictability',
            'sensory_summary',
        ],
    ];
    $catalog = llama_report_display_questions();
    $approved = llama_place_report_approved_question_groups();
    foreach ($expectedGroups as $group => $keys) {
        $assert(($approved[$group][1] ?? []) === $keys, 'Approved group differs from matrix: ' . $group);
        foreach ($keys as $key) {
            $assert(isset($catalog[$key]), 'Missing matrix question: ' . $key);
            $assert(($catalog[$key]['report_scopes'] ?? []) === ['site'], 'Observation lost Site ownership: ' . $key);
            if ($key === 'site_wifi_rating') {
                foreach ($types as $type) {
                    $assert(llama_place_report_question_applicable(['type'=>$type,'amenity_wifi'=>'1'], $key) === ($type !== 'dispersed-camping'), 'WiFi type mask differs for ' . $type);
                }
                continue;
            }
            $assertNoAnswerDependencies($catalog[$key], 'Observation gained an answer dependency: ' . $key);
            foreach ($types as $type) {
                $expected = !($key === 'connectivity_overall' && $type === 'public-parking');
                $assert(llama_place_report_question_applicable(['type' => $type], $key, true) === $expected,
                    $key . ' does not match workbook for ' . $type);
            }
        }
    }
});

$check('Owner matrix Accessibility, Safety, Experience, Notes, History and Site WiFi', static function () use ($assert): void {
    // Workbook rows 149–157, 174, 213–222 and 252–274.
    $types = [
        'dispersed-camping', 'developed-campground', 'camping-area', 'rv-park-resort',
        'rest-area', 'scenic-overlook', 'vehicle-pulloff', 'trailhead', 'day-use',
        'public-parking', 'travel-center', 'truck-stop', 'retail-parking',
        'restaurant-parking', 'casino-parking', 'medical-office-parking', 'hospital-parking',
        'church-parking', 'fairgrounds', 'street-parking', 'other-parking',
        'membership-host', 'private-property', 'other',
    ];
    $assert($types === array_keys(llama_place_report_place_types()), 'Matrix column order changed');
    $groups = [
        ['011111111111111111111111', [
            'site_accessible',
        ]],
        ['011111001000000000100111', [
            'accessible_picnic_table',
        ]],
        ['111111111111111111111111', ['amenity_accessible_restrooms']],
        ['111111111111111111111111', [
            'wheelchair_friendly', 'mobility_device_friendly', 'step_free_access',
            'flat_walking_surface', 'walking_distance_from_vehicle', 'accessibility_notes',
            'experience_sunrise_view', 'experience_sunset_view',
            'experience_overall_scenery', 'experience_stargazing',
            'experience_sensory_retreat', 'experience_quiet_evening',
            'recommended_remote_work', 'recommended_overnight_stop',
            'recommended_extended_stay', 'recommended_solo_travel', 'recommended_families',
            'recommended_large_groups', 'not_recommended_for', 'experience_summary',
            'scout_note_1', 'scout_note_2', 'scout_note_3', 'visited_at',
            'visit_length_of_stay', 'visit_setup_types',
        ]],
        ['111111110000000000001011', [
            'warning_possible_downed_trees',
        ]],
        ['111111111000000000101111', [
            'fall_hazard',
        ]],
        ['111111111000000000001111', [
            'cliff_exposure', 'wildlife_risk', 'wildfire_risk', 'flash_flood_risk',
            'rockfall_risk',
        ]],
        ['100001111110000000011011', [
            'traffic_hazard',
        ]],
        ['111101110000000000011111', [
            'warning_blind_turn_traffic_nearby',
        ]],
        ['111000110000000000001111', [
            'emergency_access',
        ]],
        ['011100001000000000000011', [
            'site_rating', 'condition_rating', 'location_rating',
        ]],
        ['111111111111111111111111', [
            'site_wifi_rating',
        ]],
    ];
    $catalog = llama_report_questions();
    $parents = ['amenity_picnic_table' => '1', 'amenity_toilets' => 'flush', 'amenity_wifi' => '1'];
    // Independent workbook masks for the three parents. A child marked Yes
    // is still hidden if its parent is marked No for that Place type.
    $parentMasks = [
        'accessible_picnic_table' => '111111001000000000100111',
        'amenity_accessible_restrooms' => '011111011011000000100111',
        'site_wifi_rating' => '011111111111111111111111',
    ];
    foreach ($types as $index => $type) {
        $input = ['type' => $type] + $parents;
        foreach ($groups as [$mask, $keys]) {
            foreach ($keys as $key) {
                $assert(isset($catalog[$key]), 'Missing matrix question: ' . $key);
                $typeEligible = true;
                foreach ((array) ($catalog[$key]['applicable_if'] ?? []) as $rule) {
                    if (($rule['field'] ?? '') === 'type') {
                        $typeEligible = $typeEligible && llama_place_report_applicability_rule_matches($input, $rule);
                    }
                }
                $assert($typeEligible === ($mask[$index] === '1'), $key . ' type mask differs for ' . $type);
                $expected = $typeEligible && (!isset($parentMasks[$key]) || $parentMasks[$key][$index] === '1');
                $assert(llama_place_report_question_applicable($input, $key) === $expected,
                    $key . ' effective applicability differs for ' . $type);
            }
        }
    }
    $base = ['type' => 'developed-campground'] + $parents;
    foreach ([
        'accessible_picnic_table' => ['amenity_picnic_table', '0'],
        'amenity_accessible_restrooms' => ['amenity_toilets', 'no'],
        'site_wifi_rating' => ['amenity_wifi', '0'],
    ] as $child => [$parent, $negative]) {
        foreach ([$negative, '', llama_place_report_unknown_token()] as $value) {
            $input = $base;
            $input[$parent] = $value;
            $assert(!llama_place_report_question_applicable($input, $child), $child . ' visible after clearing or negating parent');
        }
    }
    foreach (['pit', 'flush', 'portable', 'present_unknown_type'] as $toilet) {
        $input = $base;
        $input['amenity_toilets'] = $toilet;
        $assert(llama_place_report_question_applicable($input, 'amenity_accessible_restrooms'), 'Recorded toilet presence must reveal accessibility');
    }
    // Owner approved independence from official designation on all types.
    foreach ($types as $type) {
        foreach (['0', '1', '', llama_place_report_unknown_token()] as $value) {
            $assert(llama_place_report_question_applicable(['type' => $type, 'site_accessible' => $value], 'wheelchair_friendly'),
                'Wheelchair question incorrectly depends on official designation for ' . $type);
        }
    }
    foreach (['scenic-overlook', 'fairgrounds'] as $type) {
        $assert(llama_place_report_question_applicable(['type' => $type], 'amenity_picnic_table'),
            'Approved Picnic Table parent must be applicable at ' . $type);
        $assert(llama_place_report_question_applicable(['type' => $type, 'amenity_picnic_table' => '1'], 'accessible_picnic_table'),
            'Picnic Table Yes must reveal Accessible Picnic Table at ' . $type);
        $assert(!llama_place_report_question_applicable(['type' => $type, 'amenity_picnic_table' => '0'], 'accessible_picnic_table'),
            'Picnic Table No must hide accessibility child at ' . $type);
    }
    $assert(llama_place_report_question_applicable(['type' => 'fairgrounds'], 'amenity_toilets'),
        'Approved Shared Toilets parent must be applicable at fairgrounds');
    $assert(llama_place_report_question_applicable(['type' => 'fairgrounds', 'amenity_toilets' => 'flush'], 'amenity_accessible_restrooms'),
        'Recorded toilet must reveal Accessible Toilet at fairgrounds');
    $assert(!llama_place_report_question_applicable(['type' => 'fairgrounds', 'amenity_toilets' => 'no'], 'amenity_accessible_restrooms'),
        'No toilets must hide Accessible Toilet at fairgrounds');
});

$check('Owner matrix additional registry rows 275–294 preserve activation boundaries', static function () use ($assert): void {
    $types = [
        'dispersed-camping', 'developed-campground', 'camping-area', 'rv-park-resort',
        'rest-area', 'scenic-overlook', 'vehicle-pulloff', 'trailhead', 'day-use',
        'public-parking', 'travel-center', 'truck-stop', 'retail-parking',
        'restaurant-parking', 'casino-parking', 'medical-office-parking', 'hospital-parking',
        'church-parking', 'fairgrounds', 'street-parking', 'other-parking',
        'membership-host', 'private-property', 'other',
    ];
    $assert($types === array_keys(llama_place_report_place_types()), 'Matrix column order changed');
    $catalog = llama_report_questions();
    $raw = llama_place_report_fields();
    foreach ([
        'contact_mailing_address' => '011111101111111111100111',
        'site_reservation_method' => '011101111110000000000111',
        'site_accommodation_type' => '111111111111111111111111',
        'site_allowed_setups' => '111111111111111111111111',
    ] as $key => $mask) {
        $assert(isset($catalog[$key]), 'Approved additional field missing: ' . $key);
        foreach ($types as $i => $type) {
            $assert(llama_place_report_question_applicable(['type' => $type], $key) === ($mask[$i] === '1'),
                $key . ' does not match workbook for ' . $type);
        }
    }
    // Hike-in Distance is retired despite row 278's Yes mask. Do not revive
    // duplicate legacy distance fields without explicit owner resolution.
    foreach ([
        'double_driveway', 'hike_in_distance_feet', 'trailer_suitable',
        'warning_motorized_recreation_traffic', 'place_accessible',
        'approach_access_restrictions',
    ] as $key) {
        $assert(!isset($raw[$key]) && !isset($catalog[$key]),
            'Retired registry field reactivated: ' . $key);
    }
    foreach ([
        'connectivity_starlink_tested', 'connectivity_amazon_leo_tested',
        'place_reported_operating_status', 'place_closure_reason', 'place_closure_began',
        'place_expected_reopening', 'place_closure_source_url', 'place_closure_review_date',
        'place_closure_notes', 'example_key',
    ] as $key) {
        $assert(!isset($catalog[$key]), 'Non-question or workflow-only field became an active question: ' . $key);
    }
    // Closure reporting has a separate verification workflow; no retirement.
    $assert(isset($raw['place_reported_operating_status'], $raw['place_closure_reason']),
        'Closure evidence workflow definitions must remain available');
});

$check('Owner matrix Facility and Resource definitions rows 295–374 remain correctly scoped', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/resource-experience.php';
    require_once dirname(__DIR__) . '/app/resource-report-service-questions.php';
    $catalog = llama_report_questions();
    $types = array_keys(llama_place_report_place_types());
    $areaKeys = [
        'facility_operational_status', 'facility_fee', 'facility_hours', 'facility_seasonal',
        'facility_lighting', 'facility_maintenance_notes', 'facility_approach_obstacles',
        'facility_toilet_count', 'facility_accessible_stall', 'facility_handwashing_sink',
        'facility_sink_running_water', 'facility_soap', 'facility_hand_drying',
        'facility_restroom_privacy', 'facility_restroom_ventilation',
        'facility_shower_stalls', 'facility_shower_pressure', 'facility_shower_cost',
        'facility_timed_shower', 'facility_changing_area', 'facility_accessible_shower',
        'facility_shower_storage', 'facility_water_year_round',
        'facility_vehicle_fill_access', 'facility_hose_length', 'facility_water_test_posted',
        'facility_washer_count', 'facility_dryer_count', 'facility_wash_cost',
        'facility_dry_cost', 'facility_payment_methods', 'facility_detergent',
        'facility_dump_rinse_water', 'facility_dump_separate_potable',
        'facility_dump_rv_access', 'facility_dump_fee', 'facility_pool_heated',
        'facility_pool_lifeguard', 'facility_pool_depth', 'area_site_count', 'area_surface',
        'area_night_lighting', 'area_maneuvering_difficulty', 'area_shade', 'area_notes',
        'facility_accessible', 'facility_cleanliness', 'facility_condition',
        'facility_dryers_operational', 'facility_hot_water', 'facility_shower_privacy',
        'facility_washers_operational', 'facility_water_flow', 'facility_water_threaded',
    ];
    foreach ($areaKeys as $key) {
        $assert(isset($catalog[$key]), 'Missing approved Facility/Area field: ' . $key);
        $assert(($catalog[$key]['report_scopes'] ?? []) === ['area'], 'Facility/Area field leaked into another scope: ' . $key);
        foreach ($types as $type) {
            $assert(llama_place_report_question_applicable(['type' => $type], $key),
                'Facility/Area field incorrectly excluded by parent Place type: ' . $key . ' / ' . $type);
        }
    }
    $serviceKeys = [
        'service_water_type', 'service_water_source_type', 'service_water_key_required', 'service_water_key_type',
        'service_water_fill_points', 'service_shower_minutes', 'service_toilet_stalls',
        'service_toilet_urinals', 'service_laundry_machine_types',
        // Owner-approved Laundry additions, December 1, 2026.
        'service_laundry_last_load', 'service_laundry_wifi',
        'service_laundry_bill_changer', 'service_laundry_staff', 'service_fuel_grades',
        'service_fuel_pumps', 'service_fuel_pay_at_pump', 'service_ice_types',
        'service_ice_bag_sizes', 'service_ice_self_serve', 'service_dump_hose_provided',
        'service_propane_method', 'service_propane_staff', 'service_ev_connectors',
        'service_ev_stalls', 'service_air_cost', 'service_air_gauge',
        'service_firewood_bundle', 'service_recycling_types', 'service_trash_dumpster',
        'service_groceries_refrigerated', 'service_access_notes',
    ];
    $definitions = llama_resource_service_question_definitions();
    $assert(array_keys($definitions) === $serviceKeys, 'Resource-only question inventory differs from workbook and approved additions');
    $manifest = llama_resource_experience_manifest();
    $seen = [];
    foreach ($manifest as $service => $groups) {
        foreach ($groups as $group => $definition) {
            foreach ($definition['questions'] as $key => $question) {
                if (isset($definitions[$key])) {
                    $seen[$key] = true;
                    $assert($question['type'] === $definitions[$key][1], 'Resource service type drift: ' . $key);
                }
            }
        }
    }
    foreach ($serviceKeys as $key) {
        $assert(isset($seen[$key]), 'Approved Resource-only question missing from Experience manifest: ' . $key);
        $assert(!isset($catalog[$key]), 'Resource-only question leaked into Place/Site/Area catalog: ' . $key);
    }
    $assert(array_keys($manifest['toilet']) === ['general', 'men', 'women', 'all_gender'],
        'Restroom groups must remain independent');
    $assert(!isset($catalog['resource_base.name'], $catalog['resource_service.service_type']),
        'Resource record metadata must not become Scout Report questions');
});

$check('Standalone Site uses read-only parent context for applicability', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/site-submissions.php';
    $answers = ['site_wifi_rating' => '4',
        'amenity_picnic_table' => '1', 'accessible_picnic_table' => '1',
        'wheelchair_friendly' => '1'];
    $context = ['type' => 'developed-campground', 'amenity_wifi' => '1', 'amenity_toilets' => 'flush'];
    $filtered = llama_site_submission_applicable_answers($answers, $context);
    $assert($filtered === $answers, 'Eligible Site observations must remain');
    foreach (['0', '', llama_place_report_unknown_token()] as $value) {
        $changed = array_replace($context, ['amenity_wifi' => $value, 'amenity_toilets' => $value]);
        $filtered = llama_site_submission_applicable_answers($answers, $changed);
        $assert(!isset($filtered['site_wifi_rating']) && isset($filtered['accessible_picnic_table']),
            'Absent shared WiFi cannot activate the rating, but Site picnic accessibility stays independent');
        $assert(isset($filtered['wheelchair_friendly']), 'Independent accessibility must remain');
    }
    $filtered = llama_site_submission_applicable_answers($answers, ['type' => 'public-parking',
        'amenity_wifi' => '1', 'amenity_toilets' => 'flush']);
    $assert(isset($filtered['site_wifi_rating']) && !isset($filtered['accessible_picnic_table']),
        'Parking can have WiFi; picnic accessibility retains the approved picnic type mask');
    $assert(isset($filtered['wheelchair_friendly']), 'Independent observation must survive type change');
    $assert(!isset(llama_site_submission_fields()['type']) && !isset(llama_site_submission_fields()['amenity_wifi'])
        && !isset(llama_site_submission_fields()['amenity_toilets']), 'Parent context must not be writable Site fields');
});

$check('Scoped Update uses effective parent answers and proposed changes', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/place-report/scoped-update-review.php';
    $effective = ['type' => 'developed-campground', 'amenity_wifi' => '1',
        'amenity_toilets' => 'flush', 'pets_allowed' => '1'];
    llama_scoped_update_assert_applicable($effective, ['site_wifi_rating' => '4', 'amenity_picnic_table' => '1', 'accessible_picnic_table' => '1',
        'dogs_required_to_be_leashed' => '1']);
    llama_scoped_update_assert_applicable(array_replace($effective, ['pets_allowed' => '0']),
        ['dogs_required_to_be_leashed' => '1', 'pets_allowed' => '1']);
    foreach ([
        [$effective, ['dogs_required_to_be_leashed' => '1', 'pets_allowed' => '0']],
        [array_replace($effective, ['amenity_wifi' => '0']), ['site_wifi_rating' => '4']],
        [array_replace($effective, ['amenity_picnic_table' => llama_place_report_unknown_token()]), ['accessible_picnic_table' => '1']],
        [array_replace($effective, ['type' => 'dispersed-camping']), ['site_wifi_rating' => '4']],
    ] as [$context, $proposed]) {
        $rejected = false;
        try { llama_scoped_update_assert_applicable($context, $proposed); }
        catch (InvalidArgumentException $exception) { $rejected = true; }
        $assert($rejected, 'Inapplicable scoped proposal accepted');
    }
    $assert($effective['pets_allowed'] === '1', 'Validation must not mutate effective context');
});

$check('Admin Site saves respect actual prospective dependencies and bulk protections', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/admin-place-sites.php';
    $yes = ['type' => 'developed-campground', 'amenity_wifi' => '1', 'pets_allowed' => '1'];
    $no = array_replace($yes, ['amenity_wifi' => '0', 'pets_allowed' => '0']);
    $proposed = ['site_wifi_rating' => '4'];
    $assert(admin_place_plan_bulk_site_answers($yes, [], [], $proposed, false, 'Site A') === $proposed,
        'Eligible bulk observation must be retained');
    $assert(admin_place_plan_bulk_site_answers($no, [], $proposed, $proposed, false, 'Site B') === [],
        'Protected imported answer is not an intended bulk write');
    $assert(admin_place_plan_bulk_site_answers($no, $proposed, [], $proposed, false, 'Site B') === [],
        'Protected override is not an intended bulk write');
    $accessible = ['site_accessible'=>'1'];
    foreach (['unknown', '', null, 'not supplied'] as $placeholder) {
        $baseline = llama_place_report_campsite_imported_form_values(['accessible_status'=>$placeholder]);
        $assert(!array_key_exists('site_accessible',$baseline),'Unverified accessibility is unanswered');
        $assert(admin_place_plan_bulk_site_answers($yes, [], $baseline, $accessible, false, 'Mapped Site') === $accessible,
            'Fill-only can mark a previously unmapped designation');
    }
    $legacy = ['site_accessible'=>llama_place_report_unknown_token()];
    $assert(admin_place_plan_bulk_site_answers($yes, [], $legacy, $accessible, false, 'Legacy Site') === $accessible,
        'Legacy imported Unknown placeholder does not block bulk fill');
    $negative = llama_place_report_campsite_imported_form_values(['accessible_status'=>'no']);
    $assert($negative === ['site_accessible'=>'0'], 'Explicit imported No remains a factual answer');
    $assert(admin_place_plan_bulk_site_answers($yes, [], $negative, $accessible, false, 'Site B') === [],
        'Fill-only protects official No');
    $assert(admin_place_plan_bulk_site_answers($yes, [], $negative, $accessible, true, 'Site B') === $accessible,
        'Explicit overwrite can correct official No');
    $assert(admin_place_plan_bulk_site_answers($yes, ['site_accessible'=>false], [], $accessible, false, 'Site B') === [],
        'Explicit recorded No remains protected');
    $assert(admin_place_plan_bulk_site_answers($yes, [], ['site_accessible'=>'1'], ['site_accessible'=>'0'], false, 'Site B') === [],
        'Explicit imported Yes remains protected');
    $assert(admin_place_plan_bulk_site_answers($no, [], [], ['dogs_required_to_be_leashed' => '1', 'pets_allowed' => '1'], true, 'Site B')
        === ['dogs_required_to_be_leashed' => '1', 'pets_allowed' => '1'], 'Parent proposal must be evaluated before child regardless of order');
    foreach ([
        [$no, [], [], $proposed],
        [$yes, [], [], ['dogs_required_to_be_leashed' => '1', 'pets_allowed' => '0']],
        [array_replace($yes, ['type' => 'dispersed-camping']), [], [], $proposed],
        [$no, [], $proposed, $proposed],
    ] as [$effective, $existing, $imported, $answers]) {
        $rejected = false;
        try { admin_place_plan_bulk_site_answers($effective, $existing, $imported, $answers, true, 'Site B'); }
        catch (InvalidArgumentException $exception) { $rejected = str_contains($exception->getMessage(), 'Site B'); }
        $assert($rejected, 'Inapplicable intended bulk write must fail with target label');
    }
    admin_place_assert_answer_applicability($no, ['site_wifi_rating'], true, 'Site B');
    $assert($no['amenity_wifi'] === '0', 'Applicability must not change recorded history');
    // G01-style day-use pavilion with real electric service. Place type
    // is not a Site answer and may be absent from the inherited values.
    $pavilion=['site_type_of_use'=>'DAY-USE','site_hookups_available'=>'1'];
    $electric=['hookup_electric_service'=>'20a'];
    foreach (['developed-campground','day-use'] as $placeType) {
        $assert(admin_place_plan_bulk_site_answers($pavilion,[],[],$electric,true,'G01',$placeType)===$electric,
            'Day-use Site with hookups accepts electrical service using parent Place type');
        $effective=admin_place_site_applicability_input(array_replace($pavilion,$electric),$placeType);
        admin_place_assert_answer_applicability($effective,array_keys($electric),false,'G01');
        $assert(llama_place_report_question_applicable($effective,'hookup_electric_service'),
            'Individual validation also accepts confirmed day-use electrical service');
    }
    $assert(admin_place_plan_bulk_site_answers(['site_type_of_use'=>'DAY-USE'],[],[],
        $electric+['site_hookups_available'=>'1'],true,'G01','developed-campground')===$electric+['site_hookups_available'=>'1'],
        'Same save may establish hookups and electrical service in any field order');
    $rejected=false;
    try {admin_place_plan_bulk_site_answers(array_replace($pavilion,['site_hookups_available'=>'0']),[],[],$electric,true,'G01','developed-campground');}
    catch (InvalidArgumentException $e) {$rejected=str_contains($e->getMessage(),'G01');}
    $assert($rejected,'Explicit No hookups remains a valid dependency guard');
    $assert(admin_place_site_applicability_input(['type'=>'other'],'developed-campground')['type']==='developed-campground',
        'Verified parent Place type takes precedence over stale inherited type');

});

$check('Public child projections filter stored inapplicable answers without altering history', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/place-report/scoped-answers.php';
    $answer = static fn ($value, $inherited = false): array => [
        'recorded' => true, 'state' => $value === llama_place_report_unknown_token() ? 'unknown' : 'answered',
        'value' => $value === llama_place_report_unknown_token() ? null : $value,
        'inherited' => $inherited, 'origin' => ['origin_type' => 'scoped_override'],
    ];
    $target = ['scope'=>'site','source'=>'campsite_record','id'=>12];
    $answers = [
        'type' => $answer('developed-campground', true),
        'amenity_wifi' => $answer(false, true),
        'amenity_toilets' => $answer('flush', true),
        'site_wifi_rating' => $answer(4),
        'amenity_picnic_table' => $answer(true),
        'accessible_picnic_table' => $answer(true),
        'wheelchair_friendly' => $answer(llama_place_report_unknown_token()),
    ];
    $sources = ['site_wifi_rating'=>['label'=>'Old observation'], 'accessible_picnic_table'=>['label'=>'Scout']];
    $projection = llama_public_scoped_report_projection($answers, $target, 'developed-campground', $sources);
    $assert(in_array('site_wifi_rating', $projection['report_inapplicable_keys'], true), 'Inherited No must hide WiFi rating');
    foreach (['report_effective_values','report_override_values','report_inherited_values','report_answer_states','report_answer_sources'] as $key) {
        $assert(!array_key_exists('site_wifi_rating', $projection[$key]), 'Hidden answer leaked into ' . $key);
    }
    $assert(isset($projection['report_effective_values']['accessible_picnic_table'], $projection['report_answer_sources']['accessible_picnic_table']),
        'Eligible inherited-service child and source must remain');
    $assert(($projection['report_answer_states']['wheelchair_friendly'] ?? '') === 'unknown',
        'Explicit Unknown remains distinct from unanswered');
    $assert(($projection['report_answer_states']['site_length_feet'] ?? '') === 'unanswered',
        'Eligible unanswered inventory must remain authoritative over legacy fallback');
    $answers['amenity_wifi'] = $answer(true, true);
    $projection = llama_public_scoped_report_projection($answers, $target, 'developed-campground', $sources);
    $assert(isset($projection['report_effective_values']['site_wifi_rating']), 'Inherited Yes restores recorded answer');
    $projection = llama_public_scoped_report_projection($answers, $target, 'dispersed-camping', $sources);
    $assert(in_array('site_wifi_rating', $projection['report_inapplicable_keys'], true), 'Verified parent type wins over stale answer context');
    $assert($answers['site_wifi_rating']['value'] === 4, 'Projection must not mutate existing answers');
    $area = ['scope'=>'area','source'=>'map_feature','id'=>7,'feature_type'=>'facility_area','facility_kind'=>'restroom'];
    $observations = ['facility_toilet_count'=>$answer(3), 'facility_shower_stalls'=>$answer(2)];
    $projection = llama_public_scoped_report_projection($observations, $area, 'developed-campground');
    $assert(isset($projection['report_effective_values']['facility_toilet_count']), 'Restroom answer should display');
    $assert(!isset($projection['report_effective_values']['facility_shower_stalls'])
        && in_array('facility_shower_stalls', $projection['report_inapplicable_keys'], true), 'Wrong-kind historical answer must not display');
    $assert($observations['facility_shower_stalls']['value'] === 2, 'Wrong-kind history remains stored');
});

$check('Published Place completeness excludes child-owned questions and respects parent context', static function () use ($assert): void {
    $data = ['type'=>'developed-campground','name'=>'Test campground',
        'amenities'=>['wifi'=>true]];
    $summary = llama_place_report_published_place_completion($data, 1);
    $excluded = ['visited_at'];
    foreach (llama_report_questions() as $key => $field) {
        if (!in_array('place', (array) ($field['report_scopes'] ?? []), true)) { $excluded[] = $key; }
    }
    $expected = llama_place_report_question_completion_summary(
        llama_place_report_scoring_input_from_data($data), 1, $excluded);
    $assert($summary === $expected, 'Published Place must use Place-only completion plus photo evidence');
    foreach ($summary['missing'] as $item) {
        foreach ($item['fields'] as $key) {
            $assert(in_array('place', llama_report_question($key)['report_scopes'], true), 'Child question counted on Place');
        }
    }
    $withChild = $data;
    $withChild['details']['cliff_exposure'] = true;
    $assert(llama_place_report_published_place_completion($withChild, 1) === $summary, 'Stored child observation cannot change Place completion');
    $assert(isset(llama_scoped_report_quick_warnings(['cliff_exposure'=>'1','connectivity_overall'=>1], 'developed-campground')['cliff_exposure']),
        'Verified parent type must restore warning even if flat context omits type');
    $assert(llama_scoped_report_quick_warnings(['type'=>'developed-campground','cliff_exposure'=>'1','connectivity_overall'=>1], 'public-parking') === [],
        'Verified parent type must suppress stale inapplicable hazards');
    $assert(llama_scoped_report_quick_warnings(['cliff_exposure'=>llama_place_report_unknown_token()], 'developed-campground') === [],
        'Unknown hazard must never create a warning');
});

$check('Place-only moderation retains provenance but excludes legacy bundled Site inventory', static function () use ($assert): void {
    $input = ['type'=>'developed-campground','name'=>'Test campground','visited_at'=>'2026-11-26',
        'amenity_wifi'=>'1','site_wifi_rating'=>'4'];
    $legacy = llama_new_place_completion_summary($input, 1, false);
    $one = llama_new_place_completion_summary($input, 1, true);
    $assert($legacy === llama_place_report_question_completion_summary($input, 1),
        'Legacy pending bundle completion must stay unchanged');
    $assert($one['total'] < $legacy['total'], 'Place-only readiness must exclude Site questions');
    $withoutChild = $input;
    unset($withoutChild['site_wifi_rating']);
    $assert(llama_new_place_completion_summary($withoutChild, 1, true) === $one,
        'A Site observation must not improve Place-only readiness');
    $withoutDate = $input;
    unset($withoutDate['visited_at']);
    $assert(in_array('Date visited', llama_new_place_completion_summary($withoutDate, 1, true)['missing_minimum'], true),
        'Visit date remains required provenance');
    $data = ['_submission_target_kind'=>'place','type'=>'dispersed-camping','name'=>'Test dispersed',
        'visited_at'=>'2026-11-26','photos'=>[['src'=>'test.jpg']]];
    $field = llama_report_question('place_opening_time');
    llama_place_report_set_path($data, $field['storage'], '08:00');
    $data['_answer_state'] = ['place_opening_time'];
    $assert(in_array('place_opening_time', llama_new_place_inapplicable_keys($data), true),
        'Stale pending operating hours must be detected');
    $failed = false;
    try { llama_new_place_assert_pending_applicability($data); }
    catch (InvalidArgumentException $exception) { $failed = true; }
    $assert($failed, 'Approval must refuse stale pending evidence');
    $clean = llama_new_place_normalize_pending_applicability($data);
    llama_new_place_assert_pending_applicability($clean);
    $assert(llama_place_report_answer_state($clean, 'place_opening_time') === 'unanswered'
        && llama_place_report_answer_state($data, 'place_opening_time') === 'unknown',
        'Pending normalization must clear stale Unknown without modifying original');
    $assert($clean['visited_at'] === $data['visited_at'] && $clean['photos'] === $data['photos'],
        'Preserve visit provenance and photo evidence');
    $bundle = $data;
    unset($bundle['_submission_target_kind']);
    $assert(llama_new_place_normalize_pending_applicability($bundle) === $bundle,
        'Legacy pending bundle must remain intact');
});

$check('Standalone Place form, draft and moderation share the eligible scoring inventory', static function () use ($assert): void {
    $fields = llama_new_place_completion_fields();
    $assert(isset($fields['visited_at']), 'External visit provenance must count in the browser inventory');
    $assert(!isset($fields['site_wifi_rating']) && !isset($fields['facility_shower_stalls']), 'Child-only questions must not count');
    $assert(!isset($fields['pets_allowed']) && !isset($fields['dogs_required_to_be_leashed']),
        'Rules are presented only on Site and must not lower Place-only completion');
    foreach ($fields as $key => $field) {
        $assert(in_array($key, ['visited_at','visit_length_of_stay'], true) || in_array('place', (array) $field['report_scopes'], true),
            'Unowned question in standalone Place scoring: ' . $key);
        $assert(empty($field['pricing_managed']), 'Non-editable pricing question in Place scoring');
    }
    foreach (llama_place_report_place_types() as $type => $label) {
        $input = ['type'=>$type,'name'=>'Example','visited_at'=>'2026-11-26',
            'pets_allowed'=>'1','dogs_required_to_be_leashed'=>'1','site_wifi_rating'=>'4'];
        $summary = llama_new_place_completion_summary($input, 1, true);
        $withoutExcluded = array_intersect_key($input, $fields);
        $assert(llama_new_place_completion_summary($withoutExcluded, 1, true) === $summary,
            'Out-of-form values must not affect Place completion for ' . $type);
        $items = llama_place_report_completion_items($input,
            array_keys(array_diff_key(llama_report_questions(), $fields)));
        $assert($summary['total'] === count($items) + 1, 'Question inventory plus photo must match for ' . $type);
        unset($input['visited_at']);
        $missingDate = llama_new_place_completion_summary($input, 1, true);
        $assert($missingDate['total'] === $summary['total']
            && $missingDate['answered'] === $summary['answered'] - 1,
            'Visit date must count exactly once for ' . $type);
    }
    $root = dirname(__DIR__);
    $form = file_get_contents($root . '/partials/place-report/form.php');
    $draft = file_get_contents($root . '/app/place-drafts.php');
    $assert(str_contains($form, '$placeReportSchemaFields = llama_new_place_completion_fields();'),
        'Shared browser schema must use the same canonical standalone inventory');
    $assert(preg_match('/llama_points_estimate_new_place\(\s*\$db,\s*\$data,\s*\$photoCount,\s*true\s*\)/', $draft) === 1,
        'Saved draft must estimate standalone Place readiness');
});

$check('Internal points reward approved answers rather than percentages', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/points.php';
    require_once dirname(__DIR__) . '/app/resource-contribution-points.php';
    $db = new class extends PDO { public function __construct() {} };
    $input = ['type'=>'developed-campground','description'=>'A campsite','sensory_summary'=>'Quiet',
        'connectivity_starlink_note'=>'Two bars','experience_summary'=>'Good shade',
        'connectivity_overall'=>'3','campsite_count'=>20,'contributor_notes'=>'Private note'];
    $keys = [];
    foreach (llama_points_scoring_items($input) as $item) {
        if ($item['answered']) $keys = array_merge($keys, $item['fields']);
    }
    foreach (['description','sensory_summary','connectivity_starlink_note','experience_summary'] as $key)
        $assert(in_array($key, $keys, true), 'Summary must earn credit: ' . $key);
    foreach (['connectivity_overall','campsite_count','contributor_notes'] as $key)
        $assert(!in_array($key, $keys, true), 'Automatic or reviewer-only field must not earn credit: ' . $key);
    $assert(llama_points_value_present(0) && llama_points_value_present(false)
        && !llama_points_value_present('') && !llama_points_value_present(['unknown']), 'Explicit zero and No are answers; blanks are not');
    $site = llama_points_estimate_scoped_update($db, $input, 'site', ['connectivity_starlink_note','experience_summary','experience_summary','connectivity_overall']);
    $assert($site['estimated_points'] === 2, 'Each direct answer counts once, excluding generated connectivity overall');
    $update = llama_points_estimate_place_update($db, $input, ['description'=>'A campsite','sensory_summary'=>'Quiet','connectivity.overall'=>'3'], 4);
    $assert($update['estimated_points'] === 2, 'Points count changed direct questions, not photos or generated values');
    $before = ['name'=>'Water','notes'=>'old','latitude'=>1,'longitude'=>2,'services'=>[],'experience'=>[]];
    $after = array_replace($before, ['notes'=>'New notes']);
    $assert(llama_resource_contribution_points(['name'=>'Water','notes'=>'New notes','coordinates'=>'1, 2'], $before, $after) === 1,
        'Unchanged Resource identity and automatic coordinates receive no credit');
});

$check('Add Place presentation uses final Visit Details and Site-only name suggestions', static function () use ($assert): void {
    $root = dirname(__DIR__);
    $place = file_get_contents($root . '/add-place.php');
    $site = file_get_contents($root . '/add-site.php');
    $form = file_get_contents($root . '/partials/place-report/form.php');
    $identity = file_get_contents($root . '/partials/place-report/site-identity-fields.php');
    $assert(empty(llama_report_question('name')['name_suggestion']), 'Place identity must never generate a suggested name');
    $assert(!str_contains($place, '/js/add-place-name.js') && str_contains($site, '/js/add-place-name.js'),
        'Name suggestion controller must load only on Add Site');
    $assert(str_contains($identity, 'data-refresh-site-name'), 'Site must provide a manual suggestion control');
    $assert(!str_contains($place, 'name="visited_at"') && str_contains($form, "foreach (['visited_at','visit_length_of_stay'] as")
        && !str_contains($form, "$" . "fieldKey === 'description'"),
        'Standalone visit details belong together after the ordinary questionnaire');
    $assert(!str_contains($place, 'data-scout-card-meter') && !str_contains($site, 'data-scout-card-meter') && strpos($place, 'data-scout-card-controls') > strpos($place, '/partials/place-report/form.php'),
        'Guided navigation required without a visible score');
});

$check('Guided Place inline answer help and outer-only accent', static function () use ($assert): void {
    $root = dirname(__DIR__);
    $form = file_get_contents($root . '/partials/place-report/form.php');
    $css = file_get_contents($root . '/css/site/features/place-report-form.css');
    $pageCss = file_get_contents($root . '/css/site/pages/add-place.css');
    $assert(substr_count($form, 'class="scout-card-answer-help"') === 1
        && str_contains($form, 'class="add-place-radio-help'),
        'Guided inline descriptions and full-view help must both exist');
    $assert(str_contains($css, '.place-report-form.is-scout-card-view .add-place-radio-help')
        && str_contains($css, '.place-report-form.is-scout-card-view .add-place-radio-option .scout-card-answer-help'),
        'Guided mode must move help into answer rows');
    $assert(str_contains($pageCss, '.place-report-form:not(.is-scout-card-view) > [data-report-main-section] > .contribution-section-body > .contribution-section {'),
        'Nested section accents must exclude guided cards');
});

$check('Shared questionnaires omit Unknown choices and retain Clear', static function () use ($assert): void {
    $root = dirname(__DIR__);
    $yesNo = file_get_contents($root . '/partials/place-report/yes-no-control.php');
    $form = file_get_contents($root . '/partials/place-report/form.php');
    foreach ([$yesNo, $form] as $renderer) {
        $assert(!str_contains($renderer, 'scout-card-unknown-symbol')
            && !str_contains($renderer, 'scout-card-unknown-label')
            && !str_contains($renderer, '? = Unknown')
            && str_contains($renderer, 'data-place-report-clear'),
            'Shared controls must omit Unknown while retaining Clear.');
    }
    $assert(str_contains($form, "require __DIR__ . '/yes-no-control.php'"),
        'Shared Yes/No renderer remains in use.');
    $assert(!llama_place_report_is_answered_input(['amenity_wifi'=>llama_place_report_unknown_token()], 'amenity_wifi')
        && llama_place_report_is_answered_input(['amenity_wifi'=>false], 'amenity_wifi')
        && llama_place_report_is_answered_input(['site_wifi_rating'=>0], 'site_wifi_rating'),
        'Unknown earns no credit, explicit No and rating zero remain answered.');
    foreach (['developed-campground', 'rv-park-resort'] as $type) {
        $input = ['type'=>$type,'amenity_wifi'=>'1','site_wifi_rating'=>llama_place_report_unknown_token()];
        $assert(!llama_place_report_question_answered($input,'site_wifi_rating'), 'Unknown rating is not a completed question.');
        $input['site_wifi_rating']='0';
        $assert(llama_place_report_question_answered($input,'site_wifi_rating'), 'Zero is a completed rating.');
    }
});

$check('Contribution intro boxes contain descriptions only', static function () use ($assert): void {
    $intro = file_get_contents(dirname(__DIR__) . '/partials/place-report/contribution-tabs.php');
    $assert(!str_contains($intro, '<h2>') && substr_count($intro, "'description' =>") === 3,
        'All three shared intro descriptions must remain without duplicate headings');
    $assert(str_contains($intro, 'either standalone or inside a Place')
        && !str_contains($intro, 'Describe an on-site Facility'),
        'The Resource description must cover both ownership options without a separate Facility intro');
});

$check('Ground elevation uses USGS then existing global fallback', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/location-elevation.php';
    $run = static function (array $responses) use ($assert): array {
        $calls = [];
        $lookup = static function (string $url, array $headers, int $timeout) use (&$calls, &$responses): ?array {
            $calls[] = $url;
            return array_shift($responses);
        };
        $result = llama_location_elevation(37.25, -107.12, $lookup);
        $assert(str_contains($calls[0], 'epqs.nationalmap.gov/v1/json?')
            && str_contains($calls[0], 'x=-107.1200000')
            && str_contains($calls[0], 'y=37.2500000')
            && str_contains($calls[0], 'units=Meters'), 'USGS coordinates and units must be correct');
        return [$result, $calls];
    };
    [$result, $calls] = $run([['value' => '2000']]);
    $assert($result === ['feet' => 6562, 'source' => 'usgs_3dep'] && count($calls) === 1,
        'USGS valid result should convert meters and avoid fallback');
    [$result, $calls] = $run([['value' => -1000000], ['elevation' => [1200]]]);
    $assert($result === ['feet' => 3937, 'source' => 'open_meteo']
        && count($calls) === 2 && str_contains($calls[1], 'api.open-meteo.com/v1/elevation?'),
        'No-data sentinel must trigger fallback');
    [$result] = $run([['value' => 0]]);
    $assert($result['feet'] === 0, 'Sea level is not missing');
    [$result] = $run([null, ['elevation' => [-20]]]);
    $assert($result['feet'] === -66, 'Below-sea-level land remains valid');
    [$result] = $run([['value' => 'NaN'], ['elevation' => [null]]]);
    $assert($result === ['feet' => null, 'source' => null], 'Both unavailable must stay unknown');
    [$result] = $run([null, null]);
    $assert($result === ['feet' => null, 'source' => null], 'Transport failures must stay unknown');
});

$check('Nearest services use named mapped records and straight-line distances', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/nearest-services.php';
    $row = static fn ($id, $name, $service, $latitude, $longitude) => [
        'id'=>$id, 'name'=>$name, 'service_type'=>$service, 'latitude'=>$latitude,
        'longitude'=>$longitude, 'parent_place_id'=>null, 'status'=>'available',
    ];
    $results = array_column(llama_nearest_service_results(37.25, -107.12, [
        $row(1, 'Far fuel', 'fuel', 37.4, -107.12),
        $row(2, 'Near fuel', 'fuel', 37.26, -107.12),
        $row(3, 'Fresh water', 'potable_water', 37.25, -107.12),
        $row(4, 'Unverified water fill', 'water_fill', 37.25, -107.12),
        $row(5, 'Too far', 'groceries', 41.25, -107.12),
        $row(6, 'Invalid coordinates', 'toilet', 99, -107.12),
    ]), null, 'key');
    $assert(count($results) === 9, 'All Nearest labels must have an explicit result state');
    $assert($results['nearest_fuel']['match']['name'] === 'Near fuel'
        && abs($results['nearest_fuel']['match']['distance_miles'] - .691) < .01,
        'Rank actual nearby named records using unrounded great-circle distance');
    $assert($results['nearest_water']['match']['resource_id'] === 3
        && $results['nearest_water']['match']['distance_miles'] === 0.0,
        'Zero-distance potable water remains valid; generic water fill is not potable');
    $assert($results['nearest_grocery']['match'] === null && $results['nearest_toilet']['match'] === null,
        'Outside-radius and invalid points cannot be suggested');
    $assert(!$results['nearest_hospital']['supported'] && $results['nearest_hospital']['match'] === null,
        'Missing service source must not invent a hospital');
    $assert(llama_nearest_distance_miles(0,179.9,0,-179.9) < 14,
        'Great-circle calculation wraps antimeridian');
});

$check('Admin Nearest Services import only fills missing canonical Place distances', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/admin-place-nearest.php';
    $service = static fn ($key, $distance) => ['key'=>$key, 'match'=>$distance === null ? null : ['distance_miles'=>$distance]];
    $payload = ['state'=>'ready', 'services'=>[
        $service('nearest_town', 3.2),
        $service('nearest_fuel', .3),
        $service('nearest_water', 0),
        $service('nearest_grocery', 20.1),
        $service('nearest_toilet', 1),
        $service('nearest_hospital', 8),
        $service('nearest_propane', null),
        $service('nearest_ev_charging', -1),
        $service('site_length_feet', 6),
    ]];
    $base = ['rules'=>['nearest_fuel'=>'5 miles'], '_answer_state'=>['nearest_toilet']];
    $current = ['nearest_hospital'=>['recorded'=>true,'state'=>'unknown']];
    $expected = ['nearest_town'=>'3.2','nearest_water'=>'0','nearest_grocery'=>'20.1'];
    $assert(admin_place_nearest_missing_inputs($payload,$base,$current) === $expected,
        'Preserve existing and explicit Unknown values in legacy and current stores; convert only valid mapped distances.');
    $assert(admin_place_nearest_missing_inputs(['state'=>'unavailable'],$base,$current) === [],
        'Failed lookup cannot write any answers.');
    $root = dirname(__DIR__);
    $ridb = file_get_contents($root . '/admin/ridb-import.php');
    $assert(strpos($ridb,'admin_place_nearest_after_import(') > strpos($ridb,'llama_ridb_useful_sync('),
        'New and repeat RIDB imports enrich after final core import.');
    $assert(str_contains(file_get_contents($root . '/admin/api/location-lookup.php'), '/api/location-lookup.php'),
        'Admin uses the same location lookup endpoint as the contributor form.');
    $assert(!str_contains(file_get_contents($root . '/partials/place-report/form.php'), 'data-admin-nearest-lookup'),
        'No redundant Nearest Services button.');
});

$check('Seasonal potable water retains the same canonical keys and legacy booleans', static function () use ($assert): void {
    foreach (['amenity_potable_water'=>'amenities.potable_water','site_potable_water'=>'details.site_potable_water'] as $key=>$storage) {
        $field = llama_report_question($key);
        $assert($field['type'] === 'select' && ($field['options'][2] ?? '') === 'Seasonal'
            && $field['storage'] === $storage, 'Seasonal option on existing ' . $key);
        foreach (['1'=>true,'0'=>false,'2'=>2] as $raw=>$value) {
            $parsed = llama_place_report_parse_answer($field, (string) $raw);
            $assert($parsed['state'] === 'answered' && $parsed['value'] === $value, 'Preserve distinct answer ' . $key . ':' . $raw);
            $assert(llama_place_report_answer_form_value($field,$value) === (string)$raw, 'Round trip form value');
        }
        $assert(llama_place_report_parse_answer($field,llama_place_report_unknown_token())['state'] === 'unknown', 'Unknown remains distinct');
    }
});

$check('Public nearest details supplement matching approved distance answers', static function () use ($assert): void {
    require_once dirname(__DIR__) . '/app/nearest-services.php';
    $match = ['name'=>'Example Fuel','distance_miles'=>2.37];
    $assert(llama_nearest_public_match_label($match,'2 miles') === 'Example Fuel (2.4 mi)', 'Named precise distance');
    $assert(llama_nearest_public_match_label($match,'5 miles') === null, 'Do not attach contradictory match');
    $assert(llama_nearest_public_match_label($match,'2.37 mi') !== null, 'Exact authored distance retains its named match');
    $assert(llama_nearest_public_match_label($match,'2.38 mi') === null, 'Do not attach a different exact distance');
    $assert(llama_nearest_public_match_label(null,'2 miles') === null, 'No invented match');
    $assert(llama_nearest_public_match_label(['name'=>'Nearby water','distance_miles'=>.027],'1 mile') === 'Nearby water (0.027 mi)', 'Short distance remains accurate');
    $assert(llama_nearest_public_match_label(['name'=>'Market','distance_miles'=>25.3],'Over 20 miles') === 'Market (25.3 mi)', 'Exact long distance');
    $root = dirname(__DIR__);
    $page = file_get_contents($root . '/partials/place/scout-report/index.php');
    $assert(str_contains($page, 'if ($placeReportCanViewCommunity && empty($isDemoScoutReport)'), 'Precise details gated by existing access');
    $readOnly = file_get_contents($root . '/partials/place-report/read-only.php');
    $assert(str_contains($readOnly,'scout-report-nearest-match') && !str_contains($readOnly,'Download reference data'), 'Compact public answer with no export link');
    $assert(str_contains(file_get_contents($root . '/terms.php'),'/api/osm-nearest-data.php'), 'ODbL reference data remains available');
});

$check('Standalone Place stay is contribution metadata, not a child Site', static function () use ($assert): void {
    $data = llama_place_report_build_data(['name'=>'Visit example','type'=>'developed-campground',
        'visited_at'=>'2026-11-26','visit_length_of_stay'=>'overnight']);
    llama_new_place_assert_single_target($data);
    $assert(llama_new_place_require_visit_length($data)==='overnight', 'Retain selected stay');
    $data['experience']['visit_length_of_stay']=47;
    $assert(llama_new_place_require_visit_length($data)==='47', 'Accept any valid whole-day stay, not only the old dropdown');
    $assert(llama_place_report_visit_length_value('47')==='47', 'The shared visit parser keeps the numeric length');
    $answers = llama_place_report_submission_answers($data);
    $assert(!isset($answers['place_answers']['visit_length_of_stay']), 'Stay never published to Place current answers');
    $rejected = false;
    try { llama_new_place_require_visit_length(['name'=>'Legacy']); } catch (InvalidArgumentException) { $rejected=true; }
    $assert($rejected, 'New contributor report must require length');
});

$check('Precise input capacity and distance validation', static function () use ($assert): void {
    $field=llama_report_question('vehicle_capacity');
    $assert(llama_place_report_parse_answer($field,'11')['value']===11,'New 11 is exact');
    $assert(llama_place_report_parse_answer($field,'10+')['value']==='10+','Historical bucket does not invent an exact count');
    $assert(llama_place_report_campsite_imported_form_values(['max_vehicles'=>37])['vehicle_capacity']==='37','Imported capacities must never be capped');
    $field=llama_report_question('nearest_fuel');
    $assert(llama_place_report_parse_answer($field,'0.27')['value']===0.27,'Exact distance');
    $assert(llama_place_report_parse_answer($field,'0')['value']===0,'Zero distance');
    $assert(llama_place_report_parse_answer($field,'Over 20 miles')['value']==='Over 20 miles','Historical range remains a range');
    $assert(llama_place_report_values_equal('3 miles',3,$field),'Old whole-mile distance equals its new form value');
    $field=llama_report_question('site_length_feet');
    $assert(llama_place_report_parse_answer($field,'27.54')['value']===27.54,'Two decimal places survive');
    try {
        llama_place_report_parse_answer($field,'27.543');
        throw new RuntimeException('Excess precision accepted');
    } catch (InvalidArgumentException) {}
});


$check('Research Scout keeps complete structured answers when the provider splits or truncates output', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/research-scout-broad.php';
    $a=['target_id'=>0,'reference'=>'','key'=>'amenity_potable_water','value'=>'2','evidence'=>'Drinking water is seasonal.','source_url'=>''];
    $b=array_replace($a,['key'=>'amenity_toilets','value'=>'flush','evidence'=>'Flush toilets.']);
    $reply=static fn(array $parts,string $status='completed',string $reason='')=>['status'=>$status,'incomplete_details'=>['reason'=>$reason],
        'output'=>[['type'=>'message','content'=>array_map(static fn(string $t)=>['type'=>'output_text','text'=>$t],$parts)]]];
    $json=json_encode(['proposals'=>[$a,$b]],JSON_THROW_ON_ERROR);
    $decoded=llama_research_broad_decode_reply($reply([substr($json,0,40),substr($json,40)]));
    $assert($decoded['proposals']===[$a,$b] && !$decoded['partial'],'Split text should decode as a single envelope');
    $decoded=llama_research_broad_decode_reply($reply([json_encode(['proposals'=>[$a]]),json_encode(['proposals'=>[$b]])]));
    $assert($decoded['proposals']===[$a,$b] && !$decoded['partial'],'Independent complete envelopes should both survive');
    $decoded=llama_research_broad_decode_reply($reply(['{"proposals":['.json_encode($a).',{"key":"unfinished'], 'incomplete','max_output_tokens'));
    $assert($decoded['proposals']===[$a] && $decoded['partial'],'Only closed rows may survive a token-limited response');
    foreach ([$reply([$json],'incomplete','content_filter'),['status'=>'completed','output'=>[['type'=>'message','content'=>[['type'=>'refusal']]]]]] as $bad) {
        $blocked=false;
        try { llama_research_broad_decode_reply($bad); } catch (RuntimeException $e) { $blocked=true; }
        $assert($blocked,'Filtered or refused output must not be recovered');
    }
});

$check('Research Scout targets actual missing fields and preserves cached and bound web evidence', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/research-scout-enrichment.php';
    $water=llama_research_pilot_question(llama_report_question('amenity_potable_water'),'place');
    $toilets=llama_research_pilot_question(llama_report_question('amenity_toilets'),'place');
    $ctx=['name'=>'Arapaho Bay','locality'=>'Colorado','place_fields'=>['amenity_potable_water'=>$water,'amenity_toilets'=>$toilets],
        'site_fields'=>[],'targets'=>[],'ridb_ids'=>['231860'],
        'cached_sources'=>[['label'=>'Cached official facility','text'=>'Drinking water is seasonal.']]];
    $url='https://www.recreation.gov/camping/campgrounds/231860';
    $a=['target_id'=>0,'reference'=>'','key'=>'amenity_potable_water','value'=>'2','evidence'=>'Drinking water is seasonal.','source_url'=>''];
    $b=array_replace($a,['key'=>'amenity_toilets','value'=>'flush','evidence'=>'Flush toilets are provided.','source_url'=>$url]);
    $out=llama_research_broad_validate($ctx,['proposals'=>[$a,$b,array_replace($a,['key'=>'nonexistent_question']),array_replace($b,['source_url'=>'https://unlinked.example.com/'])]],[$url]);
    $assert(count($out['proposals'])===2 && $out['diagnostics']['unrecognized']===2,'Invalid rows must not destroy good ones');
    $assert(!$out['proposals'][0]['external'] && $out['proposals'][1]['broad_research'],'Cached and web attribution must remain distinct');
    $payload=llama_research_broad_payload($ctx);
    $input=json_decode($payload['input'],true);
    $assert(count($input['place_questions'])===2 && $input['cached_official_excerpts']===$ctx['cached_sources']
        && str_contains($payload['instructions'],'Place first') && $payload['max_tool_calls']===3,'Question-driven, cached-first, single bounded paid request');
    $binding=['linked'=>['231860'],'pages'=>[],'fire_pages'=>[],'models'=>[]];
    $assert(llama_research_enrichment_eligible($out['proposals'][0],$binding),'Literal cached answer can auto-save');
    $assert(llama_research_enrichment_eligible($out['proposals'][1],$binding),'Exact linked official campground answer can auto-save');
    $assert(!llama_research_enrichment_eligible(array_replace($out['proposals'][1],['source_url'=>'https://www.recreation.gov/camping/campgrounds/231861']),$binding),'Other campground cannot auto-save');
    $assert(!llama_research_enrichment_eligible(array_replace($out['proposals'][1],['source_url'=>'https://campingguide.org/arapaho-bay']),$binding),'Unbound third-party finding stays for review');
    $assert(!llama_research_enrichment_eligible(array_replace($out['proposals'][1],['visitor_observation'=>true]),$binding),'Visitor observations remain manual');
    $source=file_get_contents(dirname(__DIR__).'/admin/research-place.php');
    $assert(strpos($source,'llama_research_enrichment_cached_sites(')<strpos($source,'$result = llama_research_run_execute(')
        && strpos($source,'llama_research_run_save($db,$placeId,$runId,$result,$status)')<strpos($source,'llama_research_enrichment_apply('),
        'Save free data before paid research; save findings before applying them');
});


$check('Research Scout extracts explicit universal Site facts without buying individual Site searches', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/research-scout-enrichment.php';
    $all='Each site is equipped with a picnic table, campfire ring and tent pad.';
    $none='No RV water connections or utility hookups are available.';
    $stay='You may stay up to 7 nights during a visit at this campground.';
    $assert(llama_research_universal_values($all)===['amenity_picnic_table'=>'1','amenity_fire_ring'=>'1','tent_pad'=>'1'],'All three explicit universal amenities must be extracted');
    $assert(llama_research_universal_values($none)['hookup_water']==='0','No utility hookups is an explicit negative');
    foreach (['Site 001 has a picnic table.','Most sites have picnic tables.','All sites except 001 have picnic tables.','Each site has no picnic table.','Each site has picnic tables except in Big Rock Loop.'] as $bad) {
        $assert(!llama_research_universal_values($bad),'Individual or qualified evidence must never become universal');
    }
    $siteFields=[];
    foreach (['amenity_picnic_table','amenity_fire_ring','tent_pad'] as $key) $siteFields[$key]=llama_research_pilot_question(llama_report_question($key),'site');
    $placeFields=[];
    foreach (['overnight_camping_allowed','stay_limit_days'] as $key) $placeFields[$key]=llama_research_pilot_question(llama_report_question($key),'place');
    $ctx=['name'=>'Arapaho Bay','locality'=>'Colorado','place_fields'=>$placeFields,'site_fields'=>$siteFields,'targets'=>[],
        'ridb_ids'=>['231860'],'cached_sources'=>[['label'=>'Cached RIDB facility description (facility #231860)','text'=>$all.' '.$stay]]];
    $rows=llama_research_broad_cached_rows($ctx);
    $assert(count($rows)===5,'One literal facility passage yields three shared Site and two Place facts');
    $result=llama_research_broad_validate($ctx,['proposals'=>$rows],[]);
    $assert(count($result['proposals'])===5,'All exact supported facts survive canonical validation');
    $site=array_values(array_filter($result['proposals'],static fn(array $p):bool=>$p['scope']==='all_sites'));
    $assert(count($site)===3 && count(llama_research_review_proposals($result))===5,'Shared findings are stored once, not once per Site');
    $binding=['linked'=>['231860'],'pages'=>[],'fire_pages'=>[],'models'=>[]];
    $assert(llama_research_enrichment_eligible($site[0],$binding),'Cached explicit universal fact can auto-save');
    $url='https://www.recreation.gov/camping/campgrounds/231860';
    $web=array_replace($rows[0],['source_url'=>$url]);
    $webResult=llama_research_broad_validate($ctx,['proposals'=>[$web]],[$url]);
    $assert(count($webResult['proposals'])===1 && llama_research_enrichment_eligible($webResult['proposals'][0],$binding),'Exact linked official campground evidence can auto-save');
    $assert(!llama_research_enrichment_eligible(array_replace($webResult['proposals'][0],['source_url'=>'https://www.recreation.gov/camping/campgrounds/231861']),$binding),'Unrelated facility is not automatically applied');
    $assert(!llama_research_broad_cached_rows(array_replace($ctx,['ridb_ids'=>['231860','231861']])),'Multi-facility Places cannot receive global Site defaults from one record');
    $assert(!llama_research_broad_cached_rows(array_replace($ctx,['cached_sources'=>[['label'=>'Existing Place description','text'=>$all.' '.$stay]]])),'Manually edited description does not count as verified imported evidence');
    $bad=array_replace($web,['evidence'=>'Site 001 has a picnic table.']);
    $assert(!llama_research_broad_validate($ctx,['proposals'=>[$bad]],[$url])['proposals'],'Single-Site evidence cannot be promoted to all Sites');
    $payload=llama_research_broad_payload($ctx);
    $input=json_decode($payload['input'],true);
    $assert(count($input['universal_site_questions'])===3 && str_contains($payload['instructions'],'Maximum Consecutive Stay'),'Prompt includes exact universal inventory and reservation rules tab');
});


$check('Published carrier averages fill unanswered Site fields without creating observation votes', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/research-scout-enrichment.php';
    foreach (['0.0'=>0,'0.5'=>0,'0.6'=>1,'1.5'=>1,'1.6'=>2,'2.5'=>2,'2.6'=>3,'3.5'=>3,'3.6'=>4,'4.0'=>4] as $raw=>$score)
        $assert(llama_research_coverage_score((string)$raw)===$score,'Carrier threshold '.$raw);
    foreach (['4.1','5','-1','1.55','NaN',''] as $bad)
        $assert(llama_research_coverage_score($bad)===null,'Unsupported published value is not invented');
    $url='https://www.recreation.gov/camping/campgrounds/231860?tab=ratings';
    $ctx=['name'=>'Fixture','locality'=>'Colorado','place_fields'=>[],'site_fields'=>[],'targets'=>[],
        'ridb_ids'=>['231860'],'research_coverage'=>array_keys(llama_research_coverage_carriers())];
    $row=['target_id'=>-3,'key'=>'connectivity_verizon','reference'=>'Verizon','value'=>'{"average":"2.5","reports":214}',
        'source_url'=>$url,'evidence'=>'Verizon (214 reviews) 2.5 - Some Coverage'];
    $out=llama_research_broad_validate($ctx,['proposals'=>[$row]],[$url]);
    $assert(count($out['proposals'])===1,'Exact aggregate must be accepted');
    $p=$out['proposals'][0];
    $assert($p['scope']==='all_sites' && $p['value']==='2' && $p['published_reports']===214,'Raw published value and count retained, score mapped to canonical Site field');
    $assert(llama_research_coverage_proposal_valid($p,['231860']) && !llama_research_coverage_proposal_valid($p,['231861']),'Current facility identity required');
    $assert(!llama_research_broad_validate($ctx,['proposals'=>[$row]],[])['proposals'],'Source must be returned by provider');
    $assert(!llama_research_broad_validate($ctx,['proposals'=>[array_replace($row,['source_url'=>str_replace('ratings','seasons',$url)])]],[str_replace('ratings','seasons',$url)])['proposals'],'Wrong tab cannot supply carrier data');
    $proposals=llama_research_review_proposals($out);
    $states=array_fill_keys(array_keys($proposals),['decision'=>'approved']);
    $model=['label'=>'Site 1','values'=>[],'overrides'=>[],'baseline'=>[],'imported'=>[],'place_type'=>'developed-campground','ridb_facility_ids'=>['231860']];
    $recorded=array_replace($model,['label'=>'Site 2','values'=>['connectivity_verizon'=>'5']]);
    $plan=llama_research_apply_site_plan([1=>$model,2=>$recorded],$proposals,$states);
    $assert($plan['write_count']===1 && $plan['writes'][1]['connectivity_verizon']['value']==='2' && !isset($plan['writes'][2]),'Fill blank Site ratings only; recorded values protected');
    $assert(!llama_research_apply_site_plan([1=>array_replace($model,['ridb_facility_ids'=>['999']])],$proposals,$states)['write_count'],'Relinked campground blocks application');
    $encoded=json_decode(llama_research_run_encode($out),true);
    $assert($encoded['proposals'][0]['published_average']==='2.5','Original aggregate survives audit snapshot');
});

$check('Base Pricing in broad research prefers exact Seasons tab and keeps categories and fees separate', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/research-scout-broad.php';
    $url='https://www.recreation.gov/camping/campgrounds/231860?tab=seasons';
    $agency='https://www.fs.usda.gov/r02/arp/recreation/arapaho-bay-campground';
    $ctx=['name'=>'Fixture','locality'=>'Colorado','place_fields'=>[],'site_fields'=>[],'targets'=>[],
        'ridb_ids'=>['231860'],'research_base_pricing'=>true,'official_web_pages'=>[['url'=>$agency]]];
    $single=['target_id'=>-2,'key'=>'base_nightly_rate','reference'=>'Single Site','value'=>'29','evidence'=>'Single Site: $29 per night.','source_url'=>$url];
    $double=array_replace($single,['reference'=>'Double Site','value'=>'58','evidence'=>'Double Site: $58 per night.']);
    $fallback=array_replace($single,['value'=>'25','evidence'=>'Single Site: $25 per night.','source_url'=>$agency]);
    $range=array_replace($single,['evidence'=>'Single Site: $29-$58 per night.']);
    $extra=array_replace($single,['evidence'=>'Single Site: additional $29 per night.']);
    $seasonal=array_replace($single,['evidence'=>'Single Site: $29 per night during summer.']);
    $out=llama_research_broad_validate($ctx,['proposals'=>[$fallback,$single,$double,$range,$extra,$seasonal]],[$url,$agency]);
    $assert(count($out['base_rate_proposals'])===2 && $out['diagnostics']['unrecognized']===3,'Exact base rates only; preferred official source per category');
    $rates=array_column($out['base_rate_proposals'],null,'target');
    $assert($rates['Single Site']['amount_min']==='29' && $rates['Double Site']['amount_min']==='58','Independent published rates, no multiplication');
    $doc=llama_pricing_empty();
    $doc=llama_research_rates_rate_row($rates['Single Site'],$doc,[]);
    $doc=llama_research_rates_rate_row($rates['Double Site'],$doc,[]);
    $assert($doc['rows'][0]['price']===29.0 && $doc['rows'][1]['price']===58.0,'Findings reach real canonical Base Pricing rows');
    $encoded=json_decode(llama_research_run_encode($out),true);
    $assert(count($encoded['base_rate_proposals'])===2,'Paid response retains rates before applying');
    $payload=llama_research_broad_payload($ctx);
    $input=json_decode($payload['input'],true);
    $assert($input['seasons_pages']===[$url] && $payload['max_tool_calls']===3,'Pricing uses exact tab within original research call limit');
});


$check('Free official text scan extracts published carrier aggregates and exact rates without a provider call', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/research-scout-free.php';
    $base='https://www.recreation.gov/camping/campgrounds/231860';
    $ctx=['name'=>'Fixture','locality'=>'Colorado','place_fields'=>[],'site_fields'=>[],'targets'=>[],
        'ridb_ids'=>['231860'],'research_coverage'=>array_keys(llama_research_coverage_carriers()),'research_base_pricing'=>true];
    $text="Mobile Coverage\nVerizon (214 reviews)\n2.5 - Some Coverage\nT-Mobile (106 reviews)\n1.2 - Major Issues\nSprint (8 reviews)\n0.5 - Major Issues\nAT&T (95 reviews)\n2.2 - Some Coverage\nSort by: Most Recent";
    $out=llama_research_free_result($ctx,$base.'?tab=ratings',$text);
    $assert(array_column($out['proposals'],'value','key')===['connectivity_verizon'=>'2','connectivity_att'=>'2','connectivity_t_mobile'=>'1','connectivity_other_cell'=>'0'],'Published aggregates map into all four existing Site keys');
    $assert($out['estimated_microusd']===0 && $out['web_calls']===0 && $out['free_source_scan'],'Free text must not use the AI provider');
    $rates=llama_research_free_result($ctx,$base.'?tab=seasons',"Single Site: \$29 per night\nDouble Site: \$58 per night\nGroup Site: \$40-\$80 per night\nSingle Site: \$35 per night on weekends");
    $assert(count($rates['base_rate_proposals'])===2 && $rates['base_rate_proposals'][0]['amount_min']==='29' && $rates['base_rate_proposals'][1]['amount_min']==='58','Only complete exact unconditional rate rows are imported');
    $bad=false;
    try { llama_research_free_result($ctx,'https://www.recreation.gov/camping/campgrounds/999?tab=ratings',$text); } catch (InvalidArgumentException $e) { $bad=true; }
    $assert($bad,'Another facility cannot be selected');
    $assert(!llama_research_free_result($ctx,$base.'?tab=ratings',"Verizon (214 reviews) 2.5")['proposals'],'No aggregate section means no carrier import');
    $rejected=llama_research_broad_validate($ctx,['proposals'=>[['target_id'=>-3,'reference'=>'Verizon','key'=>'connectivity_verizon','value'=>'{"average":"2.5","reports":214}','evidence'=>'Verizon (214 reviews) 2.5','source_url'=>$base.'?tab=ratings']]],[]);
    $assert($rejected['diagnostics']['returned']===1 && $rejected['diagnostics']['rejection_reasons']['coverage_not_supported_or_bound']===1
        && !$rejected['broad_research']['exact_ratings_source_returned'],'Distinguish returned but rejected rows from no rows');
    $encoded=json_decode(llama_research_run_encode($out),true);
    $assert($encoded['free_source_scan']===true,'Persist scan provenance');
});


$check('Unified importer sends mixed supplied evidence in one request and keeps web opt-in', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/research-scout-unified.php';
    $ctx=['name'=>'Fixture','locality'=>'Colorado','place_fields'=>['amenity_toilets'=>llama_research_pilot_question(llama_report_question('amenity_toilets'),'place')],
        'site_fields'=>[],'targets'=>[],'ridb_ids'=>['231860'],'research_coverage'=>array_keys(llama_research_coverage_carriers()),
        'research_base_pricing'=>true,'supplied_text'=>'Vault toilets are provided.','screenshot_images'=>[['mime'=>'image/jpeg','base64'=>'fixture-image']]];
    $local=llama_research_unified_payload($ctx,false);
    $web=llama_research_unified_payload($ctx,true);
    $assert(!isset($local['tools']) && $web['max_tool_calls']===3,'Web tools are optional, never silently enabled');
    $assert($local['input'][0]['content'][3]['image_url']==='data:image/jpeg;base64,fixture-image','Text and image use the same request');
    $assert(isset($local['text']['format']['schema']['properties']['proposals'],$local['text']['format']['schema']['properties']['rows']),'One output schema handles questions and rich rate rows');
    $toilet=['target_id'=>0,'reference'=>'','key'=>'amenity_toilets','value'=>'pit','evidence'=>'Vault toilets are provided.','source_url'=>'supplied:0'];
    $coverage=['target_id'=>-3,'reference'=>'Verizon','key'=>'connectivity_verizon','value'=>'{"average":"2.5","reports":214}','evidence'=>'Verizon (214 reviews) 2.5','source_url'=>'supplied:1'];
    $rate=['kind'=>'rate','target'=>'Standard Nonelectric','capacity'=>'single','season_name'=>'Peak Season','start'=>'2027-01-01','end'=>'2027-12-31',
        'date_kind'=>'dated','unit'=>'night','base'=>'29','weekend'=>'2','weekend_mode'=>'additional','holiday'=>'','holiday_mode'=>'unspecified',
        'maximum_nights'=>null,'maximum_reservations'=>null,'weekdays'=>[],'holiday_events'=>[],'holiday_block'=>'unspecified','effective_from'=>'','effective_through'=>'',
        'source_index'=>1,'evidence'=>'Standard Nonelectric $29 per night + $2 weekend','notes'=>''];
    $out=llama_research_unified_validate($ctx,['proposals'=>[$toilet,$coverage,array_replace($toilet,['evidence'=>'Invented evidence.']),array_replace($coverage,['source_url'=>'supplied:99'])],'rows'=>[$rate]],[]);
    $assert(count($out['proposals'])===2 && $out['diagnostics']['unrecognized']===2,'Reject unsupported text or nonexistent image references');
    $byKey=array_column($out['proposals'],null,'key');
    $assert($byKey['amenity_toilets']['value']==='pit' && !$byKey['amenity_toilets']['external'],'Supplied text is not attributed to a fabricated web URL');
    $assert($byKey['connectivity_verizon']['scope']==='all_sites' && $byKey['connectivity_verizon']['value']==='2','Aggregate goes into existing Site fields');
    $assert(count(llama_research_review_proposals($out))===2,'Saved proposals are reviewable');
    $assert(!llama_research_enrichment_eligible($byKey['amenity_toilets'],['linked'=>['231860'],'pages'=>[],'fire_pages'=>[],'models'=>[]])
        && !llama_research_enrichment_eligible($byKey['connectivity_verizon'],['linked'=>['231860'],'pages'=>[],'fire_pages'=>[],'models'=>[]]),'Supplied evidence requires human review');
    $assert($out['rate_screenshot_draft'][0]['weekday_total']==='29.00' && $out['rate_screenshot_draft'][0]['weekend_total']==='31.00','Reuse exact pricing validator and surcharge logic');
    $encoded=llama_research_run_encode($out+['screenshot_images'=>$ctx['screenshot_images'],'supplied_text'=>$ctx['supplied_text']]);
    $assert(!str_contains($encoded,'fixture-image') && json_decode($encoded,true)['unified_import'],'Save the validated draft, not original uploads');
    $page=file_get_contents(dirname(__DIR__).'/admin/research-place.php');
    $assert(str_contains($page,'name="screenshots[]"') && str_contains($page,'name="source_text"') && str_contains($page,'name="import_mode"') && str_contains($page,'research-rate-draft-results.php'),'One input and review page');
});


$check('Arapaho Bay visible screenshot tables recover all four carriers and all four dated rate rows', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/research-scout-unified.php';
    // Manually transcribed from the user's two production screenshots.
    // This is an extraction-to-write regression, not a live vision API test.
    $prices="Peak Season | 2027-05-14 | 2027-09-18\nStandard Nonelectric | \$29.00\nStandard Nonelectric | \$58.00\nTent Only Nonelectric | \$29.00\nRV Nonelectric | \$29.00";
    $coverage="Mobile Coverage\nVerizon (214 reviews) 2.5\nT-Mobile (106 reviews) 1.2\nSprint (8 reviews) 0.5\nAT&T (95 reviews) 2.2";
    $ctx=['name'=>'Arapaho Bay','locality'=>'Colorado','place_fields'=>[],'site_fields'=>[],'targets'=>[],
        'ridb_ids'=>['231860'],'research_coverage'=>array_keys(llama_research_coverage_carriers()),'research_base_pricing'=>false,
        'screenshot_images'=>[['mime'=>'image/png','base64'=>'price-image-fixture'],['mime'=>'image/png','base64'=>'coverage-image-fixture']]];
    $captures=[['source_index'=>0,'text'=>$prices],['source_index'=>1,'text'=>$coverage]];
    $payload=llama_research_unified_payload($ctx,false);
    $assert(!isset($payload['tools']) && $payload['text']['format']['schema']['required'][0]==='table_captures','Capture images before processing questionnaire; no web search');
    $content=$payload['input'][0]['content'];
    $assert($content[2]['image_url']==='data:image/png;base64,price-image-fixture'
        && $content[4]['image_url']==='data:image/png;base64,coverage-image-fixture'
        && str_contains($content[5]['text'],'Questionnaire inventory'),'Both images in the real provider payload before inventory');
    $reply=static fn(string $body,string $status='completed',string $reason='')=>['status'=>$status,'incomplete_details'=>['reason'=>$reason],
        'output'=>[['type'=>'message','content'=>[['type'=>'output_text','text'=>$body]]]]];
    $decoded=llama_research_unified_decode($reply(json_encode(['table_captures'=>$captures,'proposals'=>[],'rows'=>[]])));
    $out=llama_research_unified_validate($ctx,$decoded,[]);
    $assert($out['diagnostics']['supplied_images']===2 && $out['diagnostics']['captured_tables']===2,'Both screenshots acknowledged and captured');
    $assert(array_column($out['proposals'],'value','key')===['connectivity_verizon'=>'2','connectivity_att'=>'2','connectivity_t_mobile'=>'1','connectivity_other_cell'=>'0'],'All four carrier averages converted, including explicit zero');
    $assert(count($out['rate_screenshot_draft'])===4 && array_column($out['rate_screenshot_draft'],'weekday_total')===['29.00','58.00','29.00','29.00'],'All four table rates recovered even when detailed extraction returns nothing');
    $assert(array_column($out['rate_screenshot_draft'],'start')===array_fill(0,4,'2027-05-14') && array_column($out['rate_screenshot_draft'],'end')===array_fill(0,4,'2027-09-18'),'Exact dated peak rate window preserved');
    $assert(array_slice(array_column($out['rate_screenshot_draft'],'capacity'),0,2)===['single','double'],'Comparable standard rates correctly paired');
    $assert($out['rate_screenshot_draft'][0]['weekend_total']===null,'Unknown weekend fees remain unknown');
    $proposals=llama_research_review_proposals($out);
    $states=array_fill_keys(array_keys($proposals),['decision'=>'approved']);
    $model=['label'=>'Site','values'=>[],'overrides'=>[],'baseline'=>[],'imported'=>[],'place_type'=>'developed-campground','ridb_facility_ids'=>['231860']];
    $models=array_fill(1,79,$model);
    $plan=llama_research_apply_site_plan($models,$proposals,$states);
    $expected=llama_place_report_rating_min()===0?316:237;
    $assert($plan['write_count']===$expected,'All valid carrier answers on 79 blank Site records; legacy scale must reject explicit zero rather than change it');
    $models[1]['values']['connectivity_verizon']='5';
    $assert(llama_research_apply_site_plan($models,$proposals,$states)['write_count']===$expected-1,'Existing Site rating stays protected');
    $truncated='{"table_captures":'.json_encode($captures).',"proposals":[{"key":"unfinished';
    $partial=llama_research_unified_decode($reply($truncated,'incomplete','max_output_tokens'));
    $assert($partial['partial'] && count(llama_research_unified_validate($ctx,$partial,[])['rate_screenshot_draft'])===4,'Preserve complete table capture on token limit');
    $empty=llama_research_unified_validate($ctx,['proposals'=>[],'rows'=>[]],[]);
    $assert(!empty($empty['web_error']),'No screenshot findings must not be reported as a successful image import');
    $paste=$prices."\n".$coverage;
    $freeCtx=array_replace($ctx,['screenshot_images'=>[],'supplied_text'=>$paste]);
    $literal=llama_research_unified_table_coverage($freeCtx,$paste,0);
    $freeOut=llama_research_unified_validate($freeCtx,['proposals'=>$literal,'rows'=>[]],[]);
    $assert(count($freeOut['proposals'])===4 && count(llama_research_unified_table_rows($paste,0))===4,'Same verified text can be processed without a paid request');
});


$check('Recreation.gov Non-Peak screenshot windows survive extraction, calendar review and exact price matching', static function () use ($assert):void {
    require_once dirname(__DIR__).'/app/research-scout-unified.php';
    // Six distinct published periods, same $15 nightly amount in each.
    // Transcribed from the administrator's source screenshot, not a model call.
    $periods=[
        ['Non-Peak Season','2026-12-01','2026-12-31'],
        ['Non-Peak Season','2027-01-01','2027-02-28'],
        ['Peak Season','2027-03-01','2027-05-31'],
        ['Non-Peak Season','2027-06-01','2027-08-31'],
        ['Peak Season','2027-09-01','2027-11-30'],
        ['Non-Peak Season','2027-12-01','2027-12-31'],
    ];
    $capture=implode("\n",array_map(static fn($p)=>implode(' | ',$p)."\nTent Only Nonelectric | \$15.00",$periods));
    $raw=llama_research_unified_table_rows($capture,0);
    $assert(count($raw)===6&&array_map(static fn($r)=>[$r['season_name'],$r['start'],$r['end']],$raw)===$periods,
        'Preserve every source label and its own dates, including hyphens and equal rates');
    $ctx=['name'=>'Campground','locality'=>'','place_fields'=>[],'site_fields'=>[],'targets'=>[],
        'ridb_ids'=>[],'research_coverage'=>[],'research_base_pricing'=>false,
        'screenshot_images'=>[['mime'=>'image/png','base64'=>'fixture']]];
    // Detailed output may already have translated Non-Peak to Off-Peak.
    $out=llama_research_unified_validate($ctx,['proposals'=>[],
        'rows'=>[array_replace($raw[0],['season_name'=>'Off-Peak Season'])],
        'table_captures'=>[['source_index'=>0,'text'=>$capture]]],[]);
    $rows=$out['rate_screenshot_draft'];
    $assert(count($rows)===6&&array_column($rows,'weekday_total')===array_fill(0,6,'15.00'),'Recover all six without duplicating the translated detailed row');
    $doc=llama_pricing_empty();
    $plan=llama_research_screenshot_setup_plan($rows,[],$doc);
    $names=['Off-Peak Season','Off-Peak Season','Peak Season','Off-Peak Season','Peak Season','Off-Peak Season'];
    $options=array_values($plan['seasons']);
    $assert(count($options)===6&&array_column(array_column($options,'season'),'name')===$names,'All six canonical season candidates');
    $seasons=[];
    foreach ($options as $i=>$option) {
        $assert($option['kind']==='rate'&&!$option['season']['is_recurring']
            &&$option['start']===$periods[$i][1]&&$option['end']===$periods[$i][2],'Retain exact dated windows and require operating confirmation');
        $seasons[]=array_replace($option['season'],['id'=>$i+1]);
    }
    llama_seasons_validate_schedule($seasons);
    $existing=llama_research_screenshot_setup_plan($rows,[$seasons[2]],$doc);
    $assert(count($existing['seasons'])===6&&array_values($existing['seasons'])[2]['status']==='existing','Do not duplicate an already approved Peak Season');
    $sites=[['id'=>1,'site_code'=>'1','raw_site_type'=>'TENT ONLY NONELECTRIC','pricing_category'=>'single']];
    $match=llama_research_screenshot_match_plan($rows,$sites,$seasons,$doc);
    foreach ($match['rows'] as $i=>$r) {
        $assert($r['season_ids']===[$i+1]&&$r['matched']===[1]&&!$r['overlap'],'Alias matches saved canonical season and separate dated prices match homogeneous Site inventory');
    }
    $mixed=$rows;$mixed[]=array_replace($rows[0],['weekday_total'=>'30.00']);
    $held=llama_research_screenshot_match_plan($mixed,$sites,$seasons,$doc);
    $assert(!$held['rows'][0]['matched']&&!$held['rows'][6]['matched'],'Competing prices for the same window still require capacity review');
    $annual=llama_research_unified_table_rows("Non-Peak Season | 12-01 | 02-28 | annual\nTent Only Nonelectric | \$15.00",0);
    $annualPlan=llama_research_screenshot_setup_plan($annual,[],$doc);
    $assert(count($annualPlan['seasons'])===1&&reset($annualPlan['seasons'])['season']['is_recurring']===1,'Explicit annual non-peak works across New Year');
    $malformed=llama_research_unified_table_rows("Peak Season | 2027-03-01 | 2027-05-31\nNon-Peak Season | unknown | unknown\nTent Only Nonelectric | \$15.00",0);
    $assert($malformed[0]['start']===''&&$malformed[0]['date_kind']==='unspecified','Malformed header cannot inherit a prior season');
    $unknown=llama_research_screenshot_setup_plan([array_replace($raw[0],['season_name'=>'Unclassified Season']),array_replace($raw[0],['season_name'=>'Closed'])],[],$doc);
    $assert(!$unknown['seasons'],'Unknown labels and rate-only closure are never inferred');
});


$check('RIDB name-as-value amenities are affirmative site facts, not unsupported booleans', static function () use ($assert):void {
    require_once dirname(__DIR__).'/app/ridb-import.php';
    require_once dirname(__DIR__).'/app/admin-place-sites.php';
    require_once dirname(__DIR__).'/app/place-report/target-model.php';
    require_once dirname(__DIR__).'/app/ridb-answer-coverage.php';
    // Production attribute inventory: these exact cooking, fire, lantern
    // and hookup labels; the access and food storage forms exercise the
    // same bounded decoder. Each amperage is attached to its own Site.
    $attrs=[
        ['AttributeName'=>'Picnic Table','AttributeValue'=>'Picnic Table'],
        ['AttributeName'=>'GRILLS','AttributeValue'=>'Grills'],
        ['AttributeName'=>'CAMPFIRE RINGS','AttributeValue'=>'Campfire Rings'],
        ['AttributeName'=>'LANTERN POSTS','AttributeValue'=>'Lantern Posts'],
        ['AttributeName'=>'RIVER ACCESS','AttributeValue'=>'River Access'],
        ['AttributeName'=>'ELECTRIC HOOKUPS','AttributeValue'=>'Electric Hookups'],
        ['AttributeName'=>'ELECTRICITY','AttributeValue'=>'Electricity'],
        ['AttributeName'=>'Electricity Hookup','AttributeValue'=>'50'],
        ['AttributeName'=>'Water Hookup','AttributeValue'=>'Yes'],
        ['AttributeName'=>'WATER HOOKUPS','AttributeValue'=>'Water Hookups'],
        ['AttributeName'=>'Sewer Hookup','AttributeValue'=>'No'],
        ['AttributeName'=>'Food Storage Locker','AttributeValue'=>'Food Storage Locker'],
    ];
    $raw=['CampsiteName'=>'1','CampsiteType'=>'STANDARD ELECTRIC','CampsiteAccessible'=>true,'ATTRIBUTES'=>$attrs];
    $p=llama_ridb_import_site_payload($raw,[]);
    $site=$p['identity']+$p['facts']+['id'=>1,'source_provider'=>'ridb',
        'features'=>array_map(static fn($f)=>$f+['source_provider'=>'Recreation.gov / RIDB','is_active'=>1],$p['features'])];
    $cached=llama_ridb_site_answer_extract([['raw'=>$raw,'attrs'=>[]]]);
    // Previously imported rows retain raw features even when old summary
    // columns were null. They must recover without a database refresh.
    $old=array_replace($site,['electric_hookup'=>null,'electric_service'=>null,'water_hookup'=>null,'hookup_status'=>null]);
    $admin=admin_place_campsite_imported_form_values($old);
    $public=llama_place_report_with_campsite_baseline(['direct'=>[]],$old);
    $expected=['amenity_picnic_table'=>'1','amenity_grill'=>'1','amenity_fire_ring'=>'1',
        'amenity_lantern_post'=>'1','site_river_access'=>'1','hookup_electric_service'=>'50a',
        'hookup_water'=>'1','hookup_sewer'=>'0','site_hookups_available'=>'1','amenity_bear_box'=>'1','accessible_picnic_table'=>'1'];
    foreach ($expected as $key=>$value) {
        $assert(($cached['facts'][$key]['value']??null)===$value,'Translate named value: '.$key);
        $assert(($admin[$key]??null)===$value&&($public['values'][$key]??null)===$value,'Recover old baseline: '.$key);
        $assert(llama_ridb_coverage_compare(llama_report_question($key),$cached['facts'],$cached['blocked'],$admin,[],$key)==='matched','Coverage agrees: '.$key);
    }
    $assert($p['facts']['water_hookup']===true&&$p['facts']['electric_hookup']===true,'New imports populate structured hookup columns');
    $fifteen=$raw;
    $fifteen['ATTRIBUTES'][7]['AttributeValue']='15';
    $other=llama_ridb_site_answer_extract([['raw'=>$fifteen]]);
    $assert(($other['facts']['hookup_electric_service']['value']??null)==='20a','15 amp uses existing 15 / 20 amp option; named presence does not conflict');
    $unknownAmps=llama_ridb_site_answer_extract([['attrs'=>[['AttributeName'=>'ELECTRIC HOOKUPS','AttributeValue'=>'Electric Hookups']]]]);
    $assert(($unknownAmps['facts']['hookup_electric_service']['value']??null)==='unspecified','Named electricity alone does not invent amperage');
    $assert(llama_place_report_campsite_answers($old,['amenity_picnic_table'=>'0'])['amenity_picnic_table']==='0','Curated answer remains authoritative');
    foreach ([
        ['Picnic Table','Grills','amenity_picnic_table'],
        ['Picnic Table','Unknown','amenity_picnic_table'],
        ['Picnic Table','Picnic Table nearby','amenity_picnic_table'],
        ['River Access','Lake Access','site_river_access'],
        ['Water Hookup','Drinking Water','hookup_water'],
        ['Electrical Service','Electrical Service unavailable','hookup_electric_service'],
    ] as [$name,$rawValue,$key]) {
        $out=llama_ridb_site_answer_extract([['attrs'=>[['AttributeName'=>$name,'AttributeValue'=>$rawValue]]]]);
        $assert(!isset($out['facts'][$key])&&isset($out['blocked'][$key]),'Unrelated, uncertain or qualified values remain held: '.$name);
    }
    $conflict=llama_ridb_site_answer_extract([['attrs'=>array_merge($attrs,[
        ['AttributeName'=>'Picnic Tables','AttributeValue'=>'No'],
        ['AttributeName'=>'Water Hookup','AttributeValue'=>'No'],
    ])]]);
    $assert(isset($conflict['blocked']['amenity_picnic_table'],$conflict['blocked']['hookup_water']),'Named presence cannot override explicit negative evidence');
    $none=llama_ridb_site_answer_extract([['raw'=>['CampsiteType'=>'STANDARD NONELECTRIC'],'attrs'=>[
        ['AttributeName'=>'ELECTRICITY','AttributeValue'=>'Electricity']
    ]]]);
    $assert(isset($none['blocked']['hookup_electric_service']),'Nonelectric type and explicitly listed electricity are a genuine conflict');
});


$check('State parks use one registry with verified source identities and no invented sites', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/state-park-source-import.php';
    require_once dirname(__DIR__).'/app/universal-import-focus.php';
    $sources=llama_state_park_sources();
    $point=['x'=>-105.0658,'y'=>39.5401];
    $co=llama_state_park_rows('colorado',$sources['colorado'],[
        ['attributes'=>['PARK_ID'=>'CHA','PROPNAME'=>'Chatfield State Park','FAC_TYPE'=>1220,'FAC_NAME'=>'A Loop','SITE_COUNT'=>197],'geometry'=>$point],
        ['attributes'=>['PARK_ID'=>'CHA','PROPNAME'=>'Chatfield State Park','FAC_TYPE'=>1220,'FAC_NAME'=>'B Loop','SITE_COUNT'=>197],'geometry'=>$point],
    ],'CHA')+['park_id'=>'CHA'];
    $assert(count($co['places'])===2 && !$co['sites'],'Repeated park-level counts are not individual Site identities');
    $cp=llama_state_park_preview('colorado',$co,0);
    $assert(count($cp['rows'])===1 && $cp['rows'][0]['kind']==='place','Colorado campground is one reviewed Place, not loops misclassified as Sites');
    $assert(str_contains(urldecode($cp['label']),"PARK_ID='CHA'"),'Park-specific source identity');
    $existing=llama_state_park_preview('colorado',$co+['official'=>['site_rows'=>[103=>'C']]],-1);
    $assert(count($existing['rows'])===1 && !llama_import_review_candidate($existing['rows'][0])['coordinates'],'Existing campground review does not require or invent a new pin');
    $site=static fn($code,$type,$extra=[])=>['attributes'=>['UNIT_ID'=>'S00059','SITE_NAME'=>'Ochlockonee River State Park','SITE_ID'=>$code,'TYPE'=>$type]+$extra,
        'geometry'=>['x'=>-84.4772,'y'=>30.0024]];
    $fl=llama_state_park_rows('florida',$sources['florida'],[
        $site('001','RV/Tent',['WATER_SERV'=>'Yes','ELEC_SERV'=>'30A','SEWER_SERV'=>'No','PICNIC_TAB'=>'Yes','RESERVABLE'=>'Yes']),
        $site('Host','Campground Host'),$site('002','RV'),$site('002','Tent'),
        $site('004','RV',['RESTRICTED_USE'=>'Staff only']),
        ['attributes'=>['UNIT_ID'=>'OTHER','SITE_NAME'=>'Other','SITE_ID'=>'005','TYPE'=>'RV'],'geometry'=>$point],
    ],'S00059')+['park_id'=>'S00059'];
    $assert(count($fl['sites'])===1 && count($fl['held'])===3,'Host, ambiguous duplicates and restricted site are held; other parks excluded');
    $preview=llama_state_park_preview('florida',$fl,0);
    $assert(count($preview['rows'])===2 && $preview['rows'][0]['kind']==='place' && $preview['rows'][1]['kind']==='site','Existing canonical review accepts selected mapped Place and site');
    $row=$preview['rows'][1];$candidate=llama_import_review_candidate($row);
    $assert($candidate['parent']==='Ochlockonee River State Park' && $candidate['coordinates']['latitude']===30.0024,'Exact parent and source coordinates retained');
    $assert(!isset($candidate['answers']['reservation_required']),'Reservable does not mean reservation required');
    $src=['row'=>$row,'candidate'=>$candidate];
    $assert(llama_import_focus_state_park_point([$src])===$candidate['coordinates'],'Verified state GIS site coordinates retained');
    $other=$src;$other['candidate']['coordinates']['latitude']+=0.1;
    $assert(llama_import_focus_state_park_point([$src,$other])===[],'Conflicting mapped coordinates not applied');
    unset($src['row']['state_park_mapped_point']);
    $assert(llama_import_focus_state_park_point([$src])===[],'Unmarked external rows do not automatically set Site pins');
});


$check('State Park official-page enrichment maps explicit facts without inventing fees or amenities', static function () use ($assert): void {
    require_once dirname(__DIR__).'/app/state-park-official-details.php';
    $park='Chatfield State Park';
    $main='<html><head><title>Chatfield State Park | Colorado Parks and Wildlife</title></head><body><div>State Park in Littleton, CO</div><div>Contact: 303-791-7275</div><div>Park Address: 11500 N Roxborough Park Road, Littleton, CO 80125 United States</div><a href="/state-parks/chatfield-state-park/chatfield-state-park-camping-and-lodging">Camping &amp; Lodging</a></body></html>';
    $camp='<html><head><title>Chatfield State Park - Camping and Lodging | Colorado Parks and Wildlife</title></head><body><p>A reservation is required to camp at Chatfield State Park. Book through cpwshop.com.</p><h3>Typical Amenities</h3><ul><li>Flush toilets</li><li>Dump station</li><li>Coin-operated showers and laundry facilities</li></ul><h3>Occupancy &amp; Duration</h3><p>When you camp at Chatfield, check-in time is 1 p.m. and check-out time is 12 p.m. Campers may camp only in designated sites.</p><h3>Pet Policy</h3><p>Leashed pets are allowed at campsites. Maximum six-foot leash.</p><p>Four camping areas offer 197 campsites. During winter, C-Loop (sites 103–153) is open. Water hookups are turned off mid-October.</p><p>Campsite Description Single campsite Duration 1 Night Cost $36 - $41</p></body></html>';
    $fetch=static function(string $url) use($main,$camp):array {
        if (str_ends_with($url,'/chatfield-state-park')) return ['body'=>$main];
        if (str_ends_with($url,'/chatfield-state-park-camping-and-lodging')) return ['body'=>$camp];
        throw new RuntimeException('Unapproved URL '.$url);
    };
    $detail=llama_state_park_cpw_official_details($park,$fetch);
    $assert(count($detail['sources'])===2,'Separate official park and camping evidence preserved');
    $facts=$detail['sources'][1]['fields'];
    $assert($detail['sources'][0]['fields']['City']==='Littleton' && $detail['sources'][0]['fields']['Contact phone']==='303-791-7275','Official contact facts');
    $assert($facts['Reservation required']==='Yes' && $facts['Check in begins']==='13:00' && $facts['Checkout ends']==='12:00','Reservation and times extracted');
    $assert($facts['Shared toilets']==='Flush toilets' && $facts['Dump station']==='Yes' && $facts['Shared showers']==='Yes','Campground amenities extracted in scope');
    $assert($facts['Pets allowed']==='Yes' && $facts['Designated sites only']==='Yes','Explicit camping policies extracted');
    $assert(!isset($facts['Water hookup'])&&!isset($facts['Entrance fee'])&&!isset($facts['Base rate']),'Seasonal or ranged data must not become guessed fixed site answers');
    $assert(str_contains(implode(' ',$detail['notes']),'$36–$41'),'Rate range displayed for review only');
    $assert(str_contains($detail['description'],'Reservations are required'),'Original description derives from structured facts');
    $previews=llama_state_park_official_previews($park,$detail);
    $assert(count($previews)===2 && $previews[1]['rows'][0]['kind']==='place','Official facts use existing Place review, not a separate publisher');
    $assert(count($detail['site_rows'])===51 && $detail['site_rows'][103]==='C' && $detail['site_rows'][153]==='C' && $detail['reported_total']===197,'Explicit published identities only, not inferred from total');
    $candidate=llama_import_review_candidate($previews[1]['rows'][1]);
    $assert($candidate['parent']===$park && $candidate['answers']['site_number']['value']==='103' && $candidate['answers']['site_loop']['value']==='C' && !$candidate['coordinates'],'Officially numbered Site has loop but no fabricated pin');
    $inventory=llama_import_focus_site_candidates([['candidate'=>$candidate,'row'=>$previews[1]['rows'][1]]]);
    $assert(count($inventory['sites'])===1 && !$inventory['held'],'Verified explicit loop identity passes canonical review');
    $verified=['candidate'=>$candidate,'row'=>$previews[1]['rows'][1],'label'=>$previews[1]['label'],'hash'=>$previews[1]['sha256']];
    $draft=llama_import_focus_new_site_plan([$verified],'developed-campground');
    $assert(($draft['plan']['rows']['site_loop']['status']??'')==='ready' && ($draft['plan']['input']['site_loop']??null)==='C','Official Site loop is a ready canonical answer, not just an extracted value');
    $existing=llama_import_answer_plan($draft['facts'],'site',['site_loop'=>'D'],['type'=>'developed-campground']);
    $assert($existing['rows']['site_loop']['status']==='existing_conflict' && !$existing['input'],'Existing loop cannot be overwritten');
    $unverified=$verified;unset($unverified['row']['state_park_verified_loop']);
    $assert(!isset(llama_import_answer_collect([$unverified],'site')['site_loop']),'Unverified generic source loop cannot be saved');
    llama_import_answer_identity([$verified],['name'=>$park],['site_code'=>'103','site_name'=>'103']);
    $assert(!llama_state_park_cpw_camping_facts('Four camping areas offer 197 campsites.')['site_rows'],'A count alone creates no Sites');
    try {llama_state_park_official_document($camp,'Unrelated Park');throw new LogicException('Wrong park accepted');}
    catch (RuntimeException $e) {$assert(str_contains($e->getMessage(),'did not match'),'Wrong park rejected');}
});


$check('Provider product drafts preserve exact variants and retail prices',static function()use($assert):void {
    require_once dirname(__DIR__).'/app/shop-provider-import.php';
    $pf=['sync_product'=>['id'=>900,'name'=>'Embroidered Scout Hat','thumbnail_url'=>'https://files.cdn.printful.com/mockup/hat.png'],
        'sync_variants'=>[
            ['id'=>901,'sync_product_id'=>900,'variant_id'=>10,'name'=>'Hat Black','sku'=>'PF-HAT-B','retail_price'=>'24.95','currency'=>'USD','synced'=>true,'availability_status'=>'active'],
            ['id'=>902,'sync_product_id'=>900,'variant_id'=>11,'name'=>'Hat Navy','sku'=>'PF-HAT-N','retail_price'=>'25.00','currency'=>'USD','synced'=>true,'availability_status'=>'out_of_stock'],
            ['id'=>903,'sync_product_id'=>900,'variant_id'=>12,'name'=>'Hat White','retail_price'=>'25.00','currency'=>'USD','synced'=>false],
        ]];
    $plan=llama_shop_import_plan('printful','900',$pf,[901=>['Color'=>'Black','Size'=>'One size'],902=>['Color'=>'Navy','Size'=>'One size']]);
    $assert(count($plan['rows'])===2&&count($plan['held'])===1,'Only synced variants with a positive retail price are imported');
    $assert($plan['rows'][0]['price_cents']===2495&&$plan['rows'][0]['id']==='901'&&$plan['rows'][0]['active']&&!$plan['rows'][1]['active'],'Exact price, sync id, availability preserved');
    $assert($plan['type']==='Hat'&&$plan['thumbnail']!=='','Provider mockup and suggested category retained');
    $assert(llama_shop_import_thumbnail('printful','https://bad.example/printful.com/x')==='','Unrecognized image URL held');
    $assert(llama_shop_import_price_cents('24.955')===null&&llama_shop_import_price_cents('0')===null,'No guessed or zero retail price');
    $pf['sync_variants'][0]['currency']='';
    $assert(llama_shop_import_plan('printful','900',$pf,[901=>['Color'=>'Black'],902=>['Color'=>'Navy']])['currency_review'],'Missing currency needs explicit review');
    $py=['id'=>'abc123','title'=>'Scout Jacket','options'=>[
        ['name'=>'Color','values'=>[['id'=>1,'title'=>'Black'],['id'=>2,'title'=>'Navy']]],
        ['name'=>'Size','values'=>[['id'=>5,'title'=>'S'],['id'=>6,'title'=>'M']]],
    ],'variants'=>[
        ['id'=>100,'title'=>'Black / S','price'=>5995,'sku'=>'J-B-S','is_enabled'=>true,'is_available'=>true,'options'=>[1,5]],
        ['id'=>101,'title'=>'Navy / M','price'=>6095,'sku'=>'J-N-M','is_enabled'=>true,'is_available'=>true,'options'=>[2,6]],
        ['id'=>102,'title'=>'Navy / S','price'=>6095,'is_enabled'=>false,'options'=>[2,5]],
    ]];
    $q=llama_shop_import_plan('printify','abc123',$py);
    $assert(count($q['rows'])===2&&$q['rows'][1]['options']===['Color'=>'Navy','Size'=>'M']&&$q['rows'][1]['price_cents']===6095,'Printify exact linked options, no invented combinations');
});

$check('Canonical field contract', static function () use ($assert): void {
    $issues = llama_place_report_contract_issues();
    $assert(!$issues, 'Contract issues: ' . implode(' | ', array_slice($issues, 0, 12)) . ' (total ' . count($issues) . ')');
});
echo "\n$checks checks; " . count($failures) . " failures\n";
foreach ($failures as $f) echo " - $f\n";
exit($failures ? 1 : 0);


