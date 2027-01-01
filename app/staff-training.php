<?php
declare(strict_types=1);

require_once __DIR__ . '/admin-users.php';
require_once __DIR__ . '/knowledge-base.php';

function staff_training_require_owner(PDO $db, int $actorId): void {
    if ($actorId < 1 || !admin_users_current_is_owner($db, $actorId)) {
        http_response_code(403);
        exit('Owner access is required.');
    }
}
function staff_training_ready(PDO $db): bool {
    $stmt=$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME IN ('staff_training_topics','staff_training_articles','staff_training_revisions','staff_training_images')");
    return (int)$stmt->fetchColumn()===4;
}
function staff_training_topics(PDO $db, bool $all = false): array {
    $sql="SELECT t.*, COUNT(a.id) AS article_count FROM staff_training_topics t
        LEFT JOIN staff_training_articles a ON a.topic_id=t.id" . ($all ? '' : " AND a.status='published'") .
        " GROUP BY t.id ORDER BY t.sort_order,t.name";
    return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}
function staff_training_articles(PDO $db, string $search='', int $topic=0, bool $manage=false, string $status=''): array {
    $where=[];$params=[];
    if (!$manage) $where[]="a.status='published'";
    elseif (in_array($status,['draft','published','archived'],true)) {$where[]='a.status=?';$params[]=$status;}
    if ($topic>0) {$where[]='a.topic_id=?';$params[]=$topic;}
    if ($search!=='') {
        $term='%'.mb_substr($search,0,150).'%';
        $where[]='(a.title LIKE ? OR a.summary LIKE ? OR a.content LIKE ? OR t.name LIKE ?)';
        array_push($params,$term,$term,$term,$term);
    }
    $stmt=$db->prepare('SELECT a.*,t.name AS topic_name FROM staff_training_articles a JOIN staff_training_topics t ON t.id=a.topic_id'
        .($where?' WHERE '.implode(' AND ',$where):'').' ORDER BY t.sort_order,t.name,a.id LIMIT 500');
    $stmt->execute($params);return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
function staff_training_article(PDO $db, int $id, bool $manage=false): ?array {
    if ($id<1) return null;
    $stmt=$db->prepare('SELECT a.*,t.name AS topic_name FROM staff_training_articles a JOIN staff_training_topics t ON t.id=a.topic_id WHERE a.id=?'
        .($manage?'':" AND a.status='published'"));
    $stmt->execute([$id]);return $stmt->fetch(PDO::FETCH_ASSOC)?:null;
}
function staff_training_save_topic(PDO $db,int $actor,array $data): void {
    staff_training_require_owner($db,$actor);
    $id=(int)($data['topic_id']??0);$name=trim((string)($data['name']??''));$description=trim((string)($data['description']??''));
    if ($name===''||mb_strlen($name)>180||mb_strlen($description)>500) throw new InvalidArgumentException('Enter a topic name and a short description.');
    if ($id>0) {$stmt=$db->prepare('UPDATE staff_training_topics SET name=?,description=? WHERE id=?');$stmt->execute([$name,$description,$id]);}
    else {$stmt=$db->prepare('INSERT INTO staff_training_topics (name,description) VALUES (?,?)');$stmt->execute([$name,$description]);}
}
function staff_training_sanitize(string $content): string {
    // Strip disallowed wrappers first so children cannot evade the shared sanitizer.
    $content=preg_replace('~<(script|style)\\b[^>]*>.*?</\\1\\s*>~is','',$content)??'';
    return llama_kb_public_sanitize_html(strip_tags($content,'<p><h2><h3><h4><ul><ol><li><strong><em><a><code><pre><blockquote><aside><br><hr>'));
}
function staff_training_save_article(PDO $db,int $actor,array $data): int {
    staff_training_require_owner($db,$actor);
    $id=(int)($data['article_id']??0);$topic=(int)($data['topic_id']??0);$title=trim((string)($data['title']??''));$summary=trim((string)($data['summary']??''));$status=(string)($data['status']??'draft');
    $raw=trim((string)($data['content']??''));
    if($title===''||mb_strlen($title)>180||mb_strlen($summary)>500||$raw===''||mb_strlen($raw)>60000||!in_array($status,['draft','published','archived'],true))throw new InvalidArgumentException('Enter a title, content, and valid status.');
    $body=staff_training_sanitize($raw);
    if($body==='')throw new InvalidArgumentException('Article content is empty after safety filtering.');
    $stmt=$db->prepare('SELECT 1 FROM staff_training_topics WHERE id=?');$stmt->execute([$topic]);if(!$stmt->fetchColumn())throw new InvalidArgumentException('Choose a valid topic.');
    $db->beginTransaction();
    try {
        if($id>0){
            $stmt=$db->prepare('SELECT * FROM staff_training_articles WHERE id=? FOR UPDATE');$stmt->execute([$id]);$previous=$stmt->fetch(PDO::FETCH_ASSOC);
            if(!$previous)throw new InvalidArgumentException('Article not found.');
            $stmt=$db->prepare('UPDATE staff_training_articles SET topic_id=?,title=?,summary=?,content=?,status=?,updated_by=? WHERE id=?');$stmt->execute([$topic,$title,$summary,$body,$status,$actor,$id]);
        } else {
            $stmt=$db->prepare('INSERT INTO staff_training_articles (topic_id,title,summary,content,status,created_by,updated_by) VALUES (?,?,?,?,?,?,?)');$stmt->execute([$topic,$title,$summary,$body,$status,$actor,$actor]);$id=(int)$db->lastInsertId();
        }
        $stmt=$db->prepare('INSERT INTO staff_training_revisions (article_id,editor_id,snapshot_json) VALUES (?,?,?)');
        $stmt->execute([$id,$actor,json_encode(['topic_id'=>$topic,'title'=>$title,'summary'=>$summary,'content'=>$body,'status'=>$status],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
        $db->commit();return $id;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function staff_training_images(PDO $db,int $articleId): array {
    $stmt=$db->prepare('SELECT id,alt_text,caption,created_at FROM staff_training_images WHERE article_id=? ORDER BY id');$stmt->execute([$articleId]);return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
function staff_training_upload(PDO $db,int $actor,int $articleId,array $file,string $alt,string $caption): int {
    staff_training_require_owner($db,$actor);
    if(!staff_training_article($db,$articleId,true))throw new InvalidArgumentException('Save the article before uploading a screenshot.');
    $alt=trim($alt);$caption=trim($caption);$tmp=(string)($file['tmp_name']??'');
    if($alt===''||mb_strlen($alt)>255||mb_strlen($caption)>500)throw new InvalidArgumentException('A short screenshot description is required.');
    if(($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_uploaded_file($tmp)||filesize($tmp)>4*1024*1024)throw new InvalidArgumentException('Choose an image no larger than 4 MB.');
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file($tmp);
    $size=@getimagesize($tmp);
    if(!in_array($mime,['image/jpeg','image/png','image/webp'],true)||!$size||$size[0]>8000||$size[1]>8000)throw new InvalidArgumentException('Choose a valid JPEG, PNG, or WebP screenshot.');
    $bytes=file_get_contents($tmp);if($bytes===false||$bytes==='')throw new InvalidArgumentException('Screenshot could not be read.');
    $stmt=$db->prepare('INSERT INTO staff_training_images (article_id,mime,image_data,alt_text,caption,created_by) VALUES (?,?,?,?,?,?)');
    $stmt->bindValue(1,$articleId,PDO::PARAM_INT);$stmt->bindValue(2,$mime);$stmt->bindValue(3,$bytes,PDO::PARAM_LOB);$stmt->bindValue(4,$alt);$stmt->bindValue(5,$caption);$stmt->bindValue(6,$actor,PDO::PARAM_INT);$stmt->execute();return (int)$db->lastInsertId();
}
function staff_training_render(PDO $db,array $article): string {
    $images=[];foreach(staff_training_images($db,(int)$article['id']) as $image)$images[(int)$image['id']]=$image;
    $parts=preg_split('~(<[^>]*>)~',staff_training_sanitize((string)$article['content']),-1,PREG_SPLIT_DELIM_CAPTURE)?:[];
    foreach($parts as $index=>$part){
        if($index%2===1)continue;
        $parts[$index]=preg_replace_callback('/\[\[image:(\d+)\]\]/',static function($m)use($images):string{
            $image=$images[(int)$m[1]]??null;if(!$image)return '';
            $caption=$image['caption']!==''?'<figcaption>'.llama_kb_e($image['caption']).'</figcaption>':'';
            return '<figure class="kb-article-image"><img loading="lazy" src="/training-image.php?id='.(int)$image['id'].'" alt="'.llama_kb_e($image['alt_text']).'">'.$caption.'</figure>';
        },$part)??'';
    }
    return implode('',$parts);
}
function staff_training_revisions(PDO $db,int $articleId): array {
    $stmt=$db->prepare('SELECT id,editor_id,created_at,snapshot_json,JSON_UNQUOTE(JSON_EXTRACT(snapshot_json,"$.title")) AS title,JSON_UNQUOTE(JSON_EXTRACT(snapshot_json,"$.status")) AS status FROM staff_training_revisions WHERE article_id=? ORDER BY id DESC LIMIT 100');
    $stmt->execute([$articleId]);return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
