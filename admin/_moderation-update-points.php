<?php
declare(strict_types=1);
$renderUpdatePoints = static function(array $estimate, bool $scoped = false): void {
?>
<link rel="stylesheet" href="https://llamascout.com/css/admin/features/moderation-points.css">
<section class="admin-moderation-detail admin-moderation-points" aria-labelledby="update-points-heading">
    <header class="admin-moderation-points-header">
        <div><p class="admin-moderation-eyebrow">Internal points</p><h2 id="update-points-heading">Update points</h2>
            <p>One point per applicable question with an approved changed answer. Inherited facts, blank and automatic values do not earn points.</p></div>
        <strong class="admin-moderation-points-total"><?= number_format((int) ($estimate['estimated_points'] ?? 0)) ?></strong>
    </header>
</section>
<?php
};



$scopedReview =
    is_array(
        $proposed[
            '__scoped_report__'
        ]
        ?? null
    )
        ? $proposed[
            '__scoped_report__'
        ]
        : null;


if ($scopedReview) {
    require_once dirname(__DIR__)
        . '/app/place-report/report-targets.php';

    require_once dirname(__DIR__)
        . '/app/place-report/scoped-answers.php';

    require_once dirname(__DIR__)
        . '/app/place-report/scoped-update-review.php';


    $scopedScope =
        trim(
            (string) (
                $scopedReview[
                    'scope'
                ]
                ?? ''
            )
        );

    $scopedSource =
        trim(
            (string) (
                $scopedReview[
                    'source'
                ]
                ?? ''
            )
        );

    $scopedTargetId =
        (int) (
            $scopedReview[
                'id'
            ]
            ?? 0
        );

    $scopedTargetLabel =
        trim(
            (string) (
                $scopedReview[
                    'target_label'
                ]
                ?? ''
            )
        );

    $scopedTargetType =
        $scopedScope === 'site'
            ? 'Site'
            : (
                $scopedScope === 'area'
                    ? 'Area'
                    : 'Scoped target'
            );

    $scopedAnswers =
        (array) (
            $scopedReview[
                'answers'
            ]
            ?? []
        );

    if (
        !$scopedAnswers
        && isset(
            $scopedReview[
                'field_key'
            ]
        )
    ) {
        $scopedAnswers = [
            (string) $scopedReview[
                'field_key'
            ] =>
                $scopedReview[
                    'value'
                ]
                ?? null,
        ];
    }


    $scopedOriginal =
        is_array(
            $original[
                '__scoped_report__'
            ]
            ?? null
        )
            ? $original[
                '__scoped_report__'
            ]
            : [];

    $scopedOriginalAnswers =
        (array) (
            $scopedOriginal[
                'answers'
            ]
            ?? []
        );

    if (
        !$scopedOriginalAnswers
        && isset(
            $scopedReview[
                'field_key'
            ]
        )
    ) {
        $legacyKey =
            (string) $scopedReview[
                'field_key'
            ];

        $scopedOriginalAnswers = [
            $legacyKey => [
                'recorded' =>
                    !empty(
                        $scopedOriginal[
                            'recorded'
                        ]
                    ),

                'value' =>
                    $scopedOriginal[
                        'value'
                    ]
                    ?? null,
            ],
        ];
    }


    $scopedFields =
        llama_place_report_fields();

    $scopedSections =
        llama_place_report_sections();

    $scopedUnknownToken =
        llama_place_report_unknown_token();

    $scopedInherited = [];


    try {
        $verifiedTarget =
            llama_report_verified_target(
                $db,
                (int) $item[
                    'place_id'
                ],
                $scopedScope,
                $scopedSource,
                $scopedTargetId
            );

        if ($scopedTargetLabel === '') {
            $scopedTargetLabel =
                (string) (
                    $verifiedTarget[
                        'label'
                    ]
                    ?? ''
                );
        }

        $placeValues =
            llama_place_update_shared_form_values(
                llama_place_update_current_values(
                    $db,
                    (int) $item[
                        'place_id'
                    ]
                ),
                llama_place_report_published_answer_state(
                    $db,
                    (int) $item[
                        'place_id'
                    ]
                )
            );

        foreach (
            $scopedFields
            as $fieldKey => $field
        ) {
            if (
                !in_array(
                    $scopedScope,
                    (array) (
                        $field[
                            'report_scopes'
                        ]
                        ?? []
                    ),
                    true
                )
            ) {
                continue;
            }

            if (
                array_key_exists(
                    $fieldKey,
                    $placeValues
                )
            ) {
                $scopedInherited[
                    $fieldKey
                ] = [
                    'value' =>
                        $placeValues[
                            $fieldKey
                        ],

                    'from' =>
                        'Place',
                ];
            }
        }


        if (
            $scopedScope === 'site'
            && !empty(
                $verifiedTarget[
                    'parent_area_id'
                ]
            )
        ) {
            $parentArea =
                llama_report_verified_target(
                    $db,
                    (int) $item[
                        'place_id'
                    ],
                    'area',
                    'map_feature',
                    (int) $verifiedTarget[
                        'parent_area_id'
                    ]
                );

            $parentAnswers =
                llama_scoped_report_load(
                    $db,
                    (int) $item[
                        'place_id'
                    ],
                    'area',
                    (int) $parentArea[
                        'id'
                    ],
                    'map_feature'
                );

            foreach (
                $parentAnswers
                as $fieldKey => $value
            ) {
                $scopedInherited[
                    $fieldKey
                ] = [
                    'value' =>
                        $value,

                    'from' =>
                        'Area: '
                        . (
                            (string) (
                                $parentArea[
                                    'label'
                                ]
                                ?? ''
                            )
                        ),
                ];
            }
        }
    } catch (Throwable $exception) {
        llama_log_caught_exception(
            $exception,
            'admin.moderate_update.scoped_preview',
            [
                'update_id' =>
                    (int) (
                        $updateId
                        ?? 0
                    ),

                'place_id' =>
                    (int) (
                        $item[
                            'place_id'
                        ]
                        ?? 0
                    ),

                'scope' =>
                    $scopedScope,

                'source' =>
                    $scopedSource,

                'target_id' =>
                    $scopedTargetId,
            ]
        );
    }


    $formatScopedValue =
        static function (
            array $field,
            mixed $value
        ) use (
            $scopedUnknownToken
        ): string {
            if ($value === $scopedUnknownToken) {
                return 'Unknown';
            }

            if (
                $value === null
                || $value === ''
            ) {
                return 'Not recorded';
            }

            $type =
                (string) (
                    $field[
                        'type'
                    ]
                    ?? ''
                );

            if (
                in_array(
                    $type,
                    [
                        'tri',
                        'checkbox',
                    ],
                    true
                )
            ) {
                return (
                    (string) $value === '1'
                    || $value === true
                    || $value === 1
                )
                    ? 'Yes'
                    : 'No';
            }

            if ($type === 'permission') {
                return match (
                    (string) $value
                ) {
                    '1' => 'Yes',
                    '2' => 'With Permit',
                    '3' => 'Conditional',
                    default => 'No',
                };
            }

            if ($type === 'rating') {
                return
                    (string) $value
                    . '/5';
            }

            if (
                in_array(
                    $type,
                    [
                        'select',
                        'radio',
                    ],
                    true
                )
            ) {
                $options =
                    (array) (
                        $field[
                            'options'
                        ]
                        ?? []
                    );

                return
                    (string) (
                        $options[
                            (string) $value
                        ]
                        ?? $value
                    );
            }

            if (
                $type === 'multiselect'
                || is_array($value)
            ) {
                $options =
                    (array) (
                        $field[
                            'options'
                        ]
                        ?? []
                    );

                $values =
                    is_array($value)
                        ? $value
                        : llama_place_report_multiselect_values(
                            $value
                        );

                $labels = [];

                foreach (
                    $values
                    as $selected
                ) {
                    $labels[] =
                        (string) (
                            $options[
                                (string) $selected
                            ]
                            ?? $selected
                        );
                }

                return $labels
                    ? implode(
                        ', ',
                        $labels
                    )
                    : 'Not recorded';
            }

            if (is_bool($value)) {
                return $value
                    ? 'Yes'
                    : 'No';
            }

            if (is_scalar($value)) {
                return
                    (string) $value;
            }

            return 'Recorded';
        };


    $groupedScopedChanges = [];

    foreach (
        $scopedAnswers
        as $fieldKey => $proposedValue
    ) {
        $fieldKey =
            (string) $fieldKey;

        $field =
            $scopedFields[
                $fieldKey
            ]
            ?? null;

        if (!is_array($field)) {
            $groupedScopedChanges[
                'other'
            ][
                'meta'
            ] =
                $scopedSections[
                    'other'
                ]
                ?? [
                    'label' =>
                        'Other',

                    'icon' =>
                        'edit',
                ];

            $groupedScopedChanges[
                'other'
            ][
                'changes'
            ][] = [
                'label' =>
                    $fieldKey,

                'before' =>
                    'Canonical field definition unavailable',

                'after' =>
                    is_scalar(
                        $proposedValue
                    )
                        ? (string) $proposedValue
                        : 'Recorded',

                'warning' =>
                    true,
            ];

            continue;
        }

        $section =
            (string) (
                $field[
                    'section'
                ]
                ?? 'other'
            );

        $groupedScopedChanges[
            $section
        ][
            'meta'
        ] =
            $scopedSections[
                $section
            ]
            ?? [
                'label' =>
                    (string) (
                        $field[
                            'group'
                        ]
                        ?? 'Other'
                    ),

                'icon' =>
                    'edit',
            ];

        $prior =
            $scopedOriginalAnswers[
                $fieldKey
            ]
            ?? [
                'recorded' =>
                    false,

                'value' =>
                    null,
            ];

        $priorRecorded =
            is_array($prior)
            && !empty(
                $prior[
                    'recorded'
                ]
            );

        if ($priorRecorded) {
            $beforeText =
                'Existing '
                . $scopedTargetType
                . ' override: '
                . $formatScopedValue(
                    $field,
                    $prior[
                        'value'
                    ]
                    ?? null
                );
        } elseif (
            isset(
                $scopedInherited[
                    $fieldKey
                ]
            )
        ) {
            $beforeText =
                'Inherited from '
                . (
                    (string) (
                        $scopedInherited[
                            $fieldKey
                        ][
                            'from'
                        ]
                        ?? 'parent'
                    )
                )
                . ': '
                . $formatScopedValue(
                    $field,
                    $scopedInherited[
                        $fieldKey
                    ][
                        'value'
                    ]
                    ?? null
                );
        } else {
            $beforeText =
                'No direct '
                . $scopedTargetType
                . ' answer or inherited value';
        }

        $groupedScopedChanges[
            $section
        ][
            'changes'
        ][] = [
            'label' =>
                (string) (
                    $field[
                        'label'
                    ]
                    ?? $fieldKey
                ),

            'before' =>
                $beforeText,

            'after' =>
                'Proposed '
                . $scopedTargetType
                . ' override: '
                . $formatScopedValue(
                    $field,
                    $proposedValue
                ),

            'warning' =>
                false,
        ];
    }

    ?>

    <section class="admin-update-changes">

        <header>
            <div>
                <p class="admin-update-eyebrow">
                    Scoped update
                </p>

                <h2>
                    <?= moderation_e(
                        $scopedTargetType
                        . ' changes'
                    ) ?>
                </h2>

                <p>
                    <strong>
                        Target:
                    </strong>

                    <?= moderation_e(
                        $scopedTargetLabel !== ''
                            ? $scopedTargetLabel
                            : (
                                $scopedTargetType
                                . ' #'
                                . $scopedTargetId
                            )
                    ) ?>
                </p>
            </div>

            <span class="admin-update-change-count">
                <?= count(
                    $scopedAnswers
                ) ?>
                question<?= count(
                    $scopedAnswers
                ) === 1
                    ? ''
                    : 's' ?>
            </span>
        </header>


        <?php foreach (
            $groupedScopedChanges
            as $group
        ): ?>

            <?php
            $meta =
                $group[
                    'meta'
                ]
                ?? [];

            $changes =
                $group[
                    'changes'
                ]
                ?? [];
            ?>

            <section class="admin-update-change-group">

                <h3>
                    <i aria-hidden="true">
                        <?= llama_icon(
                            (string) (
                                $meta[
                                    'icon'
                                ]
                                ?? 'edit'
                            )
                        ) ?>
                    </i>

                    <?= moderation_e(
                        $meta[
                            'label'
                        ]
                        ?? 'Other'
                    ) ?>
                </h3>

                <div class="admin-update-change-grid">

                    <?php foreach (
                        $changes
                        as $change
                    ): ?>

                        <article class="admin-update-change-card">

                            <h4>
                                <?= moderation_e(
                                    $change[
                                        'label'
                                    ]
                                    ?? ''
                                ) ?>
                            </h4>

                            <div class="admin-update-before-after">

                                <div class="is-before">
                                    <span>
                                        Current / inherited
                                    </span>

                                    <strong>
                                        <?= moderation_e(
                                            $change[
                                                'before'
                                            ]
                                            ?? ''
                                        ) ?>
                                    </strong>
                                </div>

                                <i aria-hidden="true">
                                    <?= llama_icon(
                                        'arrow-right'
                                    ) ?>
                                </i>

                                <div class="is-after">
                                    <span>
                                        Proposed
                                    </span>

                                    <strong>
                                        <?= moderation_e(
                                            $change[
                                                'after'
                                            ]
                                            ?? ''
                                        ) ?>
                                    </strong>
                                </div>

                            </div>

                            <?php if (
                                !empty(
                                    $change[
                                        'warning'
                                    ]
                                )
                            ): ?>

                                <p class="admin-moderation-notice">
                                    This answer no longer has a canonical field
                                    definition. Do not approve it until the
                                    question mapping is repaired.
                                </p>

                            <?php endif; ?>

                        </article>

                    <?php endforeach; ?>

                </div>

            </section>

        <?php endforeach; ?>


        <p class="admin-moderation-notice">
            Approval writes these answers only to the selected
            <?= moderation_e(
                $scopedTargetType
            ) ?>.
            Parent Place and sibling Area/Site answers are not changed.
            Inherited facts can affect applicability and completion, but only
            direct answers in this contribution earn scoped update points.
        </p>

    </section>

    <?php

    if (
        isset(
            $updatePointEstimate
        )
        && is_array(
            $updatePointEstimate
        )
    ) {
        $renderUpdatePoints(
            $updatePointEstimate,
            true
        );
    }


    /*
     * The canonical scoped review is rendered above. Prevent the legacy raw
     * field-key list below moderate-update.php from rendering a second copy.
     */
    $proposed[
        '__scoped_report__'
    ] =
        null;

    return;
}


if (
    !isset(
        $updatePointEstimate
    )
    || !is_array(
        $updatePointEstimate
    )
) {
    return;
}


$renderUpdatePoints(
    $updatePointEstimate,
    false
);
