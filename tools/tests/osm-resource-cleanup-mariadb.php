<?php
declare(strict_types=1);
$dsn=(string)getenv('LLAMA_OSM_TEST_DSN');
if (!preg_match('/(?:^|;)dbname=llama_osm_import_test(?:;|$)/',$dsn)) throw new RuntimeException('Disposable test database required.');
require_once dirname(__DIR__,2).'/app/osm-resource-cleanup.php';
$db=new PDO($dsn,(string)getenv('LLAMA_OSM_TEST_USER'),(string)getenv('LLAMA_OSM_TEST_PASSWORD'),[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
]);
$assert=static function(bool $ok,string $message):void { if (!$ok) throw new RuntimeException('FAIL: '.$message); };
$root=dirname(__DIR__,2);
foreach (['20261108_resource_submissions.sql','20261115_facility_parent_place.sql','20261115_resource_facility_experience.sql','20261118_resource_scout_report_ledger.sql'] as $migration) {
    if ($migration==='20261115_resource_facility_experience.sql' && $db->query("SHOW COLUMNS FROM resources LIKE 'experience_json'")->fetch()) continue;
    $db->exec(file_get_contents($root.'/tools/migrations/'.$migration));
}
$region='new-mexico'; $date=gmdate('Y-m-d'); $batch=str_repeat('a',32);
$db->prepare("INSERT INTO osm_resource_import_jobs (region,batch_id,status,snapshot_date) VALUES (?,?,'complete',?)")->execute([$region,$batch,$date]);
$resource=$db->prepare("INSERT INTO resources (resource_type,marker_service_type,name,slug,latitude,longitude,state_region,country_code,hours_mode,status,source_provider,source_external_id,source_updated_at,updated_by) VALUES (?,?,?,?,?,?,'New Mexico','US','unknown','unknown','OpenStreetMap',?,?,42)");
$service=$db->prepare("INSERT INTO resource_services (resource_id,service_type,status,fee_status,sort_order,is_active) VALUES (?,?,'unknown','unknown',0,1)");
$ledger=$db->prepare("INSERT INTO osm_resource_publications (osm_type,osm_id,region,source_snapshot,disposition,resource_id) VALUES ('node',?,?,?,'published',?)");
$reference=$db->prepare("INSERT INTO osm_nearest_services (region,osm_type,osm_id,service_type,name,latitude,longitude,snapshot_date) VALUES (?,'node',?,?,?,?,?,?)");
$fixture=static function(int $osm,string $old,array $new) use ($db,$region,$date,$resource,$service,$ledger,$reference):int {
    $name='Cleanup fixture '.$osm;
    $lat=33+($osm-5000)*0.001;
    $resource->execute([$old==='trash'?'waste_disposal':'water_station',$old,$name,llama_resource_slug($name),$lat,-106,'node/'.$osm,$date.' 00:00:00']);
    $id=(int)$db->lastInsertId();
    $service->execute([$id,$old]);
    $ledger->execute([$osm,$region,json_encode(['name'=>$name,'latitude'=>$lat,'longitude'=>-106,'services'=>[$old]],JSON_THROW_ON_ERROR),$id]);
    foreach ($new as $type) $reference->execute([$region,$osm,$type,$name,$lat,-106,$date]);
    return $id;
};
$fountain=$fixture(5001,'potable_water',['potable_water']);
$tap=$fixture(5002,'potable_water',['water_fill','potable_water']);
$bottle=$fixture(5003,'potable_water',['bottle_refill','potable_water']);
$nonpotable=$fixture(5004,'potable_water',['water_fill']);
$trash=$fixture(5005,'trash',['trash']);
$public=$fixture(5006,'trash',['trash','public_trash']);
$missing=$fixture(5007,'trash',[]);
$edited=$fixture(5008,'potable_water',['potable_water']);
$verified=$fixture(5009,'potable_water',['potable_water']);
$photo=$fixture(5010,'potable_water',['potable_water']);
$submission=$fixture(5011,'trash',['trash']);
$archived=$fixture(5012,'potable_water',['water_fill']);
$manualService=$fixture(5013,'potable_water',['potable_water']);
$iceTap=$fixture(5114,'potable_water',['water_fill']);
$db->prepare('UPDATE osm_nearest_services SET address_tags=? WHERE region=? AND osm_id=?')
    ->execute([json_encode(['man_made'=>'water_tap','drinking_water'=>'no']),$region,5114]);
$db->prepare("UPDATE resources SET notes='Scout notes' WHERE id=?")->execute([$edited]);
$db->prepare('UPDATE resources SET verified_at=UTC_TIMESTAMP() WHERE id=?')->execute([$verified]);
$db->prepare("INSERT INTO resource_images (resource_id,src) VALUES (?,'/photo.jpg')")->execute([$photo]);
$db->prepare("INSERT INTO resource_submissions (submitted_by,name,target_resource_id,form_data) VALUES (42,'Scout update',?,'{}')")->execute([$submission]);
$db->prepare('UPDATE resources SET is_active=0 WHERE id=?')->execute([$archived]);
$db->prepare("UPDATE resource_services SET fee_description='Manual fee' WHERE resource_id=?")->execute([$manualService]);
for ($i=5014;$i<=5113;$i++) $fixture($i,'potable_water',['potable_water']);
$assert(llama_osm_cleanup_status($db,$region)['ready'],'Completed classified snapshot ready');
$assert(llama_osm_cleanup_status($db,'hawaii')['status']==='missing','Missing state reported');
$db->prepare("UPDATE osm_resource_import_jobs SET status='error',message='State exceeds the configured 50,000 point-record limit.' WHERE region=?")->execute([$region]);
$blocked=llama_osm_cleanup_status($db,$region);
$assert(!$blocked['ready'] && $blocked['status']==='error' && str_contains($blocked['message'],'50,000'),'Actual refresh failure reported');
try {
    llama_osm_cleanup_snapshot($db,$region);
    throw new LogicException('Failed refresh accepted');
} catch (RuntimeException $e) { $assert(str_contains($e->getMessage(),'50,000'),'Cleanup reports exact failure'); }
$db->prepare("UPDATE osm_resource_import_jobs SET status='queued' WHERE region=?")->execute([$region]);
$assert(llama_osm_cleanup_status($db,$region)['status']==='queued','Queued state not mistaken for completed refresh');
$db->prepare("UPDATE osm_resource_import_jobs SET status='complete' WHERE region=?")->execute([$region]);
$first=llama_osm_cleanup_step($db,$region,0,'preview',42);
$assert(!$first['done'] && array_sum(array_intersect_key($first,array_flip(['archived','reclassified','kept','preserved'])))===100,'Preview limited to 100');
$second=llama_osm_cleanup_step($db,$region,$first['cursor'],'preview',42,$first['batch']);
$assert($second['done'],'Preview finishes remaining batch');
$active=static function(int $id) use ($db):int { $s=$db->prepare('SELECT is_active FROM resources WHERE id=?');$s->execute([$id]);return (int)$s->fetchColumn(); };
$assert($active($fountain)===1 && $active($trash)===1,'Preview is read-only');
try {
    llama_osm_cleanup_step($db,$region,0,'apply',42,str_repeat('b',32));
    throw new LogicException('Stale snapshot accepted');
} catch (RuntimeException $e) { $assert(str_contains($e->getMessage(),'changed'),'Stale snapshot rejected'); }
$a=llama_osm_cleanup_step($db,$region,0,'apply',42,$batch);
$b=llama_osm_cleanup_step($db,$region,$a['cursor'],'apply',42,$batch);
$assert($b['done'] && $a['archived']+$b['archived']===102 && $a['reclassified']+$b['reclassified']===3,'Expected archive and reclassification totals');
$assert($active($fountain)===0 && $active($trash)===0,'Unqualified untouched listings archived');
foreach ([$public,$missing,$edited,$verified,$photo,$submission,$manualService,$tap,$bottle,$nonpotable] as $id) $assert($active($id)===1,'Protected or qualified record stays active: '.$id);
$assert($active($archived)===0,'Deliberate archive unchanged');
$assert($active($iceTap)===1,'Unqualified existing water fixture remains for explicit archive review');
$read=$db->prepare('SELECT marker_service_type FROM resources WHERE id=?');
foreach ([[$tap,'water_fill'],[$bottle,'bottle_refill'],[$nonpotable,'water_fill'],[$iceTap,'potable_water']] as [$id,$type]) {
    $read->execute([$id]);$assert($read->fetchColumn()===$type,'Reclassified marker on existing ID');
}
$read=$db->prepare('SELECT service_type FROM resource_services WHERE resource_id=? ORDER BY sort_order,id');
$read->execute([$tap]);$assert($read->fetchAll(PDO::FETCH_COLUMN)===['water_fill','potable_water'],'Potability retained when source supports it');
$read->execute([$nonpotable]);$assert($read->fetchAll(PDO::FETCH_COLUMN)===['water_fill'],'No unsupported potability claim');
$reason=$db->prepare('SELECT reason FROM osm_resource_publications WHERE resource_id=?');
$reason->execute([$fountain]);$assert(str_starts_with($reason->fetchColumn(),'Automatically archived'),'Automatic archive distinguished in ledger');
$reason->execute([$archived]);$assert($reason->fetchColumn()===null,'Manual archive has no automatic reason');
$again=llama_osm_cleanup_step($db,$region,0,'apply',42,$batch);
$assert($again['archived']===0 && $again['reclassified']===0,'Cleanup repeat safe');
$reasons=array_column($again['preserved_rows'],'reason','id');
$assert(($reasons[$missing] ?? '')==='Missing from refreshed source','Missing source reason visible');
$assert(str_contains($reasons[$iceTap]??'','Non-drinking-water tap'),'Legacy cleanup will not promote Ouray-type taps into fill stations');
$assert(($reasons[$verified] ?? '')==='Verified Resource','Verification protection explained');
$assert(($reasons[$photo] ?? '')==='Photos, hours or Scout contributions','Photo protection explained');
$previewMissing=llama_osm_cleanup_step($db,$region,0,'preview',42,'',true);
$assert($previewMissing['archived']===1 && $active($missing)===1,'Optional missing-source preview read-only');
$applyMissing=llama_osm_cleanup_step($db,$region,0,'apply',42,$batch,true);
$assert($applyMissing['archived']===1 && $active($missing)===0,'Explicit missing-source cleanup archives untouched record');
foreach ([$edited,$verified,$photo,$submission,$manualService,$public] as $id) $assert($active($id)===1,'Second pass protects edited or qualifying record');
echo "PASS: OSM cleanup preview, 100-row batches, retained IDs, archive provenance and manual protections.\n";

require_once $root.'/app/osm-published-property-cleanup.php';
$db->exec(file_get_contents($root.'/tools/migrations/20261127_osm_browser_import.sql'));
$db->exec(file_get_contents($root.'/tools/migrations/20261213_osm_full_state_queue.sql'));
$property='way/987600';
$propertyTags=['llama:context:id'=>$property,'llama:context:kind'=>'campus','llama:context:name'=>'Example University'];
$propertyFixture=static function(int $osm) use ($db,$region,$date,$resource,$service,$ledger,$reference,$propertyTags):int {
    $name='Institution fixture '.$osm; $lat=34+($osm-6000)*0.001;
    $resource->execute(['restroom_facility','toilet',$name,llama_resource_slug($name),$lat,-106,'node/'.$osm,$date.' 00:00:00']);
    $id=(int)$db->lastInsertId();
    $service->execute([$id,'toilet']);
    $ledger->execute([$osm,$region,json_encode(['osm_type'=>'node','osm_id'=>$osm,'name'=>$name,'latitude'=>$lat,'longitude'=>-106,'services'=>['toilet']],JSON_THROW_ON_ERROR),$id]);
    $reference->execute([$region,$osm,'toilet',$name,$lat,-106,$date]);
    $db->prepare('UPDATE osm_nearest_services SET address_tags=? WHERE region=? AND osm_id=?')->execute([json_encode($propertyTags),$region,$osm]);
    return $id;
};
$untouched=$propertyFixture(6001);
// An individual fixture's public label must not bypass the enclosing campus.
$db->prepare('UPDATE osm_nearest_services SET address_tags=? WHERE region=? AND osm_id=6001')->execute([json_encode($propertyTags+['access'=>'yes']),$region]);
$protectedVerified=$propertyFixture(6002);
$protectedPhoto=$propertyFixture(6003);
$protectedService=$propertyFixture(6004);
$protectedNotes=$propertyFixture(6005);
$protectedMoved=$propertyFixture(6006);
$stale=$propertyFixture(6007);
$protectedPlace=$propertyFixture(6008);
$protectedUpdated=$propertyFixture(6009);
$db->prepare('UPDATE resources SET verified_at=UTC_TIMESTAMP() WHERE id=?')->execute([$protectedVerified]);
$db->prepare("INSERT INTO resource_images (resource_id,src) VALUES (?,'/property-photo.jpg')")->execute([$protectedPhoto]);
$db->prepare("UPDATE resource_services SET fee_description='Manual fee' WHERE resource_id=?")->execute([$protectedService]);
$db->prepare("UPDATE resources SET notes='Keep my notes' WHERE id=?")->execute([$protectedNotes]);
$db->prepare('UPDATE resources SET latitude=latitude+0.01 WHERE id=?')->execute([$protectedMoved]);
$db->prepare("UPDATE osm_nearest_services SET snapshot_date='2000-01-01' WHERE osm_id=6007 AND region=?")->execute([$region]);
$db->prepare("UPDATE resources SET parent_place_id=1 WHERE id=?")->execute([$protectedPlace]);
$db->prepare('UPDATE resources SET updated_at=DATE_ADD(created_at,INTERVAL 5 SECOND) WHERE id=?')->execute([$protectedUpdated]);
$assert(llama_osm_published_property_groups($db,$region)===[],'Point-only snapshot cannot provide property cleanup');
$db->prepare("UPDATE osm_resource_import_jobs SET import_mode='full' WHERE region=?")->execute([$region]);
$groups=llama_osm_published_property_groups($db,$region);
$assert(count($groups)===1 && $groups[0]['property_id']===$property && (int)$groups[0]['total']===8,'Current full snapshot groups published fixtures, excludes stale rows');
$preview=llama_osm_published_property_preview($db,$region,$property);
$assert($preview['eligible']===[$untouched] && count($preview['rows'])===8,'Only untouched fixture eligible: '.json_encode($preview['rows']));
$assert($active($untouched)===1,'Preview makes no edits');
$db->prepare("UPDATE resources SET notes='Changed after preview' WHERE id=?")->execute([$untouched]);
try {
    llama_osm_published_property_archive($db,$region,$property,$preview['token'],42);
    throw new LogicException('Stale group accepted');
} catch (RuntimeException $e) {$assert(str_contains($e->getMessage(),'changed'),'Stale group rejected');}
$assert($active($untouched)===1,'Rejected group changes nothing');
$db->prepare('UPDATE resources SET notes=NULL,updated_at=created_at WHERE id=?')->execute([$untouched]);
$preview=llama_osm_published_property_preview($db,$region,$property);
$assert(llama_osm_published_property_archive($db,$region,$property,$preview['token'],42)===1,'Explicit archive applies only eligible fixtures');
$assert($active($untouched)===0,'Eligible fixture archived');
foreach ([$protectedVerified,$protectedPhoto,$protectedService,$protectedNotes,$protectedMoved,$protectedPlace,$protectedUpdated,$stale] as $id)
    $assert($active($id)===1,'Protected Resource stays active: '.$id);
$assert(llama_osm_published_property_preview($db,$region,$property)['eligible']===[],'Archived Resource not offered again');
$reason->execute([$untouched]);
$assert(str_contains((string)$reason->fetchColumn(),$property),'Property archive provenance retained');
// Automatic protections do not prevent an explicit individual admin archive.
try {
    llama_osm_published_property_archive_one($db,$region,$property,$stale,42);
    throw new LogicException('An unrelated Resource was accepted');
} catch (InvalidArgumentException $e) {
    $assert($active($stale)===1,'Resource outside the current preview is untouched');
}
$afterManual=llama_osm_published_property_archive_one($db,$region,$property,$protectedNotes,42);
$assert($active($protectedNotes)===0 && !in_array($protectedNotes,array_column($afterManual['rows'],'id'),true),'Protected Resource manually archived and removed from preview');
$assert($active($protectedPhoto)===1 && $active($protectedVerified)===1,'Individual archive does not change other fixtures');
$q=$db->prepare('SELECT notes FROM resources WHERE id=?'); $q->execute([$protectedNotes]);
$assert($q->fetchColumn()==='Keep my notes','Manual archive retains details');
admin_resource_restore($db,42,$protectedNotes);
$assert($active($protectedNotes)===1,'Individual archive is reversible through existing restore');

$manualPreview=llama_osm_published_property_preview($db,$region,$property);
try {
    llama_osm_published_property_archive($db,$region,$property,$manualPreview['token'],42,[$protectedUpdated,$stale]);
    throw new LogicException('Selected out-of-preview Resource accepted');
} catch (InvalidArgumentException $e) {
    $assert($active($protectedUpdated)===1 && $active($stale)===1,'Invalid selection changes no Resources');
}
try {
    llama_osm_published_property_archive($db,$region,$property,$preview['token'],42,[$protectedUpdated,$protectedNotes]);
    throw new LogicException('Stale manual group accepted');
} catch (RuntimeException $e) {
    $assert(str_contains($e->getMessage(),'changed') && $active($protectedUpdated)===1,'Stale manual preview rejected');
}
$assert(llama_osm_published_property_archive($db,$region,$property,$manualPreview['token'],42,[$protectedUpdated,$protectedNotes])===2,'Explicit selected archive includes protected but reviewed rows');
$assert($active($protectedUpdated)===0 && $active($protectedNotes)===0,'Both selected Resources archived');
foreach ([$protectedPhoto,$protectedVerified,$protectedService,$protectedMoved,$protectedPlace,$stale] as $id)
    $assert($active($id)===1,'Unselected protected or outside Resource stays active');
$q->execute([$protectedNotes]);
$assert($q->fetchColumn()==='Keep my notes','Explicit selected archive preserves Resource details');
admin_resource_restore($db,42,$protectedUpdated);
admin_resource_restore($db,42,$protectedNotes);
$assert($active($protectedUpdated)===1 && $active($protectedNotes)===1,'Selected archives are reversible');
echo "PASS: explicit multi-select archive, stale preview safety, outside selection rejection and restore.\n";

echo "PASS: published property preview, stale-token rejection and protected group archiving.\n";

require_once $root.'/app/osm-property-lookup.php';
// Run the existing-Resource provider failure test after the parent Place
// migration is installed by this integration suite.
$pendingId=$fixture(6200,'potable_water',['potable_water']);
$unavailable=static function(array $points):array {throw new LlamaOsmPropertyUnavailable('Mock provider unavailable');};
try {
    llama_osm_property_lookup_step($db,$region,true,$unavailable,0);
    throw new LogicException('First failure did not request fallback');
} catch (LlamaOsmBrowserRetry $e) {
    $assert($e->retryAfter===30,'First failure allows provider fallback');
}
$deferred=llama_osm_property_lookup_step($db,$region,true,$unavailable,1);
$assert($deferred['done'] && $deferred['deferred'],'Second provider failure does not block local reconciliation');
$assert(!str_contains((string)$db->query("SELECT address_tags FROM osm_nearest_services WHERE region='new-mexico' AND osm_id=6200")->fetchColumn(),'llama:context:checked'),'Provider failure does not mark source checked');
$assert($active($pendingId)===1,'Provider failure does not change the published Resource');
$db->prepare('DELETE FROM osm_resource_publications WHERE resource_id=?')->execute([$pendingId]);
$db->prepare('DELETE FROM resource_services WHERE resource_id=?')->execute([$pendingId]);
$db->prepare('DELETE FROM resources WHERE id=?')->execute([$pendingId]);
$db->exec("DELETE FROM osm_nearest_services WHERE region='new-mexico' AND osm_id=6200");
echo "PASS: nonblocking property failure preserves existing Resources and unchecked data.\n";
