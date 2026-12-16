<?php

declare(strict_types=1);

// Older links now open the Sites tab of the unified moderation queue.
require_once dirname(__DIR__) . '/app/bootstrap.php';
moderation_require_admin();

$location = '/submissions.php?tab=sites';
header('Location: ' . $location, true, ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? 307 : 302);
exit;
