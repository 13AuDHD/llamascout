<?php
declare(strict_types=1);

/** The public Place readers must continue to hide unlisted records. This
 * narrow editor-only lookup is available exclusively to verified site admins
 * and owners (whose Admin role is inherited). Archived/removed/draft Places
 * deliberately remain outside this exception. The ordinary save endpoint
 * still independently enforces Complete Access, permissions and CSRF. */
function llama_place_map_unlisted_admin(PDO $db, string $slug, ?array $user): ?array
{
    $userId = (int)($user['id'] ?? 0);
    if ($slug === '' || $userId < 1 || !is_email_verified($user)
        || !user_is_admin($userId) || !llama_contributor_can($db,$userId,'field_report')) {
        return null;
    }
    $stmt = $db->prepare('SELECT id, slug, name, type, status, latitude, longitude
        FROM places WHERE slug = ? AND status = "unlisted" LIMIT 1');
    $stmt->execute([$slug]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}
