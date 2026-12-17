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
        ['(?:vault toilets?|pit toilets?|vault restrooms?|accessible (?:vault|pit) toilets?)','amenity_toilets','pit'],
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
        ['(?:accessible|ada[- ]accessible) (?:(?:flush|vault|pit|portable) )?(?:restrooms?|toilets?)','amenity_accessible_restrooms','1'],
    ];
}

function llama_ridb_place_amenity_rows(string $text): array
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
            foreach ($patterns as [$pattern,$key,$value]) {
                if (preg_match('~\b(?:'.$pattern.')\b~i',$sentence)) $blocked[$key]=true;
            }
            continue;
        }
        if (preg_match('/\b(?:nearby|off[- ]site|outside|private|adjacent|neighboring|neighbouring|each (?:camp)?site|every (?:camp)?site|(?:individual|specific) (?:camp)?sites?)\b/i',$sentence)) continue;
        $line = rtrim($sentence,".!");
        $list = null;
        if (preg_match('~^(?:(?:(?:the |this )?campground(?:[\'’]s)? |(?:shared|on[- ]site) )?(?:amenities|facilities)(?: (?:at|in) (?:the |this )?campground)?\s*(?:include(?:s)?\b|are\b|:)\s*|(?:the|this) (?:campground|facility) (?:offers|provides|has)\s+)(.+)$~iuD',$line,$m)) {
            $list = $m[1];
        } elseif (preg_match('~^(.+?)\s+(?:(?:is|are)\s+)?(?:provided|available)(?:\s+(?:at (?:the |this )?campground|on[- ]site|for campers|on a first[- ]come,? first[- ]served basis))?$~iD',$line,$m)) {
            $list = $m[1];
        } elseif (preg_match('~^(?:flush|pit|vault|portable) toilets?$~iD',$line)) {
            // Preserve simple explicit toilet-type passages.
            $list = $line;
        }
        if ($list===null) continue;
        foreach (preg_split('/\s*,\s*|\s+(?:and|as well as)\s+/i',$list) ?: [] as $item) {
            // Oxford commas split "and X" into a separate item.
            $item = preg_replace('/^(?:and\s+)?(?:(?:a|an|the|shared|communal|public)\s+)*/i','',trim($item)) ?? '';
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
function llama_ridb_place_amenity_columns(string $html): array
{
    $text = preg_replace('~<(script|style)\b[^>]*>.*?</\1\s*>~is',' ',$html) ?? '';
    $text = preg_replace('~</?(?:p|div|li|h[1-6]|br|tr)\b[^>]*>~i',"\n",$text) ?? '';
    $text = html_entity_decode(strip_tags($text),ENT_QUOTES|ENT_HTML5,'UTF-8');
    $text = preg_replace('/[ \t\x{00a0}]+/u',' ',$text) ?? '';
    $out = [];
    foreach (llama_ridb_place_amenity_rows($text) as $row) {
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
