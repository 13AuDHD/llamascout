<?php

declare(strict_types=1);

require_once __DIR__ . '/scoped-answers.php';

/**
 * Canonical read-only current-answer model.
 *
 * This adapter does not choose a new winner. It wraps the existing published
 * Place, scoped inheritance, and imported campsite baseline precedence in one
 * consistent answer envelope.
 */

/**
 * Normalize one recorded current value through the canonical field contract.
 *
 * Explicit recorded null remains an answered null. Unknown and Unanswered are
 * represented by state rather than leaking persistence sentinel values.
 */
function llama_place_report_current_answer_value(
    array $field,
    mixed $rawValue,
    string $state
): mixed {
    if ($state !== 'answered') {
        return null;
    }

    if ($rawValue === null) {
        return null;
    }

    $formValue =
        llama_place_report_answer_form_value(
            $field,
            $rawValue
        );

    // Published descriptions can predate the contribution limit or arrive
    // through an official import. Reading them must not apply a new write
    // limit, truncate the text, or prevent other fields from loading.
    if (($field['key'] ?? '') === 'description'
        && ($field['type'] ?? '') === 'textarea' && is_string($formValue)) {
        $field['maxlength'] = max(
            (int) ($field['maxlength'] ?? 5000),
            mb_strlen($formValue, 'UTF-8')
        );
    }

    // Legacy imported clock text must not prevent an entire Place from
    // loading. Keep an unrecognized historical entry unchanged on reads;
    // new or changed answers still go through strict canonical validation.
    if (llama_place_report_is_clock_field($field) && is_string($formValue)
        && llama_place_report_clock_value($field, $formValue) === null
        && !array_key_exists($formValue, (array) ($field['options'] ?? []))
        && !array_key_exists($formValue, (array) ($field['legacy_values'] ?? []))) {
        return $rawValue;
    }

    try {
        $parsed = llama_place_report_parse_answer($field,$formValue);
    } catch (InvalidArgumentException $error) {
        // Old readings are not new submissions; do not round or hide them.
        if (!empty($field['precise_control'])) return $rawValue;
        throw $error;
    }

    return $parsed['state'] === 'answered'
        ? $parsed['value']
        : $rawValue;
}

/**
 * Build one canonical current-answer envelope.
 *
 * @return array{
 *     field_key:string,
 *     state:string,
 *     value:mixed,
 *     recorded:bool,
 *     inherited:bool,
 *     direct:bool,
 *     baseline:bool,
 *     imported:bool,
 *     target:array{scope:string,source:string,id:int},
 *     origin:?array<string,mixed>
 * }
 */
function llama_place_report_current_answer_envelope(
    array $field,
    bool $recorded,
    mixed $rawValue,
    array $target,
    ?array $provenance = null
): array {
    $fieldKey =
        (string) (
            $field['key']
            ?? ''
        );

    if ($fieldKey === '') {
        throw new InvalidArgumentException(
            'A canonical field key is required.'
        );
    }

    $targetScope =
        (string) (
            $target['scope']
            ?? ''
        );

    $targetSource =
        (string) (
            $target['source']
            ?? ''
        );

    $targetId =
        (int) (
            $target['id']
            ?? 0
        );

    if (
        !in_array(
            $targetScope,
            ['place', 'area', 'site'],
            true
        )
        || $targetId < 1
    ) {
        throw new InvalidArgumentException(
            'A valid reporting target is required.'
        );
    }

    $unknownToken =
        llama_place_report_unknown_token();

    $state =
        !$recorded
            ? 'unanswered'
            : (
                $rawValue === $unknownToken
                    ? 'unknown'
                    : 'answered'
            );

    $origin =
        $recorded
            ? (array) ($provenance ?? [])
            : null;

    $originScope =
        is_array($origin)
            ? (string) ($origin['scope'] ?? '')
            : '';

    $originType =
        is_array($origin)
            ? (string) ($origin['origin_type'] ?? '')
            : '';

    if (
        $recorded
        && $originType === ''
    ) {
        $originType =
            $originScope === 'place'
                ? 'published_place'
                : 'scoped_override';

        $origin['origin_type'] =
            $originType;
    }

    $inherited =
        $recorded
        && $originScope !== ''
        && $originScope !== $targetScope;

    $baseline =
        $recorded
        && $originType === 'campsite_baseline';

    $imported =
        $baseline
        && (bool) (
            is_array($origin)
                ? ($origin['imported'] ?? false)
                : false
        );

    $direct =
        $recorded
        && !$inherited
        && !$baseline;

    return [
        'field_key' =>
            $fieldKey,

        'state' =>
            $state,

        'value' =>
            llama_place_report_current_answer_value(
                $field,
                $rawValue,
                $state
            ),

        'recorded' =>
            $recorded,

        'inherited' =>
            $inherited,

        'direct' =>
            $direct,

        'baseline' =>
            $baseline,

        'imported' =>
            $imported,

        'target' => [
            'scope' =>
                $targetScope,

            'source' =>
                $targetSource,

            'id' =>
                $targetId,
        ],

        'origin' =>
            $origin,
    ];
}

/** Read one existing Site answer without allowing a rejected stored value
 * to abort the report. Preserve the underlying row and the selected winner:
 * do not replace an invalid local answer with an inherited observation.
 * New submissions continue to use the strict parser.
 */
function llama_place_report_current_site_answer_envelope(
    array $field, bool $recorded, mixed $rawValue, array $target, ?array $provenance = null
): array {
    try {
        return llama_place_report_current_answer_envelope($field,$recorded,$rawValue,$target,$provenance);
    } catch (InvalidArgumentException $exception) {
        // Revalidate the target/field while constructing the unanswered state;
        // an invalid identity is still an error, never a successful read.
        $answer = llama_place_report_current_answer_envelope($field,false,null,$target);
        if (function_exists('llama_log_caught_exception')) {
            llama_log_caught_exception($exception,'scout-report.invalid-stored-site-answer',[
                'target_scope'=>$target['scope'], 'target_source'=>$target['source'],
                'campsite_id'=>$target['id'], 'field_key'=>$field['key'],
            ]);
        }
        return $answer;
    }
}

/**
 * Return true when a field can contribute an effective answer to the target.
 *
 * A Site can inherit Place and Area answers even when it cannot directly write
 * those fields. An Area can inherit Place answers. A Place has no ancestor.
 */
function llama_place_report_field_relevant_to_target(
    array $field,
    string $targetScope
): bool {
    $allowed =
        (array) (
            $field['report_scopes']
            ?? []
        );

    $candidateScopes =
        match ($targetScope) {
            'site' =>
                ['site', 'area', 'place'],

            'area' =>
                ['area', 'place'],

            'place' =>
                ['place'],

            default =>
                [],
        };

    return array_intersect(
        $allowed,
        $candidateScopes
    ) !== [];
}

/**
 * Build Place current-answer envelopes from the existing published projection.
 *
 * @return array<string,array<string,mixed>>
 */
function llama_place_report_current_place_answers(
    PDO $db,
    int $placeId,
    bool $attachedSiteCount = true
): array {
    if ($placeId < 1) {
        throw new InvalidArgumentException(
            'Invalid Place ID.'
        );
    }

    $data = [];

    foreach (
        llama_place_report_current_values(
            $db,
            $placeId
        )
        as $path => $value
    ) {
        llama_place_report_set_path(
            $data,
            $path,
            $value
        );
    }

    $data =
        llama_place_report_derive_compatibility(
            $data
        );

    $data['_answer_state'] =
        llama_place_report_published_answer_state(
            $db,
            $placeId
        );

    $recordedValues =
        llama_scoped_report_values_from_data(
            $data
        );

    $target = [
        'scope' =>
            'place',

        'source' =>
            'place',

        'id' =>
            $placeId,
    ];

    $answers = [];

    foreach (
        llama_report_questions()
        as $fieldKey => $field
    ) {
        if (
            !llama_place_report_field_relevant_to_target(
                $field,
                'place'
            )
        ) {
            continue;
        }

        $recorded =
            array_key_exists(
                $fieldKey,
                $recordedValues
            );

        $answers[$fieldKey] =
            llama_place_report_current_answer_envelope(
                $field,
                $recorded,
                $recorded
                    ? $recordedValues[$fieldKey]
                    : null,
                $target,
                $recorded
                    ? [
                        'scope' =>
                            'place',

                        'source' =>
                            'place',

                        'id' =>
                            $placeId,

                        'origin_type' =>
                            'published_place',
                    ]
                    : null
            );
    }

    // Overlay stored observations only for approved questions. Approved
    // published values stay readable until live migration is verified.
    if (llama_report_current_store_available($db)) {
        $stored = llama_report_current_store_load(
            $db, $placeId, 'place', 'place', $placeId
        );
        $fields = llama_report_questions();
        foreach ($stored as $key => $observation) {
            $field = $fields[$key] ?? null;
            if (!is_array($field)
                || !llama_place_report_field_relevant_to_target($field, 'place')) {
                continue;
            }
            $raw = $observation['state'] === 'unknown'
                ? llama_place_report_unknown_token()
                : $observation['value'];
            $answers[$key] = llama_place_report_current_answer_envelope(
                $field,
                true,
                $raw,
                $target,
                [
                    'scope' => 'place',
                    'source' => 'place',
                    'id' => $placeId,
                    'origin_type' => 'published_place',
                ]
            );
        }
    }

    // Camping is inherent to a Dispersed Camping Place; preserve all other
    // recorded activities. Derive on read so existing and future Places
    // receive the same default without a migration or a synthetic report.
    if (($data['type']??'')==='dispersed-camping' && isset($answers['activities'])) {
        $activities=llama_place_report_multiselect_values($answers['activities']['value']??null);
        if (!in_array('camping',$activities,true)) {
            $activities[]='camping';
            $answers['activities']=llama_place_report_current_answer_envelope(
                llama_report_question('activities'),true,$activities,$target,
                ['scope'=>'place','source'=>'place','id'=>$placeId,'origin_type'=>'derived_place_type']);
        }
    }
    // Inventory is the live count, including unlisted but active Sites.
    // Retain source-reported evidence separately for import reconciliation.
    if ($attachedSiteCount && isset($answers['campsite_count'])) {
        $q=$db->prepare('SELECT COUNT(*) FROM place_campsites WHERE place_id=? AND is_active=1');
        $q->execute([$placeId]);
        $answers['campsite_count']=llama_place_report_current_answer_envelope(
            llama_report_question('campsite_count'),true,(string)$q->fetchColumn(),$target,
            ['scope'=>'place','source'=>'place','id'=>$placeId,'origin_type'=>'derived_site_inventory']);
    }
    // Normal-use default only. An explicit rule (including Unknown) wins,
    // and seasonal conditions are applied after the normal answer.
    if (empty($answers['campfire_allowed']['recorded']) && isset($answers['campfire_allowed'])
        && (string)($answers['amenity_fire_ring']['value']??'')==='1') {
        $answers['campfire_allowed']=llama_place_report_current_answer_envelope(
            llama_report_question('campfire_allowed'),true,'1',$target,
            ['scope'=>'place','source'=>'place','id'=>$placeId,'origin_type'=>'derived_fire_ring']);
    }
    $permission=$answers['overnight_camping_allowed']??[];
    if (($permission['state']??'unanswered')!=='answered' && llama_place_report_overnight_default([
        'stay_limit_days'=>$answers['stay_limit_days']['value']??null,
    ])==='1') {
        $field=llama_report_question('overnight_camping_allowed');
        $answers['overnight_camping_allowed']=llama_place_report_current_answer_envelope($field,true,'1',$target,
            ['scope'=>'place','source'=>'place','id'=>$placeId,'origin_type'=>'derived_stay_limit']);
    }
    return $answers;
}

/**
 * Build one Place display/scoring data model from current approved answers.
 *
 * Preserve the Place presentation object (photos, official source details,
 * navigation data), but make question answers and Unknown states come from
 * the exact same winner selection used by Admin/Area/Site current reads.
 *
 * A published column is still considered when a newer store row is absent,
 * so existing test Places keep their approved facts during cutover.
 */
function llama_place_report_data_from_current_place(
    PDO $db,
    array $place
): array {
    $placeId = (int) ($place['id'] ?? 0);
    if ($placeId < 1) {
        throw new InvalidArgumentException('Invalid Place for report display.');
    }

    $data = llama_place_report_data_from_published_place(
        $place,
        llama_place_report_published_answer_state($db, $placeId)
    );
    return llama_place_report_project_current_place_answers(
        $data,
        llama_place_report_current_place_answers($db, $placeId)
    );
}

/**
 * Pure projection shared by public rendering and regression tests.
 * Missing and Unknown current answers never resurrect older published values.
 */
function llama_place_report_project_current_place_answers(
    array $data,
    array $answers
): array {
    $unknownKeys = [];

    foreach (llama_report_questions() as $key => $field) {
        if (!in_array('place', (array) ($field['report_scopes'] ?? []), true)) {
            continue;
        }
        $answer = $answers[$key] ?? null;
        $path = (string) ($field['storage'] ?? '');
        if ($path === '') {
            continue;
        }
        if (!is_array($answer) || empty($answer['recorded'])) {
            llama_place_report_set_path($data, $path, null);
            continue;
        }

        if (($answer['state'] ?? '') === 'unknown') {
            $unknownKeys[] = (string) $key;
            llama_place_report_set_path($data, $path, null);
            continue;
        }
        llama_place_report_set_path($data, $path, $answer['value']);
    }
    $data['_answer_state'] = $unknownKeys;
    return $data;
}

/**
 * Build effective Area or Site current-answer envelopes.
 *
 * The supplied target is reverified against the Place before reading.
 *
 * @return array<string,array<string,mixed>>
 */
function llama_place_report_current_target_answers(
    PDO $db,
    int $placeId,
    array $target
): array {
    if ($placeId < 1) {
        throw new InvalidArgumentException(
            'Invalid Place ID.'
        );
    }

    require_once __DIR__ . '/report-targets.php';
    require_once __DIR__ . '/target-model.php';

    $scope =
        (string) (
            $target['scope']
            ?? ''
        );

    $source =
        (string) (
            $target['source']
            ?? ''
        );

    $id =
        (int) (
            $target['id']
            ?? 0
        );

    $verified =
        llama_report_verified_target(
            $db,
            $placeId,
            $scope,
            $source,
            $id
        );

    if (
        (string) $verified['scope']
        === 'place'
    ) {
        return
            llama_place_report_current_place_answers(
                $db,
                $placeId
            );
    }

    $model =
        llama_place_report_target_model(
            $db,
            $placeId,
            $verified
        );

    $answers = [];

    foreach (
        llama_report_questions()
        as $fieldKey => $field
    ) {
        if (
            !llama_place_report_field_relevant_to_target(
                $field,
                (string) $verified['scope']
            )
        ) {
            continue;
        }

        $recorded =
            array_key_exists(
                $fieldKey,
                (array) ($model['values'] ?? [])
            );

        $readEnvelope = $verified['scope'] === 'site'
            ? 'llama_place_report_current_site_answer_envelope'
            : 'llama_place_report_current_answer_envelope';
        $answers[$fieldKey] =
            $readEnvelope(
                $field,
                $recorded,
                $recorded
                    ? $model['values'][$fieldKey]
                    : null,
                $verified,
                $recorded
                    ? (
                        (array) (
                            $model['provenance'][$fieldKey]
                            ?? []
                        )
                    )
                    : null
            );
    }

    return $answers;
}

/**
 * One entry point for Place, Area, or Site current-answer reads.
 *
 * @return array{
 *     place_id:int,
 *     target:array<string,mixed>,
 *     answers:array<string,array<string,mixed>>
 * }
 */
function llama_place_report_current_answer_model(
    PDO $db,
    int $placeId,
    array $target
): array {
    require_once __DIR__ . '/report-targets.php';

    $verified =
        llama_report_verified_target(
            $db,
            $placeId,
            (string) ($target['scope'] ?? ''),
            (string) ($target['source'] ?? ''),
            (int) ($target['id'] ?? 0)
        );

    return [
        'place_id' =>
            $placeId,

        'target' =>
            $verified,

        'answers' =>
            (string) $verified['scope'] === 'place'
                ? llama_place_report_current_place_answers(
                    $db,
                    $placeId
                )
                : llama_place_report_current_target_answers(
                    $db,
                    $placeId,
                    $verified
                ),
    ];
}


/**
 * Convert one canonical envelope back to the legacy flat scoped value shape.
 *
 * Unknown remains the existing transport token because legacy display helpers
 * already understand it. Unanswered answers are omitted by the map helper.
 */
function llama_place_report_current_answer_legacy_value(
    array $answer
): mixed {
    $state =
        (string) (
            $answer['state']
            ?? 'unanswered'
        );

    if ($state === 'unknown') {
        return llama_place_report_unknown_token();
    }

    return $answer['value'] ?? null;
}

/**
 * Project canonical current-answer envelopes into a legacy flat value map.
 *
 * Supported selections:
 * - effective: every recorded winner
 * - inherited: winners inherited from Place or Area
 * - local: winners recorded on the selected target itself
 * - scoped_override: target-local Scout/Admin scoped overrides only
 * - baseline: target-local campsite baseline values only
 *
 * @return array<string,mixed>
 */
function llama_place_report_current_answer_values(
    array $answers,
    string $selection = 'effective'
): array {
    if (
        !in_array(
            $selection,
            [
                'effective',
                'inherited',
                'local',
                'scoped_override',
                'baseline',
            ],
            true
        )
    ) {
        throw new InvalidArgumentException(
            'Invalid current-answer projection.'
        );
    }

    $values = [];

    foreach ($answers as $fieldKey => $answer) {
        if (
            !is_array($answer)
            || empty($answer['recorded'])
        ) {
            continue;
        }

        $origin =
            (array) (
                $answer['origin']
                ?? []
            );

        $originType =
            (string) (
                $origin['origin_type']
                ?? ''
            );

        $include =
            match ($selection) {
                'inherited' =>
                    !empty($answer['inherited']),

                'local' =>
                    empty($answer['inherited']),

                'scoped_override' =>
                    empty($answer['inherited'])
                    && $originType === 'scoped_override',

                'baseline' =>
                    !empty($answer['baseline']),

                default =>
                    true,
            };

        if (!$include) {
            continue;
        }

        $values[(string) $fieldKey] =
            llama_place_report_current_answer_legacy_value(
                $answer
            );
    }

    return $values;
}

/**
 * Side-effect-free contract checks for the current-answer envelope.
 *
 * These checks intentionally use synthetic values so diagnostics can validate
 * state/origin semantics without requiring production records.
 */
function llama_place_report_current_answer_contract_issues(): array
{
    $issues = [];

    $field =
        llama_place_report_fields()[
            'amenity_potable_water'
        ]
        ?? null;

    if (!is_array($field)) {
        return [
            'Current-answer diagnostic field is unavailable.',
        ];
    }

    $placeTarget = [
        'scope' =>
            'place',

        'source' =>
            'place',

        'id' =>
            1,
    ];

    $siteTarget = [
        'scope' =>
            'site',

        'source' =>
            'campsite_record',

        'id' =>
            2,
    ];

    $unanswered =
        llama_place_report_current_answer_envelope(
            $field,
            false,
            null,
            $placeTarget
        );

    if (
        $unanswered['state'] !== 'unanswered'
        || $unanswered['recorded'] !== false
        || $unanswered['value'] !== null
        || $unanswered['origin'] !== null
    ) {
        $issues[] =
            'Current-answer Unanswered contract mismatch.';
    }

    $unknown =
        llama_place_report_current_answer_envelope(
            $field,
            true,
            llama_place_report_unknown_token(),
            $placeTarget,
            [
                'scope' =>
                    'place',

                'source' =>
                    'place',

                'id' =>
                    1,

                'origin_type' =>
                    'published_place',
            ]
        );

    if (
        $unknown['state'] !== 'unknown'
        || $unknown['recorded'] !== true
        || $unknown['value'] !== null
        || $unknown['direct'] !== true
    ) {
        $issues[] =
            'Current-answer Unknown contract mismatch.';
    }

    $explicitNo =
        llama_place_report_current_answer_envelope(
            $field,
            true,
            false,
            $placeTarget,
            [
                'scope' =>
                    'place',

                'source' =>
                    'place',

                'id' =>
                    1,

                'origin_type' =>
                    'published_place',
            ]
        );

    if (
        $explicitNo['state'] !== 'answered'
        || $explicitNo['recorded'] !== true
        || $explicitNo['value'] !== false
    ) {
        $issues[] =
            'Current-answer explicit No contract mismatch.';
    }

    $inherited =
        llama_place_report_current_answer_envelope(
            $field,
            true,
            true,
            $siteTarget,
            [
                'scope' =>
                    'area',

                'source' =>
                    'map_feature',

                'id' =>
                    3,

                'origin_type' =>
                    'scoped_override',
            ]
        );

    if (
        $inherited['state'] !== 'answered'
        || $inherited['inherited'] !== true
        || $inherited['direct'] !== false
        || $inherited['baseline'] !== false
        || $inherited['imported'] !== false
    ) {
        $issues[] =
            'Current-answer inherited Area contract mismatch.';
    }

    $imported =
        llama_place_report_current_answer_envelope(
            $field,
            true,
            true,
            $siteTarget,
            [
                'scope' =>
                    'site',

                'source' =>
                    'campsite_record',

                'id' =>
                    2,

                'origin_type' =>
                    'campsite_baseline',

                'imported' =>
                    true,

                'provider' =>
                    'RIDB',

                'external_id' =>
                    'test',
            ]
        );

    if (
        $imported['state'] !== 'answered'
        || $imported['inherited'] !== false
        || $imported['direct'] !== false
        || $imported['baseline'] !== true
        || $imported['imported'] !== true
        || (
            (string) (
                $imported['origin']['provider']
                ?? ''
            )
            !== 'RIDB'
        )
    ) {
        $issues[] =
            'Current-answer imported baseline contract mismatch.';
    }

    // A group shelter can have a legitimate imported capacity that does
    // not match a preset select option. Exercise the actual canonical read
    // and submission adapters, not a synthetic permissive field.
    $capacityField = llama_place_report_fields()['max_people'] ?? null;
    if (!is_array($capacityField)) {
        $issues[] = 'Site maximum-people field is missing.';
    } else {
        $baseline = llama_place_report_campsite_imported_form_values([
            'site_code' => 'GS1',
            'raw_site_type' => 'GROUP SHELTER ELECTRIC',
            'max_people' => 60,
        ]);
        foreach ([$baseline['max_people'] ?? '', '63', '125'] as $capacity) {
            try {
                $answer = llama_place_report_current_answer_envelope(
                    $capacityField, true, $capacity, $siteTarget,
                    ['scope'=>'site','source'=>'campsite_record','id'=>2,
                        'origin_type'=>'campsite_baseline','imported'=>true]
                );
                $submission = llama_place_report_parse_answer($capacityField, $capacity);
                if ($answer['state'] !== 'answered' || $answer['value'] !== (int) $capacity
                    || $submission['value'] !== (int) $capacity) {
                    $issues[] = 'Group Site capacity was not preserved: ' . $capacity;
                }
            } catch (InvalidArgumentException $exception) {
                $issues[] = 'Valid group Site capacity rejected: ' . $capacity;
            }
        }
        foreach (['0', '-1', '63.5', 'not a number', '100001'] as $invalidCapacity) {
            try {
                llama_place_report_parse_answer($capacityField, $invalidCapacity);
                $issues[] = 'Invalid Site capacity was accepted: ' . $invalidCapacity;
            } catch (InvalidArgumentException) {
                // Expected: capacity is a bounded positive whole number.
            }
        }
    }

    // Newhalem Creek regression: the Site size/capacity choice is distinct
    // from maximum people. Official source casing must not break a Site read.
    $sizeField = llama_place_report_fields()['capacity_size_rating'] ?? null;
    if (!is_array($sizeField)) {
        $issues[] = 'Site size/capacity field missing.';
    } else {
        foreach (['group'=>'Group','GROUP'=>'Group','Group Campsite'=>'Group',
            'group_site'=>'Group','single'=>'Single','DOUBLE'=>'Double','triple'=>'Triple'] as $raw=>$expected) {
            $site = ['site_code'=>'A','site_type'=>'group_site','features'=>[
                ['feature_key'=>'capacity_size_rating','feature_value'=>$raw],
            ]];
            $baseline = llama_place_report_campsite_imported_form_values($site);
            $answer = llama_place_report_current_site_answer_envelope($sizeField,true,
                $baseline['capacity_size_rating'] ?? null,$siteTarget,
                ['scope'=>'site','source'=>'campsite_record','id'=>2,'origin_type'=>'campsite_baseline','imported'=>true]);
            $parsed = llama_place_report_parse_answer($sizeField,$raw);
            if ($answer['value'] !== $expected || !$answer['recorded'] || !$answer['imported']
                || $parsed['value'] !== $expected
                || !llama_place_report_values_equal($raw,$expected,$sizeField)) {
                $issues[] = 'Site size normalization failed: '.$raw;
            }
        }
        foreach (['large','group or double','60 people'] as $invalid) {
            // The public read fallback is tested without logging synthetic
            // failures: strict parser still rejects arbitrary choices.
            try {
                llama_place_report_parse_answer($sizeField,$invalid);
                $issues[] = 'Invalid Site size accepted: '.$invalid;
            } catch (InvalidArgumentException $exception) {
                // Expected.
            }
        }
        $invalidField = ['key'=>'capacity_size_rating','label'=>'Site size / capacity type','type'=>'select',
            'options'=>['Group'=>'Group'],'allow_unknown'=>true];
        $failed = llama_place_report_current_site_answer_envelope($invalidField,true,'unrecognized capacity',$siteTarget);
        $remaining = llama_place_report_current_site_answer_envelope($sizeField,true,'Group',$siteTarget);
        if ($failed['recorded'] || $failed['state'] !== 'unanswered' || $failed['value'] !== null
            || $remaining['value'] !== 'Group' || !$remaining['recorded']) {
            $issues[] = 'Invalid stored Site answer prevents independent valid answers.';
        }
    }

    // Imported Site rating is a categorical choice, not a numeric rating.
    foreach (['site_rating','condition_rating','location_rating'] as $key) {
        $field=llama_place_report_fields()[$key]??null;
        if (!is_array($field)) { $issues[]='Missing Site classification field: '.$key; continue; }
        foreach (['STANDARD'=>'Standard',' prime '=>'Prime','n/a'=>'N/A','Not applicable'=>'N/A'] as $raw=>$expected) {
            try {
                $answer=llama_place_report_current_site_answer_envelope($field,true,$raw,$siteTarget);
                $parsed=llama_place_report_parse_answer($field,$raw);
                if ($answer['value']!==$expected || !$answer['recorded'] || $parsed['value']!==$expected
                    || llama_place_report_answer_form_value($field,$raw)!==$expected
                    || !llama_place_report_values_equal($raw,$expected,$field))
                    $issues[]='Site classification normalization failed: '.$key.' '.$raw;
            } catch (InvalidArgumentException $e) { $issues[]='Known Site classification rejected: '.$key.' '.$raw; }
        }
        foreach (['4.5','unrecognized grade'] as $invalid) {
            try {
                llama_place_report_parse_answer($field,$invalid);
                $issues[]='Unsupported Site classification accepted: '.$key;
            } catch (InvalidArgumentException $e) { /* Still invalid. */ }
        }
    }

    $projectionAnswers = [
        'unknown_field' =>
            $unknown,

        'inherited_field' =>
            $inherited,

        'baseline_field' =>
            $imported,

        'unanswered_field' =>
            $unanswered,
    ];

    $effectiveProjection =
        llama_place_report_current_answer_values(
            $projectionAnswers,
            'effective'
        );

    if (
        !array_key_exists(
            'unknown_field',
            $effectiveProjection
        )
        || $effectiveProjection['unknown_field']
            !== llama_place_report_unknown_token()
        || array_key_exists(
            'unanswered_field',
            $effectiveProjection
        )
    ) {
        $issues[] =
            'Current-answer effective projection contract mismatch.';
    }

    $inheritedProjection =
        llama_place_report_current_answer_values(
            $projectionAnswers,
            'inherited'
        );

    if (
        array_keys($inheritedProjection)
        !== ['inherited_field']
    ) {
        $issues[] =
            'Current-answer inherited projection contract mismatch.';
    }

    $localProjection =
        llama_place_report_current_answer_values(
            $projectionAnswers,
            'local'
        );

    if (
        !array_key_exists(
            'unknown_field',
            $localProjection
        )
        || !array_key_exists(
            'baseline_field',
            $localProjection
        )
        || array_key_exists(
            'inherited_field',
            $localProjection
        )
    ) {
        $issues[] =
            'Current-answer local projection contract mismatch.';
    }

    $baselineProjection =
        llama_place_report_current_answer_values(
            $projectionAnswers,
            'baseline'
        );

    if (
        array_keys($baselineProjection)
        !== ['baseline_field']
    ) {
        $issues[] =
            'Current-answer baseline projection contract mismatch.';
    }

    return $issues;
}
