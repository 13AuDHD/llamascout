<?php
declare(strict_types=1);
require_once __DIR__.'/universal-import-source.php';

/** A single state adapter registry. Only verified public, read-only data
 * services are enabled; a reservation site URL is not an API contract. */
function llama_state_park_sources(): array {
    return [
        'colorado'=>[
            'agency'=>'Colorado Parks and Wildlife','state'=>'Colorado',
            'url'=>'https://services5.arcgis.com/ttNGmDvKQA7oeDQ3/ArcGIS/rest/services/CPW_Facilities_Populated_2025/FeatureServer/2',
            'catalog'=>'https://cpw.state.co.us/state-parks','name'=>'PROPNAME','id'=>'PARK_ID',
            'where'=>"PROP_TYPE='SP' AND FAC_TYPE IN (1070,1072,1130,1220)",
            'fields'=>'OBJECTID,GlobalID,PARK_ID,PROPNAME,FAC_TYPE,FAC_NAME,TYPE_DETAIL,SITE_COUNT,HANDI_ACCESS,WINTER_STATUS',
        ],
        'florida'=>[
            'agency'=>'Florida Department of Environmental Protection','state'=>'Florida',
            'url'=>'https://services1.arcgis.com/nRHtyn3uE1kyzoYc/ArcGIS/rest/services/FL_State_Parks_Campsites/FeatureServer/0',
            'catalog'=>'https://www.floridastateparks.org/stay-night','name'=>'SITE_NAME','id'=>'UNIT_ID',
            'where'=>'1=1',
            'fields'=>'OBJECTID,GlobalID,UNIT_ID,SITE_NAME,SITE_ID,CAMP_NAME,TYPE,ELEC_SERV,WATER_SERV,SEWER_SERV,ACCESSIBILITY,SURFACE,SITE_ACCES,PICNIC_TAB,GRILL,FIRE_PIT,RESERVABLE,RESTRICTED_USE',
        ],
    ];
}

function llama_state_park_query(array $source,array $params,?callable $fetch=null): array {
    $url=$source['url'].'/query?'.http_build_query($params+['f'=>'json'],'','&',PHP_QUERY_RFC3986);
    $response=($fetch??'llama_import_source_fetch')($url);
    $data=json_decode($response['body'],true,512,JSON_THROW_ON_ERROR);
    if (!empty($data['error']) || !isset($data['features']) || !is_array($data['features']))
        throw new RuntimeException('The state data service did not return a valid feature result.');
    return $data;
}

function llama_state_park_search(string $state,string $name,?callable $fetch=null): array {
    $source=llama_state_park_sources()[$state]??null;
    $name=trim($name);
    if (!$source || mb_strlen($name)<2 || mb_strlen($name)>100 || preg_match('/[%_\\\\\x00-\x1f]/u',$name))
        throw new InvalidArgumentException('Choose a supported state and enter a park name.');
    $like=str_replace("'","''",mb_strtoupper($name));
    $result=llama_state_park_query($source,[
        'where'=>$source['where']." AND UPPER(".$source['name'].") LIKE '%".$like."%'",
        'outFields'=>$source['id'].','.$source['name'],'returnGeometry'=>'false','returnDistinctValues'=>'true',
        'resultRecordCount'=>50,
    ],$fetch);
    $rows=[];
    foreach ($result['features'] as $feature) {
        $a=$feature['attributes']??[];
        $id=(string)($a[$source['id']]??'');$title=trim((string)($a[$source['name']]??''));
        if (preg_match('/^[A-Za-z0-9_-]{1,24}$/D',$id) && $title!=='') $rows[$id]=['id'=>$id,'name'=>$title];
    }
    uasort($rows,static fn($a,$b)=>strcasecmp($a['name'],$b['name']));
    return array_values($rows);
}


/** Browse every verified candidate from the connected source, without
 * requiring a guessed park name. Fail visibly if the source caps or repeats
 * a page rather than presenting a partial catalog as complete. */
function llama_state_park_catalog(string $state,?callable $fetch=null): array {
    $source=llama_state_park_sources()[$state]??null;
    if (!$source) throw new InvalidArgumentException('Choose a state with a connected source.');
    $rows=[];$offset=0;
    for ($batch=0;$batch<25;$batch++) {
        $data=llama_state_park_query($source,[
            'where'=>$source['where'],'outFields'=>$source['id'].','.$source['name'],
            'returnGeometry'=>'false','returnDistinctValues'=>'true',
            'orderByFields'=>$source['name'].','.$source['id'],'resultRecordCount'=>200,'resultOffset'=>$offset,
        ],$fetch);
        $features=$data['features'];
        $before=count($rows);
        foreach ($features as $feature) {
            $attributes=$feature['attributes']??[];
            $id=(string)($attributes[$source['id']]??'');
            $name=trim((string)($attributes[$source['name']]??''));
            if (!preg_match('/^[A-Za-z0-9_-]{1,24}$/D',$id)||$name==='') continue;
            if (isset($rows[$id])&&$rows[$id]['name']!==$name) throw new RuntimeException('The state data service returned conflicting park identities.');
            $rows[$id]=['id'=>$id,'name'=>$name];
        }
        if (empty($data['exceededTransferLimit'])) {
            uasort($rows,static fn($a,$b)=>strcasecmp($a['name'],$b['name'])?:strcmp($a['id'],$b['id']));
            return array_values($rows);
        }
        if (!$features||count($rows)===$before) throw new RuntimeException('The state data service returned an incomplete park list. Try again.');
        $offset+=count($features);
    }
    throw new RuntimeException('The state data service exceeded the safe catalog limit. Use the official catalog.');
}
function llama_state_park_catalog_filter(array $rows,string $query): array {
    $query=trim($query);
    if (mb_strlen($query)>100||preg_match('/[\x00-\x1f]/u',$query)) throw new InvalidArgumentException('Enter a park name or source ID up to 100 characters.');
    if ($query==='') return $rows;
    return array_values(array_filter($rows,static fn($row)=>mb_stripos($row['name'],$query)!==false||strcasecmp($row['id'],$query)===0));
}

function llama_state_park_point(array $feature): ?array {
    $g=$feature['geometry']??[];
    if (!isset($g['x'],$g['y']) || !is_numeric($g['x']) || !is_numeric($g['y'])) return null;
    $lon=(float)$g['x'];$lat=(float)$g['y'];
    if (!is_finite($lat)||!is_finite($lon)||$lat<18||$lat>72||$lon< -180||$lon> -60) return null;
    return ['Latitude'=>$lat,'Longitude'=>$lon];
}

function llama_state_park_yes_no(mixed $value): ?string {
    return match(strtolower(trim((string)$value))) {'yes','y'=>'Yes','no','n'=>'No',default=>null};
}

/** Do not turn a loop's count into invented campsite numbers or coordinates.
 * A campsite row must be a mapped guest site with an explicit identity. */
function llama_state_park_rows(string $state,array $source,array $features,string $parkId): array {
    $places=[];$sites=[];$held=[];$title='';$warnings=[];
    foreach ($features as $feature) {
        $a=$feature['attributes']??[];
        if ((string)($a[$source['id']]??'')!==$parkId) continue;
        $name=trim((string)($a[$source['name']]??''));
        if ($name==='') continue;
        if ($title!=='' && $name!==$title) throw new RuntimeException('State source returned conflicting park identities.');
        $title=$name;
        $point=llama_state_park_point($feature);
        if (!$point) {$held[]='A source record had no usable coordinate.';continue;}
        $sourceId=(string)($a['GlobalID']??$a['OBJECTID']??'');
        if ($state==='colorado') {
            $type=(int)($a['FAC_TYPE']??0);
            $label=trim((string)($a['FAC_NAME']??''));
            if (in_array($type,[1070,1130,1220],true)) {
                $places[]=['label'=>$label?:$name,'point'=>$point,'source_id'=>$sourceId,'count'=>$a['SITE_COUNT']??null];
                continue;
            }
            if ($type!==1072 || !preg_match('/^(?:Site\s+)?([A-Za-z]?[0-9][A-Za-z0-9-]{0,20})$/iD',$label,$match)) {
                $held[]='Unnamed or non-guest facility: '.$label;continue;
            }
            $site=['Record type'=>'Campsite','Site number'=>$match[1],'Parent place'=>$name,'Source ID'=>$sourceId]+$point;
            if (($ada=llama_state_park_yes_no($a['HANDI_ACCESS']??null))!==null) $site['ADA site']=$ada;
        } else {
            $type=trim((string)($a['TYPE']??''));
            $code=trim((string)($a['SITE_ID']??''));
            $restricted=trim((string)($a['RESTRICTED_USE']??''));
            if (!in_array($type,['RV','RV/Tent','Tent','Primitive','Group','Equestrian','Boat','Camping Platform'],true)
                || $code==='' || !preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._-]{0,63}$/D',$code)
                || preg_match('/\d\s*[-–]\s*(?:[A-Za-z]*\s*)?\d/u',$code)
                || ($restricted!=='' && !in_array(strtolower($restricted),['no','n','none','false','not restricted','unrestricted'],true))) {
                $held[]='Held non-guest, restricted or unidentified site: '.$code.' '.$type;continue;
            }
            $site=['Record type'=>'Campsite','Site number'=>$code,'Parent place'=>$name,'Source ID'=>$sourceId,
                'Source campground or loop'=>$a['CAMP_NAME']??'','Source site type'=>$type,'Source surface'=>$a['SURFACE']??'',
                'Source reservable'=>$a['RESERVABLE']??'','Source fire pit'=>$a['FIRE_PIT']??'']+$point;
            foreach (['WATER_SERV'=>'Water hookup','SEWER_SERV'=>'Sewer hookup','PICNIC_TAB'=>'Picnic table'] as $key=>$column)
                if (($answer=llama_state_park_yes_no($a[$key]??null))!==null) $site[$column]=$answer;
            $electric=trim((string)($a['ELEC_SERV']??''));
            if (in_array($electric,['30A','50A'],true)) $site['Electric service']=$electric;
            elseif (strcasecmp($electric,'N')===0) $site['Electric service']='none';
            if (strcasecmp((string)($a['ACCESSIBILITY']??''),'ADA')===0) $site['ADA site']='Yes';
            if (($a['SITE_ACCES']??'')==='Back-In') $site['Back in site']='Yes';
            if (($a['SITE_ACCES']??'')==='Pull-Thru') $site['Pull through site']='Yes';
            if (in_array($type,['RV','RV/Tent'],true)) $site['RV suitable']='Yes';
            if (in_array($type,['Tent','RV/Tent'],true)) $site['Tent camping suitable']='Yes';
        }
        // The canonical importer matches Site number within a Place. Hold
        // repeated identifiers across loops rather than silently combining them.
        $key=mb_strtolower(ltrim((string)$site['Site number'],'0'));
        $sites[$key][]=$site;
    }
    $unique=[];
    foreach ($sites as $same) {
        if (count($same)!==1) {$held[]='Repeated site identifier across source records: '.$same[0]['Site number'];continue;}
        $unique[]=$same[0];
    }
    if ($title==='') throw new RuntimeException('No matching mapped campground or site records were returned.');
    usort($places,static fn($a,$b)=>strnatcasecmp($a['label'],$b['label']));
    usort($unique,static fn($a,$b)=>strnatcasecmp($a['Site number'],$b['Site number']));
    if ($state==='colorado' && !$unique) $warnings[]='The GIS feed has no individually identified guest Sites. Official numbered inventory may be available separately; counts are not Site numbers.';
    if ($state==='florida') $warnings[]='Park/source point is a mapped guest campsite, not a confirmed campground entrance. Review the Place pin before publication.';
    if ($held) $warnings[]=count($held).' ambiguous, non-guest or restricted source records held. They will not be published.';
    return ['name'=>$title,'places'=>$places,'sites'=>$unique,'held'=>$held,'warnings'=>$warnings];
}

function llama_state_park_inspect(string $state,string $parkId,?callable $fetch=null): array {
    $source=llama_state_park_sources()[$state]??null;
    if (!$source || !preg_match('/^[A-Za-z0-9_-]{1,24}$/D',$parkId)) throw new InvalidArgumentException('Choose a park from the selected state.');
    $data=llama_state_park_query($source,[
        'where'=>$source['where']." AND ".$source['id']."='".$parkId."'",
        'outFields'=>$source['fields'],'returnGeometry'=>'true','outSR'=>4326,
        'orderByFields'=>'OBJECTID','resultRecordCount'=>500,
    ],$fetch);
    if (!empty($data['exceededTransferLimit'])) throw new RuntimeException('This park has more than 500 source records. Review a smaller official source before importing.');
    return llama_state_park_rows($state,$source,$data['features'],$parkId)+['park_id'=>$parkId];
}

function llama_state_park_preview(string $state,array $inspection,int $reference,int $offset=0): array {
    $source=llama_state_park_sources()[$state]??null;
    if (!$source) throw new InvalidArgumentException('Choose a supported state.');
    $rows=[];$name=$inspection['name'];
    $warnings=$inspection['warnings'];
    $point=null;$pointLabel='';
    if ($reference>=0) {
        if ($inspection['places']) {
            $ref=$inspection['places'][$reference]??null;
            if (!$ref) throw new InvalidArgumentException('Choose a mapped campground reference.');
            $point=$ref['point'];$pointLabel=$ref['label'];
        } else {
            $ref=$inspection['sites'][$reference]??null;
            if (!$ref) throw new InvalidArgumentException('Choose a mapped campsite reference.');
            $point=['Latitude'=>$ref['Latitude'],'Longitude'=>$ref['Longitude']];$pointLabel='Site '.$ref['Site number'].' (provisional campground reference)';
        }
    }
    if ($point) $rows[]=llama_import_source_row(['Record type'=>'Campground','Campground name'=>$name,'State'=>$source['state'],
        'Land manager'=>$source['agency'],'Source point'=>$pointLabel]+$point,'State data: '.$pointLabel);
    if ($offset<0 || $offset%250!==0 || ($offset>0 && $offset>=count($inspection['sites']))) throw new InvalidArgumentException('Choose an available Site batch.');
    if (count($inspection['sites'])>250) $warnings[]='Use the State Parks Importer to review the next batch after saving this one.';
    foreach (array_slice($inspection['sites'],$offset,250) as $site) {
        $row=llama_import_source_row($site,'State data Site '.$site['Site number']);
        $row['state_park_mapped_point']=true;
        $rows[]=$row;
    }
    if (!$rows && $reference===-1 && !empty($inspection['official']['site_rows'])) {
        // Existing-only allows official numbered Sites even when GIS has no
        // individual points. A new Place still needs an explicit mapped pin.
        $rows[]=llama_import_source_row(['Record type'=>'Campground','Campground name'=>$name,'State'=>$source['state'],
            'Land manager'=>$source['agency']],'Existing campground identity');
    }
    if (!$rows) throw new InvalidArgumentException('Choose an official mapped Place reference or an existing Place with identified Sites.');
    $label=$source['url'].'/query?'.http_build_query(['where'=>$source['id']."='".$inspection['park_id']."'",'outFields'=>$source['fields'],'outSR'=>4326,'f'=>'json'],'','&',PHP_QUERY_RFC3986);
    return ['kind'=>'State park GIS','label'=>$label,'sha256'=>hash('sha256',json_encode([$state,$name,$rows],JSON_THROW_ON_ERROR)),
        'rows'=>$rows,'warnings'=>$warnings,'links'=>[],'text'=>''];
}
