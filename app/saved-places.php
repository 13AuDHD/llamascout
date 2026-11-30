<?php

declare(strict_types=1);

function saved_places_csrf_token(): string
{
    if (empty($_SESSION['saved_places_csrf'])) {
        $_SESSION['saved_places_csrf'] = bin2hex(random_bytes(32));
    }

    return (string) $_SESSION['saved_places_csrf'];
}

function saved_places_verify_csrf(string $token): bool
{
    $stored = (string) ($_SESSION['saved_places_csrf'] ?? '');

    return $stored !== ''
        && $token !== ''
        && hash_equals($stored, $token);
}

function user_has_saved_place(int $userId, int $placeId): bool
{
    $stmt = db()->prepare(
        "SELECT 1
         FROM user_saved_places
         WHERE user_id = ?
           AND place_id = ?
         LIMIT 1"
    );

    $stmt->execute([$userId, $placeId]);

    return (bool) $stmt->fetchColumn();
}

function save_place_for_user(
    int $userId,
    int $placeId,
    string $slug,
    string $name
): void {
    if (user_has_saved_place($userId, $placeId)) {
        return;
    }

    $stmt = db()->prepare(
        "INSERT INTO user_saved_places
            (user_id, place_id, place_slug_snapshot, place_name_snapshot)
         VALUES
            (?, ?, ?, ?)"
    );

    $stmt->execute([
        $userId,
        $placeId,
        $slug,
        $name,
    ]);
}

function remove_saved_place_for_user(int $userId, int $placeId): void
{
    $stmt = db()->prepare(
        "DELETE FROM user_saved_places
         WHERE user_id = ?
           AND place_id = ?"
    );

    $stmt->execute([$userId, $placeId]);
}

function remove_saved_place_record_for_user(int $userId, int $savedId): void
{
    $stmt = db()->prepare(
        "DELETE FROM user_saved_places
         WHERE id = ?
           AND user_id = ?"
    );

    $stmt->execute([$savedId, $userId]);
}

/**
 * Add a personal bookmark flag to already-authorized map rows only.
 * Never create a map row from a saved record or include another user's saves.
 */
function llama_saved_enrich_map_places(PDO $db, array $places, int $userId): array
{
    if ($userId < 1 || !$places) {
        return $places;
    }

    $stmt = $db->prepare('SELECT place_id FROM user_saved_places WHERE user_id = ? AND place_id IS NOT NULL');
    $stmt->execute([$userId]);
    $saved = array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    foreach ($places as &$place) {
        $place['is_saved'] = isset($saved[(int) ($place['id'] ?? 0)]);
    }
    unset($place);
    return $places;
}

function saved_places_for_user(int $userId): array
{
    $stmt = db()->prepare(
        "SELECT
            usp.id AS saved_id,
            usp.saved_at,
            usp.place_id,
            COALESCE(p.slug, usp.place_slug_snapshot) AS slug,
            COALESCE(p.name, usp.place_name_snapshot, usp.place_slug_snapshot, 'Saved place') AS name,
            p.status,
            p.type,
            p.city,
            p.county,
            p.state,
            p.elevation_feet,
            (
                SELECT pi.src
                FROM place_images pi
                WHERE pi.place_id = p.id
                ORDER BY pi.is_featured DESC, pi.sort_order ASC, pi.id ASC
                LIMIT 1
            ) AS featured_image
         FROM user_saved_places usp
         LEFT JOIN places p
            ON p.id = usp.place_id
         WHERE usp.user_id = ?
         ORDER BY usp.saved_at DESC, usp.id DESC"
    );

    $stmt->execute([$userId]);

    $places = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    return array_values(array_filter(
        $places,
        static fn(array $place): bool =>
            !isset($place['place_id'])
            || $place['place_id'] === null
            || !llama_place_is_member_only($place)
            || llama_place_viewer_can_read_member_only(
                (int) $place['place_id'],
                $userId
            )
    ));
}
