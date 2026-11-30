<?php
// Read-only informational schedule. The surrounding Scout Report is already
// authorized; individual Site selectors retain the stricter public policy.
require_once dirname(__DIR__, 2) . '/app/place-pricing.php';
$ratePlace = $placeReportSource ?? $place;
$rateDoc = llama_pricing_document(db(), $ratePlace);
if (!empty($rateDoc['invalid'])) return;
$rateProfile = $rateDoc['profile'];
$rateMode = $rateProfile['mode'];
$ratePublicSites = [];
if ($rateMode === 'detailed' && array_filter($rateDoc['rows'], 'llama_pricing_row_targets_sites')) {
    require_once dirname(__DIR__, 2) . '/app/place-campsites.php';
    $ratePlaceId = (int) $ratePlace['id'];
    $restricted = llama_site_restricted_visibility_ids(db(), $ratePlaceId);
    foreach (llama_place_campsites(db(), $ratePlaceId) as $site) {
        if (llama_site_is_public($ratePlace, $site, $restricted)) {
            $ratePublicSites[(int) $site['id']] = (string) $site['display_name'];
        }
    }
}
$rateGroups = llama_pricing_public_matrix($rateDoc, $publicReportSeasons ?? [], $ratePublicSites);
// Use the same evidence and active/public Site resolution as the map badge.
// If an optional evidence source fails, retain the local authorized schedule.
$rateStatus = llama_pricing_place_overview($rateDoc)['status'];
try {
    require_once dirname(__DIR__, 2) . '/app/camping-fee-map.php';
    $rateMapProjection = llama_camping_fee_enrich_map_places(db(), [$ratePlace]);
    $rateStatus = $rateMapProjection[0]['camping_fee_status'] ?? $rateStatus;
} catch (Throwable $error) {
    if (function_exists('llama_log_caught_exception')) {
        llama_log_caught_exception($error, 'scout-report.pricing-status');
    }
}
$rateRanges = [];
foreach (['night'=>'Nightly', 'week'=>'Weekly', 'month'=>'Monthly'] as $unit => $heading) {
    $range = llama_pricing_range_label($rateProfile['ranges'][$unit]);
    if ($range !== '') $rateRanges[$heading] = $range;
}
if ($rateMode === 'detailed' && !$rateGroups && $rateStatus === 'unknown'
    && !$rateProfile['notes'] && !$rateProfile['source_url']) return;
$unitLabels = ['night'=>'Per night','week'=>'Per week','month'=>'Per month','stay'=>'Per stay',
    'season'=>'Per season','person_night'=>'Per person / night','vehicle_night'=>'Per extra vehicle / night'];
$rateCell = static fn ($value) => $value === null ? 'Not published' : llama_pricing_money((float) $value);
$rateDayNames = ['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
$rateHasWeekend = false;
?>
<div class="scout-pricing-matrix" data-place-pricing>
    <h4><?= $e(match ($rateMode) {
        'estimated'=>'Estimated camping rates', 'contact'=>'Camping rates', default=>'Published camping rates',
    }) ?></h4>
    <?php if ($rateStatus !== 'unknown'): ?>
        <p><strong><?= $e(match ($rateStatus) {
            'free'=>'Free camping', 'paid'=>'Paid camping', 'mixed'=>'Free and paid camping options',
        }) ?></strong></p>
    <?php endif; ?>
    <?php if ($rateMode === 'estimated'): ?>
        <?php if ($rateRanges): ?>
            <div class="pricing-scroll" tabindex="0" role="region" aria-label="Estimated camping rates">
                <table aria-label="Estimated camping rates in US dollars">
                    <thead><tr><th scope="col">Stay duration</th><th scope="col">Estimated price (USD)</th></tr></thead>
                    <tbody>
                    <?php foreach ($rateRanges as $heading => $range): ?>
                        <tr><th scope="row"><?= $e($heading) ?></th><td><?= $e($range) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <p>Estimated amounts have not been published.</p>
        <?php endif; ?>
        <p class="pricing-caption">Rates are approximate and may vary by Site, season and length of stay. Confirm with the property.</p>
    <?php elseif ($rateMode === 'contact'): ?>
        <?php if ($rateStatus !== 'free'): ?><p>Contact the property for current rates.</p><?php endif; ?>
    <?php else: ?>
        <?php foreach ($rateGroups as $group): ?>
            <div>
                <h4><?= $e($group['name']) ?></h4>
                <?php if ($group['dates'] !== ''): ?><p class="pricing-caption"><?= $e($group['dates']) ?></p><?php endif; ?>
                <div class="pricing-scroll" tabindex="0" role="region" aria-label="<?= $e($group['name'] . ' pricing') ?>">
                    <table aria-label="<?= $e($group['name'] . ' published rates in US dollars') ?>">
                        <thead><tr><th scope="col">Site / rate</th><th scope="col">Weekday</th><th scope="col">Weekend</th><th scope="col">Holiday</th></tr></thead>
                        <tbody>
                        <?php foreach ($group['rows'] as $rate): ?>
                            <?php $rateHasWeekend = $rateHasWeekend || $rate['amounts']['weekend_price'] !== null; ?>
                            <tr>
                                <th scope="row"><?= $e($rate['label']) ?>
                                    <small class="pricing-row-detail"><?= $e($unitLabels[$rate['unit']] ?? $rate['unit']) ?></small>
                                    <?php if ($rate['scope'] !== ''): ?><small class="pricing-row-detail"><?= $e($rate['scope']) ?></small><?php endif; ?>
                                    <?php if ($rate['notes'] !== ''): ?><small class="pricing-row-detail"><?= $e($rate['notes']) ?></small><?php endif; ?>
                                    <?php if ($rate['source_url'] !== ''): ?><a class="pricing-row-detail" href="<?= $e($rate['source_url']) ?>" target="_blank" rel="noopener noreferrer">Rate source</a><?php endif; ?>
                                    <?php if ($rate['verified_on'] !== ''): ?><small class="pricing-row-detail">Verified <?= $e($rate['verified_on']) ?></small><?php endif; ?>
                                </th>
                                <?php foreach ($rate['amounts'] as $amount): ?>
                                    <td<?= $amount === null ? ' class="pricing-missing"' : '' ?>><?= $e($rateCell($amount)) ?></td>
                                <?php endforeach; ?>
                            </tr>
                            <?php foreach ($rate['events'] as $event): ?>
                                <tr><th scope="row" class="pricing-event"><?= $e($event['name']) ?><small class="pricing-row-detail"><?= $e($rate['label'] . ' · ' . $event['dates']) ?></small></th>
                                    <td colspan="3"><?= $e($rateCell($event['amount'])) ?> <small>event rate</small></td></tr>
                            <?php endforeach; ?>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endforeach; ?>
        <?php if (!$rateGroups && $rateStatus !== 'free'): ?><p>Exact rates have not been published.</p><?php endif; ?>
        <?php if ($rateHasWeekend): ?>
            <p class="pricing-caption">Weekend nights: <?= $e(implode(', ', array_map(static fn ($day) => $rateDayNames[$day], $rateDoc['weekend_days'])) ?: 'None') ?></p>
        <?php endif; ?>
        <?php if ($rateGroups): ?><p class="pricing-caption">All amounts in USD. Unpublished cells may inherit another applicable rate; they do not mean free. Published schedules are not live quotes or availability.</p><?php endif; ?>
    <?php endif; ?>
    <?php if ($rateProfile['notes'] !== ''): ?><p class="pricing-profile-notes"><?= $e($rateProfile['notes']) ?></p><?php endif; ?>
    <?php if ($rateProfile['source_url'] !== '' || $rateProfile['verified_on'] !== ''): ?>
        <div class="pricing-profile-meta">
            <?php if ($rateProfile['source_url'] !== ''): ?><a href="<?= $e($rateProfile['source_url']) ?>" target="_blank" rel="noopener noreferrer">Official pricing / source</a><?php endif; ?>
            <?php if ($rateProfile['verified_on'] !== ''): ?><span>Last verified <?= $e($rateProfile['verified_on']) ?></span><?php endif; ?>
        </div>
    <?php endif; ?>
</div>
