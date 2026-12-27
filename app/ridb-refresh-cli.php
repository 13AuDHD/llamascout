<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once __DIR__.'/database.php';
require_once __DIR__.'/error-logging.php';
require_once __DIR__.'/ridb-refresh-worker.php';
try { exit(llama_ridb_refresh_run_worker(ridb_db())); }
catch (Throwable $e) {
    llama_log_caught_exception($e,'ridb.refresh.cli');
    fwrite(STDERR,$e->getMessage()."\n");
    exit(1);
}
