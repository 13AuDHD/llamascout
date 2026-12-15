<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/bootstrap.php';
require_once dirname(__DIR__).'/app/osm-resource-import.php';
moderation_require_admin();
$region=(string)($_GET['region']??'');
header('Location: /resource-map-data.php?view=source'.(isset(llama_osm_resource_states()[$region])?'&region='.rawurlencode($region):'').'#state-source-recovery',true,303);
exit;
