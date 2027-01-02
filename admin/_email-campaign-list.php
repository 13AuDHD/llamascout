<section class="admin-panel email-campaign-library">

    <header class="admin-panel-header">
        <div>
            <p>Membership Promotions</p>
            <h2><?= $campaignView === 'history' ? 'Campaign History' : 'Campaign Scheduling' ?></h2>
        </div>

        <span>
            <?= count($campaigns) ?> campaigns
        </span>
    </header>

    <div class="admin-panel-body">
        <a class="admin-button<?= $campaignView === 'current' ? ' is-primary' : '' ?>"
           href="/email-campaigns.php?view=current">Current &amp; upcoming (<?= $currentCount ?>)</a>
        <a class="admin-button<?= $campaignView === 'history' ? ' is-primary' : '' ?>"
           href="/email-campaigns.php?view=history">History (<?= $historyCount ?>)</a>
    </div>

    <?php if (!$campaigns): ?>

        <div class="admin-empty-state">
            <p>
                <?= $campaignView === 'history'
                    ? 'No expired membership promotions.'
                    : 'No current or upcoming membership promotions.' ?>
            </p>

            <?php if ($campaignView === 'current'): ?>
                <a class="admin-button" href="/memberships.php">Create a Promotion</a>
            <?php endif; ?>
        </div>

    <?php else: ?>

        <div class="email-campaign-list">

            <?php foreach ($campaigns as $campaign): ?>
                <?php
                $id =
                    (int) $campaign['id'];

                $isSelected =
                    $id === $campaignId;

                $announcementSent =
                    !empty(
                        $campaign['email_sent_at']
                    );

                $reminderSent =
                    !empty(
                        $campaign['reminder_sent_at']
                    );

                $scheduled =
                    !empty(
                        $campaign['email_enabled']
                    )
                    && !empty(
                        $campaign['email_send_at']
                    )
                    && !$announcementSent;

                $statusLabel =
                    $announcementSent
                        ? 'Sent'
                        : (
                            $scheduled
                                ? 'Scheduled'
                                : 'Draft'
                        );
                ?>

                <a
                    class="email-campaign-row<?= $isSelected ? ' is-active' : '' ?>"
                    href="/email-campaigns.php?view=<?= moderation_e($campaignView) ?>&amp;id=<?= $id ?>"
                >
                    <span class="email-campaign-row-icon">
                        <i aria-hidden="true">
                    <?= llama_icon('speakerphone') ?>
                </i>
                    </span>

                    <span class="email-campaign-row-copy">
                        <strong>
                            <?= moderation_e(
                                (string) $campaign['name']
                            ) ?>
                        </strong>

                        <small>
                            <?php if (!empty($campaign['starts_at'])): ?>
                                Starts
                                <?= moderation_e(
                                    llama_format_viewer_datetime(
                                        (string) $campaign['starts_at']
                                    )
                                ) ?>
                            <?php else: ?>
                                No start date
                            <?php endif; ?>
                        </small>

                        <?php if ($reminderSent): ?>
                            <small>
                                Reminder sent to
                                <?= number_format(
                                    (int) (
                                        $campaign['reminder_sent_count']
                                        ?? 0
                                    )
                                ) ?>
                            </small>
                        <?php endif; ?>
                    </span>

                    <span
                        class="email-campaign-row-status<?= $announcementSent ? ' is-sent' : ($scheduled ? ' is-scheduled' : '') ?>"
                    >
                        <?= moderation_e($statusLabel) ?>
                    </span>
                </a>

            <?php endforeach; ?>

        </div>

    <?php endif; ?>

</section>
