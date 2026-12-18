<?php
$draft=$saved['result']['rate_screenshot_draft'];
$events=llama_calendar_events();
$rateRows=[];$otherRows=[];
foreach ($draft as $index=>$row) {
    $match=$matchPlan['rows'][$index]??null;
    if (($row['kind']??'')!=='rate') {$otherRows[$index]=$row;continue;}
    if (($match['duplicate_of']??null)!==null) continue;
    $window=trim(($row['season_name']??'').' · '.($row['start']??'').' to '.($row['end']??''),' ·');
    if (empty($row['start'])||empty($row['end'])) $window='Season: N/A';
    $unit=$match['unit']??$row['unit'];
    $key=($row['start']??'').'|'.($row['end']??'').'|'.$window.'|'.($unit==='night'?'0':'1').$unit;
    $rateRows[$key]['window']=$window;
    $rateRows[$key]['unit']=$unit;
    $rateRows[$key]['rows'][$index]=$row;
}
ksort($rateRows,SORT_NATURAL);
$rateCount=array_sum(array_map(static fn($g)=>count($g['rows']),$rateRows));
$savedCount=count($matchPlan['saved_sites']??[]);
$protectedCount=count($matchPlan['protected_sites']??[]);
$unmatchedCount=count($matchPlan['unmatched']??[]);
$suggestedCount=count($matchPlan['suggested_sites']??[]);
$unsuggested=array_values(array_diff($matchPlan['unmatched']??[],$matchPlan['suggested_sites']??[]));
$inventoryCount=$matchPlan['inventory_count']??null;
$saveable=$matchPlan!==null&&array_filter($matchPlan['rows'],static fn($r)=>$r['saveable']);
$pendingSeasons=array_filter($setupPlan['seasons']??[],static fn($r)=>$r['status']==='available');
$rateFeedback=$rateFeedback??[];
$initialSelected=0;
foreach ($matchPlan['rows']??[] as $m) if (!empty($m['saveable'])&&(!empty($m['ready'])||!empty($m['suggestion']))) $initialSelected++;
$money=static fn($amount)=>$amount===null||$amount===''?'N/A':'$'.number_format((float)$amount,2);
$siteNames=static fn(array $ids)=>implode(', ',array_map(static fn($id)=>$matchPlan['labels'][$id]??'Site #'.$id,$ids));
$showUtility=static function(string $kind,mixed $state,string $amps=''):void {
    $name=$kind==='electric'?'Electric':'Water';
    $class=$state===true?'is-available':($state===false?'is-unavailable':($state==='mixed'?'is-mixed':'is-unknown'));
    $description=$name.': '.($state===true?'Yes':($state===false?'No':($state==='mixed'?'Mixed':'N/A')));
    if ($kind==='electric'&&$amps!=='') $description.=' '.$amps;
    ?>
    <span class="research-utility is-<?= $kind ?> <?= $class ?>" role="img" title="<?= moderation_e($description) ?>" aria-label="<?= moderation_e($description) ?>">
        <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
            <?php if ($kind==='electric'): ?><path d="M13 2 4 14h7l-1 8 10-12h-8l1-8Z"/><?php else: ?><path d="M3 10h12a5 5 0 0 1 5 5v2h-5v-2H3M3 8v9M9 10V5M5 5h8M18 20v2"/><?php endif; ?>
            <?php if ($state===false): ?><path class="research-utility-strike" d="M3 3l18 18"/><?php endif; ?>
        </svg>
        <?php if ($state===null||$state==='mixed'): ?><small aria-hidden="true"><?= $state==='mixed'?'±':'?' ?></small><?php endif; ?>
    </span>
    <?php
};
$showHooks=static function(array $facts) use ($showUtility):void {
    $amps=is_string($facts['amps']??null)&&$facts['amps']!=='mixed'?$facts['amps']:'';
    ?><span class="research-hookups"><?php $showUtility('electric',$facts['electric']??null,$amps);$showUtility('water',$facts['water']??null); ?>
        <?php if ($amps!==''): ?><small><?= moderation_e($amps) ?></small><?php endif; ?>
    </span><?php
};
$shortStatus=static function(?array $m):array {
    if ($m===null) return ['N/A','muted'];
    if (!empty($m['fully_saved'])) return ['Saved','good'];
    if ($m['ready']) return ['Ready','good'];
    if (!empty($m['suggestion'])) return ['Suggested','warn'];
    if ($m['overlap']) return ['Conflict','warn'];
    if ($m['saveable']) return ['Review','warn'];
    $reason=$m['reason'];
    if (str_starts_with($reason,'No unique existing season')) return ['Season required','warn'];
    if (str_contains($reason,'Detailed')) return ['Set Detailed','warn'];
    if (str_contains($reason,'fee classification')) return ['Set fee','warn'];
    if (str_contains($reason,'protected pricing')) return ['Protected','warn'];
    if (str_contains($reason,'manual matching')) return ['Review type','warn'];
    if (str_contains($reason,'effective dates')) return ['Review dates','warn'];
    return ['No match','muted'];
};
?>
<section class="research-rate-workspace" id="screenshot-rate-review">
    <header class="research-rate-heading">
        <h2>Rates &amp; calendar <span class="research-count"><?= $rateCount ?></span></h2>
        <?php if (count($context['ridb_ids']??[])===1): ?>
            <form method="post" action="<?= moderation_e($rateReviewAction) ?>">
                <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                <input type="hidden" name="research_action" value="refresh_provider_rates">
                <input type="hidden" name="facility" value="<?= moderation_e((string)array_values($context['ridb_ids'])[0]) ?>">
                <button class="admin-button is-muted" type="submit">Sync Recreation.gov rates · Free</button>
            </form>
        <?php endif; ?>
        <a class="admin-button is-muted" href="<?= moderation_e($rateReviewAction.'#screenshot-rate-review') ?>">Refresh matches · Free</a>
    </header>
    <?php if (!empty($rateFeedback['provider_sync'])): ?>
        <?php if (!empty($rateFeedback['error'])): ?><div class="admin-notice is-error" role="alert"><strong>No rates saved.</strong> <?= moderation_e((string)$rateFeedback['error']) ?></div><?php endif; ?>
        <?php if (!empty($rateFeedback['notice'])): ?><div class="admin-user-notice is-success" role="status"><?= moderation_e((string)$rateFeedback['notice']) ?></div><?php endif; ?>
    <?php endif; ?>
    <?php if ($matchError!==''): ?><p class="admin-notice is-error" role="alert"><?= moderation_e($matchError) ?></p><?php endif; ?>
    <?php if ($matchPlan!==null): ?>
        <div class="research-rate-stats">
            <div><span>Sites</span><strong><?= (int)$inventoryCount ?></strong></div>
            <div><span>Saved matches</span><strong><?= $savedCount ?></strong></div>
            <div><span>Protected / verify</span><strong<?= $protectedCount?' class="research-warn"':'' ?>><?= $protectedCount ?></strong></div>
            <div><span>Unassigned</span><strong<?= $unmatchedCount?' class="research-warn"':'' ?>><?= $unmatchedCount ?></strong><?php if ($suggestedCount): ?><span><?= $suggestedCount ?> suggested</span><?php endif; ?></div>
        </div>
    <?php endif; ?>
    <?php if ($pendingSeasons): ?>
        <div class="research-rate-alert"><strong>Save season first.</strong> Verify the operating dates below to unlock rates.</div>
    <?php elseif ($setupPlan!==null&&$setupPlan['blocked']): ?>
        <div class="research-rate-alert">Calendar blocked. Review existing pricing.</div>
    <?php endif; ?>
    <?php if (!empty($matchPlan['invalid_pricing'])): ?>
        <div class="research-rate-alert">Detailed pricing required. <a href="/campsite-pricing.php?place_id=<?= $placeId ?>" target="_blank" rel="noopener">Rates &amp; Closures</a></div>
    <?php endif; ?>
    <?php if ($setupPlan!==null&&!$setupPlan['blocked']): ?>
        <section class="research-rate-section">
            <h3>Calendar</h3>
            <form method="post" action="<?= moderation_e($rateReviewAction) ?>">
                <input type="hidden" name="action" value="apply_screenshot_setup">
                <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                <input type="hidden" name="setup_version" value="<?= moderation_e($setupPlan['version']) ?>">
                <?php if ($setupPlan['seasons']): ?>
                    <div class="research-table-scroll"><table class="research-data-table research-calendar-table">
                        <thead><tr><th scope="col">Save</th><th scope="col">Season</th><th scope="col">Opens</th><th scope="col">Closes</th><th scope="col">Status</th></tr></thead>
                        <tbody><?php foreach ($setupPlan['seasons'] as $key=>$option): ?>
                            <tr><td><input type="checkbox" name="seasons[]" value="<?= moderation_e($key) ?>" aria-label="Save <?= moderation_e($option['season']['name'].' '.$option['start']) ?>" <?= $option['status']!=='available'?'disabled':'' ?> <?= $option['status']==='existing'?'checked':'' ?>></td>
                                <th scope="row"><?= moderation_e($option['season']['name']) ?><?= $option['season']['is_recurring']?' <small>Annual</small>':'' ?></th>
                                <td class="research-nowrap"><?= moderation_e($option['start']) ?></td><td class="research-nowrap"><?= moderation_e($option['end']) ?></td>
                                <td><span class="research-rate-status <?= $option['status']==='existing'?'is-good':'is-warn' ?>"><?= $option['status']==='existing'?'Saved':($option['status']==='overlap'?'Overlap':($option['kind']==='rate'?'Verify dates':'New')) ?></span></td>
                            </tr>
                        <?php endforeach; ?></tbody>
                    </table></div>
                <?php else: ?><p class="research-secondary">Seasons: N/A</p><?php endif; ?>
                <?php if (array_filter($pendingSeasons,static fn($s)=>$s['kind']==='rate')): ?><p class="research-secondary">Rate dates ≠ operating dates. Confirm opening/closing before saving.</p><?php endif; ?>
                <div class="research-calendar-options">
                    <details class="research-disclosure" <?= $setupPlan['suggested']?'open':'' ?>>
                        <summary>Holidays <span class="research-count"><?= count($setupPlan['holiday_ids']) ?> saved · <?= count($setupPlan['suggested']) ?> new</span></summary>
                        <div class="research-check-grid"><?php foreach ($events as $id=>$event): ?>
                            <label><input type="checkbox" name="events[]" value="<?= moderation_e($id) ?>" <?= isset($setupPlan['holiday_ids'][$id])?'checked disabled':(in_array($id,$setupPlan['suggested'],true)?'checked':'') ?>> <?= moderation_e($event['name']) ?></label>
                        <?php endforeach; ?></div>
                        <?php if ($setupPlan['has_holiday_rates']): ?><label class="research-check"><input type="checkbox" name="confirm_holiday_impact" value="1"> Confirm changes to existing holiday charges</label><?php endif; ?>
                    </details>
                    <details class="research-disclosure" <?= $setupPlan['rules']?'open':'' ?>>
                        <summary>Reservation rules <span class="research-count"><?= count($setupPlan['rules']) ?></span></summary>
                        <?php if (!$setupPlan['rules']): ?><p class="research-secondary">N/A</p><?php endif; ?>
                        <?php foreach ($setupPlan['rules'] as $i=>$item): $rule=$item['rule']; ?>
                            <div class="research-rule-row">
                                <label class="research-check"><input type="checkbox" name="rules[]" value="<?= $i ?>"> <strong><?= moderation_e($rule['name']) ?></strong> <small>Entire Place</small></label>
                                <?php if (!empty($rule['weekdays'])): ?><p class="research-secondary">Nights: <?= moderation_e(implode(', ',array_map(static fn($d)=>['Mon','Tue','Wed','Thu','Fri','Sat','Sun'][$d-1],$rule['weekdays']))) ?></p><?php endif; ?>
                                <?php if ($rule['when']==='holiday'): ?>
                                    <p class="research-secondary">Fri/Sat holiday: Thu–Sat nights. Sun/Mon: Fri–Sun nights.</p>
                                    <div class="research-check-grid"><?php foreach ($events as $id=>$event): ?><label><input type="checkbox" name="rule_events[<?= $i ?>][]" value="<?= moderation_e($id) ?>" <?= in_array($id,$item['events'],true)?'checked':'' ?>> <?= moderation_e($event['name']) ?></label><?php endforeach; ?></div>
                                <?php endif; ?>
                                <?php if ($rule['effective_from']!==''||$rule['effective_through']!==''): ?><p class="research-secondary">Effective: <?= moderation_e($rule['effective_from']?:'N/A') ?> to <?= moderation_e($rule['effective_through']?:'N/A') ?></p><?php endif; ?>
                                <details class="research-evidence"><summary>Evidence</summary><p><?= moderation_e($item['target']) ?> <?= moderation_e($rule['notes']) ?> <?= moderation_e($item['notes']) ?></p></details>
                            </div>
                        <?php endforeach; ?>
                    </details>
                    <?php if ($setupPlan['stay_limits']): ?>
                        <details class="research-disclosure" open><summary>Stay limit <span class="research-count"><?= count($setupPlan['stay_limits']) ?></span></summary>
                            <?php $stay=$setupPlan['stay_answer'];$current=($stay['state']??'')==='answered'?($stay['value']??''):''; ?>
                            <p class="research-secondary">Current: <?= moderation_e($current!==''?(is_numeric($current)?$current.' days':(string)$current):'N/A') ?></p>
                            <label class="research-check"><input type="radio" name="stay_index" value="" checked> Keep current</label>
                            <?php foreach ($setupPlan['stay_limits'] as $i=>$candidate): ?>
                                <label class="research-check"><input type="radio" name="stay_index" value="<?= $i ?>"> <strong><?= moderation_e($candidate['value']) ?></strong> <?= moderation_e($candidate['target']) ?></label>
                                <details class="research-evidence"><summary>Evidence</summary><p><?= moderation_e($candidate['evidence']) ?> <?= moderation_e($candidate['notes']) ?></p><?php if ($candidate['effective_from']!==''||$candidate['effective_through']!==''): ?><p>Effective: <?= moderation_e($candidate['effective_from']?:'N/A') ?> to <?= moderation_e($candidate['effective_through']?:'N/A') ?>. Do not save temporary limits as permanent.</p><?php endif; ?></details>
                            <?php endforeach; ?>
                            <label class="research-check"><input type="checkbox" name="confirm_stay" value="1"> Confirm normal Place-wide limit</label>
                        </details>
                    <?php endif; ?>
                </div>
                <div class="research-rate-actions">
                    <div class="research-rate-checks">
                        <label class="research-check"><input type="checkbox" name="confirm_setup" value="1" required> Verified dates &amp; rules</label>
                        <?php if ($matchPlan!==null&&$matchPlan['rows']): ?>
                            <input type="hidden" name="setup_rate_version" value="<?= moderation_e($matchPlan['version']) ?>">
                            <label class="research-check"><input type="checkbox" name="confirm_rates_with_setup" value="1"> Also save confirmed prices</label>
                        <?php endif; ?>
                    </div>
                    <input type="hidden" name="form_complete" value="1">
                    <button type="submit" class="admin-button">Save calendar</button>
                </div>
            </form>
        </section>
    <?php endif; ?>
    <section class="research-rate-section" id="site-rate-review">
        <header class="research-rate-heading"><h3>Site rates</h3>
            <?php if ($suggestedCount): ?><span class="research-warn"><?= $suggestedCount ?> suggested Sites</span><?php endif; ?>
            <?php if ($unsuggested): ?><details class="research-unmatched"><summary title="Sites without a definite or suggested rate match"><?= count($unsuggested) ?> unmatched Sites</summary><p><?= moderation_e($siteNames($unsuggested)) ?></p></details><?php endif; ?>
        </header>

        <?php if (empty($rateFeedback['provider_sync'])): ?>
        <?php if (!empty($rateFeedback['error'])): ?><div class="admin-notice is-error" role="alert"><strong>No rates saved.</strong> <?= moderation_e((string)$rateFeedback['error']) ?></div><?php endif; ?>
        <?php if (!empty($rateFeedback['notice'])): ?><div class="admin-user-notice is-success" role="status"><?= moderation_e((string)$rateFeedback['notice']) ?></div><?php endif; ?>
        <?php endif; ?>
        <?php if ($suggestedCount): ?><p class="research-secondary">Suggested prices and Site groups are selected. Uncheck any you don't approve; confirm and save below.</p><?php endif; ?>
        <?php if (!$rateRows): ?><p class="research-secondary">Rates: N/A</p><?php endif; ?>
        <?php if ($matchPlan!==null): ?>
            <form method="post" action="<?= moderation_e($rateReviewAction.'&review=site-rates#site-rate-review') ?>" data-research-rate-form>
                <input type="hidden" name="action" value="apply_screenshot_rates">
                <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                <input type="hidden" name="match_version" value="<?= moderation_e($matchPlan['version']) ?>">
        <?php endif; ?>
        <?php foreach ($rateRows as $group): ?>
            <?php if ($group['window']==='Season: N/A'): ?><details><summary>Undated rates · <?= count($group['rows']) ?> · Review only</summary><?php endif; ?>
            <?php $groupRows=$group['rows']; uasort($groupRows,static fn($a,$b)=>(float)($a['weekday_total']??0)<=>(float)($b['weekday_total']??0)); ?>
            <div class="research-rate-window"><strong><?= moderation_e($group['window']) ?></strong><span><?= moderation_e($group['unit']==='night'?'Nightly':($group['unit']==='day'?'Daily':ucfirst($group['unit']))) ?></span></div>
            <?php foreach ($matchPlan['pickers']??[] as $pool):
                if (array_diff($pool['indices'],array_keys($groupRows))) continue;
                $options=array_intersect_key($groupRows,array_flip($pool['indices']));
                $optionList=static function() use ($options,$money):void { ?>
                    <option value="">Unassigned</option>
                    <?php foreach ($options as $idx=>$option): ?>
                        <option value="<?= (int)$idx ?>"><?= moderation_e($money($option['weekday_total'])) ?></option>
                    <?php endforeach; ?>
                <?php }; ?>
                <section hidden data-rate-pool="<?= implode(',',array_keys($options)) ?>" class="research-rate-pool">
                    <div class="research-rate-window"><strong><?= moderation_e(ucwords($pool['family'])) ?> · <?= count($pool['ids']) ?> Sites</strong>
                        <span><?= implode(' / ',array_map(static fn($r)=>moderation_e($money($r['weekday_total'])),$options)) ?></span>
                        <span data-rate-remaining role="status"></span></div>
                    <div class="research-table-scroll"><table class="research-data-table">
                        <thead><tr><th>Loop</th><th>Size</th><th>Hookups</th><th>Sewer</th><th>Sites</th><th>Rate</th></tr></thead>
                        <tbody><?php foreach ($pool['parts'] as $part): ?>
                            <tr data-rate-part>
                                <td><?= moderation_e($part['loop']?:'N/A') ?><?php if ($part['proximity']!==''): ?><small> · <?= moderation_e($part['proximity']) ?></small><?php endif; ?></td>
                                <td><?= moderation_e($part['capacity']??'N/A') ?></td>
                                <td><?php $showHooks($part); ?></td>
                                <td><?= $part['sewer']===null?'N/A':($part['sewer']?'Yes':'No') ?></td>
                                <td><details><summary><?= count($part['site_ids']) ?> Sites</summary>
                                    <?php foreach ($part['site_ids'] as $id): ?>
                                        <label><?= moderation_e($matchPlan['labels'][$id]) ?>
                                            <select data-rate-site="<?= (int)$id ?>"><?php $optionList(); ?></select>
                                        </label>
                                    <?php endforeach; ?>
                                </details></td>
                                <td><select data-rate-bulk aria-label="<?= moderation_e($part['loop'].' '.$part['label'].' group rate') ?>">
                                    <option value="mixed" disabled>Mixed</option><?php $optionList(); ?>
                                </select></td>
                            </tr>
                        <?php endforeach; ?></tbody>
                    </table></div>
                    <?php foreach ($options as $idx=>$option): if (!empty($matchPlan['rows'][$idx]['saved_ids'])): ?>
                        <details><summary>Saved <?= moderation_e($money($option['weekday_total'])) ?> · <?= count($matchPlan['rows'][$idx]['saved_ids']) ?></summary><?= moderation_e($siteNames($matchPlan['rows'][$idx]['saved_ids'])) ?></details>
                    <?php endif; endforeach; ?>
                    <details><summary>Prices &amp; evidence</summary>
                        <?php foreach ($options as $idx=>$option): ?>
                            <div data-rate-fields="<?= (int)$idx ?>"><strong><?= moderation_e($money($option['weekday_total'])) ?></strong>
                                <?= moderation_e((string)($option['evidence']??'')) ?>
                            </div>
                        <?php endforeach; ?>
                    </details>
                </section>
            <?php endforeach; ?>
            <div class="research-table-scroll"><table class="research-data-table research-price-table">
                <thead><tr><th scope="col">Save</th><th scope="col">Type</th><th scope="col">Size</th><th scope="col">Hookups</th><th scope="col">Base ($)</th><th scope="col">Wknd ($)</th><th scope="col">Holiday ($)</th><th scope="col">Match</th><th scope="col">Saved</th><th scope="col">Review</th><th scope="col">Status</th></tr></thead>
                <tbody>
                <?php foreach ($groupRows as $index=>$row):
                    $match=$matchPlan['rows'][$index]??null;
                    $suggestion=$match['suggestion']??null;
                    $facts=$match['inferred_group']??$match['summary']??[];
                    if (!$facts) {
                        $qualifier=llama_research_screenshot_rate_qualifier($row);
                        $rateType=$qualifier['target']??llama_research_screenshot_category($row['target']);
                        $facts=['electric'=>str_ends_with($rateType,' nonelectric')?false:(str_ends_with($rateType,' electric')?true:null),
                            'water'=>$qualifier['water']??null,'sewer'=>$qualifier['sewer']??null];
                    }
                    $capacity=$facts['capacity']??(in_array($row['capacity']??'',['single','double','group'],true)?ucfirst($row['capacity']):null);
                    $capacity=$capacity==='mixed'?'Mixed':($capacity??'N/A');
                    $type=llama_research_screenshot_category($row['target']);
                    $shortType=preg_replace('/ (?:electric|nonelectric)$/','',$type);
                    if (!in_array($shortType,['standard','tent only','rv','walk to','group','equestrian'],true)&&!llama_research_screenshot_day_family($type)) $shortType=$match['review_target']??$row['target'];
                    $shortType=preg_replace('/\bRv\b/i','RV',ucwords($shortType));
                    [$status,$statusClass]=$shortStatus($match);
                    $editable=!empty($match['saveable']);
                    $reviewCount=count($match['review_ids']??[]);
                    $savedIds=$match['saved_ids']??[];
                    $storedGroups=[];
                    foreach ($match['display_existing']??[] as $id) {
                        $stored=$match['stored'][$id]??null;
                        $key=json_encode([$stored,in_array($id,$savedIds,true)]);
                        $storedGroups[$key]['rate']=$stored;
                        $storedGroups[$key]['ids'][]=$id;
                    }
                ?>
                    <tr class="research-rate-row" data-research-rate-row>
                        <td><?php if ($editable): ?><input type="checkbox" name="selected[]" value="<?= $index ?>" aria-label="Save <?= moderation_e($match['review_target']) ?> <?= moderation_e($money($row['weekday_total'])) ?>" <?= ($match['ready']||$suggestion!==null)?'checked':'' ?> data-research-rate-selected><?php else: ?><span class="research-secondary">·</span><?php endif; ?></td>
                        <th scope="row" class="research-rate-type"><?= moderation_e($shortType) ?></th>
                        <td><?= moderation_e($capacity) ?></td>
                        <td><?php $showHooks($facts); ?></td>
                        <?php foreach (['weekday'=>'Base','weekend'=>'Weekend','holiday'=>'Holiday'] as $field=>$heading): $value=$row[$field.'_total']??null; ?>
                            <td class="research-price-cell">
                                <?php if ($editable): ?><input class="research-price-input" type="number" inputmode="decimal" min="0" max="999999.99" step="0.01" name="choices[<?= $index ?>][<?= $field ?>]" value="<?= moderation_e((string)($value??'')) ?>" placeholder="N/A" aria-label="<?= moderation_e($heading.' price for '.$match['review_target']) ?>" title="<?= $field!=='weekday'?'Blank uses pricing fallback':'USD' ?>">
                                <?php else: ?><span<?= $value===null?' class="research-secondary" title="Unreported"':'' ?>><?= moderation_e($money($value)) ?></span><?php endif; ?>
                            </td>
                        <?php endforeach; ?>
                        <td class="research-number"><?= $match===null?'N/A':count($match['eligible_matched']) ?></td>
                        <td class="research-number"><?= $match===null?'N/A':count($savedIds) ?></td>
                        <td class="research-number<?= $reviewCount?' research-warn':'' ?>"><?= $match===null?'N/A':$reviewCount ?></td>
                        <td><button type="button" class="research-rate-toggle" data-research-rate-toggle aria-expanded="false" aria-controls="research-rate-detail-<?= $index ?>" hidden title="<?= moderation_e($suggestion['reason']??$match['reason']??'Rate evidence') ?>"><span class="research-rate-status is-<?= $statusClass ?>"><?= moderation_e($status) ?></span><span aria-hidden="true">▾</span></button><noscript><span class="research-rate-status is-<?= $statusClass ?>"><?= moderation_e($status) ?></span></noscript></td>
                    </tr>
                    <tr id="research-rate-detail-<?= $index ?>" data-research-rate-detail class="research-rate-detail"><td colspan="11">
                        <details class="research-rate-detail-content">
                            <summary>Review <?= moderation_e($money($row['weekday_total'])) ?> · <?= moderation_e($match['review_target']??$row['target']) ?></summary>
                            <?php if ($match!==null): ?>
                                <?php if ($suggestion!==null): ?><p class="research-secondary"><strong class="research-warn">Suggested:</strong> <?= moderation_e($suggestion['reason']) ?></p><?php endif; ?>
                                <?php if ($match['reason']!==''): ?><p class="research-secondary"><?= moderation_e($match['reason']) ?></p><?php endif; ?>
                                <div class="research-rate-detail-grid">
                                    <?php if ($match['eligible_matched']): ?><div><strong>Matched <?= count($match['eligible_matched']) ?></strong><p><?= moderation_e($siteNames($match['eligible_matched'])) ?></p></div><?php endif; ?>
                                    <?php foreach ($storedGroups as $storedGroup): $stored=$storedGroup['rate'];$ids=$storedGroup['ids']; ?>
                                        <div><strong><?= !array_diff($ids,$savedIds)?'Saved match':'Protected' ?> <?= count($ids) ?></strong>
                                            <?php if ($stored!==null): ?><p>Stored: <?= moderation_e($money($stored['price'])) ?> / <?= moderation_e($money($stored['weekend_price'])) ?> / <?= moderation_e($money($stored['holiday_price'])) ?></p>
                                            <?php else: ?><p>Verify in Rates &amp; Closures</p><?php endif; ?>
                                            <p><?= moderation_e($siteNames($ids)) ?></p>
                                        </div>
                                    <?php endforeach; ?>
                                    <?php if ($match['overlap']): ?><div><strong>Conflict <?= count($match['overlap']) ?></strong><p><?= moderation_e($siteNames($match['overlap'])) ?></p></div><?php endif; ?>
                                </div>
                                <?php if ($editable&&$match['eligible_matched']): ?>
                                    <label class="research-check"><input type="checkbox" name="choices[<?= $index ?>][matched]" value="1" <?= $match['overlap']?'':'checked' ?>> Include <?= count($match['eligible_matched']) ?> matched Sites</label>
                                    <details><summary>Exclude Sites</summary><div class="research-check-grid">
                                        <?php foreach ($match['eligible_matched'] as $id): ?><label><input type="checkbox" name="choices[<?= $index ?>][exclude][]" value="<?= $id ?>"> <?= moderation_e($matchPlan['labels'][$id]) ?></label><?php endforeach; ?>
                                    </div></details>
                                <?php endif; ?>
                                <?php if ($editable&&$match['groups']): ?>
                                    <h4>Site groups · <?= count($match['groups']) ?></h4>
                                    <table class="research-data-table research-group-table">
                                        <thead><tr><th scope="col">Use</th><th scope="col">Size</th><th scope="col">Hookups</th><th scope="col">Sewer</th><th scope="col">Sites</th><th scope="col">Site numbers</th></tr></thead>
                                        <tbody><?php foreach ($match['groups'] as $key=>$siteGroup): $suggested=($suggestion['group']??null)===$key; ?>
                                            <tr<?= $suggested?' class="research-suggested-group"':'' ?>><td><?php if ($editable): ?><input type="checkbox" name="choices[<?= $index ?>][groups][]" value="<?= moderation_e($key) ?>" aria-label="<?= moderation_e($siteGroup['label'].($suggested?' (suggested)':'')) ?>"<?= $suggested?' checked data-research-suggested-group':'' ?>><?php else: ?>·<?php endif; ?></td>
                                                <td><?= moderation_e($siteGroup['capacity']??'N/A') ?><?php if ($suggested): ?><small class="research-warn">Suggested</small><?php endif; ?></td><td><?php $showHooks($siteGroup); ?></td>
                                                <td><?= ($siteGroup['sewer']??null)===true?'Yes':(($siteGroup['sewer']??null)===false?'No':'N/A') ?></td>
                                                <td class="research-number"><?= count($siteGroup['site_ids']) ?></td>
                                                <td><details><summary>View</summary><p><?= moderation_e($siteNames($siteGroup['site_ids'])) ?></p></details></td>
                                            </tr>
                                        <?php endforeach; ?></tbody>
                                    </table>
                                <?php endif; ?>
                                <?php if ($editable&&$match['eligible_uncertain']): ?>
                                    <details><summary>Individual Sites (<?= count($match['eligible_uncertain']) ?>)</summary><div class="research-check-grid">
                                        <?php foreach ($match['eligible_uncertain'] as $id): ?><label><input type="checkbox" name="choices[<?= $index ?>][include][]" value="<?= $id ?>"> <?= moderation_e($matchPlan['labels'][$id]) ?></label><?php endforeach; ?>
                                    </div></details>
                                <?php elseif ($reviewCount&&!$match['groups']): ?><p>Review: <?= moderation_e($siteNames($match['review_ids'])) ?></p><?php endif; ?>
                            <?php endif; ?>
                            <details class="research-rate-source"><summary>Source evidence</summary>
                                <p><strong><?= moderation_e($row['source_label']) ?></strong>: <?= nl2br(moderation_e($row['evidence'])) ?></p>
                                <?php if (!empty($row['notes'])): ?><p><?= nl2br(moderation_e($row['notes'])) ?></p><?php endif; ?>
                                <?php if (!empty($row['capacity_reason'])): ?><p><?= moderation_e($row['capacity_reason']) ?></p><?php endif; ?>
                                <p>Category: <?= moderation_e($row['target']) ?> · Capacity: <?= moderation_e(($row['capacity']??'unspecified')==='unspecified'?'N/A':$row['capacity']) ?></p>
                                <?php foreach (['weekend'=>'Weekend','holiday'=>'Holiday'] as $field=>$heading): if (($row[$field]??'')==='') continue; ?><p><?= $heading ?>: <?= moderation_e($row[$field]) ?> (<?= moderation_e($row[$field.'_mode']) ?>)</p><?php endforeach; ?>
                                <?php if (!empty($row['effective_from'])||!empty($row['effective_through'])): ?><p>Effective: <?= moderation_e($row['effective_from']?:'N/A') ?> to <?= moderation_e($row['effective_through']?:'N/A') ?></p><?php endif; ?>
                                <?php if ($match!==null): foreach ($matchPlan['rows'] as $linkedIndex=>$linked): if ($linked['duplicate_of']!==$index) continue; $extra=$draft[$linkedIndex]; ?>
                                    <p><strong><?= moderation_e($extra['target']) ?></strong> · <?= moderation_e($extra['source_label']) ?>: <?= nl2br(moderation_e($extra['evidence'])) ?></p>
                                    <?php if (!empty($extra['notes'])): ?><p><?= nl2br(moderation_e($extra['notes'])) ?></p><?php endif; ?>
                                <?php endforeach; endif; ?>
                            </details>
                        </details>
                    </td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php if ($group['window']==='Season: N/A'): ?></details><?php endif; ?>
        <?php endforeach; ?>
        <?php if ($matchPlan!==null): ?>
            <?php if ($saveable): ?>
                <div class="research-rate-actions">
                    <div class="research-rate-checks"><label class="research-check"><input type="checkbox" name="confirm_apply" value="1" required> Verified rates &amp; Site groups</label><small class="research-secondary">Existing prices protected. Blank totals use pricing fallback.</small><p data-research-rate-summary role="status"><?= $initialSelected ?> price rows selected</p><p data-research-rate-error class="research-warn" role="alert" hidden></p></div>
                    <input type="hidden" name="form_complete" value="1">
                    <button type="submit" class="admin-button" data-research-rate-submit>Save selected rates</button>
                </div>
            <?php endif; ?>
            </form>
        <?php endif; ?>
        <?php if (!$saveable&&$rateCount&&!$pendingSeasons): ?><p class="research-secondary">No savable rates. Open the row status to review. <a href="/campsite-pricing.php?place_id=<?= $placeId ?>" target="_blank" rel="noopener">Rates &amp; Closures</a></p><?php endif; ?>
    </section>
    <?php if ($otherRows): ?>
        <details class="research-disclosure"><summary>Other extracted facts <span class="research-count"><?= count($otherRows) ?></span></summary>
            <div class="research-table-scroll"><table class="research-data-table"><thead><tr><th>Fact</th><th>Value</th><th>Evidence</th></tr></thead><tbody>
                <?php foreach ($otherRows as $row): ?>
                    <tr><th scope="row"><?= moderation_e($label($row['kind'])) ?><small><?= moderation_e($row['target']??'') ?></small></th>
                        <td>
                            <?php if (!empty($row['season_name'])||!empty($row['start'])||!empty($row['end'])): ?><div><?= moderation_e($row['season_name']??'') ?> <?= moderation_e($row['start']?:'N/A') ?> to <?= moderation_e($row['end']?:'N/A') ?></div><?php endif; ?>
                            <?php if ($row['maximum_nights']!==null): ?><div><?= (int)$row['maximum_nights'] ?> nights</div><?php endif; ?>
                            <?php if ($row['maximum_reservations']!==null): ?><div><?= (int)$row['maximum_reservations'] ?> reservations</div><?php endif; ?>
                            <?php if ($row['weekdays']): ?><div><?= moderation_e(implode(', ',array_map(static fn($d)=>['Mon','Tue','Wed','Thu','Fri','Sat','Sun'][$d-1],$row['weekdays']))) ?></div><?php endif; ?>
                            <?php if ($row['holiday_events']): ?><div><?= moderation_e(implode(', ',array_map(static fn($id)=>$events[$id]['name']??$id,$row['holiday_events']))) ?> · <?= moderation_e($label($row['holiday_block'])) ?></div><?php endif; ?>
                            <?php if ($row['effective_from']!==''||$row['effective_through']!==''): ?><div>Effective: <?= moderation_e($row['effective_from']?:'N/A') ?> to <?= moderation_e($row['effective_through']?:'N/A') ?></div><?php endif; ?>
                        </td>
                        <td><details><summary>Source</summary><p><?= moderation_e($row['source_label']) ?>: <?= nl2br(moderation_e($row['evidence'])) ?></p><?php if ($row['notes']!==''): ?><p><?= nl2br(moderation_e($row['notes'])) ?></p><?php endif; ?></details></td>
                    </tr>
                <?php endforeach; ?>
            </tbody></table></div>
        </details>
    <?php endif; ?>
    <details class="research-disclosure"><summary>Pricing details &amp; cost</summary>
        <p class="research-secondary">Cost: $<?= number_format((int)($saved['result']['estimated_microusd']??0)/1000000,6) ?> · <?= (int)($saved['result']['diagnostics']['rate_rows_rejected']??$saved['result']['diagnostics']['unrecognized']??0) ?> rejected rows · <?= count($draft) ?> extracted rows</p>
        <p class="research-secondary">Hookups: bright = yes, crossed out = no, ? = unreported, ± = mixed. N/A prices use the pricing fallback when applicable. Existing rates are protected. Verify Site assignments and operating dates before saving.</p>
    </details>
</section>
