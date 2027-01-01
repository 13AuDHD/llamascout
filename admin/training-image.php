<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/bootstrap.php';
require_once dirname(__DIR__).'/app/staff-training.php';
$adminUser=moderation_require_admin();$db=db();
header('Cache-Control: private, no-store, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
$id=max(0,(int)($_GET['id']??0));
$owner=admin_users_current_is_owner($db,(int)$adminUser['id']);
$stmt=$db->prepare('SELECT i.mime,i.image_data FROM staff_training_images i JOIN staff_training_articles a ON a.id=i.article_id WHERE i.id=?'.($owner?'':" AND a.status='published'"));
$stmt->execute([$id]);$img=$stmt->fetch(PDO::FETCH_ASSOC);
if(!$img||!in_array($img['mime'],['image/jpeg','image/png','image/webp'],true)){http_response_code(404);exit;}
header('Content-Type: '.$img['mime']);
header('Content-Disposition: inline');
echo $img['image_data'];
