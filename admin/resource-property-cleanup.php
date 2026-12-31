<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/bootstrap.php';
require_once dirname(__DIR__).'/app/osm-published-property-cleanup.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
function llama_property_group_reply(array $result,int $status=200): never {
    http_response_code($status);
    echo json_encode($result,JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
try {
    $admin=moderation_require_admin();
    if (($_SERVER['REQUEST_METHOD']??'')!=='POST') llama_property_group_reply(['ok'=>false,'error'=>'POST required.'],405);
    if (!moderation_verify_csrf((string)($_POST['csrf_token']??''))) llama_property_group_reply(['ok'=>false,'error'=>'Session expired. Reload Admin.'],403);
    if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
    $db=db();
    $region=(string)($_POST['region']??'');
    $property=(string)($_POST['property_id']??'');
    $mode=(string)($_POST['mode']??'');
    if ($mode==='preview') {
        // Read-only, same exact snapshot and fingerprint as the manual preview.
        llama_property_group_reply(['ok'=>true]+llama_osm_published_property_preview($db,$region,$property));
    }
    if ($mode==='held_group' || $mode==='held_source') {
        if (!isset(llama_osm_resource_states()[$region]) || !llama_osm_publication_review_ready($db)) throw new InvalidArgumentException('Choose a state with review enabled.');
        if ($mode==='held_group') {
            $count=filter_var($_POST['expected_count']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if ($count===false) throw new InvalidArgumentException('Invalid group count.');
            $archived=llama_osm_property_review_archive($db,$region,$property,$count,(int)($admin['id']??0));
            llama_property_group_reply(['ok'=>true,'archived'=>$archived]);
        }
        $decision=(string)($_POST['decision']??'');
        $result=llama_osm_publication_review_decide($db,(string)($_POST['review_identity']??''),$decision,(int)($admin['id']??0),$region);
        llama_property_group_reply(['ok'=>true]+$result);
    }
    if ($mode!=='archive') throw new InvalidArgumentException('Choose a property action.');
    $selection=$_POST['selected_resource_ids']??null;
    if (!is_array($selection)||!$selection) throw new InvalidArgumentException('Confirm the exact Resources to archive first.');
    $count=llama_osm_published_property_archive($db,$region,$property,(string)($_POST['preview_token']??''),(int)($admin['id']??0),$selection);
    llama_property_group_reply(['ok'=>true,'archived'=>$count]);
} catch (InvalidArgumentException $e) {
    llama_property_group_reply(['ok'=>false,'error'=>$e->getMessage()],400);
} catch (PDOException $e) {
    llama_log_caught_exception($e,'admin.property_group_cleanup');
    llama_property_group_reply(['ok'=>false,'error'=>'Database error. Refresh the group before trying again.'],500);
} catch (RuntimeException $e) {
    llama_property_group_reply(['ok'=>false,'error'=>$e->getMessage()],409);
} catch (Throwable $e) {
    llama_log_caught_exception($e,'admin.property_group_cleanup');
    llama_property_group_reply(['ok'=>false,'error'=>'Could not complete the request. Refresh before trying again.'],500);
}
