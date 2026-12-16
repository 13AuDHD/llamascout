<?php

declare(strict_types=1);

require_once __DIR__ . '/points.php';
require_once __DIR__ . '/location-photo-policy.php';
require_once __DIR__ . '/badge-eligibility.php';

/* =========================================================
   LLAMA SCOUT
   MODERATION ENGINE

   Handles the current v2 contribution workflow:
   - new Place submissions
   - Place updates
   - Place problem reports

   No schema migration is performed here.
   ========================================================= */

function moderation_require_admin(): array
{
    require_login();

    $user = current_user();

    if (!$user || !user_has_role('admin', (int) $user['id'])) {
        header('Location: https://llamascout.com/safety.php?reason=permission');
        exit;
    }

    return $user;
}

function moderation_csrf_token(): string
{
    start_llama_session();

    if (empty($_SESSION['moderation_csrf'])) {
        $_SESSION['moderation_csrf'] = bin2hex(random_bytes(32));
    }

    return (string) $_SESSION['moderation_csrf'];
}

function moderation_verify_csrf(string $submitted): bool
{
    $expected = moderation_csrf_token();

    return $submitted !== ''
        && hash_equals($expected, $submitted);
}

function moderation_e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function moderation_decode_json(mixed $value): array
{
    if (is_array($value)) {
        return $value;
    }

    if (!is_string($value) || trim($value) === '') {
        return [];
    }

    $decoded = json_decode($value, true);

    return is_array($decoded) ? $decoded : [];
}

function moderation_status_label(string $status): string
{
    return match ($status) {
        'pending' => 'Pending',
        'needs-changes' => 'Needs Changes',
        'approved' => 'Approved',
        'rejected' => 'Not Approved',
        'open' => 'Open',
        'investigating' => 'Investigating',
        'resolved' => 'Resolved',
        'dismissed' => 'Dismissed',
        default => ucwords(str_replace(['-', '_'], ' ', $status)),
    };
}

function moderation_slugify(string $value): string
{
    $value = strtolower(trim($value));
    $value = preg_replace('/[^a-z0-9]+/', '-', $value) ?? '';
    $value = trim($value, '-');

    return $value !== '' ? $value : 'place';
}

function moderation_unique_slug(PDO $db, string $value): string
{
    $base = moderation_slugify($value);
    $slug = $base;
    $suffix = 2;

    $stmt = $db->prepare('SELECT id FROM places WHERE slug = ? LIMIT 1');

    while (true) {
        $stmt->execute([$slug]);

        if (!$stmt->fetchColumn()) {
            return $slug;
        }

        $slug = $base . '-' . $suffix;
        $suffix++;
    }
}

function moderation_photo_path(mixed $photo): string
{
    if (!is_array($photo)) {
        return '';
    }

    return '/' . ltrim(trim((string) ($photo['path'] ?? $photo['url'] ?? '')), '/');
}

function moderation_move_photo_file(
    string $sourceRelative,
    string $destinationDirectory,
    ?string $preferredFilename = null
): ?string {
    $sourceRelative = '/' . ltrim(trim($sourceRelative), '/');

    if (
        $sourceRelative === '/'
        || str_contains($sourceRelative, '..')
        || !str_starts_with($sourceRelative, '/uploads/')
    ) {
        return null;
    }

    $root = dirname(__DIR__);
    $sourceAbsolute = $root . $sourceRelative;

    if (!is_file($sourceAbsolute)) {
        return null;
    }

    $destinationDirectory = '/' . trim($destinationDirectory, '/');
    $destinationAbsoluteDirectory = $root . $destinationDirectory;

    if (
        !is_dir($destinationAbsoluteDirectory)
        && !mkdir($destinationAbsoluteDirectory, 0755, true)
        && !is_dir($destinationAbsoluteDirectory)
    ) {
        throw new RuntimeException('The permanent Place photo directory could not be created.');
    }

    $filename = basename($preferredFilename ?: $sourceAbsolute);

    if ($filename === '' || $filename === '.' || $filename === '..') {
        $filename = 'photo-' . bin2hex(random_bytes(6)) . '.jpg';
    }

    $destinationAbsolute = $destinationAbsoluteDirectory . '/' . $filename;

    if (is_file($destinationAbsolute)) {
        $ext = pathinfo($filename, PATHINFO_EXTENSION);
        $stem = pathinfo($filename, PATHINFO_FILENAME);
        $filename = $stem . '-' . bin2hex(random_bytes(4)) . ($ext !== '' ? '.' . $ext : '');
        $destinationAbsolute = $destinationAbsoluteDirectory . '/' . $filename;
    }

    if (!@rename($sourceAbsolute, $destinationAbsolute)) {
        if (!@copy($sourceAbsolute, $destinationAbsolute) || !@unlink($sourceAbsolute)) {
            throw new RuntimeException('A submitted photo could not be moved into permanent Place storage.');
        }
    }

    return $destinationDirectory . '/' . $filename;
}


/*
 * Copy a submitted photo into permanent Place storage without removing
 * the submission source file.
 *
 * Moderation approvals run inside a database transaction. A physical
 * rename cannot be rolled back if a later database step fails, so approval
 * uses copy-first semantics and removes the original submission files only
 * after the database transaction commits successfully.
 */
function moderation_copy_photo_file(
    string $sourceRelative,
    string $destinationDirectory,
    ?string $preferredFilename = null
): ?string {
    $sourceRelative =
        '/'
        . ltrim(
            trim(
                $sourceRelative
            ),
            '/'
        );

    if (
        $sourceRelative === '/'
        || str_contains(
            $sourceRelative,
            '..'
        )
        || !str_starts_with(
            $sourceRelative,
            '/uploads/'
        )
    ) {
        return null;
    }

    $root =
        dirname(
            __DIR__
        );

    $sourceAbsolute =
        $root
        . $sourceRelative;

    if (!is_file($sourceAbsolute)) {
        return null;
    }

    $destinationDirectory =
        '/'
        . trim(
            $destinationDirectory,
            '/'
        );

    $destinationAbsoluteDirectory =
        $root
        . $destinationDirectory;

    if (
        !is_dir(
            $destinationAbsoluteDirectory
        )
        && !mkdir(
            $destinationAbsoluteDirectory,
            0755,
            true
        )
        && !is_dir(
            $destinationAbsoluteDirectory
        )
    ) {
        throw new RuntimeException(
            'The permanent Place photo directory could not be created.'
        );
    }

    $filename =
        basename(
            $preferredFilename
            ?: $sourceAbsolute
        );

    if (
        $filename === ''
        || $filename === '.'
        || $filename === '..'
    ) {
        $filename =
            'photo-'
            . bin2hex(
                random_bytes(
                    6
                )
            )
            . '.jpg';
    }

    $destinationAbsolute =
        $destinationAbsoluteDirectory
        . '/'
        . $filename;

    if (is_file($destinationAbsolute)) {
        $ext =
            pathinfo(
                $filename,
                PATHINFO_EXTENSION
            );

        $stem =
            pathinfo(
                $filename,
                PATHINFO_FILENAME
            );

        $filename =
            $stem
            . '-'
            . bin2hex(
                random_bytes(
                    4
                )
            )
            . (
                $ext !== ''
                    ? '.'
                        . $ext
                    : ''
            );

        $destinationAbsolute =
            $destinationAbsoluteDirectory
            . '/'
            . $filename;
    }

    if (
        !@copy(
            $sourceAbsolute,
            $destinationAbsolute
        )
    ) {
        throw new RuntimeException(
            'A submitted photo could not be copied into permanent Place storage.'
        );
    }

    return
        $destinationDirectory
        . '/'
        . $filename;
}


/*
 * Remove transaction-created permanent copies after a database rollback.
 * Only paths under /uploads/places/ are eligible.
 */
function moderation_cleanup_copied_place_photos(
    array $paths
): void {
    $root =
        dirname(
            __DIR__
        );

    $directories =
        [];

    foreach ($paths as $path) {
        $path =
            '/'
            . ltrim(
                trim(
                    (string) $path
                ),
                '/'
            );

        if (
            $path === '/'
            || str_contains(
                $path,
                '..'
            )
            || !str_starts_with(
                $path,
                '/uploads/places/'
            )
        ) {
            continue;
        }

        $absolute =
            $root
            . $path;

        if (is_file($absolute)) {
            @unlink(
                $absolute
            );
        }

        $directories[] =
            dirname(
                $absolute
            );
    }

    foreach (
        array_unique(
            $directories
        )
        as $directory
    ) {
        if (!is_dir($directory)) {
            continue;
        }

        $contents =
            @scandir(
                $directory
            );

        if (
            is_array($contents)
            && count($contents) === 2
        ) {
            @rmdir(
                $directory
            );
        }
    }
}


/*
 * Transaction-safe moderation photo attachment.
 *
 * Database rows are inserted inside the caller's transaction, while the
 * source submission files remain untouched until the caller commits.
 * $copiedPaths is a rollback journal for the caller.
 */
function moderation_attach_place_photos_transactional(
    PDO $db,
    int $placeId,
    int $uploadedBy,
    array $photos,
    string $allowedSourcePrefix,
    array &$copiedPaths
): int {
    if (!$db->inTransaction()) {
        throw new RuntimeException(
            'Transactional Place photo attachment requires an active database transaction.'
        );
    }

    if (!$photos) {
        return 0;
    }

    $orderStmt =
        $db->prepare(
            'SELECT COALESCE(MAX(sort_order), -1)
             FROM place_images
             WHERE place_id = ?'
        );

    $orderStmt->execute([
        $placeId
    ]);

    $sortOrder =
        ((int) $orderStmt->fetchColumn())
        + 1;

    $insert =
        $db->prepare(
            'INSERT INTO place_images
                (
                    place_id,
                    src,
                    alt_text,
                    is_featured,
                    sort_order,
                    uploaded_by
                )
             VALUES (?, ?, ?, ?, ?, ?)'
        );

    $existingStmt =
        $db->prepare(
            'SELECT COUNT(*)
             FROM place_images
             WHERE place_id = ?'
        );

    $existingStmt->execute([
        $placeId
    ]);

    $existingCount = (int) $existingStmt->fetchColumn();
    llama_location_gallery_assert_room('place', $existingCount, count($photos));
    $hasAnyImage = $existingCount > 0;

    $expectedCount =
        count(
            $photos
        );

    $added =
        0;

    foreach ($photos as $photo) {
        /*
         * Approval must be all-or-nothing.
         *
         * Never silently skip a submitted photo. If even one photo
         * record is malformed, missing, outside the expected source
         * folder, or cannot be copied, the caller's transaction must
         * fail so the contributor's complete submission remains intact.
         */
        if (!is_array($photo)) {
            throw new RuntimeException(
                'One of the submitted photo records is invalid. The approval was not completed.'
            );
        }

        $source =
            moderation_photo_path(
                $photo
            );

        if ($source === '') {
            throw new RuntimeException(
                'One of the submitted photos has no stored file path. The approval was not completed.'
            );
        }

        if (
            !str_starts_with(
                $source,
                $allowedSourcePrefix
            )
        ) {
            throw new RuntimeException(
                'One of the submitted photos is outside the expected submission folder. The approval was not completed.'
            );
        }

        $copied =
            moderation_copy_photo_file(
                $source,
                '/uploads/places/'
                . $placeId,
                (string) (
                    $photo['filename']
                    ?? ''
                )
            );

        if ($copied === null) {
            throw new RuntimeException(
                'One of the submitted photo files is missing. The approval was not completed.'
            );
        }

        $copiedPaths[] =
            $copied;

        $isFeatured =
            !$hasAnyImage
            && $added === 0
                ? 1
                : 0;

        $insert->execute([
            $placeId,
            $copied,
            trim(
                (string) (
                    $photo['alt']
                    ?? ''
                )
            ) ?: null,
            $isFeatured,
            $sortOrder,
            $uploadedBy > 0
                ? $uploadedBy
                : null,
        ]);

        $sortOrder++;
        $added++;
    }

    if (
        $added
        !== $expectedCount
    ) {
        throw new RuntimeException(
            'Not every submitted photo could be attached. The approval was not completed.'
        );
    }

    return
        $added;
}


/**
 * Publish approved Area evidence into the selected Area gallery.
 *
 * Place and Site galleries must never receive Area-specific photographs.
 * All copies are journaled so the existing rollback cleanup can remove
 * them if an approval transaction fails.
 *
 * @return list<string> Paths added to this Area gallery.
 */
function moderation_attach_area_photos_transactional(
    PDO $db,
    int $placeId,
    int $areaId,
    int $uploadedBy,
    int $updateId,
    array $photos,
    array &$copiedPaths
): array {
    require_once __DIR__ . '/place-area-media.php';

    if (!$db->inTransaction()) {
        throw new RuntimeException('Area photo approval requires an active transaction.');
    }
    llama_report_verified_target($db, $placeId, 'area', 'map_feature', $areaId);
    llama_location_gallery_assert_room('area', count(llama_place_area_images($db, $placeId, $areaId)), count($photos));
    $newPaths = [];
    $prefix = '/uploads/place-updates/' . $updateId . '/';
    foreach ($photos as $photo) {
        if (!is_array($photo)) {
            throw new RuntimeException('Invalid Area photo record. Approval was cancelled.');
        }
        $source = moderation_photo_path($photo);
        if ($source === '' || !str_starts_with($source, $prefix)) {
            throw new RuntimeException(
                'Area photo is outside its submitted update folder. Approval was cancelled.'
            );
        }
        $copied = moderation_copy_photo_file(
            $source,
            '/uploads/places/' . $placeId . '/areas/' . $areaId,
            (string) ($photo['filename'] ?? '')
        );
        if ($copied === null) {
            throw new RuntimeException('An Area photo file is missing. Approval was cancelled.');
        }

        // Add the copy to the caller's rollback journal before any insert.
        $copiedPaths[] = $copied;
        llama_place_area_image_insert(
            $db,
            $placeId,
            $areaId,
            $copied,
            trim((string) ($photo['alt'] ?? '')) ?: null,
            trim((string) ($photo['caption'] ?? '')) ?: null,
            $uploadedBy > 0 ? $uploadedBy : null,
            'Llama Scout'
        );
        $newPaths[] = $copied;
    }
    return $newPaths;
}

function moderation_remove_tree(string $absolutePath): void
{
    if (!is_dir($absolutePath)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($absolutePath, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($iterator as $item) {
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }

    @rmdir($absolutePath);
}

function moderation_attach_place_photos(
    PDO $db,
    int $placeId,
    int $uploadedBy,
    array $photos,
    string $allowedSourcePrefix
): int {
    if (!$photos) {
        return 0;
    }

    $orderStmt = $db->prepare(
        'SELECT COALESCE(MAX(sort_order), -1) FROM place_images WHERE place_id = ?'
    );
    $orderStmt->execute([$placeId]);
    $sortOrder = ((int) $orderStmt->fetchColumn()) + 1;

    $insert = $db->prepare(
        'INSERT INTO place_images
            (place_id, src, alt_text, is_featured, sort_order, uploaded_by)
         VALUES (?, ?, ?, ?, ?, ?)'
    );

    $existingStmt = $db->prepare(
        'SELECT COUNT(*) FROM place_images WHERE place_id = ?'
    );
    $existingStmt->execute([$placeId]);
    $existingCount = (int) $existingStmt->fetchColumn();
    llama_location_gallery_assert_room('place', $existingCount, count($photos));
    $hasAnyImage = $existingCount > 0;

    $added = 0;

    foreach ($photos as $photo) {
        if (!is_array($photo)) {
            continue;
        }

        $source = moderation_photo_path($photo);

        if ($source === '' || !str_starts_with($source, $allowedSourcePrefix)) {
            continue;
        }

        $moved = moderation_move_photo_file(
            $source,
            '/uploads/places/' . $placeId,
            (string) ($photo['filename'] ?? '')
        );

        if ($moved === null) {
            continue;
        }

        $isFeatured = !$hasAnyImage && $added === 0 ? 1 : 0;

        $insert->execute([
            $placeId,
            $moved,
            trim((string) ($photo['alt'] ?? '')) ?: null,
            $isFeatured,
            $sortOrder,
            $uploadedBy > 0 ? $uploadedBy : null,
        ]);

        $sortOrder++;
        $added++;
    }

    return $added;
}

/** Counts follow the three actionable submission queues, excluding updates. */
function moderation_new_submission_counts(PDO $db): array
{
    $queries = [
        'places' => "SELECT COUNT(*) FROM place_submissions WHERE status IN ('pending','needs-changes')",
        'sites' => "SELECT COUNT(*) FROM place_site_submissions WHERE status = 'pending'",
        'resources' => "SELECT COUNT(*) FROM resource_submissions WHERE status IN ('pending','needs-changes') AND target_resource_id IS NULL",
    ];
    $counts = [];
    foreach ($queries as $key => $sql) {
        try {
            $counts[$key] = (int) $db->query($sql)->fetchColumn();
        } catch (PDOException) {
            // The Site and Resource submission tables are optional on older installs.
            $counts[$key] = 0;
        }
    }
    return $counts;
}

/** Site updates share place_update_submissions; the persisted scope identifies them.
 *  Malformed or legacy non-Site payloads remain visible in the Places queue. */
function moderation_update_tab_sql(): string
{
    return "CASE WHEN JSON_VALID(pus.proposed_changes) THEN
        CASE WHEN BINARY JSON_UNQUOTE(JSON_EXTRACT(pus.proposed_changes, '$.__scoped_report__.scope')) = 'site'
            THEN 'sites' ELSE 'places' END
        ELSE 'places' END";
}

function moderation_update_counts(PDO $db): array
{
    $counts = ['places' => 0, 'sites' => 0, 'resources' => 0];
    try {
        $scopeSql = moderation_update_tab_sql();
        $rows = $db->query(
            "SELECT $scopeSql AS queue_tab, COUNT(*) AS queue_count
             FROM place_update_submissions pus
             INNER JOIN places p ON p.id = pus.place_id
             INNER JOIN users u ON u.id = pus.user_id
             WHERE pus.status IN ('pending','needs-changes')
             GROUP BY queue_tab"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $counts[$row['queue_tab']] = (int) $row['queue_count'];
        }
    } catch (PDOException $exception) {
        error_log('Admin Place/Site update count error: ' . $exception->getMessage());
    }
    try {
        $counts['resources'] = (int) $db->query(
            "SELECT COUNT(*) FROM resource_submissions
             WHERE status IN ('pending','needs-changes') AND target_resource_id IS NOT NULL"
        )->fetchColumn();
    } catch (PDOException) {
        // Resource submission storage may not yet be installed.
    }
    return $counts;
}

/** Display the exact recorded update target without changing its moderation workflow. */
function moderation_update_queue_details(array $item): array
{
    if (!empty($item['is_resource'])) {
        return ['tab' => 'resources', 'type' => 'Resource Update', 'target_label' => '', 'change_count' => null];
    }
    $proposed = moderation_decode_json($item['proposed'] ?? $item['proposed_changes'] ?? '');
    $payload = $proposed['__scoped_report__'] ?? null;
    $scope = is_array($payload) ? ($payload['scope'] ?? '') : '';
    $type = match ($scope) {
        'site' => 'Site Update',
        'area' => 'Legacy Area Update',
        default => 'Place Update',
    };
    $label = '';
    $count = count($proposed);
    if (is_array($payload)) {
        $label = is_string($payload['target_label'] ?? null) ? trim($payload['target_label']) : '';
        if ($label === '' && in_array($scope, ['area', 'site'], true)) {
            $id = (int) ($payload['id'] ?? 0);
            $label = ucfirst($scope) . ($id > 0 ? ' #' . $id : '');
        }
        $count = count((array) ($payload['answers'] ?? []))
            + count((array) ($payload['site_identity'] ?? []));
        if (!isset($payload['answers']) && isset($payload['field_key'])) {
            $count++;
        }
    }
    return [
        'tab' => $scope === 'site' ? 'sites' : 'places',
        'type' => $type,
        'target_label' => $label,
        'change_count' => $count,
    ];
}

function moderation_dashboard_counts(PDO $db): array
{
    $queries = [
        'reports' => "SELECT COUNT(*) FROM place_reports WHERE status IN ('open','investigating')",
    ];

    $counts = [
        'new_places' => array_sum(moderation_new_submission_counts($db)),
        'updates' => array_sum(moderation_update_counts($db)),
    ];

    foreach ($queries as $key => $sql) {
        $counts[$key] = (int) $db->query($sql)->fetchColumn();
    }

    return $counts;
}

function moderation_new_place_queue(PDO $db): array
{
    $stmt = $db->query(
        "SELECT
            ps.*,
            u.username,
            u.display_name,
            u.status AS user_status
         FROM place_submissions ps
         INNER JOIN users u ON u.id = ps.user_id
         WHERE ps.status IN ('pending','needs-changes')
         ORDER BY ps.submitted_at ASC, ps.id ASC"
    );

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function moderation_update_queue(PDO $db, ?string $tab = null): array
{
    if ($tab !== null && !in_array($tab, ['places', 'sites'], true)) {
        throw new InvalidArgumentException('Invalid Place/Site update queue.');
    }
    $filter = $tab === null ? '' : " AND (" . moderation_update_tab_sql() . ") = '$tab'";
    $stmt = $db->query(
        "SELECT
            pus.*,
            p.name AS place_name,
            p.slug AS place_slug,
            p.status AS place_status,
            u.username,
            u.display_name
         FROM place_update_submissions pus
         INNER JOIN places p ON p.id = pus.place_id
         INNER JOIN users u ON u.id = pus.user_id
         WHERE pus.status IN ('pending','needs-changes')"
         . $filter .
         " ORDER BY pus.submitted_at ASC, pus.id ASC"
    );

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function moderation_report_queue(PDO $db): array
{
    $stmt = $db->query(
        "SELECT
            pr.*,
            p.name AS place_name,
            p.slug AS place_slug,
            u.username,
            u.display_name,
            (
                SELECT COUNT(*)
                FROM place_report_images pri
                WHERE pri.report_id = pr.id
            ) AS image_count
         FROM place_reports pr
         INNER JOIN places p ON p.id = pr.place_id
         INNER JOIN users u ON u.id = pr.user_id
         WHERE pr.status IN ('open','investigating')
         ORDER BY pr.created_at ASC, pr.id ASC"
    );

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function moderation_submission(PDO $db, int $submissionId, bool $lock = false): ?array
{
    $stmt = $db->prepare(
        'SELECT
            ps.*,
            u.username,
            u.display_name
         FROM place_submissions ps
         INNER JOIN users u ON u.id = ps.user_id
         WHERE ps.id = ?
         LIMIT 1' . ($lock ? ' FOR UPDATE' : '')
    );
    $stmt->execute([$submissionId]);

    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        return null;
    }

    $row['data'] = moderation_decode_json($row['submission_data'] ?? '');

    return $row;
}

function moderation_update(PDO $db, int $updateId, bool $lock = false): ?array
{
    $stmt = $db->prepare(
        'SELECT
            pus.*,
            p.name AS place_name,
            p.slug AS place_slug,
            p.status AS place_status,
            u.username,
            u.display_name
         FROM place_update_submissions pus
         INNER JOIN places p ON p.id = pus.place_id
         INNER JOIN users u ON u.id = pus.user_id
         WHERE pus.id = ?
         LIMIT 1' . ($lock ? ' FOR UPDATE' : '')
    );
    $stmt->execute([$updateId]);

    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        return null;
    }

    $row['proposed'] = moderation_decode_json($row['proposed_changes'] ?? '');
    $row['original'] = moderation_decode_json($row['original_values'] ?? '');
    $row['photo_list'] = moderation_decode_json($row['photos'] ?? '');

    return $row;
}

function moderation_report(PDO $db, int $reportId): ?array
{
    $stmt = $db->prepare(
        'SELECT
            pr.*,
            p.name AS place_name,
            p.slug AS place_slug,
            u.username,
            u.display_name
         FROM place_reports pr
         INNER JOIN places p ON p.id = pr.place_id
         INNER JOIN users u ON u.id = pr.user_id
         WHERE pr.id = ?
         LIMIT 1'
    );
    $stmt->execute([$reportId]);

    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        return null;
    }

    $images = $db->prepare(
        'SELECT * FROM place_report_images WHERE report_id = ? ORDER BY sort_order ASC, id ASC'
    );
    $images->execute([$reportId]);
    $row['images'] = $images->fetchAll(PDO::FETCH_ASSOC);

    return $row;
}


function moderation_award_badge(PDO $db, int $userId, string $slug): void
{
    llama_badge_award_system_by_slug(
        $db,
        $userId,
        $slug,
        null,
        'Earned from an approved Place contribution.'
    );
}

function moderation_insert_contribution(
    PDO $db,
    int $placeId,
    int $userId,
    ?int $submissionId,
    string $type,
    string $roleAtTime,
    ?string $visitedAt,
    int $approvedBy,
    int $points,
    ?array $fieldsChanged = null,
    ?string $notes = null
): int {
    $stmt = $db->prepare(
        'INSERT INTO place_contributions
            (place_id, user_id, submission_id, contribution_type, status,
             role_at_time, visited_at, submitted_at, approved_at, moderated_by,
             points_awarded, fields_changed, notes)
         VALUES
            (?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, ?, ?, ?, ?)'
    );

    $stmt->execute([
        $placeId,
        $userId,
        $submissionId,
        $type,
        'approved',
        $roleAtTime !== '' ? $roleAtTime : 'user',
        $visitedAt ?: null,
        $approvedBy,
        max(0, $points),
        $fieldsChanged ? json_encode(array_values($fieldsChanged), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null,
        $notes,
    ]);

    $contributionId =
        (int) $db->lastInsertId();

    if ($points !== 0) {
        llama_points_record(
            $db,
            $userId,
            $points,
            'place_contribution',
            $contributionId,
            'Approved ' .
                str_replace('_', ' ', $type) .
                ' contribution.',
            $approvedBy,
            $contributionId
        );
    }

    return $contributionId;
}

function moderation_insert_place_child_row(
    PDO $db,
    string $table,
    int $placeId,
    array $data
): void {
    $allowed = [
        'place_amenities',
        'place_connectivity',
        'place_details',
        'place_sensory_details',
        'place_rules',
        'place_experience',
    ];

    if (
        !in_array(
            $table,
            $allowed,
            true
        )
        || !$data
    ) {
        return;
    }

    $columns = [];
    $values = [];

    foreach ($data as $key => $value) {
        if (!preg_match('/^[a-z0-9_]+$/', (string) $key)) {
            continue;
        }

        $columns[] = (string) $key;

        if (is_bool($value)) {
            $values[] =
                $value
                    ? 1
                    : 0;

            continue;
        }

        /*
         * Structured Place Report fields such as Landscape details
         * and Views are submitted as arrays. Store those arrays as
         * JSON instead of passing a PHP array directly to PDO.
         */
        if (is_array($value)) {
            $values[] =
                json_encode(
                    array_values($value),
                    JSON_UNESCAPED_SLASHES
                    | JSON_UNESCAPED_UNICODE
                    | JSON_THROW_ON_ERROR
                );

            continue;
        }

        $values[] = $value;
    }

    if (!$columns) {
        return;
    }

    $quoted =
        array_map(
            static fn(string $column): string =>
                '`' . $column . '`',
            $columns
        );

    $stmt = $db->prepare(
        'INSERT INTO `' .
        $table .
        '` (
            `place_id`,
            ' .
            implode(', ', $quoted) .
        ') VALUES (
            ?,
            ' .
            implode(
                ', ',
                array_fill(
                    0,
                    count($columns),
                    '?'
                )
            ) .
        ')'
    );

    $stmt->execute(
        array_merge(
            [$placeId],
            $values
        )
    );
}

function moderation_insert_submission_report_data(
    PDO $db,
    int $placeId,
    array $data,
    ?int $siteId = null
): void
{
    llama_place_report_publish_submission($db, $placeId, $data, $siteId);
}

/**
 * Attach the first Site's submitted photos only after its canonical identity
 * exists. The original contribution files remain until outer approval commit.
 */
function moderation_attach_first_site_photos_transactional(
    PDO $db,
    int $submissionId,
    int $placeId,
    int $siteId,
    int $contributorId,
    array $photos,
    array &$copiedPaths
): array {
    require_once __DIR__ . '/place-campsite-media.php';
    require_once __DIR__ . '/place-report/site-submission-photos.php';

    if (!$db->inTransaction()) {
        throw new RuntimeException('First Site photo publication requires an active transaction.');
    }
    $photos = llama_place_report_first_site_photos(['site_photos' => $photos], $submissionId);
    if (count(llama_place_campsite_images($db, $placeId, $siteId)) + count($photos)
        > llama_location_gallery_photo_limit('site')) {
        throw new RuntimeException('The first Site would exceed its 15-photo gallery.');
    }
    $newPaths = [];
    foreach ($photos as $photo) {
        $copied = moderation_copy_photo_file(
            llama_place_report_photo_path($photo),
            '/uploads/places/' . $placeId . '/sites/' . $siteId,
            (string) ($photo['filename'] ?? '')
        );
        if ($copied === null) {
            throw new RuntimeException('A first Site photo is missing. Approval was cancelled.');
        }
        $copiedPaths[] = $copied;
        $newPaths[] = $copied;
        llama_place_campsite_image_insert(
            $db, $placeId, $siteId, $copied,
            trim((string) ($photo['alt'] ?? '')) ?: null,
            null, $contributorId, 'Llama Scout'
        );
    }
    return $newPaths;
}

function moderation_approve_new_place(
    PDO $db,
    int $submissionId,
    int $reviewedBy,
    string $publishStatus,
    string $reviewNotes,
    int $points = 0,
    array &$copiedPhotoPaths = []
): int {
    if (!in_array($publishStatus, ['active', 'featured'], true)) {
        throw new InvalidArgumentException('Choose Active or Featured for the published Place.');
    }

    if (!$db->inTransaction()) {
        throw new RuntimeException('New Place approval requires an active database transaction.');
    }

    $submission = moderation_submission($db, $submissionId, true);

    if (!$submission) {
        throw new RuntimeException('The Place submission could not be found.');
    }

    if (!in_array((string) $submission['status'], ['pending', 'needs-changes'], true)) {
        throw new RuntimeException('This Place submission is no longer awaiting review.');
    }

    if (!empty($submission['place_id'])) {
        throw new RuntimeException('This submission is already linked to a Place.');
    }

$data = $submission['data'];
// New one-target Place reports never manufacture a child Site or Area.
// Existing unmarked pending submissions retain their original approved bundle.
$submissionTargetKind = (string) ($data['_submission_target_kind'] ?? '');
if ($submissionTargetKind !== '' && $submissionTargetKind !== 'place') {
    throw new InvalidArgumentException('Unsupported new Place report target kind.');
}
$placeOnlySubmission = $submissionTargetKind === 'place';
if ($placeOnlySubmission) {
    llama_new_place_assert_single_target($data);
    llama_new_place_assert_pending_applicability($data);
}
llama_place_report_validate_new_place_minimum($data, count((array) ($data['photos'] ?? [])));

$pointInput =
    llama_place_report_scoring_input_from_data(
        $data
    );

$newPlacePointEstimate =
    llama_points_estimate_new_place(
        $db,
        $pointInput,
        count(
            is_array(
                $data['photos']
                ?? null
            )
                ? $data['photos']
                : []
        ),
        $placeOnlySubmission
    );

$points =
    (int) (
        $newPlacePointEstimate[
            'estimated_points'
        ]
        ?? 0
    );

$minimumApprovalPercent =
    llama_points_policy_required(
        $db,
        'new_place_minimum_approval_percent'
    );

$completionPercent =
    (int) (
        $newPlacePointEstimate[
            'completion_percent'
        ]
        ?? 0
    );

if (
    $completionPercent
    < $minimumApprovalPercent
) {
    throw new RuntimeException(
        'This Place is only '
        . $completionPercent
        . '% complete. It must be at least '
        . $minimumApprovalPercent
        . '% complete before approval.'
    );
}

$name = trim(
    (string) (
        $data['name']
        ?? $submission['place_name']
        ?? ''
    )
);
    if ($name === '') {
        throw new RuntimeException('The submitted Place has no name.');
    }

    $latitude = isset($data['latitude']) && $data['latitude'] !== '' ? (float) $data['latitude'] : null;
    $longitude = isset($data['longitude']) && $data['longitude'] !== '' ? (float) $data['longitude'] : null;

    if (($latitude === null) !== ($longitude === null)) {
        throw new RuntimeException('Latitude and longitude must both be present or both be blank.');
    }

    $slug = moderation_unique_slug($db, $name);

    $stmt = $db->prepare(
        'INSERT INTO places
            (slug, name, type, status, status_changed_at, status_changed_by,
             source_type, created_by, description, public_latitude, public_longitude,
             sensory_summary, access_summary, latitude, longitude, elevation_feet,
             road, city, county, state, region, land_manager, land_type, published_at)
         VALUES
            (?, ?, ?, ?, CURRENT_TIMESTAMP, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)'
    );

    $stmt->execute([
        $slug,
        $name,
        trim((string) ($data['type'] ?? 'other')) ?: 'other',
        $publishStatus,
        $reviewedBy,
        'community-scouted',
        (int) $submission['user_id'],
        trim((string) ($data['description'] ?? '')) ?: null,
        $latitude !== null ? round($latitude, 1) : null,
        $longitude !== null ? round($longitude, 1) : null,
        trim((string) ($data['sensory_summary'] ?? '')) ?: null,
        trim((string) ($data['access_summary'] ?? '')) ?: null,
        $latitude,
        $longitude,
        isset($data['elevation_feet']) && $data['elevation_feet'] !== '' ? (int) $data['elevation_feet'] : null,
        trim((string) ($data['road'] ?? '')) ?: null,
        trim((string) ($data['city'] ?? '')) ?: null,
        trim((string) ($data['county'] ?? '')) ?: null,
        trim((string) ($data['state'] ?? '')) ?: null,
        trim((string) ($data['region'] ?? '')) ?: null,
        trim((string) ($data['land_manager'] ?? '')) ?: null,
        trim((string) ($data['land_type'] ?? '')) ?: null,
    ]);

    $placeId = (int) $db->lastInsertId();

    $submissionAnswers =
        llama_place_report_submission_answers(
            $data
        );

    $firstSite = null;
    if (!$placeOnlySubmission) {
        $firstSite = llama_place_report_create_submission_site(
            $db,
            $placeId,
            $submissionAnswers['site_answers'],
            $data['_first_site_coordinates'] ?? null
        );
    }

    $photos =
        is_array(
            $data['photos']
            ?? null
        )
            ? $data['photos']
            : [];

    $copyJournalStart =
        count(
            $copiedPhotoPaths
        );

    moderation_attach_place_photos_transactional(
        $db,
        $placeId,
        (int) $submission['user_id'],
        $photos,
        '/uploads/place-submissions/'
        . $submissionId
        . '/',
        $copiedPhotoPaths
    );

    $reportPhotoPaths =
        array_slice(
            $copiedPhotoPaths,
            $copyJournalStart
        );

    if ($placeOnlySubmission) {
        // Exactly one target in history and current answers. No first-Site
        // record, gallery, or Site/Area answer is written in this branch.
        llama_scout_report_record_approved_new_place_only(
            $db, $submissionId, $submission, $placeId, $submissionAnswers,
            $reviewedBy, $reviewNotes, $photos, $reportPhotoPaths
        );
        llama_place_report_publish_data(
            $db, $placeId, $data, $submissionAnswers['place_keys']
        );
    } else {
        $sitePhotos = llama_place_report_first_site_photos($data, $submissionId);
        $sitePhotoPaths = moderation_attach_first_site_photos_transactional(
            $db,
            $submissionId,
            $placeId,
            (int) $firstSite['id'],
            (int) $submission['user_id'],
            $sitePhotos,
            $copiedPhotoPaths
        );

        llama_scout_report_record_approved_new_place_bundle(
            $db,
            $submissionId,
            $submission,
            $placeId,
            $firstSite,
            $submissionAnswers,
            $reviewedBy,
            $reviewNotes,
            $photos,
            $reportPhotoPaths,
            $sitePhotos,
            $sitePhotoPaths
        );

        moderation_insert_submission_report_data(
            $db,
            $placeId,
            $data,
            (int) $firstSite['id']
        );
    }

    // A brand-new Place can submit its first Area in the same review bundle
    // as its first Site. Create a canonical Area record with no marker and
    // publish its own answers without changing any Place or Site facts.
    if (is_array($data['_first_area'] ?? null)) {
        require_once __DIR__ . '/area-submissions.php';
        $firstAreaId = llama_area_publish_unmapped(
            $db, $placeId, (int) $submission['user_id'],
            $reviewedBy, $data['_first_area']
        );
        $firstArea = llama_report_verified_target(
            $db, $placeId, 'area', 'map_feature', $firstAreaId
        );
        if ((int) $firstArea['id'] !== $firstAreaId) {
            throw new RuntimeException('The first Area was not published. Place approval was rolled back.');
        }
    }

    // Verify the first Site and every approved Site answer were published
    // in this transaction before the Add Place approval can be committed.
    if (!$placeOnlySubmission) {
    $firstSiteId = (int) $firstSite['id'];
    $publishedFirstSite = llama_place_campsite($db, $placeId, $firstSiteId);
    if (!$publishedFirstSite) {
        throw new RuntimeException(
            'The approved Place has no published first Site. Approval was cancelled.'
        );
    }

    $publishedSiteAnswers = llama_scoped_report_load(
        $db,
        $placeId,
        'site',
        $firstSiteId,
        'campsite_record'
    );
    foreach ($submissionAnswers['site_answers'] as $key => $value) {
        if (
            !array_key_exists($key, $publishedSiteAnswers)
            || llama_scout_report_json($publishedSiteAnswers[$key])
                !== llama_scout_report_json($value)
        ) {
            throw new RuntimeException(
                'An approved first-Site answer was not published. Approval was cancelled.'
            );
        }
    }

    }
    // Check Place-wide answers against the canonical published projection.
    // The check runs inside the approval transaction, before committing.
    $publishedPlaceAnswers = llama_place_report_current_place_answers($db, $placeId);
    foreach ($submissionAnswers['place_answers'] as $key => $submittedValue) {
        $field = llama_place_report_fields()[$key] ?? null;
        // The publisher only mirrors Place fields with a registered
        // storage mapping. Other approved observations live in the
        // immutable ledger and have no current-table row to read back.
        if (!is_array($field)) {
            throw new RuntimeException('An approved Place question is not registered.');
        }
        if (!llama_place_report_storage_definition($field)) {
            continue;
        }
        $publishedAnswer = $publishedPlaceAnswers[$key] ?? null;
        if (!is_array($field) || !is_array($publishedAnswer) || empty($publishedAnswer['recorded'])) {
            throw new RuntimeException(
                'An approved Place answer was not published. Approval was cancelled.'
            );
        }

        $expected = llama_place_report_submission_answer($field, $submittedValue);
        if (
            ($publishedAnswer['state'] ?? '') !== $expected['state']
            || (
                $expected['state'] === 'answered'
                && !llama_place_report_values_equal(
                    $publishedAnswer['value'] ?? null,
                    $expected['value'],
                    $field
                )
            )
        ) {
            throw new RuntimeException(
                'An approved Place answer did not match the published value. Approval was cancelled.'
            );
        }
    }

    $provenance = $db->prepare(
        'INSERT INTO place_provenance
            (place_id, origin_type, original_contributor_id, original_submission_id, established_at)
         VALUES (?, ?, ?, ?, CURRENT_TIMESTAMP)'
    );
    $provenance->execute([
        $placeId,
        'community',
        (int) $submission['user_id'],
        $submissionId,
    ]);

    $history = $db->prepare(
        'INSERT INTO place_status_history
            (place_id, old_status, new_status, reason, changed_by)
         VALUES (?, NULL, ?, ?, ?)'
    );
    $history->execute([
        $placeId,
        $publishStatus,
        'Created from approved Place submission #' . $submissionId . '.',
        $reviewedBy,
    ]);

    $visitedAt = trim((string) ($data['visited_at'] ?? ''));
    if ($visitedAt !== '' && strlen($visitedAt) === 10) {
        $visitedAt .= ' 00:00:00';
    }

    moderation_insert_contribution(
        $db,
        $placeId,
        (int) $submission['user_id'],
        $submissionId,
        'new_place',
        trim((string) ($submission['role_at_submission'] ?? 'user')),
        $visitedAt !== '' ? $visitedAt : null,
        $reviewedBy,
        $points,
        null,
        $reviewNotes !== '' ? $reviewNotes : null
    );

    moderation_award_badge($db, (int) $submission['user_id'], 'first-contribution');
    moderation_award_badge($db, (int) $submission['user_id'], 'first-place');

    $update = $db->prepare(
        'UPDATE place_submissions
         SET status = ?, place_id = ?, reviewed_at = CURRENT_TIMESTAMP,
             reviewed_by = ?, review_notes = ?
         WHERE id = ?'
    );
    $update->execute([
        'approved',
        $placeId,
        $reviewedBy,
        $reviewNotes !== '' ? $reviewNotes : null,
        $submissionId,
    ]);

    // Link any independently submitted Sites to this exact newly published
    // Place in the same approval transaction. Do not approve the Sites here.
    require_once __DIR__ . '/site-submissions.php';
    llama_site_link_approved_parent($db, $submissionId, (int) $submission['user_id'], $placeId);

    /*
     * Do not remove the source submission folder here.
     *
     * The caller still has database work to perform before COMMIT.
     * Source files are removed only after the outer approval transaction
     * has committed successfully.
     */

    return $placeId;
}

function moderation_set_submission_status(
    PDO $db,
    int $submissionId,
    int $reviewedBy,
    string $status,
    string $reviewNotes
): void {
    if (!in_array($status, ['needs-changes', 'rejected'], true)) {
        throw new InvalidArgumentException('Invalid submission moderation status.');
    }

    $stmt = $db->prepare(
        "UPDATE place_submissions
         SET status = ?, reviewed_at = CURRENT_TIMESTAMP,
             reviewed_by = ?, review_notes = ?
         WHERE id = ?
           AND status IN ('pending','needs-changes')"
    );
    $stmt->execute([
        $status,
        $reviewedBy,
        $reviewNotes !== '' ? $reviewNotes : null,
        $submissionId,
    ]);

    if ($stmt->rowCount() !== 1) {
        throw new RuntimeException('The Place submission could not be updated.');
    }

    /*
     * File cleanup is intentionally deferred to the controller.
     *
     * Rejection runs inside a larger moderation transaction. Deleting
     * contributor files here would be irreversible if a later audit or
     * history write failed and the database transaction rolled back.
     */
}

function moderation_place_update_definitions(): array
{
    require_once __DIR__ . '/place-update.php';
    return llama_place_update_definitions();
}

function moderation_current_update_value(PDO $db, int $placeId, string $path, bool $lock = false): mixed
{
    require_once __DIR__ . '/place-update.php';
    return llama_place_update_current_value($db, $placeId, $path, $lock);
}

function moderation_values_match(
    mixed $current,
    mixed $original
): bool {
    if (
        $current === null
        && $original === null
    ) {
        return true;
    }

    if (
        $current === null
        || $original === null
    ) {
        return false;
    }

    if (is_bool($original)) {
        return (int) $current
            === ($original ? 1 : 0);
    }

    return (string) $current
        === (string) $original;
}

function moderation_apply_update_field(PDO $db, int $placeId, string $path, mixed $value): void
{
    llama_place_report_apply_published_field($db, $placeId, $path, $value);
}

function moderation_set_update_status(
    PDO $db,
    int $updateId,
    int $reviewedBy,
    string $status,
    string $reviewNotes
): void {
    if (!in_array($status, ['needs-changes', 'rejected'], true)) {
        throw new InvalidArgumentException('Invalid update moderation status.');
    }

    $stmt = $db->prepare(
        "UPDATE place_update_submissions
         SET status = ?, reviewed_by = ?, review_notes = ?,
             reviewed_at = CURRENT_TIMESTAMP
         WHERE id = ?
           AND status IN ('pending','needs-changes')"
    );

    $stmt->execute([
        $status,
        $reviewedBy,
        $reviewNotes !== '' ? $reviewNotes : null,
        $updateId,
    ]);

    if ($stmt->rowCount() !== 1) {
        throw new RuntimeException('The Place update could not be updated.');
    }

    /*
     * File cleanup is intentionally deferred to the controller.
     *
     * The contributor's update files are removed only after the
     * surrounding rejection transaction has committed successfully.
     */
}

function moderation_set_report_status(
    PDO $db,
    int $reportId,
    int $reviewedBy,
    string $status,
    string $resolutionNotes
): void {
    if (!in_array($status, ['open', 'investigating', 'resolved', 'dismissed'], true)) {
        throw new InvalidArgumentException('Invalid report status.');
    }

    $reviewedAt = in_array($status, ['resolved', 'dismissed'], true)
        ? 'CURRENT_TIMESTAMP'
        : 'NULL';

    $stmt = $db->prepare(
        'UPDATE place_reports
         SET status = ?,
             reviewed_by = ?,
             reviewed_at = ' . $reviewedAt . ',
             resolution_notes = ?
         WHERE id = ?'
    );

    $stmt->execute([
        $status,
        $reviewedBy,
        $resolutionNotes !== '' ? $resolutionNotes : null,
        $reportId,
    ]);

    if ($stmt->rowCount() !== 1) {
        $exists = $db->prepare('SELECT id FROM place_reports WHERE id = ? LIMIT 1');
        $exists->execute([$reportId]);

        if (!$exists->fetchColumn()) {
            throw new RuntimeException('The Place report could not be found.');
        }
    }
}


/** Site update evidence stays in the Site gallery, not its parent Place. */
function moderation_attach_site_update_photos_transactional(
    PDO $db, int $placeId, int $siteId, int $contributorId, int $updateId,
    array $photos, array &$copiedPaths
): void {
    if (!$db->inTransaction()) throw new RuntimeException('Site photo approval requires a transaction.');
    if (!$photos) return;
    require_once __DIR__ . '/place-campsite-media.php';
    llama_report_verified_target($db,$placeId,'site','campsite_record',$siteId);
    llama_location_gallery_assert_room('site',count(llama_place_campsite_images($db,$placeId,$siteId)),count($photos));
    foreach ($photos as $photo) {
        $path = is_array($photo) ? moderation_photo_path($photo) : '';
        if ($path === '' || !str_starts_with($path,'/uploads/place-updates/'.$updateId.'/')) {
            throw new RuntimeException('Invalid Site update photo. Approval was cancelled.');
        }
        $copy = moderation_copy_photo_file($path,'/uploads/places/'.$placeId.'/sites/'.$siteId,(string)($photo['filename']??''));
        if ($copy === null) throw new RuntimeException('Site update photo is missing. Approval was cancelled.');
        $copiedPaths[]=$copy;
        llama_place_campsite_image_insert($db,$placeId,$siteId,$copy,trim((string)($photo['alt']??'')) ?: null,
            trim((string)($photo['caption']??'')) ?: null,$contributorId,'Llama Scout');
    }
}
