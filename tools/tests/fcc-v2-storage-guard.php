<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/fcc-cell-v2-worker.php';

function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
$reserve = LLAMA_FCC_V2_STORAGE_RESERVE;
check(!llama_fcc_v2_storage_allowed(false), 'Unknown available disk must fail closed.');
check(!llama_fcc_v2_storage_allowed($reserve - 1), 'Disk reserve must remain untouched.');
check(llama_fcc_v2_storage_allowed($reserve + 1024, 1024), 'Exact remaining headroom is usable.');
check(!llama_fcc_v2_storage_allowed($reserve + 1024, 1025), 'Reject a write or expansion that exceeds headroom.');
check(!llama_fcc_v2_storage_allowed($reserve + 1024, -1), 'Reject negative size.');
check(llama_fcc_v2_pipeline_roles() === ['cleanup','import','unpack','process','download'], 'Drain saved data before downloading.');
$worker = file_get_contents(dirname(__DIR__,2).'/app/fcc-cell-v2-worker.php');
$cli = file_get_contents(dirname(__DIR__,2).'/app/fcc-cell-v2-pipeline.php');
check(str_contains($worker,'CURLOPT_WRITEFUNCTION') && str_contains($worker,'strlen($bytes)'), 'Downloads must enforce a per-write cap.');
check(strpos($worker,'$zip->statIndex($i)') < strpos($worker,'$zip->extractTo'), 'Check archive expanded size before extraction.');
check(strpos($worker,'LLAMA_FCC_V2_IMPORT_HEADROOM,') < strpos($worker,'$result = llama_cell_import_batch('), 'Check disk before a DB batch.');
check(str_contains($cli,"PHP_SAPI !== 'cli'") && str_contains($cli,'LOCK_EX | LOCK_NB'), 'CLI only and exclusive worker locks.');
check(str_contains($cli,'catch (LlamaFccV2StoragePaused $pause)') && str_contains($cli,'$exitCode = 75'), 'Pause preserves queue and returns dedicated status.');
echo "PASS: storage reserve, bounded writes, archive expansion, database headroom and serial pipeline ordering.\n";
