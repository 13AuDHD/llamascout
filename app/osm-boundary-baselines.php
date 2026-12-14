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

/** Individual source copies are a partial, historical cache, not a complete
 * state snapshot. Use only when live lookup is unavailable. Do not query or
 * reuse manually authored Place geometry. Bound scan size on shared hosting. */
function llama_osm_boundary_baseline_lookup(PDO $db,array $centers): ?array {
    if (!$centers||!llama_osm_boundary_baselines_ready($db)) return null;
    require_once __DIR__.'/research-scout-resource-matching.php';
    // Refuse to use a partial scan. A large cache belongs in the indexed state
    // catalog rather than an unbounded PHP query.
    $groups=[];$count=0;$bytes=0;$nearCount=0;
    // Avoid PDO buffering the entire cache before the PHP limits can apply.
    $buffered=$db->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
    $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);
    $stmt=null;
    try {
        $stmt=$db->query('SELECT osm_type,osm_id,source_hash,
            CASE WHEN OCTET_LENGTH(source_snapshot)<=131072 THEN source_snapshot ELSE NULL END AS source_snapshot
            FROM osm_boundary_source_baselines ORDER BY osm_type,osm_id,source_hash LIMIT 2001');
        while ($row=$stmt->fetch(PDO::FETCH_ASSOC)) {
            if (++$count>2000||$row['source_snapshot']===null||($bytes+=strlen($row['source_snapshot']))>16777216) return null;
            $record=json_decode($row['source_snapshot'],true,32,JSON_THROW_ON_ERROR);
            $identity=$row['osm_type'].'/'.$row['osm_id'];
            if (!isset($groups[$identity])) $groups[$identity]=['count'=>0,'near'=>null];
            ++$groups[$identity]['count'];
            if (llama_osm_campground_catalog_near($record,$centers)) {
                if ($groups[$identity]['near']===null && ++$nearCount>100) return null;
                $groups[$identity]['near']=$record;
            }
        }
    } finally {
        if ($stmt!==null) $stmt->closeCursor();
        $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,(bool)$buffered);
    }
    $out=[];
    foreach ($groups as $group) {
        if ($group['near']===null) continue;
        // Distinct stored versions of a nearby object may disagree. A capture
        // date is not the OSM revision date; do not guess which version wins.
        if ($group['count']!==1) return null;
        $out[]=$group['near'];
        if (count($out)>100) return null;
    }
    return ['elements'=>$out];
}
