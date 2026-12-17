<?php
declare(strict_types=1);

require_once __DIR__ . '/ridb-normalization.php';

/** Explicit shared amenities in an official facility description. Do not
 * infer Site equipment, availability from silence or an amenity from an
 * attraction, activity, conditional statement or nearby facility. */
function llama_ridb_place_amenity_patterns(): array
{
    return [
        ['(?:flush toilets?|flush restrooms?|restrooms? with flush toilets?|accessible flush toilets?)','amenity_toilets','flush'],
        ['(?:(?:(?:wheelchair|ada)[ -])?accessible )?(?:vault|pit) (?:toilets?|restrooms?)','amenity_toilets','pit'],
        ['(?:portable toilets?|porta[- ]pott(?:y|ies))','amenity_toilets','portable'],
        ['(?:drinking|potable) water','amenity_potable_water','1'],
        ['(?:hot |heated |coin[- ]operated )?showers?(?: facilities)?','amenity_showers','1'],
        ['(?:rv |sanitary |sewage )?dump stations?','amenity_dump_station','1'],
        ['(?:group |covered )?picnic (?:shelters?|pavilions?)','amenity_picnic_shelter','1'],
        ['(?:trash (?:bins|cans|collection|service)|dumpsters?|garbage (?:collection|cans|bins))','amenity_trash','1'],
        ['(?:free )?wi[- ]?fi','amenity_wifi','1'],
        ['(?:laundry(?: facilities| rooms?)?|laundromats?)','amenity_laundry','1'],
        ['(?:dish[- ]?washing (?:stations?|sinks?))','amenity_dishwashing_station','1'],
        ['playgrounds?','amenity_playground','1'],
        ['(?:dog parks?|designated off[- ]leash dog areas?)','amenity_dog_park','1'],
        ['amphitheat(?:er|re)s?','amenity_amphitheater','1'],
        ['fishing piers?','amenity_fishing_pier','1'],
        ['(?:camp|campground) stores?','amenity_camp_store','1'],
        ['(?:(?:wheelchair|ada)[- ])?accessible (?:(?:flush|vault|pit|portable) )?(?:restrooms?|toilets?)','amenity_accessible_restrooms','1'],
    ];
}

// Match actual equipment, independently of campfire permission or bans.
function llama_camp_ring_value(string $item, bool $developed): ?string
{
    if (preg_match('/^(?:no (?:metal )?(?:camp)?fire[- ]?rings?|(?:rock|stone) (?:camp)?fire rings? only)$/iD',$item)) return '0';
    if (preg_match('/^(?:metal|steel|cast[- ]iron) (?:camp)?fire[- ]?(?:rings?|pits?)$/iD',$item)) return '1';
    return $developed && preg_match('/^(?:camp)?fire[- ]?rings?(?: with (?:a )?(?:grills?|grates?))?$/iD',$item) ? '1' : null;
}

function llama_camp_site_equipment(string $text,bool $developed): array
{
    if (!preg_match('/^(?:(?:each|every|all) (?:camp\s*)?sites? (?:has|have|includes?|offers?|comes? with|(?:is|are) (?:equipped|provided) with)|(?:camp\s*)?sites? (?:include|have|come with|are equipped with)) (.+?)[.!]?$/iD',$text,$m)
        || preg_match('/\b(?:except|some|most|may|unless|loop|excluding|select|shared|communal|nearby|outside|limited|seasonal|sometimes|removed|but|or|not|without)\b/i',$m[1])) return [];
    $out=[];
    foreach (preg_split('/\s*,\s*|\s+(?:and|&|as well as)\s+/i',$m[1])?:[] as $item) {
        $item=preg_replace('/^(?:and\s+)?(?:(?:a|an|the)\s+)?/i','',trim($item));
        if (preg_match('/^picnic tables?$/iD',$item)) $out['amenity_picnic_table']='1';
        $ring=llama_camp_ring_value($item,$developed);
        if ($ring!==null) {
            if (isset($out['amenity_fire_ring']) && $out['amenity_fire_ring']!==$ring) return [];
            $out['amenity_fire_ring']=$ring;
        }
        if (preg_match('/^tent pads?$/iD',$item)) $out['tent_pad']='1';
    }
    return $out;
}

function llama_ridb_place_amenity_rows(string $text,bool $developed=true): array
{
    $patterns = llama_ridb_place_amenity_patterns();
    $rows = [];
    $blocked = [];
    foreach (preg_split('/(?<=[.!?])\s+|\n+/u',$text) ?: [] as $sentence) {
        $sentence = trim($sentence);
        if (strlen($sentence)<4 || strlen($sentence)>400) continue;
        // A conflicting or qualified mention in the same source is not an
        // unconditional positive. It also blocks earlier positive matches.
        if (preg_match('/\b(?:no|not|without|unavailable|closed|except|unless|seasonal(?:ly)?|sometimes|may|might|only|limited|out of service)\b/i',$sentence)) {
            if (preg_match('/\b(?:camp)?fire[- ]?rings?\b/i',$sentence)) $blocked['amenity_fire_ring']=true;
            if (preg_match('/\bpicnic tables?\b/i',$sentence)) $blocked['amenity_picnic_table']=true;
            foreach ($patterns as [$pattern,$key,$value]) {
                if (preg_match('~\b(?:'.$pattern.')\b~i',$sentence)) $blocked[$key]=true;
            }
            continue;
        }
        if (preg_match('/\b(?:nearby|off[- ]site|outside|private|adjacent|neighboring|neighbouring|each (?:camp)?site|every (?:camp)?site|(?:individual|specific) (?:camp)?sites?)\b/i',$sentence)) continue;
        $line = rtrim($sentence,".!");
        $list = null;
        if (preg_match('~^(?:(?:(?:the |this )?campground(?:[\'’]s)? |(?:shared|on[- ]site) )?(?:amenities|facilities)(?: (?:at|in) (?:the |this )?campground)?\s*(?:include(?:s)?\b|are\b|:)\s*|(?:(?:the|this) )?(?:campground|facility|it) (?:offers|provides|has|includes|features)\s+)(.+)$~iuD',$line,$m)) {
            $list = $m[1];
        } elseif (preg_match('~^(.+?)\s+(?:(?:is|are)\s+)?(?:provided|available)(?:\s+(?:at (?:the |this )?campground|on[- ]site|for campers|on a first[- ]come,? first[- ]served basis))?$~iD',$line,$m)) {
            $list = $m[1];
        } elseif (preg_match('~^(?:flush|pit|vault|portable) toilets?$~iD',$line)) {
            // Preserve simple explicit toilet-type passages.
            $list = $line;
        }
        if ($list===null) {
            // Also accept standalone facility bullets and plain lists. Each
            // item must match in full, never just a keyword in a paragraph.
            if (preg_match('/[?!:]|\b(?:bring|pack|require|prohibited|removed|lack|caution|trail|area)\b/i',$line)) continue;
            $list=$line;
        }
        foreach (preg_split('/\s*[,;•]\s*|\s+(?:and|&|as well as)\s+/iu',$list) ?: [] as $item) {
            // Oxford commas split "and X" into a separate item.
            $item = preg_replace('/^(?:and\s+)?(?:(?:a|an|the|shared|communal|public)\s+)*/i','',trim($item)) ?? '';
            if (preg_match('/^picnic tables?$/iD',$item)) $rows['amenity_picnic_table']['1']??=['key'=>'amenity_picnic_table','value'=>'1','evidence'=>$sentence];
            if (llama_camp_ring_value($item,$developed)==='1') $rows['amenity_fire_ring']['1']??=['key'=>'amenity_fire_ring','value'=>'1','evidence'=>$sentence];
            foreach ($patterns as [$pattern,$key,$value]) {
                if (preg_match('~^(?:'.$pattern.')$~iD',$item)) {
                    $rows[$key][$value] ??= ['key'=>$key,'value'=>$value,'evidence'=>$sentence];
                }
            }
        }
    }
    $out = [];
    foreach ($rows as $key=>$values) {
        if (!isset($blocked[$key]) && count($values)===1) $out[]=reset($values);
    }
    return $out;
}

/** Import into the same published Place amenity columns as the questionnaire.
 * The shared source parser above is also used by the free Research Scout.
 */
function llama_camp_amenity_text(string $html): string
{
    $text = preg_replace('~<(script|style)\b[^>]*>.*?</\1\s*>~is',' ',$html) ?? '';
    $text = preg_replace('~</?(?:p|div|li|h[1-6]|br|tr)\b[^>]*>~i',"\n",$text) ?? '';
    $text = html_entity_decode(strip_tags($text),ENT_QUOTES|ENT_HTML5,'UTF-8');
    $text = preg_replace('/[ \t\x{00a0}]+/u',' ',$text) ?? '';
    return $text;
}

function llama_ridb_place_amenity_columns(string $html,bool $developed=true): array
{
    $text=llama_camp_amenity_text($html);
    $out = [];
    foreach (llama_ridb_place_amenity_rows($text,$developed) as $row) {
        if ($row['key']==='amenity_toilets') {
            $out['toilets']=1;
            $out['toilet_type']=$row['value'];
        } else {
            $out[substr($row['key'],strlen('amenity_'))]=1;
        }
    }
    if (isset($out['accessible_restrooms'])) {
        $out['toilets']=1;
        $out['toilet_type']??='present_unknown_type';
    }
    return $out;
}

/** RIDB repeats campground amenity listings in individual campground Site
 * ATTRIBUTES rows (e.g. Accessible Restrooms = Accessible Restrooms).
 * Accept exact amenity identities and explicit positive values, not arbitrary
 * nonempty strings, Site water/electric hookups or private lodging bathrooms.
 * A Site-level negative never proves a campground-wide absence.
 */
function llama_ridb_place_amenity_attribute_columns(array $rows): array
{
    $out=[];
    $toiletTypes=[];
    foreach ($rows as $row) {
        $name=llama_ridb_normalization_key((string)($row['attribute_name']??''));
        $value=llama_ridb_normalization_key((string)($row['attribute_value']??''));
        if ($name==='' || $value==='') continue;
        $label=strtolower($name);
        $positive=$value===$name || rtrim($value,'S')===rtrim($name,'S') || in_array($value,['YES','Y','TRUE','1','AVAILABLE','PRESENT'],true)
            || (ctype_digit($value) && (int)$value>0);
        if (!$positive) {
            // Generic restroom attributes can carry an explicit type.
            if (in_array($name,['TOILETS','TOILET','RESTROOMS','RESTROOM'],true)
                && in_array($value,['FLUSH TOILETS','FLUSH TOILET','FLUSH','VAULT TOILETS','VAULT TOILET','VAULT','PIT TOILETS','PIT TOILET','PIT','PORTABLE TOILETS','PORTABLE TOILET','PORTABLE'],true)) {
                $label=strtolower($value);
                if (in_array($value,['FLUSH','VAULT','PIT','PORTABLE'],true)) $label.=' toilets';
            } else continue;
        }
        // Provider attributes may include a harmless plural or known
        // availability qualifier; do not turn seasonal water into year-round.
        if (in_array($name,['DRINKING WATER PEAK SEASON','POTABLE WATER SEASONAL','DRINKING WATER SEASONAL'],true)) {
            $out['potable_water']=2;
            continue;
        }
        if ($name==='DRINKING WATER HAND PUMP') $label='drinking water';
        if (in_array($name,['FLUSH TOILETS SEASONAL','FLUSH TOILET SEASONAL'],true)) continue;
        if (preg_match('/^(?:accessible|ada accessible) (?:flush |vault |pit |portable )?(?:restrooms?|toilets?)$/D',$label)) {
            $out['accessible_restrooms']=1;
            $out['toilets']=1;
        }
        if (preg_match('/^(?:restrooms?|toilets?|bathrooms?)$/D',$label)) $out['toilets']=1;
        foreach (llama_ridb_place_amenity_patterns() as [$pattern,$key,$answer]) {
            if (!preg_match('~^(?:'.$pattern.')$~iD',$label)) continue;
            if ($key==='amenity_toilets') {
                $out['toilets']=1;
                $toiletTypes[$answer]=true;
            } else {
                $column=substr($key,strlen('amenity_'));
                if ($column==='potable_water' && ($out[$column]??null)===2) continue;
                $out[$column]=1;
            }
        }
    }
    if (isset($out['toilets'])) $out['toilet_type']=count($toiletTypes)===1?array_key_first($toiletTypes):'present_unknown_type';
    return $out;
}

/** Site defaults from a campground's own facilities description. Keep
 * a campground amenity list separate from a promise about every Site. */
function llama_camp_site_defaults(string $html,bool $developed): array
{
    $text=llama_camp_amenity_text($html);
    $choices=[];
    foreach (preg_split('/(?<=[.!?])\s+|\n+/u',$text)?:[] as $line) {
        foreach (llama_camp_site_equipment(trim($line),$developed) as $key=>$value) $choices[$key][$value]=true;
    }
    $defaults=[];
    foreach (['amenity_fire_ring'=>'Fire Ring','amenity_picnic_table'=>'Picnic Table','tent_pad'=>'Tent Pad'] as $key=>$name) {
        if (count($choices[$key]??[])!==1) continue;
        $value=(string)array_key_first($choices[$key]);
        $pattern=match($key) {
            'amenity_fire_ring'=>'(?:camp)?fire[- ]?rings?', 'tent_pad'=>'tent pads?',default=>'picnic tables?',
        };
        if ($value==='1' && preg_match('~\b(?:no|except|without|lack|removed|rock|stone|not all|only some)\b[^.!?\n]{0,65}\b'.$pattern.'\b|\b'.$pattern.'\b[^.!?\n]{0,35}\b(?:removed|unavailable|except|only at)\b~i',$text)) continue;
        $defaults[]=['attribute_name'=>$name,'attribute_value'=>$value==='1'?'Yes':'No'];
    }
    return $defaults;
}

function llama_camp_overnight_site(string $type,string $use): bool
{
    return in_array(strtolower(trim($use)),['','overnight'],true)
        && preg_match('/\b(?:standard|tent|rv|equestrian|camping|walk[- ]to|hike[- ]to|primitive|group)\b/i',$type)
        && !preg_match('/cabin|yurt|shelter|management|picnic|day.use|lodge|house|platform only/i',$type);
}
