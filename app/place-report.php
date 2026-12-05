<?php

declare(strict_types=1);

/*
 * LLAMA SCOUT PLACE REPORT
 * SINGLE SOURCE OF TRUTH
 *
 * Public loader. The implementation is split into focused files under
 * /app/place-report/ so field work no longer requires editing one 155 KB file.
 */

require_once __DIR__ . '/place-report/core.php';
require_once __DIR__ . '/place-report/definitions.php';
require_once __DIR__ . '/place-report/fields-basic-location.php';
require_once __DIR__ . '/place-report/fields-site.php';
require_once __DIR__ . '/place-report/fields-experience.php';
require_once __DIR__ . '/place-report/fields-summaries.php';
require_once __DIR__ . '/place-report/applicability.php';
require_once __DIR__ . '/place-report/fields.php';
require_once __DIR__ . '/place-report/runtime.php';
require_once __DIR__ . '/place-report/flow-layout.php';
require_once __DIR__ . '/place-report/flow-scopes.php';
require_once __DIR__ . '/place-report/question-catalog.php';
require_once __DIR__ . '/place-report/answers.php';
require_once __DIR__ . '/place-report/persistence.php';
require_once __DIR__ . '/place-report/single-target-new-place.php';
require_once __DIR__ . '/place-report/current-answers.php';
require_once __DIR__ . '/place-report/current-answer-store.php';
require_once __DIR__ . '/place-report/immutable-history.php';
require_once __DIR__ . '/place-report/report-history-current.php';
require_once __DIR__ . '/place-report/rating-aggregation.php';
