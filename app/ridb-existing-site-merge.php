<?php
declare(strict_types=1);

require_once __DIR__ . '/place-pricing.php';

/** Only known current-data relations may be moved. Unhandled dependencies
 * block the merge instead of deleting history or changing another Site. */
function llama_ridb_merge_schema(PDO $db): array
{
    $rows = $db->query("SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE()")->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        $table = $r['TABLE_NAME']; $col = $r['COLUMN_NAME'];
        if (preg_match('/^[a-z][a-z0-9_]{0,63}$/D',$table)
            && preg_match('/^[a-z][a-z0-9_]{0,63}$/D',$col)) $out[$table][$col] = true;
    }
    ksort($out);
    return $out;
}

function llama_ridb_merge_rows(PDO $db, string $table, string $where, array $args): array
{
    $stmt = $db->prepare('SELECT * FROM ' . $table . ' WHERE ' . $where
        . ($db->inTransaction() ? ' FOR UPDATE' : ''));
    $stmt->execute($args);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    usort($rows, static fn(array $a,array $b): int => strcmp(json_encode($a,JSON_THROW_ON_ERROR),json_encode($b,JSON_THROW_ON_ERROR)));
    return $rows;
}

function llama_ridb_merge_missing(mixed $value): bool
{
    return $value === null || $value === '';
}

function llama_ridb_merge_fill(array &$keep, array $from, array $fields, string $section): void
{
    foreach ($fields as $field) {
        $value = $from[$field] ?? null;
        if (llama_ridb_merge_missing($value)) continue;
        if (llama_ridb_merge_missing($keep[$field] ?? null)) {
            $keep[$field] = $value;
        } elseif ((string)$keep[$field] !== (string)$value) {
            throw new RuntimeException('Existing Sites disagree on ' . $section . ': ' . str_replace('_',' ',$field) . '. Correct the conflicting values before merging.');
        }
    }
}

/** Preview exact existing rows and refuse ambiguous or unsupported merges.
 * Original rows are snapshotted into the existing source association ledger.
 * No new tables, no separate review screen, no edits to immutable reports. */
function llama_ridb_existing_merge_plan(PDO $db, int $placeId, int $target, array $donors, bool $closeNumberAliases = false, bool $currentInventory = false): array
{
    if (!$donors) return [];
    if ($target < 1 || in_array($target,$donors,true)) throw new InvalidArgumentException('Choose one Site to keep.');
    sort($donors,SORT_NUMERIC);
    $ids = array_merge([$target],$donors);
    $schema = llama_ridb_merge_schema($db);
    $sites = [];
    $facts = [];
    $related = [];
    $factsFields = array_keys(llama_ridb_import_site_payload([],[])['facts']);
    $identityFields = ['raw_site_type','site_type','parking_style','hookup_status','accessible_status'];
    $movable = ['place_campsite_images','place_campsite_features','place_site_visibility'];
    foreach ($ids as $siteId) {
        $rows = llama_ridb_merge_rows($db,'place_campsites','id=? AND place_id=? AND is_active=1',[$siteId,$placeId]);
        if (count($rows)!==1 || $rows[0]['source_provider']!=='ridb') throw new RuntimeException('Only active RIDB Sites in this Place can be merged.');
        $sites[$siteId] = $rows[0];
        $facts[$siteId] = llama_ridb_merge_rows($db,'place_campsite_facts','campsite_id=?',[$siteId])[0] ?? [];
        foreach ($movable as $table) {
            if (!isset($schema[$table]['campsite_id'])) continue;
            $rows = llama_ridb_merge_rows($db,$table,'campsite_id=?',[$siteId]);
            foreach ($rows as $row) {
                if (isset($row['place_id']) && (int)$row['place_id']!==$placeId) throw new RuntimeException('Related data belongs to another Place.');
            }
            $related[$siteId][$table] = $rows;
        }
    }

    $keep = $sites[$target];
    $keepFacts = $facts[$target];
    $factDonor = null;
    $visibilityCount = count($related[$target]['place_site_visibility'] ?? []);
    foreach ($donors as $id) {
        $row = $sites[$id];
        // A separate mapped feature may itself carry answers/history. Do not
        // retire or repoint it implicitly.
        if (!empty($row['map_feature_id']) && (int)$row['map_feature_id'] !== (int)($keep['map_feature_id'] ?? 0)) {
            throw new RuntimeException('A duplicate has a separate mapped feature. Resolve its map link before merging.');
        }
        if (!$currentInventory) {
        // Different raw labels are harmless when the normalized Site type agrees.
        $fields=$identityFields;
        if (!empty($keep['site_type']) && $keep['site_type']===$row['site_type']) $fields=array_values(array_diff($fields,['raw_site_type']));
        llama_ridb_merge_fill($keep,$row,$fields,'Site');
        $a = [$keep['latitude'] ?? null,$keep['longitude'] ?? null];
        $b = [$row['latitude'] ?? null,$row['longitude'] ?? null];
        if ($b !== [null,null]) {
            if ($a === [null,null] && $b[0] !== null && $b[1] !== null) {
                [$keep['latitude'],$keep['longitude']] = $b;
            } elseif ($a !== $b && (!$closeNumberAliases || ($distance=llama_ridb_site_point_distance($a,$b)) === null || $distance>3.0)) {
                throw new RuntimeException('Existing Sites have different or incomplete coordinates. Correct their map locations before merging.');
            }
        }
        if (!$keepFacts && $facts[$id]) {
            $keepFacts = $facts[$id];
            $factDonor = $id;
        } else {
            llama_ridb_merge_fill($keepFacts,$facts[$id],$factsFields,'Site facts');
        }
        }
        if ($currentInventory) {
            // Old provider features are retained in the source snapshot, not published as current facts.
            foreach ($related[$id]['place_campsite_features'] ?? [] as $feature) {
                if (!in_array($feature['source_provider']??'', ['ridb','Recreation.gov / RIDB'],true))
                    throw new RuntimeException('An old Site has non-RIDB features. Review before retiring it.');
            }
        }
        $visibilityCount += count($related[$id]['place_site_visibility'] ?? []);
        if ($visibilityCount > 1) throw new RuntimeException('Multiple Site privacy overrides exist. Resolve them before merging.');
    }

    // Legacy and current answers, reports, submissions, seasonal overrides,
    // reservations, research and future relations must never be discarded.
    // Query only exact Site ownership columns (including actual foreign keys).
    $checks = [];
    foreach ($schema as $table=>$cols) {
        if (in_array($table,array_merge($movable,['place_campsite_facts']),true)) continue;
        foreach (['campsite_id','site_id'] as $col) {
            if (isset($cols[$col])) $checks[$table . ':' . $col] = [$table,$col.'=?'];
        }
        if (isset($cols['target_id'],$cols['target_source'])) {
            $checks[$table.':target_id'] = [$table,"target_id=? AND target_source='campsite_record'"];
        } elseif (isset($cols['target_id'],$cols['target_scope'])) {
            $checks[$table.':target_id'] = [$table,"target_id=? AND target_scope='site'"];
        }
        if (isset($cols['scope_id'],$cols['scope_source'])) {
            $checks[$table.':scope_id'] = [$table,"scope_id=? AND scope_source='campsite_record'"];
        }
    }
    $fk = $db->query("SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_SCHEMA=DATABASE()
        AND REFERENCED_TABLE_NAME='place_campsites' AND REFERENCED_COLUMN_NAME='id'")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($fk as $row) {
        $table = $row['TABLE_NAME']; $col = $row['COLUMN_NAME'];
        if (!isset($schema[$table][$col])) throw new RuntimeException('Unrecognized Site relationship.');
        if ($col==='campsite_id' && in_array($table,array_merge($movable,['place_campsite_facts']),true)) continue;
        $checks[$table.':'.$col] = [$table,$col.'=?'];
    }
    foreach ($checks as [$table,$where]) {
        $stmt = $db->prepare('SELECT 1 FROM '.$table.' WHERE '.$where.' LIMIT 1'
            . ($db->inTransaction() ? ' FOR UPDATE' : ''));
        foreach ($donors as $id) {
            $stmt->execute([$id]);
            if ($stmt->fetchColumn() !== false) throw new RuntimeException('A duplicate has protected data in ' . $table . '. No changes made.');
        }
    }

    // Require all existing complete points to agree pairwise for aliases;
    // never use a chain of neighboring points as proof of identity.
    if ($closeNumberAliases && !$currentInventory) {
        $points=[];
        foreach ($sites as $row) {
            $p=[$row['latitude']??null,$row['longitude']??null];
            if ($p===[null,null]) continue;
            if (llama_ridb_site_point_distance($p,$p)===null) throw new RuntimeException('Existing Site has incomplete coordinates.');
            foreach ($points as $other) if (llama_ridb_site_point_distance($p,$other)>3.0) throw new RuntimeException('Existing Site locations disagree.');
            $points[]=$p;
        }
    }
    $pricing = null;
    if (isset($schema['place_rules']['rate_cards_json'])) {
        $stmt = $db->prepare('SELECT rate_cards_json FROM place_rules WHERE place_id=?'
            . ($db->inTransaction() ? ' FOR UPDATE' : ''));
        $stmt->execute([$placeId]);
        $raw = $stmt->fetchColumn();
        if ($raw !== false && trim((string)$raw) !== '') {
            $doc = llama_pricing_decode($raw);
            if (!empty($doc['invalid'])) throw new RuntimeException('The Place has an invalid pricing document.');
            $pricing = $raw;
            // Site-targeted rates can differ in seasons, fees and priority.
            // Keep them untouched and block rather than guess at replacement.
            foreach ($doc['rows'] as $rate) {
                if (array_intersect($donors,$rate['match']['site_ids'] ?? [])) {
                    throw new RuntimeException('A duplicate has Site-specific rates. Reassign them to the Site you are keeping before merging.');
                }
            }
        }
    }
    return ['target'=>$target,'donors'=>$donors,'sites'=>$sites,'facts'=>$facts,'related'=>$related,
        'identity'=>$keep,'combined_facts'=>$keepFacts,'fact_donor'=>$factDonor,'pricing'=>$pricing,'current_inventory'=>$currentInventory];
}

/** Run only from the locked, fingerprint-checked source confirmation. */
function llama_ridb_existing_merge_apply(PDO $db, int $placeId, array $plan): void
{
    if (!$plan) return;
    if (!$db->inTransaction()) throw new LogicException('Merge requires a transaction.');
    $target = $plan['target'];
    $fields = ['raw_site_type','site_type','parking_style','hookup_status','accessible_status','latitude','longitude'];
    $stmt = $db->prepare('UPDATE place_campsites SET '.implode(',',array_map(static fn($f)=>$f.'=?',$fields)).' WHERE id=? AND place_id=?');
    $stmt->execute(array_merge(array_map(static fn($f)=>$plan['identity'][$f] ?? null,$fields),[$target,$placeId]));
    if ($plan['fact_donor'] !== null) {
        $stmt = $db->prepare('UPDATE place_campsite_facts SET campsite_id=? WHERE campsite_id=?');
        $stmt->execute([$target,$plan['fact_donor']]);
    }
    if ($plan['combined_facts']) {
        $fields = array_keys(llama_ridb_import_site_payload([],[])['facts']);
        $fields = array_values(array_filter($fields,static fn($f)=>array_key_exists($f,$plan['combined_facts'])));
        if ($fields) {
            $stmt = $db->prepare('UPDATE place_campsite_facts SET '.implode(',',array_map(static fn($f)=>$f.'=?',$fields)).' WHERE campsite_id=?');
            $stmt->execute(array_merge(array_map(static fn($f)=>$plan['combined_facts'][$f],$fields),[$target]));
        }
    }
    foreach ($plan['donors'] as $id) {
        foreach ($plan['related'][$id] ?? [] as $table=>$rows) {
            if (!$rows) continue;
            if (!empty($plan['current_inventory']) && $table==='place_campsite_features') {
                $stmt=$db->prepare('DELETE FROM place_campsite_features WHERE campsite_id=?');
                $stmt->execute([$id]);
            } else {
                $stmt = $db->prepare('UPDATE '.$table.' SET campsite_id=? WHERE campsite_id=?');
                $stmt->execute([$target,$id]);
            }
            if ($stmt->rowCount()!==count($rows)) throw new RuntimeException('Related records changed; review again.');
        }
        $stmt = $db->prepare('DELETE FROM place_campsite_facts WHERE campsite_id=?');
        $stmt->execute([$id]);
        // No permanent-delete routine: it would delete related data and history.
        $stmt = $db->prepare('DELETE FROM place_campsites WHERE id=? AND place_id=? AND is_active=1');
        $stmt->execute([$id,$placeId]);
        if ($stmt->rowCount()!==1) throw new RuntimeException('Duplicate Site changed; review again.');
    }
    // Keep the survivor's existing hero and order, append all donor photos.
    $schema=llama_ridb_merge_schema($db);
    if (isset($schema['place_campsite_images']['is_featured'],$schema['place_campsite_images']['sort_order'])) {
        $rows=[];
        foreach (array_merge([$target],$plan['donors']) as $id) {
            $photos=$plan['related'][$id]['place_campsite_images']??[];
            usort($photos,static fn($a,$b)=>[(int)$b['is_featured'],(int)$a['sort_order'],(int)$a['id']] <=> [(int)$a['is_featured'],(int)$b['sort_order'],(int)$b['id']]);
            array_push($rows,...$photos);
        }
        $q=$db->prepare('UPDATE place_campsite_images SET is_featured=?,sort_order=? WHERE campsite_id=? AND id=?');
        foreach ($rows as $i=>$photo) $q->execute([$i===0?1:0,$i,$target,$photo['id']]);
    }
}
