<?php
declare(strict_types=1);
require_once __DIR__.'/../../app/place-dispersed-roads.php';
function check(bool $condition,string $message):void {if(!$condition)throw new RuntimeException($message);}
$a=['status'=>'scouted','geometry'=>['type'=>'LineString','coordinates'=>[[-107,37],[-107.01,37.01]]]];
$b=['status'=>'excluded','geometry'=>['type'=>'LineString','coordinates'=>[[-107.02,37.02],[-107.03,37.03]]]];
$c=llama_dispersed_road_validate([$a,$b]);
check(count($c)===2&&$c[0]['geometry']['type']==='LineString'&&count($c[0]['geometry']['coordinates'])===2,'Independent open lines are retained without closing or joining');
check($c[1]['status']==='excluded','Excluded gap remains separate');
foreach ([['status'=>'allowed','geometry'=>$a['geometry']],['status'=>'unknown','geometry'=>['type'=>'Polygon','coordinates'=>[]]],['status'=>'unknown','geometry'=>['type'=>'LineString','coordinates'=>[[-107,37],[-107,37]]]]] as $invalid) {
    $failed=false;try{llama_dispersed_road_validate([$invalid]);}catch(InvalidArgumentException $e){$failed=true;}
    check($failed,'Invalid geometry or permission claim rejected');
}
$imported=$a;$imported['source']='usfs_reference';$imported['road_id']='563';$imported['status']='unknown';
check(llama_dispersed_road_validate([$imported])[0]['road_id']==='563','Reference road identity preserved');
echo "Dispersed road geometry validation passed\n";

require_once __DIR__.'/../../app/ridb-import.php';
check(llama_ridb_import_place_type('Lincoln Creek Dispersed Campground')==='dispersed-camping','Explicit RIDB dispersed campground becomes a dispersed Place');
check(llama_ridb_import_place_type('FR 563 Dispersed Camping')==='dispersed-camping','Explicit dispersed camping name becomes a dispersed Place');
check(llama_ridb_import_place_type('Junction Creek Campground')==='developed-campground','Ordinary campgrounds unchanged');
if (($dsn=getenv('LLAMA_DISPERSED_TEST_DSN'))!==false && $dsn!=='') {
    $db=new PDO($dsn,'root',(string)getenv('LLAMA_DISPERSED_TEST_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $db->exec("CREATE TABLE places(id BIGINT UNSIGNED PRIMARY KEY,type VARCHAR(64),status VARCHAR(32)) ENGINE=InnoDB");
    $db->exec(file_get_contents(__DIR__.'/../migrations/20261213_place_dispersed_roads.sql'));
    $db->exec("INSERT INTO places VALUES (1,'dispersed-camping','active'),(2,'developed-campground','active')");
    $empty=llama_dispersed_road_read($db,1);
    llama_dispersed_road_save($db,1,1,[$a,$b],$empty['revision']);
    $saved=llama_dispersed_road_read($db,1);
    check($saved['sections']===$c,'All independent lines and statuses survive database round trip');
    check(llama_dispersed_road_reference($db,1)===[$c[0]['geometry'],$c[1]['geometry']],'Regular map reads exact independent saved lines without editable metadata');
    check(llama_dispersed_road_reference($db,2)===[],'Ordinary Place has no road reference');
    check(llama_dispersed_road_read($db,1)===$saved,'Reading a map reference never changes the saved road');

    $stale=false;try{llama_dispersed_road_save($db,1,1,[],$empty['revision']);}catch(RuntimeException $e){$stale=true;}
    check($stale&&llama_dispersed_road_read($db,1)===$saved,'Stale save cannot remove stored sections');
    $rejected=false;try{llama_dispersed_road_save($db,2,1,[$a],$empty['revision']);}catch(RuntimeException $e){$rejected=true;}
    check($rejected,'Developed campground cannot receive dispersed roads');
    $db->exec('DELETE FROM places WHERE id=1');
    check(llama_dispersed_road_read($db,1)['sections']===[],'Place deletion cascades to its road record');
    echo "Dispersed road persistence passed\n";
}

require_once __DIR__.'/../../app/place-road-import.php';
$roadPlace=['name'=>'Lincoln Creek Dispersed Campground','latitude'=>37.005,'longitude'=>-107];
$feature=static fn($key,$name,$id,$coords)=>['type'=>'Feature','properties'=>['rte_cn'=>$key,'name'=>$name,'id'=>$id],'geometry'=>['type'=>'LineString','coordinates'=>$coords]];
$collection=static fn($features)=>['type'=>'FeatureCollection','features'=>$features];
$first=$feature('route-1','Lincoln Creek Rd','105',[[-107,37],[-107,37.01]]);
$second=$feature('route-1','Lincoln Creek','105',[[-107,37.01],[-107.01,37.02]]);
$other=$feature('route-2','Other Road','106',[[-107,37],[-107.002,37.01]]);
$calls=[];
$query=static function($params)use(&$calls,$collection,$first,$second,$other){$calls[]=$params;return isset($params['geometry'])?$collection([$first,$other]):$collection([$first,$second]);};
$plan=llama_road_import_plan($roadPlace,[],$query);
check($plan['state']==='road_matched'&&count($plan['sections'])===2&&$calls[1]['where']==="rte_cn = 'route-1'",'Unique road name and nearby pin select complete route identity');
check($plan['sections'][0]['status']==='unknown','Road import never declares camping permitted');
check($plan['sections'][0]['route_key']==='route-1','Official route identity preserved in saved geometry');
$ambiguous=$feature('route-3','Lincoln Creek','107',[[-107,37],[-107,37.01]]);
check(llama_road_import_plan($roadPlace,[],static fn($q)=>$collection([$first,$ambiguous]))['state']==='road_ambiguous','Same-name competing route rejected');
check(llama_road_import_plan($roadPlace,[],static fn($q)=>$collection([$other]))['state']==='road_no_match','Unrelated nearby road rejected');
check(llama_road_import_plan($roadPlace,[],static fn($q)=>['type'=>'FeatureCollection','exceededTransferLimit'=>true,'features'=>[$first]])['state']==='road_unavailable','Truncated response rejected');
$numbered=array_replace($roadPlace,['name'=>'FR-105 Dispersed Camping']);
check(llama_road_import_plan($numbered,[],$query)['state']==='road_matched','Explicit forest road number matches exact route ID');
// Official USFS road 125.B near Twin Lakes uses the abbreviated name MT. ELBERT.
$elbert=$feature('6375010465','MT. ELBERT','125.B',[[-106.3672869,39.0995145],[-106.3814924,39.0985811],[-106.3942818,39.1038533]]);
$nextBranch=$feature('6643010465','HOLLENBECK','125.C',[[-106.3942818,39.1038533],[-106.381,39.1]]);
$elbertQuery=static fn($q)=>isset($q['geometry'])?$collection([$elbert,$nextBranch]):$collection([$elbert]);
foreach(['Mount Elbert Road','Mt. Elbert','Mount Elbert Road (FR 125.B)','FR 125.B','125.B','125B','FR 125-B'] as $input){
    $result=llama_road_import_plan(['name'=>$input.' Dispersed Camping','latitude'=>39.098581,'longitude'=>-106.381492],[],$elbertQuery);
    check($result['state']==='road_matched' && $result['route_key']==='6375010465','Mount Elbert lookup accepts '.$input);
}
check(llama_road_import_id('125.1B')!==llama_road_import_id('125.B'),'Different numeric branches must not be conflated');
$far=array_replace($roadPlace,['latitude'=>39.0,'longitude'=>-106.0]);
check(llama_road_import_plan($far,[['latitude'=>37.005,'longitude'=>-107]],$query)['state']==='road_matched','Site coordinates take priority over misplaced Place pin');
echo "Automatic dispersed road matching passed\n";

if (isset($db)) {
    require_once __DIR__.'/../../app/osm-place-boundary.php';
    $db->exec("ALTER TABLE places ADD name VARCHAR(255), ADD latitude DOUBLE, ADD longitude DOUBLE");
    $db->exec("CREATE TABLE place_map_features(id BIGINT PRIMARY KEY,place_id BIGINT,feature_type VARCHAR(64),is_active TINYINT)");
    $db->exec("CREATE TABLE place_campsites(id BIGINT PRIMARY KEY,place_id BIGINT,is_active TINYINT,latitude DOUBLE,longitude DOUBLE)");
    $db->exec("INSERT INTO places(id,type,status,name,latitude,longitude) VALUES(3,'dispersed-camping','active','Lincoln Creek Dispersed Campground',37.005,-107),(4,'dispersed-camping','active','Lincoln Creek Dispersed Campground',37.005,-107)");
    $db->exec("INSERT INTO place_map_features VALUES(1,4,'place_boundary',1)");
    $beforeCalls=count($calls);
    $saved=llama_road_import_missing($db,3,1,$query);
    check($saved['state']==='road_imported'&&$saved['section_count']===2,'Automatic import writes multiple sections to the canonical road store');
    $actual=llama_dispersed_road_read($db,3)['sections'];
    check(array_map(static function($s){unset($s['land']);return $s;},$actual)===$plan['sections']&&$actual[0]['land']==='unverified','Automatic import stores exact route coordinates, identity and unverified status');
    check(llama_road_import_missing($db,3,1,$query)['state']==='road_existing','Repeated import does not replace a saved road');
    check(llama_road_import_missing($db,4,1,$query)['state']==='existing_boundary','Existing polygon is protected');
    check(count($calls)===$beforeCalls+2,'Saved roads and polygons avoid network lookup');
    echo "Automatic road import persistence and protections passed\n";
}

require_once __DIR__.'/../../app/place-road-land.php';
$road=['status'=>'scouted','geometry'=>['type'=>'LineString','coordinates'=>[[-107.04,37.01],[-107,37.01]]]];
$box=static fn($west,$east)=>[[$west,37],[$east,37],[$east,37.02],[$west,37.02],[$west,37]];
$public=['land'=>'blm','rings'=>[$box(-107.05,-106.99)]];
$private=['land'=>'private_unknown','rings'=>[$box(-107.03,-107.02)]];
$split=llama_road_land_split(llama_dispersed_road_validate([$road]),[$public,$private]);
check(array_column($split,'land')===['blm','private_unknown','blm'],'Private parcel splits road even when both endpoints are on public land');
check($split[0]['geometry']['coordinates'][1]=== [-107.03,37.01]&&$split[1]['geometry']['coordinates'][1]=== [-107.02,37.01],'Actual crossing coordinates retained');
$hole=['land'=>'blm','rings'=>[$box(-107.05,-106.99),$box(-107.03,-107.02)]];
check(array_column(llama_road_land_split(llama_dispersed_road_validate([$road]),[$hole]),'land')===['blm','unverified','blm'],'Polygon holes do not become public land');
check(llama_road_land_apply([$road],static fn()=>null)[0]['land']==='unverified','Missing land service cannot mark a section green');
$blm=$imported;$blm['source']='blm_reference';$blm['route_key']='{example}';
check(llama_dispersed_road_validate([$blm])[0]['source']==='blm_reference','Selected BLM road source retained');
echo "Road parcel intersection tests passed\n";

$closed=$road;$closed['closure']=['status'=>'temporary','closure_began'=>'2027-01-01','expected_reopening'=>'2027-02-01','reason'=>'Gate closed'];
$closed=llama_dispersed_road_validate([$closed])[0];
check(!llama_closure_is_active($closed['closure'],'2026-12-31')&&llama_closure_is_active($closed['closure'],'2027-01-01')&&!llama_closure_is_active($closed['closure'],'2027-02-01'),'Dated road closure uses existing Place closure semantics');
$pieces=llama_road_land_split([$closed],[$public,$private]);
check(count($pieces)===3&&$pieces[1]['closure']===$closed['closure']&&$pieces[2]['status']==='scouted','Land clipping preserves closure dates and baseline camping status');
$bad=$closed;$bad['closure']['expected_reopening']='2027-01-01';
$rejected=false;try{llama_dispersed_road_validate([$bad]);}catch(InvalidArgumentException $e){$rejected=true;}
check($rejected,'Invalid reopening date rejected');
if(isset($db)){
    $previous=llama_dispersed_road_read($db,3);
    llama_dispersed_road_save($db,3,1,[$closed],$previous['revision']);
    check(llama_dispersed_road_read($db,3)['sections'][0]['closure']===$closed['closure'],'Section closure round trip uses existing JSON storage');
}
echo "Dispersed road closure validation passed\n";

$annual=$road;
$annual['closure']=['status'=>'seasonal','repeat_annually'=>true,'start_mmdd'=>'11-01','reopen_mmdd'=>'05-15','reason'=>'Winter closure'];
$annual=llama_dispersed_road_validate([$annual])[0];
check($annual['closure']['start_mmdd']==='11-01'&&$annual['closure']['reopen_mmdd']==='05-15','Annual closure supports winter wrap without a year');
$annualPieces=llama_road_land_split([$annual],[$public,$private]);
check(count($annualPieces)===3&&$annualPieces[1]['closure']===$annual['closure'],'Land clipping retains annual recurrence');
foreach (['02-30','11-01','2027-05-15',''] as $invalidDate){
    $bad=$annual;$bad['closure']['reopen_mmdd']=$invalidDate;
    $rejected=false;try{llama_dispersed_road_validate([$bad]);}catch(InvalidArgumentException $e){$rejected=true;}
    check($rejected,'Invalid or identical annual dates rejected');
}
check(llama_dispersed_road_mmdd('02-29')==='02-29','Leap day is a valid annual date');
if(isset($db)){
    $previous=llama_dispersed_road_read($db,3);
    llama_dispersed_road_save($db,3,1,[$annual],$previous['revision']);
    check(llama_dispersed_road_read($db,3)['sections'][0]['closure']===$annual['closure'],'Annual closure survives database round trip');
}
echo "Annual road closure persistence passed\n";

$named=$road;$named['label']='East spur';$named['clearance']='required';$named['drive']='recommended';
$named=llama_dispersed_road_validate([$named])[0];
$namedPieces=llama_road_land_split([$named],[$public,$private]);
check(count($namedPieces)===3&&$namedPieces[1]['label']==='East spur'&&$namedPieces[2]['clearance']==='required'&&$namedPieces[0]['drive']==='recommended','Land splits preserve section names and vehicle restrictions');
$bad=$named;$bad['clearance']='invalid';$rejected=false;
try{llama_dispersed_road_validate([$bad]);}catch(InvalidArgumentException $e){$rejected=true;}
check($rejected,'Unknown vehicle restriction rejected');
if(isset($db)){
    $previous=llama_dispersed_road_read($db,3);
    llama_dispersed_road_save($db,3,1,[$named],$previous['revision']);
    check(llama_dispersed_road_read($db,3)['sections'][0]===$named,'Section label and vehicle restrictions survive database round trip');
}

$linked=$road;$linked['closed_season_ids']=[42,43,42];
$linked=llama_dispersed_road_validate([$linked])[0];
check($linked['closed_season_ids']===[42,43],'Season IDs are stored without duplicating calendar dates');
check(llama_road_land_split([$linked],[$public,$private])[1]['closed_season_ids']===[42,43],'Parcel splitting retains linked seasonal closures');
$invalid=false;try{llama_road_season_ids(['42']);}catch(InvalidArgumentException $e){$invalid=true;}
check($invalid,'Non-integer season identity rejected');
if(isset($db)){
    $db->exec("CREATE TABLE place_seasons(id INT AUTO_INCREMENT PRIMARY KEY,created_by INT,updated_by INT,place_id INT,name VARCHAR(100),start_mmdd VARCHAR(5),end_mmdd VARCHAR(5),is_default TINYINT DEFAULT 0,is_active TINYINT DEFAULT 1,sort_order INT DEFAULT 0,notes TEXT,source_url VARCHAR(255),is_recurring TINYINT DEFAULT 1,starts_on DATE,ends_on DATE)");
    $db->exec("CREATE TABLE place_season_answers(place_id INT,season_id INT,target_scope VARCHAR(20),target_source VARCHAR(20),target_id INT,answer_state VARCHAR(20),question_key VARCHAR(100),value_json TEXT)");
    $db->exec("INSERT INTO place_seasons(id,place_id,name,start_mmdd,end_mmdd) VALUES(42,3,'Peak Season','11-01','05-14'),(43,3,'Off-Peak Season','05-15','10-31'),(44,4,'Peak Season','01-01','12-31')");
    check(llama_road_season_context($db,3,'2027-01-01')['current_id']===42,'Road uses the canonical recurring Place calendar across New Year');
    check(llama_road_season_context($db,3,'2027-05-15')['current_id']===43,'Road uses the canonical inclusive season boundary');
    $previous=llama_dispersed_road_read($db,3);
    llama_dispersed_road_save($db,3,1,[$linked],$previous['revision']);
    $saved=llama_dispersed_road_read($db,3);
    check($saved['sections'][0]['closed_season_ids']===[42,43],'Season references survive persistence');
    $bad=$linked;$bad['closed_season_ids']=[44];$rejected=false;
    try{llama_dispersed_road_save($db,3,1,[$bad],$saved['revision']);}catch(InvalidArgumentException $e){$rejected=true;}
    check($rejected,'Foreign Place season rejected');
    $db->exec("UPDATE place_seasons SET start_mmdd='12-01',end_mmdd='05-14' WHERE id=42");
    check(llama_road_season_context($db,3,'2027-11-15')['current_id']===0,'Editing the Place calendar immediately changes the linked road schedule');
}
echo "Canonical Place season linkage passed\n";

$catalog=llama_road_question_catalog();
check(isset($catalog['approach_road_type'],$catalog['approach_gate_present']),'Road section uses approved Place question identities');
$answered=$road;$answered['answers']=['approach_road_type'=>'blm','approach_gate_present'=>false];
$answered=llama_dispersed_road_validate([$answered])[0];
check($answered['answers']['approach_road_type']==='blm'&&$answered['answers']['approach_gate_present']===false,'Canonical parser preserves select and explicit No');
$invalid=$answered;$invalid['answers']['approach_road_type']='not_a_valid_option';
$rejected=false;try{llama_dispersed_road_validate([$invalid]);}catch(InvalidArgumentException $e){$rejected=true;}
check($rejected,'Road answer must use canonical options');
if(isset($db)){
    $previous=llama_dispersed_road_read($db,3);
    llama_dispersed_road_save($db,3,1,[$answered],$previous['revision']);
    check(llama_dispersed_road_read($db,3)['sections'][0]['answers']===$answered['answers'],'Section-scoped Place question answers round trip');
}
echo "Canonical road question validation passed\n";

$peak=['id'=>101,'name'=>'Peak Season','start_mmdd'=>'05-01','end_mmdd'=>'11-30','is_active'=>1];
$winter=['id'=>102,'name'=>'Closed','start_mmdd'=>'12-01','end_mmdd'=>'04-30','is_active'=>1];
$preview=llama_road_map_season_preview([$peak],[],'101','2026-12-14',true,false);
check($preview['place_open']===true,'Explicit open season establishes road access');
check($preview['season_id']===101&&!$preview['place_closed']&&$preview['preview_name']==='Peak Season','Durfield peak season preview removes only current calendar gap closure');
check(llama_road_map_season_preview([$peak],[],'0','2026-12-14',true,false)['place_closed'],'Current conditions preserve winter gap closure');
check(llama_road_map_season_preview([$peak],[],'999','2026-12-14',true,false)['place_closed'],'Unrelated season cannot open map');
check(llama_road_map_season_preview([$peak],[],'101','2026-12-14',true,true)['place_closed'],'Verified closure overrides open season preview');
check(llama_road_map_season_preview([$peak],[101=>['closed'=>true]],'101','2026-12-14',true,false)['place_closed'],'Canonical seasonal closure answer overrides peak season');
check(llama_road_map_season_preview([$peak,$winter],[],'102','2026-07-14',false,false)['place_closed'],'Closed season preview stays closed even in summer');
$undated=['id'=>103,'name'=>'Peak Season','is_active'=>1];
check(llama_road_map_season_preview([$peak,$undated],[],'103','2026-12-14',true,false)['preview_id']===0,'Undated report does not open a road');
echo "Road season preview projection passed\n";
$popupFacts=llama_road_place_popup_facts_from_answers([
    'land_manager'=>['state'=>'answered','value'=>'U.S. Forest Service'],
    'high_clearance_recommended'=>['state'=>'answered','value'=>'2'],
    'four_wheel_drive_recommended'=>['state'=>'answered','value'=>true],
]);
check($popupFacts===['land_manager'=>'U.S. Forest Service','clearance'=>'required','drive'=>'recommended'],'Popup uses actual Place manager and three-state vehicle answers');
check(llama_road_place_popup_facts_from_answers(['high_clearance_recommended'=>['state'=>'answered','value'=>false],'four_wheel_drive_recommended'=>['state'=>'answered','value'=>'0']])===['clearance'=>'standard','drive'=>'two_wheel'],'Explicit No stays distinct from missing answers');
check(llama_road_place_popup_facts_from_answers(['land_manager'=>['state'=>'unknown','value'=>'USFS'],'high_clearance_recommended'=>['state'=>'unanswered','value'=>'2'],'four_wheel_drive_recommended'=>['state'=>'answered','value'=>3]])===[],'Unknown and invalid Place answers do not invent restrictions or permissions');


$manual=$road;$manual['reported_land']='blm';$manual['land']='unverified';
$manual=llama_dispersed_road_validate([$manual])[0];
check($manual['reported_land']==='blm','Local land report survives validation');
$manualParts=llama_road_land_split([$manual],[$public,$private]);
check($manualParts[1]['land']==='private_unknown'&&$manualParts[1]['reported_land']==='blm','Mapped private parcel is not overwritten by a local land report');
$edited=$manual;$edited['land']='blm';$edited['label']='Main road';
$queries=0;
$editedSections=llama_road_land_editor_save([$edited],[$manual],static function()use(&$queries){++$queries;return null;});
check($queries===0&&$editedSections[0]['land']==='unverified'&&$editedSections[0]['reported_land']==='blm','Metadata edit retains automatic result and does not require network');
$knownPrivate=$manual;$knownPrivate['land']='private_unknown';
check(llama_road_land_editor_save([$edited],[$knownPrivate])[0]['land']==='private_unknown','Existing mapped private classification cannot be replaced by submitted data');
if(isset($db)){
    $previous=llama_dispersed_road_read($db,3);
    llama_dispersed_road_save($db,3,1,[$manual],$previous['revision']);
    check(llama_dispersed_road_read($db,3)['sections'][0]['reported_land']==='blm','Local land report round trip');
}
echo "Manual road land confirmation passed\n";

require_once __DIR__.'/../../app/universal-import-road.php';
$node=static fn($id,$lat,$lon,$tags)=>['type'=>'node','id'=>$id,'lat'=>$lat,'lon'=>$lon,'tags'=>$tags];
$mapped=['elements'=>[
    $node(123,37.005,-107.0003,['tourism'=>'camp_pitch','ref'=>'1']),
    $node(456,37.006,-107.0002,['tourism'=>'camp_site','name'=>'Dispersed camping']),
    $node(789,37.005,-107.003,['tourism'=>'camp_pitch']),
    $node(111,37.005,-107,['tourism'=>'camp_site','access'=>'private']),
    $node(222,37.005,-107,['tourism'=>'picnic_site']),
]];
$discovery=llama_road_discovery('FR 105','Lincoln Creek Dispersed Camping',37.005,-107,$query,static fn($q)=>$mapped);
check(count($discovery['sections'])===2 && count($discovery['sites'])===2,'Discovery keeps official route and nearby mapped campsite points only');
check($discovery['sites']['node-123']['url']==='https://www.openstreetmap.org/node/123','OSM source attribution preserved');
check($discovery['sites']['node-456']['code']==='01' && $discovery['sites']['node-123']['code']==='02','Local Site number follows preview');
$manual=llama_road_discovery_manual($discovery,'[{"latitude":37.004,"longitude":-107}]');
check($manual[0]['code']==='03' && $manual[0]['url']===null,'Manual pin gets next preview number without OSM attribution');
$failed=false;try{llama_road_discovery_manual($discovery,'[{"latitude":38,"longitude":-107}]');}catch(InvalidArgumentException $e){$failed=true;}
check($failed,'Off-road manual pin rejected');
check($discovery['sections'][0]['status']==='unknown','Mapped camping points never authorize camping along road');
check(count(llama_road_discovery_selected($discovery,['node-123']))===1,'Only selected points passed to publication');
$failed=false;try{llama_road_discovery_selected($discovery,['node-999']);}catch(InvalidArgumentException $e){$failed=true;}
check($failed,'Unknown selection rejected');
$incomplete=llama_road_discovery('FR 105','',37.005,-107,$query,static fn($q)=>['remark'=>'timeout','elements'=>[]]);
check($incomplete['sites']===[] && $incomplete['site_error']!=='','Incomplete OSM response is visible, not an empty success');
check(llama_road_discovery_source($discovery)===llama_road_discovery_source(array_replace($discovery,['name'=>'Renamed'])),'Route identity is independent of Place name');
if (isset($db)) {
    $db->beginTransaction();
    $before=llama_dispersed_road_read($db,3);
    llama_dispersed_road_write_locked($db,3,1,$discovery['sections'],$before['revision']);
    check(llama_dispersed_road_read($db,3)['sections']===$discovery['sections'],'Transaction-owned writer preserves exact route');
    $db->rollBack();
    check(llama_dispersed_road_read($db,3)===$before,'Road import rolls back with parent transaction');
}
echo "Dispersed road discovery passed\n";


// Official MVUM facts: use the Mount Elbert route identifier and verified annual dates.
require_once __DIR__.'/../../app/place-road-mvum.php';
$elbertSections=llama_road_import_groups($collection([$elbert]))['6375010465']['sections'];
$mvumRow=['rte_cn'=>'6375010465','bmp'=>0,'emp'=>1.8,'surfacetype'=>'NAT - NATIVE MATERIAL',
    'operationalmaintlevel'=>'2 - HIGH CLEARANCE VEHICLES','seasonal'=>'yearlong',
    'system'=>'NFSR - NATIONAL FOREST SYSTEM ROAD','jurisdiction'=>'FS - FOREST SERVICE'];
foreach (llama_mvum_vehicle_classes() as $key=>$label) {
    $mvumRow[$key]='open';$mvumRow[$key.'_datesopen']='01/01-12/31';
}
$mvumResponse=static fn($row)=>['features'=>[['attributes'=>$row]]];
$mvum=llama_mvum_plan($elbertSections,$mvumResponse($mvumRow));
check($mvum['answers']['road']==='MT. ELBERT (FR 125.B)' && $mvum['answers']['dispersed_road_length']==='1.8','Road number and official mileage are mapped');
check($mvum['answers']['road_surface']==='dirt' && $mvum['answers']['high_clearance_recommended']==='1','Surface and maintenance level mapped to existing questions');
check($mvum['answers']['approach_road_type']==='usfs','Official Forest Service road classification mapped');
check(llama_mvum_season_status($mvum['season'],[['name'=>'Peak Season','start_mmdd'=>null,'end_mmdd'=>null]])==='ready','Undated placeholder does not block recurring Road Access');
check(llama_mvum_season_status($mvum['season'],[['name'=>'Peak Season','start_mmdd'=>'06-01','end_mmdd'=>'08-31']])==='ready','Existing dated camping season does not block official road access');
check(llama_mvum_season_status($mvum['season'],[['name'=>'Closed','start_mmdd'=>'01-01','end_mmdd'=>'12-31','is_active'=>0]])==='ready','Archived camping season does not block official road access');
check(llama_mvum_season_status($mvum['season'],[],['place_open_year_round'=>['state'=>'answered','value'=>'0']])==='ready','Legacy camping operating answer does not veto separate legal access dates');
check(llama_mvum_season_status($mvum['season'],[['name'=>'Road Access','start_mmdd'=>null,'end_mmdd'=>null]])==='fill_placeholder','Existing undated Road Access is filled, not duplicated');
check(llama_mvum_season_status($mvum['season'],[['name'=>'Road Access','start_mmdd'=>'06-01','end_mmdd'=>'08-31']])==='road_schedule_preserved','Explicit road schedule preserved');
check(llama_mvum_season_status($mvum['season'],[array_replace($mvum['season'],['is_active'=>0])])==='archived_schedule','Archived access schedule remains archived');
check(llama_mvum_season_status(null,[],[])==='source_uncertain','Missing official dates reported separately');
$camping=['id'=>100,'name'=>'Peak Season','start_mmdd'=>'06-01','end_mmdd'=>'08-31','is_recurring'=>1,'is_active'=>1];
$access=array_replace($mvum['season'],['id'=>101]);
llama_seasons_validate_schedule([$access,$camping]);
check(llama_season_for_date([$access,$camping],'2027-07-01')['id']===100,'Camping season retains precedence over road access');
check(llama_season_for_date([$access,$camping],'2027-01-01')===null,'Road access must not silently open the camping schedule');
$roadCalendar=llama_operating_calendar_year([$access],[],null,2032,'2032-01-01');
check($roadCalendar['scheduled_days']===366&&$roadCalendar['segments'][0]['name']==='Road Access','Official road access appears in its own year-round calendar');
$campCalendar=llama_operating_calendar_year([$access,$camping],[],null,2032,'2032-01-01');
check($campCalendar['scheduled_days']===92,'Camping calendar remains independent');
if (isset($db)) {
    $db->beginTransaction();
    $first=llama_mvum_save_season($db,3,1,$mvum['season']);
    check($first['id']>0&&$first['status']==='added','Official season persisted alongside existing camping schedule');
    $savedSeasons=llama_seasons_for_place($db,3);
    $savedAccess=llama_season_road_access_schedule($savedSeasons);
    check(count($savedAccess)===1&&$savedAccess[0]['start_mmdd']==='01-01'&&$savedAccess[0]['end_mmdd']==='12-31'&&llama_season_calendar_repeats($savedAccess[0]),'Calendar reads saved annual dates');
    $again=llama_mvum_save_season($db,3,1,$mvum['season']);
    check($again['id']===0&&$again['status']==='already_imported'&&count(llama_season_road_access_schedule(llama_seasons_for_place($db,3)))===1,'Second import does not duplicate dates');
    $db->rollBack();
    $db->beginTransaction();
    $placeholder=llama_season_save($db,3,1,['name'=>'Road Access','notes'=>'Keep my notes']);
    $filled=llama_mvum_save_season($db,3,1,$mvum['season']);
    check($filled['id']===$placeholder&&count(llama_season_road_access_schedule(llama_seasons_for_place($db,3)))===1,'Fill existing placeholder in place');
    $db->rollBack();
}
check($mvum['season']['start_mmdd']==='01-01'&&$mvum['season']['end_mmdd']==='12-31'&&$mvum['season']['is_recurring']===1,'Year-round MVUM dates repeat every year');
check(llama_season_applies_on($mvum['season'],'2032-02-29'),'Annual road access includes leap day');
check(llama_road_season_open($mvum['season'],false),'Year-round road access establishes scheduled road opening, not camping permission');
$roadOnly=array_replace($mvum['season'],['id'=>301,'is_active'=>1]);
$view=llama_road_map_season_preview([$roadOnly],[],0,'2026-12-22',false,false);
check($view['place_open']&&!$view['place_closed'],'Road-only year-round access is open in December');
check(llama_road_map_season_preview([$roadOnly],[],'301','2026-12-22',false,false)['place_open'],'Selecting Road Access in the map previews open road status');
$mixed=llama_road_map_season_preview([$roadOnly,$winter],[],0,'2026-12-22',true,false);
check($mixed['place_open']&&!$mixed['place_closed']&&$mixed['season_ids']===[102,301],'Explicit road access is distinct from a camping seasonal closure while both season IDs retain section closure links');
check(llama_road_map_season_preview([$roadOnly,$winter],[],0,'2026-12-22',true,true)['place_closed'],'Verified closure overrides road access');
$conflicting=$mvumRow;$conflicting['motorhome_datesopen']='06/01-09/30';
check(llama_mvum_plan($elbertSections,$mvumResponse($conflicting))['season']===null,'Differing vehicle access dates do not create a misleading common season');
$seasonal=$mvumRow;
foreach(llama_mvum_vehicle_classes() as $key=>$label) $seasonal[$key.'_datesopen']='05/15-10/31';
$period=llama_mvum_plan($elbertSections,$mvumResponse($seasonal))['season'];
check(llama_road_access_closed_on([$camping,$period],[],'2030-12-01')&&!llama_road_access_closed_on([$camping,$period],[],'2030-06-01'),'Official road access constrains road closures independently of camping dates');
check(llama_season_applies_on($period,'2030-06-01')&&!llama_season_applies_on($period,'2030-12-01'),'Recurring seasonal access follows dates');
check(llama_mvum_plan($elbertSections,$mvumResponse(array_replace($mvumRow,['bmp'=>.5])))===[],'Partial mileage is not generalized to a full route');
check(llama_mvum_plan($elbertSections,$mvumResponse(array_replace($mvumRow,['rte_cn'=>'another'])))===[],'Wrong route identity rejected');
check(llama_mvum_plan($elbertSections,['exceededTransferLimit'=>true,'features'=>[['attributes'=>$mvumRow]]])===[],'Truncated MVUM data rejected');
foreach (['dispersed_road_length','dispersed_road_seasonal_restrictions'] as $key) {
    $field=llama_report_question($key);
    check($field!==null&&$field['report_scopes']===['place']&&llama_place_report_storage_definition($field)===null,'New route question uses the existing Place ledger: '.$key);
}
echo "MVUM route facts and annual calendar passed\n";

// Existing mixed edited roads must resolve the full source route, not count
// short reference fragments plus manually mapped camping spurs as its mileage.
$elbertPlace=['name'=>'Mt. Elbert Dispersed Camping','latitude'=>39.098581,'longitude'=>-106.381492];
$fragment=$elbertSections[0];
$fragment['geometry']['coordinates']=array_slice($fragment['geometry']['coordinates'],0,2);
$manualSpur=llama_dispersed_road_validate([['status'=>'scouted','source'=>'manual',
    'geometry'=>['type'=>'LineString','coordinates'=>[[-106.3814924,39.0985811],[-106.38149,39.099]]]]])[0];
$edited=[$fragment,$manualSpur];
$editedBefore=$edited;
$mvumQuery=static fn($params)=>$mvumResponse($mvumRow);
$recovered=llama_mvum_lookup_existing($elbertPlace,$edited,$elbertQuery,$mvumQuery);
check($recovered===$mvum && $edited===$editedBefore,'Mixed road recovers full official route facts without editing saved geometry or statuses');
$unkeyed=$fragment;unset($unkeyed['route_key']);
check(llama_mvum_lookup_existing($elbertPlace,[$unkeyed,$manualSpur],$elbertQuery,$mvumQuery)===$mvum,'Older road without a route key recovers by exact name and proximity');
check(llama_mvum_lookup_existing($elbertPlace,[$manualSpur],$elbertQuery,$mvumQuery)===$mvum,'Manually mapped road may resolve a unique nearby official road');
$otherRef=llama_road_import_groups($collection([$nextBranch]))['6643010465']['sections'][0];
check(llama_mvum_lookup_existing($elbertPlace,[$fragment,$otherRef,$manualSpur],$elbertQuery,$mvumQuery)===[],'Competing official route keys are not silently combined');
$offRoad=$manualSpur;$offRoad['geometry']['coordinates']=[[-106,39],[-106.01,39.01]];
check(llama_mvum_lookup_existing($elbertPlace,[$offRoad],$elbertQuery,$mvumQuery)===[],'Manual geometry far from matched road cannot import unrelated facts');
echo "Existing edited road MVUM recovery passed\n";

// Reviewed new Site inventory receives editable hookup baselines only on dispersed Places.
require_once __DIR__.'/../../app/place-report/campsite-baseline.php';
if (isset($db)) {
    $db->exec("ALTER TABLE place_campsites MODIFY id BIGINT AUTO_INCREMENT,
        ADD site_code VARCHAR(100), ADD site_name VARCHAR(100), ADD raw_site_type VARCHAR(100),
        ADD site_type VARCHAR(100), ADD source_provider VARCHAR(100), ADD source_external_id VARCHAR(255)");
    $db->exec("CREATE TABLE place_campsite_facts(campsite_id BIGINT PRIMARY KEY,source_provider VARCHAR(100),
        source_external_id VARCHAR(255),source_url VARCHAR(255),electric_hookup TINYINT NULL,
        water_hookup TINYINT NULL,sewer_hookup TINYINT NULL)");
    $db->exec("CREATE TABLE admin_audit_log(actor_user_id BIGINT,target_user_id BIGINT NULL,
        action VARCHAR(100),summary TEXT,metadata TEXT,ip_address VARCHAR(64) NULL)");
    $inventory=['url'=>'https://www.openstreetmap.org/','rows'=>[
        ['code'=>'01','key'=>'1','type'=>'unknown','matches'=>[]]
    ]];
    $db->beginTransaction();
    // Place #1 was deliberately deleted earlier to test cascading cleanup.
    $dispersed=llama_site_inventory_apply($db,3,1,$inventory,'Universal Importer');
    $developed=llama_site_inventory_apply($db,2,1,$inventory,'Official website');
    $read=$db->prepare('SELECT electric_hookup,water_hookup,sewer_hookup FROM place_campsite_facts WHERE campsite_id=?');
    $read->execute([$dispersed['added'][0]['id']]);
    $values=llama_place_report_campsite_utility_values($read->fetch(PDO::FETCH_ASSOC));
    check($values['hookup_electric_service']==='none' && $values['hookup_water']==='0'
        && $values['hookup_sewer']==='0' && $values['site_hookups_available']==='0',
        'Dispersed defaults reach the questionnaire as explicit No.');
    $read->execute([$developed['added'][0]['id']]);
    check(llama_place_report_campsite_utility_values($read->fetch(PDO::FETCH_ASSOC))===[],
        'Developed Site hookups remain unanswered.');
    $db->rollBack();
}


require_once __DIR__.'/../../app/usfs-road-catalog.php';
$stateGeometry=['rings'=>[[[-107,39],[-107,40],[-106,40],[-106,39],[-107,39]]],'spatialReference'=>['wkid'=>4326]];
$catalogResponse=static fn($key,$more)=>['features'=>[['attributes'=>['rte_cn'=>$key,'roadid'=>'125.B','roadname'=>'MT. ELBERT','forest'=>'San Isabel','district'=>'Leadville']]],'exceededTransferLimit'=>$more];
$catalogBatch=llama_usfs_catalog_batch($stateGeometry,'',static function($params)use($catalogResponse) {
    check($params['geometryType']==='esriGeometryPolygon'&&$params['groupByFieldsForStatistics']==='rte_cn','Catalog uses official state polygon and groups by unique route identity');
    return $catalogResponse('6375010465',true);
});
check(count($catalogBatch['rows'])===1&&$catalogBatch['next']==='6375010465','Stable cursor advances beyond the last official route');
$next=llama_usfs_catalog_batch($stateGeometry,$catalogBatch['next'],static function($params)use($catalogResponse) {
    check(str_contains($params['where'],"rte_cn > '6375010465'"),'Keyset query does not rely on ignored ArcGIS result offsets');
    return $catalogResponse('6376010465',false);
});
check($next['rows'][0]['key']==='6376010465'&&$next['next']==='','Final catalog batch is explicit');
$empty=llama_usfs_catalog_batch($stateGeometry,'',static fn($p)=>['features'=>[]]);
check($empty===['rows'=>[],'next'=>''],'An actual empty road response is distinguished from network failure');
$failed=false;try {llama_usfs_catalog_batch($stateGeometry,'',static fn($p)=>['error'=>['code'=>400]]);}catch(RuntimeException $e){$failed=true;}
check($failed,'A source error does not become a zero-road state');
$fetch=static function(string $url)use($stateGeometry):array {
    check(str_contains(urldecode($url),"NAME='Delaware'"),'Every state slug uses its own official boundary');
    return ['body'=>json_encode(['features'=>[['attributes'=>['NAME'=>'Delaware'],'geometry'=>$stateGeometry]]],JSON_THROW_ON_ERROR)];
};
$calls=0;
$delaware=llama_usfs_catalog_start('delaware',$fetch,static function($params)use(&$calls) {
    ++$calls;return $calls===1?['error'=>['code'=>400]]:['features'=>[]];
});
check($calls===2&&$delaware['offset']===0.003&&$delaware['batch']['rows']===[],'Retry complex state boundary before accepting real empty response');
$plan=llama_usfs_catalog_plan('colorado',$catalogBatch['rows'][0],$stateGeometry,static function($params)use($collection,$elbert,$mvumResponse,$mvumRow) {
    check(str_contains($params['where'],"rte_cn='6375010465'"),'Inspect exact selected route, never name or proximity matching');
    return $params['f']==='geojson'?$collection([$elbert]):$mvumResponse($mvumRow);
});
check($plan['state']==='Colorado'&&$plan['route_key']==='6375010465'&&$plan['sections']===$elbertSections,'Reviewed source geometry and state retained');
check($plan['mvum']['season']['start_mmdd']==='01-01'&&$plan['mvum']['season']['end_mmdd']==='12-31','Reviewed calendar is derived from official access dates');
check($plan['sites']===[]&&$plan['sections'][0]['status']==='unknown','Road catalog creates no assumed campsites or camping permission');
check(llama_road_discovery_source($plan)['record_id']===llama_road_discovery_source(array_replace($plan,['catalog_mvum'=>false]))['record_id'],'Old and new road imports share duplicate identity');
echo "Nationwide state road catalog, exact route selection and calendar review passed\n";


$scopes=llama_usfs_catalog_scopes($stateGeometry,static function($params) {
    check($params['returnDistinctValues']==='true'&&$params['outFields']==='forestname,districtname','Forest and district options use the entire selected state');
    return ['features'=>[
        ['attributes'=>['forestname'=>'San Juan National Forest','districtname'=>'Columbine Ranger District']],
        ['attributes'=>['forestname'=>'San Juan National Forest','districtname'=>'Mancos-Dolores Ranger District']],
    ]];
});
$key=hash('sha256','San Juan National Forest|Columbine Ranger District');
check(count($scopes)===3&&isset($scopes[$key]),'Combined dropdown offers whole forest and ranger districts');
$filtered=llama_usfs_catalog_batch($stateGeometry,'',static function($params)use($catalogResponse) {
    check(str_contains($params['where'],"forestname='San Juan National Forest'")&&str_contains($params['where'],"districtname='Columbine Ranger District'")&&str_contains($params['where'],"UPPER(id) LIKE '591%'"),'Filter applies before the source grouping and keyset batch limit');
    return $catalogResponse('772010590',false);
},'FR 591',$scopes[$key]);
check($filtered['rows'][0]['key']==='772010590','Filtered search can return a route not in the first unfiltered batch');
check(str_contains(llama_usfs_catalog_search_filter('Lime Creek'),"UPPER(name) LIKE '%LIME CRK%'"),'Source CRK abbreviation matches familiar road names');
$failed=false;try {llama_usfs_catalog_search_filter("591%");}catch(InvalidArgumentException $e){$failed=true;}
check($failed,'User input cannot introduce wildcard query expressions');
echo "Nationwide forest/district and road-name filters passed\n";

check(llama_usfs_catalog_family_member('253','253.1A')&&llama_usfs_catalog_family_member('253','253A')&&!llama_usfs_catalog_family_member('253','2530')&&!llama_usfs_catalog_family_member('253','253'),'Only explicit numbered branches are family candidates.');
$familyRoot=['key'=>'parent','id'=>'253','name'=>'Big Meadows','forest'=>'Same Forest','district'=>'Same District'];
$familyRows=[
    ['key'=>'a','id'=>'253.1A','name'=>'Branch','forest'=>'Same Forest','district'=>'Same District'],
    ['key'=>'b','id'=>'253.1B','name'=>'Branch','forest'=>'Same Forest','district'=>'Same District'],
    ['key'=>'c','id'=>'253.1C','name'=>'Branch','forest'=>'Other Forest','district'=>'Same District'],
    ['key'=>'d','id'=>'253','name'=>'Other parent','forest'=>'Same Forest','district'=>'Same District'],
    ['key'=>'e','id'=>'2531','name'=>'Not branch','forest'=>'Same Forest','district'=>'Same District'],
    ['key'=>'f','id'=>'253.1F','name'=>'Branch','forest'=>'Same Forest','district'=>'Other District'],
];
check(array_keys(llama_usfs_catalog_family_candidates($familyRoot,$familyRows))===['a','b'],'Do not combine repeated identifiers or different forest/district scopes.');
$sectionFor=static fn($key,$coords)=>['sections'=>[['geometry'=>['coordinates'=>$coords]]],'invalid'=>false];
$familyGeometry=['parent'=>$sectionFor('parent',[[-107,39],[-107,39.01]]),
    'direct'=>$sectionFor('direct',[[-107,39.005],[-107.002,39.005]]),
    'transitive'=>$sectionFor('transitive',[[-107.002,39.005],[-107.003,39.006]]),
    'held'=>$sectionFor('held',[[-107.02,39.02],[-107.03,39.025]])];
$familyConnected=llama_usfs_catalog_connected_family('parent',$familyGeometry);
check(array_keys($familyConnected)===['parent','direct','transitive']&&$familyConnected['transitive']['via']==='direct','Connected spurs can extend through a genuine connector; disconnected routes held.');
echo "Connected USFS road family checks passed\n";

require_once __DIR__.'/../../app/usfs-road-catalog-cache.php';
$scopedRow=static fn($key,$forest,$district,$id)=>['attributes'=>['rte_cn'=>$key,'forestname'=>$forest,'districtname'=>$district,'roadid'=>$id,'roadname'=>'Road']];
$cacheCalls=0;
$sourceBatch=llama_usfs_cache_source_batch($stateGeometry,'',static function($params)use(&$cacheCalls,$scopedRow){
    ++$cacheCalls;
    check($params['groupByFieldsForStatistics']==='rte_cn,forestname,districtname','Cache captures real scope pairs for each route.');
    return $cacheCalls===1?['features'=>[$scopedRow('100','Forest A','District A','253'),$scopedRow('101','Forest A','District A','253.1A')],'exceededTransferLimit'=>true]:
        ['features'=>[$scopedRow('101','Forest A','District A','253.1A'),$scopedRow('101','Forest B','District B','253.1A')]];
});
check($cacheCalls===2&&$sourceBatch['next']==='101'&&count($sourceBatch['rows'])===3,'Boundary route scopes are completed before cursor advances.');
[$where,$params]=llama_usfs_cache_where(1,'FR 253',['forest'=>'Forest A','district'=>'District A']);
check($params===[1,'Forest A','District A','253%']&&str_contains($where,'road_id LIKE ?'),'Local road search keeps forest, district and exact numeric family prefix.');
if (($dsn=getenv('LLAMA_DISPERSED_TEST_DSN'))!==false&&$dsn!=='') {
    $cacheDb=new PDO($dsn,'root',(string)getenv('LLAMA_DISPERSED_TEST_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $cacheDb->exec(file_get_contents(__DIR__.'/../migrations/20270102_usfs_road_catalog_reference.sql'));
    $cacheDb->exec("INSERT INTO usfs_road_catalog_runs(state_slug,geometry_json,status,rows_cached,completed_at) VALUES ('colorado','{}','completed',2,UTC_TIMESTAMP())");
    $run=(int)$cacheDb->lastInsertId();
    $q=$cacheDb->prepare('INSERT INTO usfs_road_catalog_routes(run_id,route_key,scope_key,road_id,road_name,forest,district) VALUES (?,?,?,?,?,?,?)');
    foreach($sourceBatch['rows'] as $row)$q->execute([$run,$row['key'],$row['scope_key'],$row['id'],$row['name'],$row['forest'],$row['district']]);
    $all=llama_usfs_cache_browse($cacheDb,$run,'253',[],1);
    $second=llama_usfs_cache_browse($cacheDb,$run,'253',['forest'=>'Forest B','district'=>'District B'],1);
    check($all['total']===2&&count($all['rows'])===2,'Local unfiltered catalog counts unique route identities, not scope overlaps.');
    check($second['total']===1&&$second['rows'][0]['key']==='101','Route crossing districts is searchable in each actual scope.');
    check(llama_usfs_cache_run($cacheDb,'colorado','completed')['id']==$run,'Completed generation is selected.');
    echo "Local USFS catalog storage checks passed\n";
}
