<?php
declare(strict_types=1);

/** Append only within a selected, persisted Place review. Never pass prior
 * screenshots, transcriptions or proposals back to the paid provider. */
function llama_research_appendable(?array $run): bool
{
    return $run !== null && in_array($run['status']??'', ['completed','partial'],true)
        && !empty($run['result']['unified_import']) && empty($run['result']['campground_batch'])
        && empty($run['result']['site_target']);
}

/** Dates, category, scope, amounts, rules and qualifiers are material.
 * Upload-local source indices and generated provenance labels are not. */
function llama_research_append_row_key(array $row): string
{
    $copy=$row;
    unset($copy['source_index'],$copy['source_label'],$copy['evidence'],$copy['needs_review'],
        $copy['capacity_reason']);
    foreach (['weekdays','holiday_events'] as $field) if (isset($copy[$field])) sort($copy[$field]);
    ksort($copy);
    return hash('sha256',serialize($copy));
}

function llama_research_append_rate_rows(array $old,array $new): array
{
    $rows=[];$known=[];$offset=0;
    foreach ($old as $row) {
        $known[llama_research_append_row_key($row)]=true;
        $rows[]=$row;
        $offset=max($offset,(int)($row['source_index']??0)+1);
    }
    foreach ($new as $row) {
        $key=llama_research_append_row_key($row);
        if (isset($known[$key])) continue;
        // Different uploads can each contain Screenshot 1. Do not allow
        // undated rows from different uploads to act as one source table.
        $row['source_index']=(int)($row['source_index']??0)+$offset;
        $rows[]=$row;$known[$key]=true;
    }
    return $rows;
}

/** Preserve the original proposal for identical values (including its
 * review hash). Conflicting values are withheld from bulk save, not guessed;
 * their complete validated evidence is retained in the combined snapshot. */
function llama_research_append_result(array $prior,array $fresh): array
{
    $out=$fresh;
    $groups=[];
    $identity=static fn(array $p):string=>serialize([$p['scope'],$p['site_id']??0,$p['key']]);
    foreach (array_merge($prior['append_conflicts']??[],$prior['proposals']??[],$fresh['proposals']??[]) as $p) {
        $key=$identity($p);
        $groups[$key][$p['value']]??=$p;
    }
    $out['proposals']=[];$out['append_conflicts']=[];
    foreach ($groups as $values) {
        if (count($values)===1) $out['proposals'][]=reset($values);
        else foreach ($values as $p) $out['append_conflicts'][]=$p;
    }
    // A newly supplied universal fact must never override a contradictory
    // individual fact. Retain the specific answer and withhold the universal.
    $specific=[];
    foreach (array_merge($out['proposals'],$out['append_conflicts']) as $p)
        if ($p['scope']==='site') $specific[$p['key']][$p['value']]=true;
    $out['proposals']=array_values(array_filter($out['proposals'],static function(array $p) use ($specific,&$out):bool {
        if ($p['scope']!=='all_sites'||!isset($specific[$p['key']])||!array_diff_key($specific[$p['key']],[$p['value']=>true])) return true;
        $out['append_conflicts'][]=$p;return false;
    }));
    $out['rate_screenshot_draft']=llama_research_append_rate_rows($prior['rate_screenshot_draft']??[],$fresh['rate_screenshot_draft']??[]);
    $rates=[];
    foreach (array_merge($prior['base_rate_proposals']??[],$fresh['base_rate_proposals']??[]) as $rate) {
        $copy=$rate;ksort($copy);
        $rates[hash('sha256',serialize($copy))]??=$rate;
    }
    if ($rates) $out['base_rate_proposals']=array_values($rates);
    $out['unified_import']=true;
    return $out;
}

/** Write a new immutable combined snapshot and preserve decisions only for
 * byte-identical proposals. A failed merge leaves both the earlier review
 * and the newly extracted evidence recoverable from history. */
function llama_research_append_save(PDO $db,int $placeId,string $id,array $fresh,string $status,?array $prior): bool
{
    $fresh['unified_import']=true;
    if (!llama_research_appendable($prior)) {
        llama_research_run_save($db,$placeId,$id,$fresh,$status);
        return true;
    }
    $combined=llama_research_append_result($prior['result'],$fresh);
    $combined['append_parent']=$prior['run_id'];
    // Keep existing review limits; never silently truncate a large draft.
    try {
        llama_research_run_encode($combined);
        if (count($combined['proposals'])>500) throw new RuntimeException('Combined review exceeds proposal limit.');
    } catch (RuntimeException $e) {
        llama_research_run_save($db,$placeId,$id,$fresh,$status);
        return false;
    }
    require_once __DIR__.'/research-scout-reviews.php';
    $hashes=array_keys(llama_research_review_proposals($combined));
    $db->beginTransaction();
    try {
        llama_research_run_save($db,$placeId,$id,$combined,$status);
        if ($hashes) {
            $marks=implode(',',array_fill(0,count($hashes),'?'));
            $stmt=$db->prepare('INSERT INTO research_scout_reviews
                (run_id,proposal_hash,decision,reviewer_user_id,reviewed_at,applied_at,applied_by_user_id)
                SELECT ?,proposal_hash,decision,reviewer_user_id,reviewed_at,applied_at,applied_by_user_id
                FROM research_scout_reviews WHERE run_id=? AND proposal_hash IN ('.$marks.')');
            $stmt->execute(array_merge([$id,$prior['run_id']],$hashes));
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        llama_research_run_save($db,$placeId,$id,$fresh,$status);
        return false;
    }
    return true;
}
