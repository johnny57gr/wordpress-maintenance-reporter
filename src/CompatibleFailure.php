<?php
declare(strict_types=1);
namespace JPTC\MaintenanceReporter;

/** Fixed vocabulary only: never persist or return an upstream exception string. */
final class CompatibleFailure extends \RuntimeException
{
    public function __construct(public readonly array $diagnostic)
    {
        parent::__construct($diagnostic['message']);
    }
    /** Only caller-selected relative names and metadata; never upstream error text or realpaths. */
    public static function source(string $path, string $check, mixed $expected, mixed $observed, string $message = 'Source changed.'): self
    {
        if ($path !== '') { BackupFiles::safeName(rtrim($path, '/')); }
        return new self(self::describe(new \RuntimeException($message)) + [
            'path' => $path === '' ? './' : $path, 'check' => $check,
            'expected' => $expected, 'observed' => $observed]);
    }
    public static function stage(array $job): string
    {
        return match ($job['phase'] ?? '') {
            'inventory' => 'Inventory',
            'transfer' => ($job['type'] ?? '') !== 'files' && !($job['sql_done'] ?? false) ? 'Database' : 'Files',
            'sealing', 'checking' => 'Verification', 'complete' => 'Complete',
            default => 'Recovery',
        };
    }
    public static function describe(\Throwable $error, string $stage = 'Recovery'): array
    {
        if ($error instanceof self) {
            $d = $error->diagnostic;
            if ($d['stage'] === 'Recovery') { $d['stage'] = $stage; }
            return $d;
        }
        if ($error instanceof \JsonException) {
            return ['code' => 'METADATA_INVALID', 'stage' => $stage, 'recoverable' => false,
                'message' => 'Checkpoint or inventory metadata could not be decoded or encoded safely. Keep existing parts and review the installation.'];
        }
        if ($error instanceof Vendor\ZipStream\Exception) {
            return ['code' => 'ZIP_FAILED', 'stage' => $stage, 'recoverable' => false,
                'message' => 'The ZIP part could not be completed. Keep existing parts and review the hosting runtime before starting again.'];
        }
        if ($error instanceof \UnexpectedValueException && in_array($stage, ['Inventory', 'Files', 'Verification'], true)) {
            return ['code' => 'SOURCE_UNREADABLE', 'stage' => $stage, 'recoverable' => false,
                'message' => 'A required source directory cannot be read. Correct access and start a new backup.'];
        }
        [$code, $retry, $message] = match ($error->getMessage()) {
            'Busy; retry.' => ['BUSY', true, 'Another backup request is running. Wait, then continue.'],
            'Checkpoint unavailable.', 'Checkpoint persistence unavailable.', 'Atomic checkpoint replacement unavailable.',
            'Checkpoint permissions unavailable.', 'Checkpoint cleanup unavailable.' => ['CHECKPOINT_IO', true, 'Private checkpoint storage could not be read or saved. Check hosting storage and permissions, then continue.'],
            'Checkpoint metadata limit.' => ['METADATA_LIMIT', false, 'The file inventory and part receipts exceed the 6 MiB metadata limit. Keep existing parts; use Direct Streaming or a separate backup.'],
            'Inventory limit.' => ['INVENTORY_LIMIT', false, 'The filesystem inventory exceeds a supported entry or directory limit. Use a separate backup.'],
            'Source changed.', 'Source changed during retry.', 'File path changed.', 'File changed while opening.' => ['SOURCE_CHANGED', false, 'An original file or directory changed or disappeared. Pause site writes and start a new backup in an empty folder.'],
            'File unreadable.', 'Configuration unavailable.' => ['SOURCE_UNREADABLE', false, 'A required source file cannot be read. Correct access and start a new backup.'],
            'Unsafe archive entry.', 'Unsafe WordPress root.', 'External content directories require a separate backup.' => ['SOURCE_UNSUPPORTED', false, 'A source path or filename is unsupported. Use a separate backup.'],
            'Acknowledgement mismatch.' => ['ACK_MISMATCH', false, 'A part acknowledgement does not match the saved receipt. Keep the local parts; this job cannot continue safely.'],
            'SQL exceeds the 256 MiB snapshot limit.' => ['SQL_LIMIT', false, 'The SQL export exceeds the 256 MiB snapshot limit. Use Direct Streaming or a separate database backup.'],
            'Response budget exceeded.' => ['RESPONSE_LIMIT', $stage === 'Files', $stage === 'Files' ? 'The file response exceeded its limit. Retry with smaller file parts.' : 'The compressed database response exceeds its 64 MiB limit. Use Direct Streaming or a separate database backup.'],
            'SQL requires one bounded response; use Direct Streaming.', 'Minimum response budget reached.' => ['REDUCTION_UNAVAILABLE', true, 'The part size cannot be reduced here. Continue with the existing checkpoint or use a separate backup.'],
            'Snapshot requires InnoDB base tables; views and other engines are unsupported.',
            'Tables with triggers require a separate database backup.', 'Cross-installation foreign keys require a separate database backup.',
            'Geometry columns require a separate database backup.', 'Unsupported generated-only table.', 'Unsupported primary profile.' => ['SQL_UNSUPPORTED', false, 'The database schema or connection profile is unsupported. Use a separate database backup.'],
            'Database row exceeds the 8 MiB safety limit.' => ['SQL_ROW_LIMIT', false, 'A database row exceeds the 8 MiB safety limit. Use a separate database backup.'],
            'Snapshot unavailable.', 'Snapshot query failed.', 'SQL incomplete.', 'Invalid BIT value.' => ['SQL_FAILED', false, 'The database snapshot could not be completed. Review hosting database logs and start a new snapshot.'],
            'Private checkpoint directory unavailable.', 'Private checkpoint directory must be outside the web root.',
            'Unsafe checkpoint directory.', 'Unsafe checkpoint file.' => ['CHECKPOINT_UNSAFE', false, 'Private checkpoint storage is unavailable or unsafe. Correct its configuration before starting a new backup.'],
            'Job unavailable or not owned.' => ['JOB_UNAVAILABLE', false, 'This job is unavailable, expired or belongs to another administrator.'],
            'An existing job must be resumed, cancelled or expire first.' => ['JOB_EXISTS', true, 'Continue or clear the existing job before starting another backup.'],
            'Backup incomplete.' => ['INCOMPLETE', false, 'The backup is incomplete. A restore manifest is unavailable.'],
            'Collection incomplete or inconsistent.' => ['COLLECTION_INVALID', false, 'The captured collection has missing, overlapping or inconsistent ranges or file verification. Keep the parts; this job cannot complete safely.'],
            'Buffer unavailable.', 'Compression unavailable.' => ['DELIVERY_UNAVAILABLE', true, 'The hosting response could not be prepared. No new acknowledgement was received. Review hosting output settings, then continue.'],
            'ZIP requires 64-bit PHP, mbstring and zlib.' => ['ZIP_RUNTIME', false, 'Compatible Mode requires 64-bit PHP, mbstring and zlib.'],
            'Expiry cleanup unavailable.' => ['CLEANUP_UNAVAILABLE', false, 'Job expiry cleanup could not be scheduled. Review WordPress cron before starting again.'],
            'Compatible backup unavailable or incomplete; review limits and start again.', 'Job failed; cancel and start a fresh snapshot.' => ['LEGACY_FAILURE', false, 'This older job retained only a generic failure. Its original cause is unavailable. Keep existing parts and start a new backup after reviewing hosting logs.'],
            default => [$stage === 'Database' ? 'SQL_FAILED' : 'UNCLASSIFIED', false, 'The backup stopped for an unclassified server failure. Keep existing parts and review hosting logs using the diagnostic code and stage.'],
        };
        return ['code' => $code, 'stage' => $stage, 'recoverable' => $retry, 'message' => $message];
    }
    public static function logged(\Throwable $error, string $stage): self
    {
        $d = self::describe($error, $stage);
        error_log('Maintenance Reporter Compatible: ' . json_encode(['code' => $d['code'], 'stage' => $d['stage'], 'recoverable' => $d['recoverable']]));
        return new self($d);
    }
}
