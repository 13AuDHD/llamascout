<?php
declare(strict_types=1);
// Public ODbL source reference download, independent of membership and Scout data.
require_once dirname(__DIR__) . '/app/database.php';
require_once dirname(__DIR__) . '/app/osm-campground-catalog.php';

if (($_SERVER['REQUEST_METHOD']??'GET')!=='GET') { header('Allow: GET');http_response_code(405);exit; }
$region=$_GET['region']??'';
if (!is_string($region) || ($region!=='' && !preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D',$region))) {
    http_response_code(400);exit;
}
$stream=null;
try {
    $db=db();
    if ($region==='') {
        $regions=array_values(llama_osm_campground_catalog_inventory($db));
        foreach ($regions as &$entry) {
            $entry['feature_count']=(int)$entry['feature_count'];
            $entry['download']='/api/osm-campground-boundaries.php?region='.rawurlencode($entry['region']);
        }
        unset($entry);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: public, max-age=60');
        echo json_encode(['attribution'=>'© OpenStreetMap contributors','license'=>'ODbL-1.0',
            'license_url'=>'https://opendatacommons.org/licenses/odbl/1-0/','regions'=>$regions],
            JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }
    // Use a disk-backed spool for large exports and avoid buffering the entire
    // database result in PHP. Never send an incomplete download as a success.
    $stream=fopen('php://temp/maxmemory:2097152','w+b');
    if ($stream===false) throw new RuntimeException('Export spool unavailable.');
    $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);
    try {
        $count=llama_osm_campground_catalog_export($db,$region,$stream);
    } finally { $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,true); }
    if ($count===null) { http_response_code(404);exit; }
    rewind($stream);
    header('Content-Type: application/x-ndjson; charset=utf-8');
    header('Content-Disposition: attachment; filename="osm-campground-'.$region.'.ndjson"');
    header('Cache-Control: public, max-age=60');
    fpassthru($stream);
} catch (Throwable $e) {
    error_log('OSM campground source export failed: '.$e->getMessage());
    if (!headers_sent()) http_response_code(503);
} finally { if (is_resource($stream)) fclose($stream); }
