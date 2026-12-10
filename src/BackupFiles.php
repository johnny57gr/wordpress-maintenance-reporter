<?php
declare(strict_types=1);
namespace JPTC\MaintenanceReporter;

/** Fixed WordPress root; callers cannot supply download paths. No links are followed. */
final class BackupFiles
{
    public const OMIT = ['.git', '.svn', '.hg'];
    public array $excluded = [];
    public int $count = 0;
    public int $bytes = 0;
    private string $root;
    private ?string $parentConfig = null;
    public function __construct()
    {
        $root = realpath(ABSPATH);
        if ($root === false || is_link(rtrim(ABSPATH, '/\\'))) { throw new \RuntimeException('Unsafe WordPress root.'); }
        $this->root = rtrim(str_replace('\\', '/', $root), '/') . '/';
        foreach ([WP_CONTENT_DIR, WP_PLUGIN_DIR, get_theme_root(), wp_get_upload_dir()['basedir']] as $path) {
            $resolved = realpath($path);
            if ($resolved === false || !str_starts_with(str_replace('\\', '/', $resolved) . '/', $this->root)) {
                throw new \RuntimeException('External content directories require a separate backup.');
            }
        }
        if (!is_file($this->root . 'wp-config.php')) {
            $config = dirname(rtrim($this->root, '/')) . '/wp-config.php';
            if (!is_file($config) || is_link($config)) { throw new \RuntimeException('Configuration unavailable.'); }
            $this->parentConfig = $config;
        }
    }
    public static function safeName(string $name): void
    {
        if ($name === '' || !mb_check_encoding($name, 'UTF-8') || preg_match('~[\\\\:*?"<>|\x00-\x1f\x7f]~', $name)
            || str_starts_with($name, '/') || array_intersect(explode('/', $name), ['', '.', '..'])) {
            throw new \RuntimeException('Unsafe archive entry.');
        }
    }
    public function files(): \Generator
    {
        yield from $this->walk($this->root, '');
        if ($this->parentConfig !== null) { yield ['wp-config.php', $this->parentConfig]; }
    }
    /** Resumable directory inventory; checkpoint contains names/metadata only, never file data. */
    public function inventory(array &$state, int $limit = 1000): bool
    {
        $state += ['queue' => [['', 0, null]], 'entries' => [], 'directories' => [], 'excluded' => []];
        $deadline = microtime(true) + 2;
        while ($state['queue'] && $limit > 0 && microtime(true) < $deadline) {
            [$relative, $offset, $signature] = $state['queue'][0];
            if ($relative !== '') { self::safeName(rtrim($relative, '/')); }
            $path = $this->root . $relative;
            if (is_link(rtrim($path, '/')) || str_replace('\\', '/', realpath($path) ?: '') . '/' !== $path) { throw new \RuntimeException('File path changed.'); }
            $names = []; $nameBytes = 0;
            foreach (new \FilesystemIterator($path, \FilesystemIterator::SKIP_DOTS) as $entry) {
                $names[] = $entry->getFilename();
                $nameBytes += strlen($entry->getFilename());
                if (count($names) > 50000 || $nameBytes > 2097152) { throw new \RuntimeException('Inventory limit.'); }
            }
            sort($names, SORT_STRING); $hash = hash('sha256', json_encode($names, JSON_THROW_ON_ERROR));
            if ($signature !== null && $signature !== $hash) { throw new \RuntimeException('Source changed.'); }
            while ($offset < count($names) && $limit-- > 0 && microtime(true) < $deadline) {
                $base = $names[$offset++]; $name = $relative . $base; self::safeName($name);
                if (strlen($name) > 4096 || preg_match('/[. ]$/D', $base) || preg_match('/^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\.|$)/i', $base)) { throw new \RuntimeException('Unsafe archive entry.'); }
                if (in_array($base, self::OMIT, true)) { $state['excluded'][] = $name; continue; }
                $full = $this->root . $name;
                if (is_link($full) || str_replace('\\', '/', realpath($full) ?: '') !== $full) { throw new \RuntimeException('File path changed.'); }
                if (is_dir($full)) { $state['queue'][] = [$name . '/', 0, null]; }
                else {
                    $h = $this->open($name, $full);
                    try { $state['entries'][] = [$name, self::identity(fstat($h))]; } finally { fclose($h); }
                }
                if (count($state['entries']) + count($state['queue']) + count($state['directories']) > 50000) { throw new \RuntimeException('Inventory limit.'); }
            }
            if ($offset === count($names)) {
                $state['directories'][] = [$relative, $hash]; array_shift($state['queue']);
            } else { $state['queue'][0] = [$relative, $offset, $hash]; }
        }
        if ($state['queue']) { return false; }
        if ($this->parentConfig !== null) {
            $h = $this->open('wp-config.php', $this->parentConfig);
            try { $state['entries'][] = ['wp-config.php', self::identity(fstat($h))]; } finally { fclose($h); }
        }
        return true;
    }
    public static function identity(array $stat): array
    {
        return array_intersect_key($stat, array_flip(['size', 'mtime', 'ctime', 'ino', 'dev']));
    }
    public function range(string $name, array $identity, int $offset, int $length): string
    {
        $path = $name === 'wp-config.php' && $this->parentConfig !== null ? $this->parentConfig : $this->root . $name;
        $h = $this->open($name, $path);
        try {
            if (self::identity(fstat($h)) !== $identity || fseek($h, $offset) !== 0) { throw new \RuntimeException('Source changed.'); }
            $data = '';
            while (strlen($data) < $length) {
                $piece = fread($h, min(65536, $length - strlen($data)));
                if ($piece === false || $piece === '') { throw new \RuntimeException('Source changed.'); }
                $data .= $piece;
            }
            clearstatcache(true, $path);
            if (self::identity(fstat($h)) !== $identity || self::identity(stat($path)) !== $identity) { throw new \RuntimeException('Source changed.'); }
            return $data;
        } finally { fclose($h); }
    }
    /** Bounded reader for Compatible Mode; Direct Streaming's existing paths stay unchanged. */
    public function rangeChunks(string $name, array $identity, int $offset, int $length): \Generator
    {
        $path = $name === 'wp-config.php' && $this->parentConfig !== null ? $this->parentConfig : $this->root . $name;
        $h = $this->open($name, $path);
        try {
            if ($offset < 0 || $length < 0 || $offset + $length > $identity['size'] || self::identity(fstat($h)) !== $identity || fseek($h, $offset) !== 0) { throw new \RuntimeException('Source changed.'); }
            while ($length > 0) {
                $piece = fread($h, min(65536, $length));
                if ($piece === false || $piece === '') { throw new \RuntimeException('Source changed.'); }
                $length -= strlen($piece); yield $piece;
            }
            clearstatcache(true, $path);
            if (self::identity(fstat($h)) !== $identity || self::identity(stat($path)) !== $identity) { throw new \RuntimeException('Source changed.'); }
        } finally { fclose($h); }
    }
    public function checkDirectory(string $relative, string $hash): void
    {
        if ($relative !== '') { self::safeName(rtrim($relative, '/')); }
        $path = $this->root . $relative;
        if (is_link(rtrim($path, '/')) || str_replace('\\', '/', realpath($path) ?: '') . '/' !== $path) { throw new \RuntimeException('Source changed.'); }
        $names = []; $nameBytes = 0;
        foreach (new \FilesystemIterator($path, \FilesystemIterator::SKIP_DOTS) as $entry) {
            $names[] = $entry->getFilename(); $nameBytes += strlen($entry->getFilename());
            if (count($names) > 50000 || $nameBytes > 2097152) { throw new \RuntimeException('Inventory limit.'); }
        }
        sort($names, SORT_STRING);
        if (hash('sha256', json_encode($names, JSON_THROW_ON_ERROR)) !== $hash) { throw new \RuntimeException('Source changed.'); }
    }
    private function walk(string $directory, string $relative): \Generator
    {
        $iterator = new \FilesystemIterator($directory, \FilesystemIterator::SKIP_DOTS);
        foreach ($iterator as $entry) {
            $name = $relative . $entry->getFilename(); self::safeName($name);
            if (in_array($entry->getFilename(), self::OMIT, true)) {
                $this->excluded[] = $name; continue;
            }
            // realpath containment also catches Windows junctions pointing outside the root.
            $real = $entry->getRealPath();
            $canonical = $real === false ? '' : str_replace('\\', '/', $real);
            if ($entry->isLink() || $canonical !== $this->root . $name) {
                throw new \RuntimeException('Linked or changing file paths require a separate backup.');
            }
            if ($entry->isDir()) { yield from $this->walk($canonical . '/', $name . '/'); }
            elseif ($entry->isFile()) { yield [$name, $canonical]; }
            else { throw new \RuntimeException('Special files require a separate backup.'); }
        }
    }
    public function open(string $name, string $path)
    {
        self::safeName($name);
        clearstatcache(true, $path);
        $real = realpath($path);
        if (is_link($path) || $real === false || str_replace('\\', '/', $real) !== str_replace('\\', '/', $path)) { throw new \RuntimeException('File path changed.'); }
        $before = lstat($path); $stream = @fopen($path, 'rb');
        if ($stream === false) { throw new \RuntimeException('File unreadable.'); }
        $after = fstat($stream);
        if (!$before || !$after || ($after['mode'] & 0170000) !== 0100000
            || $before['ino'] !== $after['ino'] || $before['dev'] !== $after['dev']) {
            fclose($stream); throw new \RuntimeException('File changed while opening.');
        }
        return $stream;
    }
}
