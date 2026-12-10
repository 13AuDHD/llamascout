<?php
declare(strict_types=1);

require_once __DIR__ . '/place-pricing.php';
require_once __DIR__ . '/admin-users.php';
require_once __DIR__ . '/place-report/season-definitions.php';

function admin_cpr_fee_snapshot(array $doc): array
{
    $rows=$doc['fee_policies'] ?? [];
    return ['rows'=>$rows,'catalog'=>llama_fee_policy_catalog(),
        'discount_categories'=>llama_discount_policy_categories(),'discount_targets'=>llama_discount_policy_targets(),
        'editable'=>empty($doc['invalid']),
        'version'=>hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR))];
}

/** Change one policy; leave existing report amounts and every rate untouched. */
function admin_cpr_fee_merge(array $doc,array $change): array
{
    if (!empty($doc['invalid'])) throw new InvalidArgumentException('Review invalid pricing before editing fees.');
    $op=$change['operation'] ?? '';
    $id=$change['id'] ?? '';
    if (!in_array($op,['save','delete'],true) || !is_string($id)) throw new InvalidArgumentException('Invalid fee policy change.');
    $rows=$doc['fee_policies'] ?? [];
    $index=array_search($id,array_column($rows,'id'),true);
    if ($id!=='' && $index===false) throw new InvalidArgumentException('Fee policy no longer exists.');
    if ($op==='delete') {
        if ($index===false) throw new InvalidArgumentException('Select a fee policy.');
        array_splice($rows,$index,1);
    } else {
        $row=$change['policy'] ?? null;
        if (!is_array($row)) throw new InvalidArgumentException('Enter a fee policy.');
        $row['id']=$index===false?'fee-'.bin2hex(random_bytes(8)):$id;
        if ($index===false) $rows[]=$row; else $rows[$index]=$row;
    }
    $doc['fee_policies']=$rows;
    return llama_pricing_validate($doc);
}

function admin_cpr_save_fee_policy(PDO $db,int $placeId,int $actorId,string $version,array $change): array
{
    if ($placeId<1 || $actorId<1 || strlen($version)!==64 || $db->inTransaction()) throw new InvalidArgumentException('Invalid fee policy request.');
    $db->beginTransaction();
    try {
        $lock=$db->prepare('SELECT id FROM places WHERE id=? FOR UPDATE');
        $lock->execute([$placeId]);
        if (!$lock->fetchColumn()) throw new InvalidArgumentException('Place not found.');
        $doc=llama_pricing_document($db,['id'=>$placeId]);
        $before=admin_cpr_fee_snapshot($doc);
        if (!$before['editable']) throw new InvalidArgumentException('Review invalid pricing before editing fees.');
        if (!hash_equals($before['version'],$version)) throw new RuntimeException('Fee policies changed. Reload before saving.',409);
        $next=admin_cpr_fee_merge($doc,$change);
        if ($change['operation']==='save') {
            $ids=array_values(array_unique($change['policy']['site_ids'] ?? []));
            if ($ids) {
                $q=$db->prepare('SELECT COUNT(*) FROM place_campsites WHERE place_id=? AND id IN ('.implode(',',array_fill(0,count($ids),'?')).')');
                $q->execute([$placeId,...$ids]);
                if ((int)$q->fetchColumn()!==count($ids)) throw new InvalidArgumentException('All selected Sites must belong to this Place.');
            }
        }
        if ($change['operation']==='save' && !empty($change['policy']['season_ids'])) {
            $seasonIds=array_map('intval',array_column(llama_seasons_for_place($db,$placeId,true),'id'));
            if (array_diff($change['policy']['season_ids'],$seasonIds)) throw new InvalidArgumentException('All selected seasons must belong to this Place.');
        }
        $json=json_encode($next,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $exists=$db->prepare('SELECT place_id FROM place_rules WHERE place_id=? FOR UPDATE');
        $exists->execute([$placeId]);
        if ($exists->fetchColumn()) $db->prepare('UPDATE place_rules SET rate_cards_json=? WHERE place_id=?')->execute([$json,$placeId]);
        else $db->prepare('INSERT INTO place_rules (place_id,rate_cards_json) VALUES (?,?)')->execute([$placeId,$json]);
        admin_users_audit($db,$actorId,null,'place.fee_policies_updated','Updated additional fee policies.',['place_id'=>$placeId,'operation'=>$change['operation']]);
        $db->commit();
        return ['success'=>true,'fee_policies'=>admin_cpr_fee_snapshot($next)];
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}


/** Insertion-only path shared with reviewed external evidence. Caller owns
 * the locked transaction; preserve all existing policies and rate rows. */
function admin_cpr_insert_reviewed_fee_policy(PDO $db,int $placeId,array $policy): void
{
    if (!$db->inTransaction() || $placeId<1) throw new LogicException('Locked pricing transaction required.');
    $q=$db->prepare('SELECT id FROM places WHERE id=? FOR UPDATE');$q->execute([$placeId]);
    if (!$q->fetchColumn()) throw new InvalidArgumentException('Place not found.');
    $doc=llama_pricing_document($db,['id'=>$placeId]);
    if (!empty($doc['invalid'])) throw new InvalidArgumentException('Review invalid pricing before adding fees.');
    $candidate=$doc;$candidate['fee_policies'][]=$policy;
    $candidate=llama_pricing_validate($candidate);
    $previous=$candidate;array_pop($previous['fee_policies']);
    if (!$previous['fee_policies']) unset($previous['fee_policies']);
    if ($previous!==$doc) throw new InvalidArgumentException('Existing pricing cannot be changed.');
    $json=json_encode($candidate,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    $q=$db->prepare('SELECT place_id FROM place_rules WHERE place_id=? FOR UPDATE');$q->execute([$placeId]);
    if ($q->fetchColumn()) $db->prepare('UPDATE place_rules SET rate_cards_json=? WHERE place_id=?')->execute([$json,$placeId]);
    else $db->prepare('INSERT INTO place_rules (place_id,rate_cards_json) VALUES (?,?)')->execute([$placeId,$json]);
    if (llama_pricing_document($db,['id'=>$placeId])!==$candidate) throw new RuntimeException('Canonical fee policy readback failed.');
}
