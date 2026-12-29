<?php
declare(strict_types=1);

require_once __DIR__.'/universal-import-workspace.php';
require_once __DIR__.'/research-scout-apply-sites.php';

/** Only source-backed, non-identity facts may be written here. The canonical
 * registry and existing research eligibility rules exclude subjective
 * observations, derived values and pricing-managed fields. */
function llama_import_answer_field(string $key,string $scope): ?array
{
    static $cache=[],$siteKeys=null;
    $index=$scope.':'.$key;
    if (array_key_exists($index,$cache)) return $cache[$index];
    $field=llama_report_question($key);
    if (!$field || !in_array($scope,(array)($field['report_scopes']??[]),true)
        || !isset(llama_import_review_aliases()[$key])
        || (!llama_research_inventory_question($field,$scope) && !in_array($key,['land_type','land_manager','site_loop'],true))) return $cache[$index]=null;
    if ($scope==='site') {
        $siteKeys??=array_fill_keys(admin_place_campsite_field_keys(),true);
        if (!isset($siteKeys[$key])) return $cache[$index]=null;
    }
    return $cache[$index]=$field;
}

/** Only explicit, server-held row references, never POSTed answers. */
function llama_import_answer_sources(array $workspace,array $refs): array
{
    if (!$refs || count($refs)>20) throw new InvalidArgumentException('Select 1 to 20 source records for one target.');
    $out=[];
    foreach ($refs as $ref) {
        if (!is_string($ref) || !preg_match('/^([a-f0-9]{64}):(0|[1-9][0-9]{0,3})$/D',$ref,$m) || isset($out[$ref])) {
            throw new InvalidArgumentException('Invalid or repeated source selection.');
        }
        $preview=$workspace['sources'][$m[1]]??null;
        $row=$preview['rows'][(int)$m[2]]??null;
        if (!$row || !in_array($row['kind'],['place','site'],true)) throw new InvalidArgumentException('Source record no longer exists or is not a report target.');
        $out[$ref]=['candidate'=>llama_import_review_candidate($row),'row'=>$row,
            'label'=>(string)$preview['label'],'hash'=>(string)$preview['sha256']];
    }
    ksort($out);
    return $out;
}

function llama_import_answer_identity(array $sources,array $place,?array $site): void
{
    $scope=$site?'site':'place';
    foreach ($sources as $source) {
        $c=$source['candidate'];
        if ($c['kind']!==$scope) throw new InvalidArgumentException('Select only records about the selected Place or individual Site.');
        if ($site) {
            $code=$c['answers']['site_number']['value']??null;
            if (!is_string($code) || !in_array($code,[(string)$site['site_code'],(string)$site['site_name']],true)
                || ($c['parent']!=='' && strcasecmp($c['parent'],$place['name'])!==0)
                || in_array('Conflicting Parent Place names held for review.',$c['warnings'],true)) {
                throw new InvalidArgumentException('A Site identifier or Parent Place does not agree with the selected target.');
            }
            if ((isset($c['answers']['site_loop']) && (empty($source['row']['state_park_verified_loop']) || $c['parent']==='')) || array_filter($c['held'],static fn($h)=>($h['key']??'')==='site_loop')) {
                throw new InvalidArgumentException('Explicit or conflicting source loops need separate identity reconciliation.');
            }
        } else {
            if ($c['name']==='' || strcasecmp($c['name'],$place['name'])!==0) throw new InvalidArgumentException('A source Place name does not agree with the destination.');
            if (isset($c['answers']['state']['value']) && !empty($place['state'])
                && llama_place_report_state_value((string)$c['answers']['state']['value'])!==llama_place_report_state_value((string)$place['state'])) {
                throw new InvalidArgumentException('A source state does not agree with the destination.');
            }
            if ($c['coordinates'] && is_numeric($place['latitude']??null) && is_numeric($place['longitude']??null)) {
                $delta=abs($c['coordinates']['longitude']-(float)$place['longitude']);
                if (abs($c['coordinates']['latitude']-(float)$place['latitude'])>.02 || min($delta,360-$delta)>.02) {
                    throw new InvalidArgumentException('Source coordinates differ from the selected Place. Resolve identity first.');
                }
            }
        }
    }
}

/** Source evidence is retained per distinct answer. Even if another source
 * agrees, an explicit conflict/invalid observation is held. */
function llama_import_answer_collect(array $sources,string $scope): array
{
    $facts=[];
    foreach ($sources as $ref=>$source) {
        $c=$source['candidate'];$row=$source['row'];
        foreach ($c['answers'] as $key=>$answer) {
            // Allow exact, official loop assignments only. Generic map or text
            // source loops still require separate identity reconciliation.
            if ($key==='site_loop' && (empty($row['state_park_verified_loop']) || $c['parent']==='')) continue;
            $field=llama_import_answer_field($key,$scope);
            if (!$field) continue;
            $facts[$key]??=['label'=>$field['label'],'values'=>[],'held'=>false,'evidence'=>[]];
            $fact=&$facts[$key];
            $matched=false;
            foreach ($fact['values'] as $value) if (llama_place_report_values_equal($value,$answer['value'],$field)) {$matched=true;break;}
            if (!$matched) $fact['values'][]=$answer['value'];
            foreach ($answer['evidence'] as $item) {
                $quote=$row['text_evidence'][$item['column']]??[];
                $fact['evidence'][]=['source'=>$source['label'],'source_hash'=>$source['hash'],'record'=>$row['location'],
                    'column'=>$item['column'],'raw'=>$item['raw'],'excerpts'=>$quote,
                    'visual'=>$row['visual_evidence']??null,'ref'=>$ref];
            }
            unset($fact);
        }
        foreach ($c['held'] as $item) {
            $key=$item['key']??'';
            $field=llama_import_answer_field($key,$scope);
            if (!$field) continue;
            $facts[$key]??=['label'=>$field['label'],'values'=>[],'held'=>false,'evidence'=>[]];
            $facts[$key]['held']=true;
            $facts[$key]['evidence'][]=['source'=>$source['label'],'source_hash'=>$source['hash'],'record'=>$row['location'],
                'column'=>$item['column'],'raw'=>$item['raw'],'excerpts'=>isset($item['excerpt'])?[$item['excerpt']]:($row['text_evidence'][$item['column']]??[]),
                'visual'=>$row['visual_evidence']??null,'ref'=>$ref];
        }
    }
    // A documented positive utility connection entails the parent presence
    // question. It never establishes the presence or absence of other utilities.
    if ($scope==='site' && llama_import_answer_field('site_hookups_available','site')) {
        foreach (['hookup_electric_service','hookup_water','hookup_sewer'] as $key) {
            $fact=$facts[$key]??null;
            if (!$fact || $fact['held'] || count($fact['values'])!==1) continue;
            $value=$fact['values'][0];
            $positive=$key==='hookup_electric_service'
                ? in_array($value,['20a','30a','50a','20-30a','30-50a','20-30-50a'],true)
                : $value===true;
            if (!$positive) continue;
            $parent=&$facts['site_hookups_available'];
            $parent??=['label'=>llama_report_question('site_hookups_available')['label'],'values'=>[],'held'=>false,'evidence'=>[]];
            if (!in_array(true,$parent['values'],true)) $parent['values'][]=true;
            foreach ($fact['evidence'] as $e) {
                $e['column']='Hookup presence established by '.$e['column'];
                $parent['evidence'][]=$e;
            }
            unset($parent);
        }
    }
    ksort($facts);
    return $facts;
}

/** Pure review planner. Recorded values include explicit Unknown, false,
 * zero, inherited answers and official/imported baselines. */
function llama_import_answer_plan(array $facts,string $scope,array $recorded,array $form,?array $selected=null): array
{
    $rows=[];$input=[];
    if ($selected!==null) {
        if (!$selected || count($selected)>100 || count(array_unique($selected))!==count($selected)) throw new InvalidArgumentException('Select distinct ready answers.');
        foreach ($selected as $key) if (!is_string($key) || !isset($facts[$key])) throw new InvalidArgumentException('Unknown answer selection.');
    }
    foreach ($facts as $key=>$fact) {
        $field=llama_import_answer_field($key,$scope);
        if (!$field) continue;
        $row=$fact+['status'=>'invalid','current'=>null];
        if ($fact['held'] || count($fact['values'])!==1) $row['status']='source_conflict';
        elseif (array_key_exists($key,$recorded)) {
            $row['current']=$recorded[$key];
            $row['status']=llama_place_report_values_equal($recorded[$key],$fact['values'][0],$field)?'agrees':'existing_conflict';
        } else {
            $raw=llama_place_report_answer_form_value($field,$fact['values'][0]);
            try {
                $parsed=llama_place_report_parse_answer($field,$raw);
                if ($parsed['state']==='answered' && llama_place_report_values_equal($parsed['value'],$fact['values'][0],$field)) {
                    $row['status']=$selected===null || in_array($key,$selected,true)?'ready':'not_selected';
                    if ($row['status']==='ready') $input[$key]=$raw;
                }
            } catch (InvalidArgumentException $e) {}
        }
        $rows[$key]=$row;
    }
    do {
        $removed=false;$effective=array_replace($form,$input);
        foreach ($input as $key=>$value) {
            if (!llama_place_report_question_applicable($effective,$key)) {
                $rows[$key]['status']='inapplicable';unset($input[$key]);$removed=true;
            }
        }
    } while ($removed);
    return ['rows'=>$rows,'input'=>$input];
}

function llama_import_answer_preview(PDO $db,array $workspace,int $placeId,int $siteId,array $refs,?array $selected=null): array
{
    if ($placeId<1 || $siteId<0 || !llama_report_current_store_available($db)) throw new InvalidArgumentException('Select a valid target with canonical answer storage.');
    $q=$db->prepare('SELECT id,name,state,latitude,longitude,status FROM places WHERE id=?');
    $q->execute([$placeId]);$place=$q->fetch(PDO::FETCH_ASSOC);
    if (!$place || !in_array($place['status'],['active','featured'],true)) throw new InvalidArgumentException('Select an active Place.');
    $sources=llama_import_answer_sources($workspace,$refs);
    $scope=$siteId?'site':'place';$site=null;$recorded=[];
    if ($siteId) {
        $q=$db->prepare('SELECT id,site_code,site_name FROM place_campsites WHERE id=? AND place_id=? AND is_active=1');
        $q->execute([$siteId,$placeId]);$site=$q->fetch(PDO::FETCH_ASSOC);
        if (!$site) throw new InvalidArgumentException('Select an active Site belonging to this Place.');
        llama_import_answer_identity($sources,$place,$site);
        $model=llama_research_apply_site_models($db,$placeId)[$siteId]??null;
        if (!$model) throw new InvalidArgumentException('Site is not a canonical report target.');
        $recorded=array_replace($model['imported'],$model['baseline'],$model['values'],$model['overrides']);
        $form=admin_place_site_applicability_input($model['values']);
        if (isset($model['place_type'])) $form['type']=(string)$model['place_type'];
    } else {
        llama_import_answer_identity($sources,$place,null);
        $base=admin_place_shared_report_data($db,$placeId);
        $current=llama_place_report_current_place_answers($db,$placeId);
        $form=llama_place_report_form_input_from_data($base);
        $official=llama_research_official_known_fields(llama_place_facility_public_data($db,$placeId));
        foreach (llama_report_questions_for_scope('place',true) as $key=>$field) {
            if (!empty($current[$key]['recorded'])) {
                $unknown=($current[$key]['state']??'')==='unknown';
                $recorded[$key]=$unknown?llama_place_report_unknown_token():$current[$key]['value'];
                $form[$key]=llama_place_report_answer_form_value($field,$current[$key]['value']??null,$unknown);
            } elseif (isset($official[$key])) $recorded[$key]=$official[$key];
            elseif (llama_place_report_answer_state($base,$key)!=='unanswered') $recorded[$key]=$form[$key]??llama_place_report_unknown_token();
        }
    }
    $facts=llama_import_answer_collect($sources,$scope);
    $plan=llama_import_answer_plan($facts,$scope,$recorded,$form,$selected);
    return $plan+['place'=>$place,'site'=>$site,'scope'=>$scope,'refs'=>$refs,
        'version'=>hash('sha256',serialize([$place,$site,$sources,$recorded,$form,$plan]))];
}

function llama_import_answer_publish(PDO $db,array $workspace,int $actor,int $placeId,int $siteId,array $refs,array $selected,string $version): int
{
    if ($actor<1 || $db->inTransaction() || !preg_match('/^[a-f0-9]{64}$/D',$version)) throw new InvalidArgumentException('Confirm the current review.');
    $db->beginTransaction();
    try {
        $q=$db->prepare('SELECT id FROM places WHERE id=? FOR UPDATE');$q->execute([$placeId]);
        if (!$q->fetchColumn()) throw new InvalidArgumentException('Place not found.');
        if ($siteId) {
            $q=$db->prepare('SELECT id FROM place_campsites WHERE place_id=? ORDER BY id FOR UPDATE');
            $q->execute([$placeId]);$q->fetchAll(PDO::FETCH_COLUMN);
        }
        $full=llama_import_answer_preview($db,$workspace,$placeId,$siteId,$refs);
        if (!hash_equals($full['version'],$version)) throw new InvalidArgumentException('Source or existing answers changed. Review again.');
        $plan=llama_import_answer_preview($db,$workspace,$placeId,$siteId,$refs,$selected);
        if (!$plan['input'] || count($plan['input'])!==count($selected)) throw new InvalidArgumentException('Only ready answers can be selected. Include any required parent answers.');
        $audit=[];
        foreach ($plan['input'] as $key=>$raw) $audit[$key]=['value'=>$plan['rows'][$key]['values'][0],'evidence'=>$plan['rows'][$key]['evidence']];
        // Do not lose evidence to an oversized audit record.
        if (strlen(json_encode($audit,JSON_THROW_ON_ERROR))>45000) throw new InvalidArgumentException('Evidence exceeds the audit batch limit. Approve fewer answers.');
        if ($siteId) {
            LlamaLockedReportSites::with($db,$placeId,static function(LlamaLockedReportSites $locked) use($db,$placeId,$siteId,$plan):void {
                foreach ($plan['input'] as $key=>$raw) llama_scoped_report_save($db,$placeId,'site',$siteId,'campsite_record',$key,$raw,$locked);
            });
            $after=llama_research_apply_site_models($db,$placeId)[$siteId]['overrides']??[];
            foreach ($audit as $key=>$entry) if (!array_key_exists($key,$after) || !llama_place_report_values_equal($after[$key],$entry['value'],llama_report_question($key))) throw new RuntimeException('Site answer verification failed.');
        } else {
            admin_place_save_shared_report($db,$actor,$placeId,$plan['input']);
            $after=llama_place_report_current_place_answers($db,$placeId);
            foreach ($audit as $key=>$entry) if (empty($after[$key]['recorded']) || ($after[$key]['state']??'')!=='answered'
                || !llama_place_report_values_equal($after[$key]['value'],$entry['value'],llama_report_question($key))) throw new RuntimeException('Place answer verification failed.');
        }
        admin_users_audit($db,$actor,null,'universal_import.answers_applied','Applied reviewed source-backed answers.',
            ['place_id'=>$placeId,'site_id'=>$siteId?:null,'answers'=>$audit]);
        $db->commit();
        return count($audit);
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
