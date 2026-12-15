<?php
declare(strict_types=1);
require_once __DIR__.'/osm-resource-processing.php';
require_once __DIR__.'/osm-campground-catalog.php';

/** Dashboard reads one state, not a nationwide aggregation of the source table. */
function llama_osm_state_snapshot(PDO $db,string $region): array {
    $q=$db->prepare('SELECT MAX(snapshot_date) AS snapshot_date,COUNT(*) AS service_rows,COUNT(DISTINCT osm_type,osm_id) AS source_records FROM osm_nearest_services WHERE region=?');
    $q->execute([$region]); return $q->fetch(PDO::FETCH_ASSOC);
}

function llama_osm_state_publication_totals(PDO $db,string $region): array {
    $q=$db->prepare("SELECT
        COALESCE(SUM(p.disposition='published' AND r.is_active=1),0) AS published,
        COALESCE(SUM(p.disposition='review'),0) AS review,
        COALESCE(SUM(p.disposition='archived' OR (p.disposition='published' AND r.is_active=0)),0) AS archived,
        COALESCE(SUM(p.disposition='published' AND p.resource_id IS NOT NULL AND r.id IS NULL),0) AS missing
        FROM osm_resource_publications p LEFT JOIN resources r ON r.id=p.resource_id WHERE p.region=?");
    $q->execute([$region]); return array_map('intval',$q->fetch(PDO::FETCH_ASSOC));
}

function llama_osm_state_metrics(PDO $db,string $region,?array $snapshot=null,?array $publication=null,?array $processing=null,?array $boundary=null): array {
    $snapshot??=llama_osm_state_snapshot($db,$region);
    $publication??=llama_osm_publication_ready($db)?llama_osm_state_publication_totals($db,$region):[];
    $processing??=llama_osm_processing_ready($db)?llama_osm_processing_status($db,$region):null;
    if ($boundary===null && llama_osm_campground_catalog_ready($db)) {
        $q=$db->prepare('SELECT feature_count FROM osm_campground_boundary_snapshots WHERE region=? AND snapshot_date IS NOT NULL');
        $q->execute([$region]); $boundary=$q->fetch(PDO::FETCH_ASSOC) ?: [];
    }
    return [
        'source'=>(int)$snapshot['source_records'],
        'published'=>$publication['published']??null,
        'reconciled'=>isset($processing['reconciled'])?(int)$processing['reconciled']:null,
        'updated'=>isset($processing['updated_resources'])?(int)$processing['updated_resources']:null,
        'archived'=>$publication['archived']??null,
        'missing'=>$publication['missing']??null,
        'held'=>$publication['review']??null,
        'boundaries'=>isset($boundary['feature_count'])?(int)$boundary['feature_count']:null,
    ];
}

/** Do not present download completion as completion of the entire pipeline. */
function llama_osm_state_progress(?array $job,?array $processing,bool $processingReady): array {
    $status=$job['status']??'';
    if ($status==='complete') {
        if (!$processingReady) return ['phase'=>'Download complete; processing unavailable','percent'=>null];
        if (($processing['phase']??'')==='complete') return ['phase'=>'Complete','percent'=>100];
        return ['phase'=>($processing['phase']??'')==='publish'?'Publishing eligible Resources':'Reconciling saved source data','percent'=>null];
    }
    if ($status==='queued') return ['phase'=>'Queued','percent'=>null];
    if ($status==='importing') {
        $browser=($job['import_mode']??'')==='browser';
        $total=(int)($job[$browser?'source_bytes':'expected_rows']??0);
        $done=(int)($job[$browser?'source_offset':'received_rows']??0);
        return ['phase'=>$browser?'Scanning source points':'Importing full state','percent'=>$total>0?min(100,(int)floor(100*$done/$total)):null];
    }
    return ['phase'=>$status==='error'?'Import stopped':($status==='cancelled'?'Cancelled':'Not started'),'percent'=>null];
}
