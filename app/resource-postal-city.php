<?php
declare(strict_types=1);

/** Local US postal reference only. No provider requests or nearest-town guesses. */
function llama_postal_state_code(string $value): string {
    static $states = [
        'AL'=>'Alabama','AK'=>'Alaska','AZ'=>'Arizona','AR'=>'Arkansas','CA'=>'California','CO'=>'Colorado',
        'CT'=>'Connecticut','DE'=>'Delaware','DC'=>'District of Columbia','FL'=>'Florida','GA'=>'Georgia',
        'HI'=>'Hawaii','ID'=>'Idaho','IL'=>'Illinois','IN'=>'Indiana','IA'=>'Iowa','KS'=>'Kansas','KY'=>'Kentucky',
        'LA'=>'Louisiana','ME'=>'Maine','MD'=>'Maryland','MA'=>'Massachusetts','MI'=>'Michigan','MN'=>'Minnesota',
        'MS'=>'Mississippi','MO'=>'Missouri','MT'=>'Montana','NE'=>'Nebraska','NV'=>'Nevada','NH'=>'New Hampshire',
        'NJ'=>'New Jersey','NM'=>'New Mexico','NY'=>'New York','NC'=>'North Carolina','ND'=>'North Dakota',
        'OH'=>'Ohio','OK'=>'Oklahoma','OR'=>'Oregon','PA'=>'Pennsylvania','RI'=>'Rhode Island','SC'=>'South Carolina',
        'SD'=>'South Dakota','TN'=>'Tennessee','TX'=>'Texas','UT'=>'Utah','VT'=>'Vermont','VA'=>'Virginia',
        'WA'=>'Washington','WV'=>'West Virginia','WI'=>'Wisconsin','WY'=>'Wyoming','PR'=>'Puerto Rico',
        'VI'=>'US Virgin Islands','GU'=>'Guam','AS'=>'American Samoa','MP'=>'Northern Mariana Islands',
    ];
    $value=trim($value);
    if (isset($states[strtoupper($value)])) return strtoupper($value);
    foreach ($states as $code=>$name) if (strcasecmp($name,$value)===0) return $code;
    return '';
}

function llama_postal_us_country(string $value): bool {
    return in_array(strtoupper(trim($value)),['US','USA','UNITED STATES','UNITED STATES OF AMERICA'],true);
}

function llama_postal_zip(string $value): string {
    return preg_match('/^([0-9]{5})(?:-[0-9]{4})?$/D',trim($value),$m)?$m[1]:'';
}

/** Read the local postal reference once per process; population is only
 * a ranking hint from ZIP areas, never a municipal population claim. */
function llama_postal_reference_data(?string $path=null): array {
    static $cache=[];
    $path ??= __DIR__.'/data/us-postal-cities.tsv';
    if (isset($cache[$path])) return $cache[$path];
    $file=@fopen($path,'rb');
    if (!$file) throw new RuntimeException('Local ZIP reference is missing. No changes made.');
    $rows=[];$population=[];
    try {
        while (($line=fgets($file))!==false) {
            $parts=explode("\t",rtrim($line,"\r\n"));
            if (count($parts)!==4 || !preg_match('/^[0-9]{5}$/D',$parts[0]) || !preg_match('/^[A-Z]{2}$/D',$parts[1])
                || trim($parts[2])==='' || isset($rows[$parts[0]]) || ($parts[3]!=='' && !ctype_digit($parts[3]))) throw new RuntimeException('Invalid local ZIP reference.');
            $rows[$parts[0]]=[$parts[1],$parts[2]];
            if ($parts[3]!=='') {
                $key=$parts[1].'|'.mb_strtoupper(trim($parts[2]),'UTF-8');
                $population[$key]=($population[$key] ?? 0)+(int)$parts[3];
            }
        }
    } finally { fclose($file); }
    if (!$rows) throw new RuntimeException('Local ZIP reference is empty.');
    return $cache[$path]=['zips'=>$rows,'population'=>$population];
}

function llama_postal_city_reference(?string $path=null): array {
    return llama_postal_reference_data($path)['zips'];
}

function llama_postal_locality_population(string $state,string $name): ?int {
    return llama_postal_reference_data()['population'][$state.'|'.mb_strtoupper(trim($name),'UTF-8')] ?? null;
}

/** Only use cached address components when the saved geography agrees. */
function llama_postal_cached_fields(array $r,array $candidate): array {
    $fields=$candidate['fields'] ?? [];
    if (!is_array($fields)) return [];
    $state=llama_postal_state_code((string)($r['state_region'] ?? ''));
    $cachedState=llama_postal_state_code((string)($fields['state_region'] ?? ''));
    $country=trim((string)($r['country_code'] ?? ''));
    if ($state==='' || $state!==$cachedState || ($country!=='' && !llama_postal_us_country($country))
        || !llama_postal_us_country((string)($fields['country_code'] ?? ''))) return [];
    $zip=llama_postal_zip((string)($r['postal_code'] ?? ''));
    $cachedZip=llama_postal_zip((string)($fields['postal_code'] ?? ''));
    if ($zip!=='' && $cachedZip!=='' && $zip!==$cachedZip) return [];
    $county=trim((string)($r['county'] ?? ''));
    $cachedCounty=trim((string)($fields['county'] ?? ''));
    if ($county!=='' && $cachedCounty!=='' && strcasecmp($county,$cachedCounty)!==0) return [];
    return $fields;
}

function llama_postal_valid_city(string $city,array $r): bool {
    $city=trim($city);
    return $city!=='' && strlen($city)<=120 && !preg_match('/\bcounty$/i',$city)
        && strcasecmp($city,trim((string)($r['county'] ?? '')))!==0;
}

/** Return only blank fields that can be filled from local, corroborated data. */
function llama_resource_postal_completion(array $r,array $candidate,array $reference,string $osmCity=''): array {
    $out=static fn(array $fields,string $source,string $reason):array=>['fields'=>$fields,'source'=>$source,'reason'=>$reason];
    if (trim((string)($r['city'] ?? ''))!=='') return $out([],'','City already recorded');
    $country=trim((string)($r['country_code'] ?? ''));
    $stateText=trim((string)($r['state_region'] ?? ''));
    $state=llama_postal_state_code($stateText);
    if (($country!=='' && !llama_postal_us_country($country)) || ($stateText!=='' && $state==='') || ($country==='' && $state===''))
        return $out([],'','US location not established');
    $cached=llama_postal_cached_fields($r,$candidate);
    $storedZip=trim((string)($r['postal_code'] ?? ''));
    $zip=llama_postal_zip($storedZip);
    if ($storedZip==='' && $zip==='') $zip=llama_postal_zip((string)($cached['postal_code'] ?? ''));
    if ($zip!=='' && isset($reference[$zip])) {
        [$zipState,$city]=$reference[$zip];
        if ($state!=='' && $state!==$zipState) return $out([],'','ZIP belongs to a different state');
        if (!llama_postal_valid_city($city,$r)) return $out([],'','ZIP has no usable city');
        $fields=['city'=>$city];
        if ($storedZip==='') $fields['postal_code']=$zip;
        return $out($fields,'postal_reference','City completed from ZIP');
    }
    if (llama_postal_valid_city($osmCity,$r)) return $out(['city'=>trim($osmCity)],'osm_source','City recovered from exact OSM address tags');
    $city=trim((string)($cached['city'] ?? ''));
    if (llama_postal_valid_city($city,$r)) return $out(['city'=>$city],'cached_address','City recovered from saved address result');
    return $out([],'',$zip!==''?'ZIP not found in local reference':'No ZIP or source-backed city available');
}
