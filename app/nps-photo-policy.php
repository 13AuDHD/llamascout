<?php
declare(strict_types=1);

/** Optional deployment-safe attribution storage. Never publish an NPS image
 * through the automated path if its credit cannot be retained. */
function llama_place_photo_attribution_ready(PDO $db): bool
{
    static $cache;
    $cache ??= new WeakMap();
    if (isset($cache[$db])) return $cache[$db];
    try {
        $stmt=$db->query('SELECT photo_credit,photo_caption,photo_source_url FROM place_images LIMIT 0');
        return $cache[$db]=$stmt!==false;
    } catch (PDOException $e) {
        if ($e->getCode()==='42S22' || $e->getCode()==='42S02') return false;
        throw $e;
    }
}

/** NPS's own material is generally public domain unless otherwise indicated.
 * https://www.nps.gov/aboutus/disclaimer.htm
 * An NPS-hosted image alone does not establish ownership. Keep ambiguous
 * or third-party credits out of automatic publication. */
function llama_nps_photo_eligible(array $image): bool
{
    $url=trim((string)($image['url'] ?? ''));
    $parts=parse_url($url);
    if (!$parts || strlen($url)>2048 || preg_match('/\s/',$url)
        || strtolower((string)($parts['scheme'] ?? ''))!=='https'
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) return false;
    $host=strtolower((string)($parts['host'] ?? ''));
    if ($host!=='nps.gov' && !str_ends_with($host,'.nps.gov')) return false;
    $credit=trim((string)($image['credit'] ?? ''));
    if ($credit==='' || mb_strlen($credit,'UTF-8')>255) return false;
    $rights=trim((string)($image['rights'] ?? '').' '.(string)($image['license'] ?? '').' '.(string)($image['copyright'] ?? ''));
    $context=html_entity_decode(strip_tags($credit.' '.(string)($image['caption'] ?? '').' '.(string)($image['title'] ?? '').' '.$rights),ENT_QUOTES|ENT_HTML5,'UTF-8');
    if (preg_match('/©|\bcopyright\b|all rights reserved|used with permission|courtesy of|licensed|\brestrictions?\b|concessionaire|\bpartner\b/iu',$context)) return false;
    // Explicitly supplied rights text other than an unambiguous public-domain
    // designation needs individual review, even with an NPS credit.
    if ($rights!=='' && !in_array(strtolower($rights),['public domain','public-domain','us government work'],true)) return false;
    $credit=trim(preg_replace('/\s+/u',' ',$credit) ?? $credit);
    $namedCredit=preg_replace('~^(?:NPS|National Park Service)(?: photo(?:graph)?)?\s*(?:[/:-]|\bby\b)\s*~iu','',$credit) ?? $credit;
    if ($namedCredit!==$credit && preg_match('/\b(?:inc|llc|company|association|foundation|conservancy|corporation|studio|photography|harbor|resort|park service)\b/iu',$namedCredit)) return false;
    return preg_match('~^(?:NPS|National Park Service)(?: photo(?:graph)?)?$~iuD',$credit)===1
        || preg_match('~^(?:NPS|National Park Service) photo(?:graph)?\s*(?:[/:-]|\bby\b)\s*[\p{L}][\p{L}\p{M} .\x{2019}\x{0027}-]{1,160}$~iuD',$credit)===1
        || preg_match('~^(?:NPS|National Park Service)\s*/\s*[\p{L}][\p{L}\p{M}.\x{2019}\x{0027}-]*\s+[\p{L}][\p{L}\p{M} .\x{2019}\x{0027}-]*$~iuD',$credit)===1;
}

/** Caller holds the Place lock in a transaction. Preserve the existing hero,
 * photo order, exact URLs and all curated rows; cap the gallery at 30. */
function llama_nps_photo_append(PDO $db,int $placeId,array $images,int $actor,?string $sourceUrl): int
{
    if (!$db->inTransaction() || $placeId<1 || $actor<1) throw new InvalidArgumentException('Authorized Place transaction required.');
    if (!$images || !llama_place_photo_attribution_ready($db)) return 0;
    $q=$db->prepare('SELECT src,sort_order,is_featured FROM place_images WHERE place_id=?');
    $q->execute([$placeId]);
    $existing=$q->fetchAll(PDO::FETCH_ASSOC);
    $seen=array_fill_keys(array_column($existing,'src'),true);
    $order=0;$featured=false;$count=count($existing);
    foreach ($existing as $row) {
        $order=max($order,(int)$row['sort_order']+1);
        $featured=$featured || !empty($row['is_featured']);
    }
    $sourceUrl=trim((string)$sourceUrl);
    if (strlen($sourceUrl)>2048 || !preg_match('~^https://[^\s]+$~i',$sourceUrl)) $sourceUrl=null;
    $q=$db->prepare('INSERT INTO place_images (place_id,src,alt_text,is_featured,sort_order,uploaded_by,photo_credit,photo_caption,photo_source_url)
        VALUES (?,?,?,?,?,?,?,?,?)');
    $added=0;
    foreach ($images as $image) {
        if ($count+$added>=30) break;
        $url=$image['url'];
        if (isset($seen[$url]) || !llama_nps_photo_eligible($image)) continue;
        $q->execute([$placeId,$url,$image['alt'] ?? null,$featured?0:1,$order++,$actor,$image['credit'],$image['caption'] ?? null,$sourceUrl]);
        $seen[$url]=true;$featured=true;$added++;
    }
    return $added;
}
