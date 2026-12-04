<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/app/database.php';
require_once dirname(__DIR__,2).'/app/cell-coverage-banner.php';
require_once dirname(__DIR__,2).'/app/maintenance-runner.php';
require_once dirname(__DIR__,2).'/app/error-logging.php';
function workload_check(bool $okay,string $message): void {
    if (!$okay) throw new RuntimeException($message);
}
workload_check(llama_maintenance_runner_mode([])==='dashboard','Dashboard default');
workload_check(llama_maintenance_runner_mode(['maintenance_runner'=>'cron'])==='cron','Cron switch');
$root=dirname(__DIR__,2);
$runner=file_get_contents($root.'/app/maintenance-runner.php');
workload_check(substr_count($runner,'$runMaintenance(')===10,'Ten workers in one runner');
workload_check(!str_contains(file_get_contents($root.'/app/bootstrap.php'),'llama_run_maintenance_workers('),'No opportunistic work in bootstrap');
$dashboard=file_get_contents($root.'/admin/index.php');
workload_check(str_contains($dashboard,'llama_run_maintenance_workers('),'Dashboard dispatch');
class WorkloadTestPDO extends PDO {
    public function __construct(private bool $transaction=false) {}
    public function inTransaction(): bool { return $this->transaction; }
}
$handles =& llama_database_handles();
$primary=new WorkloadTestPDO();
$active=new WorkloadTestPDO(true);
$handles=['database'=>$primary,'reference_database'=>$active,'cell_database'=>new WorkloadTestPDO(),'ridb_database'=>new WorkloadTestPDO()];
llama_database_release_idle_secondaries();
workload_check($handles===['database'=>$primary,'reference_database'=>$active],'Only idle secondaries released');
$handles=[];
$path=sys_get_temp_dir().'/llama-banner-test-'.bin2hex(random_bytes(8)).'.json';
try {
    workload_check(llama_cell_banner_cache_read($path,100)===null,'Missing cache');
    llama_cell_banner_cache_write($path,false,100);
    workload_check(llama_cell_banner_cache_read($path,101)===false,'Disabled flag cached');
    llama_cell_banner_cache_write($path,true,100);
    workload_check(llama_cell_banner_cache_read($path,159)===true,'Enabled flag cached');
    workload_check(llama_cell_banner_cache_read($path,160)===null,'Expired cache');
    workload_check(llama_cell_banner_cache_read($path,160,300)===true,'Bounded stale fallback');
    file_put_contents($path,'invalid');
    workload_check(llama_cell_banner_cache_read($path,100)===null,'Invalid cache rejected');
} finally { if (is_file($path)) unlink($path); }
llama_database_primary_connection_failed(true);
workload_check(llama_database_primary_connection_failed(),'Primary failure flag');
llama_database_primary_connection_failed(false);
workload_check(!llama_database_primary_connection_failed(),'Primary recovery flag');
echo "PASS: maintenance dispatch, idle handle release, connection failure state and banner cache.\n";
