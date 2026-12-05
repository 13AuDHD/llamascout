<?php
declare(strict_types=1);

/** Legacy visitor experiment source validation. Kept only to read previously
 * saved findings; new research uses the broad web workflow. */
function llama_research_visitor_source_url(mixed $url): bool
{
    if (!is_string($url) || strlen($url)>2048 || !filter_var($url,FILTER_VALIDATE_URL)) return false;
    $p=parse_url($url);
    $host=strtolower($p['host'] ?? '');
    $path=rawurldecode($p['path'] ?? '');
    if (($p['scheme'] ?? '')!=='https' || isset($p['user']) || isset($p['pass'])
        || isset($p['fragment']) || (isset($p['port']) && $p['port']!==443)
        || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D',$host)
        || preg_match('/\.(?:local|internal|localhost|test|invalid|example)$/D',$host)
        || preg_match('~(?:^|/)(?:api|account|cart|login|signin|admin|private)(?:/|$)~i',$path)
        || preg_match('~(?:^|/)\.\.?(?:/|$)~',$path)) return false;
    // Only a public review-tab selector is accepted as a query. No tokens,
    // private reservation identifiers or arbitrary query strings.
    return !isset($p['query']) || in_array($p['query'],['tab=reviews','tab=review'],true);
}

