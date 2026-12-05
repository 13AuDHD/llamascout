<?php
$activityE = static fn(mixed $value):string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$activityContributors = [];
foreach ($activity as $entry) {
    $key = $entry['profile_url'] ?? $entry['name'];
    $activityContributors[$key] = ['name'=>$entry['name'],'url'=>$entry['profile_url']];
}
?>
<section class="place-section place-community-activity">
    <h2>Contributors</h2>
    <?php if ($activityContributors): ?>
        <p class="place-activity-muted">Contributors to recent approved Scout Reports.</p>
        <div class="place-activity-contributors">
            <?php foreach ($activityContributors as $contributor): ?>
                <?php if ($contributor['url'] !== null): ?>
                    <a href="<?= $activityE($contributor['url']) ?>"><?= $activityE($contributor['name']) ?></a>
                <?php else: ?>
                    <span><?= $activityE($contributor['name']) ?></span>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <p class="place-activity-muted">No approved Scout Reports yet.</p>
    <?php endif; ?>
    <h2>Community Activity</h2>
    <p class="place-activity-muted">Recent approved contributions, not current occupancy.</p>
    <?php if ($activity): ?>
        <ol class="place-activity-list">
            <?php foreach ($activity as $entry): ?>
                <li class="place-activity-entry">
                    <div class="place-activity-heading">
                        <?php if ($entry['profile_url'] !== null): ?>
                            <a href="<?= $activityE($entry['profile_url']) ?>"><strong><?= $activityE($entry['name']) ?></strong></a>
                        <?php else: ?>
                            <strong><?= $activityE($entry['name']) ?></strong>
                        <?php endif; ?>
                        <?php if ($entry['approved_date']): ?><span class="place-activity-muted">Approved <?= $activityE($entry['approved_date']) ?></span><?php endif; ?>
                    </div>
                    <p><?= $activityE($entry['action']) ?></p>
                    <?php if ($entry['visit_date'] || $entry['stay']): ?>
                        <p class="place-activity-muted"><?= $activityE(implode(' · ',array_filter([
                            $entry['visit_date'] ? 'Visited '.$entry['visit_date'] : null,
                            $entry['stay'] ? 'Length of stay: '.$entry['stay'] : null,
                        ]))) ?></p>
                    <?php endif; ?>
                    <?php if ($entry['setups']): ?>
                        <p class="place-activity-muted">Profile setups: <?= $activityE(implode(', ',$entry['setups'])) ?></p>
                    <?php endif; ?>
                    <p class="place-activity-muted"><?= (int)$entry['answer_count'] ?> reported <?= $entry['answer_count']===1?'answer':'answers' ?> · <?= (int)$entry['photo_count'] ?> <?= $entry['photo_count']===1?'photo':'photos' ?></p>
                </li>
            <?php endforeach; ?>
        </ol>
    <?php else: ?>
        <p class="place-activity-muted">Approved contributions will appear here.</p>
    <?php endif; ?>
</section>
