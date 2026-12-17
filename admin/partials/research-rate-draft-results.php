                    <?php $draft=$saved['result']['rate_screenshot_draft']; $events=llama_calendar_events(); ?>
                    <h2>Rates &amp; calendar <span class="research-count"><?= count($draft) ?></span></h2>
                    <details class="research-disclosure"><summary>Pricing review help &amp; cost</summary><p>Estimated cost: $<?= number_format((int)($saved['result']['estimated_microusd']??0)/1000000,6) ?>. <?= (int)($saved['result']['diagnostics']['unrecognized']??0) ?> rows rejected by validation.</p>
                    <p>Check the supplied evidence against these results. Blank amounts are unreported. Comparable single and double rates are classified automatically where supported; inferred capacity is identified separately from published capacity. Site matches are proposed from the current listed inventory. Review and save selected rates together. Existing rates are protected. Blank weekend or holiday totals use the existing pricing fallback; fill them in if a different amount applies.</p></details>
                    <?php if ($matchError!==''): ?><p role="alert"><?= moderation_e($matchError) ?></p><?php endif; ?>
                    <?php if ($setupPlan!==null&&!$setupPlan['blocked']): ?>
                        <section class="admin-panel">
                            <h3>Calendar &amp; prices</h3>
                            <form method="post" action="<?= moderation_e($rateReviewAction) ?>">
                                <input type="hidden" name="action" value="apply_screenshot_setup">
                                <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                                <input type="hidden" name="setup_version" value="<?= moderation_e($setupPlan['version']) ?>">
                                <h4>Operating seasons</h4>
                                <p>Verify opening dates. Rate dates alone do not prove the campground is open; dates outside the schedule may be treated as closed.</p>
                                <?php foreach ($setupPlan['seasons'] as $key=>$option): ?>
                                    <p><label><input type="checkbox" name="seasons[]" value="<?= moderation_e($key) ?>" <?= $option['status']!=='available'?'disabled':'' ?>>
                                        <?= moderation_e($option['season']['name'].' · '.$option['start'].' to '.$option['end']) ?> <?= $option['season']['is_recurring']?' (annual)':'' ?> · <?= $option['kind']==='rate'?'Rate dates; confirm operating season':'Published operating season' ?><?= $option['status']==='existing'?' · Already exists':($option['status']==='overlap'?' · Overlaps existing season':'') ?></label></p>
                                <?php endforeach; ?>
                                <?php if (!$setupPlan['seasons']): ?><p>No supported season dates extracted.</p><?php endif; ?>
                                <details class="research-disclosure" <?= $setupPlan['suggested']?'open':'' ?>><summary>Holidays (<?= count($setupPlan['holiday_ids']) ?> existing · <?= count($setupPlan['suggested']) ?> suggested)</summary>
                                <p>Select applicable holidays only. Existing holidays are retained.</p>
                                <?php foreach ($events as $id=>$event): ?>
                                    <label style="display:inline-block;margin:4px 12px 4px 0"><input type="checkbox" name="events[]" value="<?= moderation_e($id) ?>" <?= isset($setupPlan['holiday_ids'][$id])?'checked disabled':(in_array($id,$setupPlan['suggested'],true)?'checked':'') ?>> <?= moderation_e($event['name']) ?></label>
                                <?php endforeach; ?>
                                <?php if ($setupPlan['has_holiday_rates']): ?><p><label><input type="checkbox" name="confirm_holiday_impact" value="1"> I understand adding holidays may change dates charged existing holiday prices.</label></p><?php endif; ?>
                                </details>
                                <?php if ($setupPlan['stay_limits']): ?>
                                    <h4>Questionnaire Stay limit</h4>
                                    <?php $stay=$setupPlan['stay_answer']; $current=($stay['state']??'')==='answered'?($stay['value']??''):''; ?>
                                    <p>Current: <?= moderation_e($current!==''?(is_numeric($current)?$current.' days':(string)$current):(($stay['state']??'')==='unknown'?'Unknown':'Not reported')) ?>. Select the normal Place-wide limit to update the existing questionnaire answer.</p>
                                    <p><label><input type="radio" name="stay_index" value="" checked> Leave unchanged</label></p>
                                    <?php foreach ($setupPlan['stay_limits'] as $i=>$candidate): ?>
                                        <p><label><input type="radio" name="stay_index" value="<?= $i ?>"> <strong><?= moderation_e($candidate['value']) ?></strong></label> <?= moderation_e($candidate['evidence']) ?> <?= moderation_e($candidate['target']) ?> <?= moderation_e($candidate['notes']) ?></p>
                                        <?php if ($candidate['effective_from']!==''||$candidate['effective_through']!==''): ?><p>Source effective dates: <?= moderation_e($candidate['effective_from']?:'Unspecified') ?> to <?= moderation_e($candidate['effective_through']?:'Unspecified') ?>. The questionnaire stores the normal limit, not its expiration; do not select a temporary restriction as a permanent limit.</p><?php endif; ?>
                                    <?php endforeach; ?>
                                    <p><label><input type="checkbox" name="confirm_stay" value="1"> Confirm the selected limit is the normal Place-wide policy and may replace the existing questionnaire answer.</label></p>
                                <?php endif; ?>
                                <details class="research-disclosure" <?= $setupPlan['rules']?'open':'' ?>><summary>Reservation rules (<?= count($setupPlan['rules']) ?>)</summary>
                                <?php foreach ($setupPlan['rules'] as $i=>$item): $rule=$item['rule']; ?>
                                    <div class="admin-panel">
                                        <p><label><input type="checkbox" name="rules[]" value="<?= $i ?>"> <strong><?= moderation_e($rule['name']) ?></strong> (Entire Place)</label></p>

                                        <?php if (!empty($rule['weekdays'])): ?><p>Required nights: <?= moderation_e(implode(', ',array_map(static fn($d)=>['Mon','Tue','Wed','Thu','Fri','Sat','Sun'][$d-1],$rule['weekdays']))) ?></p><?php endif; ?>
                                        <?php if ($rule['when']==='holiday'): ?>
                                            <p>Friday/Saturday holiday: Thursday to Saturday nights. Sunday/Monday holiday: Friday to Sunday nights. Choose the applicable holidays below; add any missing ones above.</p>
                                            <?php foreach ($events as $id=>$event): ?><label style="display:inline-block;margin:4px 12px 4px 0"><input type="checkbox" name="rule_events[<?= $i ?>][]" value="<?= moderation_e($id) ?>" <?= in_array($id,$item['events'],true)?'checked':'' ?>> <?= moderation_e($event['name']) ?></label><?php endforeach; ?>
                                        <?php endif; ?>
                                        <?php if ($rule['effective_from']!==''||$rule['effective_through']!==''): ?><p>Effective: <?= moderation_e($rule['effective_from']?:'Not specified') ?> to <?= moderation_e($rule['effective_through']?:'Not specified') ?></p><?php endif; ?>
                                        <?php if ($item['target']!==''): ?><p>Source scope: <?= moderation_e($item['target']) ?></p><?php endif; ?>
                                        <p><?= moderation_e($rule['notes']) ?> <?= moderation_e($item['notes']) ?></p>
                                    </div>
                                <?php endforeach; ?>
                                <p>Other extracted restrictions are available in the detailed review below.</p></details>
                                <p><label><input type="checkbox" name="confirm_setup" value="1" required> I verified the selected dates, holidays and Place-wide rules.</label></p>
                                <?php if ($matchPlan!==null&&$matchPlan['rows']): ?>
                                    <h4>Site rates</h4>
                                    <?php foreach ($matchPlan['rows'] as $index=>$match): $rate=$draft[$index]; ?>
                                        <?php if ($match['duplicate_of']!==null) continue; ?>
                                        <p><?= moderation_e($match['qualifier_indices']?$match['review_target']:($rate['target'].($match['capacity_source']==='rate_family'?'':' · '.$match['capacity']))) ?>: <?= moderation_e(implode(' / ',array_map(static fn($amount)=>$amount===null?'Not reported':'$'.$amount,[$rate['weekday_total']??null,$rate['weekend_total']??null,$rate['holiday_total']??null]))) ?> / <?= moderation_e($match['unit']) ?> · <?= count($match['matched']) ?> confirmed Sites (weekday / weekend / holiday)<?= $match['uncertain']?' · '.count($match['uncertain']).' need group review':'' ?></p>
                                    <?php endforeach; ?>
                                    <input type="hidden" name="setup_rate_version" value="<?= moderation_e($matchPlan['version']) ?>">
                                    <p><label><input type="checkbox" name="confirm_rates_with_setup" value="1"> Also save prices for confirmed Sites. Existing rates are protected; uncertain or overlapping matches are skipped. Blank totals use the pricing fallback.</label></p>
                                <?php endif; ?>
                                <input type="hidden" name="form_complete" value="1">
                                <button type="submit" class="admin-button">Save calendar, rules &amp; selected prices</button>
                            </form>
                        </section>
                    <?php endif; ?>
                    <details class="research-disclosure" id="screenshot-rate-review" <?= ($setupPlan===null||$setupPlan['blocked']||!empty($matchPlan['invalid_pricing'])||!empty($matchPlan['unmatched']))?'open':'' ?>><summary>Detailed pricing &amp; Site review<?= !empty($matchPlan['unmatched'])?' · '.count($matchPlan['unmatched']).' unmatched Sites':'' ?></summary>
                    <p>For rates with multiple possible Site groups, select the groups that belong to each price and check Save this rate. Existing pricing is protected. No new AI request is needed.</p>
                    <?php if (!array_filter($draft,static fn($r)=>($r['kind']??'')==='rate')): ?><p role="alert">No rate rows were extracted from the supplied evidence. Check the saved draft before submitting another image.</p><?php endif; ?>
                    <?php if ($matchPlan!==null): ?>
                        <p><strong><?= count($matchPlan['ready_rows']) ?> rate rows with confirmed matches ready to save</strong> · <?= $matchPlan['inventory_count'] ?> listed Sites · <?= count($matchPlan['unmatched']) ?> Sites without a definite rate match.</p>
                        <?php if ($matchPlan['invalid_pricing']): ?><p>Existing pricing must be reviewed or changed to Detailed before applying rates. <a href="/campsite-pricing.php?place_id=<?= $placeId ?>" target="_blank" rel="noopener">Open Rates &amp; Closures</a></p><?php endif; ?>
                        <?php if ($matchPlan['rows']&&!array_filter($matchPlan['rows'],static fn($r)=>$r['saveable'])): ?><p role="alert">No price rows can be saved yet. See the reason beneath each extracted rate. <a href="/campsite-pricing.php?place_id=<?= $placeId ?>" target="_blank" rel="noopener">Open Rates &amp; Closures</a>, then reload this saved review.</p><?php endif; ?>
                        <?php if ($matchPlan['unmatched']): ?><details><summary>Sites without a definite rate match</summary><p><?= moderation_e(implode(', ',array_map(static fn($id)=>$matchPlan['labels'][$id],$matchPlan['unmatched']))) ?></p></details><?php endif; ?>
                    <?php endif; ?>
                    <?php if ($matchPlan!==null): ?>
                        <form method="post" action="<?= moderation_e($rateReviewAction) ?>">
                            <input type="hidden" name="action" value="apply_screenshot_rates">
                            <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                            <input type="hidden" name="match_version" value="<?= moderation_e($matchPlan['version']) ?>">
                    <?php endif; ?>
                    <?php foreach ($draft as $index=>$row): ?>
                        <?php $rowMatch=$matchPlan['rows'][$index]??null; if ($rowMatch!==null&&$rowMatch['duplicate_of']!==null) continue; ?>
                        <article class="admin-panel">
                            <h3><?= moderation_e($label($row['kind'])) ?><?= $row['target']!==''?' · '.moderation_e($rowMatch['review_target']??$row['target']):'' ?></h3>
                            <?php if ($row['kind']==='rate'): ?>
                                <p>Base: <?= moderation_e($row['weekday_total']??'Not reported') ?> · Weekend: <?= moderation_e($row['weekend_total']??'Not reported') ?> · Holiday: <?= moderation_e($row['holiday_total']??'Not reported') ?> USD / <?= moderation_e($matchPlan['rows'][$index]['unit']??$row['unit']) ?></p>
                                <p>Weekend source amount: <?= moderation_e($row['weekend']!==''?$row['weekend']:'Not reported') ?> (<?= moderation_e($row['weekend_mode']) ?>); holiday source amount: <?= moderation_e($row['holiday']!==''?$row['holiday']:'Not reported') ?> (<?= moderation_e($row['holiday_mode']) ?>). Capacity: <strong><?= moderation_e(ucfirst($row['capacity']==='unspecified'?'Needs review':$row['capacity'])) ?></strong><?= ($row['capacity_source']??'')==='inferred_rate_pair'?' (inferred from rates)':'' ?>.</p>
                                <?php if (!empty($row['capacity_reason'])): ?><p><?= moderation_e($row['capacity_reason']) ?></p><?php endif; ?>
                                <?php if (isset($matchPlan['rows'][$index])): $match=$matchPlan['rows'][$index]; ?>
                                    <?php if ($match['capacity_source']==='supplied_qualifier'): ?><p>Matched using the supplied capacity and hookup description alongside <?= moderation_e($row['target']) ?>. Review the assignment before saving.</p><?php endif; ?>
                                    <?php if ($match['capacity_source']==='rate_family'): ?><p>One price for this provider Site category; no separate capacity price was reported.</p><?php endif; ?>
                                    <?php if ($match['capacity_source']==='inventory'): ?><p>Suggested capacity: <strong><?= moderation_e(ucfirst($match['capacity'])) ?></strong> (all confirmed matching Sites have this capacity).</p><?php endif; ?>
                                    <p><strong><?= $match['ready']?'Ready for review':'Needs review' ?></strong> · <?= count($match['matched']) ?> matched Sites · <?= count($match['uncertain']) ?> uncertain · <?= count($match['existing']) ?> with existing rates · <?= count($match['overlap']) ?> overlapping draft matches.</p>
                                    <?php if ($match['reason']!==''): ?><p><?= moderation_e($match['reason']) ?></p><?php endif; ?>
                                    <?php if ($match['saveable']): ?>
                                        <p><label><input type="checkbox" name="selected[]" value="<?= $index ?>" <?= $match['ready']?'checked':'' ?>> <strong>Save this rate</strong></label></p>
                                        <fieldset><legend><?= $match['unit']==='day'?'Daily':'Nightly' ?> totals (USD)</legend>
                                            <?php foreach (['weekday'=>'Weekday','weekend'=>'Weekend','holiday'=>'Holiday'] as $key=>$heading): ?>
                                                <label><?= moderation_e($heading) ?> <input type="number" inputmode="decimal" min="0" max="999999.99" step="0.01" name="choices[<?= $index ?>][<?= $key ?>]" value="<?= moderation_e((string)($row[$key.'_total']??'')) ?>"></label>
                                            <?php endforeach; ?>
                                        </fieldset>
                                        <?php if ($match['eligible_matched']): ?>
                                            <p><label><input type="checkbox" name="choices[<?= $index ?>][matched]" value="1" <?= $match['overlap']?'':'checked' ?>> Include <?= count($match['eligible_matched']) ?> confirmed matches</label></p>
                                            <details><summary>Exclude individual matched Sites</summary>
                                                <?php foreach ($match['eligible_matched'] as $id): ?><label><input type="checkbox" name="choices[<?= $index ?>][exclude][]" value="<?= $id ?>"> <?= moderation_e($matchPlan['labels'][$id]) ?></label> <?php endforeach; ?>
                                            </details>
                                        <?php endif; ?>
                                        <?php if ($match['groups']): ?>
                                            <fieldset><legend>Assign Site groups</legend>
                                                <?php foreach ($match['groups'] as $key=>$group): ?>
                                                    <p><label><input type="checkbox" name="choices[<?= $index ?>][groups][]" value="<?= moderation_e($key) ?>"> <?= moderation_e($group['label']) ?> · <strong><?= count($group['site_ids']) ?> Sites</strong></label></p>
                                                    <details><summary>View Sites</summary><p><?= moderation_e(implode(', ',array_map(static fn($id)=>$matchPlan['labels'][$id],$group['site_ids']))) ?></p></details>
                                                <?php endforeach; ?>
                                            </fieldset>
                                        <?php endif; ?>
                                        <?php if ($match['eligible_uncertain']): ?>
                                            <details><summary>Manually include uncertain Sites (<?= count($match['eligible_uncertain']) ?>)</summary>
                                                <?php foreach ($match['eligible_uncertain'] as $id): ?><label><input type="checkbox" name="choices[<?= $index ?>][include][]" value="<?= $id ?>"> <?= moderation_e($matchPlan['labels'][$id]) ?></label> <?php endforeach; ?>
                                            </details>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                    <?php foreach (['matched'=>'Matched Sites','uncertain'=>'Possible Sites with missing or ambiguous attributes','existing'=>'Sites with existing pricing','overlap'=>'Sites covered by another draft row'] as $key=>$heading): ?>
                                        <?php if ($match[$key]): ?><details><summary><?= moderation_e($heading) ?> (<?= count($match[$key]) ?>)</summary><p><?= moderation_e(implode(', ',array_map(static fn($id)=>$matchPlan['labels'][$id],$match[$key]))) ?></p></details><?php endif; ?>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            <?php endif; ?>
                            <?php if ($row['season_name']!==''||$row['start']!==''||$row['end']!==''): ?><p><?= moderation_e($row['season_name']) ?> · <?= moderation_e($row['start']) ?> to <?= moderation_e($row['end']) ?> (<?= moderation_e($row['date_kind']) ?>)</p><?php endif; ?>
                            <?php if ($row['maximum_nights']!==null): ?><p>Maximum nights: <?= (int)$row['maximum_nights'] ?></p><?php endif; ?>
                            <?php if ($row['maximum_reservations']!==null): ?><p>Maximum reservations: <?= (int)$row['maximum_reservations'] ?></p><?php endif; ?>
                            <?php if ($row['weekdays']): ?><p>Required nights: <?= moderation_e(implode(', ',array_map(static fn($d)=>['Mon','Tue','Wed','Thu','Fri','Sat','Sun'][$d-1],$row['weekdays']))) ?></p><?php endif; ?>
                            <?php if ($row['holiday_events']): ?><p>Holidays: <?= moderation_e(implode(', ',array_map(static fn($id)=>$events[$id]['name']??$id,$row['holiday_events']))) ?> · <?= moderation_e($label($row['holiday_block'])) ?></p><?php endif; ?>
                            <?php if ($row['effective_from']!==''||$row['effective_through']!==''): ?><p>Effective: <?= moderation_e($row['effective_from']?:'Not reported') ?> to <?= moderation_e($row['effective_through']?:'Not reported') ?></p><?php endif; ?>
                            <p><?= moderation_e($row['source_label']) ?>: <?= nl2br(moderation_e($row['evidence'])) ?></p>
                            <?php if ($row['notes']!==''): ?><p><?= nl2br(moderation_e($row['notes'])) ?></p><?php endif; ?>
                            <?php if ($rowMatch!==null): $linked=array_filter($matchPlan['rows'],static fn($m)=>$m['duplicate_of']===$index); ?>
                                <?php if ($linked): ?><details><summary>Additional rate evidence (<?= count($linked) ?>)</summary>
                                    <?php foreach ($linked as $linkedIndex=>$unused): $extra=$draft[$linkedIndex]; ?>
                                        <p><strong><?= moderation_e($extra['target']) ?></strong> · <?= moderation_e($extra['source_label']) ?>: <?= nl2br(moderation_e($extra['evidence'])) ?></p>
                                        <?php if ($extra['notes']!==''): ?><p><?= nl2br(moderation_e($extra['notes'])) ?></p><?php endif; ?>
                                    <?php endforeach; ?>
                                </details><?php endif; ?>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                    <?php if ($matchPlan!==null): ?>
                        <?php if (array_filter($matchPlan['rows'],static fn($r)=>$r['saveable'])): ?>
                            <p>Only selected rates and eligible Sites are saved. Holiday prices use the saved holiday calendar.</p>
                            <p><label><input type="checkbox" name="confirm_apply" value="1" required> I reviewed the selected Site groups, season dates and prices.</label></p>
                            <input type="hidden" name="form_complete" value="1">
                            <button type="submit" class="admin-button">Save selected rates</button>
                        <?php endif; ?>
                        </form>
                    <?php endif; ?>

                    </details>
