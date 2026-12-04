<?php

declare(strict_types=1);

function llama_config(): array
{
    static $config = null;

    if ($config !== null) {
        return $config;
    }

    $configPath = dirname(__DIR__, 2) . '/private/config.php';

    if (!is_file($configPath)) {
        throw new RuntimeException(
            'Private Llama Scout configuration is missing.'
        );
    }

    $config = require $configPath;

    if (
        !is_array($config) ||
        empty($config['database'])
    ) {
        throw new RuntimeException(
            'Private Llama Scout configuration is invalid.'
        );
    }

    return $config;
}

function llama_database_connection(
    array $database,
    string $label
): PDO {
    if (
        trim(
            (string) (
                $database['name']
                ?? ''
            )
        ) === ''
    ) {
        throw new RuntimeException(
            $label . ' database configuration is missing.'
        );
    }

    $dsn = sprintf(
        'mysql:host=%s;dbname=%s;charset=utf8mb4',
        $database['host'] ?? 'localhost',
        $database['name'] ?? ''
    );

    $pdo = new PDO(
        $dsn,
        $database['user'] ?? '',
        $database['password'] ?? '',
        [
            PDO::ATTR_ERRMODE =>
                PDO::ERRMODE_EXCEPTION,

            PDO::ATTR_DEFAULT_FETCH_MODE =>
                PDO::FETCH_ASSOC,

            PDO::ATTR_EMULATE_PREPARES =>
                false,
        ]
    );

    $pdo->exec(
        "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "SET time_zone = '+00:00'"
    );

    return $pdo;
}

/** Request-local, nonpersistent PDO handles. Never share across requests. */
function &llama_database_handles(): array
{
    static $handles = [];
    return $handles;
}

function llama_database_primary_connection_failed(?bool $failed=null): bool
{
    static $state = false;
    if ($failed !== null) $state = $failed;
    return $state;
}

function llama_database_handle(string $key,string $label): PDO
{
    $handles =& llama_database_handles();
    if (isset($handles[$key])) return $handles[$key];
    try {
        $pdo = llama_database_connection((array)(llama_config()[$key] ?? []),$label);
    } catch (Throwable $e) {
        if ($key === 'database') llama_database_primary_connection_failed(true);
        throw $e;
    }
    if ($key === 'database') llama_database_primary_connection_failed(false);
    return $handles[$key] = $pdo;
}

function db(): PDO { return llama_database_handle('database','Primary'); }
function cell_db(): PDO { return llama_database_handle('cell_database','Cell coverage'); }
function reference_db(): PDO { return llama_database_handle('reference_database','Reference'); }
function ridb_db(): PDO { return llama_database_handle('ridb_database','RIDB'); }

/** Drop idle secondary references before long external research waits.
 * Any caller-owned PDO/statement stays alive; never disconnect a transaction.
 * The primary connection remains with the calling request.
 */
function llama_database_release_idle_secondaries(): void
{
    $handles =& llama_database_handles();
    foreach (['cell_database','reference_database','ridb_database'] as $key) {
        if (isset($handles[$key]) && !$handles[$key]->inTransaction()) unset($handles[$key]);
    }
}

/**
 * Execute an external wait without retaining the request's idle primary PDO.
 * The caller and every forwarding layer must share the same variable by
 * reference, and the callback must not capture the old PDO or a statement.
 * Unpooled caller-owned connections and active transactions are not detached.
 * A failed reconnect leaves the caller's variable null: never retry a paid
 * request merely because the subsequent database connection failed.
 */
function llama_database_wait_without_idle_primary(
    PDO &$connection,
    callable $wait,
    ?callable $reconnect = null
): mixed {
    $handles =& llama_database_handles();
    if (($handles['database'] ?? null) !== $connection || $connection->inTransaction()) {
        return $wait();
    }
    unset($handles['database']);
    $connection = null;
    try {
        return $wait();
    } finally {
        $connection = $reconnect === null ? db() : $reconnect();
    }
}
