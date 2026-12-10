<?php
declare(strict_types=1);

require_once __DIR__.'/place-report.php';
require_once __DIR__.'/resources.php';
require_once __DIR__.'/research-scout-pilot.php';

/** Deterministic mapping only. A column's meaning must be explicit, and the
 * actual canonical registry owns validation, units and reporting scope. */
function llama_import_review_token(string $text): string
{
    return strtolower(preg_replace('/[^a-zA-Z0-9]/','',$text)??'');
}

function llama_import_review_aliases(): array
{
    static $cache=null;
    if ($cache!==null) return $cache;
    $aliases=[
        'name'=>['campground name','camping area name','property name','place name','camp name','name'],
        'type'=>['place type','camping type','record type','type'],
        'latitude'=>['latitude','geometry latitude','lat'],
        'longitude'=>['longitude','geometry longitude','lon','lng'],
        'state'=>['state','state abbreviation'],
        'city'=>['city','nearest town','nearest city'],
        'county'=>['county'],
        'land_manager'=>['land manager','managing agency','land management agency','operator'],
        'land_type'=>['land type','land designation'],
        'contact_website_url'=>['official website','website'],
        'contact_reservations_url'=>['reservation url','reservations link','booking url'],
        'contact_phone'=>['phone','phone number','contact phone'],
        'contact_email'=>['email','email address','contact email'],
        'campsite_count'=>['reported total sites','total campsites','total sites','number of campsites'],
        'site_number'=>['site number','site code','site identifier','campsite number','campsite'],
        'site_loop'=>['loop','site loop'],
        'site_type_of_use'=>['type of use','site type of use'],
        'max_people'=>['max people','maximum people','maximum occupants','max occupants'],
        'vehicle_capacity'=>['max vehicles','maximum vehicles','vehicle capacity'],
        'site_length_feet'=>['site length ft','site length feet'],
        'site_width_feet'=>['site width ft','site width feet'],
        'parking_length_feet'=>['driveway length ft','parking length ft','driveway length feet'],
        'tent_pad_length_feet'=>['tent pad length ft','tent pad length feet'],
        'tent_pad_width_feet'=>['tent pad width ft','tent pad width feet'],
        'overhead_clearance_feet'=>['overhead clearance ft','overhead clearance feet'],
        'parking_clearance_feet'=>['parking clearance ft','parking clearance feet'],
        'max_combined_length_feet'=>['max combined length ft','maximum combined length feet'],
        'max_motorhome_length_feet'=>['max motorhome length ft','maximum motorhome length feet'],
        'max_trailer_length_feet'=>['max trailer length ft','maximum trailer length feet'],
        'parking_surface'=>['parking surface','driveway surface'],
        'site_accessible'=>['officially marked accessible site','ada site','site accessible'],
        'hookup_electric_service'=>['electric hookup service','electrical hookup','electric service','amperage'],
        'hookup_water'=>['water hookup','water hookup at site'],
        'hookup_sewer'=>['sewer hookup','sewer hookup at site'],
        'reservation_required'=>['reservation required','reservations required'],
        'reservation_fee'=>['reservation fee','booking fee','reservation booking fee'],
        'membership_required'=>['membership required'],
        'membership_fee'=>['membership fee'],
        'check_in_required'=>['check in required'],
        'check_out_required'=>['check out required'],
        'check_in_begins'=>['check in begins','check in time'],
        'checkout_ends'=>['check out ends','check out time','checkout time'],
        'stay_limit_days'=>['stay limit days','maximum stay days','max stay days'],
        'generator_restrictions'=>['generator restrictions'],
        'generator_quiet_hours_begin'=>['generator quiet hours begin'],
        'generator_quiet_hours_end'=>['generator quiet hours end'],
        'place_quiet_hours_begin'=>['place quiet hours begin','quiet hours begin','quiet hours start'],
        'place_quiet_hours_end'=>['place quiet hours end','quiet hours end'],
        'entrance_facility_fee'=>['entrance fee','day use fee'],
        'parking_fee'=>['parking fee'],
        'contact_mailing_address'=>['official address','mailing address'],
        'membership_url'=>['membership website','membership url'],
        'overnight_camping_allowed'=>['overnight camping allowed','overnight stay permitted'],
        'dispersed_camping_allowed'=>['dispersed camping permitted','dispersed camping allowed'],
        'designated_sites_only'=>['designated sites only'],
        'pets_allowed'=>['pets allowed','pets permitted','pet friendly'],
        'dogs_required_to_be_leashed'=>['leash required','dogs require leash','dogs must be leashed'],
        'food_storage_required'=>['food storage required'],
        'pack_it_in_pack_it_out'=>['pack it in pack it out','pack out trash required'],
        'residential_use_prohibited'=>['residential use prohibited'],
        'campfire_allowed'=>['campfires allowed','campfire allowed'],
        'collecting_firewood'=>['firewood collection allowed','collecting firewood'],
        'drone_use_legal'=>['drone use allowed'],
        'target_shooting_allowed'=>['target shooting allowed'],
        'place_charcoal_grills_allowed'=>['charcoal grills allowed','charcoal grills'],
        'place_propane_fire_pits_allowed'=>['propane fire pits allowed','propane fire pits'],
        'place_alcohol_permitted'=>['alcohol allowed','alcohol permitted'],
        'place_quiet_hours'=>['quiet hours required','quiet hours enforced'],
        'generator_prohibited'=>['generators prohibited','generator use prohibited'],
        'generator_quiet_hours'=>['generator quiet hours required'],
        'generator_run_restrictions'=>['generator runtime restrictions'],
        'generator_max_run_hours'=>['maximum generator run hours','generator max run hours'],
        'parking_entrance_required'=>['entrance or parking fee required'],
        'parking_entrance_fee'=>['combined entrance parking fee'],
        'current_fire_restrictions_url'=>['current fire restrictions url'],
        'place_open_year_round'=>['open year round','normally open year round'],
        'place_open_24_hours'=>['open 24 hours','normally open 24 hours'],
        'place_opening_time'=>['normal daily opening time','place opening time'],
        'place_closing_time'=>['normal daily closing time','place closing time'],
        'place_entrance_gate'=>['place gated','entrance gate present'],
        'place_gate_access_type'=>['place gate access type'],
        'place_gate_opening_time'=>['place gate opening time'],
        'place_gate_closing_time'=>['place gate closing time'],
        'winter_access'=>['winter access'],
        'seasonal_closure'=>['seasonal closure'],
        'road_surface'=>['access road surface','road surface'],
        'road_width'=>['road width'],
        'approach_road_type'=>['approach road type','access road type'],
        'approach_permit_required'=>['road access permit required'],
        'approach_fee_required'=>['road access fee required'],
        'approach_road_fee'=>['road access fee'],
        'approach_gate_present'=>['approach road gated','approach gate present'],
        'approach_gate_access_type'=>['approach gate access type'],
        'approach_gate_opens'=>['approach gate opening time'],
        'approach_gate_closes'=>['approach gate closing time'],
        'approach_turnaround_available'=>['approach turnaround available'],
        'approach_winter_maintenance'=>['winter road maintenance'],
        'approach_snow_chains'=>['snow chains'],
        'sedan_accessible'=>['sedan accessible'],
        'high_clearance_recommended'=>['high clearance recommended'],
        'four_wheel_drive_recommended'=>['4wd recommended','four wheel drive recommended'],
        'water_crossings'=>['water crossings'],
        'parking_grade'=>['parking grade','driveway grade'],
        'parking_size'=>['parking size'],
        'capacity_size_rating'=>['capacity size rating'],
        'tent_pad'=>['tent pad present','tent pad'],
        'site_hookups_available'=>['site hookups available','hookups at this site'],
        'trailer_suitable'=>['trailer suitable'],
        'rv_suitable'=>['rv suitable','rv trailer suitable'],
        'tent_camping_suitable'=>['tent camping suitable'],
        'turnaround_space'=>['turnaround at site','site turnaround space'],
        'pull_through'=>['pull through site','pull through'],
        'back_in'=>['back in site','back in'],
        'leveling_required'=>['leveling required'],
        'site_potable_water'=>['potable water at site','site drinking water'],
        'site_lake_access'=>['direct lake access at site'],
        'site_river_access'=>['direct river access at site'],
        'site_trail_access'=>['direct trail access at site'],
        'amenity_fire_ring'=>['metal fire ring','fire ring at site'],
        'amenity_grill'=>['grill at site','barbecue at site'],
        'amenity_picnic_table'=>['picnic table at site','picnic table'],
        'amenity_bear_box'=>['bear box at site','bear box'],
        'amenity_lantern_post'=>['lantern post at site','lantern post'],
        'amenity_toilets'=>['shared toilet type','shared toilets','restroom type'],
        'amenity_potable_water'=>['shared potable water','shared drinking water'],
        'amenity_trash'=>['shared trash service','trash collection'],
        'amenity_recycling'=>['shared recycling'],
        'amenity_showers'=>['shared showers'],
        'amenity_laundry'=>['shared laundry'],
        'amenity_wifi'=>['shared wifi','campground wifi'],
        'amenity_dump_station'=>['dump station','rv dump station'],
        'amenity_electricity'=>['shared electrical service'],
        'amenity_amphitheater'=>['shared amphitheater','amphitheater'],
        'amenity_playground'=>['shared playground','playground'],
        'amenity_picnic_shelter'=>['shared picnic shelter','picnic pavilion'],
        'amenity_fishing_pier'=>['shared fishing pier','fishing pier'],
        'amenity_lake_access'=>['shared lake access'],
        'amenity_river_access'=>['shared river access'],
        'amenity_trailhead'=>['shared trailhead'],
        'amenity_trailhead_parking'=>['trailhead parking'],
        'amenity_accessible_restrooms'=>['accessible shared restrooms','accessible restrooms'],
        'amenity_dog_park'=>['dog park','designated dog park'],
        'amenity_campground_host'=>['camp host','campground host'],
        'amenity_camp_store'=>['camp store','camp store available'],
    ];
    // Canonical keys do not require a hand-maintained synonym list.
    foreach (['place','site'] as $scope) foreach (llama_report_questions_for_scope($scope,true) as $key=>$field) {
        if (llama_research_inventory_question($field,$scope) || in_array($key,['land_type','land_manager'],true)) $aliases[$key]??=[];
    }
    return $cache=$aliases;
}

function llama_import_review_coordinate(string $raw,bool $latitude): ?float
{
    $raw=trim($raw);
    if (preg_match('/^([+-]?\d+(?:\.\d+)?)\s*°?\s*([NSEW])$/iuD',$raw,$m)) {
        $direction=strtoupper($m[2]);
        if (($latitude && !in_array($direction,['N','S'],true)) || (!$latitude && !in_array($direction,['E','W'],true))) return null;
        if ((float)$m[1]<0 && in_array($direction,['N','E'],true)) return null;
        $raw=(string)(abs((float)$m[1])*(in_array($direction,['S','W'],true)?-1:1));
    }
    if (!is_numeric($raw) || !is_finite((float)$raw) || abs((float)$raw)>($latitude?90:180)) return null;
    return round((float)$raw,7);
}

/** Convert exact choice labels or explicit unit spellings, never free-form
 * prose or subjective ratings. A bare fee or length with no units stays held. */
function llama_import_review_value(array $field,string $raw): array
{
    $value=trim($raw);
    if (in_array(strtolower($value),['unknown','not reported','n/a','null','not applicable','unspecified'],true)
        || (strcasecmp($value,'not available')===0 && $field['key']!=='amenity_toilets')) {
        throw new InvalidArgumentException('Not an explicit answer.');
    }
    // Preserve the exact source text as evidence; only normalize closed,
    // unqualified spellings with an equivalent canonical meaning.
    if ($field['key']==='amenity_toilets' && $field['type']==='select') {
        $value=match(strtolower($value)) {
            'yes','present','available'=>'present_unknown_type',
            'no','none','not available'=>'no',
            'vault toilet','vault toilets','pit toilets'=>'pit',
            'flush toilets'=>'flush','portable toilets'=>'portable',
            default=>$value,
        };
    }
    if ($field['type']==='permission' || in_array($field['key'],[
        'overnight_camping_allowed','dispersed_camping_allowed','campfire_allowed','collecting_firewood',
        'drone_use_legal','target_shooting_allowed','place_charcoal_grills_allowed','place_propane_fire_pits_allowed',
    ],true)) {
        $value=match(strtolower($value)) {
            'yes','allowed','permitted'=>'1','no','prohibited','not allowed','not permitted'=>'0',
            'permit required'=>'2','conditional'=>'3',default=>$value,
        };
    }
    if (in_array($field['type'],['tri','checkbox'],true)) {
        $value=match(strtolower($value)) {
            'yes','true','1'=>'1',
            'no','false','0'=>'0',
            default=>$value,
        };
    } elseif (($field['format']??'')==='currency') {
        // Canonical fees are USD. Do not treat ranges, rates, or other
        // currencies as a flat charge.
        if (strcasecmp($value,'free')===0 || strcasecmp($value,'no charge')===0) $value='0';
        elseif (preg_match('/^(?:USD\s*|\$\s*)?(\d+(?:\.\d{1,2})?)$/iD',$value,$m)) $value=$m[1];
        else throw new InvalidArgumentException('Fee amount or billing basis requires review.');
    } elseif (($field['measurement_unit']??'')==='ft' || str_ends_with($field['key'],'_feet')) {
        if (preg_match('/^(\d+(?:\.\d{1,2})?)\s*(?:ft\.?|feet|foot)$/iD',$value,$m)) $value=$m[1];
    } elseif (($field['measurement_unit']??'')==='days') {
        if (preg_match('/^(\d+)\s*days?$/iD',$value,$m)) $value=$m[1];
    }
    if ($field['key']==='type') {
        // A generic campground is not proof that it is developed.
        $value=match(strtolower($value)) {
            'campground','camping area'=>'camping-area',
            'rv park'=>'rv-park-resort',
            default=>$value,
        };
    }
    if ($field['key']==='hookup_electric_service') {
        // Exact individual ratings only; do not turn alternatives into
        // combined service or imply 30A from a 50A listing.
        if (preg_match('/^(30|50)\s*(?:a|amps?|amperes?)$/iD',$value,$m)) $value=$m[1].'a';
        if (preg_match('/^15\s*\/\s*20\s*(?:a|amps?)$/iD',$value)) $value='20a';
    }
    if ($field['type']==='select') {
        foreach ((array)($field['options']??[]) as $key=>$label) {
            if (strcasecmp($value,(string)$key)===0 || strcasecmp($value,(string)$label)===0) {
                $value=(string)$key;break;
            }
        }
    }
    if ($field['type']==='multiselect') {
        $value=llama_research_proposal_input($field,$value);
    }
    $answer=llama_place_report_parse_answer($field,$value);
    if ($answer['state']!=='answered') throw new InvalidArgumentException('Not an explicit answer.');
    return $answer;
}

/** Recover explicit meanings from old saved text evidence without a paid
 * request. Never interpret a bare amenity name from a CSV header as Yes. */
function llama_import_review_text_value(string $key,string $raw,array $quotes): string
{
    if (!$quotes) return $raw;
    if (in_array($key,['latitude','longitude'],true) && is_numeric($raw)) {
        $directions=[];
        foreach ($quotes as $quote) {
            if (preg_match_all('/([+-]?\d+(?:\.\d+)?)\s*°?\s*([NSEW])(?=\b|\d)/iu',$quote,$matches,PREG_SET_ORDER)) {
                foreach ($matches as $m) {
                    if (abs(abs((float)$m[1])-abs((float)$raw))>.0000001) continue;
                    $d=strtoupper($m[2]);
                    if (($key==='latitude')!==in_array($d,['N','S'],true)) continue;
                    $directions[$d]=true;
                }
            }
        }
        if (count($directions)>1) return 'Conflicting compass directions';
        if ($directions) return $raw.' '.array_key_first($directions);
    }
    $text=strtolower(trim($raw));
    $positive=[
        'amenity_toilets'=>['toilets','restrooms','bathrooms'],
        'amenity_potable_water'=>['drinking water','potable water'],
        'amenity_trash'=>['trash','trash bins','dumpsters'],
        'amenity_showers'=>['showers','shower'],
        'amenity_laundry'=>['laundry','laundry facilities'],
        'amenity_wifi'=>['wifi','wi-fi'],
        'amenity_dump_station'=>['sanitary dump','dump station'],
        'amenity_playground'=>['playground'],
        'amenity_dog_park'=>['dog park','two-acre dog park'],
        'amenity_campground_host'=>['camp host','camp hosts','campground host'],
        'amenity_camp_store'=>['convenience store','camp store'],
    ];
    if (in_array($text,$positive[$key]??[],true)) {
        foreach ($quotes as $quote) {
            if (!is_string($quote) || stripos($quote,$raw)===false || preg_match('/\b(?:no|not|without|unavailable|closed|seasonal|only|except|used to|formerly)\b/i',$quote)) continue;
            return 'yes';
        }
    }
    if ($key==='place_open_year_round' && preg_match('/^open\s+(?:January|February|March|April|May|June|July|August|September|October|November|December)\s+(?:through|to)\s+(?:January|February|March|April|May|June|July|August|September|October|November|December)$/iD',$raw)
        && !preg_match('/January\s+(?:through|to)\s+December/i',$raw)) return 'no';
    return $raw;
}

/** Preserve every mapped field's original column and value; conflicts are
 * held rather than silently replacing one piece of source evidence. */
function llama_import_review_candidate(array $row): array
{
    $kind=(string)($row['kind']??'unclassified');
    $name=trim((string)($row['name']??''));
    $source=(array)($row['fields']??[]);
    $normalized=[];
    foreach ($source as $column=>$value) {
        $normalized[llama_import_review_token((string)$column)][]=['column'=>(string)$column,'raw'=>(string)$value];
    }
    $parent='';$parentValues=[];
    if (in_array($kind,['site','resource'],true)) {
        foreach (['parentplace','parentplacename','parentcampground','parentcampgroundname','campgroundname','propertyname','parentproperty'] as $key) {
            foreach ($normalized[$key]??[] as $item) {
                $value=trim($item['raw']);
                if ($value!=='') $parentValues[$value]=true;
            }
        }
        if (count($parentValues)===1) $parent=(string)array_key_first($parentValues);
    }
    $coords=[];$coordinateColumns=[];
    foreach (['latitude'=>['latitude','geometrylatitude','lat'],'longitude'=>['longitude','geometrylongitude','lon','lng']] as $axis=>$aliases) {
        $values=[];
        foreach ($aliases as $alias) foreach ($normalized[$alias]??[] as $evidence) {
            $coordinateColumns[$evidence['column']]=true;
            $raw=llama_import_review_text_value($axis,$evidence['raw'],$row['text_evidence'][$evidence['column']]??[]);
            $v=llama_import_review_coordinate($raw,$axis==='latitude');
            if ($v===null) {$values['invalid']=null;continue;}
            $values[(string)$v]=$v;
        }
        if (count($values)===1 && !isset($values['invalid']) && reset($values)!==null) $coords[$axis]=reset($values);
    }
    if (count($coords)!==2 || ($coords['latitude']===0.0 && $coords['longitude']===0.0)) $coords=[];
    $answers=[];$held=[];$used=[];$warnings=[];
    // Text extraction may find multiple distinct values within one record.
    // Retain the conflict as typed evidence even when another source agrees.
    foreach ($row['text_conflicts']??[] as $key=>$observations) {
        foreach ($observations as $item) $held[]=['key'=>$key,'column'=>$key,'raw'=>$item['value'],
            'reason'=>'Conflicting text observations for '.$key,'excerpt'=>$item['evidence']];
    }
    if (count($parentValues)>1) $warnings[]='Conflicting Parent Place names held for review.';
    if ($coordinateColumns && !$coords) $warnings[]='Incomplete, invalid or conflicting coordinate pair held.';
    if (in_array($kind,['place','site'],true)) {
        $catalog=llama_report_questions_for_scope($kind,true);
        foreach (llama_import_review_aliases() as $key=>$aliases) {
            if (in_array($key,['latitude','longitude'],true) || !isset($catalog[$key])) continue;
            $field=$catalog[$key];
            if (!empty($field['pricing_managed']) || $field['type']==='rating') continue;
            $evidence=[];
            foreach (array_unique(array_map('llama_import_review_token',[$key,...$aliases])) as $alias) {
                foreach ($normalized[$alias]??[] as $item) $evidence[$item['column']]=$item;
            }
            if (!$evidence) continue;
            $values=[];$invalid=false;
            foreach ($evidence as $column=>$item) {
                $used[$column]=true;
                try {
                    $raw=llama_import_review_text_value($key,$item['raw'],$row['text_evidence'][$column]??[]);
                    $answer=llama_import_review_value($field,$raw);
                    $values[json_encode($answer['value'],JSON_THROW_ON_ERROR)]=$answer['value'];
                } catch (InvalidArgumentException $e) {
                    $held[]=$item+['reason'=>$e->getMessage()];$invalid=true;
                }
            }
            if ($invalid || count($values)!==1) {
                foreach ($evidence as $item) $held[]=$item+['key'=>$key,'reason'=>'Conflicting or invalid evidence for '.$field['label']];
                continue;
            }
            $answers[$key]=['label'=>$field['label'],'value'=>reset($values),'evidence'=>array_values($evidence)];
        }
        if ($kind==='place' && $coords) {
            foreach ($coords as $key=>$value) {
                if (!isset($catalog[$key])) continue;
                $items=[];
                foreach ($coordinateColumns as $column=>$_) {
                    $isLat=in_array(llama_import_review_token($column),['latitude','geometrylatitude','lat'],true);
                    if ($isLat===($key==='latitude')) {$items[]=['column'=>$column,'raw'=>$source[$column]];$used[$column]=true;}
                }
                $answers[$key]=['label'=>$catalog[$key]['label'],'value'=>$value,'evidence'=>$items];
            }
        }
    }
    $resource=null;
    if ($kind==='resource') {
        $types=llama_resource_types();$services=llama_resource_service_types();
        $typeMap=['dumpstation'=>['dump_station','dump_station'],'restroom'=>['restroom_facility','toilet'],
            'toilet'=>['restroom_facility','toilet'],'potablewater'=>['water_station','potable_water'],
            'waterstation'=>['water_station',null],'shower'=>['shower_facility','shower'],
            'laundry'=>['laundry','laundry'],'restrooms'=>['restroom_facility','toilet'],
            'restroomfacility'=>['restroom_facility','toilet'],'showers'=>['shower_facility','shower'],
            'showerfacility'=>['shower_facility','shower'],'camphost'=>['camp_host','camp_host'],
            'campgroundhost'=>['camp_host','camp_host'],'pool'=>['pool','pool'],'swimmingpool'=>['pool','pool'],
            'dumpster'=>['waste_disposal','trash'],'recyclingstation'=>['waste_disposal','recycling'],
            'propane fill'=>['propane_fill','propane'],'propanefill'=>['propane_fill','propane'],
            'evcharging'=>['ev_charging','ev_charging'],'fuelstation'=>['fuel_station','fuel'],
            'campstore'=>['convenience_store',null]];
        foreach (['recordtype','featuretype','resourcetype','type'] as $key) foreach ($normalized[$key]??[] as $item) {
            $token=llama_import_review_token($item['raw']);
            if (isset($typeMap[$token])) [$type,$service]=$typeMap[$token];
            else {
                $type=null;$service=null;
                foreach ($types as $id=>$label) if ($token===llama_import_review_token($id) || $token===llama_import_review_token($label)) {$type=$id;break;}
            }
            if (!$type || !isset($types[$type])) continue;
            if ($resource && $resource['type']!==$type) {$resource=null;$warnings[]='Conflicting Resource type evidence.';break 2;}
            $resource=['type'=>$type,'label'=>$types[$type],'service'=>$service && isset($services[$service])?$service:null,'evidence'=>$item];
            $used[$item['column']]=true;
        }
    }
    // Preserve raw source columns that are not safely mapped, including
    // ambiguous fees, counts, original IDs, and unstructured descriptions.
    foreach ($source as $column=>$value) {
        if (!isset($used[$column])) $held[]=['column'=>(string)$column,'raw'=>(string)$value,
            'reason'=>'Not mapped to an explicit, scope-eligible answer.'];
    }
    if ($kind==='site' && $parent==='') $warnings[]='Choose a Parent Place before matching or publishing this Site.';
    if ($kind==='unclassified') $warnings[]='Choose whether this location is a Place, Site or Resource. No classification was guessed.';
    if ($kind==='place' && !$coords) $warnings[]='New Place creation requires a verified coordinate pair.';
    if ($kind==='resource' && !$resource) $warnings[]='Resource type and services need review.';
    return ['kind'=>$kind,'name'=>$name,'parent'=>$parent,'coordinates'=>$coords,'answers'=>$answers,
        'resource'=>$resource,'held'=>$held,'warnings'=>$warnings,'location'=>(string)($row['location']??'')];
}

/** Candidate matches are suggestions, never automatic identity/ownership.
 * Exact source names and nearby points are both useful, but neither proves
 * two records represent the same physical location. */
function llama_import_review_matches(PDO $db,array $candidate,array &$parents): array
{
    $kind=$candidate['kind'];$name=$candidate['name'];$coords=$candidate['coordinates'];
    if ($kind==='site') {
        $parent=$candidate['parent'];
        if ($parent==='') return ['state'=>'parent_required','rows'=>[]];
        if (!array_key_exists($parent,$parents)) {
            $q=$db->prepare("SELECT id,name,state,status FROM places WHERE name=? AND status IN ('active','featured') ORDER BY id LIMIT 2");
            $q->execute([$parent]);$parents[$parent]=$q->fetchAll(PDO::FETCH_ASSOC);
        }
        $p=$parents[$parent];
        if (count($p)!==1) return ['state'=>'parent_review','rows'=>[],'parents'=>$p];
        $code=(string)($candidate['answers']['site_number']['value']??$name);
        if ($code==='') return ['state'=>'identity_required','rows'=>[],'parents'=>$p];
        $q=$db->prepare('SELECT id,site_code,site_name AS name,latitude,longitude,is_active FROM place_campsites
            WHERE place_id=? AND (site_code=? OR site_name=?) ORDER BY id LIMIT 9');
        $q->execute([(int)$p[0]['id'],$code,$code]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        return ['state'=>$rows?'possible_match':'no_candidate','rows'=>array_slice($rows,0,8),'truncated'=>count($rows)>8,'parents'=>$p];
    }
    if (!in_array($kind,['place','resource'],true)) return ['state'=>'classification_required','rows'=>[]];
    $parts=[];$params=[];
    if ($name!=='') {$parts[]='name=?';$params[]=$name;}
    if ($coords) {
        $lat=$coords['latitude'];$lon=$coords['longitude'];
        $span=min(1.0,.01/max(.01,cos(deg2rad($lat))));
        $lngClause='longitude BETWEEN ? AND ?';
        $west=$lon-$span;$east=$lon+$span;
        if ($west < -180) {$lngClause='(longitude>=? OR longitude<=?)';$west+=360;}
        elseif ($east > 180) {$lngClause='(longitude>=? OR longitude<=?)';$east-=360;}
        $parts[]='(latitude BETWEEN ? AND ? AND '.$lngClause.')';
        array_push($params,max(-90,$lat-.01),min(90,$lat+.01),$west,$east);
    }
    if (!$parts) return ['state'=>'identity_required','rows'=>[]];
    $table=$kind==='place'?'places':'resources';
    $columns=$kind==='place'?'id,name,type,status,latitude,longitude':'id,name,resource_type,is_active,latitude,longitude';
    $q=$db->prepare('SELECT '.$columns.' FROM '.$table.' WHERE '.implode(' OR ',$parts).' ORDER BY id LIMIT 9');
    $q->execute($params);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
    return ['state'=>$rows?'possible_match':'no_candidate','rows'=>array_slice($rows,0,8),'truncated'=>count($rows)>8];
}

function llama_import_review_preview(PDO $db,array $preview): array
{
    $parents=[];$out=[];$deadline=microtime(true)+3;
    $limit=isset($preview['image_info'])?LLAMA_IMPORT_VISUAL_ROW_LIMIT:LLAMA_IMPORT_ROW_LIMIT;
    foreach (array_slice($preview['rows']??[],0,$limit) as $i=>$row) {
        $candidate=llama_import_review_candidate($row);
        // Bounded per-request database work on shared hosting. Unchecked is
        // not the same as unmatched; show it explicitly in the review.
        $candidate['match']=$i<30 && microtime(true)<$deadline
            ? llama_import_review_matches($db,$candidate,$parents)
            : ['state'=>'not_checked','rows'=>[]];
        $out[]=$candidate;
    }
    return $out;
}
