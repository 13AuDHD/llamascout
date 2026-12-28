<?php
$display=static function($value,?array $field=null):string {
    if (is_array($value)) return implode(', ',array_map(static fn($v)=>(string)($field['options'][$v]??$v),$value));
    if (is_bool($value)) return $value?'Yes':'No';
    if ($value===null) return 'Not recorded';
    return (string)($field['options'][(string)$value]??$value);
};
$groupsBySection=[];
foreach ($focusPlan['place_answers']['rows']??[] as $key=>$answer) {
    $field=llama_report_question($key);
    $section=$field['approved_question_group']??$field['layout_group']??'place';
    $groupsBySection[$section][$key]=$answer;
}
?>
<style>
.universal-focus{display:grid;gap:16px}
.universal-focus h2,.universal-focus h3,.universal-focus p{margin:0}
.universal-focus .focus-top{display:flex;justify-content:space-between;align-items:start;gap:12px;flex-wrap:wrap}
.universal-focus .focus-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,260px),1fr));gap:12px}
.universal-focus .focus-card{border:1px solid var(--border);border-radius:12px;padding:14px;display:grid;gap:8px;background:var(--surface)}
.universal-focus .focus-count{font-size:1.6rem;font-weight:650;line-height:1.2}
.universal-focus .focus-sub{font-size:.86rem;color:var(--text-muted)}
.universal-focus .focus-row{border-bottom:1px solid var(--border);padding:10px 0;display:grid;gap:6px}
.universal-focus .focus-row:last-child{border-bottom:0}
.universal-focus .focus-line{display:flex;align-items:start;gap:10px}
.universal-focus .focus-line input[type=checkbox]{width:auto;flex:none;margin-top:3px}
.universal-focus .focus-value{margin-left:auto;text-align:right;overflow-wrap:anywhere;max-width:55%;font-weight:600}
.universal-focus details>summary{cursor:pointer;font-weight:600}
.universal-focus .focus-evidence{font-size:.82rem;color:var(--text-muted);padding-left:25px}
.universal-focus .focus-evidence p{margin:6px 0;overflow-wrap:anywhere}
.universal-focus .focus-sites{display:grid;grid-template-columns:repeat(auto-fill,minmax(80px,1fr));gap:8px;padding-top:10px}
.universal-focus .focus-sites label{display:flex;gap:5px;align-items:center}
.universal-focus .focus-sites input{width:auto}
.universal-focus .focus-review-options{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,220px),1fr));gap:10px;align-items:end}
.universal-focus .focus-actions{display:grid;gap:8px;border-top:1px solid var(--border);padding-top:16px}
.universal-focus .focus-actions .admin-button{justify-self:start}
@media(max-width:560px){.universal-focus .focus-grid{grid-template-columns:1fr}.universal-focus .focus-actions .admin-button{width:100%}}
</style>
<section class="admin-panel universal-focus">
    <div class="focus-top"><div><p class="focus-sub">Import review</p><h2><?= moderation_e($focusName?:'Choose a Place') ?></h2>
        <p class="focus-sub"><?= count($workspace['sources']) ?> saved sources<?= $focusPlan && $focusPlan['sources']['other']?' · '.$focusPlan['sources']['other'].' other Place records excluded':'' ?></p></div>
        <?php if ($focusDestination): ?><a class="admin-button is-secondary" href="/place.php?id=<?= (int)$focusDestination ?>">Open Place</a><?php endif; ?>
    </div>
    <?php if ($focusResult): ?><p class="admin-user-notice is-success">Saved <?= (int)$focusResult['place_answers'] ?> Place answers, <?= (int)$focusResult['sites'] ?> Sites and <?= (int)$focusResult['site_answers'] ?> Site answers. The database values were verified.</p><?php endif; ?>
    <?php if ($focusError!==''): ?><p class="admin-user-notice is-error"><?= moderation_e($focusError) ?></p><?php endif; ?>
    <details class="focus-card"><summary><?= count($workspace['sources']) ?> source<?= count($workspace['sources'])===1?'':'s' ?> collected</summary>
        <?php foreach ($workspace['sources'] as $id=>$saved): ?><div class="focus-row">
            <span><?= moderation_e($saved['label']) ?></span>
            <p class="focus-sub"><?= count($saved['rows']) ?> extracted records · <?= moderation_e($saved['kind']) ?></p>
            <div class="admin-user-form-actions">
                <a href="/universal-import.php?advanced=1&amp;source=<?= moderation_e($id) ?>">Source details</a>
                <form method="post" action="/universal-import.php"><input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>"><input type="hidden" name="source_id" value="<?= moderation_e($id) ?>"><button class="admin-button is-secondary" name="action" value="remove_source">Remove</button></form>
            </div>
        </div><?php endforeach; ?>
        <form method="post" action="/universal-import.php"><input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>"><button class="admin-button is-secondary" name="action" value="clear_workspace">Start a different import (clear sources)</button></form>
    </details>
    <details<?= !$focusPlan || $focusPlan['blockers']?' open':'' ?>><summary>Property and destination</summary>
        <form method="get" action="/universal-import.php" class="admin-form focus-review-options">
            <label>Campground<select name="focus_name" required>
                <?php if ($focusName!=='' && !in_array($focusName,array_column($focusNames,'name'),true)): ?><option value="<?= moderation_e($focusName) ?>"><?= moderation_e($focusName) ?></option><?php endif; ?>
                <?php foreach ($focusNames as $choice): ?><option value="<?= moderation_e($choice['name']) ?>"<?= strcasecmp($choice['name'],$focusName)===0?' selected':'' ?>><?= moderation_e($choice['name']) ?> (<?= count($choice['sources']) ?> sources)</option><?php endforeach; ?>
            </select></label>
            <label>Destination<select name="focus_destination"><option value="0">Create new Place</option>
                <?php foreach ($focusMatches as $match): if (!in_array($match['status'],['active','featured'],true)) continue; ?>
                    <option value="<?= (int)$match['id'] ?>"<?= (int)$focusDestination===(int)$match['id']?' selected':'' ?>><?= moderation_e($match['name'].' · '.($match['city']??'').' '.($match['state']??'')) ?></option>
                <?php endforeach; ?>
            </select></label>
            <label>Place type<select name="focus_type"><option value="">Choose type</option>
                <?php foreach (llama_place_report_place_types() as $id=>$label): ?><option value="<?= moderation_e($id) ?>"<?= $focusType===$id?' selected':'' ?>><?= moderation_e($label) ?></option><?php endforeach; ?>
            </select></label>
            <label>Source URL<input type="url" name="focus_url" value="<?= moderation_e($focusUrl) ?>" placeholder="https://"></label>
            <button class="admin-button is-secondary" type="submit">Refresh review</button>
        </form>
        <p class="focus-sub">The selected property controls which source records are combined. Use another source to fill missing answers.</p>
    </details>
    <?php if ($focusPlan): ?>
        <div class="focus-grid">
            <div class="focus-card"><span class="focus-sub">Place answers ready</span><span class="focus-count"><?= count($focusPlan['place_answers']['input']) ?></span></div>
            <div class="focus-card"><span class="focus-sub">New Sites ready</span><span class="focus-count"><?= count($focusPlan['new_sites']) ?></span></div>
            <div class="focus-card"><span class="focus-sub">Site answers ready</span><span class="focus-count"><?= array_sum(array_column($focusPlan['new_groups'],'ready'))+(int)($focusPlan['existing_bulk']['write_count']??0) ?></span></div>
        </div>
        <?php if ($focusPlan['creation']): $identity=$focusPlan['creation']['fields']['places']; ?>
            <div class="focus-card"><h3>New Place identity</h3><p><?= moderation_e(llama_place_report_place_types()[$focusType]??$focusType) ?> · <?= moderation_e(($identity['city']??'').' '.($identity['state']??'')) ?></p>
                <p class="focus-sub">Coordinates: <?= moderation_e($identity['latitude'].', '.$identity['longitude']) ?> · Verify before importing.</p>
                <?php if (!empty($identity['description'])): ?><p><strong>Reviewed description:</strong> <?= moderation_e($identity['description']) ?></p><?php endif; ?>
            </div>
        <?php elseif ($focusPlan['existing']): ?><div class="focus-card"><h3>Existing Place</h3><p><?= moderation_e($focusPlan['existing']['name']) ?> · <?= moderation_e(($focusPlan['existing']['city']??'').' '.($focusPlan['existing']['state']??'')) ?></p></div><?php endif; ?>
        <?php foreach ($focusPlan['blockers'] as $blocker): ?><p class="admin-user-notice is-error"><?= moderation_e($blocker) ?></p><?php endforeach; ?>
        <?php if (!$focusDestination && $focusPlan['matches']): ?><details open class="focus-card"><summary>Possible existing Places (<?= count($focusPlan['matches']) ?>)</summary>
            <?php foreach ($focusPlan['matches'] as $match): ?><p><a href="/place.php?id=<?= (int)$match['id'] ?>"><?= moderation_e($match['name']) ?></a> · <?= moderation_e($match['status']) ?></p><?php endforeach; ?>
        </details><?php endif; ?>
        <form method="post" action="/universal-import.php" class="universal-focus">
            <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
            <input type="hidden" name="focus_name" value="<?= moderation_e($focusName) ?>">
            <input type="hidden" name="focus_type" value="<?= moderation_e($focusType) ?>">
            <input type="hidden" name="focus_destination" value="<?= (int)$focusDestination ?>">
            <input type="hidden" name="focus_url" value="<?= moderation_e($focusUrl) ?>">
            <input type="hidden" name="focus_version" value="<?= moderation_e($focusPlan['version']) ?>">
            <h3>Place questionnaire</h3>
            <p class="focus-sub">Review the proposed answers below. Ready answers are selected; uncheck anything you do not want to save. Open evidence when needed.</p>
            <?php if (!$groupsBySection): ?><p>No Place facts extracted yet.</p><?php endif; ?>
            <?php foreach ($groupsBySection as $section=>$answers): ?><div class="focus-card">
                <h3><?= moderation_e(ucwords(str_replace('_',' ',$section))) ?></h3>
                <?php foreach ($answers as $key=>$row): $field=llama_report_question($key); ?>
                    <div class="focus-row"><label class="focus-line">
                        <?php if ($row['status']==='ready'): ?><input type="checkbox" name="focus_place_keys[]" value="<?= moderation_e($key) ?>" checked><?php endif; ?>
                        <span><?= moderation_e($row['label']) ?><?php if ($row['status']!=='ready'): ?><small class="focus-sub"> (<?= moderation_e(str_replace('_',' ',$row['status'])) ?>)</small><?php endif; ?></span>
                        <span class="focus-value"><?= moderation_e(implode(' / ',array_map(static fn($v)=>$display($v,$field),$row['values']))) ?></span>
                    </label>
                    <?php if (in_array($row['status'],['existing_conflict','agrees'],true)): ?><p class="focus-sub">Existing: <?= moderation_e($display($row['current'],$field)) ?></p><?php endif; ?>
                    <details class="focus-evidence"><summary>Evidence (<?= count($row['evidence']) ?>)</summary>
                        <?php foreach ($row['evidence'] as $e): ?><p><?= moderation_e($e['source']) ?>: <?= moderation_e(implode(' · ',$e['excerpts'])?:$e['raw']) ?></p><?php endforeach; ?>
                    </details></div>
                <?php endforeach; ?>
            </div><?php endforeach; ?>
            <h3>Sites</h3>
            <?php if ($focusPlan['new_sites']): ?><details class="focus-card"><summary><?= count($focusPlan['new_sites']) ?> individually identified new Sites (selected)</summary>
                <div class="focus-sites"><?php foreach ($focusPlan['new_sites'] as $code=>$site): ?><label><input type="checkbox" name="focus_site_codes[]" value="<?= moderation_e((string)$code) ?>" checked><?= moderation_e((string)$code) ?><?= !empty($site['coordinates'])?' · mapped pin':'' ?></label><?php endforeach; ?></div>
            </details><?php endif; ?>
            <?php if ($focusPlan['matched_sites']): ?><p class="focus-sub"><?= count($focusPlan['matched_sites']) ?> existing Sites matched; no duplicates will be created.</p><?php endif; ?>
            <?php foreach (['new_groups'=>'focus_new_groups','existing_bulk'=>'focus_existing_groups'] as $bucket=>$inputName):
                $siteAnswerGroups=$bucket==='new_groups'?$focusPlan['new_groups']:($focusPlan['existing_bulk']['groups']??[]);
                foreach ($siteAnswerGroups as $id=>$group): ?>
                <details class="focus-card"><summary><?= moderation_e($group['label']) ?>: <?= moderation_e(implode(' / ',array_map(static fn($v)=>$display($v,llama_report_question($group['key'])),$group['values']))) ?> · <?= (int)$group['ready'] ?> ready / <?= count($group['sites']) ?> Sites</summary>
                    <?php if ($group['ready']): ?><label><input type="checkbox" name="<?= $inputName ?>[]" value="<?= moderation_e($id) ?>" checked> Save all ready answers in this group</label><?php endif; ?>
                    <?php foreach ($group['sites'] as $site): ?><details class="focus-evidence"><summary>Site <?= moderation_e($site['code']) ?> · <?= moderation_e(str_replace('_',' ',$site['status'])) ?></summary>
                        <?php foreach ($site['evidence'] as $e): ?><p><?= moderation_e($e['source']) ?>: <?= moderation_e(implode(' · ',$e['excerpts'])?:$e['raw']) ?></p><?php endforeach; ?>
                    </details><?php endforeach; ?>
                </details>
            <?php endforeach; endforeach; ?>
            <?php if (!$focusPlan['new_sites'] && !$focusPlan['matched_sites']): ?><p class="focus-sub">No individually identified Sites yet. Add a campground map or inventory list; a total Site count does not establish individual identifiers.</p><?php endif; ?>
            <?php if ($focusPlan['site_held']): ?><details class="focus-card"><summary><?= count($focusPlan['site_held']) ?> Site identities need attention</summary>
                <?php foreach ($focusPlan['site_held'] as $hold): ?><p><?= moderation_e($hold['name'].': '.$hold['reason']) ?></p><?php endforeach; ?>
            </details><?php endif; ?>
            <div class="focus-actions">
                <?php if (!$focusDestination && $focusPlan['matches']): ?><label><input type="checkbox" name="focus_distinct" value="1" required> I checked all possible existing Places; this is a distinct property.</label><?php endif; ?>
                <label><input type="checkbox" name="focus_confirm" value="1" required> I verified the Place identity, the selected answers and Site identifiers against the sources.</label>
                <button class="admin-button" name="action" value="focus_publish"<?= $focusPlan['blockers']?' disabled':'' ?>><?= $focusDestination?'Save reviewed answers and Sites':'Import reviewed Place and Sites' ?></button>
                <p class="focus-sub">One database transaction. Existing answers and conflicts are preserved. Review Rates and Resources in Advanced tools after the Place and Sites are saved.</p>
            </div>
        </form>
    <?php endif; ?>
</section>
