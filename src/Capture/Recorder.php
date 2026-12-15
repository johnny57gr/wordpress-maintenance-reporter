<?php
declare(strict_types=1);

namespace JPTC\MaintenanceReporter\Capture;

use JPTC\MaintenanceReporter\Storage\Validation;
use JPTC\MaintenanceReporter\Storage\WpStore;

final class Recorder
{
    private static ?self $instance = null;
    private static bool $lost = false;
    private WpStore $store;
    private string $run;
    private array $attempts = [];
    private array $byComponent = [];
    private array $failedAutomatic = [];
    private bool $maintained = false;

    private function __construct()
    {
        $this->store = new WpStore(); $this->run = wp_generate_uuid4();
        add_action('shutdown', function (): void {
            try { $this->close(); } catch (\Throwable $ignored) { self::poison(); }
        }, PHP_INT_MAX);
    }

    public static function instance(): self { return self::$instance ??= new self(); }
    public static function poison(): void { self::$lost = true; }

    private static function identity(array $extra): ?array
    {
        if (($extra['action'] ?? 'update') !== 'update') { return null; }
        foreach (['plugin', 'theme'] as $type) {
            $key = $extra[$type] ?? null;
            if (is_string($key) && strlen($key) <= 191 && preg_match('~^[A-Za-z0-9][A-Za-z0-9._/-]*$~D', $key) && !str_contains($key, '..')
                && !($type === 'plugin' && $key === 'maintenance-reporter/maintenance-reporter.php')) {
                return [$type, $key];
            }
        }
        return null;
    }

    private static function version(mixed $version): ?string
    {
        return is_string($version) && preg_match('/^[A-Za-z0-9][A-Za-z0-9.+_\-]{0,63}$/D', $version) ? $version : null;
    }

    private static function observe(string $type, string $key): ?string
    {
        if ($type === 'core') {
            // Read the installed file, not the stale request-global version after an update.
            $path = ABSPATH . 'wp-includes/version.php';
            if (!is_file($path)) { return null; }
            $wp_version = null;
            include $path;
            return self::version($wp_version);
        }
        // Only the exact validated component. Never scan installed inventory.
        $root = $type === 'plugin' ? WP_PLUGIN_DIR : get_theme_root($key);
        $path = $root . '/' . $key . ($type === 'theme' ? '/style.css' : '');
        $real = realpath($path); $base = realpath($root);
        if (!$real || !$base || !str_starts_with(str_replace('\\', '/', $real), str_replace('\\', '/', $base) . '/') || !is_file($real)) { return null; }
        return self::version(get_file_data($real, ['version' => 'Version'])['version'] ?? null);
    }

    private function start(string $type, string $key, bool $auto, ?string $target, ?string $hook = null): int
    {
        if (!$this->maintained) {
            $this->maintained = true;
            try { \JPTC\MaintenanceReporter\Maintenance::run(true, null, false); } catch (\Throwable $ignored) { self::poison(); }
        }
        $this->store->arm();
        if (count($this->attempts) >= 100) { self::poison(); throw new \RuntimeException('Capture bound reached.'); }
        $id = $this->store->create(['event_uuid' => wp_generate_uuid4(), 'run_uuid' => $this->run,
            'kind' => 'update', 'component_type' => $type, 'component_key' => $key,
            'from_version' => self::observe($type, $key), 'target_version' => $target,
            'source' => $auto ? 'automatic' : ((defined('WP_CLI') && WP_CLI) ? 'cli' : 'unknown'),
            'status' => 'unknown', 'verification' => 'unverified', 'client_summary' => $type === 'core' ? 'WordPress Core update observed; outcome unknown.' : 'Component update observed; outcome unknown.']);
        $this->attempts[$id] = ['type' => $type, 'key' => $key, 'auto' => $auto, 'target' => $target, 'bound' => false, 'ambiguous' => false];
        $this->byComponent[$type . ':' . $key][] = $id;
        // A killed native update request still gets a bounded expiry pass without an admin visit.
        if (function_exists('wp_next_scheduled')) { \JPTC\MaintenanceReporter\Maintenance::scheduleRecovery(time() + 610); }
        // Repeated same-component attempts in one request lack a native per-attempt final token.
        // Keep separate events, but quarantine callbacks rather than choose the newest one.
        if (count($this->byComponent[$type . ':' . $key]) > 1) {
            foreach ($this->byComponent[$type . ':' . $key] as $candidate) {
                $this->attempts[$candidate]['ambiguous'] = true;
                $this->store->flag($candidate, 2);
            }
        }
        $this->fact($id, 'attempt_started', ['hook' => $hook ?? ($auto ? 'pre_auto_update' : 'upgrader_package_options'), 'result' => 'pending']);
        return $id;
    }

    private function fact(int $id, string $type, array $payload): void
    {
        $json = Validation::evidence($type, $payload);
        $this->store->append($id, $type, $payload, hash('sha256', $type . $json));
    }

    private function candidate(string $type, string $key): ?int
    {
        $ids = $this->byComponent[$type . ':' . $key] ?? [];
        return count($ids) === 1 && !$this->attempts[$ids[0]]['ambiguous'] ? $ids[0] : null;
    }

    public function automatic(string $type, mixed $item): void
    {
        if (!is_object($item)) { return; }
        $identity = $type === 'core' ? ['core', 'wordpress'] : self::identity([$type => $item->$type ?? null]);
        if ($identity) {
            try { $this->start(...[...$identity, true, self::version($type === 'core' ? ($item->version ?? null) : ($item->new_version ?? null))]); }
            catch (\Throwable $e) { $this->failedAutomatic[implode(':', $identity)] = true; throw $e; }
        }
    }

    public function coreDownload(mixed $reply): void
    {
        if (isset($this->failedAutomatic['core:wordpress'])) { return; }
        $id = $this->candidate('core', 'wordpress');
        if ($id === null || !$this->attempts[$id]['auto'] || $this->attempts[$id]['bound']) {
            $id = $this->start('core', 'wordpress', false, null, 'upgrader_pre_download');
        }
        $this->attempts[$id]['bound'] = true;
        if (is_wp_error($reply)) {
            $this->fact($id, 'install_result', ['hook' => 'upgrader_pre_download', 'result' => 'failure', 'error_category' => 'download']);
        }
    }

    public function coreUpdated(mixed $version): void
    {
        $id = $this->candidate('core', 'wordpress');
        $version = self::version($version);
        // An unarmed or ambiguous callback never creates an event or selects the latest attempt.
        if ($id === null || !$this->attempts[$id]['bound'] || $version === null) { return; }
        $this->fact($id, 'install_result', ['hook' => '_core_updated_successfully', 'result' => 'success', 'version' => $version]);
    }

    public function package(array $extra): void
    {
        $identity = self::identity($extra); if (!$identity) { return; }
        [$type, $key] = $identity;
        if (isset($this->failedAutomatic[$type . ':' . $key])) { return; }
        $id = $this->candidate($type, $key);
        if ($id === null || !$this->attempts[$id]['auto'] || $this->attempts[$id]['bound']) {
            $id = $this->start($type, $key, false, null);
        }
        $this->attempts[$id]['bound'] = true;
    }

    private static function outcome(mixed $result, bool $final): string
    {
        if (is_wp_error($result)) {
            $codes = $result->get_error_codes();
            if (in_array('plugin_update_fatal_error_rollback_successful', $codes, true)) { return 'rollback'; }
            if (in_array('plugin_update_fatal_error_rollback_failed', $codes, true)) { return 'rollback_failed'; }
            return $codes ? 'failure' : 'unknown';
        }
        if (is_array($result) && isset($result['source'], $result['destination'])) { return 'success'; }
        return $final && $result === true ? 'success' : 'unknown';
    }

    public function install(mixed $result, array $extra): void
    {
        $identity = self::identity($extra); if (!$identity) { return; }
        $id = $this->candidate(...$identity);
        if ($id !== null) { $this->fact($id, 'install_result', ['hook' => 'upgrader_install_package_result', 'result' => self::outcome($result, false)]); }
    }

    public function complete(mixed $upgrader, array $extra): void
    {
        $type = $extra['type'];
        $keys = isset($extra[$type]) ? [$extra[$type]] : ($extra[$type . 's'] ?? []);
        foreach (array_slice(is_array($keys) ? $keys : [], 0, 100) as $key) {
            $identity = self::identity([$type => $key]); if (!$identity) { continue; }
            // Completion cannot arm a run, select the latest event or mint fresh authority.
            // A bulk requested-item list is not per-item result evidence.
        }
    }

    public function finals(array $results): void
    {
        foreach (['plugin', 'theme', 'core'] as $type) {
            foreach (array_slice($results[$type] ?? [], 0, 100) as $entry) {
                if (!is_object($entry) || !is_object($entry->item ?? null)) { continue; }
                $identity = $type === 'core' ? ['core', 'wordpress'] : self::identity([$type => $entry->item->$type ?? null]); if (!$identity) { continue; }
                $id = $this->candidate(...$identity);
                if ($id !== null && $this->attempts[$id]['auto']) {
                    if ($type === 'core' && ($this->attempts[$id]['target'] === null || $this->attempts[$id]['target'] !== self::version($entry->item->version ?? null))) { continue; }
                    $result = $entry->result ?? null;
                    $outcome = $type === 'core' && self::version($result) !== null && $result === $entry->item->version ? 'success' : self::outcome($result, true);
                    $this->fact($id, 'automatic_result', ['hook' => 'automatic_updates_complete', 'result' => $outcome]);
                }
            }
        }
    }

    private function close(): void
    {
        foreach ($this->attempts as $id => $attempt) {
            try {
                if (self::$lost) { $this->store->flag($id, 4); }
                $v = self::observe($attempt['type'], $attempt['key']);
                if ($v !== null) { $this->fact($id, 'version_observed', ['hook' => 'shutdown', 'version' => $v]); }
                $this->store->close($id);
            } catch (\Throwable $ignored) { self::poison(); }
        }
    }

    /** Privileged admin only; one primary-key page, maximum 25 events / 65 facts each. */
    public static function recover(): void
    {
        \JPTC\MaintenanceReporter\Capabilities::require(\JPTC\MaintenanceReporter\Capabilities::MANAGE);
        // Lean 1.0: expire observations, but do not automatically purge history.
        \JPTC\MaintenanceReporter\Maintenance::run(false, null, false);
    }
}
