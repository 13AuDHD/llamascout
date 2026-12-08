<?php
declare(strict_types=1);

/** Temporary read-only Arizona public booking-data diagnostic. No persistence.
 * Endpoint evidence: https://camply.rocks/docs/specs/20261114-141003-campground-enrichment/provider-matrix.html
 * and https://juftin.com/camply/reference/providers/usedirect/usedirect/
 */
function llama_az_probe_id(mixed $value): int
{
    if ((!is_string($value) && !is_int($value)) || !preg_match('/^[1-9][0-9]{0,8}$/D', (string)$value)) {
        throw new InvalidArgumentException('Enter a positive provider ID.');
    }
    return (int)$value;
}

function llama_az_probe_request(string $action, mixed $park = null, mixed $facility = null, ?string $date = null): array
{
    $root = 'https://azrdr.usedirect.com/azrdr/rdr/';
    $body = null;
    $method = 'GET';
    switch ($action) {
        case 'parks': $url = $root.'fd/places'; break;
        case 'facilities': $url = $root.'fd/facilities'; break;
        case 'filters': $url = $root.'search/filters'; break;
        case 'details':
            $url = $root.'fd/placeinfo/additional-place-info/'.llama_az_probe_id($park); break;
        case 'park_search':
        case 'units':
            $today = new DateTimeImmutable('today', new DateTimeZone('America/Phoenix'));
            $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date ?? '', new DateTimeZone('America/Phoenix'));
            if (!$day || $day->format('Y-m-d') !== $date || $day < $today || $day > $today->modify('+180 days')) {
                throw new InvalidArgumentException('Choose a sample date from today through 180 days ahead.');
            }
            $method = 'POST';
            if ($action === 'units') {
                $url = $root.'search/grid';
                $body = ['FacilityId'=>llama_az_probe_id($facility), 'StartDate'=>$day->format('m-d-Y'),
                    'EndDate'=>$day->modify('+1 day')->format('m-d-Y'), 'WebOnly'=>false,
                    'InSeasonOnly'=>false, 'AvailableUnitsOnly'=>false, 'UnitSort'=>'orderby'];
            } else {
                $url = $root.'search/place';
                $body = ['PlaceId'=>llama_az_probe_id($park), 'StartDate'=>$day->format('m-d-Y'),
                    'Nights'=>1, 'CustomerId'=>0, 'NearbyLimit'=>0, 'isSearchAllParks'=>false];
            }
            break;
        case 'park_photo':
        case 'facility_photo':
            $kind = $action === 'park_photo' ? 'Place' : 'Facility';
            $id = llama_az_probe_id($action === 'park_photo' ? $park : $facility);
            $url = 'https://azstateparks.com/reserve/images/Arizona/ParkImages/'.$kind.'/'.$id.'.jpg';
            $method = 'HEAD';
            break;
        default: throw new InvalidArgumentException('Unknown diagnostic action.');
    }
    return ['url'=>$url,'method'=>$method,'body'=>$body];
}

/** One bounded request, no redirect following, cookies, retry, or credentials. */
function llama_az_probe_fetch(array $request): array
{
    if (!function_exists('curl_init')) throw new RuntimeException('PHP cURL is not available.');
    $buffer = '';
    $limit = 2 * 1024 * 1024;
    $tooLarge = false;
    $ch = curl_init($request['url']);
    curl_setopt_array($ch, [
        CURLOPT_FOLLOWLOCATION=>false, CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_CONNECTTIMEOUT=>4, CURLOPT_TIMEOUT=>10,
        CURLOPT_USERAGENT=>'LlamaScout/1.0 read-only source diagnostic',
        CURLOPT_HTTPHEADER=>['Accept: application/json, image/jpeg','Content-Type: application/json'],
        CURLOPT_WRITEFUNCTION=>static function ($handle, string $chunk) use (&$buffer,&$tooLarge,$limit): int {
            if (strlen($buffer)+strlen($chunk)>$limit) { $tooLarge=true; return 0; }
            $buffer.=$chunk; return strlen($chunk);
        },
    ]);
    if ($request['method']==='HEAD') curl_setopt($ch,CURLOPT_NOBODY,true);
    if ($request['method']==='POST') {
        curl_setopt($ch,CURLOPT_POST,true);
        curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($request['body'],JSON_THROW_ON_ERROR));
    }
    $ok=curl_exec($ch);
    $status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
    $type=(string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE);
    $seconds=(float)curl_getinfo($ch,CURLINFO_TOTAL_TIME);
    $error=curl_error($ch);
    curl_close($ch);
    $out=['status'=>$status,'content_type'=>$type,'seconds'=>$seconds,'bytes'=>strlen($buffer),'data'=>null,'error'=>''];
    if ($tooLarge) $out['error']='Response exceeded the 2 MiB diagnostic limit.';
    elseif ($ok===false) $out['error']='Transport error: '.$error;
    elseif ($status<200 || $status>=300) $out['error']='Upstream returned HTTP '.$status.'. No retry or redirect attempted.';
    elseif ($request['method']!=='HEAD') {
        try {
            $data=json_decode($buffer,true,64,JSON_THROW_ON_ERROR);
            if (!is_array($data)) throw new RuntimeException('Unexpected JSON shape.');
            $out['data']=$data;
        } catch (Throwable $e) { $out['error']='Response is not a supported JSON object or array.'; }
    }
    return $out;
}

/** Remove booking transactions and internal/user identifiers from diagnostic output. */
function llama_az_probe_clean(array $data): array
{
    $out=[];
    foreach ($data as $key=>$value) {
        if (is_string($key) && preg_match('/reservationid|customer|userid|rowguid|password|token|session|cookie|lock|slices|availablecount|availability|payment|creditcard|email/i',$key)) continue;
        $out[$key]=is_array($value)?llama_az_probe_clean($value):$value;
    }
    return $out;
}

/** Only return matching source records, never assume one facility equals one loop. */
function llama_az_probe_rows(array $data,string $action,string $query,int $park): array
{
    if ($action==='parks' || $action==='facilities') {
        if (!array_is_list($data)) throw new RuntimeException('Unexpected catalog shape; no records interpreted.');
        $rows=[];
        foreach ($data as $row) {
            if (!is_array($row)) continue;
            if ($action==='parks' && isset($row['PlaceId'],$row['Name']) && is_string($row['Name'])
                && stripos($row['Name'],$query)!==false) $rows[]=llama_az_probe_clean($row);
            if ($action==='facilities' && (string)($row['PlaceId']??'')===(string)$park
                && isset($row['FacilityId'])) $rows[]=llama_az_probe_clean($row);
        }
        return $rows;
    }
    if ($action==='units') {
        $units=$data['Facility']['Units']??null;
        if (!is_array($units)) throw new RuntimeException('No recognized Facility.Units collection; completeness unknown.');
        $rows=[];
        foreach ($units as $unit) {
            if (!is_array($unit)) continue;
            // Never examine availability slices or use availability as inventory filtering.
            $rows[]=llama_az_probe_clean($unit);
        }
        return $rows;
    }
    return [llama_az_probe_clean($data)];
}
