<?php
declare(strict_types=1);
namespace JPTC\MaintenanceReporter;

use JPTC\MaintenanceReporter\Storage\Primary;
use JPTC\MaintenanceReporter\Vendor\ZipStream\{ZipStream, CompressionMethod};

/** One private bounded metadata checkpoint. No archive or SQL spool. */
final class CompatibleBackup
{
    private const LOCK = 'mrbackup:';
    public const INITIAL = 4194304;
    public const MINIMUM = 65536;
    public const MAXIMUM = 33554432;
    public const SQL_LIMIT = 268435456;
    public const SQL_RESPONSE = 67108864;
    public const MAX_RANGES = 2048;
    public const OVERHEAD = 262144;
    private static function mutex(): array
    {
        $db = Primary::open(); $key = self::LOCK . substr(hash('sha256', DB_NAME . ':' . ABSPATH), 0, 48);
        if (!$db->mutex($key, true)) { throw new \RuntimeException('Busy; retry.'); }
        return [$db, $key];
    }
    private static function save(array $job): void
    {
        CompatibleState::save($job);
    }
    private static function perFile(array $job): bool
    {
        return ($job['capture_strategy'] ?? '') === 'verified-per-file-v1';
    }
    public static function cleanup(): ?int
    {
        [$db, $key] = self::mutex();
        try {
            $job = CompatibleState::read();
            if (($job === null && CompatibleState::metrics()['directory_exists']) || (is_array($job) && $job['expires'] <= time())) { CompatibleState::remove(); }
            return is_array($job) && $job['expires'] > time() ? $job['expires'] + 1 : null;
        } finally { $db->mutex($key, false); }
    }
    public static function cleanupCron(int $attempt = 0): void
    {
        try {
            $next = self::cleanup();
            wp_clear_scheduled_hook('mr_compatible_cleanup');
            if ($next !== null && !wp_schedule_single_event($next, 'mr_compatible_cleanup')) {
                throw new \RuntimeException('Expiry cleanup scheduling unavailable.');
            }
            delete_option('mr_compatible_cleanup_failure');
        } catch (\Throwable $ignored) {
            // Five bounded retries, then retain a visible manual-retry notice and all checkpoint data.
            $attempt = max(0, $attempt);
            update_option('mr_compatible_cleanup_failure', ['attempts' => $attempt + 1, 'stopped' => $attempt >= 5], false);
            if ($attempt < 5 && !wp_next_scheduled('mr_compatible_cleanup', [$attempt + 1])) {
                wp_schedule_single_event(time() + min(3600, 300 * (2 ** $attempt)), 'mr_compatible_cleanup', [$attempt + 1]);
            }
        }
    }
    public static function discard(): void
    {
        if (!CompatibleState::metrics()['directory_exists']) { return; }
        [$db, $key] = self::mutex();
        try { CompatibleState::remove(); wp_clear_scheduled_hook('mr_compatible_cleanup'); }
        finally { $db->mutex($key, false); }
    }
    private static function view(array $j): array
    {
        $total = array_sum(array_map(static fn($e) => $e[1]['size'], $j['inventory']['entries'] ?? []));
        $diagnostic = $j['diagnostic'] ?? ($j['phase'] === 'failed'
            ? CompatibleFailure::describe(new \RuntimeException((string) ($j['error'] ?? '')), 'Recovery') : null);
        return ['id' => $j['id'], 'type' => $j['type'], 'phase' => $j['phase'], 'expires' => $j['expires'],
            'budget' => $j['budget'], 'verified_parts' => count($j['parts']), 'file_bytes' => $total,
            'saved_file_bytes' => $j['saved'], 'files' => count($j['inventory']['entries'] ?? []),
            'sql_done' => $j['sql_done'],
            'checked_entries' => $j['check'], 'checked_file_bytes' => $j['checked_bytes'] ?? 0,
            'pending' => $j['pending'] === null ? null : ['seq' => $j['pending']['seq'], 'sha256' => $j['pending']['sha256'], 'bytes' => $j['pending']['bytes']],
            'error' => $diagnostic['message'] ?? null, 'diagnostic' => $diagnostic,
            'stage' => $diagnostic['stage'] ?? CompatibleFailure::stage($j),
            'capture_strategy' => $j['capture_strategy'] ?? 'legacy-strict',
            'capture_interval' => ['start' => $j['capture_started_at'] ?? null, 'end' => $j['capture_finished_at'] ?? null],
            'database_interval' => ['start' => $j['database_started_at'] ?? null, 'end' => $j['database_finished_at'] ?? null],
            'verified_files' => $j['sealed'] ?? 0,
            // A completed server job may still need its local manifest saved after a browser interruption.
            'can_continue' => $j['phase'] !== 'failed',
            'can_reduce' => $j['phase'] === 'transfer' && ($j['type'] === 'files' || $j['sql_done']) && $j['budget'] > self::MINIMUM,
            'cache_exclusions' => $j['inventory']['cache_policy'] ?? [],
            'metadata_bytes' => strlen(CompatibleMetadata::encode($j)), 'metadata_limit' => CompatibleState::LIMIT];
    }
    public static function manifest(array $j): array
    {
        if ($j['phase'] !== 'complete') { throw new \RuntimeException('Backup incomplete.'); }
        return ['format' => 'mr-compatible-1', 'job' => $j['id'], 'type' => $j['type'], 'complete' => true,
            'restore_verified' => false, 'files' => array_map(static fn($e) => ['path' => 'wordpress/' . $e[0], 'size' => $e[1]['size']], $j['inventory']['entries'] ?? []),
            'parts' => $j['parts'], 'excluded_directories' => $j['inventory']['excluded'] ?? [],
            'cache_exclusions' => $j['inventory']['cache_policy'] ?? [],
            'checkpoint_storage' => 'Private metadata outside the web root; at most 12 MiB including atomic replacement. No archive/SQL spool.',
            'capture_strategy' => $j['capture_strategy'] ?? 'legacy-strict',
            'inventory_interval' => ['start' => $j['inventory_started_at'] ?? null, 'end' => $j['inventory_finished_at'] ?? null],
            'capture_interval' => ['start' => $j['capture_started_at'] ?? null, 'end' => $j['capture_finished_at'] ?? null],
            'database_interval' => ['start' => $j['database_started_at'] ?? null, 'end' => $j['database_finished_at'] ?? null],
            'later_additions' => 'Paths added after their directory was inventoried are outside this collection; no final live-tree equality is claimed.',
            'consistency' => self::perFile($j)
                ? 'Verified per-file collection over a time interval, not a point-in-time filesystem or files/database snapshot. Each file is identity-checked and all its captured ranges are SHA-256 reread before sealing. Later live changes do not invalidate sealed bytes. Concurrent in-place writes cannot be made atomic by hashes. SQL uses one separate InnoDB snapshot; pause coordinated writes/updates for application consistency. Restore remains unverified.'
                : 'One-request InnoDB SQL snapshot; at most 256 MiB SQL and 64 MiB compressed SQL response. Live files are not an atomic snapshot. Pause writes/updates.'];
    }
    /** One retry only for a newly bound file in an unpublished attempt; never rewrite receipts. */
    private static function prepare(array &$j): array
    {
        $before = $j;
        try { return self::preparePart($j); }
        catch (CompatibleFailure $error) {
            $path = $error->diagnostic['path'] ?? '';
            $index = array_search($path, array_column($before['inventory']['entries'] ?? [], 0), true);
            if (!self::perFile($before) || $before['pending'] !== null || $error->diagnostic['code'] !== 'SOURCE_CHANGED'
                || $index === false || $index < $before['bound']) { throw $error; }
            $j = $before;
            $j['safe_retries'] = ($j['safe_retries'] ?? 0) + 1;
            return self::preparePart($j);
        }
    }
    /** Stream source data once into a bounded response. No full payload/SQL string or disk spool. */
    private static function preparePart(array &$j): array
    {
        $i = $j['index']; $offset = $j['offset']; $ranges = []; $bytes = 0;
        $sql = $j['type'] !== 'files' && !$j['sql_done'];
        $snapshot = null; $input = null; $archive = '';
        $responseLimit = ($sql ? self::SQL_RESPONSE : $j['budget']) + self::OVERHEAD;
        $sink = BackupStream::open(static function (string $piece) use (&$archive, $responseLimit): void {
            if (strlen($archive) + strlen($piece) > $responseLimit) { throw new \RuntimeException('Response budget exceeded.'); }
            $archive .= $piece;
        });
        if ($sql) {
            if (self::perFile($j)) { $j['capture_started_at'] ??= gmdate('c'); $j['database_started_at'] = gmdate('c'); }
            $source = (static function () use (&$snapshot, &$bytes, &$ranges): \Generator {
                $snapshot = new BackupDatabase(); $hash = hash_init('sha256'); $tail = '';
                try {
                    foreach ($snapshot->sql() as $piece) {
                        $bytes += strlen($piece);
                        if ($bytes > self::SQL_LIMIT) { throw new \RuntimeException('SQL exceeds the 256 MiB snapshot limit.'); }
                        hash_update($hash, $piece); $tail = substr($tail . $piece, -128); yield $piece;
                    }
                    if (!str_ends_with(rtrim($tail), '-- MR_BACKUP_SQL_COMPLETE')) { throw new \RuntimeException('SQL incomplete.'); }
                    $ranges[] = ['path' => 'database.sql', 'offset' => 0, 'length' => $bytes, 'sha256' => hash_final($hash)];
                } finally { $snapshot->close(); }
            })();
        } else {
            $source = (static function () use (&$j, &$i, &$offset, &$ranges, &$bytes): \Generator {
                $files = new BackupFiles(); $deadline = microtime(true) + 3; $metadata = 0;
                $plan = $j['pending']['ranges'] ?? null;
                while ($i < count($j['inventory']['entries']) && count($ranges) < self::MAX_RANGES && $bytes < $j['budget']) {
                    if ($plan !== null && count($ranges) === count($plan)) { break; }
                    if ($plan === null && $ranges && microtime(true) >= $deadline) { break; }
                    [$name, $stat] = $j['inventory']['entries'][$i];
                    // Bound before opening/binding the next file; never bind a file we do not read.
                    $size = strlen(json_encode(['path' => 'wordpress/' . $name, 'offset' => $offset, 'length' => self::MAXIMUM, 'sha256' => str_repeat('0', 64)], JSON_THROW_ON_ERROR)) + 1;
                    if ($plan === null && $ranges && $metadata + $size > 196608) { break; }
                    if (self::perFile($j) && $i === $j['bound']) {
                        $stat = $files->captureIdentity($name);
                        $j['inventory']['entries'][$i][1] = $stat;
                        ++$j['bound'];
                        $j['capture_started_at'] ??= gmdate('c');
                    }
                    $length = $plan !== null ? $plan[count($ranges)]['length'] : min($stat['size'] - $offset, $j['budget'] - $bytes);
                    $r = ['path' => 'wordpress/' . $name, 'offset' => $offset, 'length' => $length, 'sha256' => str_repeat('0', 64)];
                    if ($plan !== null && ($plan[count($ranges)]['path'] !== $r['path'] || $plan[count($ranges)]['offset'] !== $offset)) { throw CompatibleFailure::source($name, 'retry_range', $plan[count($ranges)], $r); }
                    $hash = hash_init('sha256');
                    foreach ($files->rangeChunks($name, $stat, $offset, $length) as $piece) { hash_update($hash, $piece); yield $piece; }
                    $r['sha256'] = hash_final($hash); $ranges[] = $r; $metadata += $size;
                    $bytes += $length; $offset += $length;
                    if ($offset === $stat['size']) { ++$i; $offset = 0; }
                }
                if (!$ranges) { throw new \RuntimeException('No part available.'); }
            })();
        }
        $seq = count($j['parts']) + 1;
        try {
            $zip = new ZipStream(outputStream: $sink, sendHttpHeaders: false, defaultCompressionMethod: CompressionMethod::STORE, defaultDeflateLevel: 1);
            $date = new \DateTimeImmutable('2000-01-01T00:00:00Z');
            $input = BackupStream::open($source);
            $zip->addFileFromStream('payload.bin', $input, compressionMethod: $sql ? CompressionMethod::DEFLATE : CompressionMethod::STORE, lastModificationDateTime: $date);
            fclose($input); $input = null;
            $description = ['job' => $j['id'], 'seq' => $seq, 'ranges' => $ranges];
            $zip->addFile('part.json', json_encode($description, JSON_THROW_ON_ERROR), lastModificationDateTime: $date);
            $zip->finish();
        } finally { if (is_resource($input)) { fclose($input); } $snapshot?->close(); fclose($sink); }
        $receipt = $description + ['file' => sprintf('part-%06d.zip', $seq), 'sha256' => hash('sha256', $archive), 'bytes' => strlen($archive)];
        if ($sql && self::perFile($j)) { $j['database_finished_at'] = gmdate('c'); }
        return [$archive, $receipt + ['next_index' => $i, 'next_offset' => $offset, 'sql' => $sql]];
    }
    /** Recheck a file's entire captured range set before advancing beyond completed files. */
    private static function seal(array &$j): void
    {
        $files = new BackupFiles(); $read = 0; $deadline = microtime(true) + 2;
        while ($j['sealed'] < $j['index'] && $read < $j['budget'] && microtime(true) < $deadline) {
            $part = $j['parts'][$j['verify_part']] ?? null;
            if ($part === null) { throw new \RuntimeException('Collection incomplete or inconsistent.'); }
            if ($j['verify_range'] === count($part['ranges'])) { ++$j['verify_part']; $j['verify_range'] = 0; continue; }
            $r = $part['ranges'][$j['verify_range']];
            if ($r['path'] === 'database.sql') { ++$j['verify_range']; continue; }
            [$name, $stat] = $j['inventory']['entries'][$j['sealed']];
            if ($r['path'] !== 'wordpress/' . $name || $r['offset'] !== $j['seal_offset']
                || $r['length'] < 0 || $r['offset'] + $r['length'] > $stat['size']) { throw new \RuntimeException('Collection incomplete or inconsistent.'); }
            $hash = hash_init('sha256');
            foreach ($files->rangeChunks($name, $stat, $r['offset'], $r['length']) as $piece) { hash_update($hash, $piece); }
            $observed = hash_final($hash);
            if ($observed !== $r['sha256']) { throw CompatibleFailure::source($name, 'range_sha256', ['sha256' => $r['sha256'], 'offset' => $r['offset'], 'length' => $r['length']], ['sha256' => $observed, 'offset' => $r['offset'], 'length' => $r['length']]); }
            ++$j['verify_range']; $j['seal_offset'] += $r['length']; $read += $r['length']; $j['checked_bytes'] += $r['length'];
            if ($j['seal_offset'] === $stat['size']) { ++$j['sealed']; $j['seal_offset'] = 0; }
        }
        $j['check'] = $j['sealed'];
        if ($j['sealed'] === $j['index']) {
            $done = $j['index'] === count($j['inventory']['entries'] ?? []) && ($j['type'] === 'files' || $j['sql_done']);
            $j['phase'] = $done ? 'checking' : 'transfer';
            if ($done) { $j['capture_finished_at'] = gmdate('c'); }
        }
    }
    /** Bounded receipt-only audit: exact ordered coverage, no final access to the live tree. */
    private static function checkCollection(array &$j): void
    {
        $entries = $j['inventory']['entries'] ?? [];
        if ($j['pending'] !== null || $j['sealed'] !== count($entries) || $j['bound'] !== count($entries)) {
            throw new \RuntimeException('Collection incomplete or inconsistent.');
        }
        $deadline = microtime(true) + 2; $limit = self::MAX_RANGES;
        while ($j['collection_part'] < count($j['parts']) && $limit-- > 0 && microtime(true) < $deadline) {
            $p = $j['parts'][$j['collection_part']]; $seq = $j['collection_part'] + 1;
            $sql = count($p['ranges']) === 1 && $p['ranges'][0]['path'] === 'database.sql';
            if ($p['seq'] !== $seq || $p['file'] !== sprintf('part-%06d.zip', $seq) || $p['job'] !== $j['id']
                || !preg_match('/^[a-f0-9]{64}$/D', $p['sha256']) || !is_int($p['bytes']) || $p['bytes'] <= 0
                || $p['bytes'] > ($sql ? self::SQL_RESPONSE : self::MAXIMUM) + self::OVERHEAD
                || !$p['ranges'] || count($p['ranges']) > self::MAX_RANGES) { throw new \RuntimeException('Collection incomplete or inconsistent.'); }
            if ($j['collection_range'] === count($p['ranges'])) {
                if ($j['collection_payload'] > ($sql ? self::SQL_LIMIT : self::MAXIMUM)) { throw new \RuntimeException('Collection incomplete or inconsistent.'); }
                ++$j['collection_part']; $j['collection_range'] = 0; $j['collection_payload'] = 0; continue;
            }
            $r = $p['ranges'][$j['collection_range']];
            if (!is_int($r['offset']) || !is_int($r['length']) || $r['length'] < 0 || !preg_match('/^[a-f0-9]{64}$/D', $r['sha256'])) { throw new \RuntimeException('Collection incomplete or inconsistent.'); }
            if ($sql) {
                if ($j['type'] === 'files' || $j['collection_sql'] || $seq !== 1 || $r['offset'] !== 0 || $r['length'] <= 0) { throw new \RuntimeException('Collection incomplete or inconsistent.'); }
                $j['collection_sql'] = true;
            } else {
                $e = $entries[$j['collection_index']] ?? null;
                if ($e === null || $r['path'] !== 'wordpress/' . $e[0] || $r['offset'] !== $j['collection_offset']
                    || $r['offset'] + $r['length'] > $e[1]['size'] || ($r['length'] === 0 && $e[1]['size'] !== 0)) { throw new \RuntimeException('Collection incomplete or inconsistent.'); }
                $j['collection_offset'] += $r['length'];
                if ($j['collection_offset'] === $e[1]['size']) { ++$j['collection_index']; $j['collection_offset'] = 0; }
            }
            $j['collection_payload'] += $r['length']; ++$j['collection_range'];
        }
        if ($j['collection_part'] === count($j['parts'])) {
            $total = array_sum(array_map(static fn($e) => $e[1]['size'], $entries));
            if ($j['collection_index'] !== count($entries) || $j['collection_offset'] !== 0 || $j['checked_bytes'] !== $total || $j['saved'] !== $total
                || $j['collection_sql'] !== ($j['type'] !== 'files') || ($j['type'] !== 'files' && !$j['sql_done'])) { throw new \RuntimeException('Collection incomplete or inconsistent.'); }
            BackupCenter::record($j['id'], $j['type'], 'Compatible Mode parts acknowledged by client; per-file SHA-256 and collection coverage verified; restore unverified');
            $j['capture_finished_at'] ??= gmdate('c'); $j['phase'] = 'complete';
        }
    }
    /** Called under an installation advisory lock, with fresh authorization on every request. */
    public static function dispatch(string $action, array $input): array
    {
        try { return self::dispatchJob($action, $input); }
        catch (CompatibleFailure $error) { throw $error; }
        catch (\Throwable $error) {
            if ($action === 'owned' && $error->getMessage() === 'Job unavailable or not owned.') {
                throw new CompatibleFailure(CompatibleFailure::describe($error));
            }
            throw CompatibleFailure::logged($error, 'Recovery');
        }
    }
    private static function dispatchJob(string $action, array $input): array
    {
        $j = CompatibleState::read();
        if (is_array($j) && $j['expires'] <= time()) { CompatibleState::remove(); $j = null; }
        if ($j === null && CompatibleState::metrics()['directory_exists']) { CompatibleState::remove(); }
        if ($action === 'owned') {
            if (!is_array($j) || $j['owner'] !== get_current_user_id()) { throw new \RuntimeException('Job unavailable or not owned.'); }
            return self::view($j);
        }
        if ($action === 'create') {
            if (PHP_INT_SIZE !== 8 || !function_exists('mb_check_encoding') || !extension_loaded('zlib')) { throw new \RuntimeException('ZIP requires 64-bit PHP, mbstring and zlib.'); }
            if ($j !== null) { throw new \RuntimeException('An existing job must be resumed, cancelled or expire first.'); }
            delete_option('mr_compatible_cleanup_failure');
            $type = $input['type'] ?? '';
            if (!in_array($type, ['files', 'database', 'full'], true)) { throw new \RuntimeException('Invalid type.'); }
            $j = ['id' => wp_generate_uuid4(), 'owner' => get_current_user_id(), 'type' => $type, 'expires' => time() + 86400,
                'phase' => $type === 'database' ? 'transfer' : 'inventory', 'budget' => self::INITIAL,
                'inventory' => $type === 'database' ? [] : ['cache_policy' => (new BackupFiles())->compatibleCachePolicy()],
                'parts' => [], 'pending' => null, 'index' => 0, 'offset' => 0, 'saved' => 0, 'sql_done' => false, 'check' => 0, 'reduced' => false,
                'verify_part' => 0, 'verify_range' => 0, 'checked_bytes' => 0];
            $j += ['capture_strategy' => 'verified-per-file-v1', 'inventory_started_at' => gmdate('c'),
                'bound' => 0, 'sealed' => 0, 'seal_offset' => 0, 'collection_part' => 0, 'collection_range' => 0,
                'collection_index' => 0, 'collection_offset' => 0, 'collection_payload' => 0, 'collection_sql' => false];
            BackupCenter::record($j['id'], $type, 'Compatible Mode started; client save and restore unverified');
            wp_clear_scheduled_hook('mr_compatible_cleanup');
            if (!wp_schedule_single_event($j['expires'] + 1, 'mr_compatible_cleanup')) { throw new \RuntimeException('Expiry cleanup unavailable.'); }
            self::save($j);
        } else {
            if (!is_array($j) || $j['owner'] !== get_current_user_id() || !hash_equals($j['id'], (string) ($input['id'] ?? ''))) { throw new \RuntimeException('Job unavailable or not owned.'); }
        }
        if ($action === 'cancel') {
            if ($j['phase'] !== 'complete') { BackupCenter::record($j['id'], $j['type'], 'Compatible Mode cancelled or discarded', 'failure'); }
            CompatibleState::remove(); wp_clear_scheduled_hook('mr_compatible_cleanup'); return ['cancelled' => true];
        }
        if ($action === 'manifest') { return self::manifest($j); }
        if ($action === 'receipts') { return ['parts' => $j['parts']]; }
        if ($action === 'status' || $action === 'create') { return self::view($j); }
        if ($action === 'ack' && in_array($j['phase'], ['sealing', 'checking', 'complete'], true)) {
            $seq = filter_var($input['seq'] ?? null, FILTER_VALIDATE_INT);
            if ($seq !== false && $seq > 0 && isset($j['parts'][$seq - 1]) && hash_equals($j['parts'][$seq - 1]['sha256'], (string) ($input['sha256'] ?? ''))) { return self::view($j); }
            throw new \RuntimeException('Acknowledgement mismatch.');
        }
        if ($j['phase'] === 'failed') {
            throw new CompatibleFailure(self::view($j)['diagnostic']);
        }
        // Keep the last durable cursor and receipts authoritative if any work or save fails.
        $checkpoint = $j;
        unset($j['diagnostic'], $j['error']);
        try {
            if ($action === 'inventory' && $j['phase'] === 'inventory') {
                if ((new BackupFiles($j['inventory']['cache_policy'] ?? []))->inventory($j['inventory'])) {
                    // Minimum one descriptor per file. Refuse an impossible job before SQL/ZIP transfer.
                    // Actual split ranges/receipts may need more; the same hard save limit still applies.
                    $minimum = CompatibleMetadata::minimumBytes($j);
                    if ($minimum > CompatibleState::LIMIT) { throw new \RuntimeException('Checkpoint metadata limit.'); }
                    $j['phase'] = 'transfer';
                    if (self::perFile($j)) { $j['inventory_finished_at'] = gmdate('c'); }
                }
            } elseif ($action === 'reduce' && $j['phase'] === 'transfer') {
                if (($j['pending']['sql'] ?? false) || ($j['type'] !== 'files' && !$j['sql_done'])) { throw new \RuntimeException('SQL requires one bounded response; use Direct Streaming.'); }
                if ($j['budget'] <= self::MINIMUM) { throw new \RuntimeException('Minimum response budget reached.'); }
                $j['budget'] = max(self::MINIMUM, intdiv($j['budget'], 2)); $j['pending'] = null; $j['reduced'] = true;
            } elseif ($action === 'part' && $j['phase'] === 'transfer') {
                [$archive, $pending] = self::prepare($j);
                if ($j['pending'] !== null && $j['pending'] !== $pending) {
                    foreach ($pending['ranges'] as $n => $range) {
                        if (($j['pending']['ranges'][$n] ?? null) !== $range) {
                            throw CompatibleFailure::source(str_starts_with($range['path'], 'wordpress/') ? substr($range['path'], 10) : $range['path'], 'retry_range', $j['pending']['ranges'][$n] ?? null, $range);
                        }
                    }
                    throw CompatibleFailure::source('', 'retry_receipt', ['sha256' => $j['pending']['sha256'], 'bytes' => $j['pending']['bytes']], ['sha256' => $pending['sha256'], 'bytes' => $pending['bytes']]);
                }
                $j['pending'] = $pending; self::save($j);
                return ['archive' => $archive, 'receipt' => $pending];
            } elseif ($action === 'ack' && $j['phase'] === 'transfer') {
                $seq = filter_var($input['seq'] ?? null, FILTER_VALIDATE_INT);
                $hash = (string) ($input['sha256'] ?? '');
                if ($seq !== false && $seq > 0 && $seq <= count($j['parts'])) {
                    if (!hash_equals($j['parts'][$seq - 1]['sha256'], $hash)) { throw new \RuntimeException('Acknowledgement mismatch.'); }
                    return self::view($j);
                }
                $p = $j['pending'];
                if ($p === null || $seq !== $p['seq'] || !hash_equals($p['sha256'], $hash)) { throw new \RuntimeException('Acknowledgement mismatch.'); }
                $j['index'] = $p['next_index']; $j['offset'] = $p['next_offset'];
                if ($p['sql']) { $j['sql_done'] = true; }
                else { $j['saved'] += array_sum(array_column($p['ranges'], 'length')); }
                unset($p['next_index'], $p['next_offset'], $p['sql']);
                $j['parts'][] = $p; $j['pending'] = null;
                if (!$j['reduced'] && $j['saved'] > 0 && count($j['parts']) % 2 === 0) {
                    // Conservative headroom for payload, ZIP, copies and WordPress. Never raise PHP's limit.
                    $setting = trim((string) ini_get('memory_limit')); $limit = (int) $setting;
                    $unit = strtolower(substr($setting, -1));
                    if ($unit === 'g') { $limit *= 1073741824; } elseif ($unit === 'm') { $limit *= 1048576; } elseif ($unit === 'k') { $limit *= 1024; }
                    $ceiling = $limit < 0 ? self::MAXIMUM : max(self::MINIMUM, intdiv(max(0, $limit - memory_get_usage(true) - 33554432), 2));
                    $j['budget'] = max(self::MINIMUM, min(self::MAXIMUM, $ceiling, $j['budget'] * 2));
                }
                if (self::perFile($j) && $j['sealed'] < $j['index']) { $j['phase'] = 'sealing'; }
                elseif ($j['index'] === count($j['inventory']['entries'] ?? []) && ($j['type'] === 'files' || $j['sql_done'])) { $j['phase'] = 'checking'; }
            } elseif ($action === 'check' && self::perFile($j) && $j['phase'] === 'sealing') {
                self::seal($j);
            } elseif ($action === 'check' && self::perFile($j) && $j['phase'] === 'checking') {
                self::checkCollection($j);
            } elseif ($action === 'check' && $j['phase'] === 'checking') {
                $files = $j['type'] === 'database' ? null : new BackupFiles($j['inventory']['cache_policy'] ?? []);
                $entries = $j['inventory']['entries'] ?? []; $dirs = $j['inventory']['directories'] ?? [];
                // Every streamed range already checks its file identity before and after reading.
                // Avoid a redundant extra open/stat pass over every file. A separate cursor also
                // lets an older in-progress checkpoint safely recheck all directory signatures.
                $j['directory_check'] ??= 0;
                $end = min($j['directory_check'] + 1000, count($dirs)); $deadline = microtime(true) + 2;
                for (; $j['directory_check'] < $end && microtime(true) < $deadline; ++$j['directory_check']) {
                    [$dir, $hash] = $dirs[$j['directory_check']]; $files->checkDirectory($dir, $hash);
                }
                $j['check'] = $j['directory_check'];
                if ($j['directory_check'] === count($dirs)) {
                    // Re-read every captured byte range, also detecting edits with preserved size/timestamps.
                    $identities = array_column($entries, 1, 0); $read = 0;
                    while ($j['verify_part'] < count($j['parts']) && $read < $j['budget'] && microtime(true) < $deadline) {
                        $part = $j['parts'][$j['verify_part']];
                        while ($j['verify_range'] < count($part['ranges']) && $read < $j['budget'] && microtime(true) < $deadline) {
                            $r = $part['ranges'][$j['verify_range']];
                            if ($r['path'] !== 'database.sql') {
                                $name = substr($r['path'], 10);
                                $hash = hash_init('sha256');
                                foreach ($files->rangeChunks($name, $identities[$name], $r['offset'], $r['length']) as $piece) { hash_update($hash, $piece); }
                                $observed = hash_final($hash);
                                if ($observed !== $r['sha256']) { throw CompatibleFailure::source($name, 'range_sha256', ['sha256' => $r['sha256'], 'offset' => $r['offset'], 'length' => $r['length']], ['sha256' => $observed, 'offset' => $r['offset'], 'length' => $r['length']]); }
                                $read += $r['length']; $j['checked_bytes'] += $r['length'];
                            }
                            ++$j['verify_range'];
                        }
                        if ($j['verify_range'] === count($part['ranges'])) { ++$j['verify_part']; $j['verify_range'] = 0; }
                    }
                    if ($j['verify_part'] === count($j['parts'])) {
                        BackupCenter::record($j['id'], $j['type'], 'Compatible Mode parts acknowledged by client; source ranges rechecked; restore unverified');
                        $j['phase'] = 'complete';
                    }
                }
            } else { throw new \RuntimeException('Invalid checkpoint transition.'); }
            self::save($j); return self::view($j);
        } catch (\Throwable $error) {
            $failure = CompatibleFailure::logged($error, CompatibleFailure::stage($checkpoint));
            $d = $failure->diagnostic;
            // A rename may already have committed an ACK. Never roll it back after ambiguous storage I/O.
            if ($d['code'] !== 'CHECKPOINT_IO') {
                $checkpoint['diagnostic'] = $d;
                if (!$d['recoverable']) { $checkpoint['phase'] = 'failed'; }
                try { self::save($checkpoint); }
                catch (\Throwable $storageError) { CompatibleFailure::logged($storageError, $d['stage']); }
            }
            if (!$d['recoverable']) {
                try { BackupCenter::record($checkpoint['id'], $checkpoint['type'], 'Compatible Mode failed: ' . $d['code'] . ' (' . $d['stage'] . ')', 'failure'); } catch (\Throwable $ignored) {}
            }
            throw $failure;
        }
    }
    public static function endpoint(): never
    {
        $db = null; $key = ''; $streaming = false; $authorized = false;
        try {
            BackupCenter::authorize();
            $authorized = true;
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { throw new \RuntimeException('POST required.'); }
            if (!check_ajax_referer('mr_compatible', 'nonce', false)) { wp_send_json_error(['message' => 'Invalid security token.'], 403); }
            [$db, $key] = self::mutex();
            $action = is_string($_POST['step'] ?? null) ? $_POST['step'] : '';
            $result = self::dispatch($action, wp_unslash($_POST));
            if (isset($result['archive'])) {
                BackupCenter::authorize();
                while (ob_get_level()) { if (!ob_end_clean()) { throw new \RuntimeException('Buffer unavailable.'); } }
                @ini_set('zlib.output_compression', '0');
                if (ini_get('zlib.output_compression')) { throw new \RuntimeException('Compression unavailable.'); }
                nocache_headers(); header('Cache-Control: private, no-store'); header('X-Content-Type-Options: nosniff');
                header('Content-Type: application/zip'); header('Content-Length: ' . strlen($result['archive']));
                header('X-MR-SHA256: ' . $result['receipt']['sha256']); header('X-MR-Sequence: ' . $result['receipt']['seq']);
                $streaming = true; $checked = microtime(true);
                for ($i = 0; $i < strlen($result['archive']); $i += 65536) {
                    if (microtime(true) - $checked >= 2) { BackupCenter::authorize(); $checked = microtime(true); }
                    echo substr($result['archive'], $i, 65536); flush(); if (connection_aborted()) { break; }
                }
            } else {
                $db->mutex($key, false); $db = null; wp_send_json_success($result);
            }
        } catch (\Throwable $e) {
            if ($streaming) { CompatibleFailure::logged($e, 'Delivery'); }
            if (!$streaming) {
                if ($db !== null) { $db->mutex($key, false); $db = null; }
                $failure = $e instanceof CompatibleFailure ? $e : CompatibleFailure::logged($e, 'Recovery');
                wp_send_json_error(['message' => $failure->getMessage(), 'diagnostic' => $failure->diagnostic], $authorized ? 409 : 403);
            }
        } finally { if ($db !== null) { $db->mutex($key, false); } }
        exit;
    }
}
