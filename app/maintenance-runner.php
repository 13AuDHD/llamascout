<?php
declare(strict_types=1);

/** One worker inventory for Porkbun dashboard visits and future CLI cron. */
function llama_maintenance_runner_mode(array $config): string
{
    return ($config['maintenance_runner'] ?? 'dashboard') === 'cron' ? 'cron' : 'dashboard';
}

/** Individual workers retain their existing due checks and own locks. */
function llama_run_maintenance_workers(PDO $db): array
{
    $failed = [];
    $lock = $db->query("SELECT GET_LOCK('llamascout_maintenance_dispatch', 0)");
    if (!$lock || (int)$lock->fetchColumn() !== 1) return ['ran'=>false,'failed'=>[]];
    try {
        $runMaintenance = static function (
            string $worker,
            callable $callback
        ) use (&$failed): void {
            try {
                $callback();
            } catch (Throwable $exception) {
                $failed[] = $worker;
                llama_log_caught_exception(
                    $exception,
                    'maintenance.opportunistic.' . $worker,
                    [
                        'worker' =>
                            $worker,
                    ]
                );
            }
        };
        
        $runMaintenance(
            'automatic_badges',
            static function () use ($db): void {
                llama_run_automatic_badge_maintenance(
                    $db,
                    50,
                    300
                );
            }
        );
        
        $runMaintenance(
            'promotion_email',
            static function () use ($db): void {
                require_once __DIR__ . '/promotion-campaigns.php';
                llama_run_promotion_email_maintenance($db, 2);
            }
        );
        
        $runMaintenance(
            'newsletter',
            static function () use ($db): void {
                require_once __DIR__ . '/newsletters.php';
                llama_run_newsletter_maintenance($db, 2);
            }
        );
        
        $runMaintenance(
            'support_email',
            static function () use ($db): void {
                require_once __DIR__ . '/support.php';
                llama_run_support_email_maintenance($db, 10);
            }
        );
        
        $runMaintenance(
            'support_inbox',
            static function () use ($db): void {
                require_once __DIR__ . '/support-inbox.php';
                $mailConfig = llama_mail_config();
                if (llama_support_imap_ready($mailConfig)) {
                    // Check at most once every five minutes, with a small message batch.
                    // Disabled until an IMAP-only password is configured privately.
                    llama_support_inbox_sync($db, 5, false);
                }
            }
        );
        
        $runMaintenance(
            'membership_email',
            static function () use ($db): void {
                llama_run_membership_email_maintenance($db, 10);
            }
        );
        
        $runMaintenance(
            'promotion_code',
            static function () use ($db): void {
                llama_run_promotion_code_maintenance($db, 300);
            }
        );
        
        $runMaintenance(
            'shipment_email',
            static function () use ($db): void {
                shop_run_shipment_email_maintenance($db, 5);
            }
        );
        
        $runMaintenance(
            'shop_cleanup',
            static function () use ($db): void {
                require_once __DIR__ . '/shop-maintenance.php';
                shop_run_checkout_cleanup_maintenance($db, 50, 300);
            }
        );
        
        $runMaintenance(
            'scout_renewal',
            static function () use ($db): void {
                require_once __DIR__ . '/scout-maintenance.php';
                llama_run_scout_renewal_maintenance($db);
            }
        );
        
        
        $inventoryWorker = static function () use ($runMaintenance, $db): void {
            $runMaintenance(
            'recreation_inventory',
            static function () use ($db): void {
                require_once __DIR__ . '/recreation-refresh.php';
                foreach (llama_rec_refresh($db, PHP_SAPI === 'cli' ? 8 : 1) as $job=>$result) {
                    if (!is_int($result)) throw new RuntimeException($job.' '.$result);
                }
            }
            );
        };
        if (PHP_SAPI !== 'cli' && function_exists('fastcgi_finish_request')) {
            register_shutdown_function(static function () use ($inventoryWorker): void {
                if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
                fastcgi_finish_request();
                $inventoryWorker();
            });
        } else {
            $inventoryWorker();
        }

        return ['ran'=>true,'failed'=>$failed];
    } finally {
        try { $db->query("SELECT RELEASE_LOCK('llamascout_maintenance_dispatch')"); }
        catch (Throwable $e) { llama_log_caught_exception($e,'maintenance.dispatch_release'); }
    }
}
