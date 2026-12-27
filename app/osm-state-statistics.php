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

/** The worker reports a region in its heartbeat; queued is also used during
 * extraction. Never infer active work from a queued row or a stale heartbeat. */
function llama_osm_overview_worker_region(?array $worker,bool $running): ?string {
    if (!$running || ($worker['state']??'')!=='working') return null;
    foreach (llama_osm_resource_states() as $region=>$name) {
        if (in_array($worker['message']??'', ['Processing '.$name.'.','Processing saved data for '.$name.'.'],true)) return $region;
    }
    return null;
}

function llama_osm_overview_stage(?array $job,?array $processing,bool $processingReady,bool $requesterReady,bool $active): array {
    $status=$job['status']??'';
    $mode=$job['import_mode']??'local';
    $authorized=$requesterReady && (int)($job['requested_by']??0)>0;
    $detail=(string)($job['message']??'');
    $phase=$processing['phase']??'';
    if ($status==='complete' && $phase==='complete') return ['stage'=>'Complete','group'=>'complete','detail'=>'Source and resource processing finished.'];
    if ($status==='error' || $status==='cancelled') return ['stage'=>$status==='error'?'Failed':'Cancelled','group'=>'attention','detail'=>$detail];
    if ($status==='complete') {
        if (!$processingReady) return ['stage'=>'Source saved; processing unavailable','group'=>'attention','detail'=>'Check processing and enrichment SQL migrations.'];
        if ($mode==='full' && !$authorized) return ['stage'=>'Source saved; authorization needed','group'=>'attention','detail'=>'Authorize publishing without downloading again.'];
        if ($mode!=='full') return ['stage'=>'Source saved; manual processing needed','group'=>'attention','detail'=>'Resume processing or request a full state import.'];
        if (!$active && str_starts_with($detail,'Processing stopped:')) return ['stage'=>'Processing stopped; retry pending','group'=>'attention','detail'=>$detail];
        $label=$phase==='publish'?'Publishing eligible Resources':'Reconciling saved Resources';
        return ['stage'=>$active?$label:'Waiting to '.($phase==='publish'?'publish':'reconcile'),'group'=>$active?'active':'queued','detail'=>$active?'Server worker is processing the saved source.':'Source saved; automatic publication is authorized.'];
    }
    if (in_array($status,['queued','importing'],true)) {
        if ($active) {
            $label=match($detail) {
                'Downloading state extract locally'=>'Downloading',
                'Filtering camper-related map services'=>'Filtering',
                'Extracting compact reference records','Extracting campground boundaries'=>'Extracting',
                'Importing directly into the database in paced batches','Receiving records'=>'Saving source records',
                default=>'Server worker active',
            };
            return ['stage'=>$label,'group'=>'active','detail'=>$detail];
        }
        if ($mode==='browser') return ['stage'=>$status==='queued'?'Browser import queued':'Browser import in progress or paused','group'=>'attention','detail'=>$detail];
        return ['stage'=>$status==='importing'?'Waiting to resume':'Queued for server','group'=>'queued','detail'=>$detail];
    }
    return ['stage'=>'Not queued','group'=>'idle','detail'=>''];
}

/** A few bounded metadata/ledger queries, not fifty source-table scans. */
function llama_osm_state_overview(PDO $db): array {
    require_once __DIR__.'/osm-resource-local.php';
    $worker=llama_osm_local_worker_status();
    $running=llama_osm_local_worker_running();
    $active=llama_osm_overview_worker_region($worker,$running);
    $processingReady=llama_osm_processing_ready($db);
    $requesterReady=llama_osm_resource_requester_ready($db);
    $publicationReady=llama_osm_publication_ready($db);
    $jobs=array_column($db->query('SELECT * FROM osm_resource_import_jobs')->fetchAll(PDO::FETCH_ASSOC),null,'region');
    $processing=$processingReady?array_column($db->query('SELECT p.* FROM osm_resource_processing_jobs p JOIN osm_resource_import_jobs j ON j.region=p.region AND j.batch_id=p.batch_id')->fetchAll(PDO::FETCH_ASSOC),null,'region'):[];
    $counts=$publicationReady?array_column($db->query("SELECT p.region,
        COALESCE(SUM(p.disposition='published' AND r.is_active=1),0) AS published,
        COALESCE(SUM(p.disposition='review'),0) AS held,
        COALESCE(SUM(p.disposition='archived' OR (p.disposition='published' AND r.is_active=0)),0) AS archived
        FROM osm_resource_publications p LEFT JOIN resources r ON r.id=p.resource_id GROUP BY p.region")->fetchAll(PDO::FETCH_ASSOC),null,'region'):[];
    $outlines=llama_osm_campground_catalog_inventory($db);
    $rows=[];
    $summary=['complete'=>0,'active'=>0,'queued'=>0,'attention'=>0,'idle'=>0];
    foreach(llama_osm_resource_states() as $region=>$name) {
        $job=$jobs[$region]??null;
        $process=$processing[$region]??null;
        $stage=llama_osm_overview_stage($job,$process,$processingReady,$requesterReady,$region===$active);
        $summary[$stage['group']]++;
        $rows[$region]=$stage+['name'=>$name,'published'=>$publicationReady?(int)($counts[$region]['published']??0):null,
            'archived'=>$publicationReady?(int)($counts[$region]['archived']??0):null,
            'held'=>$publicationReady?(int)($counts[$region]['held']??0):null,
            'outlines'=>isset($outlines[$region])?(int)$outlines[$region]['feature_count']:null,
            'updated'=>max($job['updated_at']??'',$process['updated_at']??''),
            'source_date'=>($job['status']??'')==='complete'?($job['snapshot_date']??null):null,
            'percent'=>llama_osm_state_progress($job,$process,$processingReady)['percent'],
            'reconciled'=>isset($process['reconciled'])?(int)$process['reconciled']:null,'updated_resources'=>isset($process['updated_resources'])?(int)$process['updated_resources']:null];
    }
    return ['rows'=>$rows,'summary'=>$summary,'worker'=>$worker,'running'=>$running,'active'=>$active,
        'processing_ready'=>$processingReady,'requester_ready'=>$requesterReady,'checked_at'=>gmdate('c')];
}
