<?php
declare(strict_types=1);
require_once __DIR__ . '/ridb-site-identity.php';

/** All canonical Site creation paths serialize against the same Place row. */
function llama_site_creation_lock(PDO $db, int $placeId): void
{
    llama_ridb_site_lock_place($db,$placeId);
}

function llama_site_creation_loop(mixed $value): string
{
    if (!is_string($value) || str_starts_with(trim($value),'__')) return '';
    return llama_ridb_site_loop_key($value);
}

function llama_site_creation_labels(mixed $code, mixed $name): array
{
    $labels = [];
    foreach ([$code,$name] as $value) {
        if (!is_string($value) || str_starts_with(trim($value),'__')) continue;
        $label = llama_ridb_site_candidate_label($value);
        if ($label !== '') $labels[$label] = true;
    }
    return $labels;
}

function llama_site_creation_has_table(PDO $db, string $table): bool
{
    static $cache = null;
    $cache ??= new WeakMap();
    $tables = $cache[$db] ?? [];
    if (!array_key_exists($table,$tables)) {
        $stmt = $db->prepare('SELECT COUNT(*) FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $stmt->execute([$table]);
        $tables[$table] = (bool)$stmt->fetchColumn();
        $cache[$db] = $tables;
    }
    return $tables[$table];
}

/** A possible collision is not permission to attach to an existing Site.
 * Explicit different loops can distinguish repeated numbers, but missing or
 * contradictory loop information cannot. Archived Sites still reserve identity. */
function llama_site_creation_candidates(PDO $db, int $placeId, string $code, string $name, string $loop = ''): array
{
    $labels = llama_site_creation_labels($code,$name);
    if (!$labels) return [];
    $loop = llama_site_creation_loop($loop);
    $metadata = llama_ridb_site_loop_storage_ready($db)
        ? ',ridb_source_loop,ridb_source_site_label' : '';
    $stmt = $db->prepare('SELECT id,site_code,site_name,map_feature_id,is_active'.$metadata.'
        FROM place_campsites WHERE place_id=? ORDER BY id'
        . ($db->inTransaction() ? ' FOR UPDATE' : ''));
    $stmt->execute([$placeId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $matches = [];
    foreach ($rows as $row) {
        $other = llama_site_creation_labels($row['site_code'],$row['site_name']);
        $other += llama_site_creation_labels($row['ridb_source_site_label'] ?? null,null);
        if (array_intersect_key($labels,$other)) $matches[(int)$row['id']] = $row;
    }
    if (!$matches || $loop === '') return array_values($matches);

    // Use existing canonical loop answers where present. Never use a stale
    // legacy answer to override a current explicit value or source conflict.
    $current = [];
    if (llama_site_creation_has_table($db,'place_report_current_answers')) {
        $stmt = $db->prepare("SELECT target_id,answer_state,value_json FROM place_report_current_answers
            WHERE place_id=? AND target_scope='site' AND target_source='campsite_record' AND question_key='site_loop'"
            . ($db->inTransaction() ? ' FOR UPDATE' : ''));
        $stmt->execute([$placeId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $current[(int)$r['target_id']] = $r['answer_state']==='answered'
                ? llama_site_creation_loop(json_decode((string)$r['value_json'],true)) : '';
        }
    }
    if (llama_site_creation_has_table($db,'place_report_scoped_answers')) {
        $stmt = $db->prepare("SELECT scope_id,value_json FROM place_report_scoped_answers
            WHERE place_id=? AND scope_type='site' AND scope_source='campsite_record' AND field_key='site_loop'"
            . ($db->inTransaction() ? ' FOR UPDATE' : ''));
        $stmt->execute([$placeId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $id = (int)$r['scope_id'];
            if (!array_key_exists($id,$current)) $current[$id] = llama_site_creation_loop(json_decode((string)$r['value_json'],true));
        }
    }
    foreach ($matches as $id=>$row) {
        $sourceLoop = llama_site_creation_loop($row['ridb_source_loop'] ?? '');
        $knownLoop = $current[$id] ?? $sourceLoop;
        if ($sourceLoop !== '' && $knownLoop !== $sourceLoop) continue;
        if ($knownLoop !== '' && $knownLoop !== $loop) unset($matches[$id]);
    }
    return array_values($matches);
}

function llama_site_creation_assert_unique(PDO $db, int $placeId, string $code, string $name, string $loop = ''): void
{
    if (!llama_site_creation_candidates($db,$placeId,$code,$name,$loop)) return;
    throw new InvalidArgumentException('A Site with this name or number may already exist at this Place. Use the existing Site, or verify the Site number and loop before adding another.');
}
