<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/bootstrap.php';
require_once dirname(__DIR__).'/app/recreation-refresh.php';
$admin = moderation_require_admin();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !is_string($_POST['csrf_token'] ?? null)
    || !moderation_verify_csrf($_POST['csrf_token'])) {
    http_response_code(403);
    echo json_encode(['message'=>'Reload the page to renew your Admin session.']);
    exit;
}
$facility = $_POST['facility'] ?? '';
$batch=$_POST['batch']??'';
if (!in_array($batch,['queue','next'],true) && (!is_string($facility) || !preg_match('/^[1-9][0-9]{0,18}$/D',$facility))) {
    http_response_code(400);
    echo json_encode(['message'=>'Invalid campground ID.']);
    exit;
}
if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
try {
    $db = db();
    if (in_array($batch,['queue','next'],true)) {
        $report=null;
        $message='';
        $advance=true;
        $review='';
        if ($batch==='queue') {
            $queued=llama_rec_enqueue_linked($db,(int)$admin['id']);
            $message=$queued.' newly queued. ';
        } else {
            $jobs=llama_rec_refresh($db,1,null,$report,'llama_rec_fetch',true);
            $advance=(bool)$jobs;
            $id=explode('/',(string)array_key_first($jobs))[0];
            if ($report!==null) {
                $message=sprintf('Facility %s · %d Sites matched, %d seasons, %d prices, %d fields added. ',
                    $id,$report['matched'],$report['seasons'],$report['prices'],$report['answers']??0);
                if ($report['held'] || $report['invalid'] || !$report['matched'] || !empty($report['answer_error']))
                {
                    $message.='Check this facility. ';
                    $review=$id;
                }
                if (!isset($report['calendar'])) $message.='Calendar pending. ';
            } elseif ($jobs) {
                $message='Facility '.$id.' will retry later. ';
                $review=$id;
            }
        }
        $remaining=(int)$db->query("SELECT COUNT(*) FROM recreation_inventory WHERE part='setup'")->fetchColumn();
        $message.=$remaining.' remaining.';
        if (!$advance && $remaining) $message.=' Dashboard maintenance will resume pending jobs.';
        echo json_encode(['message'=>$message,'more'=>$advance && $remaining>0,
            'review'=>$review]);
        exit;
    }
    if (($_POST['retry'] ?? '')==='1' && !llama_rec_enqueue($db,$facility,(int)$admin['id'])) {
        echo json_encode(['message'=>'No linked campsites found.']);
        exit;
    }
    $receipt=null;
    $jobs=llama_rec_refresh($db,1,$facility,$receipt,'llama_rec_fetch',true);
    $retryRecommended=false;
    if ($receipt!==null) {
        $message=sprintf('%d Sites matched, %d seasons and %d Site prices added. ',
            $receipt['matched'],$receipt['seasons'],$receipt['prices']);
        if ($receipt['annual']) $message.='Jan 1 through Dec 31 repeats annually. ';
        if (!$receipt['matched']) $message.='No matching Recreation.gov Site IDs. Check the facility link. ';
        if (!empty($receipt['answers'])) $message.=$receipt['answers'].' missing amenity or Site fields filled. ';
        if (!empty($receipt['answer_error'])) { $message.='Could not save Site or amenity details. See Admin Error Log. '; $retryRecommended=true; }
        if ($receipt['held']) $message.=$receipt['held'].' periods or groups held for review. ';
        if ($receipt['invalid']) $message.='Existing pricing needs review. ';
        $message.=isset($receipt['calendar']) ? $receipt['calendar'].' Sites with current-month calendar data.'
            : 'Calendar unavailable. Maintenance will retry.';
    } elseif (!$jobs) {
        $message='No work due. A sync may already be complete, running or waiting for maintenance.';
    } else {
        $message='Sync failed. See Admin Error Log. Maintenance will retry.';
        $retryRecommended=true;
        if (preg_match('/HTTP ([0-9]{3})/',(string)reset($jobs),$m)) $message.=' HTTP '.$m[1].'.';
    }
    echo json_encode(['message'=>$message,'retry_recommended'=>$retryRecommended]);
} catch (Throwable $e) {
    llama_log_caught_exception($e,'recreation.admin.sync');
    http_response_code(500);
    echo json_encode(['message'=>'Sync failed. See Admin Error Log.']);
}
