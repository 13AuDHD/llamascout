<?php
declare(strict_types=1);
require_once __DIR__ . '/ridb-import.php';
require_once __DIR__ . '/ridb-safe-sync.php';
require_once __DIR__ . '/ridb-existing-site-merge.php';

/** Conflict comparison treats 0 and false as known; only null/empty is missing. */
function llama_ridb_site_review_values(array $payloads): array
{
    $values = [];
    foreach ($payloads as $id=>$payload) {
        foreach (['identity','facts'] as $section) {
            foreach ($payload[$section] as $field=>$value) {
                if (in_array($field,['site_code','site_name','latitude','longitude','internal_map_x','internal_map_y','internal_map_placed'],true)
                    || $value === null || $value === '' || $value === 'unknown') continue;
                $values[$section][$field][$id] = $value;
            }
        }
        $lat = $payload['identity']['latitude'] ?? null;
        $lng = $payload['identity']['longitude'] ?? null;
        if ($lat !== null && $lng !== null) $values['identity']['point'][$id] = [$lat,$lng];
    }
    $merged = ['identity'=>[], 'facts'=>[], 'features'=>[]];
    $conflicts = [];
    foreach ($values as $section=>$fields) {
        foreach ($fields as $field=>$byId) {
            $distinct = [];
            foreach ($byId as $value) {
                $key = is_array($value) ? json_encode($value,JSON_THROW_ON_ERROR)
                    : (is_bool($value) ? (string)(int)$value : (string)$value);
                $distinct[$key] = $value;
            }
            if (count($distinct) > 1) {
                $conflicts[$section . '.' . $field] = $byId;
                continue;
            }
            $value = reset($distinct);
            if ($field === 'point') {
                [$merged['identity']['latitude'],$merged['identity']['longitude']] = $value;
            } else {
                $merged[$section][$field] = $value;
            }
        }
    }
    // Hookup summary is derived from atomic facts, not a conflicting source summary.
    if (isset($conflicts['facts.electric_hookup']) || isset($conflicts['facts.water_hookup'])
        || isset($conflicts['facts.sewer_hookup'])) unset($merged['identity']['hookup_status']);
    return ['payload'=>$merged,'conflicts'=>$conflicts,'values'=>$values];
}

/** Build a complete group from the local facility cache; never accept arbitrary IDs from POST. */
function llama_ridb_site_source_plan(PDO $db, PDO $ridbDb, string $facilityId, string $selectedId, bool $currentInventory = false): array
{
    if (!llama_ridb_site_links_ready($db) || !llama_ridb_site_loop_storage_ready($db))
        throw new RuntimeException('Install both Site identity migrations before confirming source links.');
    $placeId = llama_ridb_import_find_place($db,$facilityId);
    if ($placeId === null) throw new RuntimeException('Import the Place first; ambiguous Sites will remain held.');
    $all = llama_ridb_safe_cached_campsites($ridbDb,$facilityId);
    $selected = $all['site:' . $selectedId] ?? null;
    if (!$selected || llama_ridb_site_management_record($selected)) throw new RuntimeException('Select a public Site record.');
    $e = llama_ridb_site_source_evidence($selected,$facilityId);
    if ($e['scope'] === '' || $e['label'] === '' || $e['loop_key'] === '') throw new RuntimeException('A meaningful Site number and loop are required.');
    $group = [];
    $payloads = [];
    $rawSnapshots = [];
    foreach ($all as $key=>$raw) {
        $other = llama_ridb_site_source_evidence($raw,$facilityId);
        if ($other['management'] || $other['kind'] !== $e['kind'] || $other['scope'] !== $e['scope'] || $other['label'] !== $e['label']
            || $other['loop_key'] !== $e['loop_key']) continue;
        $id = substr($key,5);
        if (!preg_match('/^[0-9]{1,20}$/D',$id)
            || trim(llama_ridb_site_identity_value($raw,['CampsiteID','campsiteID','campsite_id'])) !== $id)
            throw new RuntimeException('Source identity mismatch; refresh the facility.');
        $attributes = llama_ridb_safe_cached_attributes($ridbDb,$id);
        $embedded = $raw['ATTRIBUTES'] ?? $raw['Attributes'] ?? $raw['attributes'] ?? [];
        if (!$attributes && is_array($embedded)) $attributes = $embedded;
        $group[$key] = $raw;
        $payloads[$key] = llama_ridb_import_site_payload($raw,$attributes);
        $rawSnapshots[$key] = ['raw'=>$raw,'attributes'=>$attributes,'payload'=>$payloads[$key]];
    }
    if (count($group)<2 || count($group)>50) throw new RuntimeException('Review requires 2 to 50 matching source records.');
    ksort($group); ksort($payloads); ksort($rawSnapshots);
    if ($currentInventory) {
        $preferred=[];
        foreach ($group as $key=>$raw) {
            $ev=llama_ridb_site_source_evidence($raw,$facilityId);
            if ($ev['kind']!=='site' || !ctype_digit($ev['label']) || !preg_match('/^[a-z]$/D',$ev['loop_key']))
                throw new RuntimeException('Current-inventory policy requires an unambiguous numbered Site and loop.');
            if (preg_match('/^[a-z][0-9]+$/iD',$ev['name'])) $preferred[]=$key;
            elseif (!preg_match('/^[0-9]+(?:\s*-?\s*electric)?$/iD',$ev['name']))
                throw new RuntimeException('An unrecognized old Site label needs review.');
        }
        if ($preferred!==['site:'.$selectedId]) throw new RuntimeException('Exactly one letter-prefixed current Site must be selected.');
    }
    // Broaden grouping only for explicit numeric aliases. The prior exact
    // label/loop review still supports nonnumeric names and zero padding.
    $legacyKeys = [];
    foreach ($group as $raw) {
        $legacyKeys[json_encode([
            llama_ridb_site_candidate_label(llama_ridb_site_identity_value($raw,['CampsiteName','campsiteName'])),
            llama_ridb_site_candidate_label(llama_ridb_site_source_loop($raw))
        ],JSON_THROW_ON_ERROR)] = true;
    }
    $numberAlias = count($legacyKeys)>1 && preg_match('/^[a-z]$/D',$e['loop_key']) && ctype_digit($e['label']);
    $points = [];
    $maxDistance = 0.0;
    if ($numberAlias && !$currentInventory) {
        foreach ($payloads as $key=>$payload) {
            $point = [$payload['identity']['latitude']??null,$payload['identity']['longitude']??null];
            if (llama_ridb_site_point_distance($point,$point) === null)
                throw new RuntimeException('Numbered aliases need complete source coordinates before merging. No records changed.');
            foreach ($points as $other) {
                $distance = llama_ridb_site_point_distance($point,$other);
                if ($distance === null || $distance > 3.0)
                    throw new RuntimeException('Numbered aliases are more than 3 metres apart. Verify their physical locations before merging.');
                $maxDistance=max($maxDistance,$distance);
            }
            $points[$key]=$point;
        }
    }
    $links = llama_ridb_site_links($db,$placeId);
    // Never expand or rewrite a confirmed group without a new explicit reconciliation workflow.
    foreach ($group as $key=>$raw) {
        if (isset($links[$key])) throw new RuntimeException('This group already has confirmed source links. Existing links are preserved.');
        if (llama_ridb_site_link_owner($db,substr($key,5)) !== null) throw new RuntimeException('Source already linked to another Site or Place.');
    }
    $existing = llama_ridb_site_existing_rows($db,$placeId);
    $target = null;
    $owners = [];
    $outside = [];
    $owner = $db->prepare("SELECT id,place_id,is_active FROM place_campsites WHERE source_provider='ridb' AND source_external_id=?");
    foreach ($group as $key=>$raw) {
        $owner->execute([substr($key,5)]);
        foreach ($owner->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ((int)$row['place_id'] !== $placeId || !(int)$row['is_active'])
                throw new RuntimeException('A source belongs to another Place or an archived Site.');
            $owners[$key] = (int)$row['id'];
        }
    }
    if ($currentInventory && !isset($owners['site:'.$selectedId])) throw new RuntimeException('Import the current Site before retiring old records.');
    // Clicking a particular existing record selects the Site to keep.
    if ($owners) {
        $primary = isset($owners['site:' . $selectedId]) ? 'site:' . $selectedId : array_key_first($owners);
        $selectedId = substr($primary,5);
        $target = $owners[$primary];
    }
    $donors = array_values(array_diff(array_unique(array_values($owners)),[$target]));
    $merge = $donors ? llama_ridb_existing_merge_plan($db,$placeId,$target,$donors,$numberAlias,$currentInventory) : [];
    if ($numberAlias && !$currentInventory && $target !== null) {
        // Existing map locations must agree with the entire source cluster.
        $stored = $merge['sites'] ?? [];
        if (!$stored) {
            $q=$db->prepare('SELECT * FROM place_campsites WHERE id=? AND place_id=?');
            $q->execute([$target,$placeId]);
            $stored=[$target=>$q->fetch(PDO::FETCH_ASSOC)];
        }
        foreach ($stored as $row) {
            $point=[$row['latitude']??null,$row['longitude']??null];
            if ($point===[null,null]) continue;
            foreach ($points as $sourcePoint) {
                $distance=llama_ridb_site_point_distance($point,$sourcePoint);
                if ($distance===null || $distance>3.0)
                    throw new RuntimeException('An existing Site pin disagrees with the source locations. No records changed.');
            }
        }
    }
    foreach ($existing as $row) if (!in_array((int)$row['id'],array_values($owners),true)) $outside[] = $row;
    $outside = llama_ridb_site_review_rows($outside,$links);
    $remaining = array_diff_key($all,$group);
    $primaryKey = 'site:' . $selectedId;
    $remaining[$primaryKey] = $group[$primaryKey];
    $collision = llama_ridb_site_collision_review($remaining,$outside,$facilityId);
    if (isset($collision[$primaryKey])) throw new RuntimeException('Another unresolved Site matches this group; no consolidation performed.');
    $combined = llama_ridb_site_review_values($payloads);
    if ($numberAlias && $target === null && $points) {
        // Use the explicitly chosen source's original coordinate pair, never
        // an invented midpoint, after checking the whole cluster.
        [$combined['payload']['identity']['latitude'],$combined['payload']['identity']['longitude']]=$points[$primaryKey];
        unset($combined['conflicts']['identity.point']);
    }
    // Explicitly compare current stored identity and facts; never overwrite them.
    $current = [];
    if ($target !== null) {
        $stmt = $db->prepare('SELECT * FROM place_campsites WHERE id=? AND place_id=?');
        $stmt->execute([$target,$placeId]);
        $current['identity'] = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $stmt = $db->prepare('SELECT * FROM place_campsite_facts WHERE campsite_id=?');
        $stmt->execute([$target]);
        $current['facts'] = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        if ($merge) {
            $current['identity'] = $merge['identity'];
            $current['facts'] = $merge['combined_facts'];
        }
        foreach ($combined['values'] as $section=>$fields) foreach ($fields as $field=>$byId) {
            $old = $field === 'point'
                ? (($current['identity']['latitude'] ?? null) !== null && ($current['identity']['longitude'] ?? null) !== null
                    ? [(float)$current['identity']['latitude'],(float)$current['identity']['longitude']] : null)
                : ($current[$section][$field] ?? null);
            if ($old === null || $old === '' || $old === 'unknown') continue;
            foreach ($byId as $new) {
                if ($old != $new) { $combined['conflicts'][$section.'.'.$field] = $byId + ['Current Site'=>$old]; break; }
            }
        }
    }
    $primaryEvidence = llama_ridb_site_source_evidence($group[$primaryKey],$facilityId);
    if ($currentInventory) {
        // Current listing plus stored survivor wins; older answers remain in snapshots.
        $combined['payload']=$payloads[$primaryKey];
        $combined['payload']['identity']=[];
        $combined['payload']['facts']=[];
    }
    $combined['payload']['identity']['site_code'] = $primaryEvidence['name'];
    $combined['payload']['identity']['site_name'] = $primaryEvidence['name'];
    $fingerprint = hash('sha256',json_encode([$placeId,$facilityId,$selectedId,$target,$rawSnapshots,$current,$merge,$currentInventory],JSON_THROW_ON_ERROR));
    return $combined + ['place_id'=>$placeId,'facility_id'=>$facilityId,'primary_id'=>$selectedId,'target'=>$target,
        'group'=>$group,'snapshots'=>$rawSnapshots,'fingerprint'=>$fingerprint,'current'=>$current,'merge'=>$merge,'owners'=>$owners,
        'number_alias'=>$numberAlias,'max_distance_m'=>$maxDistance,'current_inventory'=>$currentInventory];
}

/** Rank existing photo-rich records first, then explicit prefixed Site labels.
 * Ranking chooses a recommendation, not proof of physical identity. */
function llama_ridb_reconciliation_recommend(array $group): array
{
    usort($group,static function(array $a,array $b):int {
        $rank=static fn(array $r):array=>[
            $r['owner']!==null ? 0 : 1,
            -(int)($r['photos']??0),
            preg_match('/^[A-Za-z][0-9]+$/D',trim($r['name'])) ? 0 : 1,
            (string)$r['id']
        ];
        return $rank($a)<=>$rank($b);
    });
    return $group[0];
}

/** Strict batch eligibility: no inferred position, unresolved field or protected
 * record. Individual review remains available for everything else. */
function llama_ridb_reconciliation_ready(array $plan): array
{
    if ($plan['target']===null || empty($plan['merge']['donors']))
        throw new RuntimeException('No existing duplicate Sites to combine.');
    if (!empty($plan['current_inventory'])) {
        $photos=0;
        foreach ($plan['merge']['related'] as $rows) $photos+=count($rows['place_campsite_images']??[]);
        return ['fingerprint'=>$plan['fingerprint'],'primary_id'=>$plan['primary_id'],'target'=>$plan['target'],
            'donors'=>count($plan['merge']['donors']),'photos'=>$photos,'distance_m'=>null,'current_inventory'=>true];
    }
    $points=[]; $max=0.0;
    foreach ($plan['snapshots'] as $snapshot) {
        $i=$snapshot['payload']['identity'];
        $p=[$i['latitude']??null,$i['longitude']??null];
        if (llama_ridb_site_point_distance($p,$p)===null)
            throw new RuntimeException('Missing source GPS coordinates.');
        $points[]=$p;
    }
    foreach ($plan['merge']['sites'] as $row) {
        $p=[$row['latitude']??null,$row['longitude']??null];
        if ($p===[null,null]) continue;
        if (llama_ridb_site_point_distance($p,$p)===null)
            throw new RuntimeException('Incomplete existing Site GPS coordinates.');
        $points[]=$p;
    }
    foreach ($points as $i=>$p) foreach (array_slice($points,0,$i) as $other) {
        $d=llama_ridb_site_point_distance($p,$other);
        if ($d===null || $d>3.0) throw new RuntimeException('GPS locations disagree by more than 3 metres.');
        $max=max($max,$d);
    }
    $conflicts=array_diff(array_keys($plan['conflicts']),['identity.point']);
    $canonicalTypes=[];
    foreach ($plan['snapshots'] as $snapshot) $canonicalTypes[]=$snapshot['payload']['identity']['site_type']??null;
    if ($canonicalTypes && !in_array(null,$canonicalTypes,true) && !in_array('other',$canonicalTypes,true)
        && count(array_unique($canonicalTypes))===1 && !isset($plan['conflicts']['identity.site_type'])) {
        $conflicts=array_diff($conflicts,['identity.raw_site_type']);
    }
    if ($conflicts) {
        $labels=array_map(static fn($key)=>str_replace('_',' ',substr($key,strpos($key,'.')+1)), $conflicts);
        throw new RuntimeException('Conflicting source values: '.implode(', ',$labels).'.');
    }
    $photos=0;
    foreach ($plan['merge']['related'] as $rows) $photos+=count($rows['place_campsite_images']??[]);
    return ['fingerprint'=>$plan['fingerprint'],'primary_id'=>$plan['primary_id'],
        'target'=>$plan['target'],'donors'=>count($plan['merge']['donors']),
        'photos'=>$photos,'distance_m'=>round($max,2)];
}

/** Verify preview again under the same Place lock used by all RIDB import writers. */
function llama_ridb_site_source_confirm(PDO $db, PDO $ridbDb, string $facilityId, string $selectedId, string $fingerprint, int $userId, bool $batch = false, bool $currentInventory = false): int
{
    if ($userId < 1) throw new InvalidArgumentException('Admin identity required.');
    $placeId = llama_ridb_import_find_place($db,$facilityId);
    if ($placeId === null) throw new RuntimeException('Place not imported.');
    $db->beginTransaction();
    try {
        llama_ridb_site_lock_place($db,$placeId);
        $plan = llama_ridb_site_source_plan($db,$ridbDb,$facilityId,$selectedId,$currentInventory);
        if ($plan['place_id'] !== $placeId || !hash_equals($plan['fingerprint'],$fingerprint))
            throw new RuntimeException('Source data or target changed. Review again before confirming.');
        if ($batch) llama_ridb_reconciliation_ready($plan);
        $primary = $plan['primary_id'];
        $raw = $plan['group']['site:' . $primary];
        $payload = $plan['payload'];
        foreach ($plan['conflicts'] as $key=>$values) {
            [$section,$field] = explode('.',$key,2);
            if ($field === 'point') unset($payload['identity']['latitude'],$payload['identity']['longitude']);
            else unset($payload[$section][$field]);
        }
        llama_ridb_existing_merge_apply($db,$placeId,$plan['merge']);
        $siteId = $currentInventory ? $plan['target'] : llama_ridb_import_upsert_site($db,$placeId,$primary,$payload,$facilityId,$raw);
        if ($plan['target'] !== null && $siteId !== $plan['target']) throw new RuntimeException('Target identity changed.');
        if (!$currentInventory) llama_ridb_import_upsert_site_facts($db,$siteId,$primary,$payload['facts']);
        $insert = $db->prepare('INSERT INTO place_campsite_ridb_sources
            (source_external_id,place_id,campsite_id,facility_id,source_snapshot,confirmed_by_user_id)
            VALUES (?,?,?,?,?,?)');
        foreach ($plan['snapshots'] as $key=>$snapshot) {
            $snapshot['conflicts'] = $plan['conflicts'];
            if ($currentInventory) $snapshot['review_kind']='current_inventory_authority';
            elseif ($plan['number_alias']) $snapshot['review_kind']='numbered_site_alias';
            $oldId = $plan['owners'][$key] ?? null;
            if ($plan['merge'] && $oldId !== null) {
                $snapshot['previous_site'] = $plan['merge']['sites'][$oldId];
                $snapshot['previous_facts'] = $plan['merge']['facts'][$oldId];
                $snapshot['previous_related'] = $plan['merge']['related'][$oldId] ?? [];
            }
            $insert->execute([substr($key,5),$placeId,$siteId,$facilityId,
                json_encode($snapshot,JSON_THROW_ON_ERROR),$userId]);
        }
        $db->commit();
        return $siteId;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}


/** A blank provider label is not a Site number. Review one distinct physical
 * picnic unit against the whole cached facility and current canonical inventory.
 */
function llama_ridb_unnamed_picnic_plan(PDO $db, PDO $ridbDb, string $facilityId, string $sourceId): array
{
    if (!llama_ridb_site_links_ready($db)) throw new RuntimeException('Install the Site source links migration first.');
    $placeId = llama_ridb_import_find_place($db,$facilityId);
    if ($placeId === null) throw new RuntimeException('Import the Place first.');
    $all = llama_ridb_safe_cached_campsites($ridbDb,$facilityId);
    $raw = $all['site:'.$sourceId] ?? [];
    if (!llama_ridb_site_unnamed_picnic($raw,$facilityId,$sourceId))
        throw new RuntimeException('Select a genuinely unnamed picnic source record.');
    if (llama_ridb_site_link_owner($db,$sourceId) !== null)
        throw new RuntimeException('This source already has a confirmed Site association.');
    $owner = $db->prepare("SELECT id FROM place_campsites WHERE source_provider='ridb' AND source_external_id=?");
    $owner->execute([$sourceId]);
    if ($owner->fetchColumn() !== false) throw new RuntimeException('This source already belongs to a Site, including archived Sites.');
    $existing = llama_ridb_site_existing_rows($db,$placeId);
    usort($existing,static fn(array $a,array $b): int => (int)$a['id'] <=> (int)$b['id']);
    $localName = 'Picnic site (RIDB '.$sourceId.')';
    foreach ($existing as $site) {
        foreach (['site_code','site_name'] as $field) {
            if (llama_ridb_site_candidate_label($site[$field] ?? '') === llama_ridb_site_candidate_label($localName))
                throw new RuntimeException('A Site already uses this local label; review that Site instead.');
        }
    }
    $attributes = llama_ridb_safe_cached_attributes($ridbDb,$sourceId);
    $embedded = $raw['ATTRIBUTES'] ?? $raw['Attributes'] ?? $raw['attributes'] ?? [];
    if (!$attributes && is_array($embedded)) $attributes = $embedded;
    $payload = llama_ridb_import_site_payload($raw,$attributes);
    if (($payload['identity']['site_type'] ?? '') !== 'picnic_site')
        throw new RuntimeException('This source is not a canonical picnic Site.');
    $payload['identity']['site_code'] = null;
    $payload['identity']['site_name'] = $localName;
    $links = llama_ridb_site_links($db,$placeId);
    ksort($links,SORT_STRING);
    $fingerprint = hash('sha256',json_encode([$placeId,$facilityId,$sourceId,$all,$attributes,$existing,$links],JSON_THROW_ON_ERROR));
    return ['place_id'=>$placeId,'raw'=>$raw,'attributes'=>$attributes,'payload'=>$payload,
        'existing'=>$existing,'fingerprint'=>$fingerprint,'local_name'=>$localName];
}

function llama_ridb_unnamed_picnic_confirm(PDO $db, PDO $ridbDb, string $facilityId, string $sourceId,
    string $fingerprint, string $corroboration, int $userId): int
{
    $corroboration = trim($corroboration);
    if ($userId < 1 || strlen($corroboration)<12 || strlen($corroboration)>1500)
        throw new InvalidArgumentException('Describe the evidence that this is a distinct physical picnic Site (12 to 1500 characters).');
    $placeId = llama_ridb_import_find_place($db,$facilityId);
    if ($placeId === null) throw new RuntimeException('Place not imported.');
    $db->beginTransaction();
    try {
        llama_ridb_site_lock_place($db,$placeId);
        $plan = llama_ridb_unnamed_picnic_plan($db,$ridbDb,$facilityId,$sourceId);
        if ($plan['place_id'] !== $placeId || !hash_equals($plan['fingerprint'],$fingerprint))
            throw new RuntimeException('Source data or Site inventory changed. Inspect again before confirming.');
        $payload = $plan['payload'];
        $siteId = llama_ridb_import_upsert_site($db,$placeId,$sourceId,$payload,$facilityId,$plan['raw']);
        llama_ridb_import_upsert_site_facts($db,$siteId,$sourceId,$payload['facts']);
        llama_ridb_import_replace_site_features($db,$siteId,$sourceId,$payload['features']);
        $snapshot = ['raw'=>$plan['raw'],'attributes'=>$plan['attributes'],'payload'=>$payload,
            'review_kind'=>'distinct_unnamed_picnic','corroboration'=>$corroboration];
        $stmt = $db->prepare('INSERT INTO place_campsite_ridb_sources
            (source_external_id,place_id,campsite_id,facility_id,source_snapshot,confirmed_by_user_id)
            VALUES (?,?,?,?,?,?)');
        $stmt->execute([$sourceId,$placeId,$siteId,$facilityId,json_encode($snapshot,JSON_THROW_ON_ERROR),$userId]);
        $db->commit();
        return $siteId;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
