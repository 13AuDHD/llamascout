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
if (!is_string($facility) || !preg_match('/^[1-9][0-9]{0,18}$/D',$facility)) {
    http_response_code(400);
    echo json_encode(['message'=>'Invalid campground ID.']);
    exit;
}
if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
try {
    $db = db();
    if (($_POST['retry'] ?? '')==='1' && !llama_rec_enqueue($db,$facility,(int)$admin['id'])) {
        echo json_encode(['message'=>'No linked campsites found.']);
        exit;
    }
    $receipt=null;
    $jobs=llama_rec_refresh($db,1,$facility,$receipt,'llama_rec_fetch',true);
    if ($receipt!==null) {
        $message=sprintf('%d Sites matched, %d seasons and %d Site prices added. ',
            $receipt['matched'],$receipt['seasons'],$receipt['prices']);
        if ($receipt['annual']) $message.='Jan 1 through Dec 31 repeats annually. ';
        if (!$receipt['matched']) $message.='No matching Recreation.gov Site IDs. Check the facility link. ';
        if (!empty($receipt['answers'])) $message.=$receipt['answers'].' missing amenity or Site fields filled. ';
        if (!empty($receipt['answer_error'])) $message.='Could not save Site or amenity details. See Admin Error Log. ';
        if ($receipt['held']) $message.=$receipt['held'].' periods or groups held for review. ';
        if ($receipt['invalid']) $message.='Existing pricing needs review. ';
        $message.=isset($receipt['calendar']) ? $receipt['calendar'].' Sites with current-month calendar data.'
            : 'Calendar unavailable. Maintenance will retry.';
    } elseif (!$jobs) {
        $message='No work due. A sync may already be complete, running or waiting for maintenance.';
    } else {
        $message='Sync failed. See Admin Error Log. Maintenance will retry.';
        if (preg_match('/HTTP ([0-9]{3})/',(string)reset($jobs),$m)) $message.=' HTTP '.$m[1].'.';
    }
    echo json_encode(['message'=>$message]);
} catch (Throwable $e) {
    llama_log_caught_exception($e,'recreation.admin.sync');
    http_response_code(500);
    echo json_encode(['message'=>'Sync failed. See Admin Error Log.']);
}
