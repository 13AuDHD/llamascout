<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('LLAMA_MAINTENANCE_CLI', true);
require_once dirname(__DIR__).'/app/bootstrap.php';
require_once dirname(__DIR__).'/app/maintenance-runner.php';
try {
    $result = llama_run_maintenance_workers(db());
    fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL);
    exit($result['failed'] ? 1 : 0);
} catch (Throwable $e) {
    llama_log_caught_exception($e,'maintenance.cron');
    fwrite(STDERR, "Maintenance dispatch failed; inspect the server error log.\n");
    exit(1);
}
