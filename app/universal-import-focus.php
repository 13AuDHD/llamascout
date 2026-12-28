<?php
declare(strict_types=1);
require_once __DIR__.'/universal-import-place.php';
require_once __DIR__.'/universal-import-bulk.php';

/** One property is the workflow boundary. Source names are suggestions only;
 * selecting a property never authorizes a write or transfers another Place's facts. */
function llama_import_focus_names(array $workspace): array
{
    $names=[];
    foreach ($workspace['sources'] as $sid=>$source) foreach ($source['rows']??[] as $row) {
        $c=llama_import_review_candidate($row);
        $name=$c['kind']==='place'?$c['name']:($c['parent']??'');
        if ($name==='') continue;
        $key=mb_strtolower($name);
        $names[$key]??=['name'=>$name,'sources'=>[],'facts'=>0];
        $names[$key]['sources'][$sid]=true;$names[$key]['facts']+=count($c['answers']);
    }
    uasort($names,static fn($a,$b)=>count($b['sources'])<=>count($a['sources']) ?: $b['facts']<=>$a['facts'] ?: strcasecmp($a['name'],$b['name']));
    return array_values($names);
}

function llama_import_focus_sources(array $workspace,string $name): array
{
    $refs=[];$sourceRows=[];$other=0;
    foreach ($workspace['sources'] as $sid=>$source) foreach ($source['rows']??[] as $i=>$row) {
        $c=llama_import_review_candidate($row);
        if ($c['kind']==='place') {
            if (strcasecmp($c['name'],$name)!==0) {++$other;continue;}
            $refs[]=$sid.':'.$i;
        } elseif ($c['kind']==='site' && strcasecmp($c['parent'],$name)===0) {
            $sourceRows[$sid.':'.$i]=['candidate'=>$c,'row'=>$row,'label'=>$source['label'],'hash'=>$source['sha256']];
        }
    }
    if (count($refs)>20) throw new InvalidArgumentException('More than 20 matching Place records. Remove repeated sources before review.');
    return ['refs'=>$refs,'places'=>$refs?llama_import_answer_sources($workspace,$refs):[],'sites'=>$sourceRows,'other'=>$other];
}

function llama_import_focus_type(array $sources,string $name): string
{
    $types=[];
    foreach ($sources as $source) {
        $type=$source['candidate']['answers']['type']['value']??null;
        if (is_string($type) && isset(llama_place_report_place_types()[$type])) $types[$type]=true;
    }
    if (count($types)===1) return (string)array_key_first($types);
    // A proposed type is visible and editable before confirmation.
    if (!$types && preg_match('/\bRV\s+(?:Park|Resort)\b/i',$name)) return 'rv-park-resort';
    return '';
}

function llama_import_focus_destinations(PDO $db,string $name): array
{
    $q=$db->prepare('SELECT id,name,type,status,city,state,latitude,longitude FROM places WHERE name=? ORDER BY id LIMIT 51');
    $q->execute([$name]);return $q->fetchAll(PDO::FETCH_ASSOC);
}

function llama_import_focus_identity(array $sources): array
{
    $coordinates=[];$state=[];$city=[];$ref='';
    foreach ($sources as $key=>$source) {
        $c=$source['candidate'];
        if ($c['coordinates']) {
            $coordinates[]=$c['coordinates'];
            if ($ref==='') $ref=$key;
        } elseif (in_array('Incomplete, invalid or conflicting coordinate pair held.',$c['warnings'],true)) {
            throw new InvalidArgumentException('A source has incomplete or conflicting coordinates. Resolve its identity before creating the Place.');
        }
        foreach (['state','city'] as $field) if (isset($c['answers'][$field]['value'])) {
            $value=$c['answers'][$field]['value'];
            if (is_string($value) && $value!=='') {
                if ($field==='state') $state[mb_strtolower($value)]=$value;
                else $city[mb_strtolower($value)]=$value;
            }
        }
    }
    if (count($state)>1) throw new InvalidArgumentException('Source states disagree. Resolve the Place identity.');
    if ($coordinates) foreach ($coordinates as $point) {
        if (abs($point['latitude']-$coordinates[0]['latitude'])>.02 || abs($point['longitude']-$coordinates[0]['longitude'])>.02) throw new InvalidArgumentException('Source coordinates disagree. Resolve the Place identity.');
    }
    return ['ref'=>$ref,'coordinates'=>$coordinates[0]??[],'state'=>count($state)===1?reset($state):null,'city'=>count($city)===1?reset($city):null];
}

/** Individually named Sites only. Preserve ambiguous numeric/loop identities
 * for separate review. Same exact Site across sources is one Site, not two. */
function llama_import_focus_site_candidates(array $sources): array
{
    $sites=[];$held=[];$labels=[];
    foreach ($sources as $ref=>$source) {
        $c=$source['candidate'];$code=$c['answers']['site_number']['value']??null;
        if (!is_string($code) || $code==='' || strlen($code)>64 || !preg_match('/^[\p{L}\p{N}][\p{L}\p{N} ._-]*$/uD',$code)
            || preg_match('/\d\s*[-–]\s*(?:[A-Za-z]*\s*)?\d/u',$code) || (isset($c['answers']['site_loop']) && empty($source['row']['state_park_verified_loop']))
            || array_filter($c['held'],static fn($h)=>in_array($h['key']??'',['site_loop','site_number'],true))) {
            $held[]=['name'=>$c['name'],'reason'=>'Site identifier or loop needs review'];continue;
        }
        $key=llama_site_inventory_label($code);
        if ($key==='') {$held[]=['name'=>$c['name'],'reason'=>'Invalid Site identifier'];continue;}
        $labels[$key][$code]=true;
        $sites[$code][$ref]=$source;
    }
    foreach ($labels as $codes) if (count($codes)>1) foreach (array_keys($codes) as $code) {
        $held[]=['name'=>(string)$code,'reason'=>'Ambiguous Site identifier across sources'];unset($sites[$code]);
    }
    if (count($sites)>250) throw new InvalidArgumentException('Review at most 250 individually identified Sites at a time.');
    uksort($sites,'strnatcasecmp');
    return ['sites'=>$sites,'held'=>$held];
}

/** Coordinates supplied by a verified state GIS adapter must agree with
 * every other mapped source for this exact new Site. Existing pins are never
 * touched here. A missing or conflicting point is left unplaced. */
function llama_import_focus_state_park_point(array $sources): array {
    $verified=false;$points=[];
    foreach ($sources as $source) {
        if (!empty($source['row']['state_park_mapped_point'])) $verified=true;
        $point=$source['candidate']['coordinates']??[];
        if (isset($point['latitude'],$point['longitude'])) $points[]=$point;
    }
    if (!$verified || !$points) return [];
    foreach ($points as $point) {
        if (abs($point['latitude']-$points[0]['latitude'])>0.00001 || abs($point['longitude']-$points[0]['longitude'])>0.00001) return [];
    }
    return $points[0];
}

function llama_import_focus_new_site_plan(array $sources,string $type): array
{
    $facts=llama_import_answer_collect($sources,'site');
    $plan=llama_import_answer_plan($facts,'site',[],['type'=>$type]);
    return ['facts'=>$facts,'plan'=>$plan];
}

function llama_import_focus_preview(PDO $db,array $workspace,string $name,string $type,int $destination,string $url): array
{
    if ($name==='' || strlen($name)>200 || $destination<0 || !llama_report_current_store_available($db)) throw new InvalidArgumentException('Choose a Place with canonical answer storage.');
    $sources=llama_import_focus_sources($workspace,$name);
    if (!$sources['places'] && !$sources['sites']) throw new InvalidArgumentException('No source records match the selected Place.');
    $existing=null;$creation=null;$blockers=[];$matches=llama_import_focus_destinations($db,$name);
    if ($destination) {
        foreach ($matches as $match) if ((int)$match['id']===$destination && in_array($match['status'],['active','featured'],true)) $existing=$match;
        if (!$existing) throw new InvalidArgumentException('Choose a matching active Place.');
        $type=$existing['type'];
        if ($sources['places']) $placeAnswers=llama_import_answer_preview($db,$workspace,$destination,0,$sources['refs']);
        else $placeAnswers=['rows'=>[],'input'=>[]];
    } else {
        if (!isset(llama_place_report_place_types()[$type])) $blockers[]='Choose the verified Place type.';
        $identity=llama_import_focus_identity($sources['places']);
        if (!$identity['coordinates']) $blockers[]='Add a source with the complete Place coordinates.';
        if (!$identity['ref']) $blockers[]='A new Place needs a named source record.';
        if (!$url) $blockers[]='Enter a source URL for attribution.';
        if (!$blockers) {
            $creation=llama_import_place_preview($db,$workspace,$identity['ref'],$type,$url);
            // Combine agreeing location fields, not unrelated nearby records.
            $creation['fields']['places']['city']=$identity['city'];
            $creation['fields']['places']['state']=$identity['state'];
            if ($creation['linked']) $blockers[]='This source is already linked to an existing Place. Select that Place.';
            foreach ($creation['blockers'] as $message) $blockers[]=$message;
            $matches=$creation['candidates'];
        }
        $facts=llama_import_answer_collect($sources['places'],'place');
        $form=['type'=>$type,'name'=>$name,'city'=>$identity['city']??'','state'=>$identity['state']??''];
        $placeAnswers=llama_import_answer_plan($facts,'place',[],$form);
    }
    $inventory=llama_import_focus_site_candidates($sources['sites']);
    $new=[];$matched=[];$groups=[];$siteHeld=$inventory['held'];
    // The canonical inventory matcher protects archived and alternate Site names.
    foreach (array_chunk(array_keys($inventory['sites']),100) as $codes) {
        $list=implode("\n",$codes);
        if (!$url) {
            foreach ($codes as $code) $siteHeld[]=['name'=>(string)$code,'reason'=>'Enter a source URL to review Site inventory'];
            continue;
        }
        $plan=$destination?llama_site_inventory_plan($db,$destination,'','',$url,$list):llama_site_inventory_parse('','',$url,$list);
        foreach ($plan['rows'] as $row) {
            $code=$row['code'];$siteSources=$inventory['sites'][$code];
            if (!empty($row['matches'])) {
                if (count($row['matches'])===1 && !empty($row['matches'][0]['is_active']) && $row['matches'][0]['site_code']===$code) {
                    $matched[$code]=(int)$row['matches'][0]['id'];
                } else $siteHeld[]=['name'=>$code,'reason'=>'Possible existing or archived Site; not duplicated'];
                continue;
            }
            $draft=llama_import_focus_new_site_plan($siteSources,$type);
            $first=reset($siteSources);
            $new[$code]=['code'=>$code,'sources'=>$siteSources,'facts'=>$draft['facts'],'plan'=>$draft['plan'],
                'url'=>str_starts_with($first['label'],'https://')?$first['label']:$url,'coordinates'=>llama_import_focus_state_park_point($siteSources)];
            foreach ($draft['plan']['rows'] as $key=>$answer) {
                $gid=llama_import_bulk_group_id($key,$answer);
                $groups[$gid]??=['key'=>$key,'label'=>$answer['label'],'values'=>$answer['values'],'sites'=>[],'ready'=>0];
                $groups[$gid]['sites'][]=['code'=>$code,'status'=>$answer['status'],'evidence'=>$answer['evidence']];
                if ($answer['status']==='ready') ++$groups[$gid]['ready'];
            }
        }
    }
    $bulk=null;
    if ($destination && $matched) $bulk=llama_import_bulk_preview($db,$workspace,$destination);
    $plan=['name'=>$name,'type'=>$type,'destination'=>$destination,'url'=>$url,'existing'=>$existing,'creation'=>$creation,
        'matches'=>$matches,'blockers'=>$blockers,'place_answers'=>$placeAnswers,'sources'=>$sources,
        'new_sites'=>$new,'matched_sites'=>$matched,'new_groups'=>$groups,'existing_bulk'=>$bulk,'site_held'=>$siteHeld];
    $plan['version']=hash('sha256',serialize($plan));return $plan;
}

function llama_import_focus_selected(array $selected,array $allowed): array
{
    if (count($selected)>250 || count(array_unique($selected))!==count($selected)) throw new InvalidArgumentException('Invalid review selection.');
    foreach ($selected as $key) if (!is_string($key) || !array_key_exists($key,$allowed)) throw new InvalidArgumentException('A selected item is no longer ready.');
    return $selected;
}

/** Write the reviewed canonical answers in the same transaction as identity.
 * No manual database ID entry and no intermediate public empty Place. */
function llama_import_focus_publish(PDO $db,array $workspace,int $actor,string $name,string $type,int $destination,string $url,string $version,
    array $placeKeys,array $siteCodes,array $newGroups,array $existingGroups,bool $confirmed,bool $distinct): array
{
    if (!$confirmed || $actor<1 || $db->inTransaction() || !preg_match('/^[a-f0-9]{64}$/D',$version)) throw new InvalidArgumentException('Confirm the current consolidated review.');
    $lock=llama_nps_publication_lock($db,0);
    try {
        $db->beginTransaction();
        if ($destination) {
            $q=$db->prepare('SELECT id FROM places WHERE id=? FOR UPDATE');$q->execute([$destination]);
            if (!$q->fetchColumn()) throw new InvalidArgumentException('Place no longer exists.');
            llama_site_creation_lock($db,$destination);
        }
        $plan=llama_import_focus_preview($db,$workspace,$name,$type,$destination,$url);
        if (!hash_equals($plan['version'],$version)) throw new InvalidArgumentException('Sources or destination changed. Review again.');
        if ($plan['blockers']) throw new InvalidArgumentException(implode(' ',$plan['blockers']));
        if (!$destination && $plan['matches'] && !$distinct) throw new InvalidArgumentException('Confirm this is distinct from every possible existing Place.');
        $placeKeys=llama_import_focus_selected($placeKeys,$plan['place_answers']['input']);
        $siteCodes=llama_import_focus_selected($siteCodes,$plan['new_sites']);
        $newGroups=llama_import_focus_selected($newGroups,array_filter($plan['new_groups'],static fn($g)=>$g['ready']>0));
        $existingGroups=llama_import_focus_selected($existingGroups,array_filter($plan['existing_bulk']['groups']??[],static fn($g)=>$g['ready']>0));
        $placeId=$destination;
        if (!$placeId) {
            $placeId=llama_reviewed_external_place_insert($db,$plan['creation'],$actor,'universal','Universal Importer');
            admin_users_audit($db,$actor,null,'universal_import.place_created','Created reviewed Place in consolidated import.',
                ['place_id'=>$placeId,'source'=>$plan['creation']['source'],'identity'=>$plan['creation']['fields']['places'],'type'=>$plan['type']]);
        }
        if ($placeKeys) {
            if ($destination) {
                $answers=llama_import_answer_preview($db,$workspace,$placeId,0,$plan['sources']['refs'],$placeKeys);
            } else {
                $identity=llama_import_focus_identity($plan['sources']['places']);
                $answers=llama_import_answer_plan(llama_import_answer_collect($plan['sources']['places'],'place'),'place',[],
                    ['type'=>$type,'name'=>$name,'city'=>$identity['city']??'','state'=>$identity['state']??''],$placeKeys);
            }
            if (count($answers['input'])!==count($placeKeys)) throw new InvalidArgumentException('Select required parent answers along with their dependent answers.');
            // Use the ordinary shared report saver for existing Places. For a
            // newly inserted Place the same canonical publication path writes
            // the already validated answer values and their legacy projection.
            if ($destination) admin_place_save_shared_report($db,$actor,$placeId,$answers['input']);
            else {
                $data=[];
                foreach ($placeKeys as $key) llama_place_report_set_path($data,llama_report_question($key)['storage'],$answers['rows'][$key]['values'][0]);
                llama_place_report_publish_data($db,$placeId,$data,$placeKeys);
            }
            $after=llama_place_report_current_place_answers($db,$placeId);
            foreach ($placeKeys as $key) {
                $row=$answers['rows'][$key];
                if (empty($after[$key]['recorded']) || ($after[$key]['state']??'')!=='answered'
                    || !llama_place_report_values_equal($after[$key]['value'],$row['values'][0],llama_report_question($key))) throw new RuntimeException('Place answer verification failed: '.$key);
                admin_users_audit($db,$actor,null,'universal_import.answer_applied','Applied reviewed Place answer.',
                    ['place_id'=>$placeId,'key'=>$key,'value'=>$row['values'][0],'evidence'=>$row['evidence']]);
            }
        }
        $writes=[];$created=[];
        if ($existingGroups) {
            $bulk=llama_import_bulk_preview($db,$workspace,$placeId,$existingGroups);
            $writes=$bulk['writes'];
        }
        $batches=[];
        foreach ($siteCodes as $code) $batches[$plan['new_sites'][$code]['url']][]=$code;
        foreach ($batches as $sourceUrl=>$codes) foreach (array_chunk($codes,100) as $chunk) {
            $inventoryPlan=llama_site_inventory_plan($db,$placeId,'','',$sourceUrl,implode("\n",$chunk));
            foreach ($inventoryPlan['rows'] as $row) if ($row['matches']) throw new InvalidArgumentException('Site inventory changed. Review again.');
            $coordinates=[];
            foreach ($chunk as $code) if (!empty($plan['new_sites'][$code]['coordinates'])) $coordinates[$code]=$plan['new_sites'][$code]['coordinates'];
            $applied=llama_site_inventory_apply($db,$placeId,$actor,$inventoryPlan,'Universal Importer',$coordinates);
            foreach ($applied['added'] as $site) $created[$site['code']]=$site['id'];
        }
        foreach ($created as $code=>$id) {
            $draft=$plan['new_sites'][$code];$keys=[];
            foreach ($draft['plan']['rows'] as $key=>$row) {
                if ($row['status']==='ready' && in_array(llama_import_bulk_group_id($key,$row),$newGroups,true)) $keys[]=$key;
            }
            $sourceEvidence=[];
            foreach ($draft['sources'] as $source) $sourceEvidence[]=['source'=>$source['label'],'hash'=>$source['hash'],'record'=>$source['row']['location']];
            admin_users_audit($db,$actor,null,'universal_import.site_created','Created verified Site identifier.',
                ['place_id'=>$placeId,'site_id'=>$id,'code'=>(string)$code,'sources'=>$sourceEvidence]);
            if (!$keys) continue;
            $selected=llama_import_answer_plan($draft['facts'],'site',[],['type'=>$type],$keys);
            if (count($selected['input'])!==count($keys)) throw new InvalidArgumentException('Select required Site parent answers together with dependent answers.');
            foreach ($keys as $key) $writes[$id][$key]=['raw'=>$selected['input'][$key],'value'=>$selected['rows'][$key]['values'][0],'evidence'=>$selected['rows'][$key]['evidence']];
        }
        $count=array_sum(array_map('count',$writes));
        if ($count>LLAMA_IMPORT_BULK_WRITE_LIMIT) throw new InvalidArgumentException('Select up to 500 Site answers per save. Uncheck a group and import the remaining facts afterward.');
        if ($writes) {
            LlamaLockedReportSites::with($db,$placeId,static function(LlamaLockedReportSites $locked) use($db,$placeId,$writes):void {
                foreach ($writes as $id=>$answers) foreach ($answers as $key=>$entry) llama_scoped_report_save($db,$placeId,'site',(int)$id,'campsite_record',$key,$entry['raw'],$locked);
            });
            $after=llama_report_current_store_scoped_for_place($db,$placeId);
            foreach ($writes as $id=>$answers) foreach ($answers as $key=>$entry) {
                $value=$after['site']['campsite_record'][$id][$key]??null;
                if (($value['state']??'')!=='answered' || !llama_place_report_values_equal($value['value'],$entry['value'],llama_report_question($key))) throw new RuntimeException('Site answer verification failed: '.$key);
                admin_users_audit($db,$actor,null,'universal_import.answer_applied','Applied reviewed Site answer.',
                    ['place_id'=>$placeId,'site_id'=>$id,'key'=>$key,'value'=>$entry['value'],'evidence'=>$entry['evidence']]);
            }
        }
        $db->commit();
        require_once __DIR__.'/osm-place-boundary.php';
        $boundary=llama_osm_boundary_after_import($db,$placeId,$actor,!$destination);
        return ['place_id'=>$placeId,'created'=>!$destination,'osm_boundary'=>$boundary,'place_answers'=>count($placeKeys),'sites'=>count($created),'site_answers'=>$count];
    } catch (Throwable $e) {if ($db->inTransaction()) $db->rollBack();throw $e;}
    finally {$q=$db->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lock]);}
}
