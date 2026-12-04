<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/rating-scale-mutable-migration.php';

/** #367: stored questionnaire submissions and their revision snapshots.
 * These are not the immutable Scout Report ledgers. No commits or DDL here. */

function llama_rating_migration_unknown_paths(array $keys, array $fields): array
{
    $paths=[];
    foreach ($keys as $key) {
        $path=$fields[$key]['storage'] ?? '';
        if ($path==='') throw new LogicException('Unresolved Unknown field: '.$key);
        $paths[$path]=true;
    }
    return $paths;
}

function llama_rating_migration_path_fields(array $fields): array
{
    $paths=[];
    foreach ($fields as $field) {
        $path=$field['storage'] ?? '';
        if ($path==='') continue;
        if (!isset($paths[$path]) || !empty($field['approved_question'])) $paths[$path]=$field;
    }
    return $paths;
}

function llama_rating_migration_nested(array $data,array $fields): array
{
    $unknown=llama_rating_migration_unknown_paths(llama_place_report_unknown_fields($data),$fields);
    foreach (llama_rating_migration_path_fields($fields) as $path=>$field) {
        $value=llama_place_report_get_path($data,$path);
        if (isset($unknown[$path])) {
            llama_place_report_set_path($data,$path,null);
            continue;
        }
        if ($value===null) continue;
        $answer=llama_rating_migration_field_value($field,$value);
        llama_place_report_set_path($data,$path,$answer['present'] ? $answer['value'] : null);
    }
    unset($data['_answer_state']);
    return $data;
}

/** Do not infer types from property names in notes or metadata. */
function llama_rating_migration_question_map(array $data,array $fields): array
{
    foreach ($data as $key=>$_) {
        if (!isset($fields[$key])) throw new LogicException('Unresolved submitted question: '.$key);
    }
    return llama_rating_migration_flat($data,$fields);
}

function llama_rating_migration_area_submission(array $data,array $fields): array
{
    if (array_key_exists('answers',$data)) {
        $data['answers']=llama_rating_migration_question_map($data['answers'],$fields);
        return $data;
    }
    return llama_rating_migration_question_map($data,$fields);
}

function llama_rating_migration_site_submission(array $data,array $fields): array
{
    if (!isset($data['answers']) || !is_array($data['answers'])) throw new LogicException('Unrecognized Site submission payload.');
    $data['answers']=llama_rating_migration_question_map($data['answers'],$fields);
    return $data;
}

function llama_rating_migration_resource_submission(array $data,array $manifest): array
{
    if (array_key_exists('experience',$data)) {
        $data['experience']=llama_rating_migration_resource_map($data['experience'],$manifest);
    }
    if (isset($data['_resource_observation'])) {
        $patch=$data['_resource_observation'];
        if (!is_array($patch)) throw new LogicException('Unrecognized Resource observation patch.');
        if (isset($patch['experience'])) {
            $patch['experience']=llama_rating_migration_resource_map($patch['experience'],$manifest);
            foreach ($patch['experience'] as $service=>&$groups) {
                foreach ($groups as $group=>$answers) if ($answers===[]) unset($groups[$group]);
                if ($groups===[]) unset($patch['experience'][$service]);
            }
            unset($groups);
            if ($patch['experience']===[]) unset($patch['experience']);
        }
        $data['_resource_observation']=$patch;
    }
    return $data;
}

/** Convert a recorded snapshot to missing without changing explicit No. */
function llama_rating_migration_prior(array $prior,array $field): array
{
    foreach (['recorded'=>'value','effective_recorded'=>'effective_value'] as $state=>$key) {
        if (!array_key_exists($state,$prior)) continue;
        $answer=llama_rating_migration_field_value($field,$prior[$key] ?? null);
        $present=(bool)$prior[$state] && $answer['present'];
        $prior[$state]=$present;
        $prior[$key]=$present ? $answer['value'] : null;
    }
    return $prior;
}

/** Normalize old single-question scoped proposals into the current shape.
 * Keep identity, photos, dates, notes and unrelated fields unchanged. */
function llama_rating_migration_scoped_pair(array $proposal,array $original,array $fields): array
{
    if (isset($proposal['field_key']) && !isset($proposal['answers'])) {
        $key=(string)$proposal['field_key'];
        $proposal['answers']=[$key=>$proposal['value'] ?? null];
        unset($proposal['field_key'],$proposal['value']);
        $original=['answers'=>[$key=>$original]];
    }
    $proposal['answers']=llama_rating_migration_question_map($proposal['answers'] ?? [],$fields);
    $old=$original['answers'] ?? [];
    foreach ($old as $key=>$prior) {
        if (!isset($fields[$key]) || !is_array($prior)) throw new LogicException('Unresolved scoped baseline: '.$key);
        $old[$key]=llama_rating_migration_prior($prior,$fields[$key]);
    }
    foreach ($proposal['answers'] as $key=>$_) {
        if (!isset($old[$key])) throw new LogicException('Missing scoped baseline: '.$key);
    }
    $original['answers']=$old;
    return [$proposal,$original];
}

function llama_rating_migration_path_map(array $data,array $paths,array $unknown,bool $baseline): array
{
    foreach ($data as $path=>$value) {
        if (!isset($paths[$path])) throw new LogicException('Unresolved update field: '.$path);
        $answer=llama_rating_migration_field_value($paths[$path],$value);
        if (isset($unknown[$path]) || !$answer['present']) {
            if ($baseline) $data[$path]=null;
            else unset($data[$path]);
        } else $data[$path]=$answer['value'];
    }
    return $data;
}

function llama_rating_migration_update_pair(array $proposed,array $original,array $fields,array $unknown=[],array $oldUnknown=[]): array
{
    if (isset($proposed['__scoped_report__'])) {
        if (!isset($original['__scoped_report__'])) throw new LogicException('Missing scoped update baseline.');
        [$proposed['__scoped_report__'],$original['__scoped_report__']]=llama_rating_migration_scoped_pair(
            $proposed['__scoped_report__'],$original['__scoped_report__'],$fields);
        return [$proposed,$original];
    }
    $paths=llama_rating_migration_path_fields($fields);
    $proposed=llama_rating_migration_path_map($proposed,$paths,llama_rating_migration_unknown_paths($unknown,$fields),false);
    $original=llama_rating_migration_path_map($original,$paths,llama_rating_migration_unknown_paths($oldUnknown,$fields),true);
    foreach ($proposed as $key=>$_) {
        if (!array_key_exists($key,$original)) throw new LogicException('Missing Place baseline: '.$key);
    }
    return [$proposed,$original];
}

function llama_rating_migration_place_history(array $events,array $fields): array
{
    foreach ($events as &$event) {
        if (!is_array($event)) throw new LogicException('Invalid Place revision event.');
        if (isset($event['snapshot']['data'])) {
            $event['snapshot']['data']=llama_rating_migration_nested($event['snapshot']['data'],$fields);
        }
        foreach (($event['changes'] ?? []) as $index=>$change) {
            $field=$fields[$change['field'] ?? ''] ?? null;
            if (!$field) throw new LogicException('Unresolved Place revision question.');
            foreach (['before','after'] as $side) {
                $answer=llama_rating_migration_ledger_row($field,$change[$side.'_state'],$change[$side.'_value'] ?? null,true);
                $change[$side.'_state']=$answer['state'];
                $change[$side.'_value']=$answer['value'];
            }
            $event['changes'][$index]=$change;
        }
    }
    unset($event);
    return $events;
}

function llama_rating_migration_update_history(array $events,array $fields): array
{
    $paths=llama_rating_migration_path_fields($fields);
    $latestUnknown=[];
    foreach ($events as &$event) {
        if (!is_array($event)) throw new LogicException('Invalid update revision event.');
        $unknown=$event['unknown_fields'] ?? $latestUnknown;
        $oldUnknown=$event['original_unknown_fields'] ?? [];
        if (in_array($event['type'] ?? '',['submitted','resubmitted'],true)) $latestUnknown=$unknown;
        if (isset($event['proposed'],$event['original'])) {
            [$event['proposed'],$event['original']]=llama_rating_migration_update_pair(
                $event['proposed'],$event['original'],$fields,$unknown,$oldUnknown);
        } elseif (isset($event['proposed'])) {
            if (isset($event['proposed']['__scoped_report__'])) {
                $p=$event['proposed']['__scoped_report__'];
                if (isset($p['field_key']) && !isset($p['answers'])) {
                    $p['answers']=[(string)$p['field_key']=>$p['value'] ?? null];
                    unset($p['field_key'],$p['value']);
                }
                $p['answers']=llama_rating_migration_question_map($p['answers'] ?? [],$fields);
                $event['proposed']['__scoped_report__']=$p;
            } else {
                $event['proposed']=llama_rating_migration_path_map($event['proposed'],$paths,
                    llama_rating_migration_unknown_paths($unknown,$fields),false);
            }
        }
        foreach (($event['proposal_changes'] ?? []) as $path=>$change) {
            $field=$paths[$path] ?? null;
            if (!$field) throw new LogicException('Unresolved update revision path: '.$path);
            foreach (['before','after'] as $side) {
                $answer=llama_rating_migration_field_value($field,$change[$side] ?? null);
                $present=(bool)($change[$side.'_present'] ?? false) && $answer['present'];
                $change[$side.'_present']=$present;
                $change[$side]=$present ? $answer['value'] : null;
            }
            $event['proposal_changes'][$path]=$change;
        }
        if (array_key_exists('unknown_fields',$event)) $event['unknown_fields']=[];
        if (array_key_exists('original_unknown_fields',$event)) $event['original_unknown_fields']=[];
    }
    unset($event);
    return $events;
}

function llama_rating_migration_decode_array(mixed $raw): array
{
    if ($raw===null || $raw==='') return [];
    $data=json_decode((string)$raw,true,512,JSON_THROW_ON_ERROR);
    if (!is_array($data)) throw new LogicException('Expected stored questionnaire JSON array/object.');
    return $data;
}

/** Convert the current update and its revision history together, since the
 * latest event is the authoritative source of historical Unknown flags. */
function llama_rating_migration_update_rows(PDO $db,array $fields): int
{
    $rows=$db->query('SELECT id, proposed_changes, original_values, revision_history
        FROM place_update_submissions FOR UPDATE')->fetchAll(PDO::FETCH_ASSOC);
    $stmt=$db->prepare('UPDATE place_update_submissions SET proposed_changes=?,original_values=?,revision_history=? WHERE id=?');
    $count=0;
    foreach ($rows as $row) {
        $proposed=llama_rating_migration_decode_array($row['proposed_changes']);
        $original=llama_rating_migration_decode_array($row['original_values']);
        $events=llama_rating_migration_decode_array($row['revision_history']);
        $latest=null;
        foreach ($events as $event) {
            if (in_array($event['type'] ?? '',['submitted','resubmitted'],true)) $latest=$event;
        }
        [$next,$baseline]=llama_rating_migration_update_pair($proposed,$original,$fields,
            $latest['unknown_fields'] ?? [],$latest['original_unknown_fields'] ?? []);
        $history=llama_rating_migration_update_history($events,$fields);
        if ($next===$proposed && $baseline===$original && $history===$events) continue;
        $stmt->execute([llama_rating_migration_json($next),llama_rating_migration_json($baseline),
            llama_rating_migration_json($history),$row['id']]);
        if ($stmt->rowCount()!==1) throw new RuntimeException('Update changed unexpectedly during migration.');
        $count++;
    }
    return $count;
}

/** Remove published Unknown flags AND masked legacy values. Never unmask a
 * default 1, zero, or No as if someone observed it. Contradictory canonical
 * answered rows require review instead of choosing one source silently. */
function llama_rating_migration_published_unknown(PDO $db,array $fields): int
{
    $rows=$db->query('SELECT id,place_report_answer_state FROM places
        WHERE place_report_answer_state IS NOT NULL FOR UPDATE')->fetchAll(PDO::FETCH_ASSOC);
    $check=$db->prepare("SELECT answer_state FROM place_report_current_answers
        WHERE place_id=? AND target_scope='place' AND target_source='place' AND target_id=? AND question_key=?");
    $clear=$db->prepare('UPDATE places SET place_report_answer_state=? WHERE id=?');
    $count=0;
    foreach ($rows as $row) {
        $unknown=llama_place_report_unknown_fields(['_answer_state'=>llama_rating_migration_decode_array($row['place_report_answer_state'])]);
        if (!$unknown) continue;
        foreach ($unknown as $key) {
            $field=$fields[$key] ?? null;
            if (!$field) throw new LogicException('Unresolved published Unknown: '.$key);
            $check->execute([$row['id'],$row['id'],$key]);
            if ($check->fetchColumn()==='answered') throw new LogicException('Conflicting published Unknown and answered ledger: '.$row['id'].'/'.$key);
            $storage=llama_place_report_storage_definition($field);
            if (!$storage || !empty($field['scoped_only_storage'])) continue;
            $table=$storage['table']; $column=$storage['column'];
            if (llama_rating_migration_absent_scoped_mirror($db,$table,$column)) continue;
            if (!empty($field['migration_retired'])) {
                // Do not erase another active question's published value
                // when a stale retired flag shares its storage destination.
                foreach ($fields as $otherKey=>$other) {
                    if ($otherKey!==$key && empty($other['migration_retired'])
                        && ($other['storage']??'')===$field['storage']) {
                        throw new LogicException('Retired Unknown shares active storage: '.$key.'/'.$otherKey);
                    }
                }
            }
            llama_rating_migration_assert_storage($db,[$table=>[$column=>false]]);
            $identity=$table==='places' ? 'id' : 'place_id';
            $where="`$identity`=?";
            $params=[$row['id']];
            if (isset($storage['period'])) { $where.=' AND period=?'; $params[]=$storage['period']; }
            $db->prepare("UPDATE `$table` SET `$column`=NULL WHERE $where AND `$column` IS NOT NULL")->execute($params);
        }
        $clear->execute(['[]',$row['id']]);
        $count++;
    }
    return $count;
}

/** Snapshot hashes are not rebased blindly: only a submission that matched
 * its exact active Resource immediately before migration may be rehashed. */
function llama_rating_migration_capture_resource_baselines(PDO $db,callable $load,callable $hash): array
{
    $rows=$db->query("SELECT id,target_resource_id,base_snapshot FROM resource_submissions
        WHERE target_resource_id IS NOT NULL AND status IN ('pending','needs-changes') FOR UPDATE")->fetchAll(PDO::FETCH_ASSOC);
    $matched=[];
    $cache=[];
    foreach ($rows as $row) {
        $id=(int)$row['target_resource_id'];
        if (!array_key_exists($id,$cache)) {
            $record=$load($db,$id);
            $cache[$id]=$record ? $hash($record) : null;
        }
        if ($cache[$id]!==null && hash_equals((string)$row['base_snapshot'],$cache[$id])) $matched[(int)$row['id']]=$id;
    }
    return $matched;
}

function llama_rating_migration_refresh_resource_baselines(PDO $db,array $matched,callable $load,callable $hash): int
{
    $stmt=$db->prepare('UPDATE resource_submissions SET base_snapshot=? WHERE id=? AND target_resource_id=? AND NOT(base_snapshot <=> ?)');
    $cache=[]; $count=0;
    foreach ($matched as $submission=>$id) {
        if (!isset($cache[$id])) {
            $record=$load($db,$id);
            if (!$record) throw new RuntimeException('Matched Resource disappeared during migration.');
            $cache[$id]=$hash($record);
        }
        $stmt->execute([$cache[$id],$submission,$id,$cache[$id]]);
        $count+=$stmt->rowCount();
    }
    return $count;
}

/** Must be called BEFORE mutable current conversion for masked values and
 * Resource conflict hashes, then run the current worker within this transaction.
 * Historical ledgers and release marker are deliberately not handled here. */
function llama_rating_scale_migrate_mutable_and_submissions(PDO $db,callable $load,callable $hash): array
{
    if (!$db->inTransaction()) throw new LogicException('Migration requires caller-owned transaction.');
    $marker=$db->prepare('SELECT setting_value FROM site_settings WHERE setting_key=? FOR UPDATE');
    $marker->execute(['place_report_rating_scale_version']);
    $version=$marker->fetchColumn();
    if ($version!==false && (string)$version!=='1') throw new LogicException('Legacy migration is disabled after activation.');
    $required=[
        'places'=>['id'=>false,'place_report_answer_state'=>false],
        'place_submissions'=>['id'=>false,'submission_data'=>false,'revision_history'=>false],
        'place_site_submissions'=>['id'=>false,'submission_data'=>false],
        'place_area_submissions'=>['id'=>false,'answers_json'=>false],
        'place_update_submissions'=>array_fill_keys(['id','proposed_changes','original_values','revision_history'],false),
        'resource_submissions'=>array_fill_keys(['id','form_data','target_resource_id','base_snapshot','status'],false),
    ];
    llama_rating_migration_assert_storage($db,$required);
    $fields=llama_rating_migration_fields();
    $manifest=llama_resource_experience_manifest();
    $matched=llama_rating_migration_capture_resource_baselines($db,$load,$hash);
    $counts=['published_unknown'=>llama_rating_migration_published_unknown($db,$fields)];
    $counts+=llama_rating_scale_migrate_mutable_current($db);
    foreach ([
        ['place_submissions','submission_data',static fn(array $d)=>llama_rating_migration_nested($d,$fields)],
        ['place_submissions','revision_history',static fn(array $d)=>llama_rating_migration_place_history($d,$fields)],
        ['place_site_submissions','submission_data',static fn(array $d)=>llama_rating_migration_site_submission($d,$fields)],
        ['place_area_submissions','answers_json',static fn(array $d)=>llama_rating_migration_area_submission($d,$fields)],
        ['resource_submissions','form_data',static fn(array $d)=>llama_rating_migration_resource_submission($d,$manifest)],
    ] as [$table,$column,$convert]) {
        $counts[$table.'.'.$column]=llama_rating_migration_json_rows($db,$table,$column,$convert);
    }
    $counts['place_update_submissions']=llama_rating_migration_update_rows($db,$fields);
    $counts['resource_baselines']=llama_rating_migration_refresh_resource_baselines($db,$matched,$load,$hash);
    return $counts;
}
