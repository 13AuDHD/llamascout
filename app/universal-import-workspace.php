<?php
declare(strict_types=1);
require_once __DIR__.'/universal-import-review.php';
require_once __DIR__.'/site-inventory-import.php';

const LLAMA_IMPORT_WORKSPACE_SOURCES=5;
const LLAMA_IMPORT_WORKSPACE_BYTES=2*1024*1024;

function llama_import_workspace_load(mixed $saved,int $actor): array
{
    if (!is_array($saved) || ($saved['actor']??null)!==$actor || !is_array($saved['sources']??null)) {
        return ['actor'=>$actor,'sources'=>[]];
    }
    return $saved;
}

/** Session-scoped source snapshots. No raw image, PDF bytes or credentials.
 * Different extraction passes of the same source replace the old snapshot. */
function llama_import_workspace_add(array $workspace,array $preview): array
{
    $id=hash('sha256',(string)($preview['sha256']??'').'|'.(string)($preview['label']??''));
    if (!isset($workspace['sources'][$id]) && count($workspace['sources'])>=LLAMA_IMPORT_WORKSPACE_SOURCES) {
        throw new InvalidArgumentException('Workspace holds five sources. Remove a source before adding another.');
    }
    $workspace['sources'][$id]=$preview;
    if (strlen(serialize($workspace))>LLAMA_IMPORT_WORKSPACE_BYTES) {
        throw new InvalidArgumentException('Workspace size limit reached. Remove a source or inspect a smaller section.');
    }
    return ['workspace'=>$workspace,'id'=>$id];
}

/** Reconcile only possible identities, never publish or join records on a
 * loose name match. Resources with identical names may be distinct buildings.
 * Same Site number without a known parent is never grouped. */
function llama_import_workspace_groups(array $workspace): array
{
    $groups=[];
    foreach ($workspace['sources'] as $sourceId=>$preview) {
        foreach ($preview['rows']??[] as $index=>$row) {
            $c=llama_import_review_candidate($row);
            $name=$c['name'];$kind=$c['kind'];
            if ($name==='' || !in_array($kind,['place','site'],true)) continue;
            if ($kind==='site') {
                $code=$c['answers']['site_number']['value']??null;
                if ($c['parent']==='' || !is_string($code) || $code==='') continue;
                $identity=[$kind,mb_strtolower($c['parent']),mb_strtolower($code),
                    mb_strtolower((string)($c['answers']['site_loop']['value']??''))];
            } else {
                $identity=[$kind,mb_strtolower($name),mb_strtolower((string)($c['answers']['state']['value']??''))];
            }
            $key=hash('sha256',json_encode($identity,JSON_THROW_ON_ERROR));
            $groups[$key]??=['kind'=>$kind,'name'=>$name,'parent'=>$c['parent'],'sources'=>[],'facts'=>[]];
            $groups[$key]['sources'][$sourceId]=true;
            foreach ($c['answers'] as $field=>$answer) {
                $g=&$groups[$key]['facts'][$field];
                $g??=['label'=>$answer['label'],'values'=>[]];
                $valueKey=json_encode($answer['value'],JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
                $g['values'][$valueKey]??=['value'=>$answer['value'],'sources'=>[]];
                $g['values'][$valueKey]['sources'][$sourceId]=true;
                unset($g);
            }
        }
    }
    $out=[];
    foreach ($groups as $group) {
        if (count($group['sources'])<2) continue;
        $group['conflicts']=count(array_filter($group['facts'],static fn($f)=>count($f['values'])>1));
        $out[]=$group;
    }
    return $out;
}

/** Only explicit individually labelled Sites are eligible. Do not interpret
 * totals, ranges, or a generic name as a numbered Site. No client-supplied
 * code is trusted: selection refers to server-held candidate row indexes. */
function llama_import_workspace_site_rows(array $preview): array
{
    $rows=[];
    foreach ($preview['rows']??[] as $i=>$row) {
        $c=llama_import_review_candidate($row);
        if ($c['kind']!=='site') continue;
        $code=$c['answers']['site_number']['value']??null;
        if (!is_string($code) || strlen($code)>64
            || !preg_match('/^[\p{L}\p{N}][\p{L}\p{N} ._-]*$/uD',$code)
            || preg_match('/\d\s*-\s*(?:[A-Za-z]*\s*)?\d/u',$code)) continue;
        // Explicit loops cannot be safely represented by the current
        // code-only publisher. Leave those for the later identity workflow.
        if (isset($c['answers']['site_loop']) || in_array('Conflicting Parent Place names held for review.',$c['warnings'],true)) continue;
        $rows[(int)$i]=['code'=>$code,'parent'=>$c['parent'],'name'=>$c['name']];
    }
    return $rows;
}

function llama_import_workspace_site_selection(array $preview,array $indexes): array
{
    if (!$indexes || count($indexes)>100) throw new InvalidArgumentException('Select 1 to 100 Sites per publication.');
    $eligible=llama_import_workspace_site_rows($preview);$chosen=[];$parents=[];
    foreach ($indexes as $raw) {
        if (!is_scalar($raw) || !preg_match('/^(0|[1-9][0-9]{0,3})$/D',(string)$raw)) {
            throw new InvalidArgumentException('Invalid Site selection.');
        }
        $i=(int)$raw;
        if (!isset($eligible[$i]) || isset($chosen[$i])) throw new InvalidArgumentException('A selected Site is no longer eligible or was selected twice.');
        $chosen[$i]=$eligible[$i];
        if ($eligible[$i]['parent']!=='') $parents[mb_strtolower($eligible[$i]['parent'])]=true;
    }
    if (count($parents)>1) throw new InvalidArgumentException('Select Sites from one Parent Place at a time.');
    return array_values($chosen);
}

function llama_import_workspace_site_plan(PDO $db,array $preview,int $placeId,array $indexes,string $url): array
{
    $selected=llama_import_workspace_site_selection($preview,$indexes);
    $codes=implode("\n",array_column($selected,'code'));
    $plan=llama_site_inventory_plan($db,$placeId,'','',$url,$codes);
    // No new identity or source is generated by the Universal Importer.
    // Its preview must agree exactly with the canonical inventory publisher.
    if (array_column($plan['rows'],'code')!==array_column($selected,'code')) {
        throw new InvalidArgumentException('Site identifiers require manual review.');
    }
    $q=$db->prepare('SELECT id,name,status FROM places WHERE id=?');$q->execute([$placeId]);$place=$q->fetch(PDO::FETCH_ASSOC);
    if (!$place) throw new InvalidArgumentException('Place not found.');
    foreach ($selected as $row) {
        if ($row['parent']!=='' && strcasecmp($row['parent'],$place['name'])!==0) {
            throw new InvalidArgumentException('Source Parent Place differs from the selected Place. Resolve the identity before importing.');
        }
    }
    return ['place'=>$place,'plan'=>$plan,'codes'=>$codes,'indexes'=>array_map('intval',$indexes),'url'=>$plan['url']];
}
