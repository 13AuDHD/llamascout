<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/app/ridb-refresh-worker.php';

function expect(bool $ok,string $message): void {if(!$ok) throw new RuntimeException($message);}
$now=strtotime('2026-12-27T21:05:00Z');
$active=['id'=>5,'status'=>'running','baseline_count'=>1000];
$catalog=['next_offset'=>500,'total_seen'=>500,'updated_at'=>'2026-12-27 21:04:55'];
$queued=llama_ridb_refresh_describe($active,$catalog,null,false,$now);
expect($queued['state']==='queued'&&$queued['seen']===500,'Queued shows saved progress.');
$worker=['run_id'=>5,'state'=>'working','at'=>'2026-12-27T21:04:50Z','message'=>'Checking'];
expect(llama_ridb_refresh_describe($active,$catalog,$worker,false,$now)['state']==='working','Fresh server worker reported.');
expect(llama_ridb_refresh_describe($active,$catalog,$worker,true,$now)['state']==='pausing','Pause lets active page finish.');
$worker['at']='2026-12-27T20:58:00Z';
expect(llama_ridb_refresh_describe($active,$catalog,$worker,false,$now)['state']==='queued','Stale heartbeat must not show working.');
expect(llama_ridb_refresh_describe($active,$catalog,$worker,true,$now)['state']==='paused','Pause preserves run.');
$worker['state']='blocked';$worker['message']='API failed';
expect(llama_ridb_refresh_describe($active,$catalog,$worker,true,$now)['state']==='blocked','Failure is visible.');
$complete=['id'=>5,'status'=>'complete','seen_count'=>1069,'new_count'=>69];
expect(llama_ridb_refresh_describe($complete,$catalog,$worker,false,$now)['new']===69,'Completed audit retains new count.');
$admin=file_get_contents(dirname(__DIR__,2).'/admin/ridb.php');
$poll=file_get_contents(dirname(__DIR__,2).'/js/admin/ridb-refresh-monitor.js');
expect(!str_contains($admin,'value="facility_refresh_tick"'),'No browser refresh worker.');
expect(!str_contains($admin,'llama_ridb_refresh_batch('),'Admin must not run the catalog batch.');
expect(strpos($admin,'id="ridb-facility-refresh"')<strpos($admin,'id="ridb-maintenance"'),'Refresh is no longer buried.');
expect(str_contains($poll,"fetch('/api/ridb-refresh-status.php'"),'Status polls use read-only endpoint.');
[$where,$params]=llama_ridb_refresh_change_filters(5,'changed','Campground');
expect($params===[5,'changed','%Campground%','%Campground%'] && count($where)===3,'Feed count and page share matching filters.');
[$where,$params]=llama_ridb_refresh_change_filters(5,'unknown','');
expect($params===[5] && count($where)===1,'Unknown feed filter does not narrow results.');
foreach (['facilities','sync','feed','maintenance'] as $tab) {
    expect(str_contains($admin,"\$ridbTab === '".$tab."'"),'Dedicated view for '.$tab.'.');
}
expect(str_contains($admin,'llama_ridb_refresh_change_page(')&&str_contains($admin,'source_page'),'Feed changes have numbered paging.');
echo "PASS: queued, active, paused, blocked, stale and completed refresh states; passive monitor.\n";
