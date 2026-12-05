<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/ridb-import.php';
require_once __DIR__ . '/../../app/place-campsites.php';
require_once __DIR__ . '/../../app/place-map-features.php';
require_once __DIR__ . '/../../app/place-report/site-identity-update.php';
require_once __DIR__ . '/../../app/site-occupancy.php';

function picnic_check(bool $ok,string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
foreach (['PICNIC','GROUP PICNIC AREA','PICNIC SHELTER'] as $raw) {
    picnic_check(llama_ridb_import_site_type($raw)==='picnic_site','Picnic import: '.$raw);
}
picnic_check(llama_ridb_import_site_type('GROUP STANDARD ELECTRIC')==='group_site','Overnight group unchanged');
picnic_check(llama_place_campsite_type_label('picnic_site')==='Picnic site','Public label');
picnic_check(isset(llama_place_map_camping_site_type_options()['picnic_site']),'Map editor accepts type');
picnic_check(isset(llama_update_site_identity_types()['picnic_site']),'Update Site accepts type');
$site=['id'=>1,'site_type'=>'picnic_site','latitude'=>37.0,'longitude'=>-107.0];
picnic_check(llama_pricing_site_unit($site)==='day','Manual picnic uses daily price');
picnic_check(!llama_site_occupancy_overnight_eligible($site),'Picnic cannot advertise overnight occupancy');
picnic_check(llama_site_occupancy_overnight_eligible(['site_type'=>'group_site']),'Overnight group remains eligible');
echo "Picnic Site type regression passed\n";
