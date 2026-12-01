<?php
// Only explicit seasonal methods of publicly visible overnight Sites.
// No live inventory, no inferred reservation requirements, no hidden counts.
if (empty($publicReportSeason['id'])) return;
require_once dirname(__DIR__, 2) . '/app/place-campsites.php';
require_once dirname(__DIR__, 2) . '/app/place-report/season-public.php';
$methodPlace = $placeReportSource ?? $place;
$methodPlaceId = (int) $methodPlace['id'];
try {
    $methodRestricted = llama_site_restricted_visibility_ids(db(), $methodPlaceId);
    $methodIds = [];
    foreach (llama_place_campsites(db(), $methodPlaceId) as $methodSite) {
        if (llama_site_is_public($methodPlace, $methodSite, $methodRestricted)
            && !preg_match('/PICNIC|SHELTER|DAY USE/i', (string) ($methodSite['raw_site_type'] ?? ''))) {
            $methodIds[] = (int) $methodSite['id'];
        }
    }
    $methodSnapshot = llama_season_site_reservation_snapshot(db(), $methodPlaceId, (int) $publicReportSeason['id'], $methodIds);
} catch (Throwable $error) {
    if (function_exists('llama_log_caught_exception')) llama_log_caught_exception($error, 'scout-report.reservation-methods');
    return;
}
$methodCounts = array_count_values(array_column($methodSnapshot, 'status'));
if (!array_diff_key($methodCounts, ['unknown'=>true])) return;
$methodLabels = ['reservable'=>'Reservable', 'fcfs'=>'First-come, first-served',
    'available'=>'Available (not reservable)', 'unavailable'=>'Seasonally unavailable', 'unknown'=>'Not reported'];
?>
<div class="scout-pricing-matrix" data-place-reservation-methods>
    <h4>Site reservation methods</h4>
    <p class="pricing-caption"><?= $e((string) $publicReportSeason['name']) ?> · Public Sites</p>
    <div class="pricing-scroll" tabindex="0" role="region" aria-label="Seasonal Site reservation methods">
        <table aria-label="Reported reservation methods by Site">
            <thead><tr><th scope="col">Reservation method</th><th scope="col">Sites</th></tr></thead>
            <tbody>
            <?php foreach ($methodLabels as $methodKey => $methodLabel): ?>
                <?php if (!empty($methodCounts[$methodKey])): ?>
                    <tr><th scope="row"><?= $e($methodLabel) ?></th><td><?= (int) $methodCounts[$methodKey] ?></td></tr>
                <?php endif; ?>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="pricing-caption">Reported seasonal methods, not live availability. Verified closures still apply.</p>
</div>
