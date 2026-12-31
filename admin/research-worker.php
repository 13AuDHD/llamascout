<?php
declare(strict_types=1);

// This entry point is exclusively for the server scheduler, not a web endpoint.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/research-scout-coordinator.php';
$scout = $argv[1] ?? '';
if (!isset(llama_research_scout_roles()[$scout])) {
    fwrite(STDERR,"Usage: php research-worker.php place|site|rates|resource\n");
    exit(2);
}
try {
    // Local process lock avoids holding an idle DB connection across AI calls.
    $lock = fopen(sys_get_temp_dir() . '/llamascout-research-scout-' . $scout . '.lock','c');
    if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) { echo "Scout busy\n"; exit; }
    try {
        $db = db();
        $result = llama_research_scout_step($db,$scout);
        echo json_encode($result,JSON_THROW_ON_ERROR) . PHP_EOL;
    } finally {
        flock($lock,LOCK_UN);
        fclose($lock);
    }
} catch (Throwable $e) {
    // Do not expose source payload, API keys or uncertain provider response.
    fwrite(STDERR,"Research Scout step failed; saved progress retained. Inspect Research Scout.\n");
    exit(1);
}
