<?php
if (!isset($adminUser,$db,$region)) { http_response_code(404); exit; }
require_once dirname(__DIR__).'/app/osm-resource-enrichment.php';
$sourceEnrichmentReady=llama_enrichment_ready($db);
$sourceEnrichmentRows=[];
if ($sourceEnrichmentReady) {
    $sourceEnrichmentQuery=$db->prepare("SELECT p.region,COUNT(*) AS total,COUNT(f.osm_id) AS found,
        SUM(CASE WHEN JSON_LENGTH(f.applied_fields)>0 THEN 1 ELSE 0 END) AS enriched,
        SUM(CASE WHEN f.review_reason IS NOT NULL THEN 1 ELSE 0 END) AS review,
        MAX(j.status) AS status,MAX(j.source_offset) AS source_offset,MAX(j.source_bytes) AS source_bytes
        FROM osm_resource_publications p".LLAMA_ENRICHMENT_ACTIVE_JOIN." LEFT JOIN osm_resource_enrichment_facts f ON f.osm_type=p.osm_type AND f.osm_id=p.osm_id
        LEFT JOIN osm_resource_enrichment_jobs j ON j.region=p.region
        WHERE p.disposition='published' AND p.region=? GROUP BY p.region");
    $sourceEnrichmentQuery->execute([$region]);
    $sourceEnrichmentRows=$sourceEnrichmentQuery->fetchAll(PDO::FETCH_ASSOC);
}
?>
<details open class="admin-panel" id="state-source-recovery"><summary>Recover missing source tags (legacy imports)</summary>
    <?php if (!$sourceEnrichmentReady): ?>
        <p>Run <code>tools/migrations/20261128_osm_resource_enrichment.sql</code> first.</p>
    <?php else: ?>
        <p>Recover address, contact and opening-hours tags directly from the state extract using each published Resource's original OSM identity. Existing values and verification dates are preserved. No paid lookup API or public OSM query service is used.</p>
        <p><?= number_format(array_sum(array_column($sourceEnrichmentRows,'total'))) ?> active OSM Resources eligible for source matching. Non-OSM records require a different source.</p>
        <div data-enrichment-controls data-csrf="<?= $e(moderation_csrf_token()) ?>">
            <input type="hidden" data-enrichment-region value="<?= $e($region) ?>">
            <div class="admin-user-form-actions">
                <button type="button" class="admin-button" data-enrichment-start>Enrich / resume</button>
                <button type="button" class="admin-button is-muted" data-enrichment-pause disabled>Pause</button>
                <button type="button" class="admin-button is-muted" data-enrichment-restart>Restart selected state</button>
                <a class="admin-button is-muted" href="<?= $e($stateUrl.'&view=source') ?>#state-source-recovery">Refresh totals</a>
            </div>
            <progress max="100" value="0" data-enrichment-progress></progress>
            <p data-enrichment-status role="status" aria-live="polite">Only use this recovery scan for older imports missing source tags. New imports already collect tags. Keep this page open while processing.</p>
            <noscript>JavaScript is required to process bounded batches.</noscript>
        </div>
        <p>This recovery scan downloads the selected state's extract again. Do not use it for routine new imports; Import and Refresh already process saved source facts.</p>
        <div class="admin-table-wrap"><table class="admin-table">
            <thead><tr><th>State</th><th>Eligible</th><th>Source found</th><th>Enriched</th><th>Not matched</th><th>Review / no new fields</th><th>Scan</th></tr></thead>
            <tbody><?php foreach ($sourceEnrichmentRows as $row): ?>
                <tr><td><?= $e(llama_osm_resource_states()[$row['region']] ?? $row['region']) ?> <a href="https://llamascout.com/api/osm-resource-enrichment.php?region=<?= $e(rawurlencode($row['region'])) ?>" target="_blank" rel="noopener noreferrer">Source export</a></td><td><?= number_format((int)$row['total']) ?></td>
                    <td><?= number_format((int)$row['found']) ?></td><td><?= number_format((int)$row['enriched']) ?></td><td><?= number_format(max(0,(int)$row['total']-(int)$row['found'])) ?></td>
                    <td><?= number_format((int)$row['review']) ?></td><td><?= $e($row['status'] ?? 'Not started') ?><?= (int)$row['source_bytes']>0?' ('.(int)floor(100*(int)$row['source_offset']/(int)$row['source_bytes']).'%)':'' ?></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <p><a href="https://www.openstreetmap.org/copyright">© OpenStreetMap contributors, ODbL</a></p>
    <?php endif; ?>
</details>
<?php if ($sourceEnrichmentReady): ?><script src="/js/admin-resource-enrichment.js?v=<?= (int)filemtime(__DIR__.'/js/admin-resource-enrichment.js') ?>" defer></script><?php endif; ?>
