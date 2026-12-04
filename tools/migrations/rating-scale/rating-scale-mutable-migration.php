<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/rating-scale-migration.php';
require_once dirname(__DIR__,3) . '/app/place-report/season-answer-contract.php';

/**
 * Mutable-data portion of #367. No endpoint calls this worker. The final
 * release must stop ALL old writers, back up the database, preflight the
 * schema, migrate immutable history and remaining snapshots in the same
 * coordinated cutover, and only then publish the version marker.
 * This worker deliberately never commits, performs DDL or activates v2.
 */

function llama_rating_migration_json(mixed $value): string
{
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
}

/** Null is an omission, not No. Never treat a text note as a choice. */
function llama_rating_migration_field_value(array $field, mixed $value): array
{
    if ($value === null || $value === '' || $value === llama_place_report_unanswered_token()
        || llama_place_report_is_retired_unknown_choice($field, $value)) {
        return ['present'=>false, 'value'=>null];
    }
    if (($field['type'] ?? '') === 'multiselect' && is_array($value)) {
        $clean = array_values(array_filter($value, static fn ($v): bool =>
            !llama_place_report_is_retired_unknown_choice($field, $v)));
        if ($value !== [] && $clean === []) return ['present'=>false, 'value'=>null];
        $value = $clean;
    }
    return ['present'=>true, 'value'=>llama_rating_scale_convert_legacy_value(
        $value, ($field['type'] ?? '') === 'rating')];
}

function llama_rating_migration_flat(array $values, array $fields): array
{
    foreach ($values as $key => $value) {
        if (!isset($fields[$key])) continue;
        $answer = llama_rating_migration_field_value($fields[$key], $value);
        if (!$answer['present']) unset($values[$key]);
        else $values[$key] = $answer['value'];
    }
    return $values;
}

function llama_rating_migration_draft(array $data, array $fields): array
{
    $version = $data['_rating_scale_version'] ?? '1';
    if ($version === '2' || $version === 2) return $data;
    if ($version !== '1' && $version !== 1) {
        throw new LogicException('Unexpected stored draft rating version.');
    }
    foreach (($data['_report_unknown'] ?? []) as $key => $selected) {
        if ((string)$selected !== '1') continue;
        if (!isset($fields[$key])) {
            throw new LogicException('Unresolved legacy draft Unknown control: ' . $key);
        }
        unset($data[$key]);
        if (isset($data['_report_present']) && is_array($data['_report_present'])) unset($data['_report_present'][$key]);
    }
    unset($data['_report_unknown']);
    $data = llama_rating_migration_flat($data, $fields);
    $data['_rating_scale_version'] = '2';
    return $data;
}

function llama_rating_migration_resource_map(array $data, array $manifest): array
{
    foreach ($data as $service => &$groups) {
        if (!is_array($groups) || !isset($manifest[$service])) {
            throw new LogicException('Unresolved Resource Experience service: ' . $service);
        }
        foreach ($groups as $group => &$answers) {
            $fields = $manifest[$service][$group]['questions'] ?? null;
            if (!is_array($fields) || !is_array($answers)) {
                throw new LogicException('Unresolved Resource Experience group: ' . $service . '/' . $group);
            }
            foreach ($answers as $key => $_) {
                if (!isset($fields[$key])) {
                    throw new LogicException('Unresolved Resource Experience question: ' . $key);
                }
            }
            $answers = llama_rating_migration_flat($answers, $fields);
        }
        unset($answers);
    }
    unset($groups);
    return $data;
}

/** Only the registered rating destinations; period-specific columns are
 * independently addressed. No blanket UPDATE by a column name substring. */
function llama_rating_migration_legacy_column_operations(array $inventory, ?PDO $db = null): array
{
    $operations = [];
    // The active questionnaire inventory stays unchanged. Historical
    // rating mirrors are optional only if the exact retired column is
    // absent; every existing retired rating destination is converted.
    if ($db !== null) {
        $activePaths=array_column(llama_place_report_fields(),'type','storage');
        $lookup=$db->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
        foreach (llama_rating_migration_retired_fields() as $field) {
            if ($field['type']!=='rating') continue;
            $path=$field['storage'];
            if (isset($activePaths[$path]) && $activePaths[$path]!=='rating') {
                throw new LogicException('Retired rating shares a nonrating path: '.$path);
            }
            $definition=llama_place_report_storage_definition($field);
            if (!$definition) continue;
            $lookup->execute([$definition['table'],$definition['column']]);
            if ((int)$lookup->fetchColumn()===0) continue;
            $id=$definition['table'].'.'.$definition['column'].':'.($definition['period']??'');
            $inventory['columns'][$id]=$definition;
        }
    }
    foreach ($inventory['columns'] as $id => $definition) {
        $table = $definition['table'];
        $column = $definition['column'];
        foreach ([$table,$column] as $identifier) {
            if (!preg_match('/^[a-z][a-z0-9_]*$/D', $identifier)) {
                throw new LogicException('Invalid migration identifier.');
            }
        }
        if ($db !== null && llama_rating_migration_absent_scoped_mirror($db, $table, $column)) {
            continue;
        }
        $where = "`$column` = 1";
        $params = [];
        if (isset($definition['period'])) {
            $where .= ' AND period = ?';
            $params[] = $definition['period'];
        }
        $operations[$id] = [
            'table'=>$table, 'column'=>$column, 'params'=>$params,
            'count'=>"SELECT COUNT(*) FROM `$table` WHERE $where",
            'update'=>"UPDATE `$table` SET `$column` = 0 WHERE $where",
        ];
    }
    return $operations;
}

/**
 * Production schema audit (#367, 2026-12-04): these two Site-owned
 * question paths have no physical legacy rating mirror. Their actual
 * answers remain in the typed scoped/current/submission/history stores.
 * A deployment that does have either mirror still converts it. A missing
 * table or any other missing column remains a preflight error.
 */
function llama_rating_migration_absent_scoped_mirror(PDO $db, string $table, string $column): bool
{
    if ($table !== 'place_details' || !in_array($column, ['wildlife_activity','bug_nuisance'], true)) {
        return false;
    }
    $stmt=$db->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    $stmt->execute([$table]);
    $columns=$stmt->fetchAll(PDO::FETCH_COLUMN);
    return in_array('place_id',$columns,true) && !in_array($column,$columns,true);
}

/** All these mutations must be transactional. Reject missing columns and
 * nontransactional tables before the first write, rather than silently skip. */
function llama_rating_migration_assert_storage(PDO $db, array $required): void
{
    $stmt = $db->prepare('SELECT t.ENGINE, c.COLUMN_NAME, c.DATA_TYPE FROM information_schema.TABLES t
        JOIN information_schema.COLUMNS c ON c.TABLE_SCHEMA=t.TABLE_SCHEMA AND c.TABLE_NAME=t.TABLE_NAME
        WHERE t.TABLE_SCHEMA=DATABASE() AND t.TABLE_NAME=?');
    $errors=[];
    foreach ($required as $table=>$columns) {
        $stmt->execute([$table]);
        $found = [];
        $engine = null;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $engine=(string)$row['ENGINE'];
            $found[$row['COLUMN_NAME']] = $row['DATA_TYPE'];
        }
        if ($found===[]) {
            $errors[]='Missing or inaccessible migration table: '.$table;
            continue;
        }
        if (strcasecmp((string)$engine,'InnoDB')!==0) {
            $errors[]='Nontransactional rating migration table: '.$table;
        }
        foreach ($columns as $column=>$numeric) {
            if (!isset($found[$column])) {
                $errors[]='Missing migration column: '.$table.'.'.$column;
            } elseif ($numeric && !in_array($found[$column], ['tinyint','smallint','mediumint','int','bigint','decimal','float','double'], true)) {
                $errors[]='Non-numeric rating destination: '.$table.'.'.$column;
            }
        }
    }
    if ($errors) throw new RuntimeException(implode('; ',$errors));
}

function llama_rating_migration_row_where(array $row, array $keys): array
{
    $where = [];
    $params = [];
    foreach ($keys as $key) {
        if (!preg_match('/^[a-z][a-z0-9_]*$/D', $key) || !isset($row[$key])) {
            throw new LogicException('Missing migration row identity: ' . $key);
        }
        $where[] = "`$key` = ?";
        $params[] = $row[$key];
    }
    return [implode(' AND ', $where), $params];
}

/** Exact row-state conversion for current, scoped and seasonal stores.
 * Resource tombstones must remain missing (unanswered), not be resurrected
 * by a legacy fallback. Unknown evidence itself is removed. */
function llama_rating_migration_ledger_row(array $field, string $state, mixed $value, bool $resource): ?array
{
    if (!in_array($state, ['answered','unknown','unanswered'], true)) {
        throw new LogicException('Unexpected stored answer state: ' . $state);
    }
    $answer = $state === 'answered' ? llama_rating_migration_field_value($field, $value)
        : ['present'=>false,'value'=>null];
    if (!$answer['present']) return $resource ? ['state'=>'unanswered','value'=>null] : null;
    return ['state'=>'answered','value'=>$answer['value']];
}

function llama_rating_migration_current_rows(PDO $db, string $table, array $keys, array $fields, array $manifest): int
{
    $resource = $table === 'resource_scout_current_answers';
    $scoped = $table === 'place_report_scoped_answers';
    $count = 0;
    $rows = $db->query("SELECT * FROM `$table` FOR UPDATE")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        $key = (string)$row[$scoped ? 'field_key' : 'question_key'];
        $field = $resource ? ($manifest[$row['service_type']][$row['group_key']]['questions'][$key] ?? null)
            : ($fields[$key] ?? null);
        // Older seasonal operating overrides have their own typed
        // catalog, not the ordinary Scout question registry.
        if (!$field && $table === 'place_season_answers') {
            $field = llama_season_question_for_scope($key, (string)($row['target_scope'] ?? ''));
        }
        if (!$field) throw new LogicException('Unresolved current answer: ' . $table . '/' . $key);
        $value = $row['value_json']===null ? null : json_decode((string)$row['value_json'], true, 512, JSON_THROW_ON_ERROR);
        $state = $scoped ? 'answered' : (string)$row['answer_state'];
        // The old Resource projection mislabeled literal note "unknown"
        // as Unknown. Recover it only when its source report proves the
        // exact text, matching the historical migration's typed rule.
        if ($resource && $state==='unknown' && isset($row['source_report_id'])
            && in_array($field['type']??'', ['text','textarea'],true)) {
            $note=$db->prepare('SELECT legacy_value_json FROM resource_scout_report_answers
                WHERE report_id=? AND service_type=? AND group_key=? AND question_key=?');
            $note->execute([$row['source_report_id'],$row['service_type'],$row['group_key'],$key]);
            $raw=$note->fetchColumn();
            if (is_string($raw) && json_decode($raw,true,512,JSON_THROW_ON_ERROR)==='unknown') {
                $next=['state'=>'answered','value'=>'unknown'];
            } else $next=llama_rating_migration_ledger_row($field,$state,$value,true);
        } else $next = llama_rating_migration_ledger_row($field, $state, $value, $resource);
        if ($next !== null && $next['state'] === $state && $next['value'] === $value) continue;
        [$where,$params] = llama_rating_migration_row_where($row, $keys);
        if ($next === null) {
            $stmt = $db->prepare("DELETE FROM `$table` WHERE $where");
        } elseif ($scoped) {
            $stmt = $db->prepare("UPDATE `$table` SET value_json = ? WHERE $where");
            array_unshift($params, llama_rating_migration_json($next['value']));
        } else {
            $version = $resource ? ', row_version = row_version + 1' : '';
            $stmt = $db->prepare("UPDATE `$table` SET answer_state = ?, value_json = ?$version WHERE $where");
            array_unshift($params, $next['state'], llama_rating_migration_json($next['value']));
        }
        $stmt->execute($params);
        if ($stmt->rowCount() !== 1) throw new RuntimeException('Migration row changed unexpectedly: ' . $table);
        $count++;
    }
    return $count;
}

/** Convert typed JSON payloads, preserving non-answer data and row IDs. */
function llama_rating_migration_json_rows(PDO $db, string $table, string $column, callable $convert): int
{
    $count = 0;
    $rows = $db->query("SELECT id, `$column` FROM `$table` WHERE `$column` IS NOT NULL FOR UPDATE")->fetchAll(PDO::FETCH_ASSOC);
    $stmt = $db->prepare("UPDATE `$table` SET `$column` = ? WHERE id = ?");
    foreach ($rows as $row) {
        $data = json_decode((string)$row[$column], true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data)) throw new LogicException('Unexpected JSON payload: ' . $table . '#' . $row['id']);
        $next = $convert($data);
        if ($next === $data) continue;
        $stmt->execute([llama_rating_migration_json($next),$row['id']]);
        if ($stmt->rowCount() !== 1) throw new RuntimeException('Migration payload changed unexpectedly: ' . $table);
        $count++;
    }
    return $count;
}

/** Transaction-owned worker, never callable as a standalone release. */
function llama_rating_scale_migrate_mutable_current(PDO $db): array
{
    if (!$db->inTransaction()) throw new LogicException('Rating migration requires a caller-owned transaction.');
    $fields = llama_rating_migration_fields();
    $manifest = llama_resource_experience_manifest();
    $operations = llama_rating_migration_legacy_column_operations(llama_rating_scale_migration_inventory(), $db);
    $required = [
        'site_settings'=>['setting_key'=>false,'setting_value'=>false],
        'place_report_current_answers'=>array_fill_keys(['place_id','target_scope','target_source','target_id','question_key','answer_state','value_json'],false),
        'place_report_scoped_answers'=>array_fill_keys(['place_id','scope_type','scope_source','scope_id','field_key','value_json'],false),
        'place_season_answers'=>array_fill_keys(['id','question_key','answer_state','value_json'],false),
        'resource_scout_current_answers'=>array_fill_keys(['id','service_type','group_key','question_key','answer_state','value_json','row_version'],false),
        'resources'=>['id'=>false,'experience_json'=>false],
        'place_drafts'=>['id'=>false,'form_data'=>false],
    ];
    foreach ($operations as $op) {
        $required[$op['table']][$op['column']] = true;
        if ($op['params']) $required[$op['table']]['period'] = false;
    }
    llama_rating_migration_assert_storage($db, $required);
    $marker = $db->prepare('SELECT setting_value FROM site_settings WHERE setting_key = ? FOR UPDATE');
    $marker->execute(['place_report_rating_scale_version']);
    $version = $marker->fetchColumn();
    if ($version !== false && (string)$version !== '1') {
        throw new LogicException('Refusing legacy migration after scale activation or invalid marker.');
    }
    $counts = [];
    foreach ($operations as $id=>$op) {
        $stmt = $db->prepare($op['update']);
        $stmt->execute($op['params']);
        $counts[$id] = $stmt->rowCount();
    }
    foreach ([
        'place_report_current_answers'=>['place_id','target_scope','target_source','target_id','question_key'],
        'place_report_scoped_answers'=>['place_id','scope_type','scope_source','scope_id','field_key'],
        'place_season_answers'=>['id'],
        'resource_scout_current_answers'=>['id'],
    ] as $table=>$keys) {
        $counts[$table] = llama_rating_migration_current_rows($db,$table,$keys,$fields,$manifest);
    }
    $counts['resources'] = llama_rating_migration_json_rows($db,'resources','experience_json',
        static fn(array $data): array => llama_rating_migration_resource_map($data,$manifest));
    $counts['place_drafts'] = llama_rating_migration_json_rows($db,'place_drafts','form_data',
        static fn(array $data): array => llama_rating_migration_draft($data,$fields));
    return $counts;
}
