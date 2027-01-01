<?php

declare(strict_types=1);

require_once __DIR__ . '/admin-resources.php';
require_once __DIR__ . '/admin-moderation.php';
require_once __DIR__ . '/resource-report-field-reconciliation.php';
require_once __DIR__ . '/resource-submission-photos.php';
require_once __DIR__ . '/resource-report-history-writer.php';
require_once __DIR__ . '/resource-observations.php';
require_once __DIR__ . '/points.php';
require_once __DIR__ . '/automatic-badges.php';
require_once __DIR__ . '/resource-contribution-points.php';

function llama_resource_submissions_ready(PDO $db): bool
{
    try {
        $db->query('SELECT id FROM resource_submissions LIMIT 1');
        return true;
    } catch (PDOException) {
        return false;
    }
}

function llama_resource_review_notes_ready(PDO $db): bool
{
    try {
        return $db->query('SELECT review_notes FROM resource_submissions LIMIT 0') !== false;
    } catch (PDOException) {
        return false;
    }
}

/** Pending references are submission IDs, never published Place IDs. */
function llama_resource_pending_parent_id(mixed $reference): int
{
    return is_string($reference) && preg_match('/^pending:([1-9][0-9]*)$/D', $reference, $m)
        && filter_var($m[1], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) !== false
        ? (int) $m[1] : 0;
}

/** Only the parent submission's own Scout can attach new Resources. */
function llama_resource_pending_parent(PDO $db, int $pendingId, int $userId, bool $lock = false): array
{
    if ($pendingId < 1 || $userId < 1) return [];
    $stmt = $db->prepare('SELECT id, place_id, place_name, status FROM place_submissions
        WHERE id = ? AND user_id = ? LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute([$pendingId, $userId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
}

function llama_resource_submission_queue(PDO $db, ?bool $updates = null, int $limit = 0): array
{
    if (!llama_resource_submissions_ready($db)) {
        return [];
    }

    $sql = "SELECT rs.id, rs.name AS place_name, rs.status, rs.target_resource_id,
                   rs.created_at AS submitted_at, u.display_name, u.username,
                   COALESCE(NULLIF(u.display_name, ''), NULLIF(u.username, ''), 'Former Llama Scout Member') AS contributor_name,
                   " . admin_moderation_avatar_sql('u') . " AS profile_image_src,
                   1 AS is_resource,
                   CASE WHEN JSON_UNQUOTE(JSON_EXTRACT(rs.form_data, '$.parent_place_id'))
                       REGEXP '^([1-9][0-9]*|pending:[1-9][0-9]*)$' THEN 1 ELSE 0 END AS is_facility,
                   JSON_UNQUOTE(JSON_EXTRACT(rs.form_data, '$.parent_place_id')) AS parent_reference
            FROM resource_submissions rs
            LEFT JOIN users u ON u.id = rs.submitted_by
            WHERE rs.status IN ('pending', 'needs-changes')";
    if ($updates !== null) {
        $sql .= $updates ? ' AND rs.target_resource_id IS NOT NULL' : ' AND rs.target_resource_id IS NULL';
    }
    $sql .= ' ORDER BY rs.created_at ASC, rs.id ASC';
    if ($limit > 0) {
        $sql .= ' LIMIT ' . $limit;
    }
    return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

function llama_resource_merge_queue(array $places, array $resources): array
{
    $items = array_merge($places, $resources);
    usort($items, static fn (array $a, array $b): int => strcmp($a['submitted_at'], $b['submitted_at']));
    return $items;
}

function llama_resource_submission_input(array $input): array
{
    // One Resource field catalog powers the contributor allow-list and the
    // read-only reconciliation audit. No new write keys are introduced.
    $fields = array_fill_keys(llama_resource_report_submittable_field_keys(), true);
    $data = array_intersect_key($input, $fields);
    // The shared Add/Update form always sends experience_present. When its
    // last selected Service is removed, the browser legitimately sends no
    // nested Experience inputs. On a needs-changes revision, replacing the
    // old pending payload must clear those old answers, not carry them forward.
    if (array_key_exists('experience_present', $data)
        && !array_key_exists('experience', $data)) {
        $data['experience'] = [];
    }
    foreach ($data as $key => $value) {
        if ($key === 'experience') {
            if (!is_array($value)) {
                throw new InvalidArgumentException('Check the Experience answers.');
            }
            continue; // Nested Experience answers are validated against the canonical catalog below.
        }
        if (in_array($key, ['weekly_hours', 'services'], true)) {
            if (!is_array($value)) {
                throw new InvalidArgumentException('Check the hours and services.');
            }
            foreach ($value as $row) {
                if (!is_array($row) || count(array_filter($row, 'is_scalar')) !== count($row)) {
                    throw new InvalidArgumentException('Check the hours and services.');
                }
            }
        } elseif (!is_scalar($value)) {
            throw new InvalidArgumentException('Check the Resource fields.');
        }
    }
    return $data;
}

function llama_resource_active_record(PDO $db, int $resourceId): array
{
    return llama_resources($db, $resourceId)[0] ?? [];
}

function llama_resource_snapshot(array $resource): string
{
    unset($resource['images'], $resource['featured_image']);
    // The additive migration must not invalidate older pending update hashes.
    if (($resource['access_policy'] ?? 'unknown') === 'unknown') {
        unset($resource['access_policy']);
    }
    if (($resource['county'] ?? '') === '') {
        unset($resource['county']);
    }
    return hash('sha256', json_encode($resource, JSON_THROW_ON_ERROR));
}

function llama_resource_submit(
    PDO $db,
    int $userId,
    array $input,
    int $resourceId = 0,
    string $baseSnapshot = '',
    int $revisionId = 0,
    string $photoStageToken = '',
    array $submittedPhotos = [],
    array $removedPhotoPaths = [],
    array $publishedPhotoOrder = [],
    bool $partialObservation = false
): void
{
    if ($userId < 1 || !llama_resource_submissions_ready($db)) {
        throw new RuntimeException('Resource submissions are currently unavailable.');
    }

    $data = llama_resource_submission_input($input);
    if ($resourceId > 0) {
        $current = llama_resource_active_record($db, $resourceId);
        if (!$current || !hash_equals(llama_resource_snapshot($current), $baseSnapshot)) {
            throw new InvalidArgumentException('The Resource changed. Reopen its current record and try again.');
        }
    }

    if ($partialObservation) {
        if ($resourceId<1) throw new InvalidArgumentException('Select an existing Resource.');
        $observation=llama_resource_observation_merge($current,$data);
        $data=$observation['full'];
        $data['_resource_observation']=$observation['patch'];
    }
    $pendingParentId = llama_resource_pending_parent_id($data['parent_place_id'] ?? null);
    $validationData = $data;
    $unpublishedParentId = 0;
    if ($pendingParentId > 0) {
        if ($resourceId > 0) throw new InvalidArgumentException('Only a new Resource can select a pending Parent Place.');
        $parent = llama_resource_pending_parent($db, $pendingParentId, $userId);
        if (!$parent) throw new InvalidArgumentException('Choose a Parent Place you can access.');
        if ($parent['status'] === 'approved' && (int) $parent['place_id'] > 0) {
            $validationData['parent_place_id'] = (int) $parent['place_id'];
        } elseif (in_array($parent['status'], ['pending', 'needs-changes'], true) && (int) $parent['place_id'] === 0) {
            $validationData['parent_place_id'] = 0;
            $unpublishedParentId = $pendingParentId;
        } else {
            throw new InvalidArgumentException('The selected Parent Place is no longer available.');
        }
    }
    $resource = llama_resource_prepare_input($db, $resourceId, $validationData, $unpublishedParentId);
    $data['experience'] = llama_resource_experience_clean(
        $data['experience'] ?? [], array_keys($resource['services'])
    );
    if ($data['experience'] !== [] && !llama_resource_experience_ready($db)) {
        throw new InvalidArgumentException('Run the Experience database migration before submitting answers.');
    }
    if ($resource['parentPlaceId'] > 0) {
        $visibleParent = $db->prepare('SELECT p.id FROM places p WHERE p.id = ?
            AND p.status IN ("active", "featured")
            AND ' . llama_place_visibility_sql('p', $userId) . ' LIMIT 1');
        $visibleParent->execute([$resource['parentPlaceId']]);
        if (!$visibleParent->fetchColumn()) {
            throw new InvalidArgumentException('Choose a Parent Place you can access.');
        }
    }
    $identity = $resourceId > 0 ? 'resource:' . $resourceId
        : ($pendingParentId > 0 ? 'new:pending-place-' . $pendingParentId . '-' . llama_resource_slug($resource['name'])
            : 'new:' . $resource['slug']);
    $key = hash('sha256', $userId . ':' . $identity);
    $photoContext = $resourceId > 0 ? 'update-resource' : 'add-resource';
    $newPhotos = [];
    $removedPhotos = [];

    if ($submittedPhotos && $photoStageToken === '') {
        throw new InvalidArgumentException('The Resource photo upload session is missing. Upload the photos again.');
    }
    if (count($submittedPhotos) > llama_location_gallery_photo_limit('resource')) {
        throw new InvalidArgumentException('A Resource can have up to 15 photos.');
    }

    $db->beginTransaction();
    try {
        $existingPhotos = [];
        if ($revisionId > 0) {
            if (!llama_resource_review_notes_ready($db)) {
                throw new RuntimeException('Resource revisions are currently unavailable.');
            }
            $select = $db->prepare(
                "SELECT id, form_data FROM resource_submissions
                 WHERE id = ? AND submitted_by = ? AND status = 'needs-changes'
                 AND COALESCE(base_snapshot, '') = ? AND target_resource_id <=> ? FOR UPDATE"
            );
            $select->execute([
                $revisionId, $userId, $baseSnapshot, $resourceId > 0 ? $resourceId : null,
            ]);
            $row = $select->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                throw new InvalidArgumentException('This Resource submission is no longer waiting for your changes.');
            }
            $previous = json_decode((string) $row['form_data'], true, 512, JSON_THROW_ON_ERROR);
            $originalPendingParent = llama_resource_pending_parent_id($previous['parent_place_id'] ?? null);
            if ($originalPendingParent > 0 && $originalPendingParent !== $pendingParentId) {
                throw new InvalidArgumentException('This Resource revision must retain its original Parent Place.');
            }
            $existingPhotos = llama_resource_submission_photos($previous, $revisionId);
        } elseif ($removedPhotoPaths) {
            throw new InvalidArgumentException('Only a revision can remove submitted Resource photos.');
        }

        $removeLookup = [];
        foreach ($removedPhotoPaths as $photoPath) {
            if (!is_string($photoPath)) {
                throw new InvalidArgumentException('Choose only your own submitted photos to remove.');
            }
            $removeLookup[$photoPath] = true;
        }
        foreach ($existingPhotos as $photo) {
            if (isset($removeLookup[$photo['path']])) {
                unset($removeLookup[$photo['path']]);
                $removedPhotos[] = $photo;
            }
        }
        if ($removeLookup) {
            throw new InvalidArgumentException('A requested photo does not belong to this Resource submission.');
        }
        $keptPhotos = array_values(array_filter(
            $existingPhotos,
            static fn (array $photo): bool => !in_array(
                $photo['path'],
                array_column($removedPhotos, 'path'),
                true
            )
        ));

        $existingPublishedCount = $resourceId > 0
            ? count(llama_resource_images($db, $resourceId))
            : 0;
        if (count($keptPhotos) + count($submittedPhotos)
            > max(0, llama_location_gallery_photo_limit('resource') - $existingPublishedCount)) {
            throw new InvalidArgumentException(
                'This Resource can hold 15 photos total. Remove a submission photo or choose fewer new photos.'
            );
        }

        // Validate a proposed reorder against the actual approved Resource
        // photos. The proposal is saved with the submission, never applied
        // here; moderation owns all changes to the public gallery.
        if ($publishedPhotoOrder !== []) {
            if ($resourceId < 1) {
                throw new InvalidArgumentException('Published photo order is invalid for this Resource.');
            }
            foreach ($publishedPhotoOrder as $photoId) {
                if (!is_int($photoId) || $photoId < 1) {
                    throw new InvalidArgumentException('Invalid Resource photo ID in proposed order.');
                }
            }
            $approvedIds = array_map(
                static fn (array $photo): int => (int) $photo['id'],
                llama_resource_images($db, $resourceId)
            );
            $submittedIds = $publishedPhotoOrder;
            $approvedSorted = $approvedIds;
            sort($approvedSorted);
            sort($submittedIds);
            if ($approvedSorted !== $submittedIds) {
                throw new InvalidArgumentException(
                    'The published Resource photos changed. Reload and review their order.'
                );
            }
            if ($publishedPhotoOrder !== $approvedIds) {
                $data['_published_photo_order'] = $publishedPhotoOrder;
            }
        }
        if ($partialObservation && !$data['_resource_observation'] && !$keptPhotos && !$submittedPhotos
            && empty($data['_published_photo_order'])) {
            throw new InvalidArgumentException('Answer at least one question or add photo evidence before submitting.');
        }
        $data['_photos'] = $keptPhotos;
        $payload = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($payload) > 32000) {
            throw new InvalidArgumentException('Shorten the Resource notes and try again.');
        }

        if ($revisionId > 0) {
            $statement = $db->prepare(
                "UPDATE resource_submissions
                 SET name = ?, form_data = ?, pending_key = ?, status = 'pending',
                     reviewed_by = NULL, reviewed_at = NULL, review_notes = NULL
                 WHERE id = ? AND submitted_by = ? AND status = 'needs-changes'"
            );
            $statement->execute([$resource['name'], $payload, $key, $revisionId, $userId]);
            if ($statement->rowCount() !== 1) {
                throw new InvalidArgumentException('This Resource submission is no longer waiting for your changes.');
            }
            $submissionId = $revisionId;
        } else {
            $statement = $db->prepare(
                'INSERT INTO resource_submissions
                    (submitted_by, name, target_resource_id, base_snapshot, pending_key, form_data)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $statement->execute([
                $userId, $resource['name'],
                $resourceId ?: null,
                $resourceId ? $baseSnapshot : null,
                $key, $payload,
            ]);
            $submissionId = (int) $db->lastInsertId();
            if ($submissionId < 1) {
                throw new RuntimeException('Resource submission was not created.');
            }
        }

        if ($submittedPhotos) {
            $newPhotos = llama_photo_commit_stage(
                $photoContext,
                $userId,
                $photoStageToken,
                $submittedPhotos,
                '/uploads/resource-submissions/' . $submissionId
            );
            if (count($newPhotos) !== count($submittedPhotos)) {
                throw new RuntimeException('Some Resource submission photos did not save.');
            }
        }
        $data['_photos'] = llama_resource_submission_photos(
            ['_photos' => array_merge($keptPhotos, $newPhotos)],
            $submissionId
        );
        $payload = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($payload) > 32000) {
            throw new InvalidArgumentException('Shorten the Resource notes and try again.');
        }
        $updatePhotos = $db->prepare(
            'UPDATE resource_submissions SET form_data = ? WHERE id = ? AND submitted_by = ?'
        );
        $updatePhotos->execute([$payload, $submissionId, $userId]);
        $db->commit();

        if ($removedPhotos) {
            // A revision may drop photos, but only delete after the replacement
            // submission has committed successfully.
            foreach ($removedPhotos as $photo) {
                llama_photo_delete_owned_permanent_path(
                    $photo['path'],
                    ['uploads/resource-submissions/' . $submissionId]
                );
            }
        }
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        foreach ($newPhotos as $photo) {
            llama_photo_delete_owned_permanent_path(
                (string) ($photo['path'] ?? ''),
                ['uploads/resource-submissions']
            );
        }
        if ($exception instanceof PDOException
            && (int) ($exception->errorInfo[1] ?? 0) === 1062) {
            throw new InvalidArgumentException(
                'You already submitted this Resource for review.',
                0,
                $exception
            );
        }
        throw $exception;
    }
}

/**
 * A moderation decision is for the pending contribution's target kind.
 * A moderator can correct the parent of a Facility, but must not silently
 * turn that Facility into an off-site Resource (or the reverse).
 * Older update payloads lacking the parent key inherit the locked record.
 */
function llama_resource_review_parent_id(array $pending, array $approved, array $current = []): int
{
    $parse = static function (mixed $raw): int {
        if ($raw === null || $raw === '') { return 0; }
        if ((!is_int($raw) && !is_string($raw))
            || filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false) {
            throw new InvalidArgumentException('Select a valid Parent Place.');
        }
        return (int) $raw;
    };
    $expected = $parse(array_key_exists('parent_place_id', $pending)
        ? $pending['parent_place_id'] : ($current['parent_place_id'] ?? 0));
    $selected = $parse($approved['parent_place_id'] ?? 0);
    if (($expected > 0) !== ($selected > 0)) {
        throw new InvalidArgumentException($expected > 0
            ? 'This Resource requires a Parent Place. Select one before approval.'
            : 'This is a standalone Resource submission. Review its Parent Place relationship before approval.');
    }
    return $selected;
}

function llama_resource_review(
    PDO $db,
    int $actorId,
    int $submissionId,
    ?array $approvedInput,
    string $notes = '',
    bool $requestChanges = false,
    ?string $expectedForm = null,
    array $excludedPhotos = []
): int {
    $notes = mb_substr(trim($notes), 0, 4000);
    $notesReady = llama_resource_review_notes_ready($db);
    if ($requestChanges && (!$notesReady || $notes === '' || $approvedInput !== null)) {
        throw new InvalidArgumentException('Add review notes before requesting changes.');
    }
    $copiedPhotoPaths = [];
    $allSubmittedPhotos = [];
    $db->beginTransaction();
    try {
        $statement = $db->prepare(
            "SELECT submitted_by, target_resource_id, base_snapshot, form_data FROM resource_submissions WHERE id = ? AND status = 'pending' FOR UPDATE"
        );
        $statement->execute([$submissionId]);
        $submission = $statement->fetch(PDO::FETCH_ASSOC);
        if (!$submission) {
            throw new InvalidArgumentException('This Resource submission has already been reviewed or does not exist.');
        }

        if ($expectedForm !== null && !hash_equals(hash('sha256', $submission['form_data']), $expectedForm)) {
            throw new InvalidArgumentException('The contributor revised this submission. Reload it before reviewing.');
        }

        $reviewData = json_decode((string) $submission['form_data'], true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($reviewData)) {
            throw new InvalidArgumentException('Invalid Resource submission.');
        }
        $allSubmittedPhotos = llama_resource_submission_photos($reviewData, $submissionId);
        $targetId = (int) $submission['target_resource_id'];
        $resourceId = null;
        if ($approvedInput !== null) {
            $current = [];
            if ($targetId > 0) {
                $lock = $db->prepare('SELECT id FROM resources WHERE id = ? FOR UPDATE');
                $lock->execute([$targetId]);
                $current = llama_resource_active_record($db, $targetId);
                if (!$current || !hash_equals((string) $submission['base_snapshot'], llama_resource_snapshot($current))) {
                    throw new InvalidArgumentException('The Resource changed since submission. Review the current record before making any edits.');
                }
            }
            $pendingParentId = llama_resource_pending_parent_id($reviewData['parent_place_id'] ?? null);
            if ($pendingParentId > 0) {
                if ($targetId > 0) throw new InvalidArgumentException('A pending Parent Place cannot own an existing Resource update.');
                $parent = llama_resource_pending_parent($db, $pendingParentId, (int) $submission['submitted_by'], true);
                if (!$parent || $parent['status'] !== 'approved' || (int) $parent['place_id'] < 1) {
                    throw new InvalidArgumentException('Approve the Parent Place before publishing this Resource.');
                }
                $parentId = (int) $parent['place_id'];
                if ((string) ($approvedInput['parent_place_id'] ?? '') !== (string) $reviewData['parent_place_id']
                    && (string) ($approvedInput['parent_place_id'] ?? '') !== (string) $parentId) {
                    throw new InvalidArgumentException('This Resource must retain its approved Parent Place.');
                }
            } else {
                $parentId = llama_resource_review_parent_id($reviewData, $approvedInput, $current);
            }
            if ($parentId > 0) {
                // Recheck at approval, even if the contributor's parent was
                // available when submitted. Keep this lock through publication.
                $parent = $db->prepare('SELECT id FROM places WHERE id = ?
                    AND status IN ("active", "featured") LIMIT 1 FOR UPDATE');
                $parent->execute([$parentId]);
                if (!$parent->fetchColumn()) {
                    throw new InvalidArgumentException('The selected Parent Place is no longer available. Review the Resource before approval.');
                }
            }
            $approvedInput['parent_place_id'] = $parentId;
            $resourceId = admin_resource_save($db, $actorId, $targetId, $approvedInput);
            if ($targetId === 0) {
                $author = $db->prepare('UPDATE resources SET created_by = ? WHERE id = ?');
                $author->execute([(int) $submission['submitted_by'], $resourceId]);
            }
            // Reordering already-published Resource images requires an
            // approved contribution. The existing gallery validator checks
            // that the proposal contains every current image exactly once.
            $proposedOrder = $reviewData['_published_photo_order'] ?? [];
            if ($proposedOrder !== []) {
                if ($targetId < 1 || !is_array($proposedOrder)
                    || !array_is_list($proposedOrder)) {
                    throw new InvalidArgumentException('Invalid published Resource photo order in submission.');
                }
                foreach ($proposedOrder as $photoId) {
                    if (!is_int($photoId) || $photoId < 1) {
                        throw new InvalidArgumentException('Invalid Resource photo ID.');
                    }
                }
                llama_resource_images_reorder($db, $resourceId, $proposedOrder);
            }
            $selectedPhotos = llama_resource_review_selected_photos(
                $allSubmittedPhotos,
                $excludedPhotos
            );
            llama_resource_publish_submission_photos(
                $db,
                $submissionId,
                $resourceId,
                (int) $submission['submitted_by'],
                $selectedPhotos,
                $copiedPhotoPaths
            );

            $published = llama_resource_active_record($db, $resourceId);
            $points = llama_resource_contribution_points($reviewData, $current, $published);
            llama_points_record($db, (int) $submission['submitted_by'], $points,
                'resource_submission', $submissionId, 'Approved Resource answers.', $actorId);

            // Staged Resource/linked-Facility history is OPT-IN only.
            // Approval stays unchanged when the flag is unset. When enabled,
            // the writer re-verifies the saved target and writes into this
            // SAME moderation transaction. Missing schema, invalid target,
            // unknown question or bad photo evidence must roll back the
            // Resource/Services/photos along with the historical report.
            // $copiedPhotoPaths comes only from the trusted photo publisher,
            // in the same order as the moderator-selected submitted photos.
            if (llama_resource_ledger_writer_enabled()) {
                llama_resource_ledger_record_approved(
                    $db,
                    $resourceId,
                    $submissionId,
                    $actorId,
                    $notes,
                    $selectedPhotos,
                    $copiedPhotoPaths
                );
            }
        }
        $status = $requestChanges ? 'needs-changes' : ($resourceId === null ? 'rejected' : 'approved');
        $notesSql = $notesReady ? ', review_notes = ?' : '';
        $pendingSql = $requestChanges ? '' : ', pending_key = NULL';
        $review = $db->prepare(
            "UPDATE resource_submissions
             SET status = ?, resource_id = ?, reviewed_by = ?, reviewed_at = CURRENT_TIMESTAMP{$pendingSql}{$notesSql}
             WHERE id = ?"
        );
        $values = [$status, $resourceId, $actorId];
        if ($notesReady) {
            $values[] = $notes;
        }
        $values[] = $submissionId;
        $review->execute($values);
        $db->commit();
        if ($resourceId !== null) llama_badges_sync_after_activity($db, (int) $submission['submitted_by']);
        if (!$requestChanges) {
            // Keep photo evidence through corrections, but remove private
            // submission copies after an approved or rejected final review.
            try {
                llama_resource_submission_cleanup_photos($allSubmittedPhotos, $submissionId);
            } catch (Throwable $cleanupError) {
                error_log('Resource submission photo cleanup failed: ' . $cleanupError->getMessage());
            }
        }
        return $resourceId ?? 0;
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        foreach ($copiedPhotoPaths as $copiedPath) {
            llama_photo_delete_owned_permanent_path($copiedPath, ['uploads/resources']);
        }
        throw $exception;
    }
}
