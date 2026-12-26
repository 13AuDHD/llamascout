<?php
declare(strict_types=1);
$dsn=(string)getenv('LLAMA_OSM_TEST_DSN');
if (!preg_match('/(?:^|;)dbname=llama_osm_import_test(?:;|$)/',$dsn)) throw new RuntimeException('Disposable test database required.');
require_once dirname(__DIR__,2).'/app/resource-map-query.php';
$db=new PDO($dsn,(string)getenv('LLAMA_OSM_TEST_USER'),(string)getenv('LLAMA_OSM_TEST_PASSWORD'),[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
]);
$assert=static function(bool $ok,string $message):void { if (!$ok) throw new RuntimeException('FAIL: '.$message); };
// Runs after the publication fixture, which installs the native Resource tables.
$db->exec('ALTER TABLE resources ADD COLUMN IF NOT EXISTS parent_place_id BIGINT UNSIGNED NULL');
$db->exec('DELETE FROM resource_services; DELETE FROM resources');
$add=$db->prepare("INSERT INTO resources (resource_type,marker_service_type,name,slug,latitude,longitude,status,is_active,parent_place_id) VALUES ('water_station','potable_water',?,?,?,?, 'unknown',?,?)");
$service=$db->prepare("INSERT INTO resource_services (resource_id,service_type,status,fee_status,is_active) VALUES (?,?,'unknown','unknown',?)");
$insert=static function(string $name,float $lat,float $lon,array $types,int $active=1,?int $parent=null) use ($db,$add,$service):int {
    $add->execute([$name,llama_resource_slug($name),$lat,$lon,$active,$parent]);
    $id=(int)$db->lastInsertId();
    foreach ($types as $type) $service->execute([$id,$type,1]);
    return $id;
};
for ($i=1;$i<=260;$i++) $insert('Water '.$i,37.0+$i/10000,-107.0,['potable_water','dump_station']);
$insert('Outside viewport',40,-110,['potable_water']);
$insert('Facility',37.01,-107,['potable_water'],1,1);
$insert('Inactive',37.01,-107,['potable_water'],0);
$guestId=$insert('Laundry',37.01,-107,['laundry']);
$db->prepare("UPDATE resources SET access_policy='registered_guests' WHERE id=?")->execute([$guestId]);
$insert('East dateline',60,179.8,['potable_water']);
$insert('West dateline',60,-179.8,['potable_water']);
$q=['south'=>36.9,'north'=>37.1,'west'=>-107.1,'east'=>-106.9,'zoom'=>10,'services'=>'potable_water,dump_station'];
$r=llama_resource_map_query($db,$q);
$assert($r['mode']==='markers' && count($r['resources'])===250 && $r['truncated'],'Bounded individual marker query');
$assert(count(array_unique(array_column($r['resources'],'id')))===250,'Multi-service Resource appears once');
$assert($r['resources'][0]['name']==='Water 1','Nearest viewport center first');
$assert(count($r['resources'][0]['services'])===2,'All services returned in bounded batch');
$r=llama_resource_map_query($db,array_replace($q,['zoom'=>8]));
$assert($r['mode']==='clusters' && $r['count']===260 && array_sum(array_column($r['clusters'],'count'))===260,'Clusters count unique active standalone Resources only');
$assert($r['resources']===[],'Cluster payload has no individual records');
$r=llama_resource_map_query($db,array_replace($q,['zoom'=>6]));
$assert($r['mode']==='hidden' && $r['count']===0,'Low zoom hides Resources');
$r=llama_resource_map_query($db,array_replace($q,['services'=>'']));
$assert($r['mode']==='hidden','Disabled categories do not query Resources');
$r=llama_resource_map_query($db,array_replace($q,['search'=>'Water 260']));
$assert($r['count']===1 && $r['resources'][0]['name']==='Water 260' && !$r['truncated'],'Search precedes result cap');
$r=llama_resource_map_query($db,array_replace($q,['services'=>'laundry']));
$assert($r['count']===1 && $r['resources'][0]['name']==='Laundry' && $r['resources'][0]['access_policy']==='registered_guests','Category filtering retains campground guest-only access on standalone marker');
$poolId=$insert('Swimming pool test',37.01,-107,['pool','shower']);
$db->prepare("UPDATE resources SET resource_type='pool',marker_service_type='pool' WHERE id=?")->execute([$poolId]);
$insert('Linked pool test',37.01,-107,['pool'],1,1);
$r=llama_resource_map_query($db,array_replace($q,['services'=>'pool','search'=>'swimming pool']));
$assert($r['count']===1 && (int)$r['resources'][0]['id']===$poolId
    && $r['resources'][0]['marker_service_type']==='pool','Pool search and Service filter select a standalone mixed-service Pool');
$r=llama_resource_map_query($db,['south'=>59,'north'=>61,'west'=>179,'east'=>181,'zoom'=>10,'services'=>'potable_water']);
$assert($r['count']===2,'Dateline crossing');
$r=llama_resource_map_query($db,['south'=>59,'north'=>61,'west'=>539,'east'=>541,'zoom'=>10,'services'=>'potable_water']);
$assert($r['count']===2,'Wrapped world bounds');
try { llama_resource_map_query($db,array_replace($q,['services'=>'bad'])); throw new LogicException('Invalid type accepted'); }
catch (InvalidArgumentException $e) {}
echo "PASS: viewport filtering, limit, unique clusters, search, dateline and Facility exclusion.\n";

// Admin inventory must match services independently of a Resource's primary type.
require_once dirname(__DIR__,2).'/app/admin-resources.php';
$laundryId=$insert('Service filter laundromat',37,-107,['laundry','shower','propane']);
$stationId=$insert('Service filter fuel station',37,-107,['fuel','propane']);
$inactiveServiceId=$insert('Service filter inactive shower',37,-107,['laundry']);
$service->execute([$inactiveServiceId,'shower',0]);
$db->prepare("UPDATE resources SET resource_type='laundry',state_region='Colorado' WHERE id IN (?,?)")->execute([$laundryId,$inactiveServiceId]);
$db->prepare("UPDATE resources SET resource_type='fuel_station',state_region='Utah' WHERE id=?")->execute([$stationId]);
$rows=admin_resources_list($db,'Service filter','','','shower');
$assert(array_map('intval',array_column($rows,'id'))===[$laundryId],'Shower matches laundromat and excludes disabled service');
$rows=admin_resources_list($db,'Service filter','','','propane');
$assert(count($rows)===2 && count(array_unique(array_column($rows,'id')))===2,'Propane matches distinct multi-service Resources regardless of primary type');
$rows=admin_resources_list($db,'Service filter','','Utah','propane');
$assert(array_map('intval',array_column($rows,'id'))===[$stationId],'State and search combine with service filter');
$rows=admin_resources_list($db,'Service filter','','','');
$assert(count($rows)===3,'All services leaves inventory unfiltered');
$rows=admin_resources_list($db,'Service filter','laundry','');
$assert(count($rows)===2,'Existing primary-type query callers remain compatible');
echo "PASS: Admin Resource service filtering and combined search.\n";

// Reclassification changes only ownership and URL identity, never the underlying record.
$db->exec("ALTER TABLE places ADD COLUMN IF NOT EXISTS status VARCHAR(32) NOT NULL DEFAULT 'active'");
$db->exec("UPDATE places SET status='active' WHERE id=1");
$db->exec("ALTER TABLE resources ADD COLUMN IF NOT EXISTS experience_json LONGTEXT NULL");
$db->prepare("UPDATE resources SET experience_json=?, notes=?, source_provider=?, source_external_id=? WHERE id=?")
    ->execute(['{}','Keep notes','OpenStreetMap','node/999999',$laundryId]);
$db->prepare("INSERT INTO resource_images (resource_id,src,is_featured) VALUES (?, '/uploads/resources/test.jpg',1)")->execute([$laundryId]);
$readResource=static function(int $id) use ($db):array {
    $stmt=$db->prepare('SELECT * FROM resources WHERE id=?');
    $stmt->execute([$id]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
};
$before=$readResource($laundryId);
try {admin_resource_convert_to_facility($db,9,$laundryId,999999);throw new LogicException('Missing Parent Place accepted');}
catch (InvalidArgumentException $e) {}
$assert($readResource($laundryId)===$before,'Rejected conversion leaves record unchanged');
admin_resource_convert_to_facility($db,9,$laundryId,1);
$after=$readResource($laundryId);
$assert((int)$after['parent_place_id']===1 && $after['slug']==='facility-1-service-filter-laundromat','Existing record converted to canonical Facility identity');
foreach (['id','latitude','longitude','notes','experience_json','source_provider','source_external_id','is_active'] as $field) {
    $assert($after[$field]===$before[$field],'Conversion preserves '.$field);
}
$assert(count(admin_resources_list($db,'Service filter laundromat'))===0,'Converted Facility absent from standalone inventory');
$assert(count(array_filter(llama_place_facilities($db,1),static fn($row)=>(int)$row['id']===$laundryId))===1,'Converted record belongs to Parent Place');
$assert((int)$db->query('SELECT COUNT(*) FROM resource_services WHERE resource_id='.$laundryId.' AND is_active=1')->fetchColumn()===3,'All services retained');
$assert((int)$db->query('SELECT COUNT(*) FROM resource_images WHERE resource_id='.$laundryId)->fetchColumn()===1,'Gallery retained');
admin_resource_deactivate($db,9,$stationId);
$assert(admin_resources_list($db,'Service filter fuel station')===[],'Removed Resource disappears from active inventory');
$assert(count(admin_resources_list($db,'Service filter fuel station','','','propane',true))===1,'Archived Resource remains searchable by service');
$assert(llama_resource_by_slug($db,$readResource($stationId)['slug'])===[],'Archived Resource no longer public');
admin_resource_restore($db,9,$stationId);
$assert(count(admin_resources_list($db,'Service filter fuel station','','','propane'))===1,'Restore returns Resource with existing services');
$assert(admin_resources_list($db,'Service filter fuel station','','','',true)===[],'Restored Resource no longer archived');
$db->exec("ALTER TABLE places ADD COLUMN IF NOT EXISTS name VARCHAR(160) NULL");
$db->exec("UPDATE places SET name='Mather Campground' WHERE id=1");
$linkedRows=admin_resources_list($db,'Mather Campground','','','shower',false,true);
$assert(count($linkedRows)===1 && (int)$linkedRows[0]['id']===$laundryId,'Existing converted Facility discoverable by Parent Place and service');
$assert($linkedRows[0]['parent_place_name']==='Mather Campground','Linked Facility inventory identifies parent');
$assert(admin_resources_list($db,'Service filter laundromat')===[],'Linked inventory does not restore standalone listing');
echo "PASS: Resource conversion, data preservation, removal and restore.\n";

// The default unified Admin view explicitly requests both ownership types.
$all = admin_resources_list($db,'Service filter','','','propane',false,null);
$assert(count($all)===2 && count(array_unique(array_column($all,'id')))===2,'Unified inventory includes linked and standalone records exactly once');
$assert(count(admin_resources_list($db,'Mather Campground','','','shower',false,null))===1,'Unified search matches Parent Place name and active Service');
$db->exec("INSERT INTO places (id,latitude,longitude,status,name) VALUES (2,38,-108,'active','Second campground')");
admin_resource_set_parent($db,9,$laundryId,2,1);
$assert((int)$readResource($laundryId)['parent_place_id']===2,'Reassign existing Resource to another Place');
$assert(count(array_filter(llama_place_facilities($db,1),static fn($row)=>(int)$row['id']===$laundryId))===0,'Resource leaves prior Parent Place');
$assert(count(array_filter(llama_place_facilities($db,2),static fn($row)=>(int)$row['id']===$laundryId))===1,'Resource appears under new Parent Place');
try { admin_resource_set_parent($db,9,$laundryId,0,1); throw new LogicException('Stale ownership accepted'); }
catch (InvalidArgumentException $e) {}
$assert((int)$readResource($laundryId)['parent_place_id']===2,'Stale relationship cannot overwrite current parent');
$duplicateId=$insert('Duplicate destination slug',37,-107,['laundry']);
$db->prepare('UPDATE resources SET slug=? WHERE id=?')->execute([$before['slug'],$duplicateId]);
try { admin_resource_set_parent($db,9,$laundryId,0,2); throw new LogicException('Duplicate destination accepted'); }
catch (InvalidArgumentException $e) {}
$assert((int)$readResource($laundryId)['parent_place_id']===2,'Duplicate destination does not change ownership');
$db->prepare('DELETE FROM resource_services WHERE resource_id=?')->execute([$duplicateId]);
$db->prepare('DELETE FROM resources WHERE id=?')->execute([$duplicateId]);
admin_resource_deactivate($db,9,$laundryId);
$assert(count(admin_resources_list($db,'Service filter laundromat','','','',true,null))===1,'Linked archived Resource is discoverable');
admin_resource_restore($db,9,$laundryId);
$assert((int)$readResource($laundryId)['parent_place_id']===2,'Restoration retains Parent Place');
admin_resource_set_parent($db,9,$laundryId,0,2);
$detached=$readResource($laundryId);
$assert($detached['parent_place_id']===null && $detached['slug']===$before['slug'],'Detach restores standalone identity');
foreach (['id','latitude','longitude','notes','experience_json','source_provider','source_external_id','is_active'] as $field) {
    $assert($detached[$field]===$before[$field],'Relationship changes preserve '.$field);
}
$assert((int)$db->query('SELECT COUNT(*) FROM resource_services WHERE resource_id='.$laundryId.' AND is_active=1')->fetchColumn()===3,'Services retained across reassignment and detach');
$assert((int)$db->query('SELECT COUNT(*) FROM resource_images WHERE resource_id='.$laundryId)->fetchColumn()===1,'Gallery retained across reassignment and detach');
echo "PASS: Unified Resource inventory, reparenting, stale and duplicate guards, linked archive restore and detach.\n";


// Nearby editor uses a separate bounded, all-service query and canonical
// relationship writes. Existing attached/inactive records never appear teal.
require_once dirname(__DIR__,2).'/app/place-map-resources.php';
$viewport=['south'=>36.99,'north'=>37.005,'west'=>-107.01,'east'=>-106.99,'zoom'=>15];
$near=llama_place_map_nearby_resources($db,$viewport);
$assert(count($near['resources'])>0 && count($near['resources'])<=100,'Editor nearby query is bounded');
$nearIds=array_column($near['resources'],'id');
$assert(in_array($laundryId,$nearIds,true) && in_array($stationId,$nearIds,true),'All standalone service types visible');
$assert(!in_array($poolId,$nearIds,true),'Offscreen Resource excluded');
$hidden=llama_place_map_nearby_resources($db,array_replace($viewport,['zoom'=>12]));
$assert($hidden['zoom_required'] && !$hidden['resources'],'Low zoom does not load nearby Resources');
$batch=llama_place_map_attach_resources($db,1,9,[$laundryId,$stationId]);
$assert(count($batch)===2 && $batch[0]['ok'] && $batch[1]['ok'],'Batch attaches both existing records');
$near=llama_place_map_nearby_resources($db,$viewport);
$assert(!in_array($laundryId,array_column($near['resources'],'id'),true),'Attached Resource disappears from teal layer');
$batch=llama_place_map_attach_resources($db,2,9,[$laundryId]);
$assert(!$batch[0]['ok'] && (int)$readResource($laundryId)['parent_place_id']===1,'Cannot take another Place Resource');
try {admin_resource_deactivate($db,9,$laundryId,0);throw new LogicException('Stale nearby archive accepted');}
catch (InvalidArgumentException $e) {}
$assert((int)$readResource($laundryId)['is_active']===1,'Stale archive preserves linked Resource');
admin_resource_set_parent($db,9,$laundryId,0,1);
$near=llama_place_map_nearby_resources($db,$viewport);
$assert(in_array($laundryId,array_column($near['resources'],'id'),true),'Detached Resource returns to teal layer');
admin_resource_deactivate($db,9,$laundryId,0);
$near=llama_place_map_nearby_resources($db,$viewport);
$assert(!in_array($laundryId,array_column($near['resources'],'id'),true),'Archived Resource excluded');
$assert((int)$db->query('SELECT COUNT(*) FROM resource_images WHERE resource_id='.$laundryId)->fetchColumn()===1,'Archive retains gallery');
echo "PASS: Nearby editor viewport, attachment batch, stale ownership, detach, archive and record preservation.\n";

// Draft Places are editable by Admins without publishing their Facilities.
$db->exec("UPDATE places SET status='unlisted' WHERE id=2");
$draftId=$insert('Unlisted campground toilet',37,-107,['toilet']);
$batch=llama_place_map_attach_resources($db,2,9,[$draftId]);
$assert($batch[0]['ok'] && (int)$readResource($draftId)['parent_place_id']===2,'Admin map attaches a Resource to an unlisted Place');
$assert($db->query('SELECT status FROM places WHERE id=2')->fetchColumn()==='unlisted','Attachment does not publish the Parent Place');
$assert(in_array($draftId,array_column(llama_place_map_resource_points($db,2),'id'),true),'Attached Resource appears in the unlisted Place editor');
$assert(!in_array($draftId,array_column(llama_place_map_nearby_resources($db,$viewport)['resources'],'id'),true),'Attached Resource leaves nearby standalone layer');
$public=llama_resource_map_query($db,array_replace($q,['services'=>'toilet','search'=>'Unlisted campground toilet']));
$assert($public['count']===0,'Attached Resource is absent from standalone public map');
admin_resource_deactivate($db,9,$draftId);
admin_resource_restore($db,9,$draftId);
$assert((int)$readResource($draftId)['parent_place_id']===2,'Admin can restore an attached Resource without listing its Place');
$blockedId=$insert('Archived campground toilet',37,-107,['toilet']);
foreach (['archived','removed'] as $status) {
    $db->prepare('UPDATE places SET status=? WHERE id=2')->execute([$status]);
    $batch=llama_place_map_attach_resources($db,2,9,[$blockedId]);
    $assert(!$batch[0]['ok'] && $readResource($blockedId)['parent_place_id']===null,'Cannot attach to '.$status.' Place');
}
$db->exec("UPDATE places SET status='unlisted' WHERE id=2");
echo "PASS: Unlisted Place Resource attachment and restore, public map exclusion, archived and removed guards.\n";
