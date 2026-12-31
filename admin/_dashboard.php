<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/resource-submissions.php';
require_once __DIR__ . '/_support-counts.php';
require_once dirname(__DIR__) . '/app/reporting-accounts.php';

function admin_safe_count(
    PDO $db,
    string $sql
): int {
    try {
        return (int) $db->query($sql)->fetchColumn();
    } catch (Throwable $exception) {
        error_log(
            'Llama Scout admin dashboard count error: ' .
            $exception->getMessage()
        );

        return 0;
    }
}

function admin_presence_count(
    PDO $db,
    string $cutoffUtc
): int {
    try {
        $stmt =
            $db->prepare(
                "SELECT COUNT(*)
                 FROM users
                 WHERE status = 'active'
                   AND " . llama_reporting_user_condition($db) . "
                   AND last_seen_at IS NOT NULL
                   AND last_seen_at >= ?"
            );

        $stmt->execute([
            $cutoffUtc
        ]);

        return
            (int)
            $stmt->fetchColumn();

    } catch (Throwable $exception) {
        if (
            function_exists(
                'llama_log_caught_exception'
            )
        ) {
            llama_log_caught_exception(
                $exception,
                'admin.dashboard.presence_count',
                [
                    'cutoff_utc' =>
                        $cutoffUtc,
                ]
            );
        } else {
            error_log(
                'Llama Scout admin presence count error: '
                . $exception->getMessage()
            );
        }

        return 0;
    }
}


function admin_dashboard_stats(PDO $db): array
{
    $supportQueue = admin_support_queue_counts($db);
    $utc =
        new DateTimeZone(
            'UTC'
        );

    $viewerTimezone =
        new DateTimeZone(
            llama_viewer_timezone()
        );

    $nowUtc =
        new DateTimeImmutable(
            'now',
            $utc
        );

    /*
     * "Today" follows the logged-in administrator's selected
     * profile timezone, including daylight-saving changes.
     * That local midnight boundary is converted back to UTC
     * for the database query.
     */
    $todayViewer =
        new DateTimeImmutable(
            'now',
            $viewerTimezone
        );

    $todayCutoffUtc =
        $todayViewer
            ->setTime(
                0,
                0,
                0
            )
            ->setTimezone(
                $utc
            )
            ->format(
                'Y-m-d H:i:s'
            );

    $onlineCutoffUtc =
        $nowUtc
            ->modify(
                '-5 minutes'
            )
            ->format(
                'Y-m-d H:i:s'
            );

    $hourCutoffUtc =
        $nowUtc
            ->modify(
                '-1 hour'
            )
            ->format(
                'Y-m-d H:i:s'
            );


    $submissionCounts = moderation_new_submission_counts($db);
    $updateCounts = moderation_update_counts($db);

    return [
        // Entire inventory, including unpublished and restricted records.
        'total_places' => admin_safe_count(
            $db,
            "SELECT COUNT(*) FROM places"
        ),
        'total_sites' => admin_safe_count(
            $db,
            "SELECT COUNT(*) FROM place_campsites"
        ),
        'total_resources' => admin_safe_count(
            $db,
            "SELECT COUNT(*) FROM resources"
        ),
        'new_submission_counts' => $submissionCounts,
        'new_places' => array_sum($submissionCounts),

        'update_counts' => $updateCounts,
        'updates' => array_sum($updateCounts),

        'reports' => admin_safe_count(
            $db,
            "SELECT COUNT(*)
             FROM place_reports
             WHERE status IN ('open','investigating')"
        ),

        'support' => $supportQueue['tickets'],
        'support_review' => $supportQueue['review'],
        'support_total' => $supportQueue['total'],

        'errors' => admin_safe_count(
            $db,
            "SELECT COUNT(*)
             FROM application_errors
             WHERE resolution_status = 'open'"
        ),

        'scout_reviews' => admin_safe_count(
            $db,
            "SELECT COUNT(*)
             FROM scout_profiles
             WHERE status IN (
                'application_submitted',
                'pending_approval'
             )"
        ),

        'orders' => admin_safe_count(
            $db,
            "SELECT COUNT(*)
             FROM shop_orders
             WHERE payment_status = 'paid'
               AND order_status NOT IN (
                    'shipped',
                    'delivered',
                    'cancelled',
                    'canceled',
                    'refunded'
               )"
        ),

        'places' => admin_safe_count(
            $db,
            "SELECT COUNT(*)
             FROM places
             WHERE status IN ('active','featured')"
        ),

        'members' => admin_safe_count(
            $db,
            "SELECT COUNT(*)
             FROM users
             WHERE status = 'active' AND " . llama_reporting_user_condition($db)
        ),

        'paid_members' => admin_safe_count(
            $db,
            "SELECT COUNT(*)
             FROM users
             WHERE status = 'active' AND " . llama_reporting_user_condition($db) . "
               AND " . llama_reporting_live_membership_condition($db) . "
               AND membership_status IN (
                    'active',
                    'trialing'
               )"
        ),

        'online_now' =>
            admin_presence_count(
                $db,
                $onlineCutoffUtc
            ),

        'active_hour' =>
            admin_presence_count(
                $db,
                $hourCutoffUtc
            ),

        'active_today' =>
            admin_presence_count(
                $db,
                $todayCutoffUtc
            ),
    ];
}

function admin_dashboard_queue(PDO $db): array
{
    $items = [];

    try {
        $stmt = $db->query(
            "SELECT
                ps.id,
                ps.place_name AS title,
                ps.submitted_at AS occurred_at,
                COALESCE(
                    NULLIF(u.display_name, ''),
                    NULLIF(u.username, ''),
                    'Member'
                ) AS actor
             FROM place_submissions ps
             LEFT JOIN users u
                ON u.id = ps.user_id
             WHERE ps.status IN ('pending','needs-changes')
             ORDER BY ps.submitted_at DESC
             LIMIT 8"
        );

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $items[] = [
                'type' => 'New Place',
                'icon' => 'map-pin',
                'title' => (string) $row['title'],
                'meta' => 'Submitted by ' . (string) $row['actor'],
                'time' => (string) $row['occurred_at'],
                'href' => '/moderate-submission.php?id=' . (int) $row['id'],
                'action' => 'Review',
            ];
        }
    } catch (Throwable $exception) {
        error_log('Admin new-place queue error: ' . $exception->getMessage());
    }

    try {
        $stmt = $db->query(
            "SELECT
                pus.id,
                pus.proposed_changes,
                p.name AS title,
                pus.submitted_at AS occurred_at,
                COALESCE(
                    NULLIF(u.display_name, ''),
                    NULLIF(u.username, ''),
                    'Member'
                ) AS actor
             FROM place_update_submissions pus
             INNER JOIN places p
                ON p.id = pus.place_id
             LEFT JOIN users u
                ON u.id = pus.user_id
             WHERE pus.status IN ('pending','needs-changes')
             ORDER BY pus.submitted_at DESC
             LIMIT 8"
        );

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $details = moderation_update_queue_details($row);
            $items[] = [
                'type' => $details['type'],
                'icon' => 'edit',
                'title' => $details['target_label'] !== ''
                    ? $details['target_label'] . ' · ' . $row['title']
                    : (string) $row['title'],
                'meta' => 'Submitted by ' . (string) $row['actor'],
                'time' => (string) $row['occurred_at'],
                'href' => '/moderate-update.php?id=' . (int) $row['id'],
                'action' => 'Review',
            ];
        }
    } catch (Throwable $exception) {
        error_log('Admin update queue error: ' . $exception->getMessage());
    }

    try {
        $stmt = $db->query(
            "SELECT
                pr.id,
                p.name AS title,
                pr.problem_type,
                pr.created_at AS occurred_at,
                COALESCE(
                    NULLIF(u.display_name, ''),
                    NULLIF(u.username, ''),
                    'Member'
                ) AS actor
             FROM place_reports pr
             INNER JOIN places p
                ON p.id = pr.place_id
             LEFT JOIN users u
                ON u.id = pr.user_id
             WHERE pr.status IN ('open','investigating')
             ORDER BY pr.created_at DESC
             LIMIT 8"
        );

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $problem = ucwords(
                str_replace(
                    ['-', '_'],
                    ' ',
                    (string) $row['problem_type']
                )
            );

            $items[] = [
                'type' => 'Problem Report',
                'icon' => 'alert-triangle',
                'title' => (string) $row['title'],
                'meta' => $problem . ' | ' . (string) $row['actor'],
                'time' => (string) $row['occurred_at'],
                'href' => '/moderate-report.php?id=' . (int) $row['id'],
                'action' => 'Review',
            ];
        }
    } catch (Throwable $exception) {
        error_log('Admin report queue error: ' . $exception->getMessage());
    }

    try {
        $stmt = $db->query(
            "SELECT
                sr.id,
                sr.ticket_number,
                sr.subject,
                sr.category,
                sr.status,
                sr.name,
                sr.email,
                sr.error_reference,
                sr.created_at AS occurred_at
             FROM support_requests sr
             WHERE sr.status IN ('open','waiting')
             ORDER BY sr.created_at DESC
             LIMIT 8"
        );

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $ticket = trim(
                (string) ($row['ticket_number'] ?? '')
            );

            if ($ticket === '') {
                $ticket = (string) $row['id'];
            }

            $category = ucwords(
                str_replace(
                    ['-', '_'],
                    ' ',
                    (string) ($row['category'] ?? 'support')
                )
            );

            $meta =
                (string) ($row['name'] ?: $row['email'])
                . ' | '
                . $category;

            if (!empty($row['error_reference'])) {
                $meta .=
                    ' | '
                    . (string) $row['error_reference'];
            }

            $items[] = [
                'type' => 'Support Ticket',
                'icon' => 'headset',
                'title' =>
                    'Ticket #' . $ticket
                    . ' | '
                    . (string) $row['subject'],
                'meta' => $meta,
                'time' => (string) $row['occurred_at'],
                'href' =>
                    '/support.php?id='
                    . (int) $row['id'],
                'action' => 'Open',
            ];
        }
    } catch (Throwable $exception) {
        error_log(
            'Admin support queue error: '
            . $exception->getMessage()
        );
    }

    try {
        $stmt = $db->query(
            "SELECT
                so.id,
                so.order_number,
                so.customer_name,
                so.customer_email,
                so.total_cents,
                so.currency,
                COALESCE(
                    so.paid_at,
                    so.created_at
                ) AS occurred_at
             FROM shop_orders so
             WHERE so.payment_status = 'paid'
               AND so.order_status NOT IN (
                    'shipped',
                    'delivered',
                    'cancelled',
                    'canceled',
                    'refunded'
               )
             ORDER BY occurred_at DESC
             LIMIT 8"
        );

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $customer = trim(
                (string) ($row['customer_name'] ?? '')
            );

            if ($customer === '') {
                $customer = trim(
                    (string) ($row['customer_email'] ?? '')
                );
            }

            if ($customer === '') {
                $customer = 'Customer';
            }

            $items[] = [
                'type' => 'Paid Order',
                'icon' => 'package',
                'title' => (string) $row['order_number'],
                'meta' => $customer . ' | $' .
                    number_format(
                        ((int) $row['total_cents']) / 100,
                        2
                    ),
                'time' => (string) $row['occurred_at'],
                'href' => '/order.php?id=' . (int) $row['id'],
                'action' => 'Fulfill',
            ];
        }
    } catch (Throwable $exception) {
        error_log('Admin order queue error: ' . $exception->getMessage());
    }

    try {
        $stmt = $db->query(
            "SELECT
                sp.id,
                sp.status,
                COALESCE(
                    sp.application_submitted_at,
                    sp.updated_at
                ) AS occurred_at,
                COALESCE(
                    NULLIF(u.display_name, ''),
                    NULLIF(u.username, ''),
                    'Member'
                ) AS actor
             FROM scout_profiles sp
             INNER JOIN users u
                ON u.id = sp.user_id
             WHERE sp.status IN (
                    'application_submitted',
                    'pending_approval'
               )
             ORDER BY occurred_at DESC
             LIMIT 8"
        );

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $items[] = [
                'type' => 'Scout Review',
                'icon' => 'binoculars',
                'title' => (string) $row['actor'],
                'meta' => ucwords(
                    str_replace(
                        '_',
                        ' ',
                        (string) $row['status']
                    )
                ),
                'time' => (string) $row['occurred_at'],
                'href' =>
                    '/scout.php?id=' .
                    (int) $row['id'],
                'action' => 'Review',
            ];
        }
    } catch (Throwable $exception) {
        error_log('Admin scout queue error: ' . $exception->getMessage());
    }

    usort(
        $items,
        static function (array $a, array $b): int {
            return strcmp(
                (string) $b['time'],
                (string) $a['time']
            );
        }
    );

    return array_slice($items, 0, 12);
}

function admin_format_datetime(
    ?string $value
): string {
    $value = trim((string) $value);

    if ($value === '') {
        return 'Unknown time';
    }

    return llama_format_viewer_datetime(
        $value,
        'M j, Y g:i a T'
    );
}
