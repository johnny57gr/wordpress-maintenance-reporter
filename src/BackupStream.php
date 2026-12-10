<?php
declare(strict_types=1);
namespace JPTC\MaintenanceReporter;

/** In-process generator/sink adapter. Never opens php://temp or a filesystem file. */
final class BackupStream
{
    public $context;
    private ?\Generator $iterator = null;
    private ?\Closure $sink = null;
    private string $buffer = '';
    public static function open(\Generator|\Closure $source)
    {
        if (!in_array('mrbackup', stream_get_wrappers(), true)) {
            if (!stream_wrapper_register('mrbackup', self::class)) { throw new \RuntimeException('Backup stream unavailable.'); }
        }
        $context = stream_context_create(['mrbackup' => ['source' => $source]]);
        $stream = fopen('mrbackup://stream', $source instanceof \Generator ? 'rb' : 'wb', false, $context);
        if ($stream === false) { throw new \RuntimeException('Backup stream unavailable.'); }
        return $stream;
    }
    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $source = stream_context_get_options($this->context)['mrbackup']['source'] ?? null;
        if ($source instanceof \Generator) { $this->iterator = $source; return true; }
        if ($source instanceof \Closure) { $this->sink = $source; return true; }
        return false;
    }
    public function stream_read(int $count): string
    {
        while (strlen($this->buffer) < $count && $this->iterator?->valid()) {
            $this->buffer .= $this->iterator->current();
            $this->iterator->next();
        }
        $result = substr($this->buffer, 0, $count);
        $this->buffer = substr($this->buffer, strlen($result));
        return $result;
    }
    public function stream_eof(): bool { return $this->buffer === '' && !$this->iterator?->valid(); }
    public function stream_write(string $data): int { ($this->sink)($data); return strlen($data); }
    public function stream_stat(): array { return []; }
    public function stream_flush(): bool { return true; }
    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool { return false; }
    public function stream_close(): void { $this->iterator = null; $this->sink = null; }
}
