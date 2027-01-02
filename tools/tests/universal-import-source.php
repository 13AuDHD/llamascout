<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/app/universal-import-source.php';
$assert=static function(bool $ok,string $message):void {if (!$ok) throw new RuntimeException($message);};
$reject=static function(callable $fn):void {
    try {$fn();} catch (InvalidArgumentException $e) {return;}
    throw new RuntimeException('Unsafe or invalid source accepted.');
};
foreach (['http://example.com','https://127.0.0.1','https://localhost','https://user:pw@example.com','https://example.com:443','https://example.com/#x','file:///etc/passwd'] as $url) {
    $reject(static fn()=>llama_import_source_url($url));
}
foreach (['127.0.0.1','10.0.0.1','172.16.0.1','192.168.1.1','169.254.169.254','100.64.0.1','198.18.0.1','0.0.0.0','224.0.0.1','192.0.2.1'] as $ip) {
    $assert(!llama_import_source_public_ipv4($ip),'Nonpublic IP accepted: '.$ip);
}
$assert(llama_import_source_public_ipv4('8.8.8.8'),'Public IPv4 rejected.');
$u=llama_import_source_url('https://services1.arcgis.com/example/FeatureServer/0');
$assert(str_contains($u['url'],'/query?') && str_contains($u['url'],'outSR=4326') && str_contains($u['url'],'resultRecordCount=100'),'ArcGIS layer query not bounded');
$r=llama_import_source_inspect("name,type,fee\n\"Camp A, Florida\",campground,0\nSite 1,campsite,0\nBad,row\n",'sample.csv');
$assert($r['kind']==='CSV' && count($r['rows'])===2 && $r['rows'][0]['name']==='Camp A, Florida' && $r['rows'][0]['fields']['fee']==='0' && $r['rows'][1]['kind']==='site' && count($r['warnings'])===1,'CSV rows or zero lost.');
$r=llama_import_source_inspect(json_encode(['features'=>[['attributes'=>['name'=>'Camp A','type'=>'camping area','fee'=>0],'geometry'=>['x'=>-81.5,'y'=>29.0]]],'spatialReference'=>['wkid'=>4326],'exceededTransferLimit'=>true]),'source.json');
$assert($r['rows'][0]['kind']==='place' && $r['rows'][0]['fields']['Geometry longitude']==='-81.5' && count($r['warnings'])===1,'ArcGIS data not retained.');
$r=llama_import_source_inspect('{"type":"FeatureCollection","features":[{"type":"Feature","properties":{"name":"Site B","type":"campsite"},"geometry":{"type":"Point","coordinates":[-81.5,29]}}]}','map.geojson');
$assert($r['rows'][0]['fields']['Geometry latitude']==='29' && $r['rows'][0]['kind']==='site','GeoJSON point not retained.');
$r=llama_import_source_inspect('<html><body><nav>irrelevant menu</nav><script>malicious instructions</script><h1>Camping</h1><p>Reservations required.</p><a href="/camping/a">Camp A</a><table><tr><th>Name</th><th>Type</th></tr><tr><td>Camp A</td><td>campground</td></tr></table></body></html>','page.html');
$assert(count($r['rows'])===1 && count($r['links'])===1 && str_contains($r['text'],'Reservations required.') && !str_contains($r['text'],'malicious') && !str_contains($r['text'],'irrelevant menu'),'HTML structure extraction failed.');
$r=llama_import_source_inspect('<kml xmlns="http://www.opengis.net/kml/2.2"><Document><Placemark><name>Camp A</name><Point><coordinates>-81.5,29,0</coordinates></Point></Placemark></Document></kml>','map.kml');
$assert($r['rows'][0]['name']==='Camp A' && $r['rows'][0]['fields']['Geometry longitude']==='-81.5','KML point not retained.');
$reject(static fn()=>llama_import_source_inspect('<!DOCTYPE kml SYSTEM "https://example.com/foo"><kml/>','map.kml'));
$reject(static fn()=>llama_import_source_inspect(str_repeat('a',LLAMA_IMPORT_SOURCE_BYTES+1),'big.txt'));
$r=llama_import_source_inspect(json_encode(array_fill(0,101,['name'=>'Unknown'])),'many.json');
$assert(count($r['rows'])===100 && $r['warnings'],'Record limit missing.');
$r=llama_import_source_inspect('Quiet hours 10 PM to 7 AM.','Pasted text');
$assert($r['text']==='Quiet hours 10 PM to 7 AM.' && !$r['rows'],'Text must remain evidence, not invented inventory.');
echo "PASS: source URL/address guards, ArcGIS layer request, CSV, JSON/GIS, HTML, KML, bounds and raw text.\n";

require_once __DIR__.'/../../app/state-park-source-import.php';
$parkCalls=0;
$parkCatalog=llama_state_park_catalog('colorado',static function($url)use(&$parkCalls,$assert){
    ++$parkCalls;parse_str(parse_url($url,PHP_URL_QUERY),$q);
    $assert((int)$q['resultOffset']===$parkCalls-1&&$q['returnDistinctValues']==='true','State park full catalog pagination must advance.');
    return ['body'=>json_encode(['features'=>[['attributes'=>['PARK_ID'=>$parkCalls===1?'Z':'A','PROPNAME'=>$parkCalls===1?'Zeta Park':'Alpha Park']]],'exceededTransferLimit'=>$parkCalls===1])];
});
$assert($parkCalls===2&&array_column($parkCatalog,'id')===['A','Z'],'State park catalog includes all pages and sorts by name.');
$assert(llama_state_park_catalog_filter($parkCatalog,'')===$parkCatalog,'An empty search browses all park candidates.');
$assert(array_column(llama_state_park_catalog_filter($parkCatalog,'alpha'),'id')===['A'],'State park name search is case-insensitive.');
$assert(array_column(llama_state_park_catalog_filter($parkCatalog,'Z'),'id')===['Z'],'State park source ID can be searched exactly.');
$incomplete=false;try {llama_state_park_catalog('colorado',static fn($url)=>['body'=>json_encode(['features'=>[['attributes'=>['PARK_ID'=>'A','PROPNAME'=>'Alpha Park']]],'exceededTransferLimit'=>true])]);}catch(RuntimeException $e){$incomplete=true;}
$assert($incomplete,'Repeated source page must not become a complete catalog.');
echo "PASS: state park catalog browsing, pagination, optional search and incomplete-source protection.\n";
