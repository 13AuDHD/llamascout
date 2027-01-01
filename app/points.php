<?php

declare(strict_types=1);

require_once __DIR__ . '/place-report.php';

/* Contribution scoring: one point per approved applicable question. */


/* =========================================================
   POLICY
   ========================================================= */

function llama_points_policy(
    PDO $db,
    string $key,
    int $default = 0
): int {
    try {
        $stmt =
            $db->prepare(
                'SELECT points_value
                 FROM points_policy
                 WHERE policy_key = ?
                 LIMIT 1'
            );

        $stmt->execute([
            $key,
        ]);

        $value =
            $stmt->fetchColumn();

        return $value === false
            ? $default
            : (int) $value;
    } catch (Throwable) {
        return $default;
    }
}


function llama_points_policy_required(
    PDO $db,
    string $key
): int {
    $stmt =
        $db->prepare(
            'SELECT points_value
             FROM points_policy
             WHERE policy_key = ?
             LIMIT 1'
        );

    $stmt->execute([
        $key,
    ]);

    $value =
        $stmt->fetchColumn();

    if ($value === false) {
        throw new RuntimeException(
            'Points policy setting "'
            . $key
            . '" is not configured.'
        );
    }

    return
        max(
            0,
            (int) $value
        );
}


function llama_points_multiplier_percent(
    PDO $db
): int {
    return
        llama_points_policy_required(
            $db,
            'points_global_multiplier'
        );
}


function llama_points_apply_multiplier(
    int $points,
    int $multiplierPercent
): int {
    return
        max(
            0,
            (int) round(
                max(
                    0,
                    $points
                )
                * (
                    max(
                        0,
                        $multiplierPercent
                    )
                    / 100
                )
            )
        );
}


/* =========================================================
   LEDGER
   ========================================================= */

function llama_points_total(
    PDO $db,
    int $userId
): int {
    try {
        $stmt =
            $db->prepare(
                'SELECT COALESCE(SUM(points), 0)
                 FROM points_ledger
                 WHERE user_id = ?'
            );

        $stmt->execute([
            $userId,
        ]);

        return
            (int) $stmt->fetchColumn();
    } catch (Throwable) {
        $stmt =
            $db->prepare(
                'SELECT COALESCE(SUM(points_awarded), 0)
                 FROM place_contributions
                 WHERE user_id = ?
                   AND status = "approved"'
            );

        $stmt->execute([
            $userId,
        ]);

        return
            (int) $stmt->fetchColumn();
    }
}


function llama_points_record(
    PDO $db,
    int $userId,
    int $points,
    string $sourceType,
    ?int $sourceId,
    string $reason,
    ?int $awardedBy = null,
    ?int $contributionId = null
): int {
    if ($points === 0) {
        return 0;
    }

    if ($contributionId) {
        $exists =
            $db->prepare(
                'SELECT id
                 FROM points_ledger
                 WHERE contribution_id = ?
                 LIMIT 1'
            );

        $exists->execute([
            $contributionId,
        ]);

        $existingId =
            (int) (
                $exists->fetchColumn()
                ?: 0
            );

        if ($existingId > 0) {
            return $existingId;
        }
    }

    $stmt =
        $db->prepare(
            'INSERT INTO points_ledger (
                user_id,
                points,
                source_type,
                source_id,
                contribution_id,
                reason,
                awarded_by,
                created_at
             ) VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())'
        );

    $stmt->execute([
        $userId,
        $points,
        $sourceType,
        $sourceId,
        $contributionId,
        $reason,
        $awardedBy,
    ]);

    return
        (int) $db->lastInsertId();
}


/* =========================================================
   LEGACY SCHEMA HELPERS

   These remain available because other parts of Llama Scout
   may still reference them. They no longer determine point
   values.
   ========================================================= */

function llama_points_standalone_place_fields(): array
{
    return [
        'description' => [
            'label' =>
                'Description',
        ],

        'access_summary' => [
            'label' =>
                'Access Summary',
        ],

        'sensory_summary' => [
            'label' =>
                'Sensory Summary',
        ],

        'not_recommended_for' => [
            'label' =>
                'Not Recommended For',
        ],

        'seasonal_access_note' => [
            'label' =>
                'Seasonal Access Notes',
        ],

        'current_fire_restrictions_url' => [
            'label' =>
                'Current Fire Restrictions URL',
        ],
    ];
}


function llama_points_optional_new_place_fields(): array
{
    return [
        'connectivity_starlink_note' =>
            true,

        'scout_note_1' =>
            true,

        'scout_note_2' =>
            true,

        'scout_note_3' =>
            true,

        'contributor_notes' =>
            true,
    ];
}


function llama_points_new_place_categories(): array
{
    $categories =
        llama_place_report_category_definitions();

    $fields =
        llama_place_report_fields();

    foreach (
        $categories
        as $slug => &$category
    ) {
        $category['fields'] = [];

        foreach (
            $fields
            as $fieldKey => $field
        ) {
            if (
                in_array(
                    (string) $slug,
                    (array) (
                        $field['points_categories']
                        ?? []
                    ),
                    true
                )
            ) {
                $category['fields'][] =
                    (string) $fieldKey;
            }
        }
    }

    unset($category);

    return $categories;
}


function llama_points_place_update_categories(): array
{
    $categories =
        llama_points_new_place_categories();

    foreach (
        $categories
        as $slug => &$category
    ) {
        $category['mode'] =
            'percentage';

        $category['policy_key'] =
            'place_update_'
            . (string) $slug;
    }

    unset($category);

    return $categories;
}


function llama_points_has_answer(
    array $data,
    string $key
): bool {
    return
        llama_place_report_is_answered_input(
            $data,
            $key
        );
}


/* =========================================================
   PLACE REPORT COMPLETION

   app/place-report.php remains the source of truth for:
   - applicability;
   - completion groups;
   - answered vs untouched;
   - Unknown answers;
   - minimum text lengths;
   - photo evidence.
   ========================================================= */

function llama_place_report_completion_summary(
    array $data,
    int $photoCount = 0
): array {
    return
        llama_place_report_question_completion_summary(
            $data,
            $photoCount
        );
}


/* Approved contribution scoring: one point per applicable direct question. */
function llama_points_scoring_items(array $input, ?array $allowed = null, ?string $scope = null): array
{
    $items = [];
    $allowedKeys = $allowed === null ? null : array_fill_keys($allowed, true);
    foreach (llama_place_report_fields() as $key => $field) {
        $storage = (string) ($field['storage'] ?? '');
        if (($allowedKeys !== null && !isset($allowedKeys[$key]))
            || ($scope !== null && !in_array($scope, (array) ($field['report_scopes'] ?? []), true))
            || $storage === '' || str_starts_with($storage, 'computed.')
            || !empty($field['derived']) || !empty($field['location_field']) || !empty($field['pricing_managed'])
            || !empty($field['hide_public']) || in_array($key, ['campsite_count', 'contributor_notes'], true)
            || !llama_place_report_question_applicable($input, $key)) {
            continue;
        }
        $compound = trim((string) ($field['approved_compound_question'] ?? ''));
        $itemKey = $compound !== '' ? 'compound:' . $compound : 'field:' . $key;
        if (!isset($items[$itemKey])) {
            $items[$itemKey] = ['key' => $itemKey, 'label' => (string) (($field['approved_compound_question_label'] ?? '') ?: $field['label']), 'fields' => [], 'answered' => false];
        }
        $items[$itemKey]['fields'][] = $key;
        if (llama_place_report_question_answered($input, $key)) {
            $items[$itemKey]['answered'] = true;
        }
    }
    return array_values($items);
}

function llama_points_value_present(mixed $value): bool
{
    if (is_array($value)) return count(array_filter($value, 'llama_points_value_present')) > 0;
    return is_bool($value) || (is_scalar($value) && !in_array(trim((string) $value), ['', 'unknown', '__LLAMA_UNKNOWN__', '__LLAMA_UNANSWERED__'], true));
}

function llama_points_count_answered(array $items): int
{
    return count(array_filter($items, static fn(array $item): bool => !empty($item['answered'])));
}

function llama_points_estimate_new_place(PDO $db, array $data, int $photoCount, bool $placeOnly = false): array
{
    $completion = llama_new_place_completion_summary($data, $photoCount, $placeOnly);
    $items = llama_points_scoring_items($data, $placeOnly ? array_keys(llama_new_place_completion_fields()) : null);
    $points = llama_points_count_answered($items);
    return [
        'completion_percent' => (int) ($completion['percent'] ?? 0),
        'completion_answered' => (int) ($completion['answered'] ?? 0),
        'completion_total' => (int) ($completion['total'] ?? 0),
        'completion_missing' => array_values((array) ($completion['missing'] ?? [])),
        'base_points' => $points, 'estimated_points' => $points,
        'base_max_points' => count($items), 'max_points' => count($items),
        'answered_item_keys' => array_column(array_filter($items, static fn(array $item): bool => $item['answered']), 'key'),
        'minimum_ready' => !empty($completion['minimum_met']),
        'missing_minimum' => array_values((array) ($completion['missing_minimum'] ?? [])),
        'categories_started' => 0, 'category_count' => 0, 'categories' => [], 'standalone_fields' => [],
    ];
}

function llama_points_field_storage_path(array $field): string
{
    return trim((string) ($field['storage'] ?? ''));
}

function llama_points_completion_storage_lookup(array $finalInput): array
{
    $lookup = [];
    $fields = llama_place_report_fields();
    foreach (llama_points_scoring_items($finalInput) as $item) {
        foreach ($item['fields'] as $key) {
            $storage = llama_points_field_storage_path($fields[$key]);
            if ($storage !== '' && llama_place_report_question_answered($finalInput, $key)) {
                $lookup[$storage] = $item['key'];
            }
        }
    }
    return $lookup;
}

function llama_points_changed_completion_items(array $finalInput, array $proposedChanges, int $photoCount = 0): array
{
    $lookup = llama_points_completion_storage_lookup($finalInput);
    $changed = [];
    foreach ($proposedChanges as $storage => $value) {
        if (isset($lookup[$storage]) && llama_points_value_present($value)) $changed[$lookup[$storage]] = true;
    }
    return array_keys($changed);
}

function llama_points_estimate_place_update(PDO $db, array $finalInput, array $proposedChanges, int $photoCount = 0): array
{
    $items = llama_points_scoring_items($finalInput);
    $changed = llama_points_changed_completion_items($finalInput, $proposedChanges);
    $points = count($changed);
    $total = count($items);
    return [
        'changed_items' => $points, 'applicable_items' => $total,
        'changed_percent' => $total > 0 ? round(100 * $points / $total, 2) : 0,
        'base_points' => $points, 'estimated_points' => $points,
        'base_max_points' => $total, 'max_points' => $total, 'changed_item_keys' => $changed,
        'changed_fields' => count($proposedChanges), 'scored_changed_fields' => $points,
        'unscored_changed_fields' => max(0, count($proposedChanges) - $points),
        'categories_started' => 0, 'category_count' => 0, 'categories' => [], 'standalone_fields' => [],
    ];
}

function llama_points_scoped_completion_items(array $effectiveInput, string $scope): array
{
    if (!in_array($scope, ['area', 'site'], true)) throw new InvalidArgumentException('Scoped completion requires an Area or Site.');
    return llama_points_scoring_items($effectiveInput, null, $scope);
}

function llama_points_scoped_completion_summary(array $effectiveInput, string $scope): array
{
    $items = llama_points_scoped_completion_items($effectiveInput, $scope);
    $answered = llama_points_count_answered($items);
    $total = count($items);
    return ['answered' => $answered, 'total' => $total,
        'percent' => $total > 0 ? (int) round(100 * $answered / $total) : 0,
        'missing' => array_values(array_filter($items, static fn(array $item): bool => !$item['answered']))];
}

function llama_points_estimate_scoped_update(PDO $db, array $effectiveInput, string $scope, array $changedFieldKeys): array
{
    $items = llama_points_scoped_completion_items($effectiveInput, $scope);
    $changedLookup = array_fill_keys(array_unique(array_map('strval', $changedFieldKeys)), true);
    $changed = [];
    $scoredFields = [];
    foreach ($items as $item) {
        foreach ($item['fields'] as $key) {
            if (isset($changedLookup[$key]) && llama_place_report_question_answered($effectiveInput, $key)) {
                $changed[$item['key']] = true;
                $scoredFields[$key] = true;
            }
        }
    }
    $points = count($changed);
    $total = count($items);
    $completion = llama_points_scoped_completion_summary($effectiveInput, $scope);
    return [
        'scope' => $scope, 'changed_items' => $points, 'applicable_items' => $total,
        'changed_percent' => $total > 0 ? round(100 * $points / $total, 2) : 0,
        'base_points' => $points, 'estimated_points' => $points,
        'base_max_points' => $total, 'max_points' => $total, 'changed_item_keys' => array_keys($changed),
        'changed_fields' => count($changedLookup), 'scored_changed_fields' => count($scoredFields),
        'unscored_changed_fields' => count($changedLookup) - count($scoredFields),
        'completion_answered' => $completion['answered'], 'completion_total' => $completion['total'],
        'completion_percent' => $completion['percent'], 'completion_missing' => $completion['missing'],
        'categories_started' => 0, 'category_count' => 0, 'categories' => [], 'standalone_fields' => [],
    ];
}
