<?php
declare(strict_types=1);
require_once __DIR__.'/osm-campground-catalog.php';

function llama_osm_boundary_baselines_ready(PDO $db): bool {
    try {
        $db->query('SELECT 1 FROM osm_boundary_source_baselines LIMIT 0');
        return true;
    } catch (PDOException $e) {
        if ($e->getCode()==='42S02') return false;
        throw $e;
    }
}

/** The ring comes from the validated provider element, never from Scout input.
 * Keep selected source tags only. The capture date is not an OSM version date. */
function llama_osm_boundary_source_record(array $element,array $geometry): array {
    $record=llama_osm_campground_catalog_export_row([
        'type'=>$element['type'],'id'=>(int)$element['id'],'tags'=>$element['tags'],
        'catalog_geometry'=>$geometry,
    ]);
    return $record;
}

function llama_osm_boundary_baseline_store(PDO $db,array $record): string {
    if (!$db->inTransaction()) throw new LogicException('Capture source in the publication transaction.');
    $record=llama_osm_campground_catalog_export_row($record);
    $json=json_encode($record,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION);
    $hash=hash('sha256',$json);
    $stmt=$db->prepare('INSERT INTO osm_boundary_source_baselines(source_hash,osm_type,osm_id,source_snapshot)
        VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE source_hash=VALUES(source_hash)');
    $stmt->execute([$hash,$record['type'],$record['id'],$json]);
    return $hash;
}

/** Compare the same closed ring independent of start vertex and direction.
 * Do not substitute a simplified shape or a proximity test for equality. */
function llama_osm_boundary_ring_key(array $geometry): ?string {
    if (($geometry['type']??'')!=='Polygon'||count($geometry['coordinates']??[])!==1) return null;
    $ring=$geometry['coordinates'][0];
    if (!is_array($ring)||count($ring)<4||count($ring)>501) return null;
    $keys=[];
    foreach ($ring as $p) {
        if (!is_array($p)||count($p)!==2||!is_numeric($p[0]??null)||!is_numeric($p[1]??null)) return null;
        $x=round((float)$p[0],7);$y=round((float)$p[1],7);
        if (!is_finite($x)||!is_finite($y)||abs($x)>180||abs($y)>90) return null;
        $keys[]=sprintf('%.7F,%.7F',$x==0?0:$x,$y==0?0:$y);
    }
    if ($keys[0]!==array_pop($keys)) return null;
    if (count(array_unique($keys))!==count($keys)) return null;
    $first=array_search(min($keys),$keys,true);
    $forward=array_merge(array_slice($keys,$first),array_slice($keys,0,$first));
    $reverse=array_merge([$forward[0]],array_reverse(array_slice($forward,1)));
    return hash('sha256',min(implode(';',$forward),implode(';',$reverse)));
}

/** Export only independent OSM source baselines, including earlier versions.
 * No canonical feature IDs, member data or later Scout edits are read. */
function llama_osm_boundary_baseline_export(PDO $db,$stream): int {
    if (!llama_osm_boundary_baselines_ready($db)) throw new RuntimeException('Baseline catalog not installed.');
    $emit=static function(array $row) use ($stream): void {
        $line=json_encode($row,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION)."\n";
        if (fwrite($stream,$line)!==strlen($line)) throw new RuntimeException('Could not write complete export.');
    };
    $emit(['format'=>'llama-osm-boundary-source-baselines-v1','attribution'=>'© OpenStreetMap contributors',
        'license'=>'ODbL-1.0','license_url'=>'https://opendatacommons.org/licenses/odbl/1-0/']);
    $count=0;
    $stmt=$db->query('SELECT source_hash,source_snapshot,captured_at FROM osm_boundary_source_baselines ORDER BY osm_type,osm_id,source_hash');
    try {
        while ($row=$stmt->fetch(PDO::FETCH_ASSOC)) {
            $record=llama_osm_campground_catalog_export_row(json_decode($row['source_snapshot'],true,32,JSON_THROW_ON_ERROR));
            $emit(['source_hash'=>$row['source_hash'],'captured_at'=>$row['captured_at']]+$record);
            ++$count;
        }
    } finally { $stmt->closeCursor(); }
    $emit(['end'=>true,'count'=>$count]);
    return $count;
}

/** Read explicit historical OSM tags; never infer OSM origin from shape. */
function llama_osm_boundary_baseline_review(PDO $db): array {
    if (!llama_osm_boundary_baselines_ready($db)) return [];
    $stmt=$db->query("SELECT f.id,f.place_id,p.name,
        JSON_UNQUOTE(JSON_EXTRACT(f.metadata_json,'$.osm_source.identity')) AS identity,
        JSON_UNQUOTE(JSON_EXTRACT(f.metadata_json,'$.osm_source.baseline_hash')) AS baseline_hash,
        JSON_UNQUOTE(JSON_EXTRACT(f.metadata_json,'$.osm_source.geometry_edited')) AS geometry_edited
        FROM place_map_features f JOIN places p ON p.id=f.place_id
        WHERE f.feature_type='place_boundary' AND f.is_active=1
          AND JSON_VALID(f.metadata_json) AND JSON_UNQUOTE(JSON_EXTRACT(f.metadata_json,'$.osm_source.provider'))='OpenStreetMap'
        ORDER BY f.id DESC");
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Explicit administrative statements of origin, not a license determination.
 * Unknown is the default. Drawing by hand does not imply independent data. */
function llama_boundary_origin_options(): array {
    return [
        'unknown'=>'Unknown / needs review',
        'osm_traced'=>'Traced from OpenStreetMap',
        'independent'=>'Independently mapped / field surveyed',
        'other_source'=>'Other source / licensing review',
        'mixed'=>'Mixed sources / licensing review',
    ];
}

/** Return a bounded review page. Existing identified OSM imports use their
 * own review workflow. The hash prevents classification of stale geometry. */
function llama_boundary_origin_rows(PDO $db,string $filter='unknown',int $after=0): array {
    if (!array_key_exists($filter,llama_boundary_origin_options()) && $filter!=='all') throw new InvalidArgumentException('Invalid origin filter.');
    $meta="CASE WHEN JSON_VALID(f.metadata_json) THEN f.metadata_json ELSE '{}' END";
    $origin="COALESCE(JSON_UNQUOTE(JSON_EXTRACT($meta,'$.boundary_origin.kind')),'unknown')";
    $review="COALESCE(JSON_UNQUOTE(JSON_EXTRACT($meta,'$.boundary_origin.needs_review')),'false')";
    $sql="SELECT f.id,f.place_id,p.name,f.label,$origin AS origin,$review AS needs_review,
        SHA2(ST_AsWKB(f.geometry),256) AS geometry_hash
        FROM place_map_features f JOIN places p ON p.id=f.place_id
        WHERE f.feature_type='place_boundary' AND f.geometry_type='polygon' AND f.geometry IS NOT NULL AND f.is_active=1
          AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT($meta,'$.osm_source.provider')),'')<>'OpenStreetMap' AND f.id>?";
    $params=[max(0,$after)];
    if ($filter==='unknown') $sql.=" AND ($origin NOT IN ('osm_traced','independent','other_source','mixed') OR $review IN ('true','1'))";
    elseif ($filter!=='all') {$sql.=" AND $origin=?";$params[]=$filter;}
    $stmt=$db->prepare($sql.' ORDER BY f.id LIMIT 101');
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Bulk classification writes metadata only. It neither exports geometry
 * nor asserts source licensing. Never reclassify a verified OSM import. */
function llama_boundary_origin_classify(PDO $db,array $tokens,string $kind,int $actor): int {
    if ($actor<1||!array_key_exists($kind,llama_boundary_origin_options())) throw new InvalidArgumentException('Select a valid boundary origin.');
    if (!$tokens||count($tokens)>100) throw new InvalidArgumentException('Select 1 to 100 boundaries.');
    if ($db->inTransaction()) throw new LogicException('Origin review requires its own transaction.');
    $selected=[];
    foreach ($tokens as $token) {
        if (!is_string($token)||!preg_match('/^([1-9][0-9]{0,18}):([a-f0-9]{64})$/D',$token,$m)) throw new InvalidArgumentException('Invalid boundary selection.');
        if (isset($selected[(int)$m[1]])&&$selected[(int)$m[1]]!==$m[2]) throw new InvalidArgumentException('Conflicting boundary selection.');
        $selected[(int)$m[1]]=$m[2];
    }
    ksort($selected,SORT_NUMERIC);
    require_once __DIR__.'/admin-users.php';
    $db->beginTransaction();
    try {
        $read=$db->prepare("SELECT metadata_json,SHA2(ST_AsWKB(geometry),256) AS geometry_hash FROM place_map_features
            WHERE id=? AND feature_type='place_boundary' AND geometry_type='polygon' AND is_active=1 FOR UPDATE");
        $write=$db->prepare('UPDATE place_map_features SET metadata_json=? WHERE id=?');
        foreach ($selected as $id=>$hash) {
            $read->execute([$id]);$row=$read->fetch(PDO::FETCH_ASSOC);$read->closeCursor();
            if (!$row||$row['geometry_hash']!==$hash) throw new RuntimeException('A selected boundary changed. Reload and select it again.');
            $meta=$row['metadata_json']===null||$row['metadata_json']===''?[]:json_decode($row['metadata_json'],true,32,JSON_THROW_ON_ERROR);
            if (!is_array($meta)) throw new RuntimeException('Invalid existing source metadata.');
            if (($meta['osm_source']['provider']??'')==='OpenStreetMap') throw new RuntimeException('Identified OSM imports must use Imported boundary sources.');
            if ($kind==='unknown') unset($meta['boundary_origin']);
            else $meta['boundary_origin']=['kind'=>$kind,'needs_review'=>false];
            $write->execute([json_encode($meta,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$id]);
        }
        admin_users_audit($db,$actor,null,'place.boundary_origin_reviewed','Recorded boundary origins; no geometry changed or exported.',
            ['feature_ids'=>array_keys($selected),'origin'=>$kind]);
        $db->commit();return count($selected);
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
