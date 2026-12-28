<?php
declare(strict_types=1);
require_once __DIR__.'/universal-import-source.php';

/** Inspect an official public HTML page as evidence. Strip non-content nodes
 * before collecting text; never execute scripts or follow arbitrary links. */
function llama_state_park_official_document(string $html,string $park): array {
    $old=libxml_use_internal_errors(true);
    try {
        $doc=new DOMDocument();
        if (!$doc->loadHTML('<?xml encoding="UTF-8">'.$html,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING))
            throw new RuntimeException('Official park page could not be read.');
        $xp=new DOMXPath($doc);
        $title=trim((string)$xp->evaluate('string(//title)'));
        $name=trim(preg_replace('/\s+/u',' ',$park)??'');
        if ($name==='' || !preg_match('/^'.preg_quote($name,'/').'(?:\s*[-|–]|$)/iu',$title))
            throw new RuntimeException('Official page name did not match the selected park.');
        $nodes=$xp->query('//body//text()[not(ancestor::script or ancestor::style or ancestor::nav or ancestor::footer or ancestor::noscript)]');
        $parts=[];
        foreach ($nodes?:[] as $node) {
            $value=trim(preg_replace('/\s+/u',' ',$node->nodeValue)??'');
            if ($value!=='') $parts[]=$value;
        }
        $links=[];
        foreach ($xp->query('//a[@href]')?:[] as $a) $links[]=['href'=>$a->getAttribute('href'),'text'=>trim($a->textContent)];
        return ['text'=>implode(' ',$parts),'links'=>$links];
    } finally {libxml_clear_errors();libxml_use_internal_errors($old);}
}

function llama_state_park_cpw_time(string $hour,string $minute,string $period): string {
    $h=(int)$hour%12+ (strtolower($period[0])==='p'?12:0);
    return sprintf('%02d:%02d',$h,(int)$minute);
}

/** Positive, campground-specific statements from the official camping page.
 * Do not treat a rate range as a flat rate, seasonal water as year-round,
 * or a park-wide amenity as an individual Site hookup. */
function llama_state_park_cpw_camping_facts(string $text): array {
    $fields=[];$amenities=[];$notes=[];
    if (preg_match('/\b(?:a reservation is required to camp|camping reservations are required|reservations are required for camping)\b/i',$text))
        $fields['Reservation required']='Yes';
    if (preg_match('/\bcamp(?:ers)? may camp only in designated (?:camp)?sites\b/i',$text)) $fields['Designated sites only']='Yes';
    if (preg_match('/\b(?:leashed pets are allowed at campsites|pets are allowed (?:at|in) (?:the )?camp(?:sites|grounds))\b/i',$text))
        $fields['Pets allowed']='Yes';
    if (isset($fields['Pets allowed']) && preg_match('/\b(?:six|6)[ -]foot leash\b/i',$text)) $fields['Leash required']='Yes';
    foreach (['check[- ]in'=>'Check in begins','check[- ]out'=>'Checkout ends'] as $term=>$column) {
        if (preg_match('/\b'.$term.' time is (1[0-2]|[1-9])(?::([0-5][0-9]))?\s*([ap])\.?\s*m\.?/i',$text,$m))
            $fields[$column]=llama_state_park_cpw_time($m[1],$m[2]??'0',$m[3]);
    }
    if (preg_match('/\bTypical Amenities\b(.*?)(?:\bOccupancy\s*&\s*Duration\b|\bPet Policy\b|\bStaying During Winter\b)/is',$text,$m)) {
        $section=$m[1];
        // Negated or conditional phrases are held rather than turned into Yes.
        foreach ([
            'flush toilets'=>['Shared toilets','Flush toilets','flush toilets'],
            'dump station'=>['Dump station','Yes','a dump station'],
            'showers'=>['Shared showers','Yes','showers'],
            'laundry facilities'=>['Shared laundry','Yes','laundry facilities'],
        ] as $term=>[$column,$value,$label]) {
            if (preg_match('/\b'.preg_quote($term,'/').'\b/i',$section) &&
                !preg_match('/\b(?:no|not available|without)\s+(?:\w+\s+){0,3}'.preg_quote($term,'/').'/i',$section)) {
                $fields[$column]=$value;$amenities[]=$label;
            }
        }
    }
    if (preg_match('/\bCampsite\b\s*(?:Description\s*)?Single campsite[^$]{0,140}\$\s*(\d+)\s*[-–]\s*\$\s*(\d+)\b/i',$text,$m))
        $notes[]='Published nightly campsite rate range: $'.$m[1].'–$'.$m[2].'. Exact seasonal rates still require review.';
    if (preg_match('/\b(?:winter[^.]{0,120}only loop open for camping[^.]{0,100}|only loop open for camping[^.]{0,100})\./i',$text))
        $notes[]='Winter camping is restricted to the loop specified on the official camping page.';
    if (preg_match('/\bwater hookups are turned off\b/i',$text))
        $notes[]='Water hookups are seasonal; check the official camping page for dates.';
    if (stripos($text,'cpwshop.com')!==false) $fields['Reservation URL']='https://cpwshop.com/';
    $description=[];
    if (isset($fields['Reservation required'])) $description[]='Reservations are required for camping.';
    if ($amenities) $description[]='Campground amenities include '.implode(', ',$amenities).'. Seasonal availability may vary.';
    if (isset($fields['Pets allowed'])) $description[]='Leashed pets are welcome at campsites.';
    // Explicit, bounded loop ranges identify Sites; a count never does.
    // Only the official camping page is eligible for this extraction.
    $siteRows=[];$ambiguous=[];
    if (preg_match_all('/\\b([A-Z])[- ]Loop\\s*\\(sites?\\s+(\\d{1,4})\\s*[-–—]\\s*(\\d{1,4})\\)/iu',$text,$ranges,PREG_SET_ORDER)) {
        foreach ($ranges as $range) {
            $loop=strtoupper($range[1]);$first=(int)$range[2];$last=(int)$range[3];
            if ($first<1 || $last<$first || $last-$first>=250) continue;
            for ($i=$first;$i<=$last;$i++) {
                if (isset($siteRows[$i]) && $siteRows[$i]!==$loop) $ambiguous[$i]=true;
                $siteRows[$i]=$loop;
            }
        }
    }
    foreach ($ambiguous as $number=>$_) unset($siteRows[$number]);
    if (count($siteRows)>250) {$siteRows=[];$notes[]='Official numbered ranges exceed the bounded Site review; use a smaller inventory.';}
    ksort($siteRows,SORT_NUMERIC);
    $reportedTotal=null;
    if (preg_match('/\\b(?:four|[1-9][0-9]?) camping areas offer (\\d{1,4}) campsites\\b/i',$text,$total)) $reportedTotal=(int)$total[1];
    return ['fields'=>$fields,'notes'=>$notes,'description'=>implode(' ',$description),'site_rows'=>$siteRows,'reported_total'=>$reportedTotal];
}

function llama_state_park_cpw_official_details(string $park,?callable $fetch=null): array {
    $fetch??='llama_import_source_fetch';
    $slug=trim(preg_replace('/[^a-z0-9]+/','-',strtolower($park))??'','-');
    if ($slug==='' || strlen($slug)>140) throw new InvalidArgumentException('No safe official park URL.');
    $base='https://cpw.state.co.us/state-parks/'.$slug;
    $main=$fetch($base);
    $doc=llama_state_park_official_document($main['body'],$park);
    $mainFields=['Official website'=>$base,'Land manager'=>'Colorado Parks and Wildlife','State'=>'Colorado'];
    if (preg_match('/\bState Park in ([\p{L}][\p{L} .\'-]{0,75}),\s*CO\b/u',$doc['text'],$m))
        $mainFields['City']=trim($m[1]);
    if (preg_match('/\bContact:\s*(\d{3}[- .]\d{3}[- .]\d{4})\b/',$doc['text'],$m)) $mainFields['Contact phone']=$m[1];
    if (preg_match('/\bPark Address:\s*([^:]{8,150}?,\s*CO\s*\d{5}(?:-\d{4})?)(?:\s+United States|\b)/u',$doc['text'],$m))
        $mainFields['Official address']=trim($m[1]);
    $campingUrl='';
    foreach ($doc['links'] as $link) {
        $href=$link['href'];
        if (str_starts_with($href,'https://cpw.state.co.us')) $href=substr($href,strlen('https://cpw.state.co.us'));
        if (preg_match('~^/state-parks/'.preg_quote($slug,'~').'/[a-z0-9-]*camping[a-z0-9-]*$~D',$href)) {
            $campingUrl='https://cpw.state.co.us'.$href;break;
        }
    }
    $detail=['sources'=>[['url'=>$base,'fields'=>$mainFields]],'notes'=>[],'description'=>''];
    if ($campingUrl==='') {$detail['notes'][]='No verified camping subsection was linked from the official park page.';return $detail;}
    try {
        $camping=$fetch($campingUrl);
        $text=llama_state_park_official_document($camping['body'],$park)['text'];
        $facts=llama_state_park_cpw_camping_facts($text);
        if ($facts['fields'] || $facts['site_rows']) $detail['sources'][]=['url'=>$campingUrl,'fields'=>$facts['fields'],'site_rows'=>$facts['site_rows']];
        $detail['site_rows']=$facts['site_rows'];
        $detail['reported_total']=$facts['reported_total'];
        $detail['notes']=$facts['notes'];$detail['description']=$facts['description'];
    } catch (Throwable $e) {$detail['notes'][]='Official camping page was unavailable; GIS and verified park details remain usable.';}
    return $detail;
}

function llama_state_park_official_previews(string $park,array $detail): array {
    $out=[];
    foreach ($detail['sources']??[] as $page) {
        $row=llama_import_source_row(['Record type'=>'Campground','Campground name'=>$park]+$page['fields'],'Official state park page');
        $rows=[$row];
        foreach ($page['site_rows']??[] as $number=>$loop) {
            $site=llama_import_source_row(['Record type'=>'Campsite','Site number'=>(string)$number,'Parent place'=>$park,'Site loop'=>$loop],'Officially numbered Site '.$number);
            $site['state_park_verified_loop']=true;
            $rows[]=$site;
        }
        $out[]=['kind'=>'State park official facts','label'=>$page['url'],'sha256'=>hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR)),
            'rows'=>$rows,'warnings'=>$detail['notes']??[],'links'=>[],'text'=>''];
    }
    return $out;
}
