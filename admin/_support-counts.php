<?php

declare(strict_types=1);

/** Count unresolved tickets and unassigned mail independently for Admin. */
function admin_support_queue_counts(PDO $db): array
{
    $count = static function (string $sql) use ($db): int {
        try {
            return (int) $db->query($sql)->fetchColumn();
        } catch (Throwable $error) {
            // The inbox migration may not have run on every installation.
            return 0;
        }
    };
    $tickets = $count("SELECT COUNT(*) FROM support_requests WHERE status IN ('open', 'waiting')");
    $review = $count("SELECT COUNT(*) FROM support_inbound_messages WHERE status = 'review'");
    return ['tickets' => $tickets, 'review' => $review, 'total' => $tickets + $review];
}
