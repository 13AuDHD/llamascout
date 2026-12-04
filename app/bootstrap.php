<?php

declare(strict_types=1);

// Issue #179: owner-authorized live Resource/Facility pilot.
// Both switches are intentionally ON for the existing guarded
// immutable history writer and parity-checked current-answer reader.
// To roll back, remove these two assignments and redeploy main.
putenv('LLAMA_RESOURCE_HISTORY_WRITES_ENABLED=1');
putenv('LLAMA_RESOURCE_CURRENT_READS_ENABLED=1');

if (!headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Cache-Control: post-check=0, pre-check=0', false);
    header('Pragma: no-cache');
    header('Expires: Thu, 01 Jan 1970 00:00:00 GMT');
}

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/error-logging.php';
require_once __DIR__ . '/icons.php';

llama_error_register_handlers();

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/session-invalidation.php';
require_once __DIR__ . '/support-code.php';
require_once __DIR__ . '/passkeys.php';
require_once __DIR__ . '/passkey-library.php';
require_once __DIR__ . '/timezone.php';
require_once __DIR__ . '/maintenance-mode.php';
require_once __DIR__ . '/places.php';
require_once __DIR__ . '/access.php';
require_once __DIR__ . '/contribution-levels.php';
require_once __DIR__ . '/badge-eligibility.php';
require_once __DIR__ . '/place-checkins.php';
require_once __DIR__ . '/place-freshness.php';
require_once __DIR__ . '/weather.php';
require_once __DIR__ . '/saved-places.php';
require_once __DIR__ . '/photo-upload.php';
require_once __DIR__ . '/photo-staging.php';
require_once __DIR__ . '/community-profiles.php';
require_once __DIR__ . '/contributor-attribution.php';
require_once __DIR__ . '/profile-images.php';
require_once __DIR__ . '/shop-images.php';
require_once __DIR__ . '/place-reports.php';
require_once __DIR__ . '/place-access-alerts.php';
require_once __DIR__ . '/community-contributions.php';
require_once __DIR__ . '/moderation.php';
require_once __DIR__ . '/automatic-badges.php';
require_once __DIR__ . '/shop-order-mail-maintenance.php';
require_once __DIR__ . '/promotion-code-maintenance.php';
require_once __DIR__ . '/membership-email-maintenance.php';
require_once __DIR__ . '/email-verification-guard.php';
require_once __DIR__ . '/external-lookup-protection.php';

start_llama_session();

llama_enforce_session_invalidation(db());
llama_enforce_verified_email_session(db());

/*
 * LS-020 / LS-021:
 * Expensive server-side lookup proxies are authenticated and throttled
 * before they can contact third-party services.
 */
llama_protect_external_lookup_request();

// Keep shared service definitions available to existing endpoints without running jobs.
require_once __DIR__ . '/promotion-campaigns.php';
require_once __DIR__ . '/newsletters.php';
require_once __DIR__ . '/support.php';
require_once __DIR__ . '/support-inbox.php';
require_once __DIR__ . '/shop-maintenance.php';
require_once __DIR__ . '/scout-maintenance.php';

// Scheduled work belongs to the authenticated Admin dashboard or CLI runner,
// not to normal web requests, map APIs, or questionnaire saves.
if (!(PHP_SAPI === 'cli' && defined('LLAMA_MAINTENANCE_CLI') && LLAMA_MAINTENANCE_CLI)) {
    llama_enforce_maintenance(db());
}
