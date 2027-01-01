<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/bootstrap.php';
require_once dirname(__DIR__).'/app/staff-training.php';
$adminUser=moderation_require_admin();$db=db();$actor=(int)$adminUser['id'];
header('Cache-Control: private, no-store, max-age=0');header('X-Robots-Tag: noindex, nofollow');
staff_training_require_owner($db,$actor);
$ready=staff_training_ready($db);$error='';$notice=isset($_GET['saved'])?'Saved.':'';
$edit=max(0,(int)($_GET['edit']??0));$new=isset($_GET['new']);$topicEdit=max(0,(int)($_GET['topic_edit']??0));
if($ready&&($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
    if(!moderation_verify_csrf((string)($_POST['csrf_token']??''))){http_response_code(403);$error='Your session expired. Refresh and try again.';}
    else try{
        $action=(string)($_POST['action']??'');
        if($action==='save-article'){$edit=staff_training_save_article($db,$actor,$_POST);header('Location: /training-manage.php?edit='.$edit.'&saved=1',true,303);exit;}
        if($action==='save-topic'){staff_training_save_topic($db,$actor,$_POST);header('Location: /training-manage.php?saved=1#training-topics',true,303);exit;}
        if($action==='upload-image'){$edit=(int)($_POST['article_id']??0);staff_training_upload($db,$actor,$edit,$_FILES['screenshot']??[],(string)($_POST['alt_text']??''),(string)($_POST['caption']??''));header('Location: /training-manage.php?edit='.$edit.'&saved=1#staff-screenshots',true,303);exit;}
        throw new InvalidArgumentException('Choose a valid action.');
    }catch(InvalidArgumentException $e){$error=$e->getMessage();$edit=max(0,(int)($_POST['article_id']??$edit));$new=$edit===0&&($_POST['action']??'')==='save-article';}
    catch(Throwable $e){$ref=llama_log_caught_exception($e,'admin.staff_training');$error=llama_error_message_with_reference('Unable to save training content.',$ref);}
}
$topics=$ready?staff_training_topics($db,true):[];$search=trim(is_string($_GET['q']??null)?$_GET['q']:'');$status=is_string($_GET['status']??null)?$_GET['status']:'';$topic=max(0,(int)($_GET['topic']??0));
$articles=$ready?staff_training_articles($db,$search,$topic,true,$status):[];
$article=$ready&&$edit>0?staff_training_article($db,$edit,true):null;
if($edit>0&&!$article){$error='Article not found.';$edit=0;}
$editingTopic=null;foreach($topics as $item)if((int)$item['id']===$topicEdit)$editingTopic=$item;
$adminPageTitle='Training articles';$adminPageEyebrow='Owner · Training & Help';$adminActiveNav='training';
$adminPageActions='<a class="admin-button" href="/training.php">View staff library</a> <a class="admin-button is-primary" href="/training-manage.php?new=1">New article</a>';
require __DIR__.'/_header.php';
?>
<link rel="stylesheet" href="https://llamascout.com/css/knowledge-base.css">
<link rel="stylesheet" href="https://llamascout.com/css/admin/pages/knowledge-base.css">
<?php if($error!==''): ?><div class="admin-user-notice is-error"><?= moderation_e($error) ?></div><?php endif; ?>
<?php if($notice!==''): ?><div class="admin-user-notice is-success"><?= moderation_e($notice) ?></div><?php endif; ?>
<?php if(!$ready): ?><section class="admin-panel"><div class="admin-panel-body"><p>Private training library tables are not installed yet.</p></div></section>
<?php elseif($article||$new):
$source=($error!==''&&($_POST['action']??'')==='save-article')?$_POST:($article??[]);
?>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>Staff article</p><h2><?= $article?'Edit article':'Create article' ?></h2></div><a class="admin-button" href="/training-manage.php">All articles</a></header>
    <div class="admin-panel-body">
        <form class="kb-form-grid" method="post" action="/training-manage.php<?= $article?'?edit='.(int)$article['id']:'?new=1' ?>">
            <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
            <input type="hidden" name="action" value="save-article"><input type="hidden" name="article_id" value="<?= (int)($article['id']??0) ?>">
            <label class="kb-field is-wide"><span>Title</span><input name="title" maxlength="180" required value="<?= moderation_e((string)($source['title']??'')) ?>"></label>
            <label class="kb-field"><span>Topic</span><select name="topic_id" required><option value="">Choose topic</option><?php foreach($topics as $item): ?><option value="<?= (int)$item['id'] ?>"<?= (int)($source['topic_id']??0)===(int)$item['id']?' selected':'' ?>><?= moderation_e($item['name']) ?></option><?php endforeach; ?></select></label>
            <label class="kb-field"><span>Status</span><select name="status"><?php foreach(['draft','published','archived'] as $state): ?><option value="<?= $state ?>"<?= ($source['status']??'draft')===$state?' selected':'' ?>><?= ucfirst($state) ?></option><?php endforeach; ?></select></label>
            <label class="kb-field is-wide"><span>Summary</span><textarea name="summary" maxlength="500" rows="3"><?= moderation_e((string)($source['summary']??'')) ?></textarea></label>
            <label class="kb-field is-wide"><span>Article content</span><textarea id="staff-training-content" name="content" rows="20" maxlength="60000" required><?= moderation_e((string)($source['content']??'')) ?></textarea><small>Use HTML headings, paragraphs, links, lists, and screenshot tokens such as [[image:1]]. Only published articles appear in the staff library.</small></label>
            <div class="kb-form-actions is-wide"><button class="admin-button is-primary">Save article</button> <?php if($article&&$article['status']==='published'): ?><a class="admin-button" href="/training.php?article=<?= (int)$article['id'] ?>">View article</a><?php endif; ?></div>
        </form>
    </div>
</section>
<?php if($article): ?>
<section class="admin-panel" id="staff-screenshots"><header class="admin-panel-header"><div><p>Private media</p><h2>Screenshots</h2></div></header><div class="admin-panel-body">
    <form class="kb-form-grid" method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>"><input type="hidden" name="action" value="upload-image"><input type="hidden" name="article_id" value="<?= (int)$article['id'] ?>">
        <label class="kb-field"><span>Screenshot (max 4 MB)</span><input type="file" name="screenshot" accept="image/png,image/jpeg,image/webp" required></label>
        <label class="kb-field"><span>Alt text</span><input name="alt_text" maxlength="255" required></label>
        <label class="kb-field is-wide"><span>Caption</span><input name="caption" maxlength="500"></label>
        <div class="kb-form-actions is-wide"><button class="admin-button">Upload screenshot</button></div>
    </form>
    <?php foreach(staff_training_images($db,(int)$article['id']) as $image): ?><div class="kb-article-row"><img src="/training-image.php?id=<?= (int)$image['id'] ?>" alt="<?= moderation_e($image['alt_text']) ?>" loading="lazy" style="max-width:200px;width:100%;height:auto"><div><strong><?= moderation_e($image['alt_text']) ?></strong><p><code>[[image:<?= (int)$image['id'] ?>]]</code></p><button type="button" class="admin-button" data-insert-image="<?= (int)$image['id'] ?>">Insert in article</button></div></div><?php endforeach; ?>
</div></section>
<section class="admin-panel"><header class="admin-panel-header"><div><p>Owner preview</p><h2>Saved article preview</h2></div></header><div class="admin-panel-body kb-article-body"><?= staff_training_render($db,$article) ?></div></section>
<section class="admin-panel"><header class="admin-panel-header"><div><p>History</p><h2>Revisions</h2></div></header><div class="admin-panel-body">
    <?php foreach(staff_training_revisions($db,(int)$article['id']) as $rev): ?><details><summary><?= moderation_e($rev['created_at'].' · '.$rev['title'].' · '.$rev['status']) ?></summary><?php
    $snapshot=json_decode((string)$rev['snapshot_json'],true);?><pre style="white-space:pre-wrap;overflow-wrap:anywhere"><?= moderation_e((string)($snapshot['content']??'')) ?></pre></details><?php endforeach; ?>
</div></section>
<script>document.querySelectorAll('[data-insert-image]').forEach(button=>button.addEventListener('click',()=>{const editor=document.getElementById('staff-training-content');if(editor){editor.setRangeText('[[image:'+button.dataset.insertImage+']]',editor.selectionStart,editor.selectionEnd,'end');editor.focus();}}));</script>
<?php endif; ?>
<?php else: ?>
<?php $all=staff_training_articles($db,'',0,true);$counts=array_count_values(array_column($all,'status')); ?>
<section class="kb-stat-grid"><?php foreach(['Articles'=>count($all),'Published'=>$counts['published']??0,'Drafts'=>$counts['draft']??0,'Archived'=>$counts['archived']??0,'Topics'=>count($topics)] as $label=>$count): ?><article class="kb-stat-card"><span><?= moderation_e($label) ?></span><strong><?= (int)$count ?></strong></article><?php endforeach; ?></section>
<section class="admin-panel"><header class="admin-panel-header"><div><p>Staff Knowledge Base</p><h2>Articles</h2></div><span><?= count($articles) ?> results</span></header><div class="admin-panel-body">
    <form class="kb-filter-grid" method="get">
        <label><span>Search</span><input type="search" name="q" value="<?= moderation_e($search) ?>" placeholder="Search articles"></label>
        <label><span>Status</span><select name="status"><option value="">All statuses</option><?php foreach(['draft','published','archived'] as $state): ?><option value="<?= $state ?>"<?= $state===$status?' selected':'' ?>><?= ucfirst($state) ?></option><?php endforeach; ?></select></label>
        <label><span>Topic</span><select name="topic"><option value="">All topics</option><?php foreach($topics as $item): ?><option value="<?= (int)$item['id'] ?>"<?= (int)$item['id']===$topic?' selected':'' ?>><?= moderation_e($item['name']) ?></option><?php endforeach; ?></select></label>
        <button class="admin-button">Filter</button>
    </form>
    <div class="kb-article-list">
        <?php foreach($articles as $row): ?><article class="kb-article-row"><div class="kb-article-main"><div class="kb-article-heading"><a href="/training-manage.php?edit=<?= (int)$row['id'] ?>"><?= moderation_e($row['title']) ?></a> <span class="kb-pill is-<?= moderation_e($row['status']) ?>"><?= moderation_e(ucfirst($row['status'])) ?></span></div><p><?= moderation_e($row['summary']) ?></p><div class="kb-article-meta"><?= moderation_e($row['topic_name']) ?> · <?= moderation_e(substr($row['updated_at'],0,10)) ?></div></div><a class="admin-button" href="/training-manage.php?edit=<?= (int)$row['id'] ?>">Edit</a></article><?php endforeach; ?>
        <?php if(!$articles): ?><p>No articles found.</p><?php endif; ?>
    </div>
</div></section>
<section class="admin-panel" id="training-topics"><header class="admin-panel-header"><div><p>Organization</p><h2>Topics</h2></div></header><div class="admin-panel-body">
    <form class="kb-form-grid" method="post">
        <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>"><input type="hidden" name="action" value="save-topic"><input type="hidden" name="topic_id" value="<?= (int)($editingTopic['id']??0) ?>">
        <label class="kb-field"><span>Topic name</span><input name="name" maxlength="180" required value="<?= moderation_e((string)($editingTopic['name']??'')) ?>"></label>
        <label class="kb-field"><span>Description</span><input name="description" maxlength="500" value="<?= moderation_e((string)($editingTopic['description']??'')) ?>"></label>
        <div class="kb-form-actions is-wide"><button class="admin-button"><?= $editingTopic?'Save topic':'New topic' ?></button><?php if($editingTopic): ?> <a class="admin-button" href="/training-manage.php#training-topics">Cancel</a><?php endif; ?></div>
    </form>
    <?php foreach($topics as $item): ?><article class="kb-article-row"><div><strong><?= moderation_e($item['name']) ?></strong><p><?= moderation_e($item['description']) ?> · <?= (int)$item['article_count'] ?> articles</p></div><a class="admin-button" href="/training-manage.php?topic_edit=<?= (int)$item['id'] ?>#training-topics">Edit</a></article><?php endforeach; ?>
</div></section>
<?php endif; ?>
<?php require __DIR__.'/_footer.php'; ?>
