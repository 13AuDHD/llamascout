<?php

declare(strict_types=1);

// CLI only: never run the durable processor from a website request.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/error-logging.php';
require_once __DIR__ . '/fcc-cell-v2-worker.php';

if (!class_exists('SQLite3') || !class_exists('ZipArchive') || !function_exists('curl_init')) {
    fwrite(STDERR, "FCC pipeline requires PHP SQLite3, ZIP and cURL.\n");
    exit(75);
}

cell_db()->query('SELECT 1');
$run = llama_fcc_v2_latest_run();
if (!$run || ($run['status'] ?? '') !== 'running') {
    fwrite(STDOUT, "No running FCC sync.\n");
    exit(0);
}
$id = (int)$run['id'];
$roles = llama_fcc_v2_pipeline_roles();
$locks = [];
$exitCode = 0;
$paused = false;

try {
    // Own every possible existing role lock before touching any assignment.
    // A legacy worker that is still running makes the continuation wait.
    foreach ($roles as $role) {
        for ($slot = 1; $slot <= 8; $slot++) {
            $lock = fopen(llama_fcc_v2_worker_lock_path($id, $role, $slot), 'c');
            if (!$lock) {
                throw new RuntimeException('Unable to open FCC worker lock.');
            }
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                fclose($lock);
                throw new LlamaFccV2StoragePaused('An existing FCC worker is still active; stop those services before starting the serial pipeline.');
            }
            $locks[] = $lock;
        }
    }

    foreach ($roles as $role) {
        for ($slot = 1; $slot <= 8; $slot++) {
            $requeued = llama_fcc_v2_requeue_owned_active_job($id, $role, $slot);
            if ($slot === 1 || $requeued > 0) {
                llama_fcc_v2_worker_touch($id, $role, $slot, 'idle', null, 'Serial pipeline ready.');
            }
        }
    }

    while (true) {
        $run = llama_fcc_v2_run_row($id);
        if (!$run || ($run['status'] ?? '') !== 'running') {
            break;
        }
        $claimed = false;
        // Downstream-first means all existing verified data is drained before
        // requesting another download. Only one dataset stage runs at a time.
        foreach ($roles as $role) {
            $job = llama_fcc_v2_claim_job($id, $role, 1);
            if (!$job) continue;
            $claimed = true;
            $label = llama_fcc_v2_job_label($job);
            llama_fcc_v2_worker_touch($id, $role, 1, 'working', (int)$job['id'], ucfirst($role) . ': ' . $label);
            fwrite(STDOUT, gmdate('c') . ' ' . $role . ': ' . $label . "\n");

            try {
                llama_fcc_v2_execute_job($job, $role, 1);
            } catch (LlamaFccV2StoragePaused $pause) {
                // Verified files and the committed import offset stay intact.
                llama_fcc_v2_release_job($job, llama_fcc_v2_role_waiting_stage($role), llama_fcc_v2_role_display_state($role), $pause->getMessage());
                llama_fcc_v2_worker_touch($id, $role, 1, 'waiting', null, $pause->getMessage());
                llama_fcc_v2_log_event($id, (int)$job['id'], 'warning', 'disk_space_paused', $pause->getMessage());
                throw $pause;
            } catch (Throwable $error) {
                llama_log_caught_exception($error, 'cell_coverage_v2.pipeline.' . $role, ['run_id'=>$id,'job_id'=>(int)$job['id']]);
                llama_fcc_v2_mark_job_error($job, $error, 'Serial pipeline stopped this dataset.');
            }
            llama_fcc_v2_worker_touch($id, $role, 1, 'idle', null, 'Stage finished.');
            // Always restart at cleanup after a stage advances.
            break;
        }
        if (!$claimed) {
            $counts = llama_fcc_v2_refresh_run_counts($id);
            if ($counts['status'] !== 'running') break;
            // No other worker can advance this queue, because we hold the
            // locks. Do not spin or pretend that the run is progressing.
            throw new RuntimeException('FCC pipeline has pending jobs but none could be claimed.');
        }
    }
    fwrite(STDOUT, "FCC pipeline finished.\n");
} catch (LlamaFccV2StoragePaused $pause) {
    fwrite(STDERR, $pause->getMessage() . "\n");
    $exitCode = 75;
} catch (Throwable $error) {
    fwrite(STDERR, 'FCC pipeline error: ' . $error->getMessage() . "\n");
    $exitCode = 1;
} finally {
    foreach (array_reverse($locks) as $lock) {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
exit($exitCode);
