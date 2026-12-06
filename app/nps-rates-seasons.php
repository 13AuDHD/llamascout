<?php
declare(strict_types=1);

require_once __DIR__ . '/admin-campsite-pricing.php';

/** Only explicit regular accommodation rates. Fee arrays may contain entrance,
 * discounts, per-person fees, electricity surcharges and incomplete prices.
 * Unknown or conflicting entries stay visible in Inspect, not published. */
function llama_nps_rate_candidate(array $fee): ?array
{
    $title=llama_nps_fill_text($fee['title'] ?? null) ?? '';
    $desc=llama_nps_fill_text($fee['description'] ?? null) ?? '';
    $cost=trim((string)($fee['cost'] ?? ''));
    if (!preg_match('/^\d+(?:\.\d{1,2})?$/D',$cost) || (float)$cost>999999.99) return null;
    $text=strtolower(trim(preg_replace('/\s+/u',' ',$title.' '.$desc) ?? ''));
    if (preg_match('/\b(?:discount|senior|access pass|entrance|reservation fee|booking|permit|additional|extra|deposit|tax|surcharge|holiday|weekend|weekday|seasonal|peak|off.peak|per person|per vehicle|minimum|maximum|starting at|from \$|up to|range|subject to|non.electric|electric|hookups?|hiker|biker|horse|equestrian|cabin|yurt|group|premium|standard plus)\b/i',$text)) return null;
    // No duration inference from a generic fee title or reservation URL.
    $units=[];
    foreach (['night'=>'night(?:ly|s)?','week'=>'week(?:ly|s)?','month'=>'month(?:ly|s)?'] as $unit=>$pattern) {
        if (preg_match('~\b(?:per|each)\s+'.$pattern.'\b|\b'.$unit.'ly\b|/\s*'.$unit.'\b~i',$text)) $units[]=$unit;
    }
    if (count($units)!==1) return null;
    // Multiple quoted amounts or a conflicting amount in descriptive text
    // make the record ambiguous even if its structured cost is valid.
    if (preg_match_all('/\$\s*(\d+(?:\.\d{1,2})?)/',$desc,$amounts)) {
        foreach ($amounts[1] as $amount) if ((float)$amount!==(float)$cost) return null;
    }
    $unit=$units[0];
    $clean=strtolower(trim(preg_replace('/\s+/u',' ',$title) ?? ''));
    // Fixed title vocabulary prevents a special Site rate becoming an
    // all-Sites rate. The duration may also be declared in description.
    $clean=trim(preg_replace('~(?:\s*[-:–]\s*|\s+)?(?:per\s+(?:night|week|month)|/\s*(?:night|week|month)|nightly|weekly|monthly)\b~iu',' ',$clean) ?? $clean);
    $clean=trim(preg_replace('/\s+/u',' ',$clean) ?? $clean,' -:');
    $type=match($clean) {
        'camping','camping fee','campground fee','campsite','campsite fee','all sites','all campsites','all sites fee','all campsites fee' => '',
        'rv','rv site','rv sites','rv campsite','rv campsite fee','rv camping','rv camping fee','rv site fee' => 'rv_site',
        'tent','tent site','tent sites','tent campsite','tent campsite fee','tent camping','tent camping fee','tent site fee' => 'tent_site',
        default => null,
    };
    if ($type===null) return null;
    if ($type==='' && preg_match('/\b(?:tent|rv|motorhome|trailer|walk.in|single|double|family)\b/i',$desc)) return null;
    if ($type==='rv_site' && preg_match('/\btent\b/i',$desc)) return null;
    if ($type==='tent_site' && preg_match('/\b(?:rv|motorhome|trailer)\b/i',$desc)) return null;
    // An explicit zero is not free camping unless the source says so.
    if ((float)$cost===0.0 && !preg_match('/\b(?:free|no charge|no fee)\b/i',$text)) return null;
    return ['name'=>$type==='rv_site'?'RV Sites':($type==='tent_site'?'Tent Sites':'Camping'),
        'match'=>$type===''?[]:['site_type'=>$type],'unit'=>$unit,'price'=>(float)$cost,
        'notes'=>$desc,'identity'=>($type ?: 'all').':'.$unit];
}

function llama_nps_rate_plan(array $raw): array
{
    $entries=[];$byIdentity=[];$held=false;
    foreach ((array)($raw['fees'] ?? []) as $fee) {
        if (!is_array($fee)) { $held=true;continue; }
        $candidate=llama_nps_rate_candidate($fee);
        $entries[]=['title'=>llama_nps_fill_text($fee['title'] ?? null) ?? 'Unnamed fee',
            'cost'=>llama_nps_fill_text($fee['cost'] ?? null) ?? '',
            'description'=>llama_nps_fill_text($fee['description'] ?? null) ?? '',
            'candidate'=>$candidate];
        if (!$candidate) { $held=true;continue; }
        $key=$candidate['identity'];
        if (isset($byIdentity[$key]) && $byIdentity[$key]['price']!==$candidate['price']) $held=true;
        $byIdentity[$key] ??= $candidate;
    }
    // A mixed all-Sites and category price for the same stay unit is ambiguous.
    foreach ($byIdentity as $key=>$row) {
        if ($row['match'] && isset($byIdentity['all:'.$row['unit']])) $held=true;
    }
    // Do not publish an incomplete subset as though it were the whole price
    // schedule. One ambiguous fee keeps this source schedule in review.
    return ['entries'=>$entries,'rows'=>$held?[]:array_values($byIdentity),'held'=>$held];
}

/** Preserve existing pricing including explicit profile, holiday and seasonal
 * rows, malformed documents, and legacy fees. Only fill an empty document. */
function llama_nps_rates_apply(PDO $db,int $placeId,int $actor,array $source,?array $mapped=null): int
{
    if (!$db->inTransaction() || $actor<1 || $placeId<1) throw new InvalidArgumentException('Authorized Place transaction required.');
    $plan=$mapped ?? llama_nps_rate_plan($source['raw']);
    if (!$plan['rows']) return 0;
    $doc=llama_pricing_document($db,['id'=>$placeId]);
    if ($doc!==llama_pricing_empty()) return 0;
    $q=$db->prepare('SELECT * FROM place_rules WHERE place_id=? FOR UPDATE');
    $q->execute([$placeId]);$existing=$q->fetch(PDO::FETCH_ASSOC) ?: [];
    // An explicit old flat fee or any existing raw document (even empty or
    // deliberately cleared) belongs to the administrator, not the importer.
    if (($existing['rate_cards_json'] ?? '')!=='' || ($existing['fee'] ?? null)!==null) return 0;
    $url=trim((string)($source['source_url'] ?? ''));
    if (!filter_var($url,FILTER_VALIDATE_URL) || strtolower((string)parse_url($url,PHP_URL_SCHEME))!=='https') return 0;
    $added=[];
    foreach ($plan['rows'] as $row) {
        $identity=$row['identity'];unset($row['identity']);
        $row['id']='nps-'.substr(hash('sha256',$source['record_id'].':'.$identity),0,32);
        $row['source_url']=$row['source_url'] ?? $url;
        // Cache ingestion is not independent current price verification.
        $row['verified_on']='';
        $doc['rows'][]=$row;
        $doc=llama_pricing_validate($doc);
        admin_cpr_insert_research_document($db,$placeId,$doc);
        $added[]=$row;
    }
    admin_users_audit($db,$actor,null,'nps.place_rates_applied','Imported explicit NPS accommodation rates.',
        ['place_id'=>$placeId,'provider'=>'nps','source_id'=>$source['record_id'],'source_hash'=>$source['source_hash'],
            'source_url'=>$url,'rates'=>$added,'evidence'=>$plan['entries']]);
    return count($added);
}

/** Only an explicit annual recurring open interval AND closure outside it
 * can define a whole Place schedule; weekly hours and temporary exceptions
 * are not seasonal dates. Uncertain schedules stay available for review. */
function llama_nps_season_candidate(array $raw): ?array
{
    $hours=$raw['operatingHours'] ?? null;
    if (!is_array($hours) || count($hours)!==1 || !is_array($hours[0] ?? null)) return null;
    $record=$hours[0];
    if (!empty($record['exceptions'])) return null;
    $desc=llama_nps_fill_text($record['description'] ?? null) ?? '';
    $text=trim(preg_replace('/\s+/u',' ',$desc) ?? '');
    $months='January|February|March|April|May|June|July|August|September|October|November|December';
    if (!preg_match('~^(?:the )?campground is open (?:annually |each year )?from ('.$months.') (\d{1,2}) through ('.$months.') (\d{1,2})(?: each year| annually)?[.;]\s*(?:the campground is )?closed (?:the rest of the year|otherwise)\.?$~iD',$text,$m)) return null;
    // Require explicit recurrence, not an undated one-off announcement.
    if (!preg_match('/\b(?:annually|each year)\b/i',$text)) return null;
    $monthNames=explode('|',$months);
    $month=static fn(string $name):int=>array_search(strtolower($name),array_map('strtolower',$monthNames),true)+1;
    $a=$month($m[1]);$b=$month($m[3]);$d1=(int)$m[2];$d2=(int)$m[4];
    if (!checkdate($a,$d1,2000) || !checkdate($b,$d2,2000)) return null;
    $start=sprintf('%02d-%02d',$a,$d1);$end=sprintf('%02d-%02d',$b,$d2);
    if ($start===$end || $start==='02-29' || $end==='02-29') return null;
    return ['name'=>'Operating season','start_mmdd'=>$start,'end_mmdd'=>$end,'is_recurring'=>1,
        'is_active'=>1,'is_default'=>0,'notes'=>$desc];
}

/** Create only a first verified schedule. Do not reinterpret existing seasons,
 * even archived ones, or override recorded year-round / closure facts. */
function llama_nps_season_apply(PDO $db,int $placeId,int $actor,array $source): int
{
    if (!$db->inTransaction() || $actor<1 || $placeId<1) throw new InvalidArgumentException('Authorized Place transaction required.');
    $season=llama_nps_season_candidate($source['raw']);
    if (!$season) return 0;
    $url=trim((string)($source['source_url'] ?? ''));
    if (!filter_var($url,FILTER_VALIDATE_URL) || strtolower((string)parse_url($url,PHP_URL_SCHEME))!=='https') return 0;
    if (llama_seasons_for_place($db,$placeId,true)) return 0;
    $current=llama_place_report_current_place_answers($db,$placeId);
    foreach (['place_open_year_round','seasonal_closure','season_begins','season_ends'] as $key)
        if (!empty($current[$key]['recorded'])) return 0;
    $season['source_url']=$url;
    $id=llama_season_save($db,$placeId,$actor,$season);
    admin_users_audit($db,$actor,null,'nps.place_season_applied','Imported explicitly recurring NPS operating season.',
        ['place_id'=>$placeId,'season_id'=>$id,'source_id'=>$source['record_id'],'source_hash'=>$source['source_hash'],'source_url'=>$url,'season'=>$season]);
    return 1;
}
