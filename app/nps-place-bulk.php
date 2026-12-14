<?php
declare(strict_types=1);
require_once __DIR__.'/nps-place-import.php';

/** The queue contains at most one page of explicit selections; only a single
 * campground can be processed in an HTTP request. No cron or worker required. */
function llama_nps_bulk_new(array $selection,int $actor): array
{
    if ($actor<1 || !$selection || count($selection)>30) throw new InvalidArgumentException('Select 1 to 30 campgrounds.');
    $items=[];$seen=[];
    foreach ($selection as $value) {
        $row=is_string($value)?json_decode($value,true):null;
        if (!is_array($row) || count($row)!==4 || !array_is_list($row)
            || count(array_filter($row,'is_string'))!==4) throw new InvalidArgumentException('Invalid campground selection.');
        [$park,$id,$hash,$name]=$row;
        if (!preg_match('/^[a-z]{4}$/D',$park) || $id==='' || strlen($id)>128
            || preg_match('/[\x00-\x1f\x7f]/',$id) || str_starts_with($id,'unidentified-')
            || !preg_match('/^[a-f0-9]{64}$/D',$hash)) throw new InvalidArgumentException('Invalid source identity.');
        if (isset($seen[$id])) continue;
        $seen[$id]=true;
        $items[]=['park'=>$park,'id'=>$id,'hash'=>$hash,'name'=>mb_substr($name,0,255),'status'=>'pending','message'=>'','place_id'=>null];
    }
    return ['token'=>bin2hex(random_bytes(16)),'actor'=>$actor,'next'=>0,'last_step'=>0,'items'=>$items];
}

/** MariaDB statement and InnoDB lock budgets apply only to this one step,
 * then restore the original connection settings. No unbounded retries.
 * These are per-statement limits, not a hard total PHP wall-clock deadline. */
function llama_nps_bulk_with_budget(PDO $cache,PDO $db,callable $work): mixed
{
    $saved=[];
    try {
        foreach ($cache===$db?[$db]:[$cache,$db] as $connection) {
            $old=$connection->query('SELECT @@SESSION.max_statement_time AS seconds, @@SESSION.innodb_lock_wait_timeout AS lock_seconds')->fetch(PDO::FETCH_ASSOC);
            $saved[]=[$connection,(float)$old['seconds'],(int)$old['lock_seconds']];
            $connection->exec('SET SESSION max_statement_time=2');
            $connection->exec('SET SESSION innodb_lock_wait_timeout=2');
        }
        return $work();
    } finally {
        foreach ($saved as [$connection,$seconds,$lockSeconds]) {
            $connection->exec('SET SESSION max_statement_time='.number_format($seconds,6,'.',''));
            $connection->exec('SET SESSION innodb_lock_wait_timeout='.$lockSeconds);
        }
    }
}

/** No human review is bypassed: any potential duplicate, stale source,
 * confirmed RIDB pairing or already linked record is not created in bulk. */
function llama_nps_bulk_process(PDO $cache,PDO $db,array $item,int $actor): array
{
    return llama_nps_bulk_with_budget($cache,$db,static function() use($cache,$db,$item,$actor):array {
        $plan=llama_nps_import_plan($cache,$db,$item['park'],$item['id'],false);
        if (!hash_equals($item['hash'],$plan['source']['source_hash'])) return ['status'=>'review','message'=>'Source changed; inspect again.','place_id'=>null];
        if ($plan['linked']) return ['status'=>'existing','message'=>'Already linked; unchanged.','place_id'=>(int)$plan['linked']['id']];
        if ($plan['blockers']) return ['status'=>'review','message'=>implode(' ',$plan['blockers']),'place_id'=>null];
        if ($plan['candidates']) return ['status'=>'review','message'=>'Possible existing Place; inspect and match.','place_id'=>null];
        $r=llama_nps_import_create($cache,$db,$item['park'],$item['id'],$actor,$plan['signature'],true,true);
        return ['status'=>$r['created']?'created':'existing','message'=>$r['created']?
            (int)$r['answers_added'].' answers, '.(int)$r['photos_added'].' photos, '.(int)$r['rates_added'].' rates, '.(int)$r['resources_added'].' Resources. '.(int)$r['resources_held'].' Resources held for review. '.llama_osm_boundary_message($r['osm_boundary']??[]):'Already linked; unchanged.',
            'place_id'=>(int)$r['place_id']];
    });
}

/** Expected cursor rejects replayed or competing tab requests. Session lock
 * serializes these small steps; publication has a separate database lock. */
function llama_nps_bulk_step(PDO $cache,PDO $db,array &$job,int $actor,string $token,int $expected): array
{
    if ($actor<1 || ($job['actor']??null)!==$actor || !hash_equals($job['token']??'',$token)
        || ($job['next']??-1)!==$expected) throw new InvalidArgumentException('Batch changed. Reload before resuming.');
    if ($expected>=count($job['items'])) return $job;
    if (microtime(true)-(float)$job['last_step']<2) throw new RuntimeException('Allow at least two seconds between campground requests.');
    $item=$job['items'][$expected];
    try {
        $result=llama_nps_bulk_process($cache,$db,$item,$actor);
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        if (function_exists('llama_log_caught_exception')) llama_log_caught_exception($e,'admin.nps.bulk-place-import',
            ['park_code'=>$item['park'],'nps_record_id'=>$item['id']]);
        $result=['status'=>'error','message'=>'Import stopped for this campground. Inspect it or check Admin Error Log.','place_id'=>null];
    }
    $job['items'][$expected]=array_replace($item,$result);
    $job['next']=$expected+1;
    $job['last_step']=microtime(true);
    return $job;
}
