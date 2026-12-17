<?php
declare(strict_types=1);

require_once __DIR__.'/ridb-place-amenities.php';
require_once __DIR__.'/ridb-site-answers.php';

// Keep only fields consumed by the existing questionnaire. A provider
// record never supplies an inferred signal rating or shade score.
function llama_rec_answer_source(array $info,array $roster,array $sites): array
{
    $html=(string)($info['facility_description_map']['Facilities']??'');
    $rows=[];
    foreach ($roster as $raw) {
        $id=$raw['campsite_id']??'';
        if (!isset($sites[$id])) continue;
        $attrs=[];
        foreach (llama_ridb_site_attribute_rows($raw,[]) as $a) {
            $canonical=llama_ridb_normalization_match($a['attribute_name'])['canonical']??'';
            if (!in_array($canonical,['site_length','site_width','parking_length','overhead_clearance',
                'tent_pad_length','tent_pad_width','tent_pad_present','max_people','max_vehicles',
                'picnic_table','fire_ring','grill','lantern_post','food_storage','parking_surface',
                'parking_grade','parking_type','checkin_time','checkout_time','capacity_size_rating','campfire_allowed'],true)) continue;
            if (strlen($a['attribute_name'])<=100 && strlen($a['attribute_value'])<=100) $attrs[]=$a;
        }
        $camp=llama_camp_overnight_site($raw['campsite_type'],$raw['type_of_use']);
        if ($attrs || ($camp && $html!=='')) $rows[$id]=compact('camp','attrs');
    }
    return ['html'=>$html,'rows'=>$rows];
}

function llama_rec_fill_answers(PDO $db,int $place,string $facility,array $source): int
{
    if (!$source['rows'] && !$source['html']) return 0;
    require_once __DIR__.'/ridb-canonical.php';
    $db->beginTransaction();
    try {
        $q=$db->prepare('SELECT type FROM places WHERE id=? FOR UPDATE');
        $q->execute([$place]);
        $developed=in_array($q->fetchColumn(),['developed-campground','campground'],true);
        $q=$db->prepare("SELECT source_external_id FROM place_external_sources WHERE place_id=?
            AND source_provider='ridb' AND source_type='facility' FOR UPDATE");
        $q->execute([$place]);
        $links=array_unique(array_map('strval',$q->fetchAll(PDO::FETCH_COLUMN)));
        if (!in_array($facility,$links,true)) throw new RuntimeException('Facility link changed');
        $count=count($links)===1 ? llama_ridb_canonical_fill_shared_amenities($db,$place,
            llama_ridb_place_amenity_columns($source['html'],$developed)) : 0;
        $defaults=llama_camp_site_defaults($source['html'],$developed);
        $q=$db->prepare("SELECT id,source_external_id FROM place_campsites WHERE place_id=?
            AND source_provider='ridb' AND is_active=1 ORDER BY id FOR UPDATE");
        $q->execute([$place]);
        $sites=$q->fetchAll(PDO::FETCH_KEY_PAIR);
        $q=$db->prepare("SELECT f.campsite_id,f.feature_key,f.qualifier FROM place_campsite_features f
            JOIN place_campsites c ON c.id=f.campsite_id WHERE c.place_id=? AND f.is_active=1");
        $q->execute([$place]);
        $seen=[];
        foreach ($q as $row) {
            $key=llama_ridb_normalization_match((string)$row['qualifier'])['canonical']??$row['feature_key'];
            $seen[$row['campsite_id']][$key]=true;
        }
        $q=$db->prepare("SELECT target_id,question_key FROM place_report_current_answers WHERE place_id=?
            AND target_scope='site' AND target_source='campsite_record'");
        $q->execute([$place]);
        $answered=[];
        foreach ($q as $row) $answered[$row['target_id']][$row['question_key']]=true;
        $insert=$db->prepare("INSERT INTO place_campsite_features
            (campsite_id,feature_key,feature_value,qualifier,source_provider,source_external_id,sort_order,is_active)
            VALUES(?,?,?,?,'recreation.gov',?,0,1)");
        foreach ($sites as $id=>$key) {
            $row=$source['rows'][$key]??null;
            if (!$row) continue;
            $attrs=$row['attrs'];
            $raw=llama_ridb_site_answer_extract([['attrs'=>$attrs]]);
            foreach (array_merge($attrs,$row['camp']?$defaults:[]) as $index=>$a) {
                $name=$a['attribute_name'];
                $value=$a['attribute_value'];
                $canonical=llama_ridb_normalization_match($name)['canonical']??'';
                if (!$canonical || isset($seen[$id][$canonical])) continue;
                $entries=llama_ridb_site_answer_entries($name,$value);
                if (!$entries || array_intersect_key($entries,$answered[$id]??[]) || array_intersect_key($entries,$raw['blocked'])) continue;
                if ($index>=count($attrs) && array_intersect_key($entries,$raw['facts'])) continue;
                if (!array_filter($entries,static fn($v)=>$v!==null)) continue;
                if ($canonical==='fire_ring' && !$developed && ($entries['amenity_fire_ring']??null)==='1'
                    && $index<count($attrs) && !preg_match('/\b(?:metal|steel)\b/i',$name.' '.$value)) continue;
                $insert->execute([$id,$canonical,$value,$name,$key]);
                $seen[$id][$canonical]=true;
                ++$count;
            }
        }
        $db->commit();
        return $count;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
