<?php

declare(strict_types=1);

function admin_points_policy_definitions(): array
{
    return [
        'place_checkin' => [
            'group' => 'Other Contributions',
            'label' => 'Place Check In',
            'description' =>
                'Points awarded for a successful geofenced on-site Place check-in.',
        ],
    ];
}
function admin_points_policy_rows(PDO $db): array
{
    $definitions =
        admin_points_policy_definitions();

    $stmt =
        $db->query(
            'SELECT
                policy_key,
                points_value,
                description,
                updated_by
             FROM points_policy'
        );

    $stored = [];

    foreach (
        $stmt->fetchAll(PDO::FETCH_ASSOC)
        ?: []
        as $row
    ) {
        $stored[
            (string) $row['policy_key']
        ] = $row;
    }

    $rows = [];

    foreach (
        $definitions
        as $key => $definition
    ) {
        if (!isset($stored[$key])) {
            throw new RuntimeException(
                'Points policy setting "' .
                $key .
                '" is not configured. Run the Points policy migration.'
            );
        }

        $row =
            $stored[$key];

        $row['label'] =
            (string) $definition['label'];

        $row['group'] =
            (string) $definition['group'];

        $row['description'] =
            (string) $definition['description'];

        $rows[] = $row;
    }

    return $rows;
}

function admin_points_policy_groups(
    PDO $db
): array {
    $groups = [];

    foreach (
        admin_points_policy_rows($db)
        as $row
    ) {
        $groups[
            (string) $row['group']
        ][] = $row;
    }

    return $groups;
}

function admin_points_manual_adjustment_users(PDO $db): array
{
    $sql = 'SELECT u.id, u.username, u.display_name, u.status,
                   COALESCE(t.points_total, 0) AS points_total
            FROM users u
            LEFT JOIN (SELECT user_id, SUM(points) AS points_total FROM points_ledger GROUP BY user_id) t
              ON t.user_id = u.id
            WHERE u.anonymized_at IS NULL
            ORDER BY COALESCE(NULLIF(u.display_name, ""), NULLIF(u.username, ""), CONCAT("Member #", u.id)), u.id';
    return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function admin_points_top_members(PDO $db, int $limit = 10): array
{
    $limit = max(1, min(50, $limit));
    $sql = 'SELECT u.id, u.username, u.display_name, t.points_total
            FROM users u JOIN (
                SELECT user_id, SUM(points) AS points_total FROM points_ledger GROUP BY user_id
                HAVING SUM(points) > 0
            ) t ON t.user_id = u.id
            WHERE u.status = "active" AND u.anonymized_at IS NULL
            ORDER BY t.points_total DESC, u.id ASC LIMIT ' . $limit;
    return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function admin_points_member_summary(PDO $db, int $userId): ?array
{
    if ($userId < 1) return null;
    $stmt = $db->prepare('SELECT u.id, u.username, u.display_name, u.status,
            (SELECT COALESCE(SUM(points), 0) FROM points_ledger WHERE user_id = u.id) AS points_total,
            (SELECT COUNT(*) FROM points_ledger WHERE user_id = u.id) AS entry_count
            FROM users u WHERE u.id = ?');
    $stmt->execute([$userId]);
    $member = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($member) return $member;
    $stmt = $db->prepare('SELECT COALESCE(SUM(points), 0) AS points_total, COUNT(*) AS entry_count FROM points_ledger WHERE user_id = ?');
    $stmt->execute([$userId]);
    $totals = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$totals || (int) $totals['entry_count'] < 1) return null;
    return $totals + ['id' => $userId, 'username' => '', 'display_name' => 'Former Llama Scout Member', 'status' => 'deleted'];
}

function admin_points_entry_count(PDO $db, ?int $userId = null): int
{
    if ($userId === null) return (int) $db->query('SELECT COUNT(*) FROM points_ledger')->fetchColumn();
    $stmt = $db->prepare('SELECT COUNT(*) FROM points_ledger WHERE user_id = ?');
    $stmt->execute([$userId]);
    return (int) $stmt->fetchColumn();
}

function admin_points_recent(PDO $db, int $limit = 100, ?int $userId = null, int $offset = 0): array
{
    $limit = max(1, min(250, $limit));
    $offset = max(0, $offset);
    $sql = 'SELECT pl.*,
            COALESCE(NULLIF(u.display_name, ""), NULLIF(u.username, ""), "Former Llama Scout Member") AS member_name,
            u.username,
            COALESCE(t.points_total,0) AS member_points_total,
            ' . admin_user_profile_image_sql('u') . ' AS profile_image_src,
            COALESCE(NULLIF(actor.display_name, ""), NULLIF(actor.username, ""), "System") AS awarded_by_name
            FROM points_ledger pl
            LEFT JOIN users u ON u.id = pl.user_id
            LEFT JOIN users actor ON actor.id = pl.awarded_by
            LEFT JOIN (SELECT user_id, SUM(points) AS points_total FROM points_ledger GROUP BY user_id) t
                ON t.user_id = pl.user_id'
            . ($userId === null ? '' : ' WHERE pl.user_id = ?')
            . ' ORDER BY pl.created_at DESC, pl.id DESC LIMIT ' . $limit . ' OFFSET ' . $offset;
    $stmt = $db->prepare($sql);
    $stmt->execute($userId === null ? [] : [$userId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function admin_points_save_policy(
    PDO $db,
    int $actorUserId,
    array $values
): void {
    if (
        !admin_users_current_is_owner(
            $db,
            $actorUserId
        )
    ) {
        throw new RuntimeException(
            'Only an Owner can change the points policy.'
        );
    }

    $definitions =
        admin_points_policy_definitions();

    $stmt =
        $db->prepare(
            'UPDATE points_policy
             SET
                points_value = ?,
                updated_by = ?
             WHERE policy_key = ?'
        );

    $saved = [];

    foreach (
        $definitions
        as $key => $definition
    ) {
        if (
            !array_key_exists(
                $key,
                $values
            )
        ) {
            continue;
        }

        $value =
            max(
                0,
                (int) $values[$key]
            );

        $stmt->execute([
            $value,
            $actorUserId,
            $key,
        ]);

        if ($stmt->rowCount() < 1) {
            $check =
                $db->prepare(
                    'SELECT 1
                     FROM points_policy
                     WHERE policy_key = ?
                     LIMIT 1'
                );

            $check->execute([$key]);

            if (!$check->fetchColumn()) {
                throw new RuntimeException(
                    'Points policy setting "' .
                    $key .
                    '" is missing.'
                );
            }
        }

        $saved[$key] = $value;
    }

    admin_users_audit(
        $db,
        $actorUserId,
        null,
        'points.policy_updated',
        'Updated sitewide points policy.',
        $saved
    );
}

function admin_points_manual_adjustment(
    PDO $db,
    int $actorUserId,
    int $userId,
    int $points,
    string $reason
): int {
    if (
        !admin_users_current_is_owner(
            $db,
            $actorUserId
        )
    ) {
        throw new RuntimeException(
            'Only an Owner can make manual point adjustments.'
        );
    }

    if ($points === 0) {
        throw new RuntimeException(
            'Adjustment cannot be zero points.'
        );
    }

    $reason = trim($reason);

    if (mb_strlen($reason) < 8) {
        throw new RuntimeException(
            'Enter a clear reason for the adjustment.'
        );
    }

    $user =
        admin_users_get(
            $db,
            $userId
        );

    if (!$user) {
        throw new RuntimeException(
            'User account not found.'
        );
    }

    $ledgerId =
        llama_points_record(
            $db,
            $userId,
            $points,
            'manual_adjustment',
            null,
            $reason,
            $actorUserId,
            null
        );

    admin_users_audit(
        $db,
        $actorUserId,
        $userId,
        'points.manual_adjustment',
        ($points > 0 ? 'Added ' : 'Removed ') .
            number_format(abs($points)) .
            ' points.',
        [
            'points' => $points,
            'reason' => $reason,
            'ledger_id' => $ledgerId,
        ]
    );

    return $ledgerId;
}
