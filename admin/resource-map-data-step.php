<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/osm-resource-browser.php';
require_once dirname(__DIR__) . '/app/osm-state-statistics.php';
require_once dirname(__DIR__) . '/app/osm-property-lookup.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
function admin_osm_step_reply(array $data,int $status=200): never {
    http_response_code($status);
    echo json_encode($data,JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
try {
    $admin=moderation_require_admin();
    if (($_SERVER['REQUEST_METHOD'] ?? '')!=='POST') admin_osm_step_reply(['ok'=>false,'error'=>'POST required.'],405);
    if (!moderation_verify_csrf((string)($_POST['csrf_token'] ?? ''))) admin_osm_step_reply(['ok'=>false,'error'=>'Session expired. Reload Admin.'],403);
    if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
    $region=(string)($_POST['region'] ?? '');
    if (!isset(llama_osm_resource_states()[$region])) throw new InvalidArgumentException('Select a valid state.');
    $db=db();
    if (($_POST['phase']??'')==='overview') {
        admin_osm_step_reply(['ok'=>true,'overview'=>llama_osm_state_overview($db)]);
    }
    if (($_POST['phase']??'')==='statistics') {
        $snapshot=llama_osm_state_snapshot($db,$region);
        $boundary=null;
        if (llama_osm_campground_catalog_ready($db)) {
            $q=$db->prepare('SELECT snapshot_date,feature_count FROM osm_campground_boundary_snapshots WHERE region=? AND snapshot_date IS NOT NULL');
            $q->execute([$region]);$boundary=$q->fetch(PDO::FETCH_ASSOC) ?: [];
        }
        admin_osm_step_reply(['ok'=>true,'metrics'=>llama_osm_state_metrics($db,$region,$snapshot,null,null,$boundary??[]),
            'snapshot_date'=>$snapshot['snapshot_date'],'boundary_date'=>$boundary['snapshot_date']??null]);
    }
    if (in_array($_POST['phase']??'',['property','process'],true)) {
        $q=$db->prepare('SELECT * FROM osm_resource_import_jobs WHERE region=?');
        $q->execute([$region]); $current=$q->fetch(PDO::FETCH_ASSOC);
        if (($current['import_mode']??'')==='full' && (int)($current['requested_by']??0)>0) {
            admin_osm_step_reply(['ok'=>false,'error'=>'Server processing is authorized. Reload to view progress; no browser processing is needed.'],409);
        }
    }
    if (($_POST['phase']??'')==='property') {
        admin_osm_step_reply(['ok'=>true]+llama_osm_property_lookup_step($db,$region,false,null,(int)($_POST['attempt']??0)));
    }
    if (($_POST['phase']??'')==='process') {
        admin_osm_step_reply(['ok'=>true]+llama_osm_processing_step($db,$region,(int)($admin['id']??0)));
    }
    $q=$db->prepare('SELECT * FROM osm_resource_import_jobs WHERE region=?');
    $q->execute([$region]); $job=$q->fetch(PDO::FETCH_ASSOC) ?: null;
    $route=llama_osm_resource_job_route($job);
    if ($route==='missing') admin_osm_step_reply(['ok'=>true,'waiting'=>true,'message'=>'Select Import to queue this state first.']);
    if ($route==='failed') throw new RuntimeException($job['message']?:'State import stopped. Use Import or Refresh to retry.');
    if ($route==='complete') admin_osm_step_reply(['ok'=>true,'done'=>true]);
    if ($route==='server') {
        $expected=(int)$job['expected_rows']; $received=(int)$job['received_rows'];
        admin_osm_step_reply(['ok'=>true,'done'=>false,'server'=>true,'job'=>[
            'region'=>$region,'name'=>llama_osm_resource_states()[$region],
            'status'=>$job['status'],'message'=>$job['message'],'rows'=>$received,
            'percent'=>$expected>0?min(100,(int)floor(100*$received/$expected)):null,
        ]]);
    }
    $result=llama_osm_browser_step($db,null,null,true,$region);
    // A concurrent mode change may make the browser queue disappear. Poll
    // the selected job again rather than treating it as a completed download.
    if ($result['done']) admin_osm_step_reply(['ok'=>true,'recheck'=>true]);
    admin_osm_step_reply(['ok'=>true]+$result);
} catch (LlamaOsmBrowserRetry $e) {
    header('Retry-After: '.$e->retryAfter);
    admin_osm_step_reply(['ok'=>false,'retry'=>true,'retry_after'=>$e->retryAfter,'error'=>$e->getMessage()],429);
} catch (PDOException $e) {
    llama_log_caught_exception($e,'admin.osm_browser_step');
    $temporary=in_array((string)$e->getCode(),['40001','08S01'],true) || in_array((int)($e->errorInfo[1]??0),[1205,1213,2006,2013],true);
    if ($temporary) {
        header('Retry-After: 10');
        admin_osm_step_reply(['ok'=>false,'retry'=>true,'retry_after'=>10,'error'=>'Database temporarily unavailable; saved progress retained.'],503);
    }
    admin_osm_step_reply(['ok'=>false,'error'=>'Database import step failed. Check the server error log; saved progress retained.'],500);
} catch (InvalidArgumentException | RuntimeException $e) {
    admin_osm_step_reply(['ok'=>false,'error'=>$e->getMessage()],400);
} catch (Throwable $e) {
    llama_log_caught_exception($e,'admin.osm_browser_step');
    admin_osm_step_reply(['ok'=>false,'error'=>'Import step failed; existing reference data is unchanged.'],500);
}
