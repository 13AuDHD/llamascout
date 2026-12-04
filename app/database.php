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

/**
 * Dedicated cutover lock, not the ordinary maintenance mode (which allows
 * Admin bypass). Every new primary DB connection, including workers that
 * do not load bootstrap, must check this before using application data.
 * Only the authenticated migration console defines the local exception.
 */
function llama_rating_cutover_gate(PDO $connection): void
{
    if (defined('LLAMA_RATING_CUTOVER_CONSOLE') && LLAMA_RATING_CUTOVER_CONSOLE === true) return;
    try {
        $stmt=$connection->prepare('SELECT setting_value FROM site_settings WHERE setting_key=?');
        $stmt->execute(['rating_scale_migration_lock']);
        $locked=$stmt->fetchColumn();
    } catch (PDOException $e) {
        // A fresh installation can precede creation of site_settings.
        if ($e->getCode()==='42S02') return;
        throw $e;
    }
    if ($locked!==false && $locked!==null && (string)$locked!=='0') {
        if (PHP_SAPI!=='cli') {
            http_response_code(503);
            header('Cache-Control: no-store');
            header('Content-Type: text/plain; charset=UTF-8');
        }
        exit('Llama Scout is temporarily offline for the rating scale migration.');
    }
}

function db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $pdo =
        llama_database_connection(
            (array) (
                llama_config()['database']
                ?? []
            ),
            'Primary'
        );

    llama_rating_cutover_gate($pdo);
    return $pdo;
}


/* =========================================================
   CELL COVERAGE DATABASE
   ========================================================= */

function cell_db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $pdo =
        llama_database_connection(
            (array) (
                llama_config()['cell_database']
                ?? []
            ),
            'Cell coverage'
        );

    return $pdo;
}


/* =========================================================
   REFERENCE DATABASE
   ========================================================= */

function reference_db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $pdo =
        llama_database_connection(
            (array) (
                llama_config()['reference_database']
                ?? []
            ),
            'Reference'
        );

    return $pdo;
}


/* =========================================================
   RIDB DATABASE

   Recreation.gov / Recreation Information Database source
   records live in their own database so imported federal
   reference data never has to be mixed into the primary
   Llama Scout application database.
   ========================================================= */

function ridb_db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $pdo =
        llama_database_connection(
            (array) (
                llama_config()['ridb_database']
                ?? []
            ),
            'RIDB'
        );

    return $pdo;
}
