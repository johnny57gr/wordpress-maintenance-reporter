<?php
declare(strict_types=1);
namespace JPTC\MaintenanceReporter;

use JPTC\MaintenanceReporter\Storage\{Primary, WpStore};
use JPTC\MaintenanceReporter\Vendor\ZipStream\ZipStream;

final class BackupCenter
{
    private const TYPES = ['files' => 'Files Backup', 'database' => 'Database Backup', 'full' => 'Full Website Backup'];
    private static function downloadName(string $type, string $run): string
    {
        if (!isset(self::TYPES[$type]) || !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $run)) {
            throw new \InvalidArgumentException('Invalid download name inputs.');
        }
        $host = wp_parse_url(home_url('/'), PHP_URL_HOST);
        try { $host = is_string($host) ? \WpOrg\Requests\IdnaEncoder::encode($host) : ''; }
        catch (\Throwable $error) { $host = ''; }
        $host = trim(preg_replace('/[^a-z0-9.-]+/', '-', strtolower($host)) ?? '', '.-');
        $host = substr($host !== '' ? $host : 'website', 0, 150);
        $date = new \DateTimeImmutable('now', new \DateTimeZone(Settings::get()['reporting_timezone']));
        // Full UUID stays in the operation records. Time + 48 random UUID bits prevent same-day filename collisions without server files/state.
        return $host . '.' . $type . '.backup.' . $date->format('dmy-His') . '-' . substr(str_replace('-', '', $run), -12)
            . ($type === 'database' ? '.sql' : '.zip');
    }
    private static function failureCategory(\Throwable $error): string
    {
        return match ($error->getMessage()) {
            'Another backup is running.' => 'another backup is running',
            'Database row exceeds the 8 MiB safety limit.' => 'database row exceeds 8 MiB',
            'Snapshot requires InnoDB base tables; views and other engines are unsupported.' => 'unsupported table engine or view',
            'Tables with triggers require a separate database backup.' => 'table triggers unsupported',
            'Cross-installation foreign keys require a separate database backup.' => 'foreign key outside installation',
            'Geometry columns require a separate database backup.' => 'geometry column unsupported',
            'ZIP requires 64-bit PHP, mbstring and zlib.' => 'ZIP runtime requirements missing',
            'Linked or changing file paths require a separate backup.', 'Unsafe WordPress root.', 'File path changed.' => 'linked or changing path',
            'External content directories require a separate backup.' => 'external content directory',
            'Special files require a separate backup.' => 'special filesystem entry',
            'File unreadable.', 'Configuration unavailable.' => 'required file unreadable',
            'File changed during download.', 'File changed while opening.' => 'file changed during download',
            'Unsafe archive entry.' => 'unsafe archive filename',
            'The 50000 file safety limit was exceeded.' => '50000 file limit exceeded',
            'Download connection interrupted.' => 'connection interrupted',
            default => 'stream or installation unavailable',
        };
    }
    public static function authorize(): void
    {
        Capabilities::require(Capabilities::MANAGE);
        if (is_multisite()) { throw new \RuntimeException('Single-site only.'); }
        $db = Primary::open(); $db->begin();
        try {
            Authority::freshPermission($db);
            global $wpdb;
            $row = $db->select($wpdb->usermeta, [['user_id', '=', get_current_user_id()], ['meta_key', '=', $wpdb->prefix . 'capabilities']], [], 2, 'share');
            $caps = count($row) === 1 ? @unserialize($row[0]['meta_value'], ['allowed_classes' => false]) : null;
            if (!is_array($caps) || ($caps['administrator'] ?? false) !== true) { throw new \RuntimeException('Administrator required.'); }
            $gate = WpStore::gate($db);
            if ($gate['mode'] !== 'active' || !Lifecycle::isInitialized()) { throw new \RuntimeException('Backup unavailable.'); }
            $db->commit();
        } catch (\Throwable $error) { $db->rollback(); throw $error; }
    }
    public static function screen(): void
    {
        self::authorize();
        echo '<div class="mr-panel"><p>' . esc_html__('Download directly to your browser. The plugin does not keep a backup copy on the server. Downloads contain credentials and personal data: keep them private.', 'maintenance-reporter') . '</p><p>';
        echo esc_html__('Pause updates and site writes before downloading. Database snapshots cover InnoDB tables using this installation prefix, including WooCommerce and custom tables. Files are read live; a combined download is not an atomic snapshot of files and database.', 'maintenance-reporter');
        echo '</p><details class="mr-backup-limits"><summary>' . esc_html__('Download limits and verification', 'maintenance-reporter') . '</summary><p>' . esc_html__('Links, external content directories, non-InnoDB tables, views and table triggers cause a refusal. Version-control directories are excluded. Rows above 8 MiB are refused. Hosting time limits and disconnect detection still apply.', 'maintenance-reporter') . '</p><p>';
        echo esc_html__('Server streaming completion does not confirm that your browser saved the download or that restoration will succeed. If a download stops, discard it and retry. SQL must end with MR_BACKUP_SQL_COMPLETE; ZIP must pass an integrity check and contain backup-manifest.json.', 'maintenance-reporter');
        echo '</p></details>';
        echo '<div id="mr-compatible" data-url="' . esc_url(admin_url('admin-ajax.php')) . '" data-nonce="' . esc_attr(wp_create_nonce('mr_compatible')) . '"><p><label for="mr-backup-method">' . esc_html__('Backup method', 'maintenance-reporter') . '</label> <select id="mr-backup-method"><option value="direct">Direct Streaming</option><option value="compatible">Compatible Mode — restricted hosting</option></select></p><div id="mr-compatible-controls" hidden>';
        echo '<div class="mr-compatible-heading"><span class="dashicons dashicons-shield-alt" aria-hidden="true"></span><div><h2>Compatible backup</h2><p>One folder. Verified parts. Continue safely if a download stops.</p></div></div><p class="mr-compatible-note">Choose a new, empty local folder and keep this tab open. Pause site writes and updates for a consistent backup. Files and database are captured separately.</p>';
        echo '<p class="description">Compatible Mode omits recognized WP Super Cache generated pages/metadata and LiteSpeed generated CSS/JS in their default locations. Exact exclusions are recorded in the manifest. Cache settings, plugins, uploads and unknown paths remain protected. After restore, purge/rebuild the cache before serving visitors.</p><p id="mr-compatible-cache" class="description"></p>';
        echo '<p><label>What would you like to back up? <select id="mr-compatible-type"><option value="files">Files Backup</option><option value="database">Database Backup</option><option value="full">Full Backup</option></select></label></p><div class="mr-compatible-actions"><button type="button" class="button button-primary" id="mr-compatible-start">Choose folder &amp; start</button><button type="button" class="button" id="mr-compatible-resume">Continue backup</button><button type="button" class="button" id="mr-compatible-cancel">Stop / clear job</button></div>';
        echo '<div class="mr-compatible-progress"><progress id="mr-compatible-progress" max="100" value="0"></progress><p id="mr-compatible-status" role="status" aria-live="polite">Ready to start. Your backup stays on your computer.</p></div><details class="mr-compatible-options"><summary>Recovery options and details</summary><p id="mr-compatible-detail" class="description">Jobs last 24 hours. Continue is available only for a safe checkpoint; existing local files are checked first.</p><p id="mr-compatible-diagnostic" class="description" role="status">No failure recorded.</p><p>New jobs: Inventory &rarr; Database (Full / Database only) &rarr; Files with per-file Verification &rarr; Collection verification. Source checked measures per-file SHA-256 rereading, not local ZIP readback. Legacy jobs retain their strict final source check. The progress bar measures acknowledged file bytes; it does not measure overall completion.</p><p>New jobs capture a fixed inventory of paths over a time interval. Each file is bound at its first read and sealed after all its ranges are reread with SHA-256. Later changes to sealed files and paths added after directory inventory are outside this collection. This is not a point-in-time snapshot or a common files/database snapshot. Continuously changing files may fail; no inventoried file is silently skipped. Capture times are UTC. Pause coordinated writes/updates for application consistency.</p><p><button type="button" class="button" id="mr-compatible-reduce">Retry with smaller file parts</button></p><p><label>Resume automatic downloads: select your saved parts <input id="mr-compatible-local" type="file" multiple accept=".zip"></label></p><p>Browsers without folder access use automatic downloads. Set an empty download folder and allow multiple downloads. Local persistence remains unverified until you check the files.</p><p>SQL uses one consistent snapshot request, streamed through compression: up to 256 MiB SQL and a 64 MiB compressed response. Larger exports fail clearly; Direct Streaming remains available.</p></details><p class="mr-compatible-footnote">Keep backups private. Use the included offline restore helper to verify and restore all files; download completion alone does not certify restoration.</p></div></div>';
        wp_enqueue_script('maintenance-reporter-compatible', plugins_url('compatible.js', __FILE__), [], Bootstrap::VERSION . '-20261210', true);
        echo '</div><div class="mr-backup-grid">';
        $descriptions = ['files' => ['portfolio', 'ZIP archive', 'WordPress files, plugins, themes and uploads. Up to 50,000 files; linked or external directories are refused.'], 'database' => ['database', 'SQL export', 'InnoDB tables for this installation, including WooCommerce. Maximum raw row size: 8 MiB.'], 'full' => ['cloud-saved', 'ZIP + SQL', 'Website files and a database snapshot together. Live files and database are not one atomic snapshot.']];
        foreach (self::TYPES as $type => $label) {
            [$icon, $format, $description] = $descriptions[$type];
            echo '<section class="mr-panel mr-backup-card mr-backup-' . esc_attr($type) . '"><span class="mr-backup-icon">' . Dashboard::icon($icon) . '</span><p class="mr-eyebrow">' . esc_html__($format, 'maintenance-reporter') . '</p><h2>' . esc_html__($label, 'maintenance-reporter') . '</h2><p>' . esc_html__($description, 'maintenance-reporter') . '</p><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="mr_backup_download"><input type="hidden" name="backup_type" value="' . esc_attr($type) . '">';
            wp_nonce_field('mr_backup_download_' . $type);
            submit_button(__('Download', 'maintenance-reporter') . ' · ' . __($label, 'maintenance-reporter'), 'primary', 'submit', false);
            echo '</form><small>' . esc_html__('Direct download · no server copy retained', 'maintenance-reporter') . '</small></section>';
        }
        echo '</div><p><a href="' . esc_url(admin_url('admin.php?page=maintenance-reporter-backup-center#backup-history')) . '">' . esc_html__('View backup operations and manual records', 'maintenance-reporter') . '</a></p>';
    }
    public static function record(string $run, string $type, string $phase, string $status = 'unknown'): void
    {
        $event = ['event_uuid' => wp_generate_uuid4(), 'run_uuid' => $run, 'kind' => 'backup_record', 'source' => 'backup',
            'verification' => 'unverified', 'status' => $status, 'actor_user_id' => get_current_user_id(),
            'client_summary' => 'Backup Center ' . $type . ' [' . $run . ']: ' . $phase . '. Browser save and restore unverified.'];
        $a = Authority::start('record', ['backup_run' => $run, 'phase' => $phase]);
        try { $store = new WpStore(null, $a); $store->arm(); $store->create($event); $a->finish(); }
        finally { $a->release(); }
    }
    public static function endpoint(): never
    {
        try { self::authorize(); }
        catch (\Throwable $error) { wp_die('Backup access denied or installation unavailable.', '', ['response' => 403]); exit; }
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { wp_die('Method not allowed.', '', ['response' => 405]); exit; }
        $type = $_POST['backup_type'] ?? '';
        if (!is_string($type) || !isset(self::TYPES[$type])) { wp_die('Invalid backup type.', '', ['response' => 400]); exit; }
        check_admin_referer('mr_backup_download_' . $type);
        $run = wp_generate_uuid4(); $terminal = false; $started = false; $streaming = false;
        $snapshot = null; $mutex = null; $output = null; $input = null;
        ignore_user_abort(true);
        register_shutdown_function(static function () use (&$terminal, &$started, $run, $type): void {
            if ($started && !$terminal) {
                try { self::record($run, $type, 'interrupted or indeterminate', 'failure'); } catch (\Throwable $ignored) {}
            }
        });
        try {
            $mutex = Primary::open();
            if (!$mutex->mutex('mrbackup:' . substr(hash('sha256', DB_NAME . ':' . ABSPATH), 0, 48), true)) {
                throw new \RuntimeException('Another backup is running.');
            }
            self::record($run, $type, 'started; no completed download established'); $started = true;
            if ($type !== 'database' && (PHP_INT_SIZE !== 8 || !function_exists('mb_check_encoding') || !extension_loaded('zlib'))) {
                throw new \RuntimeException('ZIP requires 64-bit PHP, mbstring and zlib.');
            }
            $files = $type === 'database' ? null : new BackupFiles();
            if ($files !== null) {
                $entries = 0;
                foreach ($files->files() as [$name, $path]) {
                    if (++$entries > 50000) { throw new \RuntimeException('The 50000 file safety limit was exceeded.'); }
                    $probe = $files->open($name, $path); fclose($probe);
                }
                $files->excluded = [];
            }
            $snapshot = $type === 'files' ? null : new BackupDatabase();
            if (headers_sent()) { throw new \RuntimeException('Output already started.'); }
            while (ob_get_level() > 0) {
                if (!ob_end_clean()) { throw new \RuntimeException('Output buffering cannot be disabled.'); }
            }
            @ini_set('zlib.output_compression', '0');
            if (ini_get('zlib.output_compression')) { throw new \RuntimeException('Output compression cannot be disabled.'); }
            self::authorize();
            nocache_headers();
            header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
            header('X-Content-Type-Options: nosniff'); header('X-Accel-Buffering: no');
            header('Content-Type: ' . ($type === 'database' ? 'application/sql' : 'application/zip'));
            header('Content-Disposition: attachment; filename="' . self::downloadName($type, $run) . '"');
            $streaming = true; $checked = microtime(true); $sent = 0;
            $output = BackupStream::open(static function (string $data) use (&$checked, &$sent): void {
                if (microtime(true) - $checked >= 2.0) { self::authorize(); $checked = microtime(true); }
                for ($offset = 0, $length = strlen($data); $offset < $length; $offset += 65536) {
                    $piece = substr($data, $offset, 65536); echo $piece; $sent += strlen($piece); flush();
                    if (connection_aborted()) { throw new \RuntimeException('Download connection interrupted.'); }
                }
            });
            if ($type === 'database') {
                $pending = '';
                foreach ($snapshot->sql() as $piece) {
                    $pending .= $piece;
                    if (strlen($pending) >= 65536) {
                        if (fwrite($output, $pending) !== strlen($pending)) { throw new \RuntimeException('Output failed.'); }
                        $pending = '';
                    }
                }
                if ($pending !== '' && fwrite($output, $pending) !== strlen($pending)) { throw new \RuntimeException('Output failed.'); }
            } else {
                $zip = new ZipStream(outputStream: $output, sendHttpHeaders: false, defaultDeflateLevel: 1);
                if ($snapshot !== null) {
                    $input = BackupStream::open($snapshot->sql());
                    $zip->addFileFromStream('database.sql', $input); fclose($input); $input = null;
                    $snapshot->close();
                }
                foreach ($files->files() as [$name, $path]) {
                    if (++$files->count > 50000) { throw new \RuntimeException('The 50000 file safety limit was exceeded.'); }
                    $input = $files->open($name, $path); $before = fstat($input);
                    // Read through EOF so deflate is finalized even for an empty file or an exact block multiple.
                    $zip->addFileFromStream('wordpress/' . $name, $input);
                    clearstatcache(true, $path); $after = @stat($path);
                    fclose($input); $input = null;
                    if (!$after || $before['size'] !== $after['size'] || $before['mtime'] !== $after['mtime'] || $before['ino'] !== $after['ino']) {
                        throw new \RuntimeException('File changed during download.');
                    }
                    $files->bytes += $before['size'];
                }
                $zip->addFile('backup-manifest.json', json_encode(['format' => 1, 'operation' => $run, 'type' => $type,
                    'server_stream_payload_complete' => true, 'browser_save_verified' => false, 'restore_verified' => false,
                    'files' => $files->count, 'file_bytes' => $files->bytes, 'excluded_directories' => $files->excluded,
                    'tables' => $snapshot?->tables(), 'database_rows' => $snapshot?->rows,
                    'consistency' => 'InnoDB consistent database snapshot. Live files; no atomic file/database snapshot. Pause writes/updates. Only installation-prefix tables; no routines/events or DB users/grants.'], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
                $zip->finish();
            }
            $snapshot?->close();
            if (connection_aborted()) { throw new \RuntimeException('Download connection interrupted.'); }
            self::record($run, $type, 'server streaming finished; ' . $sent . ' bytes'); $terminal = true;
        } catch (\Throwable $error) {
            $snapshot?->close();
            $category = self::failureCategory($error);
            if ($started) {
                try { self::record($run, $type, ($streaming ? 'stream failed or interrupted' : 'preflight refused') . '; ' . $category, 'failure'); $terminal = true; }
                catch (\Throwable $ignored) { /* Durable started record remains unknown if logging is unavailable. */ }
            }
            if (!$streaming) {
                // Fixed categories only: never send SQL, absolute paths or driver exceptions to the browser.
                wp_die(esc_html('Backup could not start: ' . $category . '. Review backup history before retrying.'), '', ['response' => 500]);
            }
            // After headers, emit no HTML or SQL error text and never finalize a failed ZIP.
        } finally {
            if (is_resource($input)) { fclose($input); }
            if (is_resource($output)) { fclose($output); }
            $snapshot?->close();
            if ($mutex !== null) {
                try { $mutex->mutex('mrbackup:' . substr(hash('sha256', DB_NAME . ':' . ABSPATH), 0, 48), false); } catch (\Throwable $ignored) {}
            }
        }
        exit;
    }
}
