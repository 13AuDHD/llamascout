<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
define('LLAMA_MAINTENANCE_CLI',true);
require_once dirname(__DIR__).'/app/bootstrap.php';
require_once dirname(__DIR__).'/app/recreation-refresh.php';
$failed = false;
foreach (llama_rec_refresh(db(),8,$argv[1] ?? null) as $job=>$count) {
    echo "$job $count\n";
    if (!is_int($count)) $failed = true;
}
exit($failed ? 1 : 0);
