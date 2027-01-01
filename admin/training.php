<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/bootstrap.php';
require_once dirname(__DIR__).'/app/staff-training.php';
$adminUser=moderation_require_admin();$db=db();$actor=(int)$adminUser['id'];
header('Cache-Control: private, no-store, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
$owner=admin_users_current_is_owner($db,$actor);
$adminPageTitle='Training & Help';$adminPageEyebrow='Internal reference';$adminActiveNav='training';
if($owner)$adminPageActions='<a class="admin-button" href="/training-manage.php">Manage articles</a>';
$ready=staff_training_ready($db);
$articleId=max(0,(int)($_GET['article']??0));$topic=max(0,(int)($_GET['topic']??0));$query=trim(is_string($_GET['q']??null)?$_GET['q']:'');
$article=$ready&&$articleId>0?staff_training_article($db,$articleId):null;
if($ready&&$articleId>0&&!$article)http_response_code(404);
$topics=$ready?staff_training_topics($db):[];
$articles=$ready&&!$article&&$articleId===0?staff_training_articles($db,$query,$topic):[];
if($article&&$owner)$adminPageActions.=' <a class="admin-button" href="/training-manage.php?edit='.(int)$article['id'].'">Edit article</a>';
require __DIR__.'/_header.php';
?>
<link rel="stylesheet" href="https://llamascout.com/css/knowledge-base.css">
<div class="kb-public staff-training">
<?php if(!$ready): ?>
    <section class="admin-panel"><header class="admin-panel-header"><h2>Training library setup</h2></header><div class="admin-panel-body"><p>The private training library is being prepared.</p></div></section>
<?php elseif($articleId>0&&!$article): ?>
    <section class="kb-state-card"><p class="kb-eyebrow">Training &amp; Help</p><h1>Article unavailable</h1><p>This article is not published.</p><a class="kb-button" href="/training.php">Back to Training &amp; Help</a></section>
<?php elseif($article): ?>
    <section class="kb-article-hero"><div class="kb-container">
        <nav class="kb-breadcrumbs" aria-label="Breadcrumb"><a href="/training.php">Training &amp; Help</a> › <a href="/training.php?topic=<?= (int)$article['topic_id'] ?>"><?= moderation_e($article['topic_name']) ?></a></nav>
        <p class="kb-eyebrow"><?= moderation_e($article['topic_name']) ?></p>
        <h1><?= moderation_e($article['title']) ?></h1>
        <?php if($article['summary']!==''): ?><p class="kb-article-lede"><?= moderation_e($article['summary']) ?></p><?php endif; ?>
        <div class="kb-article-meta">Staff reference · Updated <?= moderation_e(substr($article['updated_at'],0,10)) ?></div>
    </div></section>
    <section class="kb-section"><div class="kb-container">
        <article class="kb-article-body"><?= staff_training_render($db,$article) ?></article>
        <p><a class="kb-button" href="/training.php?topic=<?= (int)$article['topic_id'] ?>">Back to topic</a></p>
    </div></section>
<?php else: ?>
    <section class="kb-hero"><div class="kb-container">
        <p class="kb-eyebrow">Llama Scout staff knowledge base</p>
        <h1>How can we help?</h1><p class="kb-hero-copy">Find internal step-by-step guides, procedures, and training for Llama Scout staff.</p>
        <form class="kb-search-shell" method="get" action="/training.php">
            <?php if($topic>0): ?><input type="hidden" name="topic" value="<?= $topic ?>"><?php endif; ?>
            <label class="kb-search-label" for="staff-search">Search training articles</label>
            <div class="kb-search-box"><span aria-hidden="true">⌕</span><input type="search" id="staff-search" name="q" value="<?= moderation_e($query) ?>" placeholder="Search training and help"><button type="submit" class="kb-button">Go</button></div>
        </form>
    </div></section>
    <?php if($topic===0&&$query===''): ?>
    <section class="kb-section"><div class="kb-container"><div class="kb-section-heading"><div><p class="kb-eyebrow">Browse</p><h2>Topics</h2></div></div>
        <div class="kb-topic-grid">
        <?php foreach($topics as $item): if((int)$item['article_count']===0)continue; ?>
            <a class="kb-topic-card" href="/training.php?topic=<?= (int)$item['id'] ?>"><div class="kb-topic-copy"><div class="kb-topic-title-row"><h3><?= moderation_e($item['name']) ?></h3></div><p><?= moderation_e($item['description']) ?></p><span class="kb-topic-count"><?= (int)$item['article_count'] ?> articles</span></div></a>
        <?php endforeach; ?>
        </div>
    </div></section>
    <?php endif; ?>
    <section class="kb-section kb-section-soft"><div class="kb-container"><div class="kb-section-heading"><div><p class="kb-eyebrow"><?= $query!==''?'Search results':'Staff articles' ?></p><h2><?= count($articles) ?> <?= count($articles)===1?'article':'articles' ?></h2></div><?php if($topic||$query!==''): ?><a class="admin-button" href="/training.php">All topics</a><?php endif; ?></div>
    <div class="kb-article-card-grid">
        <?php foreach($articles as $row): ?><a class="kb-article-card" href="/training.php?article=<?= (int)$row['id'] ?>"><span class="kb-article-topic"><?= moderation_e($row['topic_name']) ?></span><h3><?= moderation_e($row['title']) ?></h3><p><?= moderation_e($row['summary']!==''?$row['summary']:mb_strimwidth(trim(strip_tags($row['content'])),0,150,'…')) ?></p><span class="kb-read-link">Read article →</span></a><?php endforeach; ?>
    </div>
    <?php if(!$articles): ?><p>No matching articles. Try another search.</p><?php endif; ?>
    </div></section>
<?php endif; ?>
</div>
<?php require __DIR__.'/_footer.php'; ?>
