<?php
declare(strict_types=1);

// Isolated MariaDB fixture, never run against a deployed application database.
if (getenv('LLAMA_RESEARCH_RATE_TEST')!=='1') throw new RuntimeException('Run only in the isolated CI database.');
require __DIR__.'/research-results-contract.php';
require_once dirname(__DIR__,2).'/app/recreation-refresh.php';
require_once dirname(__DIR__,2).'/app/admin-places.php';
require_once dirname(__DIR__,2).'/app/admin-campsite-pricing.php';
require_once dirname(__DIR__,2).'/app/research-scout-runs.php';

$db=new PDO('mysql:host=127.0.0.1;port=3306;dbname=research_rate_test;charset=utf8mb4','root','research-fixture',
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$ddl=[
    'places'=>'id BIGINT PRIMARY KEY, type VARCHAR(50), name VARCHAR(100)',
    'place_campsites'=>'id BIGINT PRIMARY KEY, place_id BIGINT, is_active TINYINT, map_feature_id BIGINT NULL, site_code VARCHAR(20), site_name VARCHAR(120), raw_site_type VARCHAR(80), site_type VARCHAR(50), parking_style VARCHAR(50), hookup_status VARCHAR(20), accessible_status VARCHAR(20), latitude DECIMAL(10,7), longitude DECIMAL(10,7), source_provider VARCHAR(40), source_external_id VARCHAR(100)',
    'place_campsite_facts'=>'campsite_id BIGINT PRIMARY KEY, '.implode(', ',array_map(static fn($c)=>$c.' VARCHAR(100) NULL',explode(',','site_length_ft,site_width_ft,driveway_length_ft,driveway_grade,driveway_surface,overhead_clearance_ft,max_vehicle_length_ft,max_people,max_vehicles,min_people,min_vehicles,tent_pad,tent_pad_length_ft,tent_pad_width_ft,electric_hookup,electric_service,water_hookup,sewer_hookup,checkin_time,checkout_time,proximity_to_water,shade_source_value,privacy_source_value,quiet_area_source_value,max_horses,bed_type,bed_count,bedroom_count,room_count,shower_bath_type,internal_map_x,internal_map_y,internal_map_placed,source_provider,source_external_id,source_updated_at,source_url'))),
    'place_campsite_features'=>'id BIGINT PRIMARY KEY AUTO_INCREMENT, campsite_id BIGINT, feature_key VARCHAR(100), feature_value VARCHAR(100), qualifier VARCHAR(100), source_provider VARCHAR(40), source_external_id VARCHAR(100), source_updated_at DATETIME, is_active TINYINT, sort_order INT',
    'place_report_current_answers'=>'place_id BIGINT, target_scope VARCHAR(30), target_source VARCHAR(40), target_id BIGINT, question_key VARCHAR(100), answer_state VARCHAR(30), value_json LONGTEXT',
    'place_seasons'=>'id BIGINT PRIMARY KEY, place_id BIGINT, name VARCHAR(50), start_mmdd VARCHAR(5), end_mmdd VARCHAR(5), is_default TINYINT, is_active TINYINT, sort_order INT, notes TEXT, source_url VARCHAR(255), is_recurring TINYINT, starts_on DATE, ends_on DATE',
    'place_rules'=>'place_id BIGINT PRIMARY KEY, rate_cards_json LONGTEXT, fee DECIMAL(10,2) NULL',
    'research_scout_runs'=>'run_id CHAR(32) PRIMARY KEY, place_id BIGINT, model_id VARCHAR(40), status VARCHAR(20), result_json LONGTEXT',
    'admin_audit_log'=>'id BIGINT PRIMARY KEY AUTO_INCREMENT, actor_user_id BIGINT CHECK(actor_user_id<>999), target_user_id BIGINT NULL, action VARCHAR(100), summary TEXT, metadata LONGTEXT, ip_address VARCHAR(45)'
];
foreach ($ddl as $table=>$columns) $db->exec("CREATE TEMPORARY TABLE `$table` ($columns) ENGINE=InnoDB");
$placeId=23;$runId=str_repeat('d',32);
$db->exec("INSERT INTO places VALUES (23,'campground','Synthetic campground')");
$db->exec("INSERT INTO place_seasons (id,place_id,name,is_default,is_active,sort_order,is_recurring,starts_on,ends_on) VALUES (27,23,'Peak Season',1,1,0,0,'2027-05-01','2027-09-14')");
$siteInsert=$db->prepare("INSERT INTO place_campsites (id,place_id,is_active,site_code,raw_site_type,site_type,source_provider) VALUES (?,23,1,?,'STANDARD ELECTRIC','standard','ridb')");
$factInsert=$db->prepare('INSERT INTO place_campsite_facts (campsite_id,electric_hookup,electric_service,water_hookup) VALUES (?,1,?,?)');
$answerInsert=$db->prepare("INSERT INTO place_report_current_answers VALUES (23,'site','campsite_record',?,'capacity_size_rating','answered',?)");
foreach ($ambiguousSites as $site) {
    $siteInsert->execute([$site['id'],$site['site_code']]);
    $factInsert->execute([$site['id'],$site['electric_service'],$site['water_hookup']===null?null:($site['water_hookup']?'1':'0')]);
    $answerInsert->execute([$site['id'],json_encode($site['pricing_category'],JSON_THROW_ON_ERROR)]);
}
$draft=['proposals'=>[],'diagnostics'=>['questions'=>[]],'unified_import'=>true,'rate_screenshot_draft'=>$ambiguousRates];
$db->prepare("INSERT INTO research_scout_runs VALUES (?,23,'gpt-6-luna','completed',?)")->execute([$runId,llama_research_run_encode($draft)]);

$renderPost=static function(array $matchPlan,?array $only=null,bool $confirm=true) use ($draft,$placeId,$runId,$assert): array {
    $saved=['result'=>$draft];
    $setupPlan=null;$matchError='';$rateFeedback=[];
    $rateReviewAction='/research-place.php?id='.$placeId.'&run='.$runId;
    $label=static fn(string $v):string=>ucfirst(str_replace('_',' ',$v));
    ob_start();require dirname(__DIR__,2).'/admin/partials/research-rate-draft-results.php';
    $html=ob_get_clean();
    $dom=new DOMDocument();
    @$dom->loadHTML('<!doctype html><html><body>'.$html.'</body></html>');
    $xpath=new DOMXPath($dom);
    $forms=$xpath->query('//form[@data-research-rate-form]');
    $assert($forms->length===1,'One actual rate form.');
    $fields=[];
    foreach ($xpath->query('.//input[@name]', $forms->item(0)) as $input) {
        if ($input->hasAttribute('disabled')) continue;
        $name=$input->getAttribute('name');$value=$input->getAttribute('value');
        if ($input->getAttribute('type')==='checkbox') {
            $checked=$input->hasAttribute('checked');
            if ($name==='confirm_apply') $checked=$confirm;
            elseif ($name==='selected[]'&&$only!==null) $checked=in_array((int)$value,$only,true);
            if (!$checked) continue;
        }
        $fields[]=rawurlencode($name).'='.rawurlencode($value);
    }
    parse_str(implode('&',$fields),$post);
    return $post;
};
$preview=static fn()=>llama_research_screenshot_match_preview($db,$placeId,$ambiguousRates);
$read=static fn()=>llama_pricing_document($db,['id'=>$placeId]);
$submit=static fn(array $post,int $actor=1,bool $csrf=true)=>llama_research_screenshot_rate_submission($db,$placeId,$runId,$actor,$post,$csrf);
$plan=$preview();
$assert(count($plan['suggested_sites'])===48,'Actual database inventory generates 48 suggested Sites.');
$first=$renderPost($plan,[1]);
$assert($first['selected']===['1']&&count($first['choices'][1]['groups'])===1,'Rendered form submits exact requested price and group.');
$reject=static function(array $post,int $actor=1,bool $csrf=true) use ($submit,$assert,$read,$db):void {
    $before=$read();$audits=$db->query('SELECT COUNT(*) FROM admin_audit_log')->fetchColumn();
    try { $submit($post,$actor,$csrf); } catch (Throwable $e) {
        $assert(!$db->inTransaction()&&$read()===$before&&$db->query('SELECT COUNT(*) FROM admin_audit_log')->fetchColumn()===$audits,'Rejected POST must leave database unchanged.');
        return;
    }
    throw new RuntimeException('Invalid or failing save unexpectedly succeeded.');
};
$reject($renderPost($plan,[1],false));
$reject($first,1,false);
$reject(array_replace($first,['form_complete'=>'0']));
$reject(array_replace($first,['selected'=>[]]));
$reject($first,999); // Force the real audit INSERT to fail after pricing write.
$assert($submit($first)===['rows'=>1,'assignments'=>18],'First submitted group commits exactly 18 Sites.');
$assert(!$db->inTransaction()&&count($read()['rows'])===1,'Persisted first group exists.');
$reject($first); // Stale version after first save.
$plan=$preview();
$assert(count($plan['saved_sites'])===18&&count($plan['suggested_sites'])===30,'Fresh database preview sees 18 saved and 30 remaining.');
$remaining=$renderPost($plan);
$assert($remaining['selected']===['0','2','3'],'Remaining suggested rows are preselected in the actual native form.');
$assert($submit($remaining)===['rows'=>3,'assignments'=>30],'Second native form posts and commits 30 remaining Sites.');
$plan=$preview();$doc=$read();
$assert(count($plan['saved_sites'])===48&&!$plan['suggested_sites']&&!$plan['unmatched']&&count($doc['rows'])===4,'All rates saved after reload, no suggestions or duplicate rows.');
$assert((int)$db->query('SELECT COUNT(*) FROM admin_audit_log')->fetchColumn()===2,'Exactly two successful save audits.');
$contexts=llama_pricing_effective_site_contexts($db,$placeId,llama_place_campsites($db,$placeId),$doc);
foreach ($contexts as $site) {
    $i=$site['id']<=26?0:($site['id']<=44?1:($site['id']<=47?2:3));
    $public=llama_pricing_for_site($doc+['_season_id'=>27],$site,'2027-06-01');
    $assert($public['state']==='priced'&&$public['amount']===(float)$ambiguousRates[$i]['weekday_total'],'Persisted public price for Site '.$site['id']);
}
echo "PASS: native rate form to MariaDB, partial and complete save, invalid submission, rollback, stale replay and public prices.\n";

// Recreation.gov uses the same editor document, but no Research Scout run.
require dirname(__DIR__,2).'/tests/recreation-inventory.php';
require_once dirname(__DIR__,2).'/app/recreation-refresh.php';
llama_rec_storage($db); // Explicit schema installation in the isolated fixture.
$db->exec('ALTER TABLE place_seasons MODIFY id BIGINT AUTO_INCREMENT, ADD created_by BIGINT, ADD updated_by BIGINT');
$db->exec('CREATE TEMPORARY TABLE place_external_sources (place_id BIGINT, source_provider VARCHAR(30), source_type VARCHAR(30), source_external_id VARCHAR(32))');
$db->exec("INSERT INTO places VALUES (24,'campground','Provider test')");
$db->exec("INSERT INTO place_external_sources VALUES (24,'ridb','facility','123')");
$db->exec("INSERT INTO place_campsites(id,place_id,is_active,source_provider,source_external_id) VALUES
    (501,24,1,'ridb','4001'),(502,24,1,'ridb','4002'),(503,24,1,'ridb','4003')");
$stamp=gmdate('Y-m-01').'T00:00:00Z';
$end=gmdate('Y-m-t').'T00:00:00Z';
$period=['facility_id'=>'123','season_type'=>'Peak','season_start'=>$stamp,'season_end'=>$end,
    'price_map'=>['a'=>0,'b'=>22.5],'rate_map'=>[]];
$roster=[];
foreach (['a'=>0,'b'=>22.5] as $key=>$price) {
    $period['rate_map'][$key]=['template_id'=>$key,'site_type'=>'STANDARD','per_night'=>$price];
    $roster[]=['facility_id'=>'123','campsite_id'=>$key==='a'?'4001':'4002','type_of_use'=>'Overnight',
        'is_deactivated'=>false,'campsite_type'=>'STANDARD','fee_templates'=>['Peak'=>$key]];
}
$period['rate_map']['b']['holiday']=2;
$period['rate_map']['b']['weekend']=3;
$fetch=static function(string $path) use (&$period,$roster,$stamp): array {
    return match($path) {
        'campgrounds/123'=>['campground'=>['facility_id'=>123,'facility_time_zone'=>'UTC']],
        'campgrounds/123/rates'=>['rates_list'=>[$period]],
        'campgrounds/123/campsites'=>['campsites'=>$roster],
        'availability/campground/123/month?start_date='.rawurlencode(gmdate('Y-m-01').'T00:00:00.000Z')=>
            ['campsites'=>[4001=>['campsite_id'=>'4001','availabilities'=>[$stamp=>'Reserved']]]],
        default=>throw new RuntimeException('Unexpected provider route '.$path),
    };
};
$assert(llama_rec_enqueue($db,'123',1),'Queue linked import');
$receipt=null;
$jobs=llama_rec_refresh($db,1,'123',$receipt,$fetch,true);
$assert(($receipt['prices']??0)===2 && $receipt['seasons']===1 && $receipt['calendar']===1,json_encode($jobs));
$calendar=llama_seasons_for_place($db,24);
$assert(count($calendar)===1 && $calendar[0]['name']==='Peak Season' && !$calendar[0]['is_recurring'],'Dated season readback');
$doc=llama_pricing_document($db,['id'=>24]);
$assert($doc['profile']['fee_status']==='mixed','Automatic classification preserves both free and paid camping.');
foreach ([501=>0.0,502=>22.5,503=>null] as $id=>$expected) {
    $weekday=(new DateTimeImmutable(gmdate('Y-m-01'),new DateTimeZone('UTC')))->modify('next Monday')->format('Y-m-d');
    $quote=llama_pricing_for_site($doc+['_season_id'=>(int)$calendar[0]['id']],['id'=>$id],$weekday);
    $assert(($quote['amount']??null)===$expected,'Public seasonal price for '.$id.' '.json_encode($quote));
}
$paid=array_values(array_filter($doc['rows'],static fn($row)=>in_array(502,$row['match']['site_ids']??[],true)))[0];
$assert($paid['seasons'][0]['holiday_price']===24.5 && $paid['seasons'][0]['weekend_price']===25.5,'Holiday and weekend surcharge totals persist');
$catalog=llama_rec_catalog($db,24,[501],time(),'',$linked);
$assert($linked && array_keys($catalog)===[501] && $catalog[501]['calendar'][gmdate('Y-m-01')]==='Reserved','Visible inventory only');
$period['price_map']['b']=$period['rate_map']['b']['per_night']=49;
llama_rec_enqueue($db,'123',1);
$again=null;
$jobs=llama_rec_refresh($db,1,null,$again,$fetch);
$assert(($again['prices']??-1)===0 && $again['seasons']===0 && llama_pricing_document($db,['id'=>24])===$doc,'Retry preserves prices '.json_encode($jobs));
echo "PASS: Recreation.gov queue, dated seasons, free and paid prices, calendar, visibility and non-destructive retry.\n";

$db->exec("CREATE TEMPORARY TABLE place_season_site_status(place_id BIGINT,season_id BIGINT)");
$db->exec("CREATE TEMPORARY TABLE place_season_answers(place_id BIGINT,season_id BIGINT)");
$db->exec("CREATE TEMPORARY TABLE place_amenities(place_id BIGINT PRIMARY KEY,toilets INT,toilet_type VARCHAR(50),
    accessible_restrooms INT,potable_water INT,picnic_table INT,fire_ring INT)");
$db->exec("INSERT INTO places VALUES(25,'developed-campground','Annual campground')");
$db->exec("INSERT INTO place_external_sources VALUES(25,'ridb','facility','456')");
$db->exec("INSERT INTO place_campsites(id,place_id,is_active,source_provider,source_external_id) VALUES
    (601,25,1,'ridb','5001'),(602,25,1,'ridb','5002')");
$db->exec("INSERT INTO place_report_current_answers VALUES (25,'site','campsite_record',602,'amenity_fire_ring','answered','0')");
$year=(int)gmdate('Y');
$years=[$year=>15,$year+1=>20];
$annualFetch=static function(string $path) use (&$years,$stamp): array {
    $periods=[];
    foreach ($years as $y=>$amount) {
        $periods[]=['facility_id'=>'456','season_type'=>'Peak','season_start'=>$y.'-01-01T00:00:00Z',
            'season_end'=>$y.'-12-31T00:00:00Z','price_map'=>['tent'=>$amount],
            'rate_map'=>['tent'=>['template_id'=>'tent','site_type'=>'TENT ONLY NONELECTRIC','per_night'=>$amount]]];
    }
    $row=['facility_id'=>'456','type_of_use'=>'Overnight','is_deactivated'=>false,'campsite_type'=>'TENT ONLY NONELECTRIC',
        'attributes'=>[['attribute_name'=>'Max Num of People','attribute_value'=>'8']],'fee_templates'=>['Peak'=>'tent']];
    return match($path) {
        'campgrounds/456'=>['campground'=>['facility_id'=>'456','facility_time_zone'=>'UTC',
            'facility_description_map'=>['Facilities'=>'<p>An accessible vault toilet and drinking water are provided.</p><p>Each site is equipped with a picnic table, campfire ring and tent pad.</p>']]],
        'campgrounds/456/rates'=>['rates_list'=>array_reverse($periods)],
        'campgrounds/456/campsites'=>['campsites'=>[['campsite_id'=>'5001']+$row,['campsite_id'=>'5002']+$row]],
        'availability/campground/456/month?start_date='.rawurlencode(substr($stamp,0,19).'.000Z')=>
            ['campsites'=>[5001=>['campsite_id'=>'5001','availabilities'=>[$stamp=>'Available'],'quantities'=>[$stamp=>1]]]],
        default=>throw new RuntimeException('Unexpected route '.$path)
    };
};
$assert(llama_rec_enqueue($db,'456',1),'Enqueue annual campground');
$report=null;
$jobs=llama_rec_refresh($db,1,'456',$report,$annualFetch,true);
$assert(($report['annual']??false) && $report['seasons']===1 && $report['prices']===4 && $report['calendar']===1,json_encode([$report,$jobs]));
$annual=llama_seasons_for_place($db,25);
$assert(count($annual)===1 && $annual[0]['is_recurring'] && !$annual[0]['starts_on']
    && llama_season_for_date($annual,'2032-02-29') && llama_season_for_date($annual,'2041-12-31')
    && llama_season_for_date($annual,'2042-01-01'),'Annual operating calendar covers leap day and New Year');
$rates=llama_pricing_document($db,['id'=>25]);
$quoteFor=static fn(int $y)=>llama_pricing_for_site(llama_pricing_document($db,['id'=>25])+['_season_id'=>(int)$annual[0]['id']],['id'=>601],$y.'-04-17')['amount']??null;
$assert($quoteFor($year)===15.0 && $quoteFor($year+1)===20.0 && $quoteFor($year+2)===null,'Repeat dates without extrapolating fees');
[$picker]=admin_cpr_resolve_season_rates($rates,['id'=>601],'night',$annual);
$assert(count((array)($picker[$annual[0]['id']]['published']??[]))===2,'Admin sees published annual prices');
$assert(empty($report['answer_error']) && !empty($report['answers']),'Answer write failed '.json_encode($report));
$details=$db->query('SELECT * FROM place_amenities WHERE place_id=25')->fetch(PDO::FETCH_ASSOC);
$assert($details['toilet_type']==='pit' && $details['accessible_restrooms'] && $details['potable_water'],'Accessible vault toilet and drinking water');
$features=$db->query('SELECT * FROM place_campsite_features WHERE campsite_id=601')->fetchAll(PDO::FETCH_ASSOC);
$facts=llama_ridb_site_feature_answers(['features'=>$features])['facts'];
$assert(isset($facts['amenity_fire_ring'],$facts['amenity_picnic_table'],$facts['tent_pad'],$facts['max_people'])
    ,'Site fields from direct provider '.json_encode($facts));
$assert(!$db->query("SELECT COUNT(*) FROM place_campsite_features WHERE campsite_id=602 AND feature_key='fire_ring'")->fetchColumn(),'Manual No protected');
$years[$year+2]=25;
$db->exec("UPDATE recreation_inventory SET due=0 WHERE facility='456' AND part='rates'");
$maintenance=null;
$jobs=llama_rec_refresh($db,1,'456',$maintenance,$annualFetch);
$assert(count(llama_seasons_for_place($db,25))===1 && $quoteFor($year+2)===25.0 && $quoteFor($year)===15.0,'New fees via maintenance '.json_encode($jobs));
$assert(llama_rec_enqueue($db,'456',1),'Retry annual sync');
$retry=null;
$jobs=llama_rec_refresh($db,1,'456',$retry,$annualFetch,true);
$assert(($retry['prices']??-1)===0 && $retry['seasons']===0 && $retry['answers']===0,'Repeat sync stays idempotent '.json_encode([$jobs,$retry]));
echo "PASS: Annual dates, dated prices, Place and Site answers, protected edits, subsequent years.\n";

require_once dirname(__DIR__,2).'/app/place-report/target-model.php';
$ringSite=['features'=>$features,'id'=>601,'source_provider'=>'ridb'];
$assert(llama_place_report_campsite_answers($ringSite)['campfire_allowed']==='1','Metal ring implies normal fire permission');
$assert(llama_place_report_campsite_answers($ringSite,['campfire_allowed'=>'0'])['campfire_allowed']==='0','Saved No wins');
$assert(!isset(llama_place_report_campsite_answers($ringSite,['amenity_fire_ring'=>'0'])['campfire_allowed']),'Removing a ring removes the inference');
$assert(llama_place_report_with_campsite_baseline(['inherited'=>['campfire_allowed'=>'0']],$ringSite)['values']['campfire_allowed']==='0','Place prohibition wins');
$assert(llama_place_report_with_campsite_baseline(['direct'=>['amenity_fire_ring'=>'1']],[])['values']['campfire_allowed']==='1','Manual metal ring also implies normal permission');
$ringSite['features'][]=['feature_key'=>'campfire_allowed','qualifier'=>'Fires Allowed','feature_value'=>'No','source_provider'=>'ridb'];
$assert(llama_place_report_campsite_answers($ringSite)['campfire_allowed']==='0','Explicit Site prohibition wins');

// Recreate the old import format, including a linked price. An unchanged
// provider-owned year may be retired, but an edited Site rule blocks it.
$db->exec("INSERT INTO places VALUES(26,'developed-campground','Previous import')");
$db->exec("INSERT INTO place_external_sources VALUES(26,'ridb','facility','789')");
$db->exec("INSERT INTO place_campsites(id,place_id,is_active,source_provider,source_external_id) VALUES (701,26,1,'ridb','7001')");
$yearStart=$year.'-01-01';
$yearEnd=$year.'-12-31';
$origin='https://www.recreation.gov/camping/campgrounds/789';
$oldId=llama_season_save($db,26,1,['name'=>'Peak Season','is_recurring'=>0,'starts_on'=>$yearStart,'ends_on'=>$yearEnd,
    'source_url'=>$origin,'notes'=>'Recreation.gov: Peak']);
$oldDoc=llama_pricing_empty();
$oldDoc['rows'][]=['id'=>'rec-'.str_repeat('a',24),'name'=>'Recreation.gov night rate','source_url'=>$origin,
    'match'=>['site_ids'=>[701],'site_selection'=>true],'unit'=>'night','seasons'=>[['season_id'=>$oldId,'price'=>12]]];
$db->beginTransaction();
admin_cpr_insert_research_document($db,26,$oldDoc);
$db->commit();
$provider=['sites'=>[7001=>['unit'=>'night','rates'=>[[$yearStart,$yearEnd,1500]]]],
    'periods'=>[['start'=>$yearStart,'end'=>$yearEnd,'type'=>'Peak','name'=>'Peak Season']]];
$db->exec("INSERT INTO place_season_site_status VALUES(26,$oldId)");
$held=llama_rec_apply($db,26,1,'789',$provider,$yearStart);
$assert(!$held['annual'] && !$held['prices'] && !llama_seasons_for_place($db,26)[0]['is_recurring'],'Site exceptions prevent automatic conversion');
$db->exec("DELETE FROM place_season_site_status WHERE place_id=26");
$converted=llama_rec_apply($db,26,1,'789',$provider,$yearStart);
$oldRates=llama_pricing_document($db,['id'=>26]);
$assert($converted['annual'] && !$converted['prices'] && count(llama_seasons_for_place($db,26))===1 &&
    llama_seasons_for_place($db,26)[0]['is_recurring'] && llama_pricing_for_site($oldRates,['id'=>701],$yearStart)['amount']===12.0
    && (llama_pricing_for_site($oldRates,['id'=>701],($year+1).'-01-01')['amount']??null)===null,'Preserve prior amounts and original dates');
$assert(llama_rec_enqueue_linked($db,1)===3,'Bulk queue for all eligible linked Places');
llama_rec_enqueue_linked($db,1);
$assert((int)$db->query("SELECT COUNT(*) FROM recreation_inventory WHERE part='setup'")->fetchColumn()===3,'Bulk queue deduplicates');
$bulkReceipt=null;
$jobs=llama_rec_refresh($db,1,'456',$bulkReceipt,$annualFetch,true);
$assert(($bulkReceipt['annual']??false) && $bulkReceipt['seasons']===0 && $bulkReceipt['prices']===0,'Consume bulk job '.json_encode($jobs));
echo "PASS: Prior year conversion, Site protection and linked bulk queue.\n";

// Group fees apply to exact site capacity; FCFS price is not inferred from the
// booking template. Fee classification remains paid even without an FCFS amount.
$db->exec("INSERT INTO places VALUES(27,'developed-campground','Barnes Field fixture')");
$db->exec("INSERT INTO place_external_sources VALUES(27,'ridb','facility','1')");
$db->exec("INSERT INTO place_campsites(id,place_id,is_active,source_provider,source_external_id) VALUES (801,27,1,'ridb','11')");
$groupSeason['season_start']=$yearStart.'T00:00:00Z';
$groupSeason['season_end']=$year.'-09-30T00:00:00Z';
$walk=array_replace($groupSeason,['season_type'=>'Walk In','season_start'=>$year.'-10-01T00:00:00Z','season_end'=>$yearEnd.'T00:00:00Z']);
$source=['sites'=>llama_rec_rates('1',[$groupSite],[$groupSeason,$walk]),'periods'=>llama_rec_periods('1',[$groupSeason,$walk])];
$receipt=llama_rec_apply($db,27,1,'1',$source,$yearStart);
$assert($receipt['fee_status']==='paid' && $receipt['prices']===4,'Group fee pricing and paid classification saved. '.json_encode($receipt));
$rateDoc=llama_pricing_document($db,['id'=>27]);
$assert(count($rateDoc['rows'])===1 && count($rateDoc['rows'][0]['occupancy_tiers'])===4 && $rateDoc['profile']['fee_status']==='paid','Canonical group tiers and paid status.');
$peak=array_values(array_filter(llama_seasons_for_place($db,27),static fn($x)=>$x['name']==='Peak Season'))[0];
$resolved=llama_pricing_for_site($rateDoc+['_season_id'=>(int)$peak['id']],['id'=>801,'max_people'=>40],$yearStart,'night',21);
$assert($resolved['amount']===72.0,'21-person nightly rate is cumulative $72.');
$before=$rateDoc;
$repeat=llama_rec_apply($db,27,1,'1',$source,$yearStart);
$assert($repeat['prices']===0 && llama_pricing_document($db,['id'=>27])===$before,'Repeated sync does not duplicate group rates or overwrite profile.');
echo "PASS: Barnes Field group increments, automatic paid classification and repeat import.\n";

$db->exec("INSERT INTO places VALUES(28,'developed-campground','Owner classification fixture')");
$db->exec("INSERT INTO place_rules(place_id,fee) VALUES(28,0)");
$db->beginTransaction();
$assert(!llama_rec_fill_fee_profile($db,28,'paid',$origin,$yearStart),'Explicit legacy fee is not overwritten by imported classification.');
$db->commit();
