<?php
declare(strict_types=1);
require_once __DIR__.'/universal-import-answers.php';

const LLAMA_IMPORT_BULK_WRITE_LIMIT=500;

/** Exact Site code, explicitly identified parent, no ambiguous loops. Include
 * all saved sources about this Place, not just the convenient ones. */
function llama_import_bulk_sources(array $workspace,array $place,array $inventory): array
{
    $codes=[];$matched=[];$held=[];$blocked=[];
    foreach ($inventory as $site) {
        $code=trim((string)$site['site_code']);
        if ($code==='') continue;
        $codes[mb_strtolower($code)][]=$site;
    }
    foreach ($workspace['sources'] as $sid=>$preview) {
        foreach ($preview['rows'] as $i=>$row) {
            if (($row['kind']??'')!=='site') continue;
            $c=llama_import_review_candidate($row);
            $ref=$sid.':'.$i;
            $label=$c['name'].' · '.$preview['label'];
            $code=$c['answers']['site_number']['value']??null;
            $options=is_string($code)?($codes[mb_strtolower($code)]??[]):[];
            if ($c['parent']==='' || strcasecmp($c['parent'],$place['name'])!==0) {
                // An unidentified parent might describe the same Site.
                // Hold it for individual reconciliation rather than spreading
                // its answers, or silently ignoring a possible conflict.
                if ($c['parent']==='') {
                    $held[]=['label'=>$label,'reason'=>'Parent Place missing or conflicting'];
                    foreach ($options as $site) $blocked[(int)$site['id']]=true;
                }
                continue;
            }
            if (!is_string($code) || count($options)!==1 || $options[0]['site_code']!==$code
                || empty($options[0]['is_active'])) {
                $held[]=['label'=>$label,'reason'=>'No unique active exact Site code'];
                foreach ($options as $site) $blocked[(int)$site['id']]=true;
                continue;
            }
            $site=$options[0];$id=(int)$site['id'];
            $source=['candidate'=>$c,'row'=>$row,'label'=>$preview['label'],'hash'=>$preview['sha256']];
            try {llama_import_answer_identity([$ref=>$source],$place,$site);}
            catch (InvalidArgumentException $e) {
                $held[]=['label'=>$label,'reason'=>$e->getMessage()];$blocked[$id]=true;continue;
            }
            $matched[$id][$ref]=$source;
        }
    }
    foreach ($matched as $id=>$sources) {
        if (isset($blocked[$id]) || count($sources)>20) {
            $held[]=['label'=>'Site '.$id,'reason'=>'Unresolved identity or more than 20 source records; review individually'];
            unset($matched[$id]);
        } else ksort($matched[$id]);
    }
    ksort($matched);
    return ['matched'=>$matched,'held'=>$held];
}

function llama_import_bulk_group_id(string $key,array $row): string
{
    return hash('sha256',serialize([$key,$row['values']]));
}

/** One group represents the same field and proposed value, but each Site
 * still has its own source evidence, applicability and recorded values. */
function llama_import_bulk_plan(array $matched,array $models,array $inventory,?array $selected=null): array
{
    $sites=[];foreach ($inventory as $site) $sites[(int)$site['id']]=$site;
    $groups=[];$writes=[];$held=[];
    foreach ($matched as $id=>$sources) {
        if (!isset($models[$id],$sites[$id])) {$held[]=['label'=>'Site '.$id,'reason'=>'No canonical report target'];continue;}
        $model=$models[$id];
        $recorded=array_replace($model['imported'],$model['baseline'],$model['values'],$model['overrides']);
        $form=admin_place_site_applicability_input($model['values']);
        if (isset($model['place_type'])) $form['type']=(string)$model['place_type'];
        $facts=llama_import_answer_collect($sources,'site');
        $full=llama_import_answer_plan($facts,'site',$recorded,$form);
        $keys=[];
        foreach ($full['rows'] as $key=>$row) {
            $gid=llama_import_bulk_group_id($key,$row);
            $groups[$gid]??=['key'=>$key,'label'=>$row['label'],'values'=>$row['values'],'sites'=>[],'ready'=>0];
            $groups[$gid]['sites'][$id]=['code'=>$sites[$id]['site_code'],'status'=>$row['status'],
                'current'=>$row['current'],'evidence'=>$row['evidence']];
            if ($row['status']==='ready') {
                $groups[$gid]['ready']++;
                if ($selected===null || in_array($gid,$selected,true)) $keys[]=$key;
            }
        }
        if (!$keys) continue;
        $plan=$selected===null?$full:llama_import_answer_plan($facts,'site',$recorded,$form,$keys);
        if ($selected!==null && count($plan['input'])!==count($keys)) {
            throw new InvalidArgumentException('Include dependent answers in the same batch, or review the affected Site individually.');
        }
        foreach ($keys as $key) {
            $writes[$id][$key]=['raw'=>$plan['input'][$key],'value'=>$plan['rows'][$key]['values'][0],
                'evidence'=>$plan['rows'][$key]['evidence']];
        }
    }
    ksort($groups);
    if ($selected!==null) {
        if (!$selected || count($selected)>100 || count(array_unique($selected))!==count($selected)) throw new InvalidArgumentException('Select distinct answer groups.');
        foreach ($selected as $gid) if (!is_string($gid) || empty($groups[$gid]['ready'])) throw new InvalidArgumentException('An answer group is no longer ready.');
    }
    return ['groups'=>$groups,'writes'=>$writes,'held'=>$held,'write_count'=>array_sum(array_map('count',$writes))];
}

function llama_import_bulk_preview(PDO $db,array $workspace,int $placeId,?array $selected=null): array
{
    if ($placeId<1 || !llama_report_current_store_available($db)) throw new InvalidArgumentException('Select a valid Place with canonical answer storage.');
    $q=$db->prepare("SELECT id,name,status FROM places WHERE id=?");$q->execute([$placeId]);$place=$q->fetch(PDO::FETCH_ASSOC);
    if (!$place || !in_array($place['status'],['active','featured'],true)) throw new InvalidArgumentException('Select an active Place.');
    $q=$db->prepare('SELECT id,site_code,site_name,is_active FROM place_campsites WHERE place_id=? ORDER BY id LIMIT 1001');
    $q->execute([$placeId]);$inventory=$q->fetchAll(PDO::FETCH_ASSOC);
    if (count($inventory)>1000) throw new InvalidArgumentException('Inventory exceeds the current 1000-Site review limit.');
    $sources=llama_import_bulk_sources($workspace,$place,$inventory);
    $models=llama_research_apply_site_models($db,$placeId);
    $plan=llama_import_bulk_plan($sources['matched'],$models,$inventory,$selected);
    $plan['held']=array_merge($sources['held'],$plan['held']);
    // Include source snapshot and resolved database state in the approval.
    return $plan+['place'=>$place,'version'=>hash('sha256',serialize([$place,$inventory,$sources,$models,$plan]))];
}

function llama_import_bulk_publish(PDO $db,array $workspace,int $actor,int $placeId,array $selected,string $version): array
{
    if ($actor<1 || $db->inTransaction() || !preg_match('/^[a-f0-9]{64}$/D',$version)) throw new InvalidArgumentException('Confirm the current bulk review.');
    $db->beginTransaction();
    try {
        $q=$db->prepare('SELECT id FROM places WHERE id=? FOR UPDATE');$q->execute([$placeId]);
        if (!$q->fetchColumn()) throw new InvalidArgumentException('Place not found.');
        $q=$db->prepare('SELECT id FROM place_campsites WHERE place_id=? ORDER BY id FOR UPDATE');$q->execute([$placeId]);$q->fetchAll(PDO::FETCH_COLUMN);
        $full=llama_import_bulk_preview($db,$workspace,$placeId);
        if (!hash_equals($full['version'],$version)) throw new InvalidArgumentException('Inventory, source or answers changed. Review again.');
        $plan=llama_import_bulk_preview($db,$workspace,$placeId,$selected);
        if (!$plan['write_count'] || $plan['write_count']>LLAMA_IMPORT_BULK_WRITE_LIMIT) throw new InvalidArgumentException('Approve 1 to 500 answers per batch.');
        // Audit per Site to retain each observation within the existing
        // audit limit. Never silently truncate source evidence.
        $audits=[];
        foreach ($plan['writes'] as $id=>$answers) {
            foreach ($answers as $key=>$entry) $audits[$id][$key]=['value'=>$entry['value'],'evidence'=>$entry['evidence']];
            if (strlen(json_encode($audits[$id],JSON_THROW_ON_ERROR))>45000) throw new InvalidArgumentException('Evidence exceeds the per-Site audit limit. Review this Site individually.');
        }
        LlamaLockedReportSites::with($db,$placeId,static function(LlamaLockedReportSites $locked) use($db,$placeId,$plan):void {
            foreach ($plan['writes'] as $id=>$answers) {
                foreach ($answers as $key=>$entry) llama_scoped_report_save($db,$placeId,'site',$id,'campsite_record',$key,$entry['raw'],$locked);
            }
        });
        $after=llama_research_apply_site_models($db,$placeId);
        foreach ($audits as $id=>$answers) {
            foreach ($answers as $key=>$entry) {
                if (!array_key_exists($key,$after[$id]['overrides']??[]) ||
                    !llama_place_report_values_equal($after[$id]['overrides'][$key],$entry['value'],llama_report_question($key))) {
                    throw new RuntimeException('Bulk Site answer verification failed.');
                }
            }
            admin_users_audit($db,$actor,null,'universal_import.answers_applied','Applied reviewed bulk Site facts.',
                ['place_id'=>$placeId,'site_id'=>$id,'answers'=>$answers]);
        }
        $db->commit();
        return ['answers'=>$plan['write_count'],'sites'=>count($plan['writes'])];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
