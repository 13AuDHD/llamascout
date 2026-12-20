<?php
declare(strict_types=1);
require_once __DIR__.'/recreation-inventory.php';
require_once __DIR__.'/recreation-setup.php';
require_once __DIR__.'/recreation-answers.php';

function llama_rec_fetch(string $path): array
{
    $ch = curl_init('https://www.recreation.gov/api/camps/'.$path);
    $body = '';
    curl_setopt_array($ch, [
        CURLOPT_CONNECTTIMEOUT=>PHP_SAPI === 'cli' ? 6 : 2, CURLOPT_TIMEOUT=>PHP_SAPI === 'cli' ? 20 : 5, CURLOPT_ENCODING=>'',
        CURLOPT_USERAGENT=>'LlamaScout/1.0 (+https://llamascout.com)',
        CURLOPT_HTTPHEADER=>['Accept: application/json'],
        CURLOPT_WRITEFUNCTION=>static function ($handle,string $block) use (&$body): int {
            if (strlen($body)+strlen($block)>16777216) return 0;
            $body.=$block;
            return strlen($block);
        },
    ]);
    $ok = curl_exec($ch);
    $status = curl_getinfo($ch,CURLINFO_HTTP_CODE);
    if (!$ok || $status !== 200) throw new RuntimeException("Recreation.gov HTTP $status ".curl_error($ch), $status);
    return json_decode($body,true,512,JSON_THROW_ON_ERROR);
}

// Some valid Recreation.gov records omit the timezone. Use the published
// state only where it identifies a single civil timezone; never assume the
// server timezone (or guess for states such as Florida or Arizona).
function llama_rec_facility_zone(array $info): DateTimeZone
{
    $zone = trim((string)($info['facility_time_zone'] ?? ''));
    if ($zone !== '') return new DateTimeZone($zone);

    $state = strtoupper(trim((string)($info['state'] ?? '')));
    $states = [
        'America/New_York'=>['CT','CONNECTICUT','DE','DELAWARE','DC','DISTRICT OF COLUMBIA',
            'GA','GEORGIA','ME','MAINE','MD','MARYLAND','MA','MASSACHUSETTS','NH','NEW HAMPSHIRE',
            'NJ','NEW JERSEY','NY','NEW YORK','NC','NORTH CAROLINA','OH','OHIO','PA','PENNSYLVANIA',
            'RI','RHODE ISLAND','SC','SOUTH CAROLINA','VT','VERMONT','VA','VIRGINIA','WV','WEST VIRGINIA'],
        'America/Chicago'=>['AL','ALABAMA','AR','ARKANSAS','IL','ILLINOIS','IA','IOWA',
            'LA','LOUISIANA','MN','MINNESOTA','MS','MISSISSIPPI','MO','MISSOURI','OK','OKLAHOMA','WI','WISCONSIN'],
        'America/Denver'=>['CO','COLORADO','MT','MONTANA','NM','NEW MEXICO','UT','UTAH','WY','WYOMING'],
        'America/Los_Angeles'=>['CA','CALIFORNIA','WA','WASHINGTON'],
        'Pacific/Honolulu'=>['HI','HAWAII'],
    ];
    foreach ($states as $name=>$members) {
        if (in_array($state,$members,true)) return new DateTimeZone($name);
    }
    throw new UnexpectedValueException('Missing campground timezone; state does not identify a single timezone');
}

function llama_rec_download(string $facility, string $part, callable $fetch, ?callable $linkedState=null): array
{
    if (!preg_match('/^[1-9][0-9]*$/D',$facility)) throw new InvalidArgumentException('Invalid facility');
    if ($part === 'rates') {
        $root = "campgrounds/$facility";
        $info = $fetch($root)['campground'] ?? [];
        if ((string)($info['facility_id'] ?? '') !== $facility) {
            throw new UnexpectedValueException('Missing or mismatched campground');
        }
        if ($linkedState !== null
            && trim((string)($info['facility_time_zone'] ?? '')) === ''
            && trim((string)($info['state'] ?? '')) === '') {
            $info['state'] = $linkedState();
        }
        $zone = llama_rec_facility_zone($info);
        $seasons = $fetch("$root/rates")['rates_list'] ?? null;
        if (!is_array($seasons)) throw new UnexpectedValueException('Missing season data');
        $roster=$fetch("$root/campsites")['campsites'] ?? [];
        $sites = llama_rec_rates($facility,$roster,$seasons);
        return ['zone'=>$zone->getName(),'sites'=>$sites,'periods'=>llama_rec_periods($facility,$seasons),
            'answers'=>llama_rec_answer_source($info,$roster,$sites)];
    }
    if (!llama_rec_day($part.'-01T00:00:00Z')) throw new InvalidArgumentException('Invalid month');
    $start = rawurlencode($part.'-01T00:00:00.000Z');
    $response = $fetch("availability/campground/$facility/month?start_date=$start");
    return llama_rec_month($part,$response['campsites'] ?? []);
}

function llama_rec_require_autocommit(PDO $db): void
{
    if ($db->inTransaction()) throw new LogicException('Run inventory after import commits.');
}

/** Explicit schema setup for installers and tests, not runtime workers. */
function llama_rec_storage(PDO $db): void
{
    llama_rec_require_autocommit($db);
    $db->exec("CREATE TABLE IF NOT EXISTS recreation_inventory (
            facility VARCHAR(32) NOT NULL, part VARCHAR(10) NOT NULL,
            updated BIGINT NOT NULL DEFAULT 0, due BIGINT NOT NULL DEFAULT 0,
            requested BIGINT NOT NULL DEFAULT 0, payload MEDIUMTEXT NULL,
            PRIMARY KEY (facility,part), KEY next_refresh (due)
        ) ENGINE=InnoDB");
}

// Persist the Admin request before returning the import page. Dashboard
// maintenance can finish it even if the browser closes before the POST.
function llama_rec_enqueue(PDO $db, string $facility, int $actor): bool
{
    if ($actor<1 || !preg_match('/^[1-9][0-9]{0,18}$/D',$facility)) return false;
    $q=$db->prepare("SELECT DISTINCT f.place_id FROM place_external_sources f
        WHERE f.source_provider='ridb' AND f.source_type='facility' AND f.source_external_id=?
        AND EXISTS (SELECT 1 FROM place_campsites c WHERE c.place_id=f.place_id
            AND c.source_provider='ridb' AND c.is_active=1) LIMIT 2");
    $q->execute([$facility]);
    $matches=$q->fetchAll(PDO::FETCH_COLUMN);
    $place=count($matches)===1 ? (int)$matches[0] : 0;
    if (!$place) return false;
    llama_rec_require_autocommit($db);
    $q=$db->prepare("INSERT INTO recreation_inventory(facility,part,requested,payload,due)
        VALUES(?,'setup',?,?,0)
        ON DUPLICATE KEY UPDATE requested=VALUES(requested),payload=VALUES(payload),due=VALUES(due)");
    $q->execute([$facility,time(),json_encode(compact('place','actor')+['token'=>bin2hex(random_bytes(8))],JSON_THROW_ON_ERROR)]);
    return true;
}

// Admin-only catch-up for Places imported before automatic setup existed.
// Queue one row per unambiguous linked facility. Never create Places or
// rerun RIDB, and do not reset a pending job's retry/backoff.
function llama_rec_enqueue_linked(PDO $db,int $actor): int
{
    if ($actor<1) throw new InvalidArgumentException('Admin required');
    llama_rec_require_autocommit($db);
    $q=$db->prepare("INSERT INTO recreation_inventory(facility,part,requested,payload,due)
        SELECT f.source_external_id,'setup',?,JSON_OBJECT('place',CAST(MIN(f.place_id) AS UNSIGNED),
            'actor',CAST(? AS UNSIGNED),'token',?),0
        FROM place_external_sources f
        WHERE f.source_provider='ridb' AND f.source_type='facility'
            AND f.source_external_id REGEXP '^[1-9][0-9]{0,18}$'
            AND EXISTS (SELECT 1 FROM place_campsites c WHERE c.place_id=f.place_id
                AND c.source_provider='ridb' AND c.is_active=1)
        GROUP BY f.source_external_id HAVING COUNT(DISTINCT f.place_id)=1
        ON DUPLICATE KEY UPDATE due=recreation_inventory.due");
    $q->execute([time(),$actor,bin2hex(random_bytes(8))]);
    return $q->rowCount();
}

function llama_rec_cache(PDO $db,string $f,string $part,array $data): void
{
    $now=time();
    $db->prepare("INSERT INTO recreation_inventory(facility,part,updated,due,payload,requested)
        VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE updated=VALUES(updated),due=VALUES(due),
        payload=VALUES(payload)")
        ->execute([$f,$part,$now,$now+($part==='rates'?86400:600),json_encode($data,JSON_THROW_ON_ERROR),$part==='rates'?0:$now]);
}

function llama_rec_refresh(PDO $db, int $limit=8, ?string $only=null, ?array &$receipt=null,
    ?callable $fetch=null, bool $setupOnly=false): array
{
    if (!$db->query("SELECT GET_LOCK('llama_rec_inventory',0)")->fetchColumn()) return [];
    $fetch ??= 'llama_rec_fetch';
    $result = [];
    try {
        llama_rec_require_autocommit($db);
        $now = time();
        $db->exec("DELETE FROM recreation_inventory WHERE part NOT IN ('rates','setup','pause') AND requested < ".($now-86400));
        if ((int)$db->query("SELECT due FROM recreation_inventory WHERE facility='0' AND part='pause'")->fetchColumn()>$now) return [];
        if ($only===null && !$setupOnly) $db->exec("INSERT IGNORE INTO recreation_inventory(facility,part)
            SELECT DISTINCT f.source_external_id,'rates' FROM place_external_sources f
            WHERE f.source_provider='ridb' AND f.source_type='facility'
            AND f.source_external_id REGEXP '^[1-9][0-9]{0,18}$'
            AND EXISTS (SELECT 1 FROM place_campsites c WHERE c.place_id=f.place_id
                AND c.source_provider='ridb' AND c.is_active=1)");
        $jobs = $db->prepare("SELECT i.facility,i.part,IF(i.part IN ('setup','rates'),i.payload,NULL) AS setup_data FROM recreation_inventory i
            WHERE due<=? AND (part IN ('rates','setup') OR requested>?)
            AND EXISTS (SELECT 1 FROM place_external_sources f WHERE f.source_provider='ridb'
                AND f.source_type='facility' AND f.source_external_id=i.facility)
            ".($only===null?'':' AND facility=?')."
            ".($setupOnly?" AND part='setup'":"")." ORDER BY (part='setup') DESC,(requested>0) DESC,due,requested,facility LIMIT ".max(1,min(20,$limit)));
        $jobs->execute($only===null?[$now,$now-3600]:[$now,$now-3600,$only]);
        $retry = $db->prepare('UPDATE recreation_inventory SET due=? WHERE facility=? AND part=?');
        $started = microtime(true);
        $handled=[];
        foreach ($jobs->fetchAll(PDO::FETCH_ASSOC) as $job) {
            if (microtime(true)-$started>24) break;
            $f = (string)$job['facility'];
            $part = $job['part'];
            if (isset($handled[$f][$part])) continue;
            try {
                if ($part==='setup' || $part==='rates') {
                    if ($part==='setup') $handled[$f]['rates']=true;
                    $previous=json_decode($job['setup_data']??'{}',true,64,JSON_THROW_ON_ERROR);
                    $request=$part==='setup' ? $previous : ($previous['sync']??null);
                    $data=llama_rec_download($f,'rates',$fetch,static function () use ($db,$f): string {
                        // An exact, unique RIDB link can supply the state missing from the provider.
                        $linked=$db->prepare("SELECT DISTINCT p.id,p.state FROM place_external_sources s
                            JOIN places p ON p.id=s.place_id
                            WHERE s.source_provider='ridb' AND s.source_type='facility'
                            AND s.source_external_id=? LIMIT 2");
                        $linked->execute([$f]);
                        $states=$linked->fetchAll(PDO::FETCH_COLUMN,1);
                        return count($states)===1 ? (string)$states[0] : '';
                    });
                    $today=(new DateTimeImmutable('now',new DateTimeZone($data['zone'])))->format('Y-m-d');
                    $month=substr($today,0,7);
                    if ($request) {
                        // Remember the original authorized sync on this facility's private cache.
                        // Cache-only browsing never authorizes writes to Seasons or Rates.
                        $data['sync']=$request;
                        $fingerprint=hash('sha256',json_encode([$data,substr($today,0,4)],JSON_THROW_ON_ERROR));
                        if ($part==='setup' || ($previous['applied']??'')!==$fingerprint) {
                            $receipt=llama_rec_apply($db,(int)$request['place'],(int)$request['actor'],$f,$data,$today);
                            if ($receipt['matched'] && !$receipt['invalid']) $data['applied']=$fingerprint;
                            if ($part==='setup' && $receipt['matched']) {
                                try {
                                    $receipt['answers']=llama_rec_fill_answers($db,(int)$request['place'],$f,$data['answers']);
                                } catch (Throwable $e) {
                                    $receipt['answer_error']=true;
                                    if (function_exists('llama_log_caught_exception')) llama_log_caught_exception($e,'recreation.answers');
                                }
                            }
                        } else $data['applied']=$fingerprint;
                    }
                    llama_rec_cache($db,$f,'rates',$data);
                    if ($part==='rates') {
                        $result["$f/rates"]=count($data['sites']);
                        continue;
                    }
                    $queue=$db->prepare("INSERT INTO recreation_inventory(facility,part,requested) VALUES(?,?,?)
                        ON DUPLICATE KEY UPDATE requested=VALUES(requested)");
                    $queue->execute([$f,$month,time()]);
                    // During the off-season the current calendar can be empty.
                    // Prime the first upcoming operating month via maintenance.
                    foreach ($data['periods'] as $p) {
                        if (!$p['name'] || $p['name']==='Closed' || $p['end']<$today) continue;
                        $opening=substr($p['start'],0,7);
                        if ($opening>$month && $opening<=(new DateTimeImmutable($month.'-01'))->modify('+12 months')->format('Y-m'))
                            $queue->execute([$f,$opening,time()]);
                        break;
                    }
                    $db->prepare("DELETE FROM recreation_inventory WHERE facility=? AND part='setup' AND payload=?")
                        ->execute([$f,$job['setup_data']]);
                    $result["$f/setup"]=$receipt['prices'];
                    $part=$month;
                    $handled[$f][$part]=true;
                }
                $data = llama_rec_download($f,$part,$fetch);
                llama_rec_cache($db,$f,$part,$data);
                $result["$f/$part"] = count($data['sites'] ?? $data);
                if ($receipt!==null && $part!=='rates') $receipt['calendar']=count($data);
            } catch (Throwable $e) {
                if (function_exists('llama_log_caught_exception')) llama_log_caught_exception($e,'recreation.refresh',['facility'=>$f,'part'=>$part]);
                $retry->execute([time()+1800,$f,$part]);
                $result["$f/$part"] = 'Failed: '.$e->getMessage();
                if (in_array($e->getCode(),[401,403,429],true)) {
                    $db->prepare("INSERT INTO recreation_inventory(facility,part,due) VALUES('0','pause',?)
                        ON DUPLICATE KEY UPDATE due=VALUES(due)")->execute([time()+1800]);
                    $db->exec('UPDATE recreation_inventory SET due=GREATEST(due,'.(time()+1800).')');
                    break;
                }
            }
        }
    } finally {
        $db->query("SELECT RELEASE_LOCK('llama_rec_inventory')");
    }
    return $result;
}
