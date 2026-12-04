<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/rating-scale-submission-migration.php';

/**
 * #367: immutable history conversion. This is a maintenance-only worker.
 * It never drops triggers, starts/commits a transaction, or activates v2.
 * The release orchestrator must take all writers offline and temporarily
 * remove ONLY the necessary six guards outside the data transaction, then
 * restore and verify their exact definitions before reopening the site.
 */
function llama_rating_history_guard_names(): array
{
    return [
        'scout_reports_bu_immutable', 'scout_report_answers_bu_immutable',
        'scout_report_answers_bd_immutable', 'rs_report_immutable_u',
        'rs_answer_immutable_u', 'rs_answer_immutable_d',
    ];
}

function llama_rating_history_layout(bool $resource): array
{
    return $resource
        ? ['reports'=>'resource_scout_reports','schemas'=>'resource_scout_report_schemas',
            'answers'=>'resource_scout_report_answers','photos'=>'resource_scout_report_photos',
            'events'=>'resource_scout_report_events']
        : ['reports'=>'scout_reports','schemas'=>'scout_report_schemas',
            'answers'=>'scout_report_answers','photos'=>'scout_report_photos',
            'events'=>'scout_report_moderation_events'];
}

function llama_rating_history_hash(array $content): string
{
    return hash('sha256', llama_scout_report_json($content));
}

function llama_rating_history_assert_digest(string $expected, array $content, string $identity): void
{
    if (!hash_equals($expected, llama_rating_history_hash($content))) {
        throw new RuntimeException('Historical digest mismatch: '.$identity);
    }
}

/** Preserve the exact historical catalog, including retired questions.
 * Never substitute today's registry for an older report schema. */
function llama_rating_history_v2_schema(array $schema, bool $resource): array
{
    if (isset($schema['rating_scale_version']) && $schema['rating_scale_version'] !== 1
        && $schema['rating_scale_version'] !== 2) {
        throw new LogicException('Unrecognized historical rating scale.');
    }
    if (($schema['rating_scale_version'] ?? 1) === 2) return $schema;
    $catalog=$resource ? 'experience_occurrences' : 'fields';
    if (!isset($schema[$catalog]) || !is_array($schema[$catalog])) {
        throw new LogicException('Missing historical question catalog.');
    }
    if (!$resource) {
        foreach ($schema[$catalog] as $key=>&$field) {
            if (!is_array($field)) throw new LogicException('Invalid historical field: '.$key);
            if (($field['type'] ?? '')==='rating') {
                $field=llama_place_report_rating_metadata($field,0);
            }
        }
        unset($field);
    }
    // Resource occurrence catalogs record types, not numeric bounds.
    $schema['rating_scale_version']=2;
    return $schema;
}

function llama_rating_history_decode(string $json): mixed
{
    return json_decode($json,true,512,JSON_THROW_ON_ERROR);
}

function llama_rating_history_rows(PDO $db,string $table,int $id,string $order): array
{
    // Table and order are internal constants supplied by the fixed layout.
    $stmt=$db->prepare("SELECT * FROM `$table` WHERE report_id=? ORDER BY $order FOR UPDATE");
    $stmt->execute([$id]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function llama_rating_history_approved_event(PDO $db,string $table,int $id): array
{
    $stmt=$db->prepare("SELECT * FROM `$table` WHERE report_id=? AND event_type='approved' FOR UPDATE");
    $stmt->execute([$id]);
    $rows=$stmt->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows)!==1) throw new RuntimeException('Expected one original approval event for report '.$id);
    return $rows[0];
}

/** Rebuild the original writer's exact digest payload from stored evidence.
 * Photo snapshots are read from history; no filesystem rehash is necessary. */
function llama_rating_history_content(array $report,array $answers,array $photos,array $event,bool $resource): array
{
    $metadata=llama_rating_history_decode((string)$event['metadata_json']);
    if (!is_array($metadata)) throw new LogicException('Invalid historical event metadata.');
    $snapshots=[];
    foreach ($photos as $photo) {
        $path=(string)$photo['photo_path'];
        if (!hash_equals((string)$photo['photo_path_sha256'],hash('sha256',$path))) {
            throw new RuntimeException('Historical photo path digest mismatch.');
        }
        $snapshots[]=[
            ($resource?'path':'photo_path')=>$path,
            ($resource?'path_sha256':'photo_path_sha256')=>(string)$photo['photo_path_sha256'],
            'sort_order'=>(int)$photo['sort_order'],
            'snapshot'=>llama_rating_history_decode((string)$photo['photo_snapshot_json']),
        ];
    }
    if (!$resource) return [
        'answers'=>$answers,'contributor_id'=>(int)$report['contributor_id'],
        'photos'=>$snapshots,'place_id'=>(int)$report['place_id'],
        'role_at_submission'=>(string)$report['role_at_submission'],
        'schema_version'=>(string)$report['schema_version'],'submitted_at'=>(string)$report['submitted_at'],
        'target'=>['id'=>(int)$report['target_id'],'label'=>(string)($report['target_label']??''),
            'scope'=>(string)$report['target_scope'],'source'=>(string)$report['target_source']],
        'event_metadata'=>$metadata,'visit_date'=>$report['visit_date'],
    ];
    $kind=(string)$report['target_kind']; $id=(int)$report['resource_id'];
    if (!isset($metadata['resource_record'],$metadata['service_facts'])) {
        throw new LogicException('Missing original Resource review snapshot.');
    }
    return [
        'target'=>['kind'=>$kind,'source'=>'resource_record','id'=>$id,
            'key'=>$kind.':resource_record:'.$id,
            'parent_place_id'=>$report['parent_place_id']===null?null:(int)$report['parent_place_id']],
        'submission_id'=>(int)$report['submission_id'],'contributor_id'=>(int)$report['contributor_id'],
        'reviewed_by'=>(int)$report['reviewed_by'],'submitted_at'=>(string)$report['submitted_at'],
        'reviewed_at'=>(string)$report['reviewed_at'],'schema_version'=>(string)$report['schema_version'],
        'answers'=>$answers,'approved_photos'=>$snapshots,'review_notes'=>(string)($event['reason']??''),
        'resource_snapshot'=>$metadata['resource_record'],'service_facts'=>$metadata['service_facts'],
    ];
}

/** Return exact original answer snapshots and typed converted snapshots,
 * plus operations on existing answer IDs. Unknown is omitted, never zero. */
function llama_rating_history_answers(array $rows,array $schema,bool $resource,bool $convert): array
{
    $old=[]; $new=[]; $changes=[];
    $catalog=$schema[$resource?'experience_occurrences':'fields'] ?? null;
    if (!is_array($catalog)) throw new LogicException('Missing historical answer definitions.');
    foreach ($rows as $row) {
        $key=(string)$row['question_key'];
        $path=$resource ? $row['service_type'].'/'.$row['group_key'].'/'.$key : $key;
        $field=$catalog[$path]??null;
        if (!is_array($field) || !isset($field['type']) || isset($old[$path])) {
            throw new LogicException('Unresolved or duplicate historical answer: '.$path);
        }
        $state=(string)$row['answer_state'];
        if (!in_array($state,['answered','unknown'],true)) throw new LogicException('Unexpected immutable answer state.');
        $value=llama_rating_history_decode((string)$row['value_json']);
        $snapshot=['state'=>$state,'value'=>$value];
        if ($resource) {
            $snapshot += [
                'question_key'=>$key,'canonical_question_key'=>$row['canonical_question_key'],
                'service_type'=>(string)$row['service_type'],'group_key'=>(string)$row['group_key'],
                'legacy_value'=>llama_rating_history_decode((string)$row['legacy_value_json']),
                'source'=>$field['source']??throw new LogicException('Missing Resource history source: '.$path),
            ];
        }
        $old[$path]=$snapshot;
        if (!$convert) { $new[$path]=$snapshot; continue; }
        // Old Resource projection classified the literal text "unknown"
        // as Unknown even for a note. The original legacy value proves
        // whether this was a real choice or legitimate text.
        if ($resource && $state==='unknown' && $snapshot['legacy_value']==='unknown'
            && !llama_place_report_is_retired_unknown_choice($field,$snapshot['legacy_value'])) {
            $answer=['state'=>'answered','value'=>$snapshot['legacy_value']];
        } else {
            $answer=llama_rating_migration_ledger_row($field,$state,$value,false);
        }
        if ($answer===null) {
            $changes[]=['id'=>$row['id'],'answer'=>null];
            continue;
        }
        $next=$snapshot;
        $next['state']=$answer['state']; $next['value']=$answer['value'];
        if ($resource) {
            $legacy=llama_rating_migration_field_value($field,$snapshot['legacy_value']);
            if (!$legacy['present']) throw new LogicException('Inconsistent historical Resource value: '.$path);
            $next['legacy_value']=$legacy['value'];
        }
        $new[$path]=$next;
        if ($next!==$snapshot) $changes[]=['id'=>$row['id'],'answer'=>$next];
    }
    ksort($old,SORT_STRING); ksort($new,SORT_STRING);
    return [$old,$new,$changes];
}

/** Retain old schema rows. INSERT a transformed snapshot whose hash is its
 * identity. Never update an existing historical schema in place. */
function llama_rating_history_store_schema(PDO $db,string $table,array $schema): string
{
    $json=llama_scout_report_json($schema);
    $hash=hash('sha256',$json);
    $db->prepare("INSERT IGNORE INTO `$table` (schema_version,definition_json) VALUES (?,?)")->execute([$hash,$json]);
    $stmt=$db->prepare("SELECT definition_json FROM `$table` WHERE schema_version=?");
    $stmt->execute([$hash]);
    if ($stmt->fetchColumn()!==$json) throw new RuntimeException('Historical schema hash collision or corruption.');
    return $hash;
}

function llama_rating_history_convert_ledger(PDO $db,bool $resource,bool $preview=false): array
{
    $t=llama_rating_history_layout($resource);
    $schemaStmt=$db->prepare("SELECT definition_json FROM `{$t['schemas']}` WHERE schema_version=?");
    $reports=$db->query("SELECT * FROM `{$t['reports']}` ORDER BY id FOR UPDATE")->fetchAll(PDO::FETCH_ASSOC);
    $counts=['reports'=>0,'answers_changed'=>0,'answers_removed'=>0];
    foreach ($reports as $report) {
        $id=(int)$report['id'];
        $schemaStmt->execute([$report['schema_version']]);
        $raw=$schemaStmt->fetchColumn();
        if (!is_string($raw) || !hash_equals((string)$report['schema_version'],hash('sha256',$raw))) {
            throw new RuntimeException('Missing or corrupt historical schema: '.$t['reports'].'/'.$id);
        }
        $schema=llama_rating_history_decode($raw);
        $nextSchema=llama_rating_history_v2_schema($schema,$resource);
        $convert=($schema['rating_scale_version']??1)!==2;
        $rows=llama_rating_history_rows($db,$t['answers'],$id,'id');
        $photos=llama_rating_history_rows($db,$t['photos'],$id,'sort_order,id');
        $event=llama_rating_history_approved_event($db,$t['events'],$id);
        [$old,$new,$changes]=llama_rating_history_answers($rows,$schema,$resource,$convert);
        $content=llama_rating_history_content($report,$old,$photos,$event,$resource);
        llama_rating_history_assert_digest((string)$report['content_sha256'],$content,$t['reports'].'/'.$id);
        if (!$convert) continue;
        if ($preview) {
            $counts['reports']++;
            foreach ($changes as $change) {
                $counts[$change['answer']===null?'answers_removed':'answers_changed']++;
            }
            continue;
        }
        $version=llama_rating_history_store_schema($db,$t['schemas'],$nextSchema);
        $content['schema_version']=$version;
        $content['answers']=$new;
        $digest=llama_rating_history_hash($content);
        foreach ($changes as $change) {
            $next=$change['answer'];
            if ($next===null) {
                $stmt=$db->prepare("DELETE FROM `{$t['answers']}` WHERE id=? AND report_id=?");
                $stmt->execute([$change['id'],$id]);
                $counts['answers_removed']++;
            } else {
                $extra=$resource?',legacy_value_json=?':'';
                $stmt=$db->prepare("UPDATE `{$t['answers']}` SET answer_state=?,value_json=?$extra WHERE id=? AND report_id=?");
                $params=[$next['state'],llama_scout_report_json($next['value'])];
                if ($resource) $params[]=llama_scout_report_json($next['legacy_value']);
                $stmt->execute(array_merge($params,[$change['id'],$id]));
                $counts['answers_changed']++;
            }
            if ($stmt->rowCount()!==1) throw new RuntimeException('Historical answer changed during conversion.');
        }
        $stmt=$db->prepare("UPDATE `{$t['reports']}` SET schema_version=?,content_sha256=? WHERE id=? AND content_sha256=?");
        $stmt->execute([$version,$digest,$id,$report['content_sha256']]);
        if ($stmt->rowCount()!==1) throw new RuntimeException('Historical report changed during conversion.');
        // Preserve approval events; append only the conversion evidence.
        $audit=['from_schema_version'=>$report['schema_version'],'to_schema_version'=>$version,
            'from_content_sha256'=>$report['content_sha256'],'to_content_sha256'=>$digest,
            'migration'=>'rating_scale_v2'];
        $db->prepare("INSERT INTO `{$t['events']}` (report_id,event_type,actor_user_id,reason,metadata_json)
            VALUES (?,'rating_scale_migrated',NULL,?,?)")->execute([$id,'Issue #367 rating-scale conversion',llama_scout_report_json($audit)]);
        $counts['reports']++;
    }
    return $counts;
}

/** Only the coordinated maintenance orchestrator may call this function.
 * The original guards must be restored outside the transaction. */
function llama_rating_scale_migrate_immutable_history(PDO $db): array
{
    if (!$db->inTransaction()) throw new LogicException('Historical migration requires caller-owned transaction.');
    $marker=$db->prepare('SELECT setting_value FROM site_settings WHERE setting_key=? FOR UPDATE');
    $marker->execute(['place_report_rating_scale_version']);
    $version=$marker->fetchColumn();
    if ($version!==false && (string)$version!=='1') throw new LogicException('Legacy history conversion disabled after activation.');
    $required=[];
    foreach ([false,true] as $resource) {
        $t=llama_rating_history_layout($resource);
        $required[$t['reports']]=['id'=>false,'schema_version'=>false,'content_sha256'=>false];
        $required[$t['schemas']]=['schema_version'=>false,'definition_json'=>false];
        $required[$t['answers']]=['id'=>false,'report_id'=>false,'value_json'=>false,'answer_state'=>false];
        $required[$t['photos']]=['id'=>false,'report_id'=>false,'photo_snapshot_json'=>false];
        $required[$t['events']]=['id'=>false,'report_id'=>false,'metadata_json'=>false];
    }
    llama_rating_migration_assert_storage($db,$required);
    $trigger=$db->prepare('SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME=?');
    foreach (llama_rating_history_guard_names() as $name) {
        $trigger->execute([$name]);
        if ((int)$trigger->fetchColumn()!==0) throw new LogicException('Maintenance guard still installed: '.$name);
    }
    return ['place'=>llama_rating_history_convert_ledger($db,false),
        'resource'=>llama_rating_history_convert_ledger($db,true)];
}
