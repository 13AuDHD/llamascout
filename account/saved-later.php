<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/place-drafts.php';

require_verified_email();

$db = db();
$user = current_user();
$userId = (int) ($user['id'] ?? 0);
$error = '';
$savedDraftId =
    max(
        0,
        (int) (
            $_GET['saved']
            ?? 0
        )
    );

$notice = '';

if ($savedDraftId > 0) {
    $savedDraft =
        llama_place_draft_for_user(
            $db,
            $userId,
            $savedDraftId
        );

    if ($savedDraft) {
        $savedName =
            trim(
                (string) (
                    $savedDraft['draft_name']
                    ?? ''
                )
            );

        $notice =
            ($savedName !== ''
                ? $savedName
                : 'Your Place'
            )
            . ' was saved for later.';
    }
}

if (
    ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && isset($_POST['delete_draft'])
) {
    if (!llama_place_draft_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        $error = 'Your session expired. Reload the page and try again.';
    } else {
        $draftId = (int) ($_POST['draft_id'] ?? 0);

        if (
            $draftId < 1
            || !llama_place_draft_delete($db, $userId, $draftId)
        ) {
            $error = 'That saved Place could not be found.';
        } else {
            header('Location: /saved-later.php?deleted=1', true, 303);
            exit;
        }
    }
}

if (isset($_GET['deleted'])) {
    $notice = 'Saved Place removed.';
}

$drafts = llama_place_drafts_for_user($db, $userId);
$config = llama_config();
$siteUrl = rtrim(
    (string) ($config['app']['url'] ?? 'https://llamascout.com'),
    '/'
);

$pageTitle = 'Continue Later | Llama Scout';
$pageRobots = 'noindex,nofollow';

require dirname(__DIR__) . '/partials/header.php';
?>

<link
    rel="stylesheet"
    href="<?= htmlspecialchars(
        $siteUrl . '/css/account/pages/saved-later.css',
        ENT_QUOTES,
        'UTF-8'
    ) ?>"
>

<section class="account-page saved-later-page">

    <header class="account-page-header saved-later-header">
        <div>
            <p class="account-eyebrow">Contributions</p>
            <h1>Continue Later</h1>
            <p>
                Continue Place reports you started in the field without sending
                incomplete information to moderation.
            </p>
        </div>

        <a
            class="contribution-submit"
            href="<?= htmlspecialchars(
                $siteUrl . '/add-place.php',
                ENT_QUOTES,
                'UTF-8'
            ) ?>"
        >
            <i aria-hidden="true"><?= llama_icon('plus') ?></i>
            Start a Place
        </a>
    </header>

    <?php if ($notice !== ''): ?>
        <div class="contribution-message is-success" role="status">
            <i aria-hidden="true"><?= llama_icon('circle-check') ?></i>
            <?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="contribution-message is-error" role="alert">
            <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <?php if (!$drafts): ?>
        <div class="account-empty-state">
            <i aria-hidden="true"><?= llama_icon('device-floppy') ?></i>
            <h2>Nothing saved for later</h2>
            <p>
                Start a Place report and use Continue Later whenever you want
                to finish it another time.
            </p>
        </div>
    <?php else: ?>
        <div class="saved-later-list">
            <?php foreach ($drafts as $draft): ?>
                <?php
                $draftId = (int) ($draft['id'] ?? 0);
                $draftData = is_array($draft['form_data'] ?? null)
                    ? $draft['form_data']
                    : [];
                $draftPhotos = is_array($draft['photos'] ?? null)
                    ? $draft['photos']
                    : [];
                $isSiteDraft = ($draftData['_draft_kind'] ?? '') === 'site';
                if ($isSiteDraft) $draftPhotos = (array) ($draftData['_draft_site_photos'] ?? []);
                $progress = $isSiteDraft ? [] : llama_place_draft_progress(
                    $db,
                    $draftData,
                    count($draftPhotos)
                );
                $draftName = trim((string) ($draft['draft_name'] ?? 'Untitled Place'));

                if ($draftName === '') {
                    $draftName = 'Untitled Place';
                }

                $completionPercent =
                    max(
                        0,
                        min(
                            100,
                            (int) (
                                $progress['completion_percent']
                                ?? 0
                            )
                        )
                    );

                $completionAnswered =
                    (int) (
                        $progress['completion_answered']
                        ?? 0
                    );

                $completionTotal =
                    (int) (
                        $progress['completion_total']
                        ?? 0
                    );

                $estimatedPoints =
                    (int) (
                        $progress['estimated_points']
                        ?? 0
                    );

                $maxPoints =
                    (int) (
                        $progress['max_points']
                        ?? 0
                    );
                ?>

                <article
                    class="saved-later-card<?= $draftId === $savedDraftId
                        ? ' is-just-saved'
                        : ''
                    ?>"
                >
                    <div class="saved-later-card-main">
                        <div class="saved-later-title-row">
                            <div>
                                <p class="account-eyebrow"><?= $isSiteDraft ? 'Site Draft' : 'Place Draft' ?></p>
                                <h2><?= htmlspecialchars($draftName, ENT_QUOTES, 'UTF-8') ?></h2>

                                <?php if ($draftId === $savedDraftId): ?>
                                    <span class="saved-later-just-saved">
                                        <i
                                            aria-hidden="true"
                                        ><?= llama_icon('circle-check') ?></i>
                                        Saved just now
                                    </span>
                                <?php endif; ?>
                            </div>

                            <?php if (!$isSiteDraft): ?><span class="saved-later-percent">
                                <?= $completionPercent ?>%
                            </span><?php endif; ?>
                        </div>

                        <?php if (!$isSiteDraft): ?>
                        <progress
                            class="saved-later-progress"
                            max="100"
                            value="<?= $completionPercent ?>"
                            aria-label="<?= $completionPercent ?> percent of the Place report completed"
                        >
                            <?= $completionPercent ?>%
                        </progress>

                        <div class="saved-later-stats">
                            <div>
                                <span>Report completed</span>
                                <strong><?= $completionPercent ?>%</strong>
                            </div>

                            <div>
                                <span>Estimated points</span>
                                <strong><?= $estimatedPoints ?>/<?= $maxPoints ?></strong>
                            </div>

                            <div>
                                <span>Questions addressed</span>
                                <strong><?= $completionAnswered ?>/<?= $completionTotal ?></strong>
                            </div>

                            <div>
                                <span>Photos</span>
                                <strong><?= count($draftPhotos) ?></strong>
                            </div>
                        </div>

                        <?php if (!empty($progress['minimum_ready'])): ?>
                            <p class="saved-later-readiness is-ready">
                                <i aria-hidden="true"><?= llama_icon('circle-check') ?></i>
                                Minimum submission information is present.
                            </p>
                        <?php else: ?>
                            <p class="saved-later-readiness">
                                <i aria-hidden="true"><?= llama_icon('info-circle') ?></i>
                                Still needed for the minimum:
                                <?= htmlspecialchars(
                                    implode(
                                        ', ',
                                        (array) (
                                            $progress['missing_minimum']
                                            ?? []
                                        )
                                    ),
                                    ENT_QUOTES,
                                    'UTF-8'
                                ) ?>.
                            </p>
                        <?php endif; ?>

                        <?php else: ?>
                            <p>Parent Place: <?= htmlspecialchars((string) (($draftData['site_parent_name'] ?? '') ?: ($draftData['site_place_id'] ?? 'Not selected')), ENT_QUOTES, 'UTF-8') ?> · <?= count($draftPhotos) ?> photos</p>
                        <?php endif; ?>
                        <p class="saved-later-updated">
                            Last saved
                            <?= htmlspecialchars(
                                llama_format_viewer_date(
                                    (string) ($draft['updated_at'] ?? ''),
                                    'M j, Y g:i a T'
                                ),
                                ENT_QUOTES,
                                'UTF-8'
                            ) ?>
                        </p>
                    </div>

                    <div class="saved-later-card-actions">
                        <a
                            class="saved-later-continue"
                            href="<?= htmlspecialchars(
                                $siteUrl . ($isSiteDraft ? '/add-site.php?draft=' : '/add-place.php?draft=') . $draftId,
                                ENT_QUOTES,
                                'UTF-8'
                            ) ?>"
                        >
                            <i aria-hidden="true"><?= llama_icon('edit') ?></i>
                            Continue editing
                        </a>

                        <form method="post">
                            <input
                                type="hidden"
                                name="csrf_token"
                                value="<?= htmlspecialchars(
                                    llama_place_draft_csrf_token(),
                                    ENT_QUOTES,
                                    'UTF-8'
                                ) ?>"
                            >
                            <input
                                type="hidden"
                                name="draft_id"
                                value="<?= $draftId ?>"
                            >

                            <button
                                type="submit"
                                name="delete_draft"
                                value="1"
                                class="saved-later-delete"
                            >
                                <i aria-hidden="true"><?= llama_icon('trash') ?></i>
                                Delete
                            </button>
                        </form>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>

        <p class="saved-later-estimate-note">
            Estimated points follow Place Report completion. Each applicable
            completed question contributes equally to the report percentage.
        </p>
    <?php endif; ?>
</section>

<?php require dirname(__DIR__) . '/partials/footer.php'; ?>
