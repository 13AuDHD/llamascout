<?php

declare(strict_types=1);

function llama_error_ensure_table(PDO $db): void
{
    /*
     * Database schema belongs to deployment/migration work.
     */

    $requiredColumns = [
        'id',
        'reference_code',
        'severity',
        'exception_class',
        'message',
        'action',
        'request_method',
        'request_path',
        'user_id',
        'file_path',
        'line_number',
        'trace',
        'context_json',
        'signature_hash',
        'occurrence_count',
        'first_seen_at',
        'last_seen_at',
        'resolution_status',
        'resolved_at',
        'resolved_by',
        'created_at',
    ];

    $placeholders = implode(
        ',',
        array_fill(
            0,
            count($requiredColumns),
            '?'
        )
    );

    $stmt = $db->prepare(
        'SELECT COLUMN_NAME
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = ?
           AND COLUMN_NAME IN (' . $placeholders . ')'
    );

    $stmt->execute(
        array_merge(
            ['application_errors'],
            $requiredColumns
        )
    );

    $foundColumns = $stmt->fetchAll(
        PDO::FETCH_COLUMN
    ) ?: [];

    if (
        count(
            array_diff(
                $requiredColumns,
                array_map(
                    'strval',
                    $foundColumns
                )
            )
        ) > 0
    ) {
        throw new RuntimeException(
            'Application error storage is not initialized.'
        );
    }
}

function llama_error_retention_days(PDO $db): int
{
    try {
        $stmt = $db->prepare(
            'SELECT setting_value
             FROM site_settings
             WHERE setting_key = ?
             LIMIT 1'
        );
        $stmt->execute(['error_log_retention_days']);
        $value = $stmt->fetchColumn();

        if ($value === false || !is_numeric((string) $value)) {
            return 180;
        }

        return max(30, min(3650, (int) $value));
    } catch (Throwable $exception) {
        return 180;
    }
}

function llama_error_cleanup_resolved(PDO $db, ?int $retentionDays = null): int
{
    llama_error_ensure_table($db);
    $days = $retentionDays ?? llama_error_retention_days($db);
    $days = max(30, min(3650, $days));

    $stmt = $db->prepare(
        'DELETE FROM application_errors
         WHERE resolution_status = "resolved"
           AND COALESCE(resolved_at, last_seen_at, created_at)
               < (UTC_TIMESTAMP() - INTERVAL ' . $days . ' DAY)'
    );
    $stmt->execute();

    return $stmt->rowCount();
}

function llama_error_maybe_cleanup(PDO $db): void
{
    try {
        $stmt = $db->prepare(
            'SELECT setting_value
             FROM site_settings
             WHERE setting_key = ?
             LIMIT 1'
        );
        $stmt->execute(['error_log_last_cleanup_at']);
        $lastCleanup = $stmt->fetchColumn();

        if (is_string($lastCleanup) && $lastCleanup !== '') {
            try {
                $lastTs = (
                    new DateTimeImmutable(
                        $lastCleanup,
                        new DateTimeZone('UTC')
                    )
                )->getTimestamp();
            } catch (Throwable) {
                $lastTs = null;
            }

            if (
                $lastTs !== null
                && $lastTs >= time() - 86400
            ) {
                return;
            }
        }

        llama_error_cleanup_resolved($db);

        $upsert = $db->prepare(
            'INSERT INTO site_settings (setting_key, setting_value)
             VALUES (?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
        );
        $upsert->execute([
            'error_log_last_cleanup_at',
            gmdate('Y-m-d H:i:s'),
        ]);
    } catch (Throwable $exception) {
        // Cleanup must never interfere with recording the original error.
    }
}

function llama_error_reference(): string
{
    try {
        return 'LS-' . strtoupper(bin2hex(random_bytes(4)));
    } catch (Throwable $exception) {
        return 'LS-' . strtoupper(substr(hash('sha256', uniqid('', true)), 0, 8));
    }
}

function llama_error_request_path(): string
{
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');

    if ($uri === '') {
        return '';
    }

    $path = parse_url($uri, PHP_URL_PATH);

    return is_string($path)
        ? mb_substr($path, 0, 500)
        : '';
}

function llama_error_user_id(): ?int
{
    $userId = (int) ($_SESSION['user_id'] ?? 0);
    return $userId > 0 ? $userId : null;
}

function llama_error_sanitize_context(array $context): array
{
    $blocked = [
        'password', 'passwd', 'token', 'secret', 'authorization',
        'cookie', 'session', 'csrf', 'card', 'cvc', 'stripe',
        'api_key', 'apikey', 'key',
    ];

    $clean = [];

    foreach ($context as $key => $value) {
        $keyString = (string) $key;
        $normalized = strtolower($keyString);

        $sensitive = false;
        foreach ($blocked as $needle) {
            if (str_contains($normalized, $needle)) {
                $sensitive = true;
                break;
            }
        }

        if ($sensitive) {
            $clean[$keyString] = '[redacted]';
            continue;
        }

        if (is_array($value)) {
            $clean[$keyString] = llama_error_sanitize_context($value);
        } elseif (is_scalar($value) || $value === null) {
            $clean[$keyString] = $value;
        } elseif ($value instanceof Stringable) {
            $clean[$keyString] = (string) $value;
        } else {
            $clean[$keyString] = '[' . get_debug_type($value) . ']';
        }
    }

    return $clean;
}

function llama_error_signature(
    Throwable $exception,
    ?string $action,
    string $severity,
    string $path
): string {
    $parts = [
        strtolower(trim($severity)),
        get_class($exception),
        trim($exception->getMessage()),
        trim((string) $action),
        trim($path),
        $exception->getFile(),
        (string) $exception->getLine(),
    ];

    return hash('sha256', implode("\n", $parts));
}

/**
 * Record an exception in application_errors.
 *
 * Returns the LS reference only when persistence actually succeeded.
 * A null return means the database logger itself failed; the original error
 * and the attempted reference are still written to the PHP/server error log.
 */
function llama_log_exception(
    Throwable $exception,
    ?string $action = null,
    array $context = [],
    string $severity = 'error'
): ?string {
    $candidateReference = llama_error_reference();
    $reference = $candidateReference;
    $persisted = false;

    $method = mb_substr((string) ($_SERVER['REQUEST_METHOD'] ?? ''), 0, 12);
    $path = llama_error_request_path();
    $userId = llama_error_user_id();
    $context = llama_error_sanitize_context($context);
    $signature = llama_error_signature($exception, $action, $severity, $path);

    // When opening the primary connection just failed, do not immediately
    // try the same connection again from the exception handler.
    if (!function_exists('llama_database_primary_connection_failed')
        || !llama_database_primary_connection_failed()) try {
        $db = db();
        llama_error_ensure_table($db);

        $existingStmt = $db->prepare(
            'SELECT id, reference_code
             FROM application_errors
             WHERE signature_hash = ?
               AND resolution_status = "open"
             ORDER BY id DESC
             LIMIT 1'
        );
        $existingStmt->execute([$signature]);
        $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);

        if ($existing) {
            $reference = (string) $existing['reference_code'];

            $updateStmt = $db->prepare(
                'UPDATE application_errors
                 SET occurrence_count = occurrence_count + 1,
                     last_seen_at = UTC_TIMESTAMP()
                 WHERE id = ?'
            );
            $updateStmt->execute([(int) $existing['id']]);

            $persisted = true;
        } else {
            $stmt = $db->prepare(
                'INSERT INTO application_errors
                    (reference_code, severity, exception_class, message, action,
                     request_method, request_path, user_id, file_path, line_number,
                     trace, context_json, signature_hash, occurrence_count,
                     first_seen_at, last_seen_at)
                 VALUES
                    (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())'
            );

            $contextJson = $context
                ? json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                : null;

            $stmt->execute([
                $reference,
                mb_substr($severity, 0, 20),
                mb_substr(get_class($exception), 0, 190),
                $exception->getMessage(),
                $action !== null ? mb_substr($action, 0, 190) : null,
                $method !== '' ? $method : null,
                $path !== '' ? $path : null,
                $userId,
                mb_substr($exception->getFile(), 0, 500),
                max(0, $exception->getLine()),
                $exception->getTraceAsString(),
                $contextJson !== false ? $contextJson : null,
                $signature,
            ]);

            $persisted = true;
        }

        llama_error_maybe_cleanup($db);
    } catch (Throwable $loggingFailure) {
        /*
         * Keep one correlation ID in the host/PHP log even though it was not
         * successfully stored in application_errors.
         */
        error_log(
            '[error-logger-failure] attempted_reference='
            . $candidateReference
            . ' '
            . get_class($loggingFailure)
            . ': '
            . $loggingFailure->getMessage()
        );
    }

    $serverLine = sprintf(
        '[%s] %s stored=%s %s user=%s path=%s action=%s %s: %s in %s:%d',
        $severity,
        $persisted
            ? $reference
            : $candidateReference,
        $persisted
            ? 'yes'
            : 'no',
        gmdate('c'),
        $userId !== null ? (string) $userId : '-',
        $path !== '' ? $path : '-',
        $action !== null && $action !== '' ? $action : '-',
        get_class($exception),
        $exception->getMessage(),
        $exception->getFile(),
        $exception->getLine()
    );

    error_log($serverLine);

    return $persisted
        ? $reference
        : null;
}

function llama_log_caught_exception(
    Throwable $exception,
    ?string $action = null,
    array $context = [],
    array $expectedClasses = []
): ?string {
    /*
     * PDOException extends RuntimeException.
     *
     * RuntimeException is commonly listed as an expected class for
     * validation and workflow errors, but database failures must never
     * be silently treated as expected application behavior.
     */
    if ($exception instanceof PDOException) {
        return llama_log_exception(
            $exception,
            $action,
            $context
        );
    }

    foreach ($expectedClasses as $className) {
        if (
            is_string($className)
            && $className !== ''
            && $exception instanceof $className
        ) {
            return null;
        }
    }

    return llama_log_exception(
        $exception,
        $action,
        $context
    );
}

function llama_error_message_with_reference(
    string $message,
    ?string $reference
): string {
    if ($reference === null || $reference === '') {
        return $message;
    }

    return rtrim($message) . ' Error reference: ' . $reference;
}

function llama_error_report_url(string $reference): string
{
    return 'https://llamascout.com/contact.php?error='
        . rawurlencode($reference);
}

function llama_error_public_response(?string $reference): never
{
    if (!headers_sent()) {
        http_response_code(500);
        header('Cache-Control: no-store, max-age=0');
    }

    $path = llama_error_request_path();
    $isApi = str_starts_with($path, '/api/');
    $persisted =
        is_string($reference)
        && $reference !== '';

    if ($isApi) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }

        $payload = [
            'error' => 'Something went wrong.',
            'logged' => $persisted,
        ];

        if ($persisted) {
            $payload['reference'] = $reference;
            $payload['report_url'] =
                llama_error_report_url($reference);
        }

        echo json_encode(
            $payload,
            JSON_UNESCAPED_SLASHES
            | JSON_UNESCAPED_UNICODE
        );

        exit;
    }

    $safeReference =
        $persisted
            ? htmlspecialchars(
                $reference,
                ENT_QUOTES,
                'UTF-8'
            )
            : '';

    $safeReportUrl =
        $persisted
            ? htmlspecialchars(
                llama_error_report_url($reference),
                ENT_QUOTES,
                'UTF-8'
            )
            : '';

    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>Something went wrong | Llama Scout</title>'
        . '<style>'
        . ':root{color-scheme:dark}'
        . '*{box-sizing:border-box}'
        . 'body{font-family:system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;background:#111;color:#f5f5f5;margin:0;padding:24px}'
        . 'main{max-width:680px;margin:10vh auto;background:#1c1c1c;border:1px solid #333;border-radius:18px;padding:30px}'
        . 'h1{margin:0 0 14px;font-size:clamp(1.8rem,5vw,2.5rem)}'
        . 'p{line-height:1.6;color:#d8d8d8}'
        . 'code{display:inline-block;background:#0d0d0d;padding:5px 9px;border-radius:7px;color:#fff;font-weight:700}'
        . '.actions{display:flex;flex-wrap:wrap;gap:12px;margin-top:26px}'
        . '.button{display:inline-flex;align-items:center;justify-content:center;min-height:44px;padding:11px 17px;border:1px solid #4b4b4b;border-radius:10px;background:#292929;color:#fff;text-decoration:none;font-weight:700}'
        . '.button.primary{background:#f3f1e8;color:#172822;border-color:#f3f1e8}'
        . '.note{margin-top:22px;font-size:.88rem;color:#aaa}'
        . '@media(prefers-reduced-motion:reduce){*{scroll-behavior:auto!important}}'
        . '</style></head><body><main>'
        . '<h1>Something went wrong.</h1>';

    if ($persisted) {
        echo '<p>Llama Scout recorded the error so it can be investigated.</p>'
            . '<p>Error reference: <code>'
            . $safeReference
            . '</code></p>'
            . '<div class="actions">'
            . '<a class="button primary" href="'
            . $safeReportUrl
            . '">Report this error</a>'
            . '<a class="button" href="https://llamascout.com/">Return to Llama Scout</a>'
            . '</div>'
            . '<p class="note">Reporting the error opens a support ticket with this reference already attached. You only need to describe what you were doing when it happened.</p>';
    } else {
        echo '<p>The application error log could not save this error.</p>'
            . '<p>The failure was written to the server error log instead. No Llama Scout error reference was created.</p>'
            . '<div class="actions">'
            . '<a class="button primary" href="https://llamascout.com/contact.php">Contact support</a>'
            . '<a class="button" href="https://llamascout.com/">Return to Llama Scout</a>'
            . '</div>'
            . '<p class="note">If this keeps happening, include what you were doing and the approximate time so the server log can be checked.</p>';
    }

    echo '</main></body></html>';

    exit;
}

function llama_error_register_handlers(): void
{
    static $registered = false;

    if ($registered) {
        return;
    }

    $registered = true;

    set_exception_handler(
        static function (Throwable $exception): void {
            $reference = llama_log_exception(
                $exception,
                'uncaught_exception'
            );

            llama_error_public_response(
                $reference
            );
        }
    );

    register_shutdown_function(
        static function (): void {
            $last = error_get_last();

            if (!$last) {
                return;
            }

            $fatalTypes = [
                E_ERROR,
                E_PARSE,
                E_CORE_ERROR,
                E_COMPILE_ERROR,
                E_USER_ERROR,
            ];

            if (
                !in_array(
                    (int) (
                        $last['type']
                        ?? 0
                    ),
                    $fatalTypes,
                    true
                )
            ) {
                return;
            }

            $exception = new ErrorException(
                (string) (
                    $last['message']
                    ?? 'Fatal PHP error'
                ),
                0,
                (int) (
                    $last['type']
                    ?? E_ERROR
                ),
                (string) (
                    $last['file']
                    ?? ''
                ),
                (int) (
                    $last['line']
                    ?? 0
                )
            );

            $reference = llama_log_exception(
                $exception,
                'fatal_shutdown',
                [],
                'fatal'
            );

            if (!headers_sent()) {
                llama_error_public_response(
                    $reference
                );
            }
        }
    );
}
