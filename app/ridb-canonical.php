<?php

declare(strict_types=1);

require_once __DIR__ . '/ridb.php';
require_once __DIR__ . '/ridb-site-answers.php';
require_once __DIR__ . '/ridb-site-identity.php';
require_once __DIR__ . '/ridb-place-amenities.php';

function llama_ridb_canonical_bool(mixed $value): ?bool
{
    return llama_ridb_exact_bool($value);
}

/** A positive source must name the same amenity, supply an explicit flag,
 * or report an exact equipment count/service. Other nonempty text is unknown. */
function llama_ridb_canonical_presence(mixed $value,string $name='',string $canonical=''): ?bool
{
    $bool=llama_ridb_exact_bool($value);
    if ($bool!==null) return $bool;
    if (!is_scalar($value)) return null;
    $raw=trim((string)$value);
    if ($raw==='') return null;
    $canonical=$canonical!==''?$canonical:(llama_ridb_normalization_match($name)['canonical']??'');
    $label=llama_ridb_normalization_match($raw)['canonical']??'';
    if (in_array($canonical,['electric_hookup','electricity_available','electric_amperage'],true)) {
        $service=llama_ridb_site_answer_value('electric',$raw);
        if ($service!==null) return $service!=='none';
        if (in_array($label,['electric_hookup','electricity_available'],true)) return true;
    }
    if (in_array($canonical,['picnic_table','grill','food_storage','lantern_post','fire_ring'],true)) {
        $present=llama_ridb_site_presence_value($canonical,$raw,'amenity');
        if ($present!==null) return $present==='1';
    }
    $key=llama_ridb_normalization_key($raw);
    if (in_array($key,['UNKNOWN','N A','NA','NOT APPLICABLE'],true)) return null;
    if ($canonical!=='' && $label===$canonical) return true;
    if ($name!=='' && $key===llama_ridb_normalization_key($name)) return true;
    if (in_array($canonical,['toilet','flush_toilet'],true)
        && in_array($label,['toilet','flush_toilet'],true)) return true;
    return null;
}

function llama_ridb_canonical_time(mixed $value): ?string
{
    return llama_ridb_exact_time($value);
}

function llama_ridb_canonical_cached_facility(
    PDO $ridbDb,
    string $facilityId
): array {
    $stmt = $ridbDb->prepare(
        'SELECT source_json
         FROM ridb_facilities
         WHERE ridb_facility_id = ?
         LIMIT 1'
    );

    $stmt->execute([$facilityId]);

    $json = $stmt->fetchColumn();

    if (!is_string($json) || trim($json) === '') {
        return [];
    }

    $decoded = json_decode($json, true);

    return is_array($decoded)
        ? $decoded
        : [];
}

function llama_ridb_canonical_attribute_rows(
    PDO $ridbDb,
    string $facilityId
): array {
    $stmt = $ridbDb->prepare(
        'SELECT
            a.ridb_campsite_id,
            a.attribute_name,
            a.attribute_value
         FROM ridb_campsite_attributes a
         INNER JOIN ridb_campsites c
            ON c.ridb_campsite_id =
               a.ridb_campsite_id
         WHERE c.ridb_facility_id = ?
         ORDER BY
            a.ridb_campsite_id ASC,
            a.id ASC'
    );

    $stmt->execute([$facilityId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function llama_ridb_canonical_site_rows(
    PDO $ridbDb,
    string $facilityId
): array {
    $stmt = $ridbDb->prepare(
        'SELECT
            ridb_campsite_id,
            campsite_name,
            campsite_type,
            campsite_accessible,
            source_json
         FROM ridb_campsites
         WHERE ridb_facility_id = ?'
    );

    $stmt->execute([$facilityId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function llama_ridb_canonical_evidence(
    PDO $ridbDb,
    string $facilityId,
    ?array $allowedIds = null,
    array $sourceRecords = [],
    ?array $attributeRows = null
): array {
    $bySite = [];
    foreach (($attributeRows ?? llama_ridb_canonical_attribute_rows($ridbDb,$facilityId)) as $row) {
        $key='site:'.(string)$row['ridb_campsite_id'];
        if ($allowedIds!==null && !isset($allowedIds[$key])) continue;
        $bySite[$key][]=$row;
    }
    // The caller has already loaded the facility's Site JSON. Include
    // embedded attributes without another query or API request.
    foreach ($sourceRecords as $key=>$raw) {
        if ($allowedIds===null || isset($allowedIds[$key])) $bySite[$key]??=[];
    }
    $evidence=[];
    foreach ($bySite as $key=>$rows) {
        foreach (llama_ridb_site_attribute_rows($sourceRecords[$key]??[],$rows) as $row) {
            $name=$row['attribute_name'];
            $match=llama_ridb_normalization_match($name);
            if (!$match) continue;
            $evidence[$match['canonical']][]=[
                'name'=>$name,'value'=>$row['attribute_value'],'site_id'=>substr($key,5),
            ];
        }
    }
    return $evidence;
}

/** Select only current evidence for each verified physical Site. A retired
 * alias is identity history, not a second Site or a current observation. */
function llama_ridb_canonical_inventory(array $records,array $rows,array $active,array $links,string $facilityId,array $review): array
{
    if ($review) return ['sites'=>[],'groups'=>[],'reason'=>'unresolved_identity'];
    $sites=[]; $groups=[];
    foreach ($records as $key=>$raw) {
        $link=$links[$key]??null;
        if ($link!==null) {
            if (!llama_ridb_site_link_matches($link,$raw,$facilityId) || !(int)$link['is_active'])
                return ['sites'=>[],'groups'=>[],'reason'=>'invalid_link'];
            $primary='site:'.(string)$link['primary_id'];
            if (!isset($records[$primary],$active[$primary]) || $active[$primary] !== (int)$link['campsite_id'])
                return ['sites'=>[],'groups'=>[],'reason'=>'missing_primary'];
            $snapshot=json_decode((string)$link['source_snapshot'],true);
            if ($key!==$primary && ($snapshot['review_kind']??'')==='current_inventory_authority') continue;
            $owner=$active[$primary];
        } else {
            if (!isset($active[$key])) return ['sites'=>[],'groups'=>[],'reason'=>'missing_site'];
            $primary=$key; $owner=$active[$key];
        }
        $sites[$owner]=$rows[$primary];
        $groups[$owner][$key]=true;
    }
    // Missing nonhistorical members must not make a confirmed group appear
    // unanimous. Retired aliases are deliberately allowed to disappear.
    foreach ($links as $key=>$link) {
        if ((string)$link['facility_id']!==$facilityId || !(int)$link['is_active']) continue;
        $snapshot=json_decode((string)$link['source_snapshot'],true);
        $historical=$key!=='site:'.(string)$link['primary_id']
            && ($snapshot['review_kind']??'')==='current_inventory_authority';
        if (!$historical && !isset($records[$key]))
            return ['sites'=>[],'groups'=>[],'reason'=>'incomplete_group'];
    }
    return ['sites'=>array_values($sites),'groups'=>$groups,'reason'=>null];
}

/** Pool current aliases by physical Site, not by external record. A positive
 * amenity on one Site establishes availability at the Place; contradictory
 * aliases on that same Site do not. Shared rules require coverage of every
 * physical Site and matching values across all of them. */
function llama_ridb_canonical_group_evidence(array $evidence,array $groups): array
{
    $owners=[];
    foreach ($groups as $id=>$keys) foreach ($keys as $key=>$_) $owners[$key]=$id;
    $uniform=['pets_allowed','campfire_allowed','food_storage_required','checkin_time','checkout_time',
        'max_people','overhead_clearance','parking_length','site_length','site_width','tent_pad_length',
        'tent_pad_width','hike_in_distance','tent_pad_present','double_driveway','parking_surface',
        'parking_grade','site_rating','condition_rating','location_rating','capacity_size_rating'];
    $out=[];
    foreach ($evidence as $canonical=>$rows) {
        $bySite=[];
        foreach ($rows as $row) {
            $key='site:'.(string)$row['site_id'];
            if (isset($owners[$key])) $bySite[$owners[$key]][]=$row;
        }
        $requiresAll=in_array($canonical,$uniform,true);
        if ($requiresAll && count($bySite)!==count($groups)) continue;
        $accepted=[]; $valid=true;
        foreach ($bySite as $siteRows) {
            if ($requiresAll) {
                // Do not turn missing or unparseable source values into agreement.
                foreach ($siteRows as $row) {
                    if (trim((string)$row['value'])==='') { $valid=false; break; }
                }
                if (!$valid) break;
                array_push($accepted,...$siteRows);
            } else {
                $signs=[];
                foreach ($siteRows as $row) {
                    $presence=llama_ridb_canonical_presence($row['value'],(string)($row['name']??''),$canonical);
                    if ($presence===null && trim((string)$row['value'])!=='') $signs['unknown']=true;
                    if ($presence!==null) $signs[(int)$presence]=true;
                }
                if (count($signs)>1) continue;
                if (isset($signs[1])) {
                    foreach ($siteRows as $row)
                        if (llama_ridb_canonical_presence($row['value'],(string)($row['name']??''),$canonical)===true) $accepted[]=$row;
                }
            }
        }
        if ($valid && $accepted) $out[$canonical]=$accepted;
    }
    return $out;
}

function llama_ridb_canonical_any_positive(
    array $rows
): bool {
    foreach ($rows as $row) {
        if (
            llama_ridb_canonical_presence(
                $row['value']??null,
                (string)($row['name']??'')
            ) === true
        ) {
            return true;
        }
    }

    return false;
}

function llama_ridb_canonical_consensus_bool(
    array $rows
): ?bool {
    $yes = false;
    $no = false;

    foreach ($rows as $row) {
        $value = llama_ridb_canonical_bool(
            $row['value']
            ?? null
        );

        if ($value === null && trim((string)($row['value']??''))!=='') return null;
        if ($value === true) {
            $yes = true;
        } elseif ($value === false) {
            $no = true;
        }
    }

    if ($yes && $no) return null;
    if ($yes) {
        return true;
    }

    if ($no) {
        return false;
    }

    return null;
}

function llama_ridb_canonical_number(
    mixed $value
): ?float {
    if (is_int($value) || is_float($value)) {
        return (float) $value;
    }

    $text = str_replace(
        ',',
        '',
        trim((string) $value)
    );

    if (
        $text === ''
        || preg_match(
            '/-?\d+(?:\.\d+)?/',
            $text,
            $match
        ) !== 1
    ) {
        return null;
    }

    return (float) $match[0];
}

function llama_ridb_canonical_consistent_number(array $rows,string $kind='feet'): ?float
{
    // Place promotion requires the same exact value and units as Site import.
    $values=[];
    foreach ($rows as $row) {
        $raw=trim((string)($row['value']??''));
        if ($raw==='') return null;
        $number=llama_ridb_site_answer_value($kind,$raw);
        if ($number===null) return null;
        $values[$number]=(float)$number;
    }
    return count($values)===1?array_values($values)[0]:null;
}

function llama_ridb_canonical_consistent_text(
    array $rows
): ?string {
    $values = [];

    foreach ($rows as $row) {
        $text = trim(
            (string) (
                $row['value']
                ?? ''
            )
        );

        $key = llama_ridb_normalization_key($text);

        if (
            $text === ''
            || in_array(
                $key,
                [
                    'N A',
                    'NA',
                    'UNKNOWN',
                    'NOT APPLICABLE',
                ],
                true
            )
        ) {
            continue;
        }

        $values[$key] = $text;
    }

    if (count($values) !== 1) {
        return null;
    }

    return (string) array_values($values)[0];
}

function llama_ridb_canonical_surface_value(?string $value): ?string
{
    return llama_ridb_site_answer_value('surface',(string)$value);
}

function llama_ridb_canonical_grade_value(?string $value): ?string
{
    return llama_ridb_site_answer_value('grade',(string)$value);
}

function llama_ridb_canonical_consistent_time(
    array $rows
): ?string {
    $times = [];

    foreach ($rows as $row) {
        $time = llama_ridb_canonical_time(
            $row['value']
            ?? null
        );

        if ($time === null && trim((string)($row['value']??''))!=='') return null;
        if ($time !== null) {
            $times[$time] = true;
        }
    }

    if (count($times) !== 1) {
        return null;
    }

    return (string) array_key_first($times);
}

function llama_ridb_canonical_name_contains(
    array $rows,
    array $needles
): bool {
    foreach ($rows as $row) {
        $name = llama_ridb_normalization_key(
            (string) (
                $row['name']
                ?? ''
            )
        );

        foreach ($needles as $needle) {
            if (
                str_contains(
                    $name,
                    llama_ridb_normalization_key(
                        (string) $needle
                    )
                )
                && llama_ridb_canonical_presence(
                    $row['value']??null,
                    (string)($row['name']??'')
                ) === true
            ) {
                return true;
            }
        }
    }

    return false;
}

function llama_ridb_canonical_upsert_values(
    PDO $db,
    string $table,
    int $placeId,
    array $values,
    bool $blankOnly = false
): void {
    $allowedTables = [
        'place_amenities',
        'place_details',
        'place_rules',
    ];

    if (
        !in_array($table, $allowedTables, true)
        || $placeId < 1
        || !$values
    ) {
        return;
    }

    $clean = [];

    foreach ($values as $column => $value) {
        if (
            !preg_match(
                '/^[a-z0-9_]+$/',
                (string) $column
            )
            || $value === null
        ) {
            continue;
        }

        $clean[(string) $column] =
            is_bool($value)
                ? ($value ? 1 : 0)
                : $value;
    }

    if (!$clean) {
        return;
    }

    $exists = $db->prepare(
        'SELECT place_id
         FROM `' . $table . '`
         WHERE place_id = ?
         LIMIT 1'
    );

    $exists->execute([$placeId]);

    if (!$exists->fetchColumn()) {
        $columns = array_keys($clean);

        $stmt = $db->prepare(
            'INSERT INTO `' . $table . '` (
                place_id,
                '
            . implode(
                ', ',
                array_map(
                    static fn (string $column): string =>
                        '`' . $column . '`',
                    $columns
                )
            )
            . '
            ) VALUES (
                ?,
                '
            . implode(
                ', ',
                array_fill(
                    0,
                    count($columns),
                    '?'
                )
            )
            . '
            )'
        );

        $stmt->execute(
            array_merge(
                [$placeId],
                array_values($clean)
            )
        );

        return;
    }

    foreach ($clean as $column => $value) {
        $currentStmt = $db->prepare(
            'SELECT `' . $column . '`
             FROM `' . $table . '`
             WHERE place_id = ?
             LIMIT 1'
        );

        $currentStmt->execute([$placeId]);

        $current = $currentStmt->fetchColumn();

        $shouldWrite =
            $current === false
            || $current === null
            || $current === ''
            || (
                !$blankOnly
                && $table === 'place_amenities'
                && (int) $current === 0
                && (int) $value === 1
            )
            || (
                $table === 'place_amenities'
                && $column === 'toilet_type'
                && (string) $current === 'present_unknown_type'
                && in_array(
                    (string) $value,
                    ['pit', 'flush', 'portable'],
                    true
                )
            );

        if (!$shouldWrite) {
            continue;
        }

        $update = $db->prepare(
            'UPDATE `' . $table . '`
             SET `' . $column . '` = ?
             WHERE place_id = ?'
        );

        $update->execute([
            $value,
            $placeId,
        ]);
    }
}

/** Pool explicit campground amenity records independently of Site identity
 * review. Private lodging attributes are not shared campground facilities.
 * Read the cached attributes once for both this and the existing Site mapper.
 */
function llama_ridb_canonical_shared_values(array $facility,array $records,array $attributeRows,bool $developed=true): array
{
    $facilityRows=llama_ridb_site_attribute_rows($facility,[]);
    foreach (['FACILITYATTRIBUTES','FacilityAttributes','AMENITIES','Amenities'] as $key) {
        $list=$facility[$key]??null;
        if (!is_array($list)) continue;
        if (isset($list['AttributeName']) || isset($list['AttributeKey'])) $list=[$list];
        foreach ($list as $item) {
            if (is_string($item)) $facilityRows[]=['attribute_name'=>$item,'attribute_value'=>$item];
            elseif (is_array($item)) array_push($facilityRows,...llama_ridb_site_attribute_rows([],[$item]));
        }
    }
    $siteRows=[];
    foreach ($attributeRows as $row) $siteRows['site:'.(string)$row['ridb_campsite_id']][]=$row;
    $listed=[];
    foreach ($records as $id=>$record) {
        $type=(string)($record['CampsiteType']??$record['campsiteType']??$record['campsite_type']??'');
        if (!preg_match('/(?:standard|tent|rv|group|equestrian|camp|walk.to|hike.to|primitive)/i',$type)
            || preg_match('/(?:cabin|cottage|yurt|lodge|room|lookout|shelter|house|apartment)/i',$type)) continue;
        array_push($listed,...llama_ridb_site_attribute_rows($record,$siteRows[$id]??[]));
    }
    $structured=llama_ridb_place_amenity_attribute_columns(array_merge($facilityRows,$listed));
    $description=llama_ridb_place_amenity_columns((string)llama_ridb_record_value(
        $facility,['FacilityDescription','facilityDescription'],''
    ),$developed);
    // The structured attribute listing is authoritative for qualifiers.
    // An explicitly described type can refine generic restroom presence.
    if (($structured['toilet_type']??null)==='present_unknown_type' && isset($description['toilet_type']))
        $structured['toilet_type']=$description['toilet_type'];
    return $structured+$description;
}

/** Imported source baselines fill unanswered compatibility columns only.
 * A current canonical answer (including manual No) always wins, even if
 * its legacy projection is absent. Use the normal Place lock while filling.
 */
function llama_ridb_canonical_fill_shared_amenities(PDO $db,int $placeId,array $values): int
{
    if (!$values) return 0;
    require_once __DIR__ . '/place-report.php';
    $ownsTransaction=!$db->inTransaction();
    if ($ownsTransaction) $db->beginTransaction();
    try {
        $lock=$db->prepare('SELECT id FROM places WHERE id=? FOR UPDATE');
        $lock->execute([$placeId]);
        if (!$lock->fetchColumn()) throw new RuntimeException('Place not found.');
        $stmt=$db->prepare('SELECT * FROM place_amenities WHERE place_id=? LIMIT 1');
        $stmt->execute([$placeId]);
        $existing=$stmt->fetch(PDO::FETCH_ASSOC)?:[];
        $stored=llama_report_current_store_available($db)
            ? llama_report_current_store_load($db,$placeId,'place','place',$placeId) : [];
        $values=llama_ridb_canonical_shared_missing($values,$existing,$stored);
        llama_ridb_canonical_upsert_values($db,'place_amenities',$placeId,$values,true);
        if ($ownsTransaction) $db->commit();
        return count($values);
    } catch (Throwable $e) {
        if ($ownsTransaction && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function llama_ridb_canonical_shared_missing(array $values,array $existing,array $stored): array
{
    $toiletNo=($existing['toilet_type']??null)==='no'
        || (isset($existing['toilets']) && (string)$existing['toilets']==='0')
        || ($stored['amenity_toilets']['value']??null)==='no';
    if ($toiletNo) unset($values['toilets'],$values['toilet_type'],$values['accessible_restrooms']);
    foreach ($values as $column=>$value) {
        $key=in_array($column,['toilets','toilet_type'],true)?'amenity_toilets':'amenity_'.$column;
        $old=$existing[$column]??null;
        if (isset($stored[$key]) || ($old!==null && $old!==''
            && !($column==='toilet_type' && $old==='present_unknown_type'
                && in_array($value,['flush','pit','portable'],true)))) unset($values[$column]);
    }
    return $values;
}

function llama_ridb_canonical_sync_place(
    PDO $mainDb,
    PDO $ridbDb,
    int $placeId,
    string $facilityId,
    bool $deferSharedAmenities = false
): array {
    $facilityId = trim($facilityId);

    if (
        $placeId < 1
        || $facilityId === ''
    ) {
        return [
            'answer_count' => 0,
        ];
    }

    $facility = llama_ridb_canonical_cached_facility(
        $ridbDb,
        $facilityId
    );

    // A held source record is not an imported physical Site. Exclude
    // management records and withhold campground-wide Site summaries if any
    // public identity remains unresolved; do not publish a partial count.
    $sourceRows = llama_ridb_canonical_site_rows($ridbDb, $facilityId);
    $sourceRecords = [];
    $sites = [];
    foreach ($sourceRows as $sourceRow) {
        $raw = json_decode((string)($sourceRow['source_json'] ?? ''), true);
        $raw = is_array($raw) ? $raw : [];
        $raw += ['CampsiteName'=>$sourceRow['campsite_name'], 'CampsiteType'=>$sourceRow['campsite_type']];
        if (llama_ridb_site_management_record($raw)) continue;
        $key = 'site:' . (string)$sourceRow['ridb_campsite_id'];
        $sourceRecords[$key] = $raw;
        $sites[$key] = $sourceRow;
    }
    $stmt = $mainDb->prepare("SELECT id,source_external_id FROM place_campsites
        WHERE place_id = ? AND source_provider = 'ridb' AND is_active = 1");
    $stmt->execute([$placeId]);
    $activeIds = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $activeIds['site:'.(string)$row['source_external_id']]=(int)$row['id'];
    $links = llama_ridb_site_links($mainDb,$placeId);
    $screen = llama_ridb_site_import_screen($mainDb,$placeId,$sourceRecords,$facilityId);
    $inventory=llama_ridb_canonical_inventory($sourceRecords,$sites,$activeIds,$links,$facilityId,$screen['review']);
    $sites=$inventory['sites'];
    $allowed=[];
    foreach ($inventory['groups'] as $keys) $allowed+=$keys;
    $attributeRows=llama_ridb_canonical_attribute_rows($ridbDb,$facilityId);
    $typeQuery=$mainDb->prepare('SELECT type FROM places WHERE id=?');
    $typeQuery->execute([$placeId]);
    $developed=in_array($typeQuery->fetchColumn(),['developed-campground','campground'],true);
    $sharedAmenities=llama_ridb_canonical_shared_values($facility,$sourceRecords,$attributeRows,$developed);
    $evidence=$allowed ? llama_ridb_canonical_group_evidence(
        llama_ridb_canonical_evidence($ridbDb,$facilityId,$allowed,$sourceRecords,$attributeRows),$inventory['groups']) : [];

    $amenities = [];
    $details = [];
    $rules = [];

    /*
     * Existing Llama Scout amenity cards.
     * These source facts are promoted into the exact same place_amenities
     * columns used by a manually completed Place Report.
     */
    $positiveAmenities = [
        'toilet' => 'toilets',
        'flush_toilet' => 'toilets',
        'potable_water' => 'potable_water',
        'drinking_water' => 'potable_water',
        'trash_collection' => 'trash',
        'fire_ring' => 'fire_ring',
        'campfire_circle' => 'fire_ring',
        'grill' => 'grill',
        'picnic_table' => 'picnic_table',
        'food_storage' => 'bear_box',
        'lantern_post' => 'lantern_post',
        'recycling' => 'recycling',
        'amphitheater' => 'amphitheater',
        'playground' => 'playground',
        'picnic_shelter' => 'picnic_shelter',
        'fishing_pier' => 'fishing_pier',
        'lake_access' => 'lake_access',
        'river_access' => 'river_access',
        'trailhead' => 'trailhead',
        'trailhead_parking' => 'trailhead_parking',
        'electricity_available' => 'electricity',
        'electric_hookup' => 'electricity',
        'full_hookup' => 'electricity',
    ];

    foreach (
        $positiveAmenities
        as $canonical => $column
    ) {
        if (
            llama_ridb_canonical_any_positive(
                $evidence[$canonical]
                ?? []
            )
        ) {
            $amenities[$column] = 1;
        }
    }

    /*
     * Preserve the richer canonical toilet type when RIDB is specific enough.
     * The legacy toilets presence column is still populated above for backward
     * compatibility with older consumers.
     */
    $toiletEvidence = array_merge(
        $evidence['toilet'] ?? [],
        $evidence['flush_toilet'] ?? [],
        $evidence['accessibility'] ?? []
    );

    if (
        llama_ridb_canonical_any_positive(
            $evidence['flush_toilet']
            ?? []
        )
        || llama_ridb_canonical_name_contains(
            $toiletEvidence,
            [
                'flush toilet',
                'flush toilets',
                'accessible flush toilet',
                'accessible flush toilets',
            ]
        )
    ) {
        $amenities['toilet_type'] =
            'flush';
    } elseif (
        llama_ridb_canonical_name_contains(
            $toiletEvidence,
            [
                'pit toilet',
                'pit toilets',
                'vault toilet',
                'vault toilets',
                'accessible pit toilet',
                'accessible pit toilets',
            ]
        )
    ) {
        $amenities['toilet_type'] =
            'pit';
    } elseif (
        llama_ridb_canonical_name_contains(
            $toiletEvidence,
            [
                'portable toilet',
                'portable toilets',
                'porta potty',
                'porta potties',
            ]
        )
    ) {
        $amenities['toilet_type'] =
            'portable';
    } elseif (
        !empty($amenities['toilets'])
    ) {
        $amenities['toilet_type'] =
            'present_unknown_type';
    }

    /*
     * Accessibility facts answer the existing Accessibility cards.
     * An accessible toilet also guarantees that the normal Toilets amenity
     * is present, and an accessible picnic table guarantees Picnic table.
     */
    if (
        llama_ridb_canonical_name_contains(
            $toiletEvidence,
            [
                'accessible toilet',
                'accessible toilets',
                'accessible pit toilet',
                'accessible pit toilets',
                'accessible flush toilet',
                'accessible flush toilets',
            ]
        )
    ) {
        $amenities['toilets'] = 1;

        if (empty($amenities['toilet_type'])) {
            $amenities['toilet_type'] =
                'present_unknown_type';
        }

        $details['accessible_toilet'] = 1;
    }

    if (
        llama_ridb_canonical_name_contains(
            $evidence['picnic_table']
                ?? [],
            [
                'accessible picnic table',
                'accessible picnic tables',
            ]
        )
    ) {
        $amenities['picnic_table'] = 1;
        $details['accessible_picnic_table'] = 1;
    }

    /*
     * Existing Site and vehicle fit cards.
     * A developed campground can truthfully say hookups are available
     * when at least one individual campsite offers them.
     */
    $hasElectricHookup =
        llama_ridb_canonical_any_positive(
            $evidence['electric_hookup']
            ?? []
        )
        || llama_ridb_canonical_any_positive(
            $evidence['electricity_available']
            ?? []
        )
        || llama_ridb_canonical_any_positive(
            $evidence['full_hookup']
            ?? []
        );

    $hasWaterHookup =
        llama_ridb_canonical_any_positive(
            $evidence['water_hookup']
            ?? []
        )
        || llama_ridb_canonical_any_positive(
            $evidence['full_hookup']
            ?? []
        );

    $hasSewerHookup =
        llama_ridb_canonical_any_positive(
            $evidence['sewer_hookup']
            ?? []
        )
        || llama_ridb_canonical_any_positive(
            $evidence['full_hookup']
            ?? []
        );

    if (
        $hasElectricHookup
        || $hasWaterHookup
        || $hasSewerHookup
    ) {
        $details['site_hookups_available'] = 1;
    }

    if ($hasElectricHookup) {
        $details['hookup_electric'] = 1;
        $amenities['electricity'] = 1;
    }

    if ($hasWaterHookup) {
        $details['hookup_water'] = 1;
    }

    if ($hasSewerHookup) {
        $details['hookup_sewer'] = 1;
    }

    if ($sites) {
        $details['campsite_count'] = count($sites);
    }

    /*
     * New canonical Site + Vehicle questions.
     * Only values that are consistent across the imported campsites are
     * promoted to the Place-level answer. Per-site variation stays attached
     * to the campsite records instead of being flattened into a false answer.
     */
    $numericMappings = [
        'max_people' => 'max_people',
        'overhead_clearance' => 'overhead_clearance_feet',
        'parking_length' => 'parking_length_feet',
        'site_length' => 'site_length_feet',
        'site_width' => 'site_width_feet',
        'tent_pad_length' => 'tent_pad_length_feet',
        'tent_pad_width' => 'tent_pad_width_feet',
        'hike_in_distance' => 'hike_in_distance_feet',
    ];

    foreach ($numericMappings as $canonical => $column) {
        $number = llama_ridb_canonical_consistent_number(
            $evidence[$canonical]??[],
            $canonical==='max_people'?'count':'feet'
        );

        if ($number !== null) {
            $details[$column] = $number;
        }
    }

    $tentPad = llama_ridb_canonical_consensus_bool(
        $evidence['tent_pad_present']
        ?? []
    );

    if ($tentPad !== null) {
        $details['tent_pad'] = $tentPad ? 1 : 0;
    }

    $doubleDriveway = llama_ridb_canonical_consensus_bool(
        $evidence['double_driveway']
        ?? []
    );

    if ($doubleDriveway !== null) {
        $details['double_driveway'] = $doubleDriveway ? 1 : 0;
    }

    $surface=llama_ridb_site_consensus($evidence['parking_surface']??[],'surface');

    if ($surface !== null) {
        $details['parking_surface'] = $surface;
    }

    $grade=llama_ridb_site_consensus($evidence['parking_grade']??[],'grade');

    if ($grade !== null) {
        $details['parking_grade'] = $grade;
    }

    foreach ([
        'site_rating' => 'site_rating',
        'condition_rating' => 'condition_rating',
        'location_rating' => 'location_rating',
        'capacity_size_rating' => 'capacity_size_rating',
    ] as $canonical => $column) {
        $value = llama_ridb_canonical_consistent_text(
            $evidence[$canonical]
            ?? []
        );

        if ($value !== null) {
            $details[$column] = $value;
        }
    }

    $hasTentSite = false;
    $hasRvSite = false;

    foreach ($sites as $site) {
        $type = llama_ridb_normalization_key(
            (string) (
                $site['campsite_type']
                ?? ''
            )
        );

        if (str_contains($type, 'TENT')) {
            $hasTentSite = true;
        }

        if (
            str_contains($type, 'RV')
            || str_contains($type, 'MOTORHOME')
        ) {
            $hasRvSite = true;
        }
    }

    if (
        $hasTentSite
        || llama_ridb_canonical_any_positive(
            $evidence['tent_pad_present']
            ?? []
        )
    ) {
        $details['tent_camping_suitable'] = 1;
    }

    if ($hasRvSite) {
        $details['rv_suitable'] = 1;
    }

    /*
     * Existing Seasons, rules, and nearby services cards.
     */
    $pets = llama_ridb_canonical_consensus_bool(
        $evidence['pets_allowed']
            ?? []
    );

    if ($pets !== null) {
        $rules['pets_allowed'] =
            $pets
                ? 1
                : 0;
    }

    $campfire = llama_ridb_canonical_consensus_bool(
        $evidence['campfire_allowed']
            ?? []
    );

    if ($campfire !== null) {
        $rules['campfire_allowed'] =
            $campfire
                ? 1
                : 0;
    }

    $foodStorage =
        llama_ridb_canonical_consensus_bool(
            $evidence['food_storage_required']
                ?? []
        );

    if ($foodStorage !== null) {
        $rules['food_storage_required'] =
            $foodStorage
                ? 1
                : 0;
    }

    $checkin = llama_ridb_canonical_consistent_time(
        $evidence['checkin_time']
            ?? []
    );

    if ($checkin !== null) {
        $rules['check_in_required'] = 1;
        $rules['check_in_begins'] = $checkin;
    }

    $checkout = llama_ridb_canonical_consistent_time(
        $evidence['checkout_time']
            ?? []
    );

    if ($checkout !== null) {
        $rules['check_out_required'] = 1;
        $rules['checkout_ends'] = $checkout;
    }

    $reservationUrl = trim(
        (string) llama_ridb_record_value(
            $facility,
            [
                'FacilityReservationURL',
                'facilityReservationURL',
            ],
            ''
        )
    );

    if ($reservationUrl !== '') {
        $rules['reservation_url'] = $reservationUrl;
    }

    // The explicit shared-source values have their own blank-only writer.
    // Do not let the older generic Site aggregate overwrite an existing No
    // or hide more specific amenity information first.
    if (!$developed) unset($amenities['fire_ring']);
    foreach ($sharedAmenities as $column=>$_) unset($amenities[$column]);

    /*
     * Write directly into the same canonical tables used by the Place Report.
     * Existing human-entered answers are preserved. Positive imported
     * amenities can turn an empty/unchecked amenity on.
     */
    llama_ridb_canonical_upsert_values(
        $mainDb,
        'place_amenities',
        $placeId,
        $amenities
    );

    llama_ridb_canonical_upsert_values(
        $mainDb,
        'place_details',
        $placeId,
        $details
    );

    llama_ridb_canonical_upsert_values(
        $mainDb,
        'place_rules',
        $placeId,
        $rules
    );

    $sharedCount=$deferSharedAmenities ? 0 : llama_ridb_canonical_fill_shared_amenities($mainDb,$placeId,$sharedAmenities);
    return [
        'shared_amenity_values' => $sharedAmenities,
        'inventory_status' => $inventory['reason'] ?? 'verified',
        'physical_site_count' => count($sites),
        'amenities' => array_values(array_unique(array_merge(array_keys($amenities),array_keys($sharedAmenities)))),
        'details' => array_keys($details),
        'rules' => array_keys($rules),
        'answer_count' =>
            count($amenities) + $sharedCount
            + count($details)
            + count($rules),
    ];
}
