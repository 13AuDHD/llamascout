<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/admin-users.php';
require_once dirname(__DIR__) . '/app/admin-system.php';
require_once dirname(__DIR__) . '/app/admin-maintenance-console.php';
require_once dirname(__DIR__) . '/app/printful-webhook-security.php';
require_once dirname(__DIR__) . '/app/admin-testing.php';
require_once dirname(__DIR__) . '/app/place-report/diagnostics.php';
require_once dirname(__DIR__) . '/app/branding.php';
require_once dirname(__DIR__) . '/app/header-pin-calendar.php';
require_once dirname(__DIR__) . '/app/contribution-presentation.php';
require_once __DIR__ . '/_dashboard.php';

$adminUser = moderation_require_admin();
$db = db();

$actorUserId = (int) ($adminUser['id'] ?? 0);

$actorIsOwner = admin_users_current_is_owner(
    $db,
    $actorUserId
);

$notice = '';
$error = '';
$headerPinSavedMonth = null;
$headerPinSaveComplete = false;
$fallbackPhotoPath = llama_site_setting($db, LLAMA_CONTRIBUTION_PHOTO_SETTING, '') ?? '';

function admin_system_local_input_to_utc(
    string $value
): string {
    $value = trim($value);

    if ($value === '') {
        return '';
    }

    $local = DateTimeImmutable::createFromFormat(
        'Y-m-d\TH:i',
        $value,
        new DateTimeZone(
            llama_viewer_timezone()
        )
    );

    if (!$local) {
        throw new InvalidArgumentException(
            'Choose a valid expected return date and time.'
        );
    }

    return $local
        ->setTimezone(
            new DateTimeZone('UTC')
        )
        ->format(
            'Y-m-d H:i:s'
        );
}

function admin_system_utc_to_local_input(
    ?string $value
): string {
    $value = trim((string) $value);

    if ($value === '') {
        return '';
    }

    try {
        return (
            new DateTimeImmutable(
                $value,
                new DateTimeZone('UTC')
            )
        )
            ->setTimezone(
                new DateTimeZone(
                    llama_viewer_timezone()
                )
            )
            ->format(
                'Y-m-d\TH:i'
            );
    } catch (Throwable) {
        return '';
    }
}

if (
    ($_SERVER['REQUEST_METHOD'] ?? '')
        === 'POST'
) {
    if (
        !moderation_verify_csrf(
            (string) (
                $_POST['csrf_token']
                ?? ''
            )
        )
    ) {
        $error =
            'Your session token expired. Reload and try again.';
    } else {
        try {
            $action = trim(
                (string) (
                    $_POST['action']
                    ?? 'maintenance'
                )
            );

            if ($action === 'save_contribution_photo') {
                try {
                    $path = trim((string) ($_POST['fallback_photo_path'] ?? ''));
                    if ($path !== '' && llama_contribution_photo_path($path) === null) {
                        throw new InvalidArgumentException('Enter a public image path beginning with /images/.');
                    }
        
                    $db->beginTransaction();
                    llama_set_site_setting($db, LLAMA_CONTRIBUTION_PHOTO_SETTING, $path);
                    admin_users_audit($db, $actorUserId, null, 'system.contribution_photo_updated',
                        'Updated the contribution fallback image.', ['before' => $fallbackPhotoPath, 'after' => $path]);
                    $db->commit();
        
                    $fallbackPhotoPath = $path;
                    $notice = 'Contribution fallback image saved.';
                } catch (Throwable $exception) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    $error = $exception->getMessage();
                }
            } elseif ($action === 'save_header_pin' || $action === 'remove_header_pin') {
                if (!$actorIsOwner) {
                    throw new RuntimeException('Only the Owner may change the public header pin.');
                }
                $currentPinState = llama_site_setting($db, LLAMA_HEADER_PIN_SETTING);
                $windows = llama_header_pin_decode($currentPinState);
                $submittedState = $_POST['header_pin_revision'] ?? null;
                if (!is_string($submittedState) || !hash_equals(hash('sha256', $currentPinState ?? ''), $submittedState)) {
                    throw new RuntimeException('The schedule changed. Check the current rows and try again.');
                }
                $index = filter_var($_POST['header_pin_index'] ?? null, FILTER_VALIDATE_INT);
                if ($index === false || $index < -1 || ($index !== -1 && !isset($windows[$index]))) {
                    throw new InvalidArgumentException('Choose an existing window or add a new one.');
                }
                if ($action === 'remove_header_pin') {
                    if ($index === -1) {
                        throw new InvalidArgumentException('Choose an existing window to remove.');
                    }
                    array_splice($windows, $index, 1);
                } else {
                    $pin = $_POST['header_pin'] ?? null;
                    $start = $_POST['header_pin_start'] ?? null;
                    $end = $_POST['header_pin_end'] ?? null;
                    if (!is_string($pin) || $pin === 'original' || !is_string($start) || !is_string($end)) {
                        throw new InvalidArgumentException('Choose a pin and valid dates.');
                    }
                    $window = llama_header_pin_selection(
                        $pin,
                        llama_header_pin_calendar_date_utc($start, false, $windows[$index]['start'] ?? ''),
                        llama_header_pin_calendar_date_utc($end, true, $windows[$index]['end'] ?? '')
                    );
                    if ($index === -1) {
                        $windows[] = $window;
                    } else {
                        $windows[$index] = $window;
                    }
                }
                $windows = llama_header_pin_normalize_windows($windows);
                llama_set_site_setting($db, LLAMA_HEADER_PIN_SETTING, json_encode(['windows' => $windows], JSON_THROW_ON_ERROR));
                $notice = $action === 'remove_header_pin' ? 'Header pin window removed.' : 'Header pin window saved.';
                $headerPinSaveComplete = true;
                if ($action === 'save_header_pin' && $window['start'] !== '') {
                    $headerPinSavedMonth = substr(llama_header_pin_as_local($window['start']), 0, 7);
                }
            } elseif ($action === 'prune_invalid_report_answers') {
                if (!$actorIsOwner) {
                    throw new RuntimeException('Only the Owner may remove obsolete current answers.');
                }
                $removed = llama_report_prune_invalid_current_answers($db);
                $notice = 'Removed ' . number_format($removed)
                    . ' obsolete current-answer rows. Approved answers and immutable report history were not changed.';
            } elseif ($action === 'run_maintenance_worker') {
                $run =
                    admin_maintenance_console_run_worker(
                        $db,
                        $actorUserId,
                        trim(
                            (string) (
                                $_POST['worker']
                                ?? ''
                            )
                        )
                    );

                $notice =
                    (string) (
                        $run['message']
                        ?? 'Maintenance worker completed.'
                    );

            } elseif ($action === 'cleanup_staging') {
                $cleanup =
                    admin_system_cleanup_staging(
                        $db,
                        $actorUserId
                    );

                $notice =
                    'Photo staging cleanup removed '
                    . number_format(
                        (int) (
                            $cleanup[
                                'deleted_files'
                            ]
                            ?? 0
                        )
                    )
                    . ' abandoned files ('
                    . admin_system_format_bytes(
                        (int) (
                            $cleanup[
                                'deleted_bytes'
                            ]
                            ?? 0
                        )
                    )
                    . ').';
            } elseif ($action === 'reset_test_account') {
                $targetUserId =
                    (int) (
                        $_POST['test_user_id']
                        ?? 0
                    );

                admin_testing_reset(
                    $db,
                    $actorUserId,
                    $targetUserId,
                    isset($_POST['wipe_stripe']),
                    isset($_POST['wipe_scout']),
                    isset($_POST['wipe_saved_places'])
                );

                $notice =
                    'Test account reset completed immediately.';
            } elseif ($action === 'service_issue') {
                admin_system_set_service_issue(
                    $db,
                    $actorUserId,
                    $_POST
                );

                $notice =
                    isset($_POST['enabled'])
                        ? 'Service issue banner enabled.'
                        : 'Service issue banner disabled.';
            } else {
                $maintenanceData =
                    $_POST;

                $maintenanceData['return_at'] =
                    admin_system_local_input_to_utc(
                        (string) (
                            $_POST['return_at']
                            ?? ''
                        )
                    );

                admin_system_set_maintenance(
                    $db,
                    $actorUserId,
                    $maintenanceData
                );

                $notice =
                    (
                        (string) (
                            $_POST['enabled']
                            ?? '0'
                        )
                    ) === '1'
                        ? 'Maintenance mode enabled.'
                        : 'Maintenance mode disabled.';
            }
        } catch (Throwable $exception) {
            $reference =
                llama_log_exception(
                    $exception,
                    'admin.system.'
                    . ($action ?? 'unknown')
                );

            $error =
                'The action failed. Error reference: '
                . $reference;
        }
    }
}

$state =
    llama_maintenance_state($db);

$serviceIssueEnabled =
    llama_site_setting_bool(
        $db,
        'service_issue_enabled',
        false
    );

$serviceIssueMessage =
    trim(
        (string)
        llama_site_setting(
            $db,
            'service_issue_message',
            'Llama Scout is experiencing intermittent service issues beyond our control. The llamas are negotiating a fix.'
        )
    );

if ($serviceIssueMessage === '') {
    $serviceIssueMessage =
        'Llama Scout is experiencing intermittent service issues beyond our control. The llamas are negotiating a fix.';
}

$startedByName = '';

if ((int) ($state['started_by'] ?? 0) > 0) {
    $starter =
        admin_users_get(
            $db,
            (int) $state['started_by']
        );

    if ($starter) {
        $startedByName =
            (string) (
                $starter['display_name']
                ?: $starter['username']
                ?: 'User #'
                    . $state['started_by']
            );
    }
}


function admin_system_worker_last_run(
    PDO $db,
    string $key
): ?string {
    try {
        $stmt = $db->prepare(
            'SELECT last_run_at
             FROM app_maintenance
             WHERE maintenance_key = ?
             LIMIT 1'
        );

        $stmt->execute([$key]);

        $value = $stmt->fetchColumn();

        return
            is_string($value)
            && trim($value) !== ''
                ? trim($value)
                : null;
    } catch (Throwable) {
        return null;
    }
}


function admin_system_setting_last_run(
    PDO $db,
    string $key
): ?string {
    try {
        $stmt = $db->prepare(
            'SELECT setting_value
             FROM site_settings
             WHERE setting_key = ?
             LIMIT 1'
        );

        $stmt->execute([$key]);

        $value = $stmt->fetchColumn();

        return
            is_string($value)
            && trim($value) !== ''
                ? trim($value)
                : null;
    } catch (Throwable) {
        return null;
    }
}


function admin_system_run_time_label(
    ?string $value
): string {
    $value = trim((string) $value);

    if ($value === '') {
        return 'No run recorded yet';
    }

    return llama_format_viewer_datetime(
        $value,
        'M j, Y, g:i a T'
    );
}


$maintenanceWorkers =
    admin_maintenance_console_statuses(
        $db
    );

$lastErrorCleanup =
    admin_system_setting_last_run(
        $db,
        'error_log_last_cleanup_at'
    );

$health =
    admin_system_health($db);

/*
 * Provider-specific integration checks join the same synchronous
 * System Health card collection. No separate endpoint or JavaScript
 * renderer is used.
 */
$health['cards'][] =
    llama_printful_system_health_card();

$health['summary'] = [
    'good' => 0,
    'attention' => 0,
    'down' => 0,
];

foreach ($health['cards'] as $healthCard) {
    $healthStatus =
        (string) (
            $healthCard['status']
            ?? 'attention'
        );

    if (
        !array_key_exists(
            $healthStatus,
            $health['summary']
        )
    ) {
        $healthStatus =
            'attention';
    }

    $health['summary'][$healthStatus]++;
}

unset(
    $healthCard,
    $healthStatus
);

$answerIntegrity = null;
$answerIntegrityError = '';
if (isset($_GET['audit_answers']) || ($_POST['action'] ?? '') === 'prune_invalid_report_answers') {
    try {
        $answerIntegrity = llama_report_current_answer_integrity($db);
    } catch (Throwable $exception) {
        llama_log_caught_exception($exception, 'admin.system.report_answer_integrity');
        $answerIntegrityError = 'The current-answer audit could not be completed. Check the application error log.';
    }
}

$questionInventory = isset($_GET['question_inventory'])
    ? llama_place_report_fields()
    : null;
$approvedQuestionGroups = $questionInventory !== null
    ? llama_place_report_approved_question_groups()
    : [];
$approvedQuestionLookup = $questionInventory !== null
    ? llama_place_report_approved_question_lookup()
    : [];

$testAccounts =
    admin_testing_accounts($db);

$stripeTestMode =
    admin_testing_is_stripe_test_mode();

$maintenanceHistory =
    admin_system_maintenance_history(
        $db,
        8
    );

$stats =
    admin_dashboard_stats($db);

$adminNavCounts = [
    'new_places' =>
        $stats['new_places'],
    'updates' =>
        $stats['updates'],
    'reports' =>
        $stats['reports'],
    'orders' =>
        $stats['orders'],
    'scout_reviews' =>
        $stats['scout_reviews'],
];

$adminPageTitle = 'System';
$adminPageEyebrow = 'Configuration';
$adminActiveNav = 'system';

$adminUsesSplitCss = true;

$adminPageStyles = [
    'system.css',
];

$adminFeatureStyles = [
    'testing.css',
    'maintenance-console.css',
];

$headerPinState = llama_site_setting($db, LLAMA_HEADER_PIN_SETTING);
$headerPinWindows = llama_header_pin_decode($headerPinState);
$headerPinRevision = hash('sha256', $headerPinState ?? '');
$headerPinOptions = llama_header_pin_options();
$headerPinMonth = llama_header_pin_calendar_month($headerPinSavedMonth ?? (is_string($_GET['pin_month'] ?? null) ? $_GET['pin_month'] : ''));
$headerPinMonthValue = $headerPinMonth->format('Y-m');
$headerPinToday = (new DateTimeImmutable('now', new DateTimeZone(LLAMA_HEADER_PIN_TIMEZONE)))->format('Y-m-d');
$headerPinWeeks = llama_header_pin_calendar_weeks($headerPinMonth, $headerPinWindows);
$headerPinCanAdd = count($headerPinWindows) < LLAMA_HEADER_PIN_MAX_WINDOWS;
$headerPinSelectedIndex = $headerPinSaveComplete ? -1 : filter_var($_GET['pin_window'] ?? -1, FILTER_VALIDATE_INT);
if ($headerPinSelectedIndex === false || $headerPinSelectedIndex < 0 || !isset($headerPinWindows[$headerPinSelectedIndex])) {
    $headerPinSelectedIndex = -1;
}
$headerPinEditor = $headerPinSelectedIndex === -1
    ? ['pin' => '', 'start' => '', 'end' => '']
    : $headerPinWindows[$headerPinSelectedIndex];

require __DIR__ . '/_header.php';
?>

<?php if ($notice !== ''): ?>
<div class="admin-user-notice is-success">
    <?= moderation_e($notice) ?>
</div>
<?php endif; ?>

<?php if ($error !== ''): ?>
<div class="admin-user-notice is-error">
    <?= moderation_e($error) ?>
</div>
<?php endif; ?>


<section
    class="admin-system-status <?= !empty($state['enabled'])
        ? 'is-maintenance'
        : 'is-live' ?>"
>
    <div>
        <span
            class="admin-system-status-dot"
            aria-hidden="true"
        ></span>

        <div>
            <p>Site Status</p>

            <h2>
                <?= !empty($state['enabled'])
                    ? 'Maintenance Mode'
                    : 'Live' ?>
            </h2>
        </div>
    </div>

    <span>
        <?= !empty($state['enabled'])
            ? 'Public access is currently restricted according to the selected scopes.'
            : 'The public site is operating normally.' ?>
    </span>
</section>


<section class="admin-panel admin-system-health-panel">

<header class="admin-panel-header">
    <div>
        <p>Quick glance</p>
        <h2>System Health</h2>
    </div>

    <div
        class="admin-health-summary"
        aria-label="System health summary"
    >
        <span class="is-good">
            <i aria-hidden="true"></i>

            <?= number_format(
                (int) $health['summary']['good']
            ) ?>

            Healthy
        </span>

        <span class="is-attention">
            <i aria-hidden="true"></i>

            <?= number_format(
                (int) $health['summary']['attention']
            ) ?>

            Need attention
        </span>

        <span class="is-down">
            <i aria-hidden="true"></i>

            <?= number_format(
                (int) $health['summary']['down']
            ) ?>

            Problem
        </span>
    </div>
</header>

<div class="admin-health-grid">

<?php foreach (
    $health['cards']
    as $card
): ?>

<article
    class="admin-health-card is-<?= moderation_e(
        (string) $card['status']
    ) ?>"
>
    <span
        class="admin-health-light"
        aria-hidden="true"
    ></span>

    <div class="admin-health-card-icon">
        <i aria-hidden="true">
            <?= llama_icon((string) $card['icon']) ?>
        </i>
    </div>

    <div class="admin-health-card-copy">
        <span>
            <?= moderation_e(
                (string) $card['label']
            ) ?>
        </span>

        <strong>
            <?= moderation_e(
                (string) $card['value']
            ) ?>
        </strong>

        <small>
            <?= moderation_e(
                (string) $card['detail']
            ) ?>
        </small>
    </div>

    <span class="admin-health-status-text">
        <?= $card['status'] === 'good'
            ? 'Healthy'
            : (
                $card['status']
                    === 'attention'
                    ? 'Needs attention'
                    : 'Problem'
            ) ?>
    </span>
</article>

<?php endforeach; ?>

</div>

</section>


<section class="admin-panel" id="public-header-pin">
    <header class="admin-panel-header">
        <div><p>Branding</p><h2>Public Header Pin</h2></div>
        <span>Showing: <?= moderation_e($headerPinOptions[llama_active_header_pin($headerPinState)]) ?></span>
    </header>
    <div class="admin-panel-body admin-pin-calendar-body">
        <div class="admin-pin-calendar-toolbar">
            <a class="admin-button is-muted" href="?pin_month=<?= moderation_e($headerPinMonth->modify('-1 month')->format('Y-m')) ?>#public-header-pin" aria-label="Previous month">‹</a>
            <h3><?= moderation_e($headerPinMonth->format('F Y')) ?></h3>
            <a class="admin-button is-muted" href="?pin_month=<?= moderation_e($headerPinMonth->modify('+1 month')->format('Y-m')) ?>#public-header-pin" aria-label="Next month">›</a>
            <details class="admin-pin-calendar-jump">
                <summary class="admin-button is-muted">Jump to month</summary>
                <div class="admin-pin-calendar-jump-menu">
                    <div class="admin-pin-calendar-jump-year">
                        <a href="?pin_month=<?= moderation_e($headerPinMonth->modify('-1 year')->format('Y-m')) ?>#public-header-pin" aria-label="Previous year">‹</a>
                        <strong><?= moderation_e($headerPinMonth->format('Y')) ?></strong>
                        <a href="?pin_month=<?= moderation_e($headerPinMonth->modify('+1 year')->format('Y-m')) ?>#public-header-pin" aria-label="Next year">›</a>
                    </div>
                    <div class="admin-pin-calendar-jump-months">
                        <?php for ($monthNumber = 1; $monthNumber <= 12; $monthNumber++):
                            $jumpMonth = $headerPinMonth->setDate((int) $headerPinMonth->format('Y'), $monthNumber, 1);
                            $isCurrentMonth = $jumpMonth->format('Y-m') === $headerPinMonthValue;
                        ?>
                            <a href="?pin_month=<?= moderation_e($jumpMonth->format('Y-m')) ?>#public-header-pin"<?= $isCurrentMonth ? ' aria-current="date"' : '' ?>><?= moderation_e($jumpMonth->format('M')) ?></a>
                        <?php endfor; ?>
                    </div>
                </div>
            </details>
            <a class="admin-button is-muted" href="?pin_month=<?= moderation_e(substr($headerPinToday, 0, 7)) ?>#public-header-pin">Today</a>
        </div>
        <div class="admin-pin-calendar" aria-label="Header pin schedule for <?= moderation_e($headerPinMonth->format('F Y')) ?>">
            <div class="admin-pin-calendar-days admin-pin-calendar-weekdays">
                <?php foreach (['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as $weekday): ?>
                    <span><?= $weekday ?></span>
                <?php endforeach; ?>
            </div>
            <?php foreach ($headerPinWeeks as $week): ?>
                <div class="admin-pin-calendar-week">
                    <div class="admin-pin-calendar-days">
                        <?php foreach ($week['days'] as $day): ?>
                            <span class="<?= $day && $day->format('Y-m-d') === $headerPinToday ? 'is-today' : '' ?>"><?= $day ? $day->format('j') : '' ?></span>
                        <?php endforeach; ?>
                    </div>
                    <div class="admin-pin-calendar-events">
                        <?php foreach ($week['segments'] as $segment):
                            $index = $segment['index'];
                            $window = $headerPinWindows[$index];
                            $name = $headerPinOptions[$window['pin']];
                            $range = $name . ': ' . (llama_header_pin_as_local($window['start']) ?: 'No start limit') . ' to ' . (llama_header_pin_as_local($window['end']) ?: 'No end limit');
                            $position = 'grid-column:' . $segment['column'] . '/span ' . $segment['span'] . ';grid-row:' . $segment['row'];
                        ?>
                            <?php if ($actorIsOwner): ?>
                                <a class="admin-pin-calendar-event<?= $index === $headerPinSelectedIndex ? ' is-selected' : '' ?>"
                                    style="<?= moderation_e($position) ?>" title="<?= moderation_e($range) ?>"
                                    aria-label="<?= moderation_e($range . ', edit window') ?>"
                                    href="?pin_month=<?= moderation_e($headerPinMonthValue) ?>&amp;pin_window=<?= (int) $index ?>#header-pin-editor"><?= moderation_e($name) ?></a>
                            <?php else: ?>
                                <span class="admin-pin-calendar-event" style="<?= moderation_e($position) ?>" title="<?= moderation_e($range) ?>"><?= moderation_e($name) ?></span>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        <p class="admin-pin-calendar-meta"><?= count($headerPinWindows) ?> scheduled windows · Mountain time (Denver). Unscheduled dates use the original pin.</p>

        <?php if ($actorIsOwner): ?>
            <div id="header-pin-editor">
                <?php if ($headerPinSelectedIndex !== -1 && $headerPinCanAdd): ?>
                    <a class="admin-button is-muted" href="?pin_month=<?= moderation_e($headerPinMonthValue) ?>#header-pin-editor">Add another window</a>
                <?php endif; ?>
                <?php if ($headerPinSelectedIndex !== -1 || $headerPinCanAdd): ?>
                    <form class="admin-system-maintenance-form" method="post" action="?pin_month=<?= moderation_e($headerPinMonthValue) ?>&amp;pin_window=<?= (int) $headerPinSelectedIndex ?>#public-header-pin">
                        <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                        <input type="hidden" name="header_pin_index" value="<?= (int) $headerPinSelectedIndex ?>">
                        <input type="hidden" name="header_pin_revision" value="<?= moderation_e($headerPinRevision) ?>">
                        <fieldset class="admin-header-pin-window">
                            <legend><?= $headerPinSelectedIndex === -1 ? 'Add a pin window' : 'Edit ' . moderation_e($headerPinOptions[$headerPinEditor['pin']]) ?></legend>
                            <div class="admin-header-pin-choice">
                                <label>Pin
                                    <select id="header-pin-select" name="header_pin" required>
                                        <option value="">Choose a pin</option>
                                        <?php foreach ($headerPinOptions as $key => $label): ?>
                                            <?php if ($key === 'original') continue; ?>
                                            <option value="<?= moderation_e($key) ?>" data-preview-url="<?= moderation_e(llama_header_pin_asset_url($siteUrl, $key)) ?>" <?= $key === $headerPinEditor['pin'] ? 'selected' : '' ?>><?= moderation_e($label) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                                <div class="admin-header-pin-preview" aria-label="Selected pin preview">
                                    <img id="header-pin-preview-image" <?php if ($headerPinEditor['pin'] !== ''): ?>src="<?= moderation_e(llama_header_pin_asset_url($siteUrl, $headerPinEditor['pin'])) ?>" alt="<?= moderation_e($headerPinOptions[$headerPinEditor['pin']]) ?>"<?php else: ?>alt="" hidden<?php endif; ?> width="76" height="76">
                                    <span id="header-pin-preview-empty"<?= $headerPinEditor['pin'] !== '' ? ' hidden' : '' ?>>Preview</span>
                                </div>
                            </div>
                            <label>First day
                                <input type="date" name="header_pin_start" value="<?= moderation_e(llama_header_pin_calendar_date_value($headerPinEditor['start'])) ?>">
                            </label>
                            <label>Last day
                                <input type="date" name="header_pin_end" value="<?= moderation_e(llama_header_pin_calendar_date_value($headerPinEditor['end'], true)) ?>">
                            </label>
                            <div>
                                <button class="admin-button" type="submit" name="action" value="save_header_pin"><?= $headerPinSelectedIndex === -1 ? 'Add window' : 'Save window' ?></button>
                                <?php if ($headerPinSelectedIndex !== -1): ?>
                                    <button class="admin-button is-muted" type="submit" name="action" value="remove_header_pin" formnovalidate>Remove window</button>
                                <?php endif; ?>
                            </div>
                        </fieldset>
                    </form>
                <?php else: ?>
                    <p>Select a scheduled pin to edit it. All <?= LLAMA_HEADER_PIN_MAX_WINDOWS ?> windows are in use.</p>
                <?php endif; ?>
                <p>Pins switch at midnight Mountain time. The last day is included. Leave the first day blank for immediate activation or the last day blank for no end date.</p>
            </div>
        <?php else: ?>
            <p>Only the Owner can change the public header pin.</p>
        <?php endif; ?>
    </div>
</section>
<script>
(() => {
    const select = document.getElementById('header-pin-select');
    const image = document.getElementById('header-pin-preview-image');
    const empty = document.getElementById('header-pin-preview-empty');
    if (!select || !image || !empty) return;
    const update = () => {
        const option = select.selectedOptions[0];
        const url = option?.dataset.previewUrl || '';
        if (url) {
            image.src = url;
            image.alt = option.textContent.trim();
        } else {
            image.removeAttribute('src');
            image.alt = '';
        }
        image.hidden = !url;
        empty.hidden = !!url;
    };
    select.addEventListener('change', update);
    update();
})();
</script>

<section class="admin-panel" id="contribution-fallback-photo">
    <header class="admin-panel-header">
        <div>
            <p>Contributions</p>
            <h2>Fallback photo</h2>
        </div>
    </header>
    <form method="post" action="#contribution-fallback-photo" class="admin-user-action-box">
        <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
        <input type="hidden" name="action" value="save_contribution_photo">
        <label for="fallback-photo-path">Public image path</label>
        <input id="fallback-photo-path" name="fallback_photo_path" type="text"
            value="<?= moderation_e($fallbackPhotoPath) ?>"
            placeholder="/images/demo/llama-scout-headquarters-hero.jpeg">
        <p>Leave blank to use the Llama Scout Headquarters illustration.</p>
        <button class="admin-button" type="submit">Save fallback photo</button>
    </form>
</section>

<section class="admin-panel admin-system-maintenance-panel">

<header class="admin-panel-header">
    <div>
        <p>Operations</p>
        <h2>Maintenance Mode</h2>
    </div>

    <?php if (!$actorIsOwner): ?>
        <span>
            Owner access required to change
        </span>
    <?php endif; ?>
</header>

<form
    class="admin-system-maintenance-form"
    method="post"
>

<input
    type="hidden"
    name="csrf_token"
    value="<?= moderation_e(
        moderation_csrf_token()
    ) ?>"
>

<input
    type="hidden"
    name="action"
    value="maintenance"
>

<div class="admin-system-maintenance-toggle">

    <div>
        <strong>
            <?= !empty($state['enabled'])
                ? 'Maintenance mode is ON'
                : 'Maintenance mode is OFF' ?>
        </strong>

        <span>
            Admin access always remains available.
            Owners and administrators can bypass
            maintenance on other Llama Scout surfaces
            while signed in.
        </span>
    </div>

    <select
        name="enabled"
        <?= !$actorIsOwner
            ? 'disabled'
            : '' ?>
    >
        <option
            value="0"
            <?= empty($state['enabled'])
                ? 'selected'
                : '' ?>
        >
            Site Live
        </option>

        <option
            value="1"
            <?= !empty($state['enabled'])
                ? 'selected'
                : '' ?>
        >
            Maintenance Mode
        </option>
    </select>

</div>


<label>
    <span>Maintenance message</span>

    <textarea
        name="message"
        rows="4"
        maxlength="500"
        <?= !$actorIsOwner
            ? 'disabled'
            : '' ?>
    ><?= moderation_e(
        (string) (
            $state['message']
            ?? ''
        )
    ) ?></textarea>
</label>


<label>
    <span>Expected return</span>

    <input
        type="datetime-local"
        name="return_at"
        value="<?= moderation_e(
            admin_system_utc_to_local_input(
                (string) (
                    $state['return_at']
                    ?? ''
                )
            )
        ) ?>"
        <?= !$actorIsOwner
            ? 'disabled'
            : '' ?>
    >

    <small>
        Optional. Uses your profile timezone,
        <?= moderation_e(llama_viewer_timezone()) ?>.
        Leave blank if there is no reliable return time.
    </small>
</label>


<fieldset>
    <legend>
        Which surfaces should maintenance affect?
    </legend>

    <label class="admin-system-check">
        <input
            type="checkbox"
            name="public_enabled"
            value="1"
            <?= !empty($state['public_enabled'])
                ? 'checked'
                : '' ?>
            <?= !$actorIsOwner
                ? 'disabled'
                : '' ?>
        >

        <span>
            <strong>Public site</strong>

            <small>
                llamascout.com, Places, map, Guides,
                profiles, membership.
            </small>
        </span>
    </label>

    <label class="admin-system-check">
        <input
            type="checkbox"
            name="account_enabled"
            value="1"
            <?= !empty($state['account_enabled'])
                ? 'checked'
                : '' ?>
            <?= !$actorIsOwner
                ? 'disabled'
                : '' ?>
        >

        <span>
            <strong>Account site</strong>

            <small>
                account.llamascout.com.
            </small>
        </span>
    </label>

    <label class="admin-system-check">
        <input
            type="checkbox"
            name="api_enabled"
            value="1"
            <?= !empty($state['api_enabled'])
                ? 'checked'
                : '' ?>
            <?= !$actorIsOwner
                ? 'disabled'
                : '' ?>
        >

        <span>
            <strong>API</strong>

            <small>
                api.llamascout.com. Keep this off
                unless API traffic must also stop.
            </small>
        </span>
    </label>
</fieldset>


<?php if (!empty($state['enabled'])): ?>

<div class="admin-system-maintenance-meta">

    <span>
        <strong>Started</strong>

        <?= !empty($state['started_at'])
            ? moderation_e(
                llama_format_viewer_datetime(
                    (string) $state['started_at']
                )
            )
            : 'Unknown' ?>
    </span>

    <span>
        <strong>Started by</strong>

        <?= moderation_e(
            $startedByName !== ''
                ? $startedByName
                : 'Unknown'
        ) ?>
    </span>

</div>

<?php endif; ?>


<div class="admin-user-form-actions">

    <a
        class="admin-button is-muted"
        href="https://llamascout.com/maintenance.php?preview=1"
        target="_blank"
        rel="noopener"
    >
        <i aria-hidden="true">
            <?= llama_icon('eye') ?>
        </i>

        Preview maintenance page
    </a>

    <?php if ($actorIsOwner): ?>
        <button
            class="admin-button"
            type="submit"
        >
            Save system status
        </button>
    <?php endif; ?>

</div>

</form>

</section>


<section class="admin-panel admin-system-service-issue-panel">

<header class="admin-panel-header">
    <div>
        <p>Public status notice</p>
        <h2>Service Issue Banner</h2>
    </div>

    <?php if (!$actorIsOwner): ?>
        <span>
            Owner access required to change
        </span>
    <?php endif; ?>
</header>

<form
    class="admin-system-service-issue-form"
    method="post"
>

<input
    type="hidden"
    name="csrf_token"
    value="<?= moderation_e(
        moderation_csrf_token()
    ) ?>"
>

<input
    type="hidden"
    name="action"
    value="service_issue"
>

<div class="admin-system-service-issue-status">

    <div>
        <strong>
            <?= $serviceIssueEnabled
                ? 'Service issue banner is enabled'
                : 'Service issue banner is disabled' ?>
        </strong>
    </div>

    <label class="admin-system-toggle">
        <input
            type="checkbox"
            name="enabled"
            value="1"
            aria-label="Enable service issue banner"
            <?= $serviceIssueEnabled
                ? 'checked'
                : '' ?>
            <?= !$actorIsOwner
                ? 'disabled'
                : '' ?>
        >

        <span
            class="admin-system-toggle-track"
            aria-hidden="true"
        >
            <span></span>
        </span>

        <span class="admin-system-toggle-label">
            <?= $serviceIssueEnabled
                ? 'Enabled'
                : 'Disabled' ?>
        </span>
    </label>

</div>


<label class="admin-system-service-issue-message">
    <span>Public banner message</span>

    <textarea
        name="message"
        rows="6"
        maxlength="500"
        <?= !$actorIsOwner
            ? 'disabled'
            : '' ?>
    ><?= moderation_e(
        $serviceIssueMessage
    ) ?></textarea>
</label>


<div class="admin-user-form-actions">

    <?php if ($actorIsOwner): ?>
        <button
            class="admin-button"
            type="submit"
        >
            Save service issue status
        </button>
    <?php endif; ?>

</div>

</form>

</section>



<section class="admin-panel admin-system-testing-panel">

<header class="admin-panel-header">
    <div>
        <p>Owner tools</p>
        <h2>Testing</h2>
    </div>

    <?php if (!$actorIsOwner): ?>
        <span>Owner access required</span>
    <?php endif; ?>
</header>

<div class="admin-system-testing-body">

<div class="admin-system-testing-copy">
    <h3>Reset a reusable test account</h3>

    <p>
        Use this after a test run to put your reusable
        non-Admin account back into a clean state so the
        same real production workflows can be tested again.
        Published Places and contribution history are not
        deleted by this tool.
    </p>
</div>

<div
    class="admin-system-testing-mode <?= $stripeTestMode
        ? 'is-test'
        : 'is-live' ?>"
>
    <i aria-hidden="true">
        <?= llama_icon(
            $stripeTestMode
                ? 'flask'
                : 'alert-triangle'
        ) ?>
    </i>

    <span>
        <strong>
            Stripe:
            <?= $stripeTestMode
                ? 'TEST mode'
                : 'LIVE / unavailable' ?>
        </strong>

        <?= $stripeTestMode
            ? 'Stripe test subscriptions and customers may be removed by the reset tool.'
            : 'Stripe wipe is blocked. The reset tool will not destroy live Stripe billing.' ?>
    </span>
</div>

<?php if ($actorIsOwner): ?>

<form
    method="post"
    class="admin-system-testing-form"
    onsubmit="return confirm('Reset the selected test account now? The checked state will be removed immediately.');"
>

<input
    type="hidden"
    name="csrf_token"
    value="<?= moderation_e(
        moderation_csrf_token()
    ) ?>"
>

<input
    type="hidden"
    name="action"
    value="reset_test_account"
>

<label class="admin-system-testing-user">

    <span>Test username</span>

    <select
        name="test_user_id"
        required
    >
        <option value="">
            Choose a test account...
        </option>

        <?php foreach (
            $testAccounts
            as $testAccount
        ): ?>

        <option
            value="<?= (int) $testAccount['id'] ?>"
        >
            <?= moderation_e(
                (string) (
                    $testAccount['username']
                    ?: $testAccount['display_name']
                    ?: $testAccount['email']
                )
            ) ?>
            | User #<?= (int) $testAccount['id'] ?>

            <?php if (
                !empty(
                    $testAccount[
                        'scout_status'
                    ]
                )
            ): ?>
                | Scout:
                <?= moderation_e(
                    (string) $testAccount[
                        'scout_status'
                    ]
                ) ?>
            <?php endif; ?>
        </option>

        <?php endforeach; ?>
    </select>

</label>


<div class="admin-system-testing-options">

<label
    class="admin-system-check <?= !$stripeTestMode
        ? 'is-disabled'
        : '' ?>"
>
    <input
        type="checkbox"
        name="wipe_stripe"
        value="1"
        <?= !$stripeTestMode
            ? 'disabled'
            : '' ?>
    >

    <span>
        <strong>
            Wipe / disconnect Stripe payments
        </strong>

        <small>
            Cancels the linked Stripe test
            subscription, deletes the Stripe test
            customer, and clears local membership,
            billing, and grant state.
        </small>
    </span>
</label>


<label class="admin-system-check">
    <input
        type="checkbox"
        name="wipe_scout"
        value="1"
    >

    <span>
        <strong>
            Wipe Scout status earned
        </strong>

        <small>
            Removes Scout and Master Scout authority,
            onboarding, training, reactivation, rank
            history test state, and Scout complimentary
            membership. Published contribution history
            remains intact.
        </small>
    </span>
</label>


<label class="admin-system-check">
    <input
        type="checkbox"
        name="wipe_saved_places"
        value="1"
    >

    <span>
        <strong>
            Wipe Saved Places
        </strong>

        <small>
            Removes the selected account's saved
            Place state.
        </small>
    </span>
</label>

</div>


<div class="admin-system-testing-warning">
    <i aria-hidden="true">
        <?= llama_icon('bolt') ?>
    </i>

    <span>
        <strong>Immediate action</strong>

        Only the checked items are reset.
        There is no undo button.
    </span>
</div>


<div class="admin-user-form-actions">
    <button
        class="admin-button is-danger"
        type="submit"
    >
        <i aria-hidden="true">
            <?= llama_icon('arrow-back-up') ?>
        </i>

        Reset selected test state
    </button>
</div>

</form>

<?php endif; ?>

</div>

</section>


<section class="admin-panel" id="question-inventory">
<header class="admin-panel-header">
    <div>
        <p>Scout Report testing</p>
        <h2>Complete Question Inventory</h2>
    </div>
</header>
<div class="admin-system-operation-body">
    <p>
        One unfiltered questionnaire for reviewing names, groups, order, answer
        options and original ownership. Place type and parent answers do not
        remove questions during this review. Existing answer storage and
        permissions are not changed.
    </p>
    <p>
        <a class="admin-button" href="/system.php?question_inventory=1#question-inventory">
            Show every registered question and answer choice
        </a>
    </p>
    <?php if (is_array($questionInventory)): ?>
        <p>
            <strong><?= number_format(count($approvedQuestionLookup)) ?></strong>
            approved questions and
            <strong><?= number_format(count(array_diff_key($questionInventory, $approvedQuestionLookup))) ?></strong>
            additional registered definitions for review.
            The additional definitions are not automatically approved or
            published as live questions.
        </p>
        <?php foreach ($approvedQuestionGroups as $inventoryGroup => $inventoryDefinition): ?>
            <?php
                $inventoryKeys = (array) ($inventoryDefinition[1] ?? []);
                $inventoryLabel = (string) ($inventoryDefinition[0] ?? $inventoryGroup);
            ?>
            <details>
                <summary>
                    <strong><?= moderation_e($inventoryLabel) ?></strong>
                    (<?= number_format(count($inventoryKeys)) ?>)
                </summary>
                <?php foreach ($inventoryKeys as $inventoryKey): ?>
                    <?php $inventoryField = $questionInventory[$inventoryKey] ?? null; ?>
                    <details>
                        <summary>
                            <?= moderation_e((string) ($inventoryField['label'] ?? 'Missing field definition')) ?>
                            <code><?= moderation_e((string) $inventoryKey) ?></code>
                        </summary>
                        <?php if ($inventoryField === null): ?>
                            <p>Approved question has no registered definition.</p>
                        <?php else: ?>
                            <p>
                                Input: <?= moderation_e((string) ($inventoryField['type'] ?? '')) ?>;
                                original ownership:
                                <?= moderation_e(implode(', ', (array) ($inventoryField['report_scopes'] ?? []))) ?>
                            </p>
                            <?php $inventoryOptions = (array) ($inventoryField['options'] ?? []); ?>
                            <?php if ($inventoryOptions): ?>
                                <p>Available answers:</p>
                                <ul>
                                    <?php foreach ($inventoryOptions as $optionKey => $optionLabel): ?>
                                        <li>
                                            <?= moderation_e(is_array($optionLabel)
                                                ? json_encode($optionLabel, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                                                : (string) $optionLabel) ?>
                                            <code><?= moderation_e((string) $optionKey) ?></code>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php else: ?>
                                <p><?= !empty($inventoryField['allow_unknown'])
                                    ? 'Free entry or fixed answer scale; Unknown is supported.'
                                    : 'Free entry or fixed answer scale.' ?></p>
                            <?php endif; ?>
                        <?php endif; ?>
                    </details>
                <?php endforeach; ?>
            </details>
        <?php endforeach; ?>
        <?php $inventoryExtras = array_diff_key($questionInventory, $approvedQuestionLookup); ?>
        <details>
            <summary>
                <strong>Registered definitions not in the approved questionnaire</strong>
                (<?= number_format(count($inventoryExtras)) ?>)
            </summary>
            <p>
                These are review candidates only, not automatically restored
                questions. Choose which to add to the approved list and where.
            </p>
            <?php foreach ($inventoryExtras as $inventoryKey => $inventoryField): ?>
                <details>
                    <summary>
                        <?= moderation_e((string) ($inventoryField['label'] ?? $inventoryKey)) ?>
                        <code><?= moderation_e((string) $inventoryKey) ?></code>
                    </summary>
                    <p>
                        Input: <?= moderation_e((string) ($inventoryField['type'] ?? '')) ?>;
                        original ownership:
                        <?= moderation_e(implode(', ', (array) ($inventoryField['report_scopes'] ?? []))) ?>
                        <?= !empty($inventoryField['derived']) ? '; calculated/internal' : '' ?>
                    </p>
                    <?php foreach ((array) ($inventoryField['options'] ?? []) as $key => $label): ?>
                        <p>
                            <?= moderation_e(is_array($label)
                                ? json_encode($label, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                                : (string) $label) ?>
                            <code><?= moderation_e((string) $key) ?></code>
                        </p>
                    <?php endforeach; ?>
                </details>
            <?php endforeach; ?>
        </details>
        <details>
            <summary>Read-only official information</summary>
            <?php foreach (llama_place_report_approved_source_fields() as $inventoryKey => $sourceField): ?>
                <p>
                    <?= moderation_e((string) ($sourceField['label'] ?? $inventoryKey)) ?>
                    <code><?= moderation_e((string) $inventoryKey) ?></code>
                    (official source, read-only)
                </p>
            <?php endforeach; ?>
        </details>
    <?php endif; ?>
</div>
</section>

<section class="admin-panel" id="report-answer-audit">
<header class="admin-panel-header">
    <div>
        <p>Scout Report testing</p>
        <h2>Question and Answer Integrity</h2>
    </div>
</header>
<div class="admin-system-operation-body">
    <p>
        Check existing current answers against the one approved question list.
        This does not create or update Places. Only unsupported question keys,
        incorrect Place/Area/Site ownership, and invalid scoped location answers
        are flagged. Immutable Scout report history is not affected.
    </p>
    <p><a class="admin-button" href="/system.php?audit_answers=1#report-answer-audit">Run current-answer audit</a></p>

    <?php if ($answerIntegrityError !== ''): ?>
        <p><?= moderation_e($answerIntegrityError) ?></p>
    <?php elseif (is_array($answerIntegrity)): ?>
        <p>
            <strong><?= number_format((int) $answerIntegrity['count']) ?></strong>
            invalid current-answer rows across
            <?= number_format(count((array) $answerIntegrity['stores'])) ?>
            available answer stores.
        </p>
        <?php if (!$answerIntegrity['problems']): ?>
            <p>No unapproved or wrongly scoped current answers were found in the checked stores.</p>
        <?php else: ?>
            <div class="admin-table-scroll">
                <table class="admin-table">
                    <thead><tr>
                        <th>Storage</th><th>Question key</th><th>Scope</th><th>Rows</th><th>Problem</th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($answerIntegrity['problems'] as $problem): ?>
                        <tr>
                            <td><?= moderation_e($problem['table']) ?></td>
                            <td><?= moderation_e($problem['key']) ?></td>
                            <td><?= moderation_e($problem['scope']) ?></td>
                            <td><?= number_format((int) $problem['count']) ?></td>
                            <td><?= moderation_e($problem['reason']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($actorIsOwner): ?>
                <form method="post" action="/system.php?audit_answers=1#report-answer-audit"
                      onsubmit="return confirm('Remove all invalid current-answer rows shown by the audit? Approved answers, Places and immutable report history are retained.');">
                    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                    <input type="hidden" name="action" value="prune_invalid_report_answers">
                    <button class="admin-button" type="submit">Remove obsolete current answers</button>
                </form>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
</div>
</section>

<div class="admin-system-operations-grid">

<?php require __DIR__ . '/_maintenance-console.php'; ?>


<section class="admin-panel">

<header class="admin-panel-header">
    <div>
        <p>Storage</p>
        <h2>Photo Staging Cleanup</h2>
    </div>
</header>

<div class="admin-system-operation-body">

<p>
    Temporary staged files older than 24 hours can
    be cleaned safely. Published Place, profile,
    report, badge, and product images are never
    touched by this action.
</p>

<dl class="admin-user-definition-list">

<div>
    <dt>Staged files</dt>

    <dd>
        <?= number_format(
            (int) $health['staging']['files']
        ) ?>
    </dd>
</div>

<div>
    <dt>Eligible for cleanup</dt>

    <dd>
        <?= number_format(
            (int) $health[
                'staging'
            ]['stale_files']
        ) ?>
        files,
        <?= moderation_e(
            admin_system_format_bytes(
                (int) $health[
                    'staging'
                ]['stale_bytes']
            )
        ) ?>
    </dd>
</div>

</dl>

<?php if ($actorIsOwner): ?>

<form
    method="post"
    class="admin-system-cleanup-form"
    onsubmit="return confirm('Remove abandoned staged photo files older than 24 hours?');"
>
    <input
        type="hidden"
        name="csrf_token"
        value="<?= moderation_e(
            moderation_csrf_token()
        ) ?>"
    >

    <input
        type="hidden"
        name="action"
        value="cleanup_staging"
    >

    <button
        class="admin-button is-muted"
        type="submit"
    >
        <i aria-hidden="true">
            <?= llama_icon('broom') ?>
        </i>

        Run safe cleanup
    </button>
</form>

<?php endif; ?>

</div>

</section>


<section class="admin-panel">

<header class="admin-panel-header">
    <div>
        <p>History</p>
        <h2>Maintenance History</h2>
    </div>

    <a
        class="admin-panel-header-link"
        href="/audit.php?category=system"
    >
        Full audit
    </a>
</header>

<?php if (!$maintenanceHistory): ?>

<div class="admin-empty-state">
    <p>
        No maintenance changes have been recorded yet.
    </p>
</div>

<?php else: ?>

<div class="admin-maintenance-history">

<?php foreach (
    $maintenanceHistory
    as $historyRow
): ?>

<div>
    <span
        class="admin-health-light <?= str_ends_with(
            (string) $historyRow['action'],
            'disabled'
        )
            ? 'is-good'
            : 'is-attention' ?>"
        aria-hidden="true"
    ></span>

    <div>
        <strong>
            <?= moderation_e(
                (string) $historyRow['summary']
            ) ?>
        </strong>

        <span>
            <?= moderation_e(
                (string) $historyRow[
                    'actor_name'
                ]
            ) ?>
            |
            <?= moderation_e(
                llama_format_viewer_datetime(
                    (string) $historyRow[
                        'created_at'
                    ]
                )
            ) ?>
        </span>
    </div>
</div>

<?php endforeach; ?>

</div>

<?php endif; ?>

</section>


<section class="admin-panel">

<header class="admin-panel-header">
    <div>
        <p>Accountability</p>
        <h2>Administrative Audit</h2>
    </div>
</header>

<div class="admin-system-operation-body">

<p>
    Search and filter administrative changes,
    inspect stored metadata, and trace who changed
    what.
</p>

<a
    class="admin-button"
    href="/audit.php"
>
    View audit console
</a>

</div>

</section>

</div>

<?php
require __DIR__ . '/_footer.php';
?>
