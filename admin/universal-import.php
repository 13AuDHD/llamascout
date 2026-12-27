<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/bootstrap.php';
require_once dirname(__DIR__).'/app/universal-import-source.php';
require_once dirname(__DIR__).'/app/universal-import-review.php';
require_once dirname(__DIR__).'/app/universal-import-text.php';
require_once dirname(__DIR__).'/app/universal-import-visual.php';
require_once dirname(__DIR__).'/app/universal-import-workspace.php';
require_once dirname(__DIR__).'/app/universal-import-answers.php';
require_once dirname(__DIR__).'/app/universal-import-bulk.php';
require_once dirname(__DIR__).'/app/universal-import-place.php';
require_once dirname(__DIR__).'/app/universal-import-resource.php';
require_once dirname(__DIR__).'/app/universal-import-pricing.php';
require_once dirname(__DIR__).'/app/universal-import-focus.php';

$adminUser=moderation_require_admin();
$adminPageTitle='Universal Importer';
$adminPageEyebrow='Reference Data';
$adminActiveNav='universal-importer';
$error='';$notice='';$preview=null;$review=[];$url='';$pasted='';$mapParent='';$sitePlan=null;$answerPlan=null;$bulkPlan=null;$placePlan=null;$createdPlaceId=0;$resourcePlan=null;$createdResourceId=0;$pricingPlan=null;
$actor=(int)$adminUser['id'];
$workspace=llama_import_workspace_load($_SESSION['universal_import_workspace']??null,$actor);
$sourceId=(string)($_GET['source']??$_POST['source_id']??'');
$action=(string)($_POST['action']??'inspect');
$focusName=trim((string)($_POST['focus_name']??$_GET['focus_name']??$workspace['focus_name']??''));
$focusType=(string)($_POST['focus_type']??$_GET['focus_type']??'');
$focusDestination=filter_var($_POST['focus_destination']??$_GET['focus_destination']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
$focusUrl=trim((string)($_POST['focus_url']??$_GET['focus_url']??''));
$roadReview=null;$roadResult=null;
$focusPlan=null;$focusResult=null;$focusError='';$focusNames=[];$focusMatches=[];
$advanced=($_GET['advanced']??'')==='1' || in_array($action,['preview_pricing','publish_pricing','preview_resource','publish_resource','preview_place','publish_place','preview_bulk','publish_bulk','preview_answers','publish_answers','preview_sites','publish_sites','extract_saved_text'],true);
if (($_SERVER['REQUEST_METHOD']??'')==='POST') {
    try {
        if (!moderation_verify_csrf((string)($_POST['csrf_token']??''))) throw new InvalidArgumentException('Session expired. Reload and try again.');
        if (in_array($action,['road_discover','road_publish'],true)) {
            require_once dirname(__DIR__).'/app/universal-import-road.php';
            if ($action==='road_discover') {
                unset($_SESSION['universal_road_review']);
                $roadReview=llama_road_discovery((string)($_POST['road_search']??''),(string)($_POST['road_place_name']??''),
                    $_POST['road_latitude']??null,$_POST['road_longitude']??null);
                if (!llama_dispersed_road_ready(db())) throw new RuntimeException('Install the dispersed roads migration first.');
                $roadReview['conflicts']=llama_road_discovery_conflicts(db(),$roadReview);
                $roadReview['token']=bin2hex(random_bytes(16));
                $_SESSION['universal_road_review']=['actor'=>$actor,'expires'=>time()+1800,'plan'=>$roadReview];
            } else {
                $savedRoad=$_SESSION['universal_road_review']??[];
                if (($savedRoad['actor']??null)!==$actor || ($savedRoad['expires']??0)<time()
                    || !hash_equals((string)($savedRoad['plan']['token']??''),(string)($_POST['road_token']??'')))
                    throw new InvalidArgumentException('Road review expired. Search again.');
                $roadReview=$savedRoad['plan'];
                $roadResult=llama_road_discovery_publish(db(),$actor,$roadReview,(array)($_POST['road_sites']??[]),
                    ($_POST['road_confirm']??'')==='1',($_POST['road_distinct']??'')==='1',(string)($_POST['road_manual_sites']??'[]'));
                unset($_SESSION['universal_road_review']);
                $roadReview=null;
                $notice='Dispersed road Place created with '.$roadResult['sites'].' Sites; '.$roadResult['held'].' existing source points preserved.';
            }
        } elseif ($action==='focus_publish') {
            $focusResult=llama_import_focus_publish(db(),$workspace,$actor,$focusName,$focusType,(int)$focusDestination,$focusUrl,
                (string)($_POST['focus_version']??''),(array)($_POST['focus_place_keys']??[]),(array)($_POST['focus_site_codes']??[]),
                (array)($_POST['focus_new_groups']??[]),(array)($_POST['focus_existing_groups']??[]),
                ($_POST['focus_confirm']??'')==='1',($_POST['focus_distinct']??'')==='1');
            $focusDestination=$focusResult['place_id'];
            $notice=($focusResult['created']?'Place created. ':'Place updated. ').$focusResult['place_answers'].' Place answers, '.$focusResult['sites'].' new Sites and '.$focusResult['site_answers'].' Site answers saved.';
            if (!empty($focusResult['osm_boundary'])) $notice.=' '.llama_osm_boundary_message($focusResult['osm_boundary']);
            $workspace['focus_name']=$focusName;$_SESSION['universal_import_workspace']=$workspace;
        } elseif ($action==='remove_source' || $action==='clear_workspace') {
            if ($action==='clear_workspace') $workspace=['actor'=>$actor,'sources'=>[]];
            else unset($workspace['sources'][$sourceId]);
            $_SESSION['universal_import_workspace']=$workspace;
            header('Location: /universal-import.php',true,303);exit;
        }
        if (in_array($action,['road_discover','road_publish'],true)) {
            // This reviewed source has its own bounded publication path.
        } elseif (in_array($action,['preview_pricing','publish_pricing'],true)) {
            $placeId=filter_var($_POST['pricing_place']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if (!$placeId) throw new InvalidArgumentException('Choose the destination Place.');
            $database=db();
            if ($action==='publish_pricing') {
                llama_import_rate_publish($database,$workspace,$actor,$placeId,(string)($_POST['pricing_rate']??''),
                    trim((string)($_POST['pricing_url']??'')),(string)($_POST['pricing_version']??''),($_POST['pricing_confirm']??'')==='1');
                $notice='Reviewed pricing information saved in Campsite Pricing.';
            }
            $pricingPlan=llama_import_rate_preview($database,$workspace,$placeId);
        } elseif (in_array($action,['preview_resource','publish_resource'],true)) {
            $ref=(string)($_POST['new_resource_ref']??'');
            $parentId=filter_var($_POST['new_resource_parent']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
            $type=(string)($_POST['new_resource_type']??'');
            $services=$_POST['new_resource_services']??null;
            $officialUrl=(string)($_POST['new_resource_url']??'');
            if ($parentId===false || !is_array($services)) throw new InvalidArgumentException('Select the destination and documented services.');
            $database=db();
            if ($action==='publish_resource') {
                $result=llama_import_resource_create($database,$workspace,$actor,$ref,$parentId,$type,$services,$officialUrl,
                    (string)($_POST['new_resource_signature']??''),($_POST['new_resource_confirm']??'')==='1',($_POST['new_resource_distinct']??'')==='1');
                $createdResourceId=$result['resource_id'];
                $notice=$result['created']?'Reviewed Resource created.':'Source already linked; existing Resource preserved.';
            }
            $resourcePlan=llama_import_resource_preview($database,$workspace,$ref,$parentId,$type,$services,$officialUrl);
        } elseif (in_array($action,['preview_place','publish_place'],true)) {
            $ref=(string)($_POST['new_place_ref']??'');
            $type=(string)($_POST['new_place_type']??'');
            $officialUrl=(string)($_POST['new_place_url']??'');
            $database=db();
            if ($action==='publish_place') {
                $result=llama_import_place_create($database,$workspace,$actor,$ref,$type,$officialUrl,
                    (string)($_POST['new_place_signature']??''),($_POST['new_place_confirm']??'')==='1',
                    ($_POST['new_place_distinct']??'')==='1');
                $createdPlaceId=$result['place_id'];
                $notice=$result['created']?'Reviewed Place created. Continue with its Site inventory and approved answers.':'Source already linked. No duplicate Place created.';
            }
            if ($action==='publish_place' && !empty($result['osm_boundary'])) $notice.=' '.llama_osm_boundary_message($result['osm_boundary']);
            $placePlan=llama_import_place_preview($database,$workspace,$ref,$type,$officialUrl);
        } elseif (in_array($action,['preview_bulk','publish_bulk'],true)) {
            $placeId=filter_var($_POST['bulk_place']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if (!$placeId) throw new InvalidArgumentException('Select the destination Place.');
            $database=db();
            if ($action==='publish_bulk') {
                if (($_POST['bulk_confirm']??'')!=='1' || !is_array($_POST['bulk_groups']??null)) throw new InvalidArgumentException('Confirm selected answer groups.');
                $result=llama_import_bulk_publish($database,$workspace,$actor,$placeId,$_POST['bulk_groups'],(string)($_POST['bulk_version']??''));
                $notice=$result['answers'].' reviewed answers saved across '.$result['sites'].' Sites. Existing answers preserved.';
            }
            $bulkPlan=llama_import_bulk_preview($database,$workspace,$placeId);
        } elseif (in_array($action,['preview_answers','publish_answers'],true)) {
            $placeId=filter_var($_POST['answer_place']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $siteId=filter_var($_POST['answer_site']??'0',FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
            $refs=$_POST['answer_refs']??null;
            if (!$placeId || $siteId===false || !is_array($refs)) throw new InvalidArgumentException('Select the destination and matching source records.');
            $database=db();
            if ($action==='publish_answers') {
                if (($_POST['answer_confirm']??'')!=='1' || !is_array($_POST['answer_keys']??null)) throw new InvalidArgumentException('Confirm the selected answers.');
                $n=llama_import_answer_publish($database,$workspace,$actor,$placeId,$siteId,$refs,$_POST['answer_keys'],(string)($_POST['answer_version']??''));
                $notice=$n.' reviewed answers saved. Existing answers were preserved.';
            }
            $answerPlan=llama_import_answer_preview($database,$workspace,$placeId,$siteId,$refs);
        } elseif (in_array($action,['preview_sites','publish_sites','extract_saved_text'],true)) {
            $preview=$workspace['sources'][$sourceId]??null;
            if (!$preview) throw new InvalidArgumentException('Select a saved source.');
            $database=db();
            if ($action==='extract_saved_text') {
                if (($_POST['ai_confirm']??'')!=='1') throw new InvalidArgumentException('Confirm one paid extraction pass.');
                if ($preview['text']==='') throw new InvalidArgumentException('This source has no saved text to extract.');
                $ai=llama_import_text_ai($database,$preview['text'],$focusName);
                // Replace the previous AI text candidates rather than appending
                // repeated paid passes of the same source.
                $prior=array_values(array_filter($preview['rows'],static fn($row)=>!str_starts_with($row['location']??'','AI text record ')));
                $all=array_merge($prior,$ai['rows']);
                $preview['rows']=array_slice($all,0,LLAMA_IMPORT_ROW_LIMIT);
                $preview['warnings']=array_merge($preview['warnings'],$ai['warnings'],
                    ['Estimated latest AI charge: USD '.number_format($ai['estimated_microusd']/1000000,4).'.']);
                if (count($all)>LLAMA_IMPORT_ROW_LIMIT) $preview['warnings'][]='Combined candidate limit reached.';
                $saved=llama_import_workspace_add($workspace,$preview);
                $workspace=$saved['workspace'];$_SESSION['universal_import_workspace']=$workspace;
                $notice='Saved source text processed without downloading it again.';
            } else {
                $placeId=filter_var($_POST['destination_place']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                $indexes=$_POST['site_indexes']??null;
                if (!$placeId || !is_array($indexes)) throw new InvalidArgumentException('Select the destination Place and Sites.');
                $sitePlan=llama_import_workspace_site_plan($database,$preview,$placeId,$indexes,(string)($_POST['inventory_url']??''));
                if ($action==='publish_sites') {
                    if (($_POST['inventory_confirm']??'')!=='1' || !is_string($_POST['inventory_signature']??null)
                        || !hash_equals($sitePlan['plan']['signature'],$_POST['inventory_signature'])) {
                        throw new InvalidArgumentException('Confirm the current inventory preview. Existing Sites may have changed.');
                    }
                    $result=llama_site_inventory_import($database,$placeId,$actor,'','',$sitePlan['url'],
                        $sitePlan['plan']['signature'],true,$sitePlan['codes']);
                    $notice=$result['added'].' Sites created; '.$result['held'].' possible existing Sites preserved. No other answers were published.';
                    $sitePlan=null;
                }
            }
            if ($advanced) $review=llama_import_review_preview($database,$preview);
        } elseif ($action==='inspect') {
        if (count($workspace['sources'])>=LLAMA_IMPORT_WORKSPACE_SOURCES) throw new InvalidArgumentException('Workspace holds five sources. Remove one before inspecting another.');
        $url=trim((string)($_POST['source_url']??''));
        $pasted=(string)($_POST['source_text']??'');
        $mapParent=llama_import_source_text((string)($_POST['map_parent']??''),200);
        $file=$_FILES['source_file']??null;
        $hasFile=is_array($file) && ($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE;
        if ((int)($url!=='')+(int)(trim($pasted)!=='')+(int)$hasFile!==1) throw new InvalidArgumentException('Choose exactly one source: URL, file or pasted text.');
        if ($hasFile) {
            if (($file['error']??null)!==UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']??'') || (int)($file['size']??0)>LLAMA_IMPORT_SOURCE_BYTES) {
                throw new InvalidArgumentException('Upload a readable file up to 5 MB.');
            }
            $body=file_get_contents($file['tmp_name'],false,null,0,LLAMA_IMPORT_SOURCE_BYTES+1);
            if ($body===false) throw new InvalidArgumentException('Could not read the uploaded file.');
            $preview=llama_import_source_inspect($body,basename((string)$file['name']),'',($_POST['pdf_map']??'')==='1');
        } elseif ($url!=='') {
            $source=llama_import_source_fetch($url);
            $preview=llama_import_source_inspect($source['body'],$source['label'],$source['mime'],($_POST['pdf_map']??'')==='1');
        } else {
            $preview=llama_import_source_inspect($pasted,'Pasted text');
        }
        $database=db();
        if (isset($preview['image_info'])) {
            if (($_POST['ai_extract']??'')==='1') {
                try {
                    $visual=llama_import_visual_ai($database,$preview['visual_body']??$body??$source['body'],$mapParent?:$focusName,$preview['image_info']&&$preview['kind']==='PDF map'?$preview['text']:'');
                    $preview['rows']=$visual['rows'];
                    $preview['warnings']=array_merge($preview['warnings'],$visual['warnings']);
                    $preview['visual_summary']=$visual['visual_summary'];
                    $preview['visual_notes']=$visual['visual_notes'];
                    $preview['warnings'][]='Estimated AI charge: USD '.number_format($visual['estimated_microusd']/1000000,4).'.';
                } catch (Throwable $e) {
                    $preview['warnings'][]=$e instanceof RuntimeException || $e instanceof InvalidArgumentException
                        ? $e->getMessage() : 'Visual extraction unavailable; image metadata retained.';
                }
            } else {
                $preview['warnings'][]='Image recognized. Enable optional AI extraction to read map symbols and labels. No paid request was made.';
            }
        } elseif ($preview['text']!=='') {
            $extracted=llama_import_text_labelled($preview['text']);
            if (($_POST['ai_extract']??'')==='1') {
                try {
                    $ai=llama_import_text_ai($database,$preview['text'],$mapParent?:$focusName);
                    if ($extracted['rows'] && $ai['rows']) $preview['warnings'][]='Free and AI text candidates may overlap. Review before importing.';
                    $extracted['rows']=array_merge($extracted['rows'],$ai['rows']);
                    $extracted['warnings']=array_merge($extracted['warnings'],$ai['warnings']);
                    $preview['warnings'][]='Estimated AI charge: USD '.number_format($ai['estimated_microusd']/1000000,4).'.';
                } catch (Throwable $e) {
                    $preview['warnings'][]=$e instanceof RuntimeException || $e instanceof InvalidArgumentException
                        ? $e->getMessage() : 'AI extraction unavailable; free preview retained.';
                }
            }
            if ($preview['rows'] && $extracted['rows']) $preview['warnings'][]='Structured and text candidates may overlap; reconcile them before publication.';
            $all=array_merge($preview['rows'],$extracted['rows']);
            if (count($all)>LLAMA_IMPORT_ROW_LIMIT) $preview['warnings'][]='Combined record limit reached.';
            $preview['rows']=array_slice($all,0,LLAMA_IMPORT_ROW_LIMIT);
            $preview['warnings']=array_merge($preview['warnings'],$extracted['warnings']);
        } elseif (($_POST['ai_extract']??'')==='1') {
            $preview['warnings'][]='No extracted text to send to AI. No AI request made.';
        }
        unset($preview['visual_body']); // Never retain rasterized PDF bytes in the workspace/session.
        if ($advanced) $review=llama_import_review_preview($database,$preview);
        $saved=llama_import_workspace_add($workspace,$preview);
        $workspace=$saved['workspace'];$sourceId=$saved['id'];
        if ($mapParent!=='') {$focusName=$mapParent;$workspace['focus_name']=$mapParent;}
        $_SESSION['universal_import_workspace']=$workspace;
        } else throw new InvalidArgumentException('Unknown importer action.');
    } catch (InvalidArgumentException|RuntimeException $e) {
        $error=$e->getMessage();
    } catch (Throwable $e) {
        $error='Source inspection failed. Check server support or try a smaller source.';
        if (function_exists('llama_log_caught_exception')) llama_log_caught_exception($e,'admin.universal_import.inspect');
    }
}
if ($advanced && !$preview && isset($workspace['sources'][$sourceId])) {
    $preview=$workspace['sources'][$sourceId];
    try {$review=llama_import_review_preview(db(),$preview);}
    catch (Throwable $e) {$error='Source saved, but inventory matching was unavailable.';}
}
// Default to the strongest shared identity; a user may select another.
if ($workspace['sources']) {
    try {
        $focusNames=llama_import_focus_names($workspace);
        if ($focusName==='' && $focusNames) $focusName=$focusNames[0]['name'];
        if ($focusName!=='') {
            $focusSources=llama_import_focus_sources($workspace,$focusName);
            $focusMatches=llama_import_focus_destinations(db(),$focusName);
            $active=array_values(array_filter($focusMatches,static fn($p)=>in_array($p['status'],['active','featured'],true)));
            if ($focusDestination===false) $focusDestination=count($active)===1?(int)$active[0]['id']:0;
            if ($focusType==='') $focusType=llama_import_focus_type($focusSources['places'],$focusName);
            if ($focusUrl==='') {
                foreach ($focusSources['places'] as $s) if ($s['candidate']['coordinates'] && str_starts_with($s['label'],'https://')) {$focusUrl=$s['label'];break;}
                if ($focusUrl==='') foreach ($workspace['sources'] as $saved) if (str_starts_with($saved['label'],'https://')) {$focusUrl=$saved['label'];break;}
            }
            $focusPlan=llama_import_focus_preview(db(),$workspace,$focusName,$focusType,(int)$focusDestination,$focusUrl);
            $focusType=$focusPlan['type'];
            $workspace['focus_name']=$focusName;$_SESSION['universal_import_workspace']=$workspace;
        }
    } catch (Throwable $e) {
        $focusError=$e instanceof InvalidArgumentException || $e instanceof RuntimeException?$e->getMessage():'Consolidated review unavailable. Open source details for individual review.';
        if (function_exists('llama_log_caught_exception')) llama_log_caught_exception($e,'admin.universal_import.focus');
    }
}
$workspaceIdentityGroups=$advanced?llama_import_workspace_groups($workspace):[];
$siteRows=$advanced && $preview?llama_import_workspace_site_rows($preview):[];
$sourceSaved=$preview && isset($workspace['sources'][$sourceId]);
require __DIR__.'/_header.php';
?>
<section class="admin-panel">
    <header class="admin-panel-header"><div><h2><?= $workspace['sources']?'Add another source':'Start an import' ?></h2><p>One campground, multiple sources. Add a website, document or campground map.</p></div></header>
    <?php if ($error!==''): ?><p class="admin-user-notice is-error" role="alert"><?= moderation_e($error) ?></p><?php endif; ?>
    <?php if ($notice!==''): ?><p class="admin-user-notice is-success" role="status"><?= moderation_e($notice) ?></p><?php endif; ?>
    <details<?= !$workspace['sources']?' open':'' ?>><summary><?= $workspace['sources']?'Add website, file or text':'Choose your source' ?></summary>
    <form method="post" enctype="multipart/form-data" class="admin-form" action="/universal-import.php">
        <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
        <label>Website or dataset URL <input name="source_url" type="url" maxlength="2048" value="<?= moderation_e($url) ?>" placeholder="https://"></label>
        <label>Or upload a file <input name="source_file" type="file" accept=".pdf,.csv,.json,.geojson,.kml,.html,.htm,.txt,.png,.jpg,.jpeg,.webp"></label>
        <label>Or paste source text <textarea name="source_text" rows="5" maxlength="<?= LLAMA_IMPORT_TEXT_LIMIT ?>"><?= moderation_e(mb_strcut($pasted,0,LLAMA_IMPORT_TEXT_LIMIT,'UTF-8')) ?></textarea></label>
        <label>Campground name (recommended) <input name="map_parent" maxlength="200" value="<?= moderation_e($mapParent?:$focusName) ?>" placeholder="Which Place are you importing?"></label>
        <label><input type="checkbox" name="pdf_map" value="1"> This PDF is a campground map (read its first page visually)</label>
        <label><input type="checkbox" name="ai_extract" value="1" checked> Interpret this source into questionnaire answers using AI</label>
        <small>One request only; uses the existing Research Scout budget and reserves $0.27 before sending (not the estimated actual charge). Up to 30 KB of text or one map image per AI pass. Only send public or authorized source material.</small>
        <button class="admin-button" type="submit">Extract and review</button>
    </form></details>
    <p>Source inspection is read-only. Maximum 5 MB, 100 structured records, 30 PDF pages or 250 visual Site candidates plus 50 features. Free unless AI extraction is selected. Publication requires a separate review and confirmation.</p>
    <div class="admin-user-form-actions">
        <a class="admin-button is-secondary" href="/ridb-import.php">RIDB</a>
        <a class="admin-button is-secondary" href="/nps-place-import.php">NPS</a>
        <a class="admin-button is-secondary" href="/public-lands-import.php">USFS / BLM</a>
    </div>
</section>
<?php require __DIR__.'/partials/universal-import-road.php'; ?>
<?php if ($workspace['sources']): require __DIR__.'/partials/universal-import-focus.php'; endif; ?>
<?php if (!$advanced): ?>
<section class="admin-panel"><a class="admin-button is-secondary" href="/universal-import.php?advanced=1<?= $sourceId!==''?'&amp;source='.moderation_e($sourceId):'' ?>">Advanced tools: pricing, Resources and raw source details</a></section>
<?php else: ?>
<details class="admin-panel" open>
<summary>Advanced tools and source details</summary>
<p><a href="/universal-import.php">Return to the simplified review</a></p>
<section class="admin-panel">
    <header class="admin-panel-header"><h2>Saved sources (<?= count($workspace['sources']) ?>/<?= LLAMA_IMPORT_WORKSPACE_SOURCES ?>)</h2></header>
    <p>Sources are retained in your Admin session. Add several sources for one property and compare their candidate answers. No new extraction charge when opening a saved source.</p>
    <?php foreach ($workspace['sources'] as $id=>$saved): ?>
        <form method="post" action="/universal-import.php" class="admin-user-form-actions">
            <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
            <input type="hidden" name="source_id" value="<?= moderation_e($id) ?>">
            <a href="/universal-import.php?advanced=1&amp;source=<?= moderation_e($id) ?>"><?= moderation_e($saved['label']) ?></a>
            <span><?= count($saved['rows']) ?> candidates</span>
            <button class="admin-button is-secondary" name="action" value="remove_source">Remove</button>
        </form>
    <?php endforeach; ?>
    <?php if ($workspace['sources']): ?>
        <form method="post" action="/universal-import.php">
            <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
            <button class="admin-button is-secondary" name="action" value="clear_workspace">Clear saved sources</button>
        </form>
    <?php endif; ?>
    <?php if ($workspaceIdentityGroups): ?>
        <h3>Possible shared identities across sources (<?= count($workspaceIdentityGroups) ?>)</h3>
        <p>Compare the evidence; identical names are not proof of identity. No records or answers are merged automatically.</p>
        <?php foreach ($workspaceIdentityGroups as $group): ?><details>
            <summary><?= moderation_e($group['name']) ?><?= $group['parent']!==''?' · '.moderation_e($group['parent']):'' ?> · <?= count($group['facts']) ?> answers · <?= (int)$group['conflicts'] ?> conflicting</summary>
            <dl><?php foreach ($group['facts'] as $fact): ?>
                <dt><?= moderation_e($fact['label']) ?><?= count($fact['values'])>1?' (Conflict)':'' ?></dt>
                <?php foreach ($fact['values'] as $value): ?>
                    <dd><?= moderation_e(is_bool($value['value'])?($value['value']?'Yes':'No'):(is_scalar($value['value'])?(string)$value['value']:json_encode($value['value']))) ?>
                    <small><?php foreach (array_keys($value['sources']) as $sid): ?>
                        <a href="/universal-import.php?advanced=1&amp;source=<?= moderation_e($sid) ?>"><?= moderation_e($workspace['sources'][$sid]['label']) ?></a>
                    <?php endforeach; ?></small></dd>
                <?php endforeach; ?>
            <?php endforeach; ?></dl>
        </details><?php endforeach; ?>
    <?php endif; ?>
</section>
<?php if ($workspace['sources']): ?>
<section class="admin-panel">
    <header class="admin-panel-header"><h2>Review and apply answers</h2></header>
    <?php require __DIR__.'/partials/universal-import-resource.php'; ?>
    <?php require __DIR__.'/partials/universal-import-pricing.php'; ?>
    <details class="admin-panel"<?= $placePlan?' open':'' ?>>
        <summary>Create new Place</summary>
        <?php if ($createdPlaceId): ?>
            <p><a href="/place.php?id=<?= (int)$createdPlaceId ?>">Open Place #<?= (int)$createdPlaceId ?></a> · Use this ID for Site and answer imports.</p>
        <?php endif; ?>
        <?php if ($placePlan): ?>
            <p><strong><?= moderation_e($placePlan['name']) ?></strong> · <?= moderation_e(llama_place_report_place_types()[$placePlan['placeType']]) ?></p>
            <p>Coordinates: <?= moderation_e(implode(', ',$placePlan['candidate']['coordinates'])) ?></p>
            <p>City: <?= moderation_e($placePlan['fields']['places']['city']??'Not recorded') ?> · State: <?= moderation_e($placePlan['fields']['places']['state']??'Not recorded') ?></p>
            <p>Source: <?= moderation_e($placePlan['source']['source_url']) ?> · <?= moderation_e($placePlan['original']['row']['location']) ?></p>
            <?php if ($placePlan['linked']): ?>
                <p>Already linked to <a href="/place.php?id=<?= (int)$placePlan['linked']['id'] ?>"><?= moderation_e($placePlan['linked']['name']) ?></a>. Existing status: <?= moderation_e($placePlan['linked']['status']) ?>.</p>
            <?php else: ?>
                <?php foreach ($placePlan['blockers'] as $blocker): ?><p role="alert"><?= moderation_e($blocker) ?></p><?php endforeach; ?>
                <?php if ($placePlan['candidates']): ?>
                    <h3>Possible existing Places</h3>
                    <ul><?php foreach ($placePlan['candidates'] as $candidate): ?>
                        <li><a href="/place.php?id=<?= (int)$candidate['id'] ?>"><?= moderation_e($candidate['name']) ?></a>
                            · <?= moderation_e((string)$candidate['status']) ?> · <?= moderation_e((string)$candidate['state']) ?>
                            · <?= moderation_e((string)$candidate['latitude'].', '.(string)$candidate['longitude']) ?></li>
                    <?php endforeach; ?></ul>
                <?php else: ?><p>No matches found by the bounded name and proximity check. Verify identity before creating.</p><?php endif; ?>
                <?php if (!$placePlan['blockers']): ?>
                    <form method="post" action="/universal-import.php" class="admin-form">
                        <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                        <input type="hidden" name="new_place_ref" value="<?= moderation_e($placePlan['ref']) ?>">
                        <input type="hidden" name="new_place_type" value="<?= moderation_e($placePlan['placeType']) ?>">
                        <input type="hidden" name="new_place_url" value="<?= moderation_e($placePlan['source']['source_url']) ?>">
                        <input type="hidden" name="new_place_signature" value="<?= moderation_e($placePlan['signature']) ?>">
                        <?php if ($placePlan['candidates']): ?><label><input type="checkbox" name="new_place_distinct" value="1" required> I checked every possible match; this is a distinct Place.</label><?php endif; ?>
                        <label><input type="checkbox" name="new_place_confirm" value="1" required> I verified the name, Place type, coordinates, listed city/state and source. Create an active Place.</label>
                        <button class="admin-button" name="action" value="publish_place">Create reviewed Place</button>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
            <a href="/universal-import.php">Choose another source record</a>
        <?php else: ?>
            <form method="post" action="/universal-import.php" class="admin-form">
                <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                <label>Source Place record
                    <select name="new_place_ref" required>
                        <option value="">Choose a record</option>
                        <?php foreach ($workspace['sources'] as $id=>$saved): ?>
                            <?php foreach ($saved['rows'] as $i=>$row): if (($row['kind']??'')!=='place') continue; ?>
                                <option value="<?= moderation_e($id.':'.$i) ?>"><?= moderation_e($row['name'].' · '.$saved['label']) ?></option>
                            <?php endforeach; ?>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Verified Place type <select name="new_place_type" required><option value="">Choose type</option>
                    <?php foreach (llama_place_report_place_types() as $id=>$label): ?><option value="<?= moderation_e($id) ?>"><?= moderation_e($label) ?></option><?php endforeach; ?>
                </select></label>
                <label>Source website or document URL <input name="new_place_url" type="url" maxlength="1000" required></label>
                <p>A source record must contain a complete coordinate pair. Other facts and Site records are reviewed separately; no Sites or prices are fabricated from totals.</p>
                <button class="admin-button" name="action" value="preview_place">Review new Place</button>
            </form>
        <?php endif; ?>
    </details>
    <details class="admin-panel"<?= $bulkPlan?' open':'' ?>>
        <summary>Bulk Site answers</summary>
        <?php if ($bulkPlan): ?>
            <p>Destination: <?= moderation_e($bulkPlan['place']['name']) ?> · <?= (int)$bulkPlan['write_count'] ?> missing applicable answers</p>
            <p>Each group applies only to the individually identified Sites with ready answers. Existing, conflicting and inapplicable answers stay unchanged. Select required parent answers together with their dependent answers.</p>
            <form method="post" action="/universal-import.php" class="admin-form">
                <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                <input type="hidden" name="bulk_place" value="<?= (int)$bulkPlan['place']['id'] ?>">
                <input type="hidden" name="bulk_version" value="<?= moderation_e($bulkPlan['version']) ?>">
                <?php foreach ($bulkPlan['groups'] as $gid=>$group): ?>
                    <details>
                        <summary><?= moderation_e($group['label']) ?>: <?= moderation_e(implode(' / ',array_map(static fn($v)=>is_bool($v)?($v?'Yes':'No'):(is_scalar($v)?(string)$v:json_encode($v)),$group['values']))) ?> · <?= (int)$group['ready'] ?> ready / <?= count($group['sites']) ?> Sites</summary>
                        <?php if ($group['ready']): ?><label><input type="checkbox" name="bulk_groups[]" value="<?= moderation_e($gid) ?>"> Approve all <?= (int)$group['ready'] ?> ready Site answers in this group</label><?php endif; ?>
                        <?php foreach ($group['sites'] as $id=>$site): ?>
                            <details><summary>Site <?= moderation_e($site['code']) ?> · <?= moderation_e(str_replace('_',' ',$site['status'])) ?></summary>
                                <?php if (in_array($site['status'],['agrees','existing_conflict'],true)): ?><p>Existing: <?= moderation_e(is_bool($site['current'])?($site['current']?'Yes':'No'):(is_scalar($site['current'])?(string)$site['current']:json_encode($site['current']))) ?></p><?php endif; ?>
                                <?php foreach ($site['evidence'] as $e): ?><p><?= moderation_e($e['source'].' · '.$e['record'].' · '.$e['column'].': '.$e['raw']) ?></p>
                                    <?php foreach ($e['excerpts'] as $quote): ?><p><?= moderation_e($quote) ?></p><?php endforeach; ?>
                                    <?php if ($e['visual']): ?><p>Unverified map evidence: <?= moderation_e($e['visual']) ?></p><?php endif; ?>
                                <?php endforeach; ?>
                            </details>
                        <?php endforeach; ?>
                    </details>
                <?php endforeach; ?>
                <?php if ($bulkPlan['held']): ?><details><summary><?= count($bulkPlan['held']) ?> held source/identity observations</summary><ul>
                    <?php foreach ($bulkPlan['held'] as $hold): ?><li><?= moderation_e($hold['label'].': '.$hold['reason']) ?></li><?php endforeach; ?>
                </ul></details><?php endif; ?>
                <?php if ($bulkPlan['write_count']): ?>
                    <label><input type="checkbox" name="bulk_confirm" value="1" required> I verified every selected group against its original sources and Site identifiers.</label>
                    <button class="admin-button" name="action" value="publish_bulk">Save selected Site answer groups</button>
                <?php endif; ?>
                <a href="/universal-import.php">Choose another Place</a>
            </form>
        <?php else: ?>
            <form method="post" action="/universal-import.php" class="admin-form">
                <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                <label>Existing destination Place ID <input type="number" name="bulk_place" min="1" required inputmode="numeric" value="<?= (int)$focusDestination?:'' ?>"></label>
                <p>Compare all saved sources with explicit Parent Place names and exact individual Site identifiers. Up to 500 approved answers per save. Unidentified or ambiguous records need individual review.</p>
                <button class="admin-button" name="action" value="preview_bulk">Review bulk Site answers</button>
            </form>
        <?php endif; ?>
    </details>
    <?php if ($answerPlan): ?>
        <p>Destination: <a href="/place.php?id=<?= (int)$answerPlan['place']['id'] ?>"><?= moderation_e($answerPlan['place']['name']) ?></a>
            <?php if ($answerPlan['site']): ?> · Site <?= moderation_e($answerPlan['site']['site_code']?:$answerPlan['site']['site_name']) ?> (ID <?= (int)$answerPlan['site']['id'] ?>)<?php endif; ?></p>
        <form method="post" action="/universal-import.php" class="admin-form">
            <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
            <input type="hidden" name="answer_place" value="<?= (int)$answerPlan['place']['id'] ?>">
            <input type="hidden" name="answer_site" value="<?= (int)($answerPlan['site']['id']??0) ?>">
            <input type="hidden" name="answer_version" value="<?= moderation_e($answerPlan['version']) ?>">
            <?php foreach ($answerPlan['refs'] as $ref): ?><input type="hidden" name="answer_refs[]" value="<?= moderation_e($ref) ?>"><?php endforeach; ?>
            <p><?= count($answerPlan['input']) ?> missing, applicable answers available. Select only verified facts; conflicts and existing values cannot be overwritten here.</p>
            <?php foreach ($answerPlan['rows'] as $key=>$row): ?>
                <details class="admin-panel"<?= $row['status']==='ready'?' open':'' ?>>
                    <summary><?= moderation_e($row['label']) ?> · <?= moderation_e(match($row['status']){
                        'ready'=>'Ready for review','agrees'=>'Already agrees','existing_conflict'=>'Existing answer differs',
                        'source_conflict'=>'Source conflict or invalid evidence','inapplicable'=>'Not applicable',default=>'Held'}) ?></summary>
                    <?php foreach ($row['values'] as $value): ?><p>Source answer: <?= moderation_e(is_bool($value)?($value?'Yes':'No'):(is_scalar($value)?(string)$value:json_encode($value))) ?></p><?php endforeach; ?>
                    <?php if (in_array($row['status'],['agrees','existing_conflict'],true)): $value=$row['current']; ?><p>Existing: <?= moderation_e(is_bool($value)?($value?'Yes':'No'):(is_scalar($value)?(string)$value:json_encode($value))) ?></p><?php endif; ?>
                    <?php foreach ($row['evidence'] as $e): ?>
                        <p><strong><?= moderation_e($e['source']) ?></strong> · <?= moderation_e($e['record']) ?><br><?= moderation_e($e['column'].': '.$e['raw']) ?></p>
                        <?php foreach ($e['excerpts'] as $quote): ?><p><?= moderation_e($quote) ?></p><?php endforeach; ?>
                        <?php if ($e['visual']): ?><p>Unverified map evidence: <?= moderation_e($e['visual']) ?></p><?php endif; ?>
                    <?php endforeach; ?>
                    <?php if ($row['status']==='ready'): ?><label><input type="checkbox" name="answer_keys[]" value="<?= moderation_e($key) ?>"> Approve this answer</label><?php endif; ?>
                </details>
            <?php endforeach; ?>
            <?php if ($answerPlan['input']): ?>
                <label><input type="checkbox" name="answer_confirm" value="1" required> I verified the source identity, scope and selected facts against the original material.</label>
                <button class="admin-button" name="action" value="publish_answers">Save approved answers</button>
            <?php endif; ?>
            <a href="/universal-import.php">Choose another target or source selection</a>
        </form>
    <?php else: ?>
        <form method="post" action="/universal-import.php" class="admin-form">
            <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
            <label>Existing Place ID <input type="number" name="answer_place" min="1" required inputmode="numeric" value="<?= (int)$focusDestination?:'' ?>"></label>
            <label>Existing Site ID (0 for Place answers) <input type="number" name="answer_site" min="0" value="0" required inputmode="numeric"></label>
            <p>Choose up to 20 saved records about that exact target. Check all relevant sources so disagreements are visible before approval.</p>
            <?php foreach ($workspace['sources'] as $id=>$saved): ?>
                <details><summary><?= moderation_e($saved['label']) ?></summary>
                    <?php foreach ($saved['rows'] as $i=>$row): if (!in_array($row['kind'],['place','site'],true)) continue; ?>
                        <label><input type="checkbox" name="answer_refs[]" value="<?= moderation_e($id.':'.$i) ?>">
                            <?= moderation_e(ucfirst($row['kind']).': '.$row['name'].' · '.$row['location']) ?></label>
                    <?php endforeach; ?>
                </details>
            <?php endforeach; ?>
            <button class="admin-button" name="action" value="preview_answers">Compare with existing answers</button>
        </form>
    <?php endif; ?>
</section>
<?php endif; ?>
<?php if ($preview): ?>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p><?= moderation_e($preview['kind']) ?></p><h2>Source review</h2></div></header>
    <p><?= moderation_e($preview['label']) ?></p>
    <p><?= count($preview['rows']) ?> structured records · <?= count($preview['links']) ?> relevant links</p>
    <?php foreach ($preview['warnings'] as $warning): ?><p role="status"><?= moderation_e($warning) ?></p><?php endforeach; ?>
    <?php if (isset($preview['image_info'])): ?>
        <p>Image: <?= (int)$preview['image_info']['width'] ?> × <?= (int)$preview['image_info']['height'] ?> pixels</p>
        <?php if (!empty($preview['visual_summary'])): ?>
            <h3>Proposed Site inventory (verify against map)</h3>
            <dl><?php foreach ($preview['visual_summary'] as $legend=>$count): ?><dt><?= moderation_e((string)$legend) ?></dt><dd><?= (int)$count ?> Sites</dd><?php endforeach; ?></dl>
        <?php endif; ?>
        <?php if (!empty($preview['visual_notes'])): ?><h3>Map rules and other observations (review)</h3><ul>
            <?php foreach ($preview['visual_notes'] as $note): ?><li><?= moderation_e($note) ?></li><?php endforeach; ?>
        </ul><?php endif; ?>
    <?php endif; ?>
    <?php if (!$preview['rows']): ?><p>No inventory candidates extracted. The free parser only recognizes explicit labels and tables; ordinary prose requires AI extraction or manual review.</p><?php endif; ?>
    <?php if ($sourceSaved && $preview['text']!==''): ?>
        <form method="post" action="/universal-import.php" class="admin-form">
            <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
            <input type="hidden" name="source_id" value="<?= moderation_e($sourceId) ?>">
            <label><input type="checkbox" name="ai_confirm" value="1" required> Run one optional paid extraction on this saved text (existing Research Scout budget).</label>
            <button class="admin-button" name="action" value="extract_saved_text">Extract facts from saved text</button>
        </form>
    <?php endif; ?>
    <?php if ($sourceSaved && $siteRows): ?>
        <details class="admin-panel" open>
            <summary>Import reviewed Site inventory (<?= count($siteRows) ?> eligible identifiers)</summary>
            <?php if ($sitePlan): ?>
                <p>Destination: <a href="/place.php?id=<?= (int)$sitePlan['place']['id'] ?>"><?= moderation_e($sitePlan['place']['name']) ?></a></p>
                <form method="post" action="/universal-import.php" class="admin-form">
                    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                    <input type="hidden" name="source_id" value="<?= moderation_e($sourceId) ?>">
                    <input type="hidden" name="destination_place" value="<?= (int)$sitePlan['place']['id'] ?>">
                    <input type="hidden" name="inventory_url" value="<?= moderation_e($sitePlan['url']) ?>">
                    <input type="hidden" name="inventory_signature" value="<?= moderation_e($sitePlan['plan']['signature']) ?>">
                    <?php foreach ($sitePlan['indexes'] as $index): ?><input type="hidden" name="site_indexes[]" value="<?= (int)$index ?>"><?php endforeach; ?>
                    <div class="admin-table-wrap"><table class="admin-table"><thead><tr><th>Site</th><th>Action</th></tr></thead><tbody>
                        <?php foreach ($sitePlan['plan']['rows'] as $row): ?><tr><td><?= moderation_e($row['code']) ?></td><td><?= $row['matches']?'Existing possible match; preserve':'Create without coordinates' ?></td></tr><?php endforeach; ?>
                    </tbody></table></div>
                    <label><input type="checkbox" name="inventory_confirm" value="1" required> I checked every selected guest Site against the official source and verified the destination Place.</label>
                    <button class="admin-button" name="action" value="publish_sites">Import reviewed Sites</button>
                </form>
            <?php else: ?>
                <form method="post" action="/universal-import.php" class="admin-form">
                    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                    <input type="hidden" name="source_id" value="<?= moderation_e($sourceId) ?>">
                    <label>Existing destination Place ID <input type="number" min="1" name="destination_place" required inputmode="numeric" value="<?= (int)$focusDestination?:'' ?>"></label>
                    <label>Official map or inventory URL <input type="url" name="inventory_url" required maxlength="1024" value="<?= moderation_e(str_starts_with($preview['label'],'https://')?$preview['label']:'') ?>"></label>
                    <p>Choose up to 100 verified identifiers. This creates Site inventory only; no map positions, hookups, fees or other questionnaire answers are saved yet. Possible existing Sites remain unchanged.</p>
                    <div class="admin-table-wrap"><table class="admin-table"><thead><tr><th>Select</th><th>Site</th><th>Source parent</th></tr></thead><tbody>
                        <?php foreach ($siteRows as $index=>$row): ?><tr>
                            <td><input type="checkbox" name="site_indexes[]" value="<?= (int)$index ?>" aria-label="Select Site <?= moderation_e($row['code']) ?>"></td>
                            <td><?= moderation_e($row['code']) ?></td><td><?= moderation_e($row['parent']) ?></td>
                        </tr><?php endforeach; ?>
                    </tbody></table></div>
                    <button class="admin-button" name="action" value="preview_sites">Review Site import</button>
                </form>
            <?php endif; ?>
        </details>
    <?php endif; ?>
    <?php foreach ($preview['rows'] as $i=>$row): ?>
        <details class="admin-panel">
            <summary><?= moderation_e($row['name']!==''?$row['name']:'Source record '.($i+1)) ?> · <?= moderation_e(ucfirst($row['kind'])) ?></summary>
            <p><?= moderation_e($row['location']) ?></p>
            <?php if (isset($review[$i])): $candidate=$review[$i]; $match=$candidate['match']; ?>
                <?php if ($candidate['parent']!==''): ?><p>Source Parent Place: <?= moderation_e($candidate['parent']) ?></p><?php endif; ?>
                <?php foreach ($candidate['warnings'] as $warning): ?><p role="status"><?= moderation_e($warning) ?></p><?php endforeach; ?>
                <h3><?= count($candidate['answers']) ?> mapped answers</h3>
                <?php if ($candidate['answers']): ?><dl>
                    <?php foreach ($candidate['answers'] as $answer): ?>
                        <dt><?= moderation_e($answer['label']) ?></dt>
                        <dd><?= moderation_e(is_bool($answer['value'])?($answer['value']?'Yes':'No'):(is_scalar($answer['value'])?(string)$answer['value']:json_encode($answer['value']))) ?>
                            <small>Source: <?= moderation_e(implode('; ',array_map(static fn($item)=>$item['column'].': '.$item['raw'],$answer['evidence']))) ?></small></dd>
                    <?php endforeach; ?>
                </dl><?php endif; ?>
                <?php if ($candidate['coordinates']): ?><p>Source coordinates: <?= moderation_e(implode(', ',$candidate['coordinates'])) ?></p><?php endif; ?>
                <?php if ($candidate['resource']): ?><p>Resource: <?= moderation_e($candidate['resource']['label']) ?><?= $candidate['resource']['service'] ? ' · '.moderation_e(llama_resource_service_types()[$candidate['resource']['service']]) : ' · Service requires review' ?></p><?php endif; ?>
                <h3>Existing inventory</h3>
                <p><?= moderation_e(match($match['state']) {
                    'possible_match'=>'Possible existing records; verify identity before importing.',
                    'no_candidate'=>'No candidate found by this limited lookup. Not proof that this is new.',
                    'parent_required'=>'Parent Place required before matching.',
                    'parent_review'=>'Parent Place not uniquely matched.',
                    'identity_required'=>'Source identity needs review.',
                    'classification_required'=>'Classification needs review.',
                    default=>'Not checked within this request budget.',
                }) ?></p>
                <?php foreach ($match['parents']??[] as $parent): ?><p>Parent candidate: <a href="/place.php?id=<?= (int)$parent['id'] ?>"><?= moderation_e($parent['name']) ?></a></p><?php endforeach; ?>
                <?php if ($match['rows']): ?><ul>
                    <?php foreach ($match['rows'] as $existing): ?>
                        <li><?php if ($candidate['kind']==='place'): ?><a href="/place.php?id=<?= (int)$existing['id'] ?>"><?= moderation_e($existing['name']) ?></a>
                        <?php elseif ($candidate['kind']==='resource'): ?><a href="/resources.php?id=<?= (int)$existing['id'] ?>"><?= moderation_e($existing['name']) ?></a>
                        <?php else: ?>Site <?= moderation_e((string)($existing['site_code']??$existing['name'])) ?> (ID <?= (int)$existing['id'] ?>)
                        <?php endif; ?> · <?= moderation_e((string)($existing['status']??(!empty($existing['is_active'])?'Active':'Inactive'))) ?></li>
                    <?php endforeach; ?>
                </ul><?php endif; ?>
                <?php if (!empty($match['truncated'])): ?><p>Additional possible matches exist. Reconcile manually.</p><?php endif; ?>
                <?php if ($candidate['held']): ?><details><summary><?= count($candidate['held']) ?> source observations held for review</summary><dl>
                    <?php foreach ($candidate['held'] as $held): ?><dt><?= moderation_e($held['column']) ?></dt><dd><?= moderation_e($held['raw']) ?> <small><?= moderation_e($held['reason']) ?></small></dd><?php endforeach; ?>
                </dl></details><?php endif; ?>
            <?php endif; ?>
            <?php if (!empty($row['visual_evidence'])): ?><p>Unverified map evidence: <?= moderation_e($row['visual_evidence']) ?></p><?php endif; ?>
            <?php if (!empty($row['text_evidence'])): ?><details open><summary>Exact source excerpts</summary><dl>
                <?php foreach ($row['text_evidence'] as $key=>$quotes): ?><dt><?= moderation_e((string)$key) ?></dt>
                    <?php foreach (array_unique($quotes) as $quote): ?><dd><?= moderation_e($quote) ?></dd><?php endforeach; ?>
                <?php endforeach; ?>
            </dl></details><?php endif; ?>
            <details><summary>Original source record</summary><dl><?php foreach ($row['fields'] as $key=>$value): ?>
                <dt><?= moderation_e((string)$key) ?></dt><dd><?= moderation_e($value) ?></dd>
            <?php endforeach; ?></dl></details>
        </details>
    <?php endforeach; ?>
    <?php if ($preview['links']): ?>
        <h3>Relevant source links</h3>
        <ul><?php foreach ($preview['links'] as $link): ?>
            <li><?= moderation_e($link['label']) ?>: <?= moderation_e($link['href']) ?></li>
        <?php endforeach; ?></ul>
    <?php endif; ?>
    <?php if ($preview['text']!==''): ?>
        <h3>Extracted text</h3>
        <textarea readonly rows="18" style="width:100%;max-width:100%;"><?= moderation_e($preview['text']) ?></textarea>
    <?php endif; ?>
    <p>Explicitly confirmed Site inventory and selected missing Place or Site facts can be published. Other candidates remain read-only. General inventory suggestions are limited to the first 30 records; Site publication checks the selected batch against the existing inventory again.</p>
</section>
<?php endif; ?>
</details>
<?php endif; ?>
<?php require __DIR__.'/_footer.php'; ?>
