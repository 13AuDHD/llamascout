<?php

declare(strict_types=1);

require_once
    dirname(__DIR__)
    . '/app/bootstrap.php';

require_once
    dirname(__DIR__)
    . '/app/admin-users.php';

require_once
    dirname(__DIR__)
    . '/app/admin-points.php';

require_once
    __DIR__
    . '/_dashboard.php';

$adminUser =
    moderation_require_admin();

$db = db();

$actorUserId =
    (int) ($adminUser['id'] ?? 0);

$actorIsOwner =
    admin_users_current_is_owner(
        $db,
        $actorUserId
    );

$notice = '';
$error = '';

if (
    $_SERVER['REQUEST_METHOD']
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
            $action =
                (string) (
                    $_POST['points_admin_action']
                    ?? ''
                );

            if (
                $action
                === 'save-policy'
            ) {
                admin_points_save_policy(
                    $db,
                    $actorUserId,
                    (array) (
                        $_POST['policy']
                        ?? []
                    )
                );

                $notice =
                    'Sitewide points policy updated.';
            } elseif (
                $action
                === 'manual-adjustment'
            ) {
                admin_points_manual_adjustment(
                    $db,
                    $actorUserId,
                    (int) (
                        $_POST['user_id']
                        ?? 0
                    ),
                    (int) (
                        $_POST['points']
                        ?? 0
                    ),
                    (string) (
                        $_POST['reason']
                        ?? ''
                    )
                );

                $notice =
                    'Point adjustment recorded.';
            }
        } catch (Throwable $exception) {
            $error =
                $exception->getMessage();
        }
    }
}

$policyRows = [];
try {
    $policyRows = admin_points_policy_rows($db);
} catch (Throwable $exception) {
    if ($error === '') $error = $exception->getMessage();
}
$requestedMemberId = filter_var($_POST['user_id'] ?? $_GET['member'] ?? 0, FILTER_VALIDATE_INT);
$selectedMember = $requestedMemberId && $requestedMemberId > 0
    ? admin_points_member_summary($db, $requestedMemberId) : null;
$ledgerMemberId = $selectedMember ? (int) $selectedMember['id'] : null;
$manualAdjustmentUsers = $actorIsOwner ? admin_points_manual_adjustment_users($db) : [];
$manualAdjustmentSelected = null;
foreach ($manualAdjustmentUsers as $member) {
    if ((int) $member['id'] === $ledgerMemberId) { $manualAdjustmentSelected = $member; break; }
}
$topMembers = admin_points_top_members($db, 10);
$pageSize = 150;
$entryCount = admin_points_entry_count($db, $ledgerMemberId);
$pageCount = max(1, (int) ceil($entryCount / $pageSize));
$page = max(1, min($pageCount, (int) (filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT) ?: 1)));
$ledger = admin_points_recent($db, $pageSize, $ledgerMemberId, ($page - 1) * $pageSize);
function admin_points_member_name(array $member): string {
    return trim((string) ($member['display_name'] ?? '')) ?: (trim((string) ($member['username'] ?? '')) ?: 'Member #' . (int) $member['id']);
}
function admin_points_ledger_url(?int $memberId, int $page = 1): string {
    return '/points.php?' . http_build_query(array_filter(['member' => $memberId, 'page' => $page > 1 ? $page : null], static fn ($v) => $v !== null)) . '#points-ledger';
}

$stats =
    admin_dashboard_stats(
        $db
    );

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

$adminPageTitle =
    'Points';

$adminPageEyebrow =
    'Configuration';

$adminActiveNav =
    'points';

require
    __DIR__
    . '/_header.php';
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


<section class="admin-panel">
    <header class="admin-panel-header">
        <div><p>Internal ranking</p><h2>Top Members</h2></div>
        <span>Top 10 active accounts</span>
    </header>
    <?php if (!$topMembers): ?>
        <div class="admin-panel-body"><p>No active accounts have earned points yet.</p></div>
    <?php else: ?>
        <div class="admin-points-leaderboard">
            <?php foreach ($topMembers as $index => $member): ?>
                <a class="admin-points-leaderboard-row" href="<?= moderation_e(admin_points_ledger_url((int) $member['id'])) ?>">
                    <span class="admin-points-rank"><?= $index + 1 ?></span>
                    <span><strong><?= moderation_e(admin_points_member_name($member)) ?></strong>
                        <small><?= $member['username'] ? '@' . moderation_e($member['username']) . ' &middot; ' : '' ?>#<?= (int) $member['id'] ?></small></span>
                    <strong><?= number_format((int) $member['points_total']) ?></strong>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<?php if ($actorIsOwner): ?>
<section class="admin-panel admin-points-adjustment-panel">
    <header class="admin-panel-header"><div><p>Manual Ledger Entry</p><h2>Adjust Member Points</h2></div></header>
    <form class="admin-points-adjustment" method="post" data-points-adjustment-form>
        <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
        <input type="hidden" name="points_admin_action" value="manual-adjustment">
        <div class="admin-points-member-field">
            <label for="admin-points-member-search">Member</label>
            <div class="admin-points-member-picker" data-member-picker>
                <input id="admin-points-member-search" type="search" class="admin-points-member-search"
                    placeholder="Search name, username, or member ID"
                    value="<?= $manualAdjustmentSelected ? moderation_e(admin_points_member_name($manualAdjustmentSelected)) : '' ?>"
                    autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false"
                    aria-controls="admin-points-member-results" data-member-search>
                <input type="hidden" name="user_id" value="<?= $manualAdjustmentSelected ? (int) $manualAdjustmentSelected['id'] : '' ?>" data-member-id>
                <div id="admin-points-member-results" class="admin-points-member-results" role="listbox" hidden data-member-results>
                    <?php foreach ($manualAdjustmentUsers as $member):
                        $name = admin_points_member_name($member);
                        $meta = implode(' · ', array_filter([$member['username'] ? '@' . $member['username'] : null, '#' . $member['id'], ucfirst((string) $member['status'])]));
                        $search = strtolower($name . ' ' . ($member['username'] ?? '') . ' ' . $member['id']);
                    ?>
                        <button type="button" class="admin-points-member-option" role="option" data-member-option
                            data-member-id="<?= (int) $member['id'] ?>"
                            data-member-label="<?= moderation_e($name) ?>"
                            data-member-meta="<?= moderation_e($meta) ?>"
                            data-member-total="<?= (int) $member['points_total'] ?>"
                            data-member-ledger-url="<?= moderation_e(admin_points_ledger_url((int) $member['id'])) ?>"
                            data-member-search-text="<?= moderation_e($search) ?>" hidden>
                            <span class="admin-points-option-name"><strong><?= moderation_e($name) ?></strong>
                                <strong><?= number_format((int) $member['points_total']) ?> pts</strong></span>
                            <small><?= moderation_e($meta) ?></small>
                        </button>
                    <?php endforeach; ?>
                </div>
                <div class="admin-points-member-balance" data-member-selected <?= $manualAdjustmentSelected ? '' : 'hidden' ?>>
                    <span data-member-selected-meta><?= $manualAdjustmentSelected ? moderation_e(implode(' · ', array_filter([$manualAdjustmentSelected['username'] ? '@' . $manualAdjustmentSelected['username'] : null, '#' . $manualAdjustmentSelected['id'], ucfirst((string) $manualAdjustmentSelected['status'])]))) : '' ?></span>
                    <strong data-member-current-total><?= $manualAdjustmentSelected ? number_format((int) $manualAdjustmentSelected['points_total']) . ' points' : '' ?></strong>
                    <a data-member-ledger-link href="<?= $manualAdjustmentSelected ? moderation_e(admin_points_ledger_url((int) $manualAdjustmentSelected['id'])) : '#points-ledger' ?>">View history</a>
                </div>
            </div>
        </div>
        <label><span>Points</span><input type="number" name="points" step="1" placeholder="+25 or -10" required></label>
        <label class="is-wide"><span>Reason</span><input type="text" name="reason" maxlength="500" placeholder="Why this manual adjustment is being made" required></label>
        <div><button class="admin-button" type="submit" <?= $manualAdjustmentSelected ? '' : 'disabled' ?>>Record adjustment</button></div>
    </form>
</section>
<?php endif; ?>

<section class="admin-panel" id="points-ledger">
    <header class="admin-panel-header">
        <div><p>Permanent History</p><h2>Points Ledger</h2></div>
        <span><?= number_format($entryCount) ?> <?= $entryCount === 1 ? 'entry' : 'entries' ?></span>
    </header>
    <?php if ($selectedMember): ?>
        <div class="admin-points-ledger-filter">
            <div><strong><?= moderation_e(admin_points_member_name($selectedMember)) ?></strong>
                <small><?= $selectedMember['username'] ? '@' . moderation_e($selectedMember['username']) . ' &middot; ' : '' ?>#<?= (int) $selectedMember['id'] ?> &middot; <?= moderation_e(ucfirst((string) $selectedMember['status'])) ?></small></div>
            <div class="admin-points-filter-balance"><strong><?= number_format((int) $selectedMember['points_total']) ?></strong><small>Current total</small></div>
            <a class="admin-button is-muted" href="/points.php#points-ledger">Show everyone</a>
        </div>
    <?php endif; ?>
    <?php if (!$ledger): ?>
        <div class="admin-empty-state"><p>No points have been recorded<?= $selectedMember ? ' for this member' : '' ?> yet.</p></div>
    <?php else: ?>
        <div class="admin-points-ledger">
        <?php foreach ($ledger as $entry): ?>
            <article class="admin-points-ledger-row">
                <span class="admin-user-table-avatar"><img src="<?= moderation_e(admin_user_avatar_src((string) ($entry['profile_image_src'] ?? ''), $siteUrl)) ?>" alt="" loading="lazy"></span>
                <div>
                    <strong><a class="admin-points-member-link" href="<?= moderation_e(admin_points_ledger_url((int) $entry['user_id'])) ?>"><?= moderation_e((string) $entry['member_name']) ?></a></strong>
                    <small><?= !empty($entry['username']) ? '@' . moderation_e((string) $entry['username']) . ' &middot; ' : '' ?>#<?= (int) $entry['user_id'] ?></small>
                    <span><?= moderation_e((string) $entry['reason']) ?></span>
                    <small><?= moderation_e(llama_format_viewer_datetime((string) $entry['created_at'])) ?>
                        <?php if (!empty($entry['awarded_by']) && (int) $entry['awarded_by'] !== (int) $entry['user_id']): ?>
                            &middot; Reviewed by <?= moderation_e((string) $entry['awarded_by_name']) ?>
                        <?php endif; ?>
                    </small>
                </div>
                <div class="admin-points-ledger-values">
                    <strong class="<?= (int) $entry['points'] < 0 ? 'is-negative' : 'is-positive' ?>"><?= (int) $entry['points'] > 0 ? '+' : '' ?><?= number_format((int) $entry['points']) ?></strong>
                    <?php if (!$selectedMember): ?><small><?= number_format((int) $entry['member_points_total']) ?> total</small><?php endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
        </div>
        <?php if ($pageCount > 1): ?>
            <nav class="admin-points-ledger-pagination" aria-label="Ledger pages">
                <?php if ($page > 1): ?><a class="admin-button is-muted" href="<?= moderation_e(admin_points_ledger_url($ledgerMemberId,$page-1)) ?>">Newer</a><?php endif; ?>
                <span>Page <?= $page ?> of <?= $pageCount ?></span>
                <?php if ($page < $pageCount): ?><a class="admin-button is-muted" href="<?= moderation_e(admin_points_ledger_url($ledgerMemberId,$page+1)) ?>">Older</a><?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</section>

<section class="admin-panel admin-policy-panel">
    <header class="admin-panel-header"><div><p>Future awards only</p><h2>Points Policy</h2></div></header>
    <div class="admin-panel-body"><p>Approved contributions earn one internal point per applicable, directly answered question. Blank, duplicate, and automatic values do not earn points. Existing awards are retained.</p></div>
    <?php if ($policyRows): ?>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
        <input type="hidden" name="points_admin_action" value="save-policy">
        <div class="admin-policy-grid">
            <?php foreach ($policyRows as $row): ?>
                <label class="admin-policy-row">
                    <span><strong><?= moderation_e((string) $row['label']) ?></strong><small><?= moderation_e((string) $row['description']) ?></small></span>
                    <input type="number" min="0" step="1" inputmode="numeric" name="policy[<?= moderation_e((string) $row['policy_key']) ?>]"
                        value="<?= (int) $row['points_value'] ?>" <?= !$actorIsOwner ? 'disabled' : '' ?>>
                </label>
            <?php endforeach; ?>
        </div>
        <?php if ($actorIsOwner): ?><div class="admin-points-save"><button class="admin-button" type="submit">Save points policy</button></div><?php endif; ?>
    </form>
    <?php endif; ?>
</section>

<script src="https://llamascout.com/js/admin/points.js?v=<?= (int) filemtime(dirname(__DIR__) . '/js/admin/points.js') ?>"></script>
<?php require __DIR__ . '/_footer.php'; ?>
