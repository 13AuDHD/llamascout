<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/database.php';
require_once dirname(__DIR__).'/app/osm-boundary-baselines.php';
if (($_SERVER['REQUEST_METHOD']??'GET')!=='GET') { header('Allow: GET');http_response_code(405);exit; }
$stream=null;
try {
    $db=db();
    $stream=fopen('php://temp/maxmemory:2097152','w+b');
    if ($stream===false) throw new RuntimeException('Export spool unavailable.');
    $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);
    try { llama_osm_boundary_baseline_export($db,$stream); }
    finally { $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,true); }
    rewind($stream);
    header('Content-Type: application/x-ndjson; charset=utf-8');
    header('Content-Disposition: attachment; filename="osm-boundary-source-baselines.ndjson"');
    header('Cache-Control: public, max-age=60');
    fpassthru($stream);
} catch (Throwable $e) {
    error_log('OSM boundary baseline export failed: '.$e->getMessage());
    if (!headers_sent()) http_response_code(503);
} finally { if (is_resource($stream)) fclose($stream); }
