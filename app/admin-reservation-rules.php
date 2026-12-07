<?php
declare(strict_types=1);

require_once __DIR__ . '/place-pricing.php';
require_once __DIR__ . '/place-report/season-definitions.php';
require_once __DIR__ . '/admin-users.php';

/** The editor uses the same Place lock and pricing document as Rates & Closures. */
function llama_admin_reservation_snapshot(array $doc): array
{
    $rules = $doc['reservation_rules'] ?? [];
    return ['rules' => $rules, 'editable' => empty($doc['invalid']),
        'version' => hash('sha256', json_encode([$rules, $doc['holidays']], JSON_THROW_ON_ERROR)),
        'descriptions' => array_map(static fn($r) => llama_reservation_rule_description($r, $doc['holidays']), $rules)];
}

function llama_admin_reservation_save(PDO $db, int $placeId, int $actorId, string $version, array $raw): array
{
    if ($placeId < 1 || $actorId < 1 || strlen($version) !== 64 || $db->inTransaction()) {
        throw new InvalidArgumentException('Select a valid Place and reservation rule.');
    }
    $db->beginTransaction();
    try {
        $lock = $db->prepare('SELECT id FROM places WHERE id = ? FOR UPDATE');
        $lock->execute([$placeId]);
        if (!$lock->fetchColumn()) throw new InvalidArgumentException('Place not found.');
        $doc = llama_pricing_document($db, ['id'=>$placeId]);
        $before = llama_admin_reservation_snapshot($doc);
        if (!$before['editable']) throw new InvalidArgumentException('Existing pricing needs review before saving.');
        if (!hash_equals($before['version'], $version)) {
            throw new RuntimeException('Reservation rules or holidays changed. Reload before saving.', 409);
        }
        // A single rule mutation preserves all unrelated rules and pricing.
        $action = $raw['operation'] ?? '';
        $id = $raw['id'] ?? '';
        if (!in_array($action, ['save','delete'], true) || !is_string($id)) {
            throw new InvalidArgumentException('Invalid reservation rule change.');
        }
        $rules = $before['rules'];
        $index = array_search($id, array_column($rules, 'id'), true);
        if ($id !== '' && $index === false) throw new InvalidArgumentException('Reservation rule no longer exists.');
        if ($action === 'delete') {
            if ($index === false) throw new InvalidArgumentException('Select a rule to remove.');
            array_splice($rules, $index, 1);
        } else {
            $rule = $raw['rule'] ?? null;
            if (!is_array($rule)) throw new InvalidArgumentException('Invalid reservation rule.');
            $rule['id'] = $index === false ? 'reservation-' . bin2hex(random_bytes(8)) : $id;
            // Validate the full rule set so overrides can reference existing
            // rules, and missing references or circular dependencies fail.
            $newIndex = $index === false ? count($rules) : $index;
            $rules[$newIndex] = $rule;
            $rules = llama_reservation_rules_validate($rules, $doc['holidays']);
            $rule = $rules[$newIndex];
            // Validate target ownership in one bounded query, including unlisted
            // Sites so an existing assignment is not lost when a Site is hidden.
            if ($rule['site_ids']) {
                $ids = $rule['site_ids'];
                $query = $db->prepare('SELECT COUNT(*) FROM place_campsites WHERE place_id = ? AND id IN (' . implode(',', array_fill(0,count($ids),'?')) . ')');
                $query->execute([$placeId,...$ids]);
                if ((int)$query->fetchColumn() !== count($ids)) throw new InvalidArgumentException('All selected Sites must belong to this Place.');
            }
            if ($rule['season_ids']) {
                $ids = array_map('intval',array_column(llama_seasons_for_place($db,$placeId,true),'id'));
                if (array_diff($rule['season_ids'],$ids)) throw new InvalidArgumentException('All selected seasons must belong to this Place.');
            }
        }
        $doc['reservation_rules'] = $rules;
        $doc = llama_pricing_validate($doc);
        $json = json_encode($doc, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $exists = $db->prepare('SELECT place_id FROM place_rules WHERE place_id = ? FOR UPDATE');
        $exists->execute([$placeId]);
        if ($exists->fetchColumn()) {
            $db->prepare('UPDATE place_rules SET rate_cards_json = ? WHERE place_id = ?')->execute([$json,$placeId]);
        } else {
            $db->prepare('INSERT INTO place_rules (place_id, rate_cards_json) VALUES (?,?)')->execute([$placeId,$json]);
        }
        admin_users_audit($db,$actorId,null,'place.reservation_rules_updated','Updated reported reservation requirements.',['place_id'=>$placeId,'operation'=>$action]);
        $db->commit();
        return ['success'=>true,'reservation_rules'=>llama_admin_reservation_snapshot($doc)];
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}
