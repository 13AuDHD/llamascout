<?php
declare(strict_types=1);

// Isolated MariaDB fixture, never run against a deployed application database.
if (getenv('LLAMA_RESEARCH_RATE_TEST')!=='1') throw new RuntimeException('Run only in the isolated CI database.');
require __DIR__.'/research-results-contract.php';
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
    'place_rules'=>'place_id BIGINT PRIMARY KEY, rate_cards_json LONGTEXT',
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
