<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
moderation_require_admin();

header('Location: /pad-us-sync.php', true, 302);
exit;
