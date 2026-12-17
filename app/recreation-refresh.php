<?php
declare(strict_types=1);
require_once __DIR__.'/recreation-inventory.php';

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

function llama_rec_download(string $facility, string $part, callable $fetch): array
{
    if (!preg_match('/^[1-9][0-9]*$/D',$facility)) throw new InvalidArgumentException('Invalid facility');
    if ($part === 'rates') {
        $root = "campgrounds/$facility";
        $info = $fetch($root)['campground'] ?? [];
        if ((string)($info['facility_id'] ?? '') !== $facility || empty($info['facility_time_zone'])) {
            throw new UnexpectedValueException('Missing campground or timezone');
        }
        $zone = new DateTimeZone($info['facility_time_zone']);
        $seasons = $fetch("$root/rates")['rates_list'] ?? null;
        if (!is_array($seasons)) throw new UnexpectedValueException('Missing season data');
        $sites = llama_rec_rates($facility,$fetch("$root/campsites")['campsites'] ?? [],$seasons);
        return ['zone'=>$zone->getName(),'sites'=>$sites];
    }
    if (!llama_rec_day($part.'-01T00:00:00Z')) throw new InvalidArgumentException('Invalid month');
    $start = rawurlencode($part.'-01T00:00:00.000Z');
    $response = $fetch("availability/campground/$facility/month?start_date=$start");
    return llama_rec_month($part,$response['campsites'] ?? []);
}

function llama_rec_refresh(PDO $db, int $limit=8, ?string $only=null): array
{
    if (!$db->query("SELECT GET_LOCK('llama_rec_inventory',0)")->fetchColumn()) return [];
    $result = [];
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS recreation_inventory (
            facility VARCHAR(32) NOT NULL, part VARCHAR(10) NOT NULL,
            updated BIGINT NOT NULL DEFAULT 0, due BIGINT NOT NULL DEFAULT 0,
            requested BIGINT NOT NULL DEFAULT 0, payload MEDIUMTEXT NULL,
            PRIMARY KEY (facility,part), KEY next_refresh (due)
        ) ENGINE=InnoDB");
        $now = time();
        $db->exec("DELETE FROM recreation_inventory WHERE part <> 'rates' AND requested < ".($now-86400));
        $db->exec("INSERT IGNORE INTO recreation_inventory(facility,part)
            SELECT DISTINCT f.source_external_id,'rates' FROM place_external_sources f
            WHERE f.source_provider='ridb' AND f.source_type='facility'
            AND f.source_external_id REGEXP '^[1-9][0-9]{0,18}$'
            AND EXISTS (SELECT 1 FROM place_campsites c WHERE c.place_id=f.place_id
                AND c.source_provider='ridb' AND c.is_active=1)");
        $jobs = $db->prepare("SELECT i.facility,i.part FROM recreation_inventory i
            WHERE due<=? AND (part='rates' OR requested>?)
            AND EXISTS (SELECT 1 FROM place_external_sources f WHERE f.source_provider='ridb'
                AND f.source_type='facility' AND f.source_external_id=i.facility)
            ".($only===null?'':' AND facility=?')."
            ORDER BY requested DESC,due,facility LIMIT ".max(1,min(20,$limit)));
        $jobs->execute($only===null?[$now,$now-3600]:[$now,$now-3600,$only]);
        $save = $db->prepare('UPDATE recreation_inventory SET updated=?,due=?,payload=? WHERE facility=? AND part=?');
        $retry = $db->prepare('UPDATE recreation_inventory SET due=? WHERE facility=? AND part=?');
        $started = microtime(true);
        foreach ($jobs->fetchAll(PDO::FETCH_ASSOC) as $job) {
            if (microtime(true)-$started>24) break;
            $f = (string)$job['facility'];
            $part = $job['part'];
            try {
                $data = llama_rec_download($f,$part,'llama_rec_fetch');
                $at = time();
                $save->execute([$at,$at+($part==='rates'?86400:600),json_encode($data,JSON_THROW_ON_ERROR),$f,$part]);
                $result["$f/$part"] = count($data['sites'] ?? $data);
            } catch (Throwable $e) {
                $retry->execute([time()+1800,$f,$part]);
                $result["$f/$part"] = 'Failed: '.$e->getMessage();
                if (in_array($e->getCode(),[401,403,429],true)) {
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
