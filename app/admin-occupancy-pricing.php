<?php
declare(strict_types=1);

require_once __DIR__ . '/admin-campsite-pricing.php';

/** Only unqualified explicitly assigned Site rows can use this editor. */
function admin_cpr_occupancy_simple_row(array $row): bool
{
    $match=$row['match'];
    if (!empty($match['feature_ids']) || !empty($match['area_ids'])) return false;
    if (empty($match['site_ids']) && !in_array($row['unit'],['week','month','stay','season'],true)) return false;
    foreach (['category','layout','hookups','site_type','raw_type','legacy_category','legacy_site','loop'] as $key)
        if (!empty($match[$key])) return false;
    return in_array($row['unit'],['night','day','week','month','stay','season'],true) && empty($row['needs_review']);
}

/** Keep a single shared rate row for identical occupancy tiers. */
function admin_cpr_occupancy_snapshot(array $doc): array
{
    return ['editable'=>empty($doc['invalid']) && ($doc['profile']['mode'] ?? 'detailed') === 'detailed',
        'version'=>hash('sha256',json_encode($doc,JSON_THROW_ON_ERROR)),
        'rows'=>array_values(array_filter($doc['rows'],static fn($r)=>!empty($r['occupancy_tiers']))),
        'convertible'=>array_values(array_filter($doc['rows'],static fn($r)=>empty($r['occupancy_tiers']) && admin_cpr_occupancy_simple_row($r))),
        'extended'=>array_values(array_filter($doc['rows'],static fn($r)=>empty($r['occupancy_tiers']) && in_array($r['unit'],['week','month','stay','season'],true) && admin_cpr_occupancy_simple_row($r)))];
}

/** Pure mutation: refuse ambiguous explicit Site matches, never silently
 * replace flat rates, and preserve unrelated units, fees and requirements. */
function admin_cpr_occupancy_merge(array $doc, array $change): array
{
    $op=$change['operation'] ?? '';
    $id=$change['id'] ?? '';
    if (!in_array($op,['save','delete'],true) || !is_string($id)) throw new InvalidArgumentException('Invalid group-size rate change.');
    $index=array_search($id,array_column($doc['rows'],'id'),true);
    $convert=($change['convert_flat'] ?? false) === true;
    $extended=($change['extended_flat'] ?? false) === true;
    if ($id !== '' && ($index === false || (!admin_cpr_occupancy_simple_row($doc['rows'][$index]))
        || (empty($doc['rows'][$index]['occupancy_tiers']) && !($convert && $op==='save')
            && !($extended && in_array($doc['rows'][$index]['unit'],['week','month','stay','season'],true)))
        || ($extended && !empty($doc['rows'][$index]['occupancy_tiers'])))) {
        throw new InvalidArgumentException('Group-size rate no longer exists.');
    }
    if ($op === 'delete') {
        if ($index === false) throw new InvalidArgumentException('Select a group-size rate.');
        array_splice($doc['rows'],$index,1);
        return llama_pricing_validate($doc);
    }
    $ids=$change['site_ids'] ?? null;
    if (!is_array($ids) || !array_is_list($ids) || (!$ids && !$extended) || count($ids)>250) throw new InvalidArgumentException('Select one to 250 Sites.');
    foreach ($ids as $siteId) if (!is_int($siteId) || $siteId<1) throw new InvalidArgumentException('Invalid Site selection.');
    $ids=array_values(array_unique($ids)); sort($ids,SORT_NUMERIC);
    $unit=$change['unit'] ?? '';
    if (!in_array($unit,['night','day','week','month','stay','season'],true)) throw new InvalidArgumentException('Choose a valid rate unit.');
    if ($extended && !in_array($unit,['week','month','stay','season'],true)) throw new InvalidArgumentException('Choose an extended-stay rate unit.');
    if ($convert) {
        if ($index===false || !empty($doc['rows'][$index]['occupancy_tiers'])) throw new InvalidArgumentException('Select an existing flat rate to convert.');
        $oldIds=$doc['rows'][$index]['match']['site_ids'];
        sort($oldIds,SORT_NUMERIC);
        if ($ids!==$oldIds || $unit!==$doc['rows'][$index]['unit']) throw new InvalidArgumentException('Conversion must retain the exact Sites and rate unit of the original flat rate.');
    }
    // Exact Site-specific rates must not compete at the same precedence.
    // An inherited general rate stays intact, including on other Sites.
    foreach ($doc['rows'] as $i=>$row) {
        if ($i === $index || $row['unit'] !== $unit) continue;
        $existing=$row['match']['site_ids'] ?? [];
        if ($ids ? !array_intersect($ids,$existing) : (bool)$existing) continue;
        if (!$ids && !admin_cpr_occupancy_simple_row($row)) continue;
        throw new InvalidArgumentException('A selected Site already has an explicit rate in this unit. Review or remove that rate before adding tiers.');
    }
    $name=$change['name'] ?? '';
    if (!is_string($name) || trim($name)==='' || mb_strlen($name)>120) throw new InvalidArgumentException('Enter a group-size rate name.');
    $row=['id'=>$index === false ? 'cpr-occupancy-'.substr(hash('sha256',$unit.':'.implode(',',$ids)),0,40) : $id,
        'name'=>trim($name),'unit'=>$unit,'match'=>$ids ? ['site_ids'=>$ids,'site_selection'=>true,'site_override'=>true] : [],
        'notes'=>$change['notes'] ?? '', 'source_url'=>$change['source_url'] ?? '', 'verified_on'=>$change['verified_on'] ?? ''];
    if ($extended) {
        if (!is_array($change['schedule'] ?? null)) throw new InvalidArgumentException('Enter the extended-stay rates.');
        $row+=array_intersect_key($change['schedule'],array_flip(['price','weekend_price','holiday_price','holiday_prices','seasons']));
    } else {
        $row['occupancy_tiers']=$change['tiers'] ?? null;
    }
    if (isset($change['stay_terms'])) $row['stay_terms']=$change['stay_terms'];
    elseif ($index!==false && isset($doc['rows'][$index]['stay_terms']) && $unit===$doc['rows'][$index]['unit']) $row['stay_terms']=$doc['rows'][$index]['stay_terms'];
    if ($index === false) $doc['rows'][]=$row; else $doc['rows'][$index]=$row;
    $doc=llama_pricing_validate($doc);
    $saved=$doc['rows'][$index === false ? count($doc['rows'])-1 : $index];
    foreach ($saved['occupancy_tiers'] ?? [$saved] as $tier) {
        if (llama_pricing_row_price($doc,$tier,null)['state']!=='priced') throw new InvalidArgumentException('Enter at least one published amount for each group-size tier.');
    }
    return $doc;
}

function admin_cpr_save_occupancy(PDO $db,int $placeId,int $actorId,string $version,array $change): array
{
    if ($placeId<1 || $actorId<1 || strlen($version)!==64 || $db->inTransaction()) throw new InvalidArgumentException('Invalid group-size pricing request.');
    $db->beginTransaction();
    try {
        $lock=$db->prepare('SELECT id,type FROM places WHERE id=? FOR UPDATE');
        $lock->execute([$placeId]);
        $place=$lock->fetch(PDO::FETCH_ASSOC);
        if (!$place) throw new InvalidArgumentException('Place not found.');
        $doc=llama_pricing_document($db,$place);
        $before=admin_cpr_occupancy_snapshot($doc);
        if (!$before['editable']) throw new InvalidArgumentException('Use valid Detailed pricing before editing group-size rates.');
        if (!hash_equals($before['version'],$version)) throw new RuntimeException('Pricing changed. Reload before saving.',409);
        $next=admin_cpr_occupancy_merge($doc,$change);
        if ($change['operation']==='save') {
            $ids=$change['site_ids'];
            $selected=array_fill_keys($ids,true);
            $sites=array_values(array_filter(llama_place_campsites($db,$placeId,null,true),static fn($s)=>isset($selected[(int)$s['id']])));
            if (count($sites)!==count($selected)) throw new InvalidArgumentException('All selected Sites must belong to this Place.');
            $unit=$change['unit'];
            foreach ($sites as $site) {
                $site['place_type']=$place['type'];
                if ((llama_pricing_site_unit($site)==='day')!==($unit==='day')) throw new InvalidArgumentException('Day-use and overnight rates must target the appropriate Site types.');
            }
            $seasonIds=array_map('intval',array_column(llama_seasons_for_place($db,$placeId,true),'id'));
            if (!$ids && $place['type']==='day-use') throw new InvalidArgumentException('Extended-stay pricing requires overnight camping.');
            foreach (($change['extended_flat'] ?? false) === true ? [$change['schedule']] : $change['tiers'] as $tier) foreach ($tier['seasons'] ?? [] as $period) {
                if (isset($period['season_id']) && !in_array((int)$period['season_id'],$seasonIds,true)) throw new InvalidArgumentException('A rate season does not belong to this Place.');
            }
        }
        $json=json_encode($next,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $exists=$db->prepare('SELECT place_id FROM place_rules WHERE place_id=? FOR UPDATE');
        $exists->execute([$placeId]);
        if ($exists->fetchColumn()) $db->prepare('UPDATE place_rules SET rate_cards_json=? WHERE place_id=?')->execute([$json,$placeId]);
        else $db->prepare('INSERT INTO place_rules (place_id,rate_cards_json) VALUES (?,?)')->execute([$placeId,$json]);
        admin_users_audit($db,$actorId,null,'place.occupancy_pricing_updated','Updated group-size pricing.',['place_id'=>$placeId,'operation'=>$change['operation']]);
        $db->commit();
        return ['success'=>true,'occupancy_pricing'=>admin_cpr_occupancy_snapshot($next)];
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}
