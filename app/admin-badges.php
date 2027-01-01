<?php

declare(strict_types=1);

require_once __DIR__ . '/admin-users.php';
require_once __DIR__ . '/automatic-badges.php';
require_once __DIR__ . '/badge-eligibility.php';
require_once __DIR__ . '/badge-credentials.php';

function admin_badges_definitions(PDO $db): array {
    $rows = $db->query(
        'SELECT
            bd.*,
            (
                SELECT COUNT(*)
                FROM user_badges ub
                WHERE ub.badge_id = bd.id
                  AND ub.review_status = "earned"
            ) AS earned_count,
            (
                SELECT COUNT(*)
                FROM user_badges ub
                WHERE ub.badge_id = bd.id
                  AND ub.review_status <> "earned"
            ) AS legacy_review_count
         FROM badge_definitions bd
         ORDER BY
            bd.sort_order ASC,
            bd.name ASC,
            bd.id ASC'
    )->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $credentialCounts =
        llama_badge_credential_pending_counts_by_badge($db);

    foreach ($rows as &$row) {
        $badgeId = (int) ($row['id'] ?? 0);
        $row['review_count'] =
            (int) ($row['legacy_review_count'] ?? 0)
            + (int) ($credentialCounts[$badgeId] ?? 0);
        unset($row['legacy_review_count']);
    }
    unset($row);

    return $rows;
}

function admin_badges_definition(PDO $db, int $badgeId): ?array {
    $stmt = $db->prepare(
        'SELECT
            bd.*,
            (
                SELECT COUNT(*)
                FROM user_badges ub
                WHERE ub.badge_id = bd.id
                  AND ub.review_status = "earned"
            ) AS earned_count,
            (
                SELECT COUNT(*)
                FROM user_badges ub
                WHERE ub.badge_id = bd.id
                  AND ub.review_status <> "earned"
            ) AS legacy_review_count
         FROM badge_definitions bd
         WHERE bd.id = ?
         LIMIT 1'
    );
    $stmt->execute([$badgeId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        return null;
    }

    $credentialCounts =
        llama_badge_credential_pending_counts_by_badge($db);

    $row['review_count'] =
        (int) ($row['legacy_review_count'] ?? 0)
        + (int) ($credentialCounts[$badgeId] ?? 0);
    unset($row['legacy_review_count']);

    return $row;
}

function admin_badges_recipients(PDO $db, int $badgeId): array {
    $stmt = $db->prepare(
        'SELECT
            ub.*,
            COALESCE(
                NULLIF(u.display_name, ""),
                NULLIF(u.username, ""),
                CONCAT("User #", ub.user_id)
            ) AS member_name,
            u.username,
            u.email,
            COALESCE(
                NULLIF(a.display_name, ""),
                NULLIF(a.username, ""),
                CASE
                    WHEN ub.awarded_by IS NULL
                        THEN "Automatic / system"
                    ELSE CONCAT("User #", ub.awarded_by)
                END
            ) AS awarded_by_name
         FROM user_badges ub
         LEFT JOIN users u
            ON u.id = ub.user_id
         LEFT JOIN users a
            ON a.id = ub.awarded_by
         WHERE ub.badge_id = ?
         ORDER BY
            CASE ub.review_status
                WHEN "earned" THEN 1
                ELSE 0
            END,
            ub.awarded_at DESC,
            ub.id DESC'
    );
    $stmt->execute([$badgeId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function admin_badges_user_badges(PDO $db, int $userId): array {
    $stmt = $db->prepare(
        'SELECT
            ub.*,
            bd.slug,
            bd.name,
            bd.description,
            bd.category,
            bd.source_organization,
            bd.icon,
            bd.image_src,
            bd.award_type,
            bd.eligibility_scope,
            bd.recognition_mode,
            bd.how_to_earn,
            bd.threshold_metric,
            bd.threshold_value,
            bd.is_active,
            COALESCE(
                NULLIF(a.display_name, ""),
                NULLIF(a.username, ""),
                CASE
                    WHEN ub.awarded_by IS NULL
                        THEN "Automatic / system"
                    ELSE CONCAT("User #", ub.awarded_by)
                END
            ) AS awarded_by_name
         FROM user_badges ub
         INNER JOIN badge_definitions bd
            ON bd.id = ub.badge_id
         LEFT JOIN users a
            ON a.id = ub.awarded_by
         WHERE ub.user_id = ?
         ORDER BY
            CASE ub.review_status
                WHEN "earned" THEN 0
                ELSE 1
            END,
            bd.sort_order ASC,
            ub.awarded_at DESC'
    );
    $stmt->execute([$userId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function admin_badges_user_badge(PDO $db, int $userId, int $userBadgeId): ?array {
    if ($userId < 1 || $userBadgeId < 1) {
        return null;
    }

    $stmt = $db->prepare(
        'SELECT
            ub.*,
            bd.slug,
            bd.name,
            bd.category,
            bd.icon,
            bd.image_src
         FROM user_badges ub
         INNER JOIN badge_definitions bd
            ON bd.id = ub.badge_id
         WHERE ub.id = ?
           AND ub.user_id = ?
         LIMIT 1'
    );
    $stmt->execute([$userBadgeId, $userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function admin_badges_stats(PDO $db): array {
    $row = $db->query(
        'SELECT
            (
                SELECT COUNT(*)
                FROM badge_definitions
                WHERE is_active = 1
            ) AS active_badges,
            (
                SELECT COUNT(*)
                FROM badge_definitions
                WHERE is_active = 0
            ) AS inactive_badges,
            (
                SELECT COUNT(*)
                FROM user_badges
                WHERE review_status = "earned"
            ) AS earned_awards,
            (
                SELECT COUNT(*)
                FROM user_badges
                WHERE review_status <> "earned"
            ) AS legacy_pending_review'
    )->fetch(PDO::FETCH_ASSOC) ?: [];

    return [
        'active_badges' => (int) ($row['active_badges'] ?? 0),
        'inactive_badges' => (int) ($row['inactive_badges'] ?? 0),
        'earned_awards' => (int) ($row['earned_awards'] ?? 0),
        'pending_review' =>
            (int) ($row['legacy_pending_review'] ?? 0)
            + llama_badge_credential_pending_count($db),
    ];
}

function admin_badges_eligibility_review(
    PDO $db,
    int $limit = 100
): array {
    $limit = max(1, min(500, $limit));

    $stmt = $db->query(
        'SELECT
            ub.id AS user_badge_id,
            ub.user_id,
            ub.awarded_at,
            bd.id AS badge_id,
            bd.slug,
            bd.name AS badge_name,
            bd.award_type,
            bd.eligibility_scope,
            bd.recognition_mode,
            bd.threshold_metric,
            bd.threshold_value,
            COALESCE(
                NULLIF(u.display_name, ""),
                NULLIF(u.username, ""),
                CONCAT("User #", ub.user_id)
            ) AS member_name
         FROM user_badges ub
         INNER JOIN badge_definitions bd
            ON bd.id = ub.badge_id
         INNER JOIN users u
            ON u.id = ub.user_id
         WHERE ub.review_status = "earned"
           AND bd.is_active = 1
           AND u.status = "active"
           AND u.anonymized_at IS NULL
           AND bd.eligibility_scope <> "all-members"
           AND bd.eligibility_scope <> "credential"
         ORDER BY ub.awarded_at DESC, ub.id DESC
         LIMIT 2000'
    );

    $rows = $stmt
        ? ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [])
        : [];

    $issues = [];

    foreach ($rows as $row) {
        $scope = llama_badge_definition_scope($row);
        $recognition = llama_badge_definition_recognition($row);
        $reason = '';

        if (
            $recognition === LLAMA_BADGE_RECOGNITION_CURRENT_ROLE
            && !llama_badge_user_matches_current_scope(
                $db,
                (int) $row['user_id'],
                $scope
            )
        ) {
            $reason = 'Current role recognition is still awarded, but the member no longer holds the required role.';
        } elseif (
            (string) ($row['award_type'] ?? '') === 'automatic'
            && (int) ($row['threshold_value'] ?? 0) > 0
            && llama_badge_threshold_metric_is_valid(
                (string) ($row['threshold_metric'] ?? '')
            )
        ) {
            $currentValue = llama_badge_user_metric_value(
                $db,
                (int) $row['user_id'],
                (string) $row['threshold_metric'],
                $scope
            );

            if ($currentValue < (int) $row['threshold_value']) {
                $reason = 'Earned award does not meet the configured threshold inside its current badge track.';
            }
        } elseif (
            !in_array(
                $scope,
                [
                    LLAMA_BADGE_SCOPE_ALL_MEMBERS,
                    LLAMA_BADGE_SCOPE_CREDENTIAL,
                ],
                true
            )
            && !llama_badge_user_has_historical_scope(
                $db,
                (int) $row['user_id'],
                $scope
            )
        ) {
            $reason = 'No current or historical activity was found for the badge track attached to this award.';
        }

        if ($reason === '') {
            continue;
        }

        $row['scope_label'] = llama_badge_scope_label($scope);
        $row['review_reason'] = $reason;
        $issues[] = $row;

        if (count($issues) >= $limit) {
            break;
        }
    }

    return $issues;
}

function admin_badges_slugify(string $value): string {
    $value = strtolower(trim($value));
    $value = preg_replace('/[^a-z0-9]+/', '-', $value) ?? '';
    return trim($value, '-');
}

function admin_badges_validate_url(string $value): ?string {
    $value = trim($value);
    if ($value === '') {
        return null;
    }

    if (!filter_var($value, FILTER_VALIDATE_URL)) {
        throw new RuntimeException('Enter a valid evidence URL.');
    }

    if (!in_array(
        strtolower((string) parse_url($value, PHP_URL_SCHEME)),
        ['http', 'https'],
        true
    )) {
        throw new RuntimeException('Evidence links must use HTTP or HTTPS.');
    }

    return $value;
}

function admin_badges_icon_name(
    mixed $value,
    string $fallback = 'award'
): string {
    $raw = strtolower(trim((string) $value));

    if (
        $raw === ''
        || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $raw)
        || !is_file(dirname(__DIR__) . '/assets/icons/' . $raw . '.svg')
    ) {
        return $fallback;
    }

    return $raw;
}

function admin_badges_validate_icon(mixed $value): ?string
{
    $raw = trim((string) $value);

    if ($raw === '') {
        return null;
    }

    $icon = admin_badges_icon_name($raw, '');

    if ($icon === '') {
        throw new RuntimeException(
            'Choose a local SVG icon from /assets/icons. Enter the filename without .svg.'
        );
    }

    return $icon;
}

function admin_badges_icon_options(): array
{
    $paths = glob(
        dirname(__DIR__) . '/assets/icons/*.svg'
    ) ?: [];

    $icons = [];

    foreach ($paths as $path) {
        $name = pathinfo($path, PATHINFO_FILENAME);

        if (
            is_string($name)
            && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $name)
        ) {
            $icons[] = $name;
        }
    }

    $icons = array_values(array_unique($icons));
    natcasesort($icons);

    return array_values($icons);
}

function admin_badges_save_definition(
    PDO $db,
    int $actorUserId,
    int $badgeId,
    array $data
): int {
    if (!admin_users_current_is_owner($db, $actorUserId)) {
        throw new RuntimeException(
            'Only an Owner can create or change badge definitions.'
        );
    }

    $existing = $badgeId > 0
        ? admin_badges_definition($db, $badgeId)
        : null;

    if ($badgeId > 0 && !$existing) {
        throw new RuntimeException('Badge definition not found.');
    }

    $name = trim((string) ($data['name'] ?? ''));
    if ($name === '') {
        throw new RuntimeException('Badge name is required.');
    }
    if (mb_strlen($name) > 150) {
        throw new RuntimeException('Badge name must be 150 characters or fewer.');
    }

    $incomingSlug = trim((string) ($data['slug'] ?? ''));
    $slug = admin_badges_slugify($incomingSlug !== '' ? $incomingSlug : $name);
    if ($slug === '') {
        throw new RuntimeException('Badge slug is required.');
    }
    if (strlen($slug) > 100) {
        throw new RuntimeException('Badge slug must be 100 characters or fewer.');
    }

    $duplicate = $db->prepare(
        'SELECT id
         FROM badge_definitions
         WHERE slug = ?
           AND id <> ?
         LIMIT 1'
    );
    $duplicate->execute([$slug, $badgeId]);
    if ($duplicate->fetchColumn()) {
        throw new RuntimeException('That badge slug is already in use.');
    }

    $description = trim((string) ($data['description'] ?? ''));
    if (mb_strlen($description) > 500) {
        throw new RuntimeException('Badge description must be 500 characters or fewer.');
    }

    $category = strtolower(trim((string) ($data['category'] ?? 'community')));
    if (!in_array(
        $category,
        ['community', 'scouting', 'stewardship', 'training', 'special'],
        true
    )) {
        throw new RuntimeException('Choose a valid badge category.');
    }

    $awardType = strtolower(trim((string) ($data['award_type'] ?? 'manual')));
    if (!in_array($awardType, ['automatic', 'manual', 'credential'], true)) {
        throw new RuntimeException('Choose a valid award type.');
    }

    $eligibilityScope = llama_badge_scope_normalize(
        $data['eligibility_scope'] ?? LLAMA_BADGE_SCOPE_ALL_MEMBERS
    );

    if ($awardType === 'credential') {
        $eligibilityScope = LLAMA_BADGE_SCOPE_CREDENTIAL;
    } elseif ($eligibilityScope === LLAMA_BADGE_SCOPE_CREDENTIAL) {
        throw new RuntimeException(
            'Credential-based eligibility can only be used with a Credential award type.'
        );
    }

    if (!isset(llama_badge_creation_scope_labels()[$eligibilityScope])) {
        // A retired badge can retain its original track while inactive.
        // It cannot be used to create or reactivate a badge.
        $retainingInactiveHistory = $existing
            && (string) ($data['is_active'] ?? '0') !== '1'
            && llama_badge_scope_normalize($existing['eligibility_scope'] ?? '') === $eligibilityScope;
        if (!$retainingInactiveHistory) {
            throw new RuntimeException('Choose All Members, Master Scouts, Admin / Owner, or Credential based.');
        }
    }

    $recognitionMode = llama_badge_recognition_normalize(
        $data['recognition_mode'] ?? LLAMA_BADGE_RECOGNITION_PERMANENT
    );

    if (
        $recognitionMode === LLAMA_BADGE_RECOGNITION_CURRENT_ROLE
        && in_array(
            $eligibilityScope,
            [LLAMA_BADGE_SCOPE_ALL_MEMBERS, LLAMA_BADGE_SCOPE_CREDENTIAL],
            true
        )
    ) {
        throw new RuntimeException(
            'Current role recognition needs a specific Community, Member, Scout, Master Scout, or Admin eligibility scope.'
        );
    }

    $howToEarn = trim((string) ($data['how_to_earn'] ?? ''));
    if (mb_strlen($howToEarn) > 500) {
        throw new RuntimeException('How to earn text must be 500 characters or fewer.');
    }

    $thresholdRaw =
        trim(
            (string) (
                $data['threshold_value']
                ?? ''
            )
        );

    $threshold =
        $thresholdRaw === ''
            ? null
            : max(
                0,
                (int) $thresholdRaw
            );

    $thresholdMetric =
        strtolower(
            trim(
                (string) (
                    $data['threshold_metric']
                    ?? ''
                )
            )
        );

    if ($awardType !== 'automatic') {
        $thresholdMetric = '';
        $threshold = null;
    } else {
        if ($thresholdMetric === '') {
            throw new RuntimeException(
                'Automatic badges need a threshold type.'
            );
        }

        if (
            !llama_badge_threshold_metric_is_valid(
                $thresholdMetric
            )
        ) {
            throw new RuntimeException(
                'Choose a valid automatic badge threshold type.'
            );
        }

        if ($thresholdMetric === 'master_reviews' && $eligibilityScope !== LLAMA_BADGE_SCOPE_MASTER_SCOUT) {
            throw new RuntimeException('Master Scout review badges require the Master Scouts track.');
        }
        if ($thresholdMetric === 'new_resources' && $eligibilityScope !== LLAMA_BADGE_SCOPE_ALL_MEMBERS) {
            throw new RuntimeException('Resource contribution badges use the All Members track.');
        }

        if (
            $threshold === null
            || $threshold < 1
        ) {
            throw new RuntimeException(
                'Automatic badges need a threshold of at least 1.'
            );
        }
    }

    $thresholdMetricForStorage =
        $thresholdMetric !== ''
            ? $thresholdMetric
            : null;

    $sourceOrganization = trim((string) ($data['source_organization'] ?? ''));
    $icon = admin_badges_validate_icon($data['icon'] ?? '');
    $imageSrc = trim((string) ($data['image_src'] ?? ''));
    $sortOrder = max(0, min(99999, (int) ($data['sort_order'] ?? 0)));
    $active = ((string) ($data['is_active'] ?? '0')) === '1' ? 1 : 0;

    if ($badgeId > 0) {
        /*
         * Editing badge metadata must never imply image removal.
         * A staged upload is committed separately after this save and
         * replaces image_src only when a new badge image actually exists.
         */
        $stmt = $db->prepare(
            'UPDATE badge_definitions
             SET
                slug = ?,
                name = ?,
                description = ?,
                category = ?,
                source_organization = ?,
                icon = ?,
                award_type = ?,
                eligibility_scope = ?,
                recognition_mode = ?,
                how_to_earn = ?,
                threshold_metric = ?,
                threshold_value = ?,
                is_active = ?,
                sort_order = ?
             WHERE id = ?'
        );
        $stmt->execute([
            $slug,
            $name,
            $description !== '' ? $description : null,
            $category,
            $sourceOrganization !== '' ? $sourceOrganization : null,
            $icon,
            $awardType,
            $eligibilityScope,
            $recognitionMode,
            $howToEarn !== '' ? $howToEarn : null,
            $thresholdMetricForStorage,
            $threshold,
            $active,
            $sortOrder,
            $badgeId,
        ]);

        admin_users_audit(
            $db,
            $actorUserId,
            null,
            'badge.definition_updated',
            'Updated badge definition "' . $name . '".',
            [
                'badge_id' => $badgeId,
                'before_slug' => $existing['slug'] ?? null,
                'after_slug' => $slug,
                'before_active' => isset($existing['is_active'])
                    ? (int) $existing['is_active']
                    : null,
                'after_active' => $active,
                'award_type' => $awardType,
                'eligibility_scope' => $eligibilityScope,
                'recognition_mode' => $recognitionMode,
                'how_to_earn' => $howToEarn !== '' ? $howToEarn : null,
                'threshold_metric' =>
                    $thresholdMetricForStorage,
                'threshold_value' => $threshold,
            ]
        );

        return $badgeId;
    }

    $stmt = $db->prepare(
        'INSERT INTO badge_definitions (
            slug,
            name,
            description,
            category,
            source_organization,
            icon,
            image_src,
            award_type,
            eligibility_scope,
            recognition_mode,
            how_to_earn,
            threshold_metric,
            threshold_value,
            is_active,
            sort_order
         ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $slug,
        $name,
        $description !== '' ? $description : null,
        $category,
        $sourceOrganization !== '' ? $sourceOrganization : null,
        $icon,
        $imageSrc !== '' ? $imageSrc : null,
        $awardType,
        $eligibilityScope,
        $recognitionMode,
        $howToEarn !== '' ? $howToEarn : null,
        $thresholdMetricForStorage,
        $threshold,
        $active,
        $sortOrder,
    ]);

    $newId = (int) $db->lastInsertId();

    admin_users_audit(
        $db,
        $actorUserId,
        null,
        'badge.definition_created',
        'Created badge definition "' . $name . '".',
        [
            'badge_id' => $newId,
            'slug' => $slug,
            'award_type' => $awardType,
            'eligibility_scope' => $eligibilityScope,
            'recognition_mode' => $recognitionMode,
            'how_to_earn' => $howToEarn !== '' ? $howToEarn : null,
            'threshold_metric' =>
                $thresholdMetricForStorage,
            'threshold_value' => $threshold,
        ]
    );

    return $newId;
}

function admin_badges_award(
    PDO $db,
    int $actorUserId,
    int $userId,
    int $badgeId,
    string $note = '',
    string $evidenceUrl = ''
): void {
    if ($userId < 1 || $badgeId < 1) {
        throw new RuntimeException('Choose a member and badge.');
    }

    $badge = admin_badges_definition($db, $badgeId);
    if (!$badge) {
        throw new RuntimeException('Badge definition not found.');
    }
    if ((int) $badge['is_active'] !== 1) {
        throw new RuntimeException('Inactive badges cannot be newly awarded.');
    }

    if ((string) ($badge['award_type'] ?? '') === 'credential') {
        throw new RuntimeException(
            'Credential badges must be awarded through the credential review workflow.'
        );
    }

    if (
        !llama_badge_user_eligible_for_manual_award(
            $db,
            $userId,
            $badge
        )
    ) {
        throw new RuntimeException(
            'This member is not eligible for the "'
            . llama_badge_scope_label(
                $badge['eligibility_scope'] ?? LLAMA_BADGE_SCOPE_ALL_MEMBERS
            )
            . '" badge track.'
        );
    }

    $userExists = $db->prepare(
        'SELECT id FROM users WHERE id = ? LIMIT 1'
    );
    $userExists->execute([$userId]);
    if (!$userExists->fetchColumn()) {
        throw new RuntimeException('Member account not found.');
    }

    $note = mb_substr(trim($note), 0, 500);
    $evidence = admin_badges_validate_url($evidenceUrl);

    $startedTransaction = !$db->inTransaction();
    if ($startedTransaction) {
        $db->beginTransaction();
    }

    try {
        /*
         * Automatic award/revocation code locks the suppression key before
         * user_badges. Keep the same lock order here to avoid deadlocks.
         * This update is rolled back if the explicit award later fails.
         */
        $automaticSuppressionCleared = false;
        if (
            (string) ($badge['award_type'] ?? '') === 'automatic'
        ) {
            $automaticSuppressionCleared =
                llama_badge_clear_automatic_suppression(
                    $db,
                    $userId,
                    $badgeId,
                    $actorUserId,
                    'Explicit manual award from Basecamp.'
                );
        }

        $existing = $db->prepare(
            'SELECT id, review_status
             FROM user_badges
             WHERE user_id = ?
               AND badge_id = ?
             LIMIT 1
             FOR UPDATE'
        );
        $existing->execute([$userId, $badgeId]);
        $existingRow = $existing->fetch(PDO::FETCH_ASSOC);

        if ($existingRow) {
            if ((string) $existingRow['review_status'] === 'earned') {
                throw new RuntimeException('This member already has that badge.');
            }

            $stmt = $db->prepare(
                'UPDATE user_badges
                 SET
                    review_status = "earned",
                    awarded_by = ?,
                    awarded_at = UTC_TIMESTAMP(),
                    evidence_url = ?,
                    note = ?
                 WHERE id = ?'
            );
            $stmt->execute([
                $actorUserId,
                $evidence,
                $note !== '' ? $note : null,
                (int) $existingRow['id'],
            ]);
        } else {
            $stmt = $db->prepare(
                'INSERT INTO user_badges (
                    user_id,
                    badge_id,
                    awarded_by,
                    awarded_at,
                    review_status,
                    evidence_url,
                    note
                 ) VALUES (?, ?, ?, UTC_TIMESTAMP(), "earned", ?, ?)'
            );
            $stmt->execute([
                $userId,
                $badgeId,
                $actorUserId,
                $evidence,
                $note !== '' ? $note : null,
            ]);
        }

        admin_users_audit(
            $db,
            $actorUserId,
            $userId,
            'badge.awarded',
            'Awarded badge "' . (string) $badge['name'] . '".',
            [
                'badge_id' => $badgeId,
                'badge_slug' => $badge['slug'],
                'evidence_url' => $evidence,
                'note' => $note !== '' ? $note : null,
                'automatic_revocation_cleared' =>
                    $automaticSuppressionCleared,
            ]
        );

        if ($startedTransaction) {
            $db->commit();
        }
    } catch (Throwable $exception) {
        if (
            $startedTransaction
            && $db->inTransaction()
        ) {
            $db->rollBack();
        }

        throw $exception;
    }
}


function admin_badges_revoke(
    PDO $db,
    int $actorUserId,
    int $userBadgeId,
    string $reason
): void {
    $reason = trim($reason);
    if ($reason === '') {
        throw new RuntimeException('A cheating or fraud reason is required when revoking an earned badge.');
    }

    $startedTransaction = !$db->inTransaction();
    if ($startedTransaction) {
        $db->beginTransaction();
    }

    try {
        /*
         * Read the award first so we know whether it is automatic. Do not
         * lock user_badges yet. The automatic worker locks the suppression
         * key first, so Basecamp must use the same lock order.
         */
        $stmt = $db->prepare(
            'SELECT
                ub.*,
                bd.name AS badge_name,
                bd.slug AS badge_slug,
                bd.award_type AS badge_award_type
             FROM user_badges ub
             INNER JOIN badge_definitions bd
                ON bd.id = ub.badge_id
             WHERE ub.id = ?
             LIMIT 1'
        );
        $stmt->execute([$userBadgeId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException('Badge award not found.');
        }

        if (
            (string) ($row['badge_award_type'] ?? '') === 'automatic'
        ) {
            llama_badge_suppress_automatic_award(
                $db,
                (int) $row['user_id'],
                (int) $row['badge_id'],
                $userBadgeId,
                $actorUserId,
                $reason
            );
        }

        /*
         * Lock and recheck the award after the suppression key is secured.
         * If anything removed it meanwhile, roll back the suppression too.
         */
        $lockStmt = $db->prepare(
            'SELECT id
             FROM user_badges
             WHERE id = ?
             LIMIT 1
             FOR UPDATE'
        );
        $lockStmt->execute([$userBadgeId]);
        if (!$lockStmt->fetchColumn()) {
            throw new RuntimeException('Badge award is no longer available to remove.');
        }

        $delete = $db->prepare(
            'DELETE FROM user_badges WHERE id = ?'
        );
        $delete->execute([$userBadgeId]);

        if ($delete->rowCount() !== 1) {
            throw new RuntimeException('Badge could not be revoked.');
        }

        $credentialSubmissionId =
            (int) ($row['credential_submission_id'] ?? 0);

        if ($credentialSubmissionId > 0) {
            llama_badge_credential_add_event(
                $db,
                $credentialSubmissionId,
                $actorUserId,
                'badge_revoked',
                mb_substr($reason, 0, 1000),
                [
                    'user_badge_id' => $userBadgeId,
                    'badge_id' => (int) $row['badge_id'],
                    'user_id' => (int) $row['user_id'],
                ]
            );
        }

        admin_users_audit(
            $db,
            $actorUserId,
            (int) $row['user_id'],
            'badge.revoked',
            'Revoked earned badge "' . (string) $row['badge_name'] . '".',
            [
                'badge_id' => (int) $row['badge_id'],
                'badge_slug' => $row['badge_slug'],
                'user_badge_id' => $userBadgeId,
                'reason' => mb_substr($reason, 0, 500),
                'automatic_reaward_suppressed' =>
                    (string) ($row['badge_award_type'] ?? '')
                    === 'automatic',
            ]
        );

        if ($startedTransaction) {
            $db->commit();
        }
    } catch (Throwable $exception) {
        if (
            $startedTransaction
            && $db->inTransaction()
        ) {
            $db->rollBack();
        }

        throw $exception;
    }
}


function admin_badges_replace_image_from_stage(
    PDO $db,
    int $actorUserId,
    int $badgeId,
    string $photoToken,
    array $submittedPhotos
): ?string {
    if (!$submittedPhotos) {
        return null;
    }

    if (count($submittedPhotos) > 1) {
        throw new RuntimeException('A badge can have only one image.');
    }

    $badge = admin_badges_definition($db, $badgeId);
    if (!$badge) {
        throw new RuntimeException('Badge definition not found.');
    }

    $slug = admin_badges_slugify((string) $badge['slug']);
    if ($slug === '') {
        throw new RuntimeException(
            'The badge needs a valid slug before an image can be saved.'
        );
    }

    $committed = llama_photo_commit_stage(
        'badges',
        $actorUserId,
        $photoToken,
        $submittedPhotos,
        '/images/badges'
    );

    if (!$committed) {
        return null;
    }

    $sourcePath = (string) ($committed[0]['path'] ?? '');
    if ($sourcePath === '') {
        throw new RuntimeException('The badge image could not be saved.');
    }

    $root = dirname(__DIR__);
    $sourceAbsolute = $root . $sourcePath;
    $sourceMime = strtolower(
        trim((string) ($committed[0]['mime_type'] ?? ''))
    );
    $finalExtension = $sourceMime === 'image/png' ? 'png' : 'jpg';

    if (!is_file($sourceAbsolute)) {
        throw new RuntimeException('The committed badge image is missing.');
    }

    /*
     * Every replacement gets a new permanent URL. Reusing
     * /images/badges/{slug}.png allowed browser and CDN caches to keep
     * serving the previous artwork even after the file was replaced.
     */
    $versionToken = gmdate('YmdHis') . '-' . bin2hex(random_bytes(4));
    $finalRelative =
        '/images/badges/'
        . $slug
        . '-'
        . $versionToken
        . '.'
        . $finalExtension;
    $finalAbsolute = $root . $finalRelative;

    if (is_file($finalAbsolute)) {
        throw new RuntimeException(
            'A unique badge image filename could not be allocated.'
        );
    }

    if (
        $sourceAbsolute !== $finalAbsolute
        && !@rename($sourceAbsolute, $finalAbsolute)
    ) {
        if (
            !@copy($sourceAbsolute, $finalAbsolute)
            || !@unlink($sourceAbsolute)
        ) {
            throw new RuntimeException(
                'The badge image could not be moved into permanent storage.'
            );
        }
    }

    $oldImage = trim((string) ($badge['image_src'] ?? ''));
    $startedTransaction = !$db->inTransaction();

    if ($startedTransaction) {
        $db->beginTransaction();
    }

    try {
        $update = $db->prepare(
            'UPDATE badge_definitions SET image_src = ? WHERE id = ?'
        );
        $update->execute([$finalRelative, $badgeId]);

        if ($update->rowCount() !== 1) {
            throw new RuntimeException(
                'The badge image path could not be saved.'
            );
        }

        admin_users_audit(
            $db,
            $actorUserId,
            null,
            'badge.image_replaced',
            'Uploaded badge image for "' . (string) $badge['name'] . '".',
            [
                'badge_id' => $badgeId,
                'badge_slug' => $slug,
                'before_image_src' => $oldImage !== '' ? $oldImage : null,
                'after_image_src' => $finalRelative,
            ]
        );

        if ($startedTransaction) {
            $db->commit();
        }
    } catch (Throwable $exception) {
        if (
            $startedTransaction
            && $db->inTransaction()
        ) {
            $db->rollBack();
        }

        /*
         * The database still points at the previous image, so the new file
         * is safe to remove if the database change did not complete.
         */
        if (is_file($finalAbsolute)) {
            @unlink($finalAbsolute);
        }

        throw $exception;
    }

    /*
     * Only remove the previous artwork after the new image_src is durable.
     * This also retires the old slug-only filenames used before versioned
     * badge artwork URLs were introduced.
     */
    if ($oldImage !== '' && $oldImage !== $finalRelative) {
        $normalizedOld = '/' . ltrim($oldImage, '/');

        if (
            str_starts_with($normalizedOld, '/images/badges/')
            || str_starts_with($normalizedOld, '/uploads/badges/')
        ) {
            llama_photo_delete_owned_permanent_path(
                $oldImage,
                ['images/badges', 'uploads/badges']
            );
        }
    }

    foreach (['jpg', 'jpeg', 'png', 'webp'] as $legacyExtension) {
        $legacyFile =
            $root
            . '/images/badges/'
            . $slug
            . '.'
            . $legacyExtension;

        if (is_file($legacyFile)) {
            @unlink($legacyFile);
        }
    }

    return $finalRelative;
}
