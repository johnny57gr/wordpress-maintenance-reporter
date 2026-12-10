<?php
declare(strict_types=1);
namespace JPTC\MaintenanceReporter;

/** Private metadata only. One atomic checkpoint and one bounded replacement; no DB write amplification. */
final class CompatibleState
{
    public const KEY = 'mr_compatible_job_v1';
    public const LIMIT = 6291456;
    private static function normal(string $path): string { return rtrim(str_replace('\\', '/', $path), '/'); }
    private static function directory(bool $create = false): ?string
    {
        if (!defined('DB_NAME')) {
            if (!$create) { return null; }
            throw new \RuntimeException('Private checkpoint directory unavailable.');
        }
        $base = defined('MAINTENANCE_REPORTER_PRIVATE_STATE_DIR') ? MAINTENANCE_REPORTER_PRIVATE_STATE_DIR : sys_get_temp_dir();
        if (!is_string($base) || ($real = realpath($base)) === false || !is_dir($real)) { throw new \RuntimeException('Private checkpoint directory unavailable.'); }
        $base = self::normal($real);
        foreach ([ABSPATH, $_SERVER['DOCUMENT_ROOT'] ?? ABSPATH] as $web) {
            $web = realpath($web);
            if ($web !== false && str_starts_with(strtolower($base) . '/', strtolower(self::normal($web)) . '/')) { throw new \RuntimeException('Private checkpoint directory must be outside the web root.'); }
        }
        // On Windows, default temp must belong to this user's profile; public Windows/Temp is refused.
        if (PHP_OS_FAMILY === 'Windows' && !defined('MAINTENANCE_REPORTER_PRIVATE_STATE_DIR')) {
            $profile = realpath((string) getenv('LOCALAPPDATA'));
            if ($profile === false || !str_starts_with(strtolower($base) . '/', strtolower(self::normal($profile)) . '/')) { throw new \RuntimeException('Private checkpoint directory unavailable.'); }
        }
        $path = $base . '/mr-compatible-' . substr(hash('sha256', DB_NAME . ':' . self::normal((string) realpath(ABSPATH))), 0, 32);
        clearstatcache(true, $path);
        if (!file_exists($path) && !is_link($path)) {
            if (!$create) { return null; }
            if (!@mkdir($path, 0700) && !is_dir($path)) { throw new \RuntimeException('Private checkpoint directory unavailable.'); }
        }
        $stat = lstat($path);
        if (!$stat || is_link($path) || !is_dir($path) || self::normal((string) realpath($path)) !== $path
            || (PHP_OS_FAMILY !== 'Windows' && ($stat['mode'] & 0077) !== 0)) { throw new \RuntimeException('Unsafe checkpoint directory.'); }
        return $path;
    }
    private static function regular(string $path): bool
    {
        clearstatcache(true, $path); $stat = @lstat($path);
        if ($stat === false) { return false; }
        if (is_link($path) || ($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1 || $stat['size'] > self::LIMIT
            || (PHP_OS_FAMILY !== 'Windows' && ($stat['mode'] & 0077) !== 0)) { throw new \RuntimeException('Unsafe checkpoint file.'); }
        return true;
    }
    public static function read(): ?array
    {
        $dir = self::directory();
        if ($dir === null || !self::regular($dir . '/checkpoint.json')) { return null; }
        $raw = file_get_contents($dir . '/checkpoint.json', false, null, 0, self::LIMIT + 1);
        if ($raw === false || strlen($raw) > self::LIMIT) { throw new \RuntimeException('Checkpoint unavailable.'); }
        $job = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($job)) { throw new \RuntimeException('Checkpoint unavailable.'); }
        return $job;
    }
    public static function save(array $job): void
    {
        $raw = json_encode($job, JSON_THROW_ON_ERROR);
        if (strlen($raw) > self::LIMIT) { throw new \RuntimeException('Checkpoint metadata limit.'); }
        $dir = self::directory(true); $next = $dir . '/checkpoint.new'; $current = $dir . '/checkpoint.json';
        if (self::regular($next) && !unlink($next)) { throw new \RuntimeException('Checkpoint cleanup unavailable.'); }
        self::regular($current);
        $h = @fopen($next, 'xb');
        if ($h === false) { throw new \RuntimeException('Checkpoint unavailable.'); }
        try {
            if (!chmod($next, 0600)) { throw new \RuntimeException('Checkpoint permissions unavailable.'); }
            for ($offset = 0; $offset < strlen($raw);) {
                $written = fwrite($h, substr($raw, $offset, 65536));
                if ($written === false || $written === 0) { throw new \RuntimeException('Checkpoint unavailable.'); }
                $offset += $written;
            }
            if (!fflush($h) || !fsync($h)) { throw new \RuntimeException('Checkpoint persistence unavailable.'); }
        } finally { fclose($h); }
        // On failure the previous checkpoint remains authoritative; a killed worker leaves at most one .new file.
        if (!rename($next, $current)) { throw new \RuntimeException('Atomic checkpoint replacement unavailable.'); }
        // Verify persisted bytes without decoding a second full inventory beside the live job/ZIP.
        $storedHash = hash_file('sha256', $current);
        if (!is_string($storedHash) || !hash_equals(hash('sha256', $raw), $storedHash)) { throw new \RuntimeException('Checkpoint unavailable.'); }
    }
    public static function remove(): void
    {
        $dir = self::directory(); if ($dir === null) { return; }
        foreach (['checkpoint.new', 'checkpoint.json'] as $name) {
            if (self::regular($dir . '/' . $name) && !unlink($dir . '/' . $name)) { throw new \RuntimeException('Checkpoint cleanup unavailable.'); }
        }
        if (!rmdir($dir)) { throw new \RuntimeException('Checkpoint directory cleanup unavailable.'); }
    }
    public static function metrics(): array
    {
        $dir = self::directory(); $sizes = [];
        if ($dir !== null) {
            foreach (['checkpoint.json', 'checkpoint.new'] as $name) {
                if (self::regular($dir . '/' . $name)) { $sizes[$name] = filesize($dir . '/' . $name); }
            }
        }
        return ['checkpoint_bytes' => $sizes['checkpoint.json'] ?? 0, 'replacement_bytes' => $sizes['checkpoint.new'] ?? 0,
            'total_bytes' => array_sum($sizes), 'hard_total_bytes' => self::LIMIT * 2, 'directory_exists' => $dir !== null];
    }
}
