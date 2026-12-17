<section class="admin-panel">
            <header class="admin-panel-header"><div><p>RIDB <?= moderation_e((string)$result['facility_id']) ?> · Place #<?= (int)$result['place_id'] ?></p><h2>Verified questionnaire answers</h2></div></header>
            <p>Current saved and derived answers, not a count of newly written answers. Site totals cover local answers on active RIDB Sites in this Place; inherited answers are not counted again.</p>
            <div class="admin-integration-table-wrap"><table class="admin-integration-table"><thead><tr><th>Place answers</th><th>RIDB Sites</th><th>Site baseline answers</th><th>Site overrides</th><th>Invalid stored answers</th></tr></thead><tbody><tr>
                <td><?= number_format($coverage['place_answers']) ?></td><td><?= number_format($coverage['sites']) ?></td><td><?= number_format($coverage['site_baseline_answers']) ?></td><td><?= number_format($coverage['site_override_answers']) ?></td><td><?= number_format($coverage['place_invalid']+$coverage['site_invalid']) ?></td>
            </tr></tbody></table></div>
            <?php if ($coverage['source_status']!=='verified'): ?>
                <p>Source comparison held: <?= moderation_e(str_replace('_',' ',$coverage['source_status'])) ?>. Local totals above are still available.</p>
            <?php else: ?>
                <p>Compared <?= number_format($coverage['compared_sites']) ?> physical Sites from this facility. Question comparison covers the deterministic Site translator; the source inventory below accounts separately for cached attribute values.</p>
                <?php $labels=['matched'=>'Matches source','override_preserved'=>'Override preserved','missing'=>'Missing','different'=>'Different','stored_invalid'=>'Invalid stored value','source_held'=>'Source conflict / unsupported','source_invalid'=>'Invalid source answer','no_destination'=>'No active Site question']; ?>
                <div class="admin-integration-table-wrap"><table class="admin-integration-table"><thead><tr><th>Question</th><?php foreach ($labels as $label): ?><th><?= moderation_e($label) ?></th><?php endforeach; ?></tr></thead><tbody>
                    <tr><th>Total</th><?php foreach ($labels as $key=>$label): ?><td><?= number_format($coverage['outcomes'][$key]??0) ?></td><?php endforeach; ?></tr>
                    <?php foreach ($coverage['questions'] as $question): ?>
                        <tr><td><?= moderation_e($question['label']) ?><small><?= moderation_e($question['section']) ?></small></td><?php foreach ($labels as $key=>$label): ?><td><?= number_format($question['counts'][$key]??0) ?></td><?php endforeach; ?></tr>
                    <?php endforeach; ?>
                </tbody></table></div>
            <?php endif; ?>
            <?php if (isset($coverage['raw_attributes'])): ?>
                <?php $rawAudit=$coverage['raw_attributes'];
                    $rawLabels=['matched'=>'Matches source','override_preserved'=>'Override preserved','missing'=>'Missing answer',
                    'different'=>'Different answer','stored_invalid'=>'Invalid stored answer','source_held'=>'Source conflict / unsupported',
                    'source_invalid'=>'Invalid source answer','no_destination'=>'No active Site question','mixed'=>'Mixed destinations',
                    'not_compared'=>'Not compared','recognized_not_compared'=>'Recognized / not compared','unmapped'=>'Unmapped attribute',
                    'metadata'=>'Map metadata','empty'=>'Empty value','non_site'=>'Non-Site record','retired'=>'Retired source','identity_held'=>'Identity review required']; ?>
                <h3>Source attribute inventory</h3>
                <p><?= number_format($rawAudit['total']) ?> distinct attribute name/value pairs per source record. Identical embedded and cached rows are counted once. These are attributes, not questionnaire answers or excluded Sites. A held attribute does not mean the Site was excluded.</p>
                <div class="admin-integration-table-wrap"><table class="admin-integration-table"><thead><tr><th>Outcome</th><th>Attributes</th></tr></thead><tbody>
                <?php foreach ($rawAudit['counts'] as $state=>$count): ?>
                    <tr><td><?= moderation_e($rawLabels[$state]??$state) ?></td><td><?= number_format($count) ?></td></tr>
                <?php endforeach; ?>
                </tbody></table></div>
                <p>Recognized / not compared includes attributes used by other importer paths and attributes still needing a translation audit. Unmapped means no recognized normalization or shared Site mapping; it does not prove the data was discarded.</p>
                <?php foreach ($rawAudit['groups'] as $category=>$attributes): ?>
                    <details style="margin-top:1rem"><summary><?= moderation_e($category) ?> (<?= number_format(count($attributes)) ?> attribute names)</summary>
                    <div class="admin-integration-table-wrap"><table class="admin-integration-table"><thead><tr><th>Source attribute</th><th>Example values</th><th>Question destinations</th><th>Outcomes</th></tr></thead><tbody>
                    <?php foreach ($attributes as $name=>$item): ?>
                        <tr><td><?= moderation_e((string)$name) ?></td><td><?= moderation_e(implode(' · ',array_map(static fn($v)=>$v===''?'(empty)':$v,$item['examples']))) ?></td>
                        <td><?php foreach ($item['destinations'] as $key=>$_): ?><div><?= moderation_e(llama_report_question($key)['label']??$key) ?></div><?php endforeach; ?></td>
                        <td><?php foreach ($item['counts'] as $state=>$count): ?><div><?= moderation_e($rawLabels[$state]??$state) ?>: <?= number_format($count) ?><?php if (in_array($state,['source_held','source_invalid','missing','different','no_destination'],true) && !empty($item['examples_by_status'][$state])): ?><small><?= moderation_e(' · '.implode(' · ',$item['examples_by_status'][$state])) ?></small><?php endif; ?></div><?php endforeach; ?></td></tr>
                    <?php endforeach; ?>
                    </tbody></table></div></details>
                <?php endforeach; ?>
            <?php endif; ?>
        </section>
