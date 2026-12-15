<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/bootstrap.php';
require_once dirname(__DIR__).'/app/osm-resource-import.php';
moderation_require_admin();
$region=(string)($_GET['region']??'');
$params=['view'=>'reconcile','region'=>isset(llama_osm_resource_states()[$region])?$region:'colorado','service'=>(string)($_GET['service']??''),'after'=>max(0,(int)($_GET['after']??0))];
header('Location: /resource-map-data.php?'.http_build_query($params,'','&',PHP_QUERY_RFC3986).'#state-reconciliation',true,303);
exit;
