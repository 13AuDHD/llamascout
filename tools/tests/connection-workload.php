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
workload_check(substr_count($runner,'$runMaintenance(')===11,'Eleven workers in one runner');
workload_check(str_contains($runner,"'recreation_inventory'"),'Recreation inventory dispatched by shared runner');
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
// Exercise by-reference forwarding through nested closures. A weak reference
// proves object destruction, not merely removal of the pool entry.
$connection = new WorkloadTestPDO();
$handles['database'] = $connection;
$old = WeakReference::create($connection);
$waits = 0;
$reconnects = 0;
$reconnect = static function() use (&$handles,&$reconnects): PDO {
    $reconnects++;
    return $handles['database'] = new WorkloadTestPDO();
};
$forward = static function(PDO &$db,callable $wait,callable $connect): mixed {
    $nested = static function() use (&$db,$wait,$connect): mixed {
        return llama_database_wait_without_idle_primary($db,$wait,$connect);
    };
    return $nested();
};
$result = $forward($connection,static function() use (&$handles,$old,&$waits): string {
    $waits++;
    workload_check(!isset($handles['database']) && $old->get() === null,'Old primary destroyed before network wait');
    return 'provider response';
},$reconnect);
workload_check($result==='provider response' && $connection===$handles['database'] && $waits===1 && $reconnects===1,'Fresh PDO returned to outer caller');
$old = WeakReference::create($connection);
try {
    $forward($connection,static function() use ($old,&$waits): never {
        $waits++;
        workload_check($old->get()===null,'Second pass releases its own connection');
        throw new RuntimeException('provider failure');
    },$reconnect);
    throw new LogicException('Expected provider failure');
} catch (RuntimeException $e) {
    workload_check($e->getMessage()==='provider failure','Provider error preserved');
}
workload_check($connection===$handles['database'] && $reconnects===2 && $waits===2,'Failure reacquires once without repeating wait');
$old = WeakReference::create($connection);
try {
    $forward($connection,static function() use (&$waits,$old): string {
        $waits++;
        workload_check($old->get()===null,'Released before reconnect failure');
        return 'charged response';
    },static function() use (&$reconnects): never {
        $reconnects++;
        throw new RuntimeException('database unavailable');
    });
    throw new LogicException('Expected reconnect failure');
} catch (RuntimeException $e) {
    workload_check($e->getMessage()==='database unavailable','Reconnect error preserved');
}
workload_check($connection===null && !isset($handles['database']) && $waits===3 && $reconnects===3,'Failed reconnect never reruns external wait');
$connection=new WorkloadTestPDO(true);
$handles['database']=$connection;
$old=WeakReference::create($connection);
$forward($connection,static function() use ($old,&$handles): void {
    workload_check($old->get()===$handles['database'],'Active primary transaction retained');
},$reconnect);
workload_check($connection===$handles['database'] && $reconnects===3,'No reconnect for active transaction');
$foreign=new WorkloadTestPDO();
$forward($foreign,static function() use ($foreign): void {
    workload_check(!$foreign->inTransaction(),'Unpooled caller connection retained');
},$reconnect);
workload_check($reconnects===3 && $handles['database']===$connection,'Foreign connection does not evict primary');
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
echo "PASS: maintenance dispatch, idle handle release and reconnect, connection failure state and banner cache.\n";
