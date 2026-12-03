<?php
declare(strict_types=1);

require_once __DIR__.'/admin-resources.php';
require_once __DIR__.'/research-scout-reviews.php';
require_once __DIR__.'/research-scout-resource-matching.php';

/** A positive shared amenity proves presence, not its location, quantity,
 * access policy, fee, or that several services share one building. */
function llama_research_resource_definitions(): array
{
    return [
        'amenity_toilets'=>['name'=>'Shared restrooms','type'=>'restroom_facility','service'=>'toilet','values'=>['pit','flush','portable','present_unknown_type']],
        'amenity_potable_water'=>['name'=>'Shared potable water','type'=>'water_station','service'=>'potable_water','values'=>['1','2']],
        'amenity_water_filling_station'=>['name'=>'Drinking-water filling station','type'=>'water_station','service'=>'water_fill','values'=>['1']],
        'amenity_showers'=>['name'=>'Shared showers','type'=>'shower_facility','service'=>'shower','values'=>['1']],
        'amenity_laundry'=>['name'=>'Shared laundry','type'=>'laundry','service'=>'laundry','values'=>['1']],
        'amenity_dump_station'=>['name'=>'Dump station','type'=>'dump_station','service'=>'dump_station','values'=>['1']],
        'amenity_trash'=>['name'=>'Shared trash disposal','type'=>'waste_disposal','service'=>'trash','values'=>['1']],
        'amenity_recycling'=>['name'=>'Shared recycling','type'=>'waste_disposal','service'=>'recycling','values'=>['1']],
        'amenity_wifi'=>['name'=>'Shared WiFi','type'=>'other','service'=>'other','values'=>['1']],
    ];
}

function llama_research_resource_confirmed_value(array $current,string $key): ?string
{
    $answer = $current[$key] ?? [];
    if (empty($answer['recorded']) || ($answer['state'] ?? '') !== 'answered') return null;
    $value = $answer['value'] ?? null;
    if (is_bool($value)) return $value ? '1':'0';
    return is_string($value) || is_int($value) ? (string)$value:null;
}

function llama_research_resource_candidates(array $current,array $evidence=[]): array
{
    if (llama_research_resource_confirmed_value($current,'amenity_none') === '1') return [];
    $out = [];
    foreach (llama_research_resource_definitions() as $key=>$def) {
        $value = llama_research_resource_confirmed_value($current,$key);
        $item = $evidence[$key] ?? null;
        $confirmed = $value !== null && in_array($value,$def['values'],true);
        // A recorded No or Unknown is not permission to create a Resource
        // from a competing unapproved research proposal.
        if (!$confirmed && !empty($current[$key]['recorded'])) continue;
        if (!$confirmed) $value = $item['value'] ?? null;
        if (!in_array($value,$def['values'],true)) continue;
        $source = $item && $item['value']===$value ? $item:null;
        $out[$key] = $def+['key'=>$key,'value'=>$value,'confirmed'=>$confirmed,
            'status'=>$key==='amenity_potable_water' && $value==='2' ? 'seasonal':'unknown',
            'source_label'=>$source['source_label'] ?? 'Current Place Scout Report',
            'source_url'=>$source['source_url'] ?? '',
            'evidence'=>$source['evidence'] ?? 'The recorded Place answer confirms a shared amenity.'];
    }
    return $out;
}

/** Reuse the saved Place research. No extra paid calls for Resource presence. */
function llama_research_resource_discover(PDO $db,int $placeId,string $runId): array
{
    $run = llama_research_run_get($db,$placeId,$runId);
    $batch = $run['result']['campground_batch'] ?? null;
    if (!is_array($batch)) throw new InvalidArgumentException('Campground research unavailable.');
    $evidence = []; $conflicts = [];
    foreach ($batch['review_runs'] as $groupId) {
        $group = llama_research_run_get($db,$placeId,$groupId);
        if (!$group) continue;
        $items = llama_research_review_proposals($group['result']);
        $states = llama_research_review_states($db,$groupId,$items);
        foreach ($items as $hash=>$item) {
            $key = $item['key'];
            if ($item['scope'] !== 'place' || !isset(llama_research_resource_definitions()[$key])
                || ($states[$hash]['decision'] ?? '') === 'rejected'
                || (!empty($batch['auto_apply']) && empty($states[$hash]['applied_at']))) continue;
            if (isset($evidence[$key]) && $evidence[$key]['value'] !== $item['value']) $conflicts[$key] = true;
            $evidence[$key] = $item;
        }
    }
    foreach ($conflicts as $key=>$_) unset($evidence[$key]);
    return llama_research_resource_match_findings(
        llama_research_resource_candidates(llama_place_report_current_place_answers($db,$placeId),$evidence),
        llama_research_resource_map_candidates($db,$placeId));
}

/** Any existing matching service, type, or name (including archived records)
 * blocks another automatic placeholder. Unknown building relationships are
 * left alone, rather than merging Resources or inventing additional ones.
 */
function llama_research_resource_duplicate(array $candidate,array $rows): bool
{
    foreach ($rows as $row) {
        if (strcasecmp((string)$row['name'],$candidate['name'])===0
            || ($candidate['service'] !== 'other' && $row['service_type']===$candidate['service'])
            || ($candidate['type'] !== 'other' && $row['resource_type']===$candidate['type']
                && (in_array($candidate['type'],['restroom_facility','shower_facility','laundry','dump_station'],true)
                    || empty($row['service_type'])))
            || ($candidate['key']==='amenity_wifi' && preg_match('/\bwi[ -]?fi\b/i',(string)$row['name']))) return true;
    }
    return false;
}

/** Apply only current positive Place facts with a saved discovery snapshot.
 * Parent lock and one transaction protect repeat runs and incomplete writes.
 */
function llama_research_resource_apply(PDO $db,int $placeId,int $actor,array $findings): array
{
    if ($actor<1 || $placeId<1 || !llama_resource_parent_place_ready($db)) {
        throw new InvalidArgumentException('Linked Resources are unavailable.');
    }
    $db->beginTransaction();
    try {
        $lock=$db->prepare('SELECT id FROM places WHERE id=? AND status NOT IN ("removed","archived") FOR UPDATE');
        $lock->execute([$placeId]);
        if (!$lock->fetchColumn()) throw new InvalidArgumentException('Place unavailable.');
        $current=llama_place_report_current_place_answers($db,$placeId);
        $confirmed=llama_research_resource_candidates($current);
        $stmt=$db->prepare('SELECT r.id,r.name,r.resource_type,s.service_type FROM resources r
            LEFT JOIN resource_services s ON s.resource_id=r.id WHERE r.parent_place_id=? FOR UPDATE');
        $stmt->execute([$placeId]);
        $rows=$stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $map=llama_research_resource_map_candidates($db,$placeId);
        $live=llama_research_resource_match_findings($confirmed,$map);
        $created=[]; $linked=[]; $remaining=0; $existing=0; $outcomes=[];
        foreach ($findings as $key=>$item) {
            if (!isset($confirmed[$key]) || $confirmed[$key]['value'] !== $item['value'] || empty($item['confirmed'])) {
                $remaining++; $outcomes[$key]='Not saved: Place answer is missing or changed.'; continue;
            }
            $candidate=$confirmed[$key];
            $matches=$live[$key]['mapped_matches']??[];
            $previous=$item['mapped_matches']??[];
            $linkedHere=0; $uncertain=false;
            foreach ($matches as $id=>$match) {
                if (isset($linked[$id])) continue;
                // Discovery must be saved before application. A changed or
                // newly appearing candidate is held for review, not guessed.
                if (!$map['complete'] || $match['decision']!=='link' || ($previous[$id]??null)!==$match) {
                    $uncertain=true; continue;
                }
                $resourceId=llama_research_resource_link_mapped($db,$placeId,$actor,$match,$map['place_name'],$candidate);
                if (!$resourceId) { $uncertain=true; continue; }
                $linked[$resourceId]=$resourceId; $linkedHere++;
                foreach ($map['rows'] as $sourceRow) {
                    if ((int)$sourceRow['id']===$resourceId) $rows[]=$sourceRow;
                }
            }
            // Existing matching facilities may be separate physical sites;
            // retain all of them. Never create an unmapped duplicate when a
            // nearby or changed imported record could already be the facility.
            $hasExisting=llama_research_resource_duplicate($candidate,$rows);
            if ($uncertain || !$map['complete'] || ($previous && !$matches && !$hasExisting)) {
                $remaining++;
                $outcomes[$key]=($linkedHere ? $linkedHere.' mapped Resources linked. ':'').'Nearby or changed Resources need review; no duplicate created.';
                continue;
            }
            if ($hasExisting) {
                $existing++;
                $outcomes[$key]=$linkedHere ? $linkedHere.' existing mapped Resources linked; GPS preserved.':'Existing Resource or related service; preserved.';
                continue;
            }
            $url=$item['source_url'] ?? '';
            if ($url!=='' && !llama_research_pilot_web_url($url)) $url='';
            $service=$candidate['service'];
            $notes='Shared amenity reported for this Place; exact location and quantity not established. Source: '
                .($item['source_label'] ?? 'Current Place Scout Report').'. '
                .($item['evidence'] ?? '');
            $resourceId=admin_resource_save($db,$actor,0,[
                'parent_place_id'=>$placeId,'name'=>mb_substr($map['place_name'],0,110).' - '.$candidate['name'],'resource_type'=>$candidate['type'],
                'coordinates'=>'','marker_service_type'=>$service,'status'=>$candidate['status'],
                'hours_mode'=>'unknown','access_policy'=>'unknown',
                'services'=>[$service=>['enabled'=>'1','status'=>$candidate['status'],'fee_status'=>'unknown']],
                'source_provider'=>'Research Scout','source_external_id'=>'place:'.$placeId.':'.$key,
                'source_url'=>$url,'notes'=>$notes,
            ],true);
            $created[]=$resourceId;
            $rows[]=['id'=>$resourceId,'name'=>$candidate['name'],'resource_type'=>$candidate['type'],'service_type'=>$service];
            $outcomes[$key]='Created; GPS pin needed.';
        }
        if ($linked) admin_users_audit($db,$actor,null,'research_scout.mapped_resources_linked',
            'Linked existing mapped OSM Resources to their supported Parent Place.',
            ['place_id'=>$placeId,'resource_ids'=>array_values($linked),'outcomes'=>$outcomes]);
        if ($created) admin_users_audit($db,$actor,null,'research_scout.linked_resources_created',
            'Created unmapped linked Resources from confirmed Place answers.',
            ['place_id'=>$placeId,'resource_ids'=>$created,'outcomes'=>$outcomes]);
        $db->commit();
        return ['applied'=>count($created),'remaining'=>$remaining,'existing'=>$existing,
            'resource_ids'=>$created,'linked_ids'=>array_values($linked),'outcomes'=>$outcomes];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
