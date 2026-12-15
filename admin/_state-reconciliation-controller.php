<?php
declare(strict_types=1);
if (!isset($adminUser,$db,$region)) { http_response_code(404); exit; }
require_once dirname(__DIR__).'/app/resource-reconciliation.php';
$service=(string)($_GET['service']??'');
if (!isset(llama_resource_service_types()[$service])) $service='';
$after=max(0,(int)($_GET['after']??0));
$reconcileReady=llama_resource_reconcile_ready($db);
$reconcileError=''; $out=null; $reconcileNotice='';
$apply=false; $automatic=false;
if (($_SERVER['REQUEST_METHOD']??'')==='POST' && ($_POST['action']??'')==='reconcile') {
    try {
        if (!$reconcileReady || !moderation_verify_csrf((string)($_POST['csrf_token']??''))) throw new InvalidArgumentException('Reload Admin and verify the request.');
        if (!in_array($_POST['mode']??'',['preview','apply','archive'],true)) throw new InvalidArgumentException('Choose a reconciliation action.');
        $archive=($_POST['mode']??'')==='archive';
        $apply=($_POST['mode']??'')==='apply';
        // Missing confirmation is ordinary form validation, not a system fault.
        if ($apply && ($_POST['confirm']??'')!=='1') {
            $reconcileError='Confirm automatic changes first.';
        } elseif ($archive && ($_POST['archive_confirm']??'')!=='1') {
            $reconcileError='Confirm the selected Resources.';
        } else {
            $automatic=$apply && ($_POST['continue']??'')==='1';
            $out=llama_resource_reconcile_batch($db,(int)$adminUser['id'],$region,$after,$apply,$service);
            if ($archive) {
                $count=llama_resource_cleanup_archive($db,(int)$adminUser['id'],(array)($_POST['selected']??[]),$out);
                $reconcileNotice=$count.' Resources archived.';
                $out=llama_resource_reconcile_batch($db,(int)$adminUser['id'],$region,$after,false,$service);
            }
        }
    } catch (Throwable $e) {
        llama_log_caught_exception($e,'admin.resource_reconciliation');
        $reconcileError=$e instanceof InvalidArgumentException?$e->getMessage():'Reconciliation stopped. Previously saved changes are preserved. Review the same batch again.';
    }
}

