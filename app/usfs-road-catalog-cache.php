<?php
declare(strict_types=1);
require_once __DIR__.'/usfs-road-catalog.php';

/** Persist only scope-aware source metadata; detailed road lines are fetched
 * for inspection and remain outside the reference catalog. */
function llama_usfs_cache_ready(PDO $db): bool {
    try {$db->query('SELECT 1 FROM usfs_road_catalog_runs LIMIT 0');$db->query('SELECT 1 FROM usfs_road_catalog_routes LIMIT 0');return true;}
    catch(PDOException $e){if($e->getCode()==='42S02')return false;throw $e;}
}
function llama_usfs_cache_row_scope(string $forest,string $district): string {return hash('sha256',$forest.'|'.$district);}

function llama_usfs_cache_source_rows(array $data,string $after='',?string $exact=null): array {
    if(isset($data['error'])||!is_array($data['features']??null)||count($data['features'])>2000)throw new RuntimeException('USFS road catalog unavailable. Previous cached catalog is unchanged.');
    $rows=[];$last=$after;
    foreach($data['features'] as $feature) {
        $a=array_change_key_case((array)($feature['attributes']??[]),CASE_LOWER);$key=(string)($a['rte_cn']??'');
        if(!llama_usfs_catalog_route_key($key)||($exact!==null&&$key!==$exact)||($after!==''&&strcmp($key,$after)<=0)||($last!==''&&strcmp($key,$last)<0))throw new RuntimeException('USFS catalog returned an incomplete or unordered source batch.');
        $id=trim((string)($a['roadid']??''));$name=trim((string)($a['roadname']??''));$forest=trim((string)($a['forestname']??''));$district=trim((string)($a['districtname']??''));
        if(mb_strlen($id)>100||mb_strlen($name)>200||mb_strlen($forest)>150||mb_strlen($district)>150)throw new RuntimeException('USFS catalog metadata exceeds storage bounds.');
        $scope=llama_usfs_cache_row_scope($forest,$district);$row=['key'=>$key,'id'=>$id,'name'=>$name,'forest'=>$forest,'district'=>$district,'scope_key'=>$scope];
        $rows[$key.'|'.$scope]=$row;$last=$key;
    }
    return ['rows'=>array_values($rows),'last'=>$last,'more'=>!empty($data['exceededTransferLimit'])];
}
/** A route spanning more than one district retains every actual forest/district
 * pair. Fetch all scope rows of a boundary route before advancing its key. */
function llama_usfs_cache_source_batch(array $geometry,string $after='',?callable $query=null): array {
    if($after!==''&&!llama_usfs_catalog_route_key($after))throw new InvalidArgumentException('Invalid road catalog cursor.');
    $query??=static fn($params)=>llama_road_import_query($params,true);
    $where=LLAMA_USFS_CATALOG_FILTER.' AND rte_cn IS NOT NULL';
    $params=['f'=>'json','where'=>$where.($after!==''?" AND rte_cn > '".$after."'":''),'geometry'=>json_encode($geometry,JSON_THROW_ON_ERROR),
        'geometryType'=>'esriGeometryPolygon','inSR'=>4326,'spatialRel'=>'esriSpatialRelIntersects','returnGeometry'=>'false',
        'groupByFieldsForStatistics'=>'rte_cn,forestname,districtname','outStatistics'=>json_encode([
            ['statisticType'=>'min','onStatisticField'=>'id','outStatisticFieldName'=>'roadid'],
            ['statisticType'=>'min','onStatisticField'=>'name','outStatisticFieldName'=>'roadname'],
        ],JSON_THROW_ON_ERROR),'orderByFields'=>'rte_cn,forestname,districtname','resultRecordCount'=>2000];
    $data=$query($params);
    if(!is_array($data))throw new RuntimeException('USFS source unavailable. Retry the saved batch.');
    $batch=llama_usfs_cache_source_rows($data,$after);
    if(!$batch['more'])return ['rows'=>$batch['rows'],'next'=>''];
    if(!$batch['rows']||$batch['last']===$after)throw new RuntimeException('USFS source cursor did not advance.');
    $last=$batch['last'];$params['where']=$where." AND rte_cn='".$last."'";
    $tail=$query($params);
    if(!is_array($tail))throw new RuntimeException('Unable to verify boundary road scopes.');
    $tailRows=llama_usfs_cache_source_rows($tail,'',$last);
    if($tailRows['more']||!$tailRows['rows'])throw new RuntimeException('Incomplete boundary road scopes. Retry the saved batch.');
    $rows=array_values(array_filter($batch['rows'],static fn($row)=>$row['key']!==$last));
    return ['rows'=>array_merge($rows,$tailRows['rows']),'next'=>$last];
}
function llama_usfs_cache_start(string $state,?callable $fetch=null,?callable $query=null): array {
    foreach([0.001,0.003,0.01] as $offset){
        try{$geometry=llama_usfs_catalog_state_geometry($state,$offset,$fetch);return ['geometry'=>$geometry,'batch'=>llama_usfs_cache_source_batch($geometry,'',$query)];}
        catch(RuntimeException|JsonException $e){$last=$e;}
    }
    throw new RuntimeException('State road catalog unavailable. Retry; previous complete catalog is unchanged.',0,$last??null);
}
function llama_usfs_cache_run(PDO $db,string $state,string $status): ?array {
    if(!in_array($status,['running','completed'],true))throw new InvalidArgumentException('Invalid catalog state.');
    $q=$db->prepare('SELECT * FROM usfs_road_catalog_runs WHERE state_slug=? AND status=? ORDER BY id DESC LIMIT 1');$q->execute([$state,$status]);
    return $q->fetch(PDO::FETCH_ASSOC)?:null;
}
/** Run the first or next batch under a state-scoped advisory lock. A failed
 * request never replaces the last complete catalog. Database writes are
 * atomic and the cursor advances only with its records. */
function llama_usfs_cache_refresh(PDO $db,string $state,?callable $fetch=null,?callable $query=null,int $expectedRun=0): array {
    if(!isset(llama_osm_resource_states()[$state])||!llama_usfs_cache_ready($db)||$db->inTransaction())throw new InvalidArgumentException('Choose a state and install the reference road catalog migration.');
    $lock='llama-usfs-catalog-'.$state;
    $q=$db->prepare('SELECT GET_LOCK(?,0)');$q->execute([$lock]);if((int)$q->fetchColumn()!==1)throw new RuntimeException('Another catalog batch is running for this state.');
    try {
        $run=llama_usfs_cache_run($db,$state,'running');
        if($expectedRun>0&&(!$run||(int)$run['id']!==$expectedRun)) {
            $done=llama_usfs_cache_run($db,$state,'completed');
            if($done&&(int)$done['id']===$expectedRun)return ['run_id'=>$expectedRun,'processed'=>(int)$done['rows_cached'],'complete'=>true];
            throw new RuntimeException('Catalog run changed. Reload and resume the current run.');
        }
        if(!$run){$start=llama_usfs_cache_start($state,$fetch,$query);$geometry=$start['geometry'];$batch=$start['batch'];}
        else{$geometry=json_decode((string)$run['geometry_json'],true,512,JSON_THROW_ON_ERROR);$batch=llama_usfs_cache_source_batch($geometry,(string)$run['cursor_key'],$query);}
        $db->beginTransaction();
        if(!$run){
            $q=$db->prepare('INSERT INTO usfs_road_catalog_runs (state_slug,geometry_json) VALUES (?,?)');
            $q->execute([$state,json_encode($geometry,JSON_THROW_ON_ERROR)]);$id=(int)$db->lastInsertId();$processed=0;
        }else{$id=(int)$run['id'];$processed=(int)$run['rows_cached'];}
        $ins=$db->prepare('INSERT INTO usfs_road_catalog_routes (run_id,route_key,scope_key,road_id,road_name,forest,district) VALUES (?,?,?,?,?,?,?)');
        foreach($batch['rows'] as $row)$ins->execute([$id,$row['key'],$row['scope_key'],$row['id'],$row['name'],$row['forest'],$row['district']]);
        $processed+=count(array_unique(array_column($batch['rows'],'key'),SORT_STRING));
        $done=$batch['next']==='';
        $q=$db->prepare('UPDATE usfs_road_catalog_runs SET cursor_key=?,rows_cached=?,status=?,completed_at=IF(?,UTC_TIMESTAMP(),NULL) WHERE id=?');
        $q->execute([$batch['next'],$processed,$done?'completed':'running',$done?1:0,$id]);
        $db->commit();
        return ['run_id'=>$id,'processed'=>$processed,'complete'=>$done];
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    finally{$q=$db->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lock]);}
}
function llama_usfs_cache_scopes(PDO $db,int $run): array {
    $q=$db->prepare('SELECT DISTINCT forest,district FROM usfs_road_catalog_routes WHERE run_id=? AND forest<>"" ORDER BY forest,district');$q->execute([$run]);$out=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){
        $forest=$r['forest'];$district=$r['district'];
        $out[llama_usfs_cache_row_scope($forest,'')]=['forest'=>$forest,'district'=>''];
        if($district!=='')$out[llama_usfs_cache_row_scope($forest,$district)]=['forest'=>$forest,'district'=>$district];
    }
    return $out;
}
function llama_usfs_cache_where(int $run,string $road,array $scope): array {
    $where=['run_id=?'];$params=[$run];
    if(!empty($scope['forest'])){$where[]='forest=?';$params[]=$scope['forest'];}
    if(!empty($scope['district'])){$where[]='district=?';$params[]=$scope['district'];}
    if(trim($road)!==''){
        // Apply the same validation and number/name distinction as live search.
        llama_usfs_catalog_search_filter($road);
        $road=mb_strtoupper(trim(preg_replace('/^(?:FR|FSR|NFSR|FOREST (?:SERVICE )?ROAD)\\s+/i','',trim($road))??$road));
        if(preg_match('/^[0-9][A-Z0-9.\\-]*$/D',$road)){$where[]='road_id LIKE ?';$params[]=$road.'%';}
        else{$where[]='(road_name LIKE ? OR road_name LIKE ?)';$params[]='%'.$road.'%';$params[]='%'.(preg_replace('/\\bCREEK\\b/u','CRK',$road)??$road).'%';}
    }
    return [implode(' AND ',$where),$params];
}
function llama_usfs_cache_browse(PDO $db,int $run,string $road,array $scope,int $page): array {
    [$where,$params]=llama_usfs_cache_where($run,$road,$scope);
    $q=$db->prepare('SELECT COUNT(DISTINCT route_key) FROM usfs_road_catalog_routes WHERE '.$where);$q->execute($params);
    $total=(int)$q->fetchColumn();$pages=max(1,(int)ceil($total/50));$page=max(1,min($pages,$page));
    // Scope filtering precedes route deduplication so a cross-district route
    // is found under every actual scope, never a mismatched min-name pair.
    $q=$db->prepare('SELECT route_key AS `key`,road_id AS id,road_name AS name,forest,district,scope_count FROM
        (SELECT route_key,road_id,road_name,forest,district,
                ROW_NUMBER() OVER(PARTITION BY route_key ORDER BY forest,district,scope_key) rn,
                COUNT(*) OVER(PARTITION BY route_key) scope_count
         FROM usfs_road_catalog_routes WHERE '.$where.') q WHERE rn=1
        ORDER BY forest,district,CAST(road_id AS UNSIGNED),road_id,route_key LIMIT 50 OFFSET '.(($page-1)*50));
    $q->execute($params);
    return ['rows'=>$q->fetchAll(PDO::FETCH_ASSOC),'total'=>$total,'page'=>$page,'pages'=>$pages];
}
function llama_usfs_cache_route(PDO $db,int $run,string $key,array $scope): ?array {
    if(!llama_usfs_catalog_route_key($key))return null;
    [$where,$params]=llama_usfs_cache_where($run,'',$scope);$params[]=$key;
    $q=$db->prepare('SELECT route_key AS `key`,road_id AS id,road_name AS name,forest,district FROM usfs_road_catalog_routes WHERE '.$where.' AND route_key=? ORDER BY forest,district,scope_key LIMIT 1');$q->execute($params);
    return $q->fetch(PDO::FETCH_ASSOC)?:null;
}
function llama_usfs_cache_family(PDO $db,int $run,array $root): array {
    [$where,$params]=llama_usfs_cache_where($run,$root['id'],['forest'=>$root['forest'],'district'=>$root['district']]);
    $q=$db->prepare('SELECT route_key AS `key`,road_id AS id,road_name AS name,forest,district FROM usfs_road_catalog_routes WHERE '.$where.' ORDER BY road_id,route_key LIMIT 201');$q->execute($params);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
    if(count($rows)>200)throw new RuntimeException('Too many matching road identities. Select a smaller family.');
    return $rows;
}
