<?php
declare(strict_types=1);

require_once __DIR__ . '/rating-scale-history-migration.php';

/**
 * Owner-operated #367 cutover. The console is the only application path
 * allowed through the dedicated lock. The operator must back up the DB,
 * pause independent writers and drain existing requests. Trigger DDL is
 * intentionally explicit phpMyAdmin SQL, outside the data transaction.
 * All data mutations, verification and the v2 marker commit together.
 */

function llama_rating_cutover_setting(PDO $db,string $key): ?string
{
    $stmt=$db->prepare('SELECT setting_value FROM site_settings WHERE setting_key=?');
    $stmt->execute([$key]);
    $v=$stmt->fetchColumn();
    return $v===false || $v===null ? null : (string)$v;
}

function llama_rating_cutover_set(PDO $db,string $key,string $value): void
{
    $db->prepare('INSERT INTO site_settings (setting_key,setting_value) VALUES (?,?)
        ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)')->execute([$key,$value]);
    if (llama_rating_cutover_setting($db,$key)!==$value) throw new RuntimeException('Could not persist cutover setting: '.$key);
}

/** All 20 original guards must be present. Only six may be removed. */
function llama_rating_cutover_all_guards(): array
{
    $guards=[];
    foreach (['scout_report_schemas','scout_reports','scout_report_answers',
        'scout_report_moderation_events','scout_report_photos'] as $table) {
        foreach (['bu'=>'UPDATE','bd'=>'DELETE'] as $suffix=>$event) {
            $guards[$table.'_'.$suffix.'_immutable']=[$table,$event];
        }
    }
    foreach (['schema'=>'schemas','report'=>'reports','answer'=>'answers','event'=>'events','photo'=>'photos'] as $key=>$suffix) {
        foreach (['u'=>'UPDATE','d'=>'DELETE'] as $letter=>$event) {
            $guards['rs_'.$key.'_immutable_'.$letter]=['resource_scout_report_'.$suffix,$event];
        }
    }
    return $guards;
}

function llama_rating_cutover_guards(PDO $db): array
{
    $expected=llama_rating_cutover_all_guards();
    $rows=$db->query('SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, EVENT_MANIPULATION, ACTION_TIMING, ACTION_STATEMENT
        FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()')->fetchAll(PDO::FETCH_ASSOC);
    $result=[];
    foreach ($rows as $row) {
        $name=$row['TRIGGER_NAME'];
        if (!isset($expected[$name])) continue;
        if ([$row['EVENT_OBJECT_TABLE'],$row['EVENT_MANIPULATION']]!==$expected[$name]
            || $row['ACTION_TIMING']!=='BEFORE' || !str_contains(strtoupper($row['ACTION_STATEMENT']),"SIGNAL SQLSTATE '45000'")) {
            throw new RuntimeException('Unexpected immutability guard: '.$name);
        }
        $definition=$db->query("SHOW CREATE TRIGGER `$name`")->fetch(PDO::FETCH_ASSOC);
        if (!is_array($definition) || empty($definition['SQL Original Statement'])) {
            throw new RuntimeException('Cannot read original trigger definition: '.$name);
        }
        // Created timestamp is expected to change. Keep original statement,
        // SQL mode and connection charset/collation for exact restoration.
        $result[$name]=array_intersect_key($definition,array_flip([
            'SQL Original Statement','sql_mode','character_set_client','collation_connection','Database Collation',
        ]));
    }
    ksort($result,SORT_STRING);
    return $result;
}

function llama_rating_cutover_require_full_guards(array $guards): void
{
    if (array_diff_key(llama_rating_cutover_all_guards(),$guards)) {
        throw new RuntimeException('Original immutability guards missing or invisible to this DB user: '
            .implode(', ',array_keys(array_diff_key(llama_rating_cutover_all_guards(),$guards))));
    }
}

function llama_rating_cutover_journal(PDO $db): array
{
    $result=[];
    foreach (llama_rating_cutover_all_guards() as $name=>$_) {
        $raw=llama_rating_cutover_setting($db,'rating_cutover_guard_'.$name);
        if ($raw===null) throw new RuntimeException('Missing cutover guard journal: '.$name);
        $value=llama_rating_history_decode($raw);
        if (!is_array($value) || empty($value['SQL Original Statement'])) {
            throw new RuntimeException('Invalid cutover guard journal: '.$name);
        }
        $result[$name]=$value;
    }
    ksort($result,SORT_STRING);
    return $result;
}

function llama_rating_cutover_check_guards(PDO $db,array $journal,bool $removed): void
{
    $expected=$journal;
    if ($removed) foreach (llama_rating_history_guard_names() as $name) unset($expected[$name]);
    if (llama_rating_cutover_guards($db)!==$expected) {
        throw new RuntimeException($removed
            ? 'Remove exactly the six listed guards; all other definitions must remain unchanged.'
            : 'Restore every original guard with its exact definition and session settings before reopening.');
    }
}

function llama_rating_cutover_drop_sql(): string
{
    return implode("\n",array_map(static fn($name)=>"DROP TRIGGER `$name`;",llama_rating_history_guard_names()));
}

/** Render explicit phpMyAdmin SQL from the captured original definitions.
 * DELIMITER is necessary for the Place guards' BEGIN/END bodies. */
function llama_rating_cutover_restore_sql(array $journal): string
{
    $sql=['SET @llama_old_sql_mode = @@SESSION.sql_mode;',
        'SET @llama_old_charset = @@SESSION.character_set_client;',
        'SET @llama_old_collation = @@SESSION.collation_connection;','DELIMITER $$'];
    foreach (llama_rating_history_guard_names() as $name) {
        $def=$journal[$name]??throw new LogicException('Missing guard '.$name);
        $mode=(string)($def['sql_mode']??'');
        $charset=(string)($def['character_set_client']??'');
        $collation=(string)($def['collation_connection']??'');
        if (!preg_match('/^[A-Z0-9_,]*$/D',$mode)
            || !preg_match('/^[a-zA-Z0-9_]+$/D',$charset)
            || !preg_match('/^[a-zA-Z0-9_]+$/D',$collation)) throw new RuntimeException('Unexpected trigger session settings.');
        $sql[]="SET SESSION sql_mode = '$mode'$$";
        $sql[]="SET NAMES $charset COLLATE $collation$$";
        // Re-run safely after interruption: never replace an existing guard.
        $create=(string)$def['SQL Original Statement'];
        $create=preg_replace('/\bTRIGGER\s+(?:IF NOT EXISTS\s+)?/i','TRIGGER IF NOT EXISTS ',$create,1);
        $sql[]=rtrim($create,"; \r\n").'$$';
    }
    $sql[]='DELIMITER ;';
    $sql[]='SET SESSION sql_mode = @llama_old_sql_mode;';
    $sql[]='SET SESSION character_set_client = @llama_old_charset;';
    $sql[]='SET SESSION collation_connection = @llama_old_collation;';
    return implode("\n",$sql);
}

/** MariaDB stores original CREATE text. IF NOT EXISTS is not guaranteed
 * to be stored identically, so use the exact original statement when
 * a trigger is missing. The console supplies only missing definitions. */
function llama_rating_cutover_missing_restore_sql(PDO $db,array $journal): string
{
    $current=llama_rating_cutover_guards($db);
    $sql=['SET @llama_old_sql_mode = @@SESSION.sql_mode;',
        'SET @llama_old_charset = @@SESSION.character_set_client;',
        'SET @llama_old_collation = @@SESSION.collation_connection;','DELIMITER $$'];
    foreach (llama_rating_history_guard_names() as $name) {
        if (isset($current[$name])) {
            if ($current[$name]!==$journal[$name]) throw new RuntimeException('Restored guard differs from original: '.$name);
            continue;
        }
        $def=$journal[$name];
        $mode=(string)$def['sql_mode']; $charset=(string)$def['character_set_client']; $collation=(string)$def['collation_connection'];
        if (!preg_match('/^[A-Z0-9_,]*$/D',$mode)
            || !preg_match('/^[a-zA-Z0-9_]+$/D',$charset)
            || !preg_match('/^[a-zA-Z0-9_]+$/D',$collation)) throw new RuntimeException('Unexpected trigger session settings.');
        $sql[]="SET SESSION sql_mode = '$mode'$$";
        $sql[]="SET NAMES $charset COLLATE $collation$$";
        $sql[]=rtrim((string)$def['SQL Original Statement'],"; \r\n").'$$';
    }
    $sql[]='DELIMITER ;';
    $sql[]='SET SESSION sql_mode = @llama_old_sql_mode;';
    $sql[]='SET SESSION character_set_client = @llama_old_charset;';
    $sql[]='SET SESSION collation_connection = @llama_old_collation;';
    return implode("\n",$sql);
}

function llama_rating_cutover_storage(PDO $db): array
{
    $ops=llama_rating_migration_legacy_column_operations(llama_rating_scale_migration_inventory());
    $required=[
        'site_settings'=>['setting_key','setting_value'],
        'places'=>['id','place_report_answer_state'],
        'place_report_current_answers'=>['place_id','target_scope','target_source','target_id','question_key','answer_state','value_json'],
        'place_report_scoped_answers'=>['place_id','scope_type','scope_source','scope_id','field_key','value_json'],
        'place_season_answers'=>['id','question_key','target_scope','answer_state','value_json'],
        'resource_scout_current_answers'=>['id','service_type','group_key','question_key','answer_state','value_json','row_version'],
        'resources'=>['id','experience_json'],
        'place_drafts'=>['id','form_data'],
        'place_submissions'=>['id','submission_data','revision_history'],
        'place_site_submissions'=>['id','submission_data'],
        'place_area_submissions'=>['id','answers_json'],
        'place_update_submissions'=>['id','proposed_changes','original_values','revision_history'],
        'resource_submissions'=>['id','form_data','target_resource_id','base_snapshot','status'],
    ];
    foreach ([false,true] as $resource) {
        $t=llama_rating_history_layout($resource);
        $required[$t['reports']]=['id','schema_version','content_sha256'];
        $required[$t['schemas']]=['schema_version','definition_json'];
        $required[$t['answers']]=['id','report_id','question_key','answer_state','value_json'];
        if ($resource) array_push($required[$t['answers']],'service_type','group_key','canonical_question_key','legacy_value_json');
        $required[$t['photos']]=['id','report_id','photo_path','photo_path_sha256','sort_order','photo_snapshot_json'];
        $required[$t['events']]=['id','report_id','event_type','actor_user_id','reason','metadata_json'];
    }
    $required=array_map(static fn($columns)=>array_fill_keys($columns,false),$required);
    foreach ($ops as $op) {
        $required[$op['table']][$op['column']]=true;
        if ($op['params']) $required[$op['table']]['period']=false;
    }
    llama_rating_migration_assert_storage($db,$required);
    return $ops;
}

function llama_rating_cutover_history_preview(PDO $db): array
{
    return ['place'=>llama_rating_history_convert_ledger($db,false,true),
        'resource'=>llama_rating_history_convert_ledger($db,true,true)];
}

/** Preview runs no data mutations or DDL, and verifies old report hashes.
 * It cannot prove all data is convertible; the real transaction fails
 * closed if any typed JSON, constraint or stored answer is unexpected. */
function llama_rating_cutover_preflight(PDO $db): array
{
    if ($db->inTransaction()) throw new LogicException('Preflight owns its transaction.');
    $marker=llama_rating_cutover_setting($db,'place_report_rating_scale_version')??'1';
    if ($marker!=='1') throw new LogicException('Preflight is only for the legacy scale.');
    $ops=llama_rating_cutover_storage($db);
    $guards=llama_rating_cutover_guards($db);
    llama_rating_cutover_require_full_guards($guards);
    $counts=[];
    $db->beginTransaction();
    try {
        foreach ($ops as $id=>$op) {
            $stmt=$db->prepare($op['count']); $stmt->execute($op['params']);
            $counts[$id]=(int)$stmt->fetchColumn();
        }
        $history=llama_rating_cutover_history_preview($db);
        $db->rollBack();
        return ['legacy_column_values'=>array_sum($counts),'rating_destinations'=>count($counts),
            'historical'=>$history,'guards'=>count($guards),'scale_version'=>$marker];
    } finally {
        if ($db->inTransaction()) $db->rollBack();
    }
}

function llama_rating_cutover_lock_name(PDO $db): string
{
    return 'llama-rating-v2:'.substr(hash('sha256',(string)$db->query('SELECT DATABASE()')->fetchColumn()),0,40);
}

/** The advisory lock serializes console POSTs, not other writers. */
function llama_rating_cutover_exclusive(PDO $db,callable $action): mixed
{
    $name=llama_rating_cutover_lock_name($db);
    $stmt=$db->prepare('SELECT GET_LOCK(?,0)');
    $stmt->execute([$name]);
    if ((int)$stmt->fetchColumn()!==1) throw new RuntimeException('Another cutover action is running.');
    try { return $action(); }
    finally {
        $stmt=$db->prepare('SELECT RELEASE_LOCK(?)'); $stmt->execute([$name]);
    }
}

/** Persist all original guards and take the site offline atomically.
 * No trigger is changed here. Requires a confirmed backup and paused
 * independent workers in the console. */
function llama_rating_cutover_prepare(PDO $db): array
{
    return llama_rating_cutover_exclusive($db,static function() use($db):array {
        if (llama_rating_cutover_setting($db,'rating_scale_migration_lock')==='1') throw new LogicException('Cutover already prepared.');
        $preview=llama_rating_cutover_preflight($db);
        $guards=llama_rating_cutover_guards($db);
        llama_rating_cutover_require_full_guards($guards);
        $db->beginTransaction();
        try {
            foreach ($guards as $name=>$def) llama_rating_cutover_set($db,'rating_cutover_guard_'.$name,llama_rating_migration_json($def));
            llama_rating_cutover_set($db,'rating_scale_migration_lock','1');
            llama_rating_cutover_set($db,'rating_scale_migration_phase','prepared');
            $db->commit();
        } finally {
            if ($db->inTransaction()) $db->rollBack();
        }
        return $preview;
    });
}

/** All mutation occurs in one transaction, including marker and audit.
 * No DDL is ever issued by PHP. In case of a lost response, phase and
 * marker determine whether the transaction committed, never a guess. */
function llama_rating_cutover_apply(PDO $db,callable $load,callable $hash): array
{
    return llama_rating_cutover_exclusive($db,static function() use($db,$load,$hash):array {
        if (llama_rating_cutover_setting($db,'rating_scale_migration_lock')!=='1'
            || llama_rating_cutover_setting($db,'rating_scale_migration_phase')!=='prepared'
            || (llama_rating_cutover_setting($db,'place_report_rating_scale_version')??'1')!=='1') {
            throw new LogicException('Cutover is not prepared or has already committed.');
        }
        $journal=llama_rating_cutover_journal($db);
        llama_rating_cutover_check_guards($db,$journal,true);
        llama_rating_cutover_storage($db);
        $db->beginTransaction();
        try {
            $counts=['mutable'=>llama_rating_scale_migrate_mutable_and_submissions($db,$load,$hash),
                'historical'=>llama_rating_scale_migrate_immutable_history($db)];
            // Repeat only while the legacy interpretation is still active,
            // under the same writer exclusion and the same transaction.
            $repeat=llama_rating_scale_migrate_mutable_and_submissions($db,$load,$hash);
            if (array_sum($repeat)!==0) throw new RuntimeException('Mutable migration did not reach a fixed point.');
            $history=llama_rating_cutover_history_preview($db);
            foreach ($history as $ledger) if (array_sum($ledger)!==0) throw new RuntimeException('Historical migration verification failed.');
            llama_rating_cutover_set($db,'rating_scale_migration_phase','committed');
            llama_rating_cutover_set($db,'place_report_rating_scale_version','2');
            $db->commit();
            return $counts;
        } finally {
            if ($db->inTransaction()) $db->rollBack();
        }
    });
}

/** Never unlock a partly protected database. After a rollback, the owner
 * may cancel while still v1, but only after exact guard restoration. */
function llama_rating_cutover_finish(PDO $db,bool $cancel=false): array
{
    return llama_rating_cutover_exclusive($db,static function() use($db,$cancel):array {
        $version=llama_rating_cutover_setting($db,'place_report_rating_scale_version')??'1';
        $phase=llama_rating_cutover_setting($db,'rating_scale_migration_phase');
        if (llama_rating_cutover_setting($db,'rating_scale_migration_lock')!=='1'
            || ($cancel ? ($phase!=='prepared'||$version!=='1') : ($phase!=='committed'||$version!=='2'))) {
            throw new LogicException('Cannot reopen in the current migration state.');
        }
        llama_rating_cutover_check_guards($db,llama_rating_cutover_journal($db),false);
        $db->beginTransaction();
        try {
            $history=llama_rating_cutover_history_preview($db);
            if (!$cancel) foreach ($history as $ledger) {
                if (array_sum($ledger)!==0) throw new RuntimeException('Legacy report schema remains after cutover.');
            }
            llama_rating_cutover_set($db,'rating_scale_migration_phase',$cancel?'cancelled':'verified');
            llama_rating_cutover_set($db,'rating_scale_migration_lock','0');
            $db->commit();
            return ['scale_version'=>$version,'history'=>$history,'guards'=>20,'reopened'=>true];
        } finally {
            if ($db->inTransaction()) $db->rollBack();
        }
    });
}
