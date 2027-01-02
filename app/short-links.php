<?php
declare(strict_types=1);

/** Permanent, non-recycled aliases. Generate six chars; allow longer future aliases. */
const LLAMA_SHORT_LINK_ALPHABET = '23456789abcdefghjkmnpqrstuvwxyz';
const LLAMA_SHORT_LINK_LENGTH = 6;

function llama_short_link_code(string $code): ?string
{
    $code = strtolower($code);
    return preg_match('/\A[23456789abcdefghjkmnpqrstuvwxyz]{6,12}\z/D', $code) === 1 ? $code : null;
}

function llama_short_link_random_code(): string
{
    $code = '';
    for ($i = 0; $i < LLAMA_SHORT_LINK_LENGTH; $i++) {
        $code .= LLAMA_SHORT_LINK_ALPHABET[random_int(0, strlen(LLAMA_SHORT_LINK_ALPHABET) - 1)];
    }
    return $code;
}

/** Normalize a shareable public page. Never accept a caller-provided redirect host. */
function llama_short_link_parse(string $input): array
{
    $input = trim($input);
    if ($input === '' || strlen($input) > 1024 || preg_match('/[\x00-\x20\x7f\\\\]/', $input)) {
        throw new InvalidArgumentException('Enter a valid public Llama Scout URL.');
    }
    $parts = parse_url($input);
    if (!$parts || isset($parts['user']) || isset($parts['pass'])
        || isset($parts['port']) || isset($parts['fragment'])) {
        throw new InvalidArgumentException('Enter a public Llama Scout page URL, without a fragment.');
    }
    if (isset($parts['host']) || isset($parts['scheme'])) {
        if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || strtolower((string) ($parts['host'] ?? '')) !== 'llamascout.com') {
            throw new InvalidArgumentException('Only public https://llamascout.com pages can be shortened.');
        }
    } elseif (!str_starts_with($input, '/') || str_starts_with($input, '//')) {
        throw new InvalidArgumentException('Enter a full Llama Scout URL or a path beginning with /.');
    }

    $path = (string) ($parts['path'] ?? '/');
    $query = (string) ($parts['query'] ?? '');
    if (in_array($path, ['/place.php', '/resource.php'], true)) {
        if (!preg_match('/\Aslug=([a-z0-9][a-z0-9_-]{0,190})\z/iD', $query, $match)) {
            throw new InvalidArgumentException('Use the canonical Place or Resource URL with just its slug.');
        }
        return ['kind' => $path === '/place.php' ? 'place' : 'resource', 'slug' => $match[1]];
    }

    // Public read-only destinations only, not action, API, admin, checkout, or account paths.
    $plain = ['/', '/index.php', '/map.php', '/about.php', '/accessibility.php',
        '/community.php', '/contact.php', '/disclaimer.php', '/field-guides.php',
        '/field-guides', '/help.php', '/membership.php', '/membership',
        '/privacy.php', '/shop.php', '/terms.php', '/returns.php'];
    if ($query === '' && (in_array($path, $plain, true)
        || preg_match('~\A/(?:field-guides|badges)/[a-z0-9-]{1,191}/?\z~D', $path))) {
        return ['kind' => 'page', 'path' => $path];
    }
    if (in_array($path, ['/field-guide.php', '/badge.php', '/product.php',
        '/help-topic.php', '/help-article.php'], true)
        && preg_match('/\Aslug=[a-z0-9][a-z0-9_-]{0,190}\z/iD', $query)) {
        return ['kind' => 'page', 'path' => $path . '?' . $query];
    }
    throw new InvalidArgumentException('Choose a Place, Resource, or supported public page.');
}

/** Admins may allocate aliases for active member-only Places; resolution uses the viewer's normal access. */
function llama_short_link_place_visibility(int $viewerId = 0, bool $adminAllocation = false): string
{
    $published = llama_partner_demo_visibility_sql(false, 'p');
    return $adminAllocation ? $published : $published . ' AND ' . llama_place_visibility_sql('p', $viewerId);
}

function llama_short_link_entity(PDO $db, string $kind, string|int $identity, bool $byId, int $viewerId = 0, bool $adminAllocation = false): ?array
{
    $column = $byId ? 'id' : 'slug';
    $visible = llama_short_link_place_visibility($viewerId, $adminAllocation);
    if ($kind === 'place') {
        $sql = "SELECT p.id, p.slug FROM places p WHERE p.$column = ? AND $visible LIMIT 1";
    } elseif ($kind === 'resource') {
        // Facilities attached to a nonpublic Place must not expose their slug.
        $sql = "SELECT r.id, r.slug FROM resources r LEFT JOIN places p ON p.id = r.parent_place_id
                WHERE r.$column = ? AND r.is_active = 1
                  AND (COALESCE(r.parent_place_id, 0) = 0 OR ($visible)) LIMIT 1";
    } else {
        return null;
    }
    $stmt = $db->prepare($sql);
    $stmt->execute([$identity]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row && trim((string) $row['slug']) !== '' ? $row : null;
}

function llama_short_link_target(PDO $db, string $input): array
{
    $parsed = llama_short_link_parse($input);
    $kind = $parsed['kind'];
    if ($kind === 'page') {
        $path = $parsed['path'];
        return ['kind' => 'page', 'entity_id' => null, 'path' => $path,
            'target_key' => hash('sha256', 'page:' . $path)];
    }
    $row = llama_short_link_entity($db, $kind, $parsed['slug'], false, 0, true);
    if (!$row) throw new InvalidArgumentException('That Place or Resource is not available for sharing.');
    $id = (int) $row['id'];
    return ['kind' => $kind, 'entity_id' => $id, 'path' => null,
        'target_key' => hash('sha256', $kind . ':' . $id)];
}

function llama_short_link_existing(PDO $db, string $key): ?array
{
    $stmt = $db->prepare('SELECT * FROM short_links WHERE target_key = ? LIMIT 1');
    $stmt->execute([$key]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** One alias per canonical destination. A unique index arbitrates concurrent creates. */
function llama_short_link_create(PDO $db, string $input, int $actor): array
{
    $target = llama_short_link_target($db, $input);
    if ($row = llama_short_link_existing($db, $target['target_key'])) return $row;
    $stmt = $db->prepare('INSERT INTO short_links (code, target_kind, entity_id, target_path, target_key, created_by)
                        VALUES (?, ?, ?, ?, ?, ?)');
    for ($attempt = 0; $attempt < 16; $attempt++) {
        $code = llama_short_link_random_code();
        try {
            $stmt->execute([$code, $target['kind'], $target['entity_id'], $target['path'], $target['target_key'], $actor]);
            return llama_short_link_existing($db, $target['target_key']) ?? throw new RuntimeException('Short link insert could not be verified.');
        } catch (PDOException $e) {
            if ((string) $e->getCode() !== '23000') throw $e;
            // Concurrent creation of the same destination, or a randomly colliding code.
            if ($row = llama_short_link_existing($db, $target['target_key'])) return $row;
            if ((int) ($e->errorInfo[1] ?? 0) !== 1062) throw $e;
        }
    }
    throw new RuntimeException('Could not allocate a short link. Try again.');
}

function llama_short_link_destination(PDO $db, array $row, int $viewerId = 0): ?string
{
    $kind = (string) ($row['target_kind'] ?? '');
    if ($kind === 'page') {
        try {
            $parsed = llama_short_link_parse((string) ($row['target_path'] ?? ''));
            return $parsed['kind'] === 'page' ? $parsed['path'] : null;
        } catch (InvalidArgumentException) {
            return null;
        }
    }
    if (!in_array($kind, ['place', 'resource'], true) || (int) ($row['entity_id'] ?? 0) < 1) return null;
    $target = llama_short_link_entity($db, $kind, (int) $row['entity_id'], true, $viewerId);
    return $target ? '/' . $kind . '.php?slug=' . rawurlencode((string) $target['slug']) : null;
}

function llama_short_link_find(PDO $db, string $input): ?array
{
    $code = llama_short_link_code($input);
    if ($code === null) return null;
    $stmt = $db->prepare('SELECT * FROM short_links WHERE code = ? LIMIT 1');
    $stmt->execute([$code]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function llama_short_link_resolve(PDO $db, string $input, int $viewerId = 0): ?string
{
    $row = llama_short_link_find($db, $input);
    return $row ? llama_short_link_destination($db, $row, $viewerId) : null;
}

function llama_short_link_url(string $code): string
{
    // One configurable presentation base lets a future short domain share the same registry.
    $base = (string) (llama_config()['app']['short_link_base_url'] ?? 'https://llamascout.com/go');
    return rtrim($base, '/') . '/' . $code;
}

/** Bounded admin-only search: private Places may receive codes, but never anonymous access. */
function llama_short_link_search(PDO $db, string $query, string $kind): array
{
    $query = trim($query);
    if ($query === '' || strlen($query) > 100) return [];
    $byNumber = preg_match('/\A#?([0-9]+)\z/D', $query, $number) === 1;
    if ($byNumber) {
        $digits = ltrim($number[1], '0');
        if ($digits === '' || strlen($digits) > 18) return [];
        $entityId = (int) $digits;
    } elseif (strlen($query) < 2) {
        return [];
    }
    if (!in_array($kind, ['place', 'resource'], true)) throw new InvalidArgumentException('Select Places or Resources.');
    $escaped = strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']);
    $contains = '%' . $escaped . '%';
    $prefix = $escaped . '%';
    $visible = llama_short_link_place_visibility(0, true);
    $anonymous = llama_place_visibility_sql('p', 0);
    if ($kind === 'place') {
        $match = $byNumber ? 'p.id = ?' : "p.name LIKE ? ESCAPE '!'";
        $order = $byNumber ? 'p.id' : "CASE WHEN p.name LIKE ? ESCAPE '!' THEN 0 ELSE 1 END, p.name, p.id";
        $sql = "SELECT p.id, p.name, p.slug, p.city, p.state AS region, l.code, CASE WHEN $anonymous THEN 0 ELSE 1 END AS member_only
            FROM places p LEFT JOIN short_links l ON l.target_key = CONVERT(SHA2(CONCAT('place:', p.id), 256) USING ascii) COLLATE ascii_bin
            WHERE $visible AND $match
              AND p.slug <> ''
            ORDER BY $order LIMIT 24";
    } else {
        $match = $byNumber ? 'r.id = ?' : "r.name LIKE ? ESCAPE '!'";
        $order = $byNumber ? 'r.id' : "CASE WHEN r.name LIKE ? ESCAPE '!' THEN 0 ELSE 1 END, r.name, r.id";
        $sql = "SELECT r.id, r.name, r.slug, r.city, r.state_region AS region, l.code, CASE WHEN $anonymous THEN 0 ELSE 1 END AS member_only
            FROM resources r LEFT JOIN places p ON p.id = r.parent_place_id
            LEFT JOIN short_links l ON l.target_key = CONVERT(SHA2(CONCAT('resource:', r.id), 256) USING ascii) COLLATE ascii_bin
            WHERE r.is_active = 1 AND (COALESCE(r.parent_place_id, 0) = 0 OR ($visible))
              AND $match AND r.slug <> ''
            ORDER BY $order LIMIT 24";
    }
    $stmt = $db->prepare($sql);
    $stmt->execute($byNumber ? [$entityId] : [$contains, $prefix]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}
