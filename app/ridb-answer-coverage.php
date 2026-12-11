<?php
declare(strict_types=1);

require_once __DIR__.'/admin-place-sites.php';
require_once __DIR__.'/ridb-canonical.php';

/** Verify against the active question parser, not a truthiness check:
 * false, zero and an explicit empty selection are real answers. */
function llama_ridb_coverage_value(array $field,mixed $value): array
{
    if ($value===null) return ['state'=>'unanswered','value'=>null];
    try {
        return llama_place_report_parse_answer($field,llama_place_report_answer_form_value($field,$value));
    } catch (InvalidArgumentException $e) {
        return ['state'=>'invalid','value'=>null];
    }
}

/** Compare one mapped source destination with the effective local Site
 * answer. Overrides are respected even if they disagree with the provider. */
function llama_ridb_coverage_compare(?array $field,array $facts,array $blocked,array $local,array $overrides,string $key): string
{
    if (!$field || !in_array('site',(array)($field['report_scopes']??[]),true)) return 'no_destination';
    if (isset($blocked[$key])) return 'source_held';
    $expected=llama_ridb_coverage_value($field,$facts[$key]['value']??null);
    if ($expected['state']!=='answered') return 'source_invalid';
    $actual=llama_ridb_coverage_value($field,$local[$key]??null);
    if (array_key_exists($key,$overrides)) return 'override_preserved';
    if ($actual['state']==='invalid') return 'stored_invalid';
    if ($actual['state']!=='answered') return 'missing';
    return $actual['value']===$expected['value']?'matched':'different';
}

/** Classify distinct cached attributes, not claimed database writes. */
function llama_ridb_coverage_attribute(string $name,string $value,array $outcomes,string $identity='current'): array
{
    $match=llama_ridb_normalization_match($name);
    $keys=array_keys(llama_ridb_site_answer_entries($name,$value));
    $states=[];
    if (trim($value)==='') $status='empty';
    elseif ($identity!=='current') $status=$identity;
    elseif (($match['treatment']??'')==='layout_only') $status='metadata';
    elseif (!$keys) $status=$match?'recognized_not_compared':'unmapped';
    else {
        foreach ($keys as $key) $states[$key]=$outcomes[$key]??'not_compared';
        $distinct=array_unique(array_values($states));
        $status=count($distinct)===1?$distinct[0]:'mixed';
    }
    return ['status'=>$status,'category'=>$match['category']??'Unrecognized attributes','destinations'=>$states];
}

function llama_ridb_coverage_cached_attributes(array $raw,array $rows): array
{
    $embedded=$raw['ATTRIBUTES']??$raw['Attributes']??$raw['attributes']??[];
    if (is_array($embedded)) foreach ($embedded as $attribute) {
        if (!is_array($attribute)) continue;
        $rows[]=['attribute_name'=>llama_ridb_record_value($attribute,['AttributeName','AttributeKey','attributeName'],''),
            'attribute_value'=>llama_ridb_record_value($attribute,['AttributeValue','AttributeText','attributeValue'],'')];
    }
    $unique=[];
    foreach ($rows as $row) {
        $name=trim((string)($row['attribute_name']??''));
        $value=trim((string)($row['attribute_value']??''));
        if ($name==='') continue;
        $unique[serialize([$name,$value])]=['attribute_name'=>$name,'attribute_value'=>$value];
    }
    return array_values($unique);
}

function llama_ridb_coverage_raw_summary(array $records,array $attrs,array $owners,array $outcomes,array $identity): array
{
    $result=['total'=>0,'counts'=>[],'groups'=>[]];
    foreach ($records as $key=>$raw) {
        foreach (llama_ridb_coverage_cached_attributes($raw,$attrs[$key]??[]) as $row) {
            $name=$row['attribute_name'];$value=$row['attribute_value'];
            $owner=$owners[$key]??null;
            $item=llama_ridb_coverage_attribute($name,$value,$outcomes[$owner]??[],$identity[$key]??'identity_held');
            $status=$item['status'];$category=$item['category'];
            $result['total']++;
            $result['counts'][$status]=($result['counts'][$status]??0)+1;
            $group=&$result['groups'][$category][$name];
            if (!is_array($group)) $group=['counts'=>[],'examples'=>[],'destinations'=>[]];
            $group['counts'][$status]=($group['counts'][$status]??0)+1;
            foreach ($item['destinations'] as $destination=>$state) $group['destinations'][$destination]=true;
            $example=function_exists('mb_substr')?mb_substr($value,0,200):substr($value,0,200);
            if (count($group['examples'])<4 && !in_array($example,$group['examples'],true)) $group['examples'][]=$example;
            unset($group);
        }
    }
    ksort($result['groups'],SORT_NATURAL|SORT_FLAG_CASE);
    foreach ($result['groups'] as &$group) ksort($group,SORT_NATURAL|SORT_FLAG_CASE);
    unset($group);
    return $result;
}

/** Bounded, read-only verification against the existing production readers.
 * Counts are a snapshot, not claimed writes. The source comparison is limited
 * to the shared deterministic Site translator, not every RIDB attribute. */
function llama_ridb_answer_coverage(PDO $db,PDO $cache,int $placeId,string $facilityId): array
{
    $fields=llama_report_questions();
    $placeCount=0;$placeInvalid=0;
    foreach (llama_place_report_current_place_answers($db,$placeId) as $key=>$answer) {
        if (empty($answer['recorded']) || !isset($fields[$key])) continue;
        $parsed=llama_ridb_coverage_value($fields[$key],llama_place_report_current_answer_legacy_value($answer));
        if ($parsed['state']==='answered') $placeCount++;
        elseif ($parsed['state']==='invalid') $placeInvalid++;
    }
    $catalog=admin_place_campsite_form_catalog($db,$placeId);
    $siteCount=0;$baselineCount=0;$overrideCount=0;$invalidCount=0;
    $localById=[];
    foreach ($catalog as $site) {
        if (strtolower($site['source_provider'])!=='ridb') continue;
        $id=(int)$site['scope_id'];$localById[$id]=$site;$siteCount++;
        foreach ($site['form_values'] as $key=>$value) {
            $field=$fields[$key]??null;
            if (!$field || !in_array('site',(array)($field['report_scopes']??[]),true)) continue;
            $parsed=llama_ridb_coverage_value($field,$value);
            if ($parsed['state']==='invalid') {$invalidCount++;continue;}
            if ($parsed['state']!=='answered') continue;
            if (array_key_exists($key,$site['override_values'])) $overrideCount++;
            else $baselineCount++;
        }
    }
    $summary=['place_answers'=>$placeCount,'place_invalid'=>$placeInvalid,'sites'=>$siteCount,
        'site_baseline_answers'=>$baselineCount,'site_override_answers'=>$overrideCount,'site_invalid'=>$invalidCount,
        'compared_sites'=>0,'source_status'=>'verified','questions'=>[],'outcomes'=>[]];
    $records=[];$rows=[];$allRecords=[];$identity=[];
    foreach (llama_ridb_canonical_site_rows($cache,$facilityId) as $row) {
        $raw=json_decode((string)($row['source_json']??''),true);
        if (!is_array($raw)) { $summary['source_status']='invalid_cache';return $summary; }
        $raw+=['CampsiteName'=>$row['campsite_name'],'CampsiteType'=>$row['campsite_type']];
        $key='site:'.(string)$row['ridb_campsite_id'];$allRecords[$key]=$raw;
        if (llama_ridb_site_management_record($raw)) { $identity[$key]='non_site';continue; }
        $records[$key]=$raw;$rows[$key]=$row;
    }
    $attrs=[];
    foreach (llama_ridb_canonical_attribute_rows($cache,$facilityId) as $row) $attrs['site:'.$row['ridb_campsite_id']][]=$row;
    if (!$records) { $summary['source_status']='no_cached_sites';$summary['raw_attributes']=llama_ridb_coverage_raw_summary($allRecords,$attrs,[],[],$identity);return $summary; }
    $active=[];
    foreach ($localById as $id=>$site) $active['site:'.$site['source_external_id']]=$id;
    $screen=llama_ridb_site_import_screen($db,$placeId,$records,$facilityId);
    $inventory=llama_ridb_canonical_inventory($records,$rows,$active,llama_ridb_site_links($db,$placeId),$facilityId,$screen['review']);
    if ($inventory['reason']!==null) { $summary['source_status']=$inventory['reason'];$summary['raw_attributes']=llama_ridb_coverage_raw_summary($allRecords,$attrs,[],[],$identity);return $summary; }
    $owners=[];$siteOutcomes=[];
    foreach ($inventory['groups'] as $owner=>$keys) foreach ($keys as $key=>$_) { $owners[$key]=$owner;$identity[$key]='current'; }
    foreach ($records as $key=>$raw) if (!isset($owners[$key])) $identity[$key]='retired';
    foreach ($inventory['groups'] as $id=>$keys) {
        if (!isset($localById[$id])) continue;
        $source=[];
        foreach ($keys as $key=>$_) {
            $raw=$records[$key];
            $attributes=llama_ridb_coverage_cached_attributes($raw,$attrs[$key]??[]);
            $source[]=['raw'=>$raw,'attrs'=>$attributes,'label'=>$key];
        }
        $extracted=llama_ridb_site_answer_extract($source);
        $site=$localById[$id];$summary['compared_sites']++;
        foreach ($extracted['facts']+$extracted['blocked'] as $key=>$_) {
            $field=$fields[$key]??null;
            $status=llama_ridb_coverage_compare($field,$extracted['facts'],$extracted['blocked'],$site['form_values'],$site['override_values'],$key);
            $siteOutcomes[$id][$key]=$status;
            $summary['outcomes'][$status]=($summary['outcomes'][$status]??0)+1;
            if (!isset($summary['questions'][$key])) $summary['questions'][$key]=[
                'label'=>$field['label']??$key,'section'=>$field['layout_section']??$field['section']??'unmapped','counts'=>[]];
            $counts=&$summary['questions'][$key]['counts'];
            $counts[$status]=($counts[$status]??0)+1;unset($counts);
        }
    }
    $summary['raw_attributes']=llama_ridb_coverage_raw_summary($allRecords,$attrs,$owners,$siteOutcomes,$identity);
    uasort($summary['questions'],static fn($a,$b)=>strnatcasecmp($a['section'].' '.$a['label'],$b['section'].' '.$b['label']));
    return $summary;
}
