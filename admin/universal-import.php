<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/bootstrap.php';
require_once dirname(__DIR__).'/app/universal-import-source.php';
require_once dirname(__DIR__).'/app/universal-import-review.php';
require_once dirname(__DIR__).'/app/universal-import-text.php';
require_once dirname(__DIR__).'/app/universal-import-visual.php';

$adminUser=moderation_require_admin();
$adminPageTitle='Universal Importer';
$adminPageEyebrow='Reference Data';
$adminActiveNav='universal-importer';
$error='';$preview=null;$review=[];$url='';$pasted='';$mapParent='';
if (($_SERVER['REQUEST_METHOD']??'')==='POST') {
    try {
        if (!moderation_verify_csrf((string)($_POST['csrf_token']??''))) throw new InvalidArgumentException('Session expired. Reload and try again.');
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
            $preview=llama_import_source_inspect($body,basename((string)$file['name']));
        } elseif ($url!=='') {
            $source=llama_import_source_fetch($url);
            $preview=llama_import_source_inspect($source['body'],$source['label'],$source['mime']);
        } else {
            $preview=llama_import_source_inspect($pasted,'Pasted text');
        }
        $database=db();
        if (isset($preview['image_info'])) {
            if (($_POST['ai_extract']??'')==='1') {
                try {
                    $visual=llama_import_visual_ai($database,$body??$source['body'],$mapParent);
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
                    $ai=llama_import_text_ai($database,$preview['text']);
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
        $review=llama_import_review_preview($database,$preview);
    } catch (InvalidArgumentException|RuntimeException $e) {
        $error=$e->getMessage();
    } catch (Throwable $e) {
        $error='Source inspection failed. Check server support or try a smaller source.';
        if (function_exists('llama_log_caught_exception')) llama_log_caught_exception($e,'admin.universal_import.inspect');
    }
}
require __DIR__.'/_header.php';
?>
<section class="admin-panel">
    <header class="admin-panel-header"><div><h2>Import source</h2></div></header>
    <?php if ($error!==''): ?><p class="admin-user-notice is-error" role="alert"><?= moderation_e($error) ?></p><?php endif; ?>
    <form method="post" enctype="multipart/form-data" class="admin-form" action="/universal-import.php">
        <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
        <label>Website or dataset URL <input name="source_url" type="url" maxlength="2048" value="<?= moderation_e($url) ?>" placeholder="https://"></label>
        <label>Or upload a file <input name="source_file" type="file" accept=".pdf,.csv,.json,.geojson,.kml,.html,.htm,.txt,.png,.jpg,.jpeg,.webp"></label>
        <label>Or paste source text <textarea name="source_text" rows="5" maxlength="<?= LLAMA_IMPORT_TEXT_LIMIT ?>"><?= moderation_e(mb_strcut($pasted,0,LLAMA_IMPORT_TEXT_LIMIT,'UTF-8')) ?></textarea></label>
        <label>Parent Place (optional for campground maps) <input name="map_parent" maxlength="200" value="<?= moderation_e($mapParent) ?>" placeholder="Exact campground name"></label>
        <label><input type="checkbox" name="ai_extract" value="1"> Use AI to extract information from source text or map images (optional)</label>
        <small>One request only; uses the existing Research Scout budget and reserves $0.27 before sending (not the estimated actual charge). Up to 30 KB of text or one map image per AI pass. Only send public or authorized source material.</small>
        <button class="admin-button" type="submit">Inspect source</button>
    </form>
    <p>Read-only preview. Maximum 5 MB, 100 structured records, 30 PDF pages or 250 visual Site candidates plus 50 features. Free unless AI extraction is selected. No published record changes.</p>
    <div class="admin-user-form-actions">
        <a class="admin-button is-secondary" href="/ridb-import.php">RIDB</a>
        <a class="admin-button is-secondary" href="/nps-place-import.php">NPS</a>
        <a class="admin-button is-secondary" href="/public-lands-import.php">USFS / BLM</a>
    </div>
</section>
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
    <?php if (!$preview['rows']): ?><p>No inventory candidates extracted. Review the source text and links below, or try optional AI extraction with a smaller text section.</p><?php endif; ?>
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
    <p>Nothing has been imported. Candidate answers are validated against the canonical field types and scopes. Dependencies, conflicts with current answers, identity and publication still require review. Inventory lookup is limited to the first 30 records and a short request budget.</p>
</section>
<?php endif; ?>
<?php require __DIR__.'/_footer.php'; ?>
