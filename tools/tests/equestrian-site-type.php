<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/ridb-import.php';
require_once __DIR__ . '/../../app/place-campsites.php';
require_once __DIR__ . '/../../app/place-map-features.php';
require_once __DIR__ . '/../../app/place-report/site-identity-update.php';
function horse_check(bool $ok,string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
foreach (['EQUESTRIAN NONELECTRIC','EQUESTRIAN ELECTRIC','GROUP EQUESTRIAN','STANDARD EQUESTRIAN','Horse Camp'] as $raw) {
    horse_check(llama_ridb_import_site_type($raw)==='equestrian_site','Equestrian import: '.$raw);
}
horse_check(llama_ridb_import_site_type('STANDARD NONELECTRIC')==='mixed_site','Ordinary Site type unchanged');
horse_check(llama_ridb_import_site_type('GROUP STANDARD ELECTRIC')==='group_site','Ordinary group unchanged');
horse_check(llama_place_campsite_type_label('equestrian_site')==='Equestrian','Public label');
horse_check(isset(llama_place_map_camping_site_type_options()['equestrian_site']),'Map editor accepts type');
horse_check(isset(llama_update_site_identity_types()['equestrian_site']),'Update Site accepts type');
echo "Equestrian Site type regression passed\n";
