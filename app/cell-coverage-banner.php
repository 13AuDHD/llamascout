<?php
declare(strict_types=1);

/** Store a non-sensitive display flag outside the web root. */
function llama_cell_banner_cache_path(): string
{
    return dirname(__DIR__,2).'/private/cell-banner-cache.json';
}

function llama_cell_banner_cache_read(string $path,int $now,int $ttl=60): ?bool
{
    if (!is_file($path)) return null;
    $raw = @file_get_contents($path);
    if ($raw === false) return null;
    $data = json_decode($raw,true);
    if (!is_array($data) || !is_bool($data['enabled'] ?? null)
        || !is_int($data['checked_at'] ?? null) || $data['checked_at'] > $now
        || $now-$data['checked_at'] >= $ttl) return null;
    return $data['enabled'];
}

function llama_cell_banner_cache_write(string $path,bool $enabled,int $now): void
{
    $dir = dirname($path);
    if (!is_dir($dir) || !is_writable($dir)) return;
    $tmp = @tempnam($dir,'cell-banner-');
    if ($tmp === false) return;
    try {
        if (@file_put_contents($tmp,json_encode(['enabled'=>$enabled,'checked_at'=>$now],JSON_THROW_ON_ERROR)) !== false) {
            @rename($tmp,$path);
        }
    } finally {
        if (is_file($tmp)) @unlink($tmp);
    }
}

function llama_cell_banner_cache_invalidate(): void
{
    $path = llama_cell_banner_cache_path();
    $lock = @fopen($path.'.lock','c');
    if ($lock === false) {
        if (is_file($path)) @unlink($path);
        return;
    }
    try {
        if (flock($lock,LOCK_EX)) {
            if (is_file($path)) @unlink($path);
        }
    } finally { fclose($lock); }
}

function llama_cell_coverage_update_banner_enabled(): bool
{
    $path = llama_cell_banner_cache_path();
    $cached = llama_cell_banner_cache_read($path,time());
    if ($cached !== null) return $cached;
    // One refresh at a time; concurrent visitors may use a briefly stale flag
    // instead of all opening a second database connection.
    $lock = @fopen($path.'.lock','c');
    if ($lock !== false && !flock($lock,LOCK_EX|LOCK_NB)) {
        fclose($lock);
        return llama_cell_banner_cache_read($path,time(),300) ?? false;
    }
    try {
        $cached = llama_cell_banner_cache_read($path,time());
        if ($cached !== null) return $cached;
        $db = cell_db();
        $table = $db->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?");
        $table->execute(['cell_coverage_v2_settings']);
        if ((int)$table->fetchColumn() !== 1) return false;
        $stmt = $db->prepare("SELECT setting_value FROM cell_coverage_v2_settings WHERE setting_key=? LIMIT 1");
        $stmt->execute(['map_update_banner_enabled']);
        $enabled = (string)($stmt->fetchColumn() ?: '0') === '1';
        llama_cell_banner_cache_write($path,$enabled,time());
        return $enabled;
    } catch (Throwable $exception) {
        if (function_exists('llama_log_caught_exception')) llama_log_caught_exception($exception,'cell_coverage.public_banner');
        return llama_cell_banner_cache_read($path,time(),300) ?? false;
    } finally {
        if ($lock !== false) fclose($lock);
    }
}
