<?php
declare(strict_types=1);

require_once __DIR__ . '/ridb-refresh.php';

function llama_ridb_refresh_directory(): string
{
    return dirname(__DIR__,2) . '/private/ridb-refresh';
}

function llama_ridb_refresh_require_directory(): string
{
    $directory=llama_ridb_refresh_directory();
    if (!is_dir($directory) || !is_writable($directory)) {
        throw new RuntimeException('The server RIDB refresh worker directory is not ready.');
    }
    return $directory;
}

function llama_ridb_refresh_pause_path(int $runId): string
{
    return llama_ridb_refresh_directory().'/pause_'.$runId;
}

function llama_ridb_refresh_is_paused(int $runId): bool
{
    clearstatcache(true,llama_ridb_refresh_pause_path($runId));
    return is_file(llama_ridb_refresh_pause_path($runId));
}

function llama_ridb_refresh_request_pause(int $runId): void
{
    llama_ridb_refresh_require_directory();
    if (file_put_contents(llama_ridb_refresh_pause_path($runId),gmdate('c'),LOCK_EX)===false) {
        throw new RuntimeException('Unable to pause the RIDB refresh.');
    }
}

function llama_ridb_refresh_resume(int $runId): void
{
    llama_ridb_refresh_require_directory();
    $path=llama_ridb_refresh_pause_path($runId);
    if (is_file($path) && !unlink($path)) throw new RuntimeException('Unable to resume the RIDB refresh.');
    llama_ridb_refresh_write_status($runId,'queued','Waiting for the server worker.');
}

function llama_ridb_refresh_write_status(int $runId,string $state,string $message): void
{
    $directory=llama_ridb_refresh_require_directory();
    $tmp=tempnam($directory,'status-');
    if ($tmp===false) throw new RuntimeException('Unable to create RIDB worker status.');
    try {
        $payload=json_encode(['run_id'=>$runId,'state'=>$state,'message'=>$message,'at'=>gmdate('c')],JSON_THROW_ON_ERROR);
        if (file_put_contents($tmp,$payload,LOCK_EX)===false || !rename($tmp,$directory.'/worker-status.json')) {
            throw new RuntimeException('Unable to publish RIDB worker status.');
        }
    } finally {
        if (is_file($tmp)) @unlink($tmp);
    }
}

function llama_ridb_refresh_read_status(): ?array
{
    $file=llama_ridb_refresh_directory().'/worker-status.json';
    if (!is_readable($file)) return null;
    $raw=file_get_contents($file,false,null,0,8192);
    $data=is_string($raw)?json_decode($raw,true):null;
    return is_array($data)?$data:null;
}

function llama_ridb_refresh_describe(?array $run,array $catalog,?array $worker,bool $paused,int $now): array
{
    $active=($run['status']??'')==='running';
    $id=(int)($run['id']??0);
    if ((int)($worker['run_id']??0)!==$id) $worker=null;
    $heartbeat=strtotime((string)($worker['at']??''));
    $fresh=$heartbeat!==false && $now-$heartbeat<=120;
    if (!$active) {
        $state=($run['status']??'')==='complete'?'complete':'idle';
        $message=$state==='complete'?'Facility refresh complete.':'No facility refresh queued.';
    } elseif ($paused) {
        $state=($worker['state']??'')==='blocked'?'blocked':(($worker['state']??'')==='working'&&$fresh?'pausing':'paused');
        $message=$state==='blocked'?(string)($worker['message']??'Needs attention.'):($state==='pausing'?'Finishing the current API page before pausing.':'Paused. Saved progress is retained.');
    } elseif (($worker['state']??'')==='working'&&$fresh) {
        $state='working';$message=(string)($worker['message']??'Checking facilities.');
    } else {
        $state='queued';$message='Waiting for the server worker.';
    }
    return [
        'run_id'=>$id,'state'=>$state,'message'=>$message,'active'=>$active,'paused'=>$paused,
        'seen'=>$active?(int)($catalog['total_seen']??0):(int)($run['seen_count']??0),
        'offset'=>$active?(int)($catalog['next_offset']??0):0,
        'baseline'=>(int)($run['baseline_count']??0),'new'=>(int)($run['new_count']??0),
        'changed'=>(int)($run['changed_count']??0),'missing'=>(int)($run['missing_count']??0),
        'unchanged'=>(int)($run['unchanged_count']??0),'heartbeat'=>$worker['at']??null,
        'updated_at'=>$catalog['updated_at']??null,
    ];
}

/** A status request uses only SELECTs; no API calls, locks, or writes. */
function llama_ridb_refresh_status(PDO $db): array
{
    $run=llama_ridb_refresh_latest($db);
    $catalog=$db->query('SELECT next_offset,total_seen,updated_at FROM ridb_catalog_sync_state WHERE id=1')->fetch(PDO::FETCH_ASSOC)?:[];
    $id=(int)($run['id']??0);
    return llama_ridb_refresh_describe($run,$catalog,llama_ridb_refresh_read_status(),$id>0&&llama_ridb_refresh_is_paused($id),time());
}

function llama_ridb_refresh_lock(PDO $db): bool
{
    return (int)$db->query("SELECT GET_LOCK('llamascout_ridb_facility_catalog',0)")->fetchColumn()===1;
}

function llama_ridb_refresh_unlock(PDO $db): void
{
    $db->query("SELECT RELEASE_LOCK('llamascout_ridb_facility_catalog')");
}

/** Authorized Admin start/resume: preserve any existing run and snapshot. */
function llama_ridb_refresh_queue(PDO $db): array
{
    llama_ridb_refresh_require_directory();
    $run=llama_ridb_refresh_active($db);
    if (!$run) {
        if (!llama_ridb_refresh_lock($db)) throw new RuntimeException('Facility catalog is busy; try again shortly.');
        try {$run=llama_ridb_refresh_begin($db);}
        finally {llama_ridb_refresh_unlock($db);}
    }
    llama_ridb_refresh_resume((int)$run['id']);
    return $run;
}

/** One exclusive server worker, 50 records per committed checkpoint. */
function llama_ridb_refresh_run_worker(PDO $db): int
{
    $run=llama_ridb_refresh_active($db);
    if (!$run) return 0;
    $id=(int)$run['id'];
    if (llama_ridb_refresh_is_paused($id)) return 0;
    llama_ridb_refresh_require_directory();
    if (!llama_ridb_refresh_lock($db)) return 0;
    try {
        while (true) {
            $current=llama_ridb_refresh_active($db);
            if (!$current || (int)$current['id']!==$id) return 0;
            if (llama_ridb_refresh_is_paused($id)) {
                llama_ridb_refresh_write_status($id,'paused','Paused. Saved progress retained.');
                return 0;
            }
            $offset=(int)(llama_ridb_catalog_sync_state($db)['next_offset']??0);
            llama_ridb_refresh_write_status($id,'working','Checking facilities from offset '.number_format($offset).'.');
            $result=llama_ridb_refresh_batch($db,50);
            if (!empty($result['complete'])) {
                llama_ridb_refresh_write_status($id,'complete','Facility refresh complete.');
                return 0;
            }
            if ((int)($result['next_offset']??0)<=$offset) throw new RuntimeException('Facility source did not advance the catalog offset.');
            // Pace the API without holding a PHP web-server slot.
            usleep(400000);
        }
    } catch (Throwable $e) {
        // Stop automatic retries on API/storage errors; the saved offset and
        // snapshot remain available for the Admin Resume action.
        llama_ridb_refresh_request_pause($id);
        llama_ridb_refresh_write_status($id,'blocked','Facility refresh paused: '.mb_substr($e->getMessage(),0,250));
        throw $e;
    } finally {
        llama_ridb_refresh_unlock($db);
    }
}
