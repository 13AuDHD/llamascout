<?php
declare(strict_types=1);

// Source intake is read-only. All future publishing must go through the
// canonical Place, Site and Resource publishers, not these source rows.
const LLAMA_IMPORT_SOURCE_BYTES = 5 * 1024 * 1024;
const LLAMA_IMPORT_TEXT_LIMIT = 120000;
const LLAMA_IMPORT_ROW_LIMIT = 100;
const LLAMA_IMPORT_VISUAL_ROW_LIMIT = 300;

function llama_import_source_url(string $raw): array
{
    $url=trim($raw);
    if (strlen($url)>2048 || !filter_var($url,FILTER_VALIDATE_URL)) {
        throw new InvalidArgumentException('Enter a valid public HTTPS source URL.');
    }
    $p=parse_url($url);
    $host=strtolower((string)($p['host']??''));
    if (($p['scheme']??'')!=='https' || isset($p['user']) || isset($p['pass'])
        || isset($p['port']) || isset($p['fragment']) || strlen($host)>253
        || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,62}$/D',$host)) {
        throw new InvalidArgumentException('Only public HTTPS domain names without credentials or custom ports are accepted.');
    }
    // A bare ArcGIS layer URL is useful input, not just a metadata page.
    if (!isset($p['query']) && preg_match('~/(?:FeatureServer|MapServer)/[0-9]+/?$~i',$p['path']??'')) {
        $url=rtrim($url,'/').'/query?'.http_build_query([
            'f'=>'json','where'=>'1=1','outFields'=>'*','returnGeometry'=>'true',
            'outSR'=>4326,'resultRecordCount'=>LLAMA_IMPORT_ROW_LIMIT,
        ],'','&',PHP_QUERY_RFC3986);
    }
    return ['url'=>$url,'host'=>$host];
}

/** Pin the checked IPv4 address to the actual request; no DNS rebinding or redirects. */
function llama_import_source_public_ipv4(string $ip): bool
{
    if (!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)) return false;
    $octets=array_map('intval',explode('.',$ip));
    // PHP's reserved/private flags are not exhaustive.
    if ($octets[0]===0 || $octets[0]>=224 || $octets[0]===127
        || ($octets[0]===100 && $octets[1]>=64 && $octets[1]<=127)
        || ($octets[0]===169 && $octets[1]===254)
        || ($octets[0]===192 && in_array($octets[1],[0,88],true))
        || ($octets[0]===198 && in_array($octets[1],[18,19,51],true))
        || ($octets[0]===203 && $octets[1]===0 && $octets[2]===113)) return false;
    return true;
}

function llama_import_source_fetch(string $raw): array
{
    $source=llama_import_source_url($raw);
    if (!function_exists('curl_init')) throw new RuntimeException('PHP cURL is unavailable. Upload a file or paste the source text instead.');
    $ips=gethostbynamel($source['host']) ?: [];
    if (!$ips || array_filter($ips,static fn($ip)=>!llama_import_source_public_ipv4($ip))) {
        throw new InvalidArgumentException('The source must resolve to a public IPv4 address.');
    }
    $body='';$tooLarge=false;
    $curl=curl_init($source['url']);
    if (!$curl) throw new RuntimeException('Could not start the source request.');
    try {
        curl_setopt_array($curl,[
            CURLOPT_RETURNTRANSFER=>false,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_PROXY=>'',
            CURLOPT_RESOLVE=>[$source['host'].':443:'.$ips[0]],
            CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>12,CURLOPT_ENCODING=>'',
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_HTTPHEADER=>['Accept: text/html,application/json,text/csv,application/pdf,application/xml,text/plain,image/png,image/jpeg,image/webp','User-Agent: LlamaScout-SourceReview/1.0'],
            CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk) use (&$body,&$tooLarge):int {
                if (strlen($body)+strlen($chunk)>LLAMA_IMPORT_SOURCE_BYTES) {
                    $tooLarge=true;return 0;
                }
                $body.=$chunk;return strlen($chunk);
            },
        ]);
        $ok=curl_exec($curl);
        $status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
        $mime=(string)curl_getinfo($curl,CURLINFO_CONTENT_TYPE);
        if ($tooLarge) throw new RuntimeException('Source exceeds 5 MB. Download or split the source and upload a smaller file.');
        if ($status>=300 && $status<400) throw new RuntimeException('The source redirects. Open it in your browser and paste the final public HTTPS URL.');
        if ($ok===false || $status!==200) throw new RuntimeException('Source is unavailable or rejected the request. Try a permitted download or pasted text.');
        return ['body'=>$body,'mime'=>$mime,'label'=>$source['url']];
    } finally {curl_close($curl);}
}

function llama_import_source_text(string $raw,int $limit=LLAMA_IMPORT_TEXT_LIMIT): string
{
    if (!mb_check_encoding($raw,'UTF-8')) $raw=mb_convert_encoding($raw,'UTF-8','Windows-1252');
    $raw=str_replace(["\r\n","\r"],"\n",$raw);
    $raw=preg_replace('/[\x00-\x08\x0B\x0E-\x1F\x7F]/u','',$raw)??'';
    return mb_strcut(trim($raw),0,$limit,'UTF-8');
}

function llama_import_source_cell(mixed $value): string
{
    if ($value===null) return '';
    if (is_bool($value)) return $value?'true':'false';
    if (!is_scalar($value)) {
        $value=json_encode($value,JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_SLASHES);
    }
    return llama_import_source_text((string)$value,2000);
}

/** Preserve original headings/keys; classify only explicit source labels. */
function llama_import_source_row(array $data,string $location): array
{
    $fields=[];
    foreach (array_slice($data,0,60,true) as $key=>$value) {
        $key=llama_import_source_text((string)$key,120);
        if ($key==='') continue;
        $value=llama_import_source_cell($value);
        if ($value!=='') $fields[$key]=$value;
    }
    $normalized=[];
    foreach ($fields as $k=>$v) $normalized[strtolower(preg_replace('/[^a-zA-Z0-9]/','',$k)??'')]=$v;
    $kind='unclassified';
    $type=strtolower($normalized['recordtype']??$normalized['featuretype']??$normalized['sitetype']??$normalized['type']??$normalized['campingtype']??'');
    if (preg_match('/^(?:campsite|tent site|rv site|group site|parking space|individual site)$/',$type)) $kind='site';
    elseif (preg_match('/^(?:campground|developed campground|rv park|camping area|dispersed camping)$/',$type)) $kind='place';
    elseif (preg_match('/^(?:dump station|restroom|restrooms|restroom facility|toilet|potable water|water station|shower|showers|shower facility|laundry|camp host|campground host|swimming pool|pool|waste disposal|dumpster|recycling station|convenience store|camp store|propane fill|ev charging|fuel station|resource)$/',$type)
        || isset($normalized['resourcetype'])) $kind='resource';
    // An explicitly named/numbered campsite still needs a parent review.
    elseif (isset($normalized['sitenumber']) || isset($normalized['campsite'])) $kind='site';
    // Child records must not inherit their parent's name as their identity.
    $nameKeys=match($kind) {
        'site'=>['sitename','sitenumber','sitecode','siteidentifier','campsitenumber','campsite','siteid','site','name','title','label'],
        'resource'=>['resourcename','facilityname','name','title','label'],
        default=>['campgroundname','campingareaname','campingname','name','title','campground','campname','propertyname','locationname','location','label','sitename'],
    };
    $name='';
    foreach ($nameKeys as $key) {
        if (isset($normalized[$key])) {$name=$normalized[$key];break;}
    }
    return ['location'=>$location,'name'=>$name,'kind'=>$kind,'fields'=>$fields];
}

function llama_import_source_csv(string $body): array
{
    $stream=fopen('php://temp','w+b');
    if (!$stream) throw new RuntimeException('Could not read the CSV source.');
    try {
        fwrite($stream,$body);rewind($stream);
        $header=fgetcsv($stream,0,',','"','');
        if (!$header || count($header)>60 || count($header)<2) throw new InvalidArgumentException('CSV needs 2 to 60 named columns.');
        $header[0]=preg_replace('/^\xEF\xBB\xBF/','',(string)$header[0]);
        $header=array_map(static fn($v)=>trim((string)$v),$header);
        if (in_array('',$header,true) || count(array_unique($header))!==count($header)) throw new InvalidArgumentException('CSV column names must be nonempty and unique.');
        $rows=[];$warnings=[];$line=1;
        while (($values=fgetcsv($stream,0,',','"',''))!==false) {
            ++$line;
            if ($values===[null]) continue;
            if ($line>500 || count($rows)>=LLAMA_IMPORT_ROW_LIMIT) {$warnings[]='Preview limit reached. Split the file for additional rows.';break;}
            if (count($values)!==count($header)) {$warnings[]='CSV record '.$line.' has a different column count and was held.';continue;}
            $rows[]=llama_import_source_row(array_combine($header,$values),'CSV record '.$line);
        }
        return ['rows'=>$rows,'warnings'=>$warnings,'text'=>'','links'=>[]];
    } finally {fclose($stream);}
}

function llama_import_source_json(string $body): array
{
    try {$decoded=json_decode($body,true,48,JSON_THROW_ON_ERROR);}
    catch (JsonException $e) {throw new InvalidArgumentException('The source is not valid JSON.');}
    if (!is_array($decoded) || isset($decoded['error'])) throw new InvalidArgumentException('The source did not return usable JSON records.');
    $features=is_array($decoded['features']??null)?$decoded['features']:null;
    $items=$features??(array_is_list($decoded)?$decoded:($decoded['records']??$decoded['results']??$decoded['data']??[$decoded]));
    if (!is_array($items)) throw new InvalidArgumentException('No JSON record collection was found.');
    if (!array_is_list($items)) $items=[$items];
    $rows=[];$warnings=[];
    $geojson=($decoded['type']??null)==='FeatureCollection';
    $wkid=(int)($decoded['spatialReference']['latestWkid']??$decoded['spatialReference']['wkid']??0);
    foreach (array_slice($items,0,LLAMA_IMPORT_ROW_LIMIT) as $i=>$item) {
        if (!is_array($item)) continue;
        $data=$item['attributes']??$item['properties']??$item;
        if (!is_array($data)) continue;
        $g=$item['geometry']??null;
        if (is_array($g)) {
            if ($geojson && ($g['type']??null)==='Point' && is_array($g['coordinates']??null)
                && !isset($decoded['crs'])) {
                $data['Geometry longitude']=$g['coordinates'][0]??null;
                $data['Geometry latitude']=$g['coordinates'][1]??null;
            } elseif (!$geojson && $wkid===4326 && isset($g['x'],$g['y'])) {
                $data['Geometry longitude']=$g['x'];$data['Geometry latitude']=$g['y'];
            } else {
                $data['Geometry review']='Geometry supplied; projection and shape require review before import.';
            }
        }
        $rows[]=llama_import_source_row($data,'JSON record '.($i+1));
    }
    if (count($items)>LLAMA_IMPORT_ROW_LIMIT || !empty($decoded['exceededTransferLimit'])) {
        $warnings[]='This is a partial dataset preview. Additional rows or ArcGIS pages are not fetched automatically.';
    }
    return ['rows'=>$rows,'warnings'=>$warnings,'text'=>'','links'=>[]];
}

function llama_import_source_html(string $body): array
{
    if (!class_exists(DOMDocument::class)) throw new RuntimeException('PHP DOM is unavailable. Paste the visible text instead.');
    $doc=new DOMDocument();
    $previous=libxml_use_internal_errors(true);
    try {
        if (!$doc->loadHTML('<?xml encoding="UTF-8">'.$body,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING)) throw new InvalidArgumentException('Could not read HTML.');
    } finally {libxml_clear_errors();libxml_use_internal_errors($previous);}
    $xp=new DOMXPath($doc);
    foreach ($xp->query('//script|//style|//noscript|//iframe|//svg|//nav|//footer|//template') as $node) $node->parentNode?->removeChild($node);
    $rows=[];$warnings=[];$links=[];$text=[];
    foreach ($xp->query('//table') as $i=>$table) {
        $head=[];$index=0;
        foreach ($xp->query('./thead/tr|./tbody/tr|./tr',$table) as $tr) {
            ++$index;$values=[];
            foreach ($xp->query('./th|./td',$tr) as $cell) $values[]=llama_import_source_cell($cell->textContent);
            if (!$head && $xp->query('./th',$tr)->length===count($values) && count($values)>=2 && count($values)<=60
                && !in_array('',$values,true) && count(array_unique($values))===count($values)) {$head=$values;continue;}
            if (!$head || count($values)!==count($head)) continue;
            if (count($rows)>=LLAMA_IMPORT_ROW_LIMIT) {$warnings[]='Table preview limit reached.';break 2;}
            $rows[]=llama_import_source_row(array_combine($head,$values),'HTML table '.($i+1).', row '.$index);
        }
    }
    foreach ($xp->query('//a[@href]') as $a) {
        $name=llama_import_source_text($a->textContent,200);
        $href=llama_import_source_text($a->getAttribute('href'),2048);
        if ($name==='' || !preg_match('/camp|recreation|reservation|site map|brochure|trailhead/i',$name.' '.$href)
            || preg_match('/^(?:javascript|data|mailto|tel):/i',$href)) continue;
        $links[$href]=['label'=>$name,'href'=>$href];
        if (count($links)>=LLAMA_IMPORT_ROW_LIMIT) {$warnings[]='Relevant link preview limit reached.';break;}
    }
    $length=0;
    foreach ($xp->query('//h1|//h2|//h3|//h4|//p|//li|//tr|//dt|//dd') as $node) {
        $line=llama_import_source_text(preg_replace('/\s+/u',' ',$node->textContent)??'',2000);
        if ($line==='') continue;
        if ($length+strlen($line)+1>LLAMA_IMPORT_TEXT_LIMIT) {$warnings[]='Page text preview limit reached.';break;}
        $text[]=$line;$length+=strlen($line)+1;
    }
    if (!$text) $text=[llama_import_source_text($doc->textContent)];
    return ['rows'=>$rows,'warnings'=>$warnings,'text'=>implode("\n",$text),'links'=>array_values($links)];
}

function llama_import_source_kml(string $body): array
{
    if (!class_exists(DOMDocument::class)) throw new RuntimeException('PHP DOM is unavailable.');
    if (stripos($body,'<!DOCTYPE')!==false || stripos($body,'<!ENTITY')!==false) throw new InvalidArgumentException('KML with external declarations is not supported.');
    $doc=new DOMDocument();
    if (!@$doc->loadXML($body,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING)) throw new InvalidArgumentException('Invalid KML document.');
    $xp=new DOMXPath($doc);$rows=[];$warnings=[];
    foreach ($xp->query('//*[local-name()="Placemark"]') as $i=>$node) {
        if (count($rows)>=LLAMA_IMPORT_ROW_LIMIT) {$warnings[]='KML Placemark preview limit reached.';break;}
        $data=['name'=>$xp->evaluate('string(./*[local-name()="name"])',$node),
            'description'=>$xp->evaluate('string(./*[local-name()="description"])',$node)];
        foreach ($xp->query('.//*[local-name()="ExtendedData"]/*[local-name()="Data"]',$node) as $extra) {
            $key=$extra->getAttribute('name');
            if ($key!=='' && !isset($data[$key])) $data[$key]=$xp->evaluate('string(./*[local-name()="value"])',$extra);
        }
        $point=trim($xp->evaluate('string(./*[local-name()="Point"]/*[local-name()="coordinates"])',$node));
        if ($point!=='') {
            $parts=explode(',',$point);
            $data['Geometry longitude']=$parts[0]??null;$data['Geometry latitude']=$parts[1]??null;
        } else {$data['Geometry review']='Non-point geometry requires map review.';}
        $rows[]=llama_import_source_row($data,'KML Placemark '.($i+1));
    }
    return ['rows'=>$rows,'warnings'=>$warnings,'text'=>'','links'=>[]];
}

/** Local, shell-free text extraction: no paid calls or retained uploaded files. */
function llama_import_source_pdf(string $body,bool $mapText=false): array
{
    if (!function_exists('proc_open') || !function_exists('proc_get_status')) {
        throw new RuntimeException('PDF text extraction is unavailable on this host. Copy and paste the PDF text instead.');
    }
    $tmp=tmpfile();
    if (!$tmp) throw new RuntimeException('Could not create temporary PDF input.');
    $proc=null;$pipes=[];
    try {
        fwrite($tmp,$body);$path=stream_get_meta_data($tmp)['uri'];
        $proc=@proc_open(['pdftotext','-f','1','-l',$mapText?'1':'30',$mapText?'-raw':'-layout','-enc','UTF-8',$path,'-'],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if (!is_resource($proc)) throw new RuntimeException('PDF extractor is unavailable. Paste the text instead.');
        fclose($pipes[0]);unset($pipes[0]);stream_set_blocking($pipes[1],false);stream_set_blocking($pipes[2],false);
        $out='';$deadline=microtime(true)+8;$exit=-1;
        do {
            $out.=stream_get_contents($pipes[1],65536);
            stream_get_contents($pipes[2],65536);
            $status=proc_get_status($proc);
            if (!$status['running']) {$exit=$status['exitcode'];$out.=stream_get_contents($pipes[1],LLAMA_IMPORT_TEXT_LIMIT+1);break;}
            if (strlen($out)>LLAMA_IMPORT_TEXT_LIMIT || microtime(true)>$deadline) {
                proc_terminate($proc,9);
                throw new RuntimeException('PDF extraction exceeded the preview budget. Split the PDF or paste a smaller section.');
            }
            usleep(20000);
        } while (true);
        if ($exit!==0) throw new RuntimeException('PDF text extractor could not read this file. Paste the document text instead.');
        $text=llama_import_source_text($out);
        $warnings=['PDF preview reads only the first 30 pages. Tables, site diagrams and scanned pages require additional review.'];
        if (trim($text,"\x0c \n\t")==='') $warnings[]='No selectable text found. This PDF may need OCR or map interpretation, not yet supported.';
        if (strlen($out)>LLAMA_IMPORT_TEXT_LIMIT) $warnings[]='PDF text preview limit reached.';
        return ['rows'=>[],'warnings'=>$warnings,'text'=>$text,'links'=>[]];
    } finally {
        foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
        if (is_resource($proc)) proc_close($proc);
        fclose($tmp);
    }
}

/** Render a single map page locally, with bounded pixels, time and output.
 * The public PDF is never stored in the review session. */
function llama_import_source_pdf_map(string $body): array
{
    if (!function_exists('proc_open') || !function_exists('proc_get_status') || !is_executable('/usr/bin/pdftoppm')) {
        throw new RuntimeException('PDF map rendering is unavailable. Install poppler-utils on the server, or upload a PNG/JPEG of the map.');
    }
    $tmp=tmpfile();
    if (!$tmp) throw new RuntimeException('Could not create temporary PDF input.');
    $proc=null;$pipes=[];$image='';$error='';
    try {
        fwrite($tmp,$body);$path=stream_get_meta_data($tmp)['uri'];
        // Without an output prefix Poppler writes exactly one rendered image to stdout.
        $proc=@proc_open(['/usr/bin/pdftoppm','-f','1','-l','1','-singlefile','-scale-to','3200','-png',$path],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if (!is_resource($proc)) throw new RuntimeException('PDF map renderer could not start.');
        fclose($pipes[0]);unset($pipes[0]);stream_set_blocking($pipes[1],false);stream_set_blocking($pipes[2],false);
        $deadline=microtime(true)+15;$exit=-1;
        do {
            $image.=stream_get_contents($pipes[1],65536);
            stream_get_contents($pipes[2],65536);
            $status=proc_get_status($proc);
            if (!$status['running']) {
                $exit=$status['exitcode'];
                $image.=stream_get_contents($pipes[1],LLAMA_IMPORT_SOURCE_BYTES+1);
                break;
            }
            if (strlen($image)>LLAMA_IMPORT_SOURCE_BYTES || microtime(true)>$deadline) {
                proc_terminate($proc,9);
                throw new RuntimeException('PDF map exceeded the rendering budget. Upload a smaller image of the map.');
            }
            usleep(20000);
        } while (true);
        if ($exit!==0 || strlen($image)>LLAMA_IMPORT_SOURCE_BYTES || !($info=llama_import_source_image_info($image))) {
            throw new RuntimeException('Could not render the first PDF map page. Upload a PNG/JPEG instead.');
        }
        $text='';$warnings=['Only the first PDF page was rendered. Review the map against the original; upload additional pages separately.'];
        try {$text=llama_import_source_pdf($body,true)['text'];} catch (RuntimeException $e) {$warnings[]='Selectable PDF text unavailable; visual review still works.';}
        return ['rows'=>[],'warnings'=>$warnings,'text'=>$text,'links'=>[],'image_info'=>$info,'visual_body'=>$image];
    } finally {
        foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
        if (is_resource($proc)) proc_close($proc);
        fclose($tmp);
    }
}

/** Inspect raster headers without decoding full pixels on shared hosting. */
function llama_import_source_image_info(string $body): ?array
{
    if ($body==='' || strlen($body)>LLAMA_IMPORT_SOURCE_BYTES) return null;
    $info=@getimagesizefromstring($body);
    if (!$info || !in_array($info['mime']??'',['image/png','image/jpeg','image/webp'],true)) return null;
    $w=(int)$info[0];$h=(int)$info[1];
    if ($w<1 || $h<1 || $w>6000 || $h>6000 || $w*$h>12000000) {
        throw new InvalidArgumentException('Image exceeds 12 megapixels or 6000 pixels per side. Resize it before inspecting.');
    }
    return ['mime'=>$info['mime'],'width'=>$w,'height'=>$h];
}

function llama_import_source_inspect(string $body,string $label='',string $mime='',bool $pdfMap=false): array
{
    if ($body==='' || strlen($body)>LLAMA_IMPORT_SOURCE_BYTES) throw new InvalidArgumentException('Select a nonempty source up to 5 MB.');
    $extension=strtolower(pathinfo((string)(parse_url($label,PHP_URL_PATH)??$label),PATHINFO_EXTENSION));
    $prefix=ltrim(substr($body,0,512),"\xEF\xBB\xBF \r\n\t");
    $image=llama_import_source_image_info($body);
    if ($image) {
        $kind='Visual map';
        $result=['rows'=>[],'warnings'=>[],'text'=>'','links'=>[],'image_info'=>$image];
    } elseif (str_starts_with($body,'%PDF-')) {
        $map=$pdfMap || (bool)preg_match('/(?:map|siteplan|site-plan|site_plan)/i',basename((string)(parse_url($label,PHP_URL_PATH)??$label)));
        $kind=$map?'PDF map':'PDF';$result=$map?llama_import_source_pdf_map($body):llama_import_source_pdf($body);
    }
    elseif (str_starts_with($prefix,'{') || str_starts_with($prefix,'[') || in_array($extension,['json','geojson'],true) || str_contains($mime,'json')) {
        $kind='JSON / GIS';$result=llama_import_source_json(preg_replace('/^\xEF\xBB\xBF/','',$body));
    } elseif ($extension==='csv' || str_contains($mime,'text/csv')) {$kind='CSV';$result=llama_import_source_csv($body);}
    elseif ($extension==='kml' || str_contains($mime,'kml') || preg_match('/<kml(?:\s|>)/i',$prefix)) {$kind='KML';$result=llama_import_source_kml($body);}
    elseif (str_contains($mime,'text/html') || preg_match('/^(?:<!doctype html|<html|<head|<body|<div|<table|<p[\s>])/i',$prefix)) {$kind='Website';$result=llama_import_source_html($body);}
    else {
        if (str_contains($body,"\0") || str_starts_with($body,"PK\x03\x04") || in_array($extension,['xlsx','xls','kmz','zip','pdf','png','jpg','jpeg','webp','gif','svg','heic','heif'],true)) {
            throw new InvalidArgumentException('This binary format is not supported yet. Export spreadsheets to CSV, KMZ to KML, or paste document text.');
        }
        $kind='Text';$result=['rows'=>[],'warnings'=>strlen($body)>LLAMA_IMPORT_TEXT_LIMIT?['Text preview limit reached.']:[],'text'=>llama_import_source_text($body),'links'=>[]];
    }
    return ['kind'=>$kind,'label'=>$label,'sha256'=>hash('sha256',$body)]+$result;
}
