<?php
declare(strict_types=1);

namespace JPTC\MaintenanceReporter;

final class Bootstrap
{
    public const VERSION = '1.0.0-rc.8.1';
    private static bool $loaded = false;

    public static function register(string $file): void
    {
        register_activation_hook($file, [self::class, 'activate']);
        register_deactivation_hook($file, [self::class, 'deactivate']);
        add_action('admin_init', [self::class, 'admin']);
        add_action('admin_menu', static function (): void {
            if (is_multisite()) { return; }
            self::load();
            if (current_user_can('manage_options')) { AdminPages::register(); }
            elseif (ClientAccess::allowed()) {
                add_action('admin_enqueue_scripts', static function (): void {
                    if (($_GET['page'] ?? '') === 'maintenance-reporter-reports') {
                        wp_enqueue_style('maintenance-reporter-admin', plugins_url('admin.css', __FILE__), [], self::VERSION);
                    }
                });
                add_menu_page('Monthly reports', 'Monthly reports', 'read', 'maintenance-reporter-reports', [Reports::class, 'screen'], 'dashicons-media-document');
            }
        });
        add_action('admin_post_mr_monthly_report', static function (): void { self::load(); Reports::endpoint(); });
        add_action('admin_post_mr_report_selector', static function (): void { self::load(); Reports::clientSelector(); });
        add_action('admin_post_nopriv_mr_report_selector', static function (): void { auth_redirect(); });
        add_action('admin_init', static function (): void {
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || basename($_SERVER['SCRIPT_NAME'] ?? '') !== 'admin.php'
                || ($_GET['page'] ?? '') !== 'maintenance-reporter-reports') { return; }
            self::load();
            if (!current_user_can(Capabilities::MANAGE) && ClientAccess::allowed()) {
                $args = ['action' => 'mr_report_selector'];
                foreach (['year', 'month'] as $field) { if (isset($_GET[$field]) && is_string($_GET[$field])) { $args[$field] = $_GET[$field]; } }
                wp_safe_redirect(add_query_arg($args, admin_url('admin-post.php'))); exit;
            }
        }, 0);
        add_action('admin_post_nopriv_mr_monthly_report', static function (): void { auth_redirect(); });
        add_action('admin_post_mr_backup_download', static function (): void { self::load(); BackupCenter::endpoint(); });
        add_action('wp_ajax_mr_compatible', static function (): void { self::load(); CompatibleBackup::endpoint(); });
        add_action('mr_compatible_cleanup', static function ($attempt = 0): void {
            self::load(); CompatibleBackup::cleanupCron((int) $attempt);
        });
        add_action('mr_recovery', static function (): void { self::load(); Maintenance::maybeRecover(true); });
        add_action('admin_post_mr_retry_cleanup', static function (): void {
            self::load(); Capabilities::require(Capabilities::MANAGE);
            check_admin_referer('mr_retry_cleanup'); wp_clear_scheduled_hook('mr_compatible_cleanup'); CompatibleBackup::cleanupCron();
            wp_safe_redirect(admin_url('admin.php?page=maintenance-reporter-backup-center')); exit;
        });
        add_action('admin_notices', static function (): void {
            if (!current_user_can('manage_options')) { return; }
            if (get_option('mr_compatible_cleanup_failure', false)) {
                echo '<div class="notice notice-warning"><p>' . esc_html__('Maintenance Reporter: backup checkpoint cleanup is pending. Data has been retained. Review storage permissions and retry cleanup.', 'maintenance-reporter')
                    . ' <a href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=mr_retry_cleanup'), 'mr_retry_cleanup')) . '">' . esc_html__('Retry cleanup', 'maintenance-reporter') . '</a></p></div>';
            }
            if (get_transient('mr_recovery_failure')) {
                echo '<div class="notice notice-warning"><p>' . esc_html__('Maintenance Reporter: observation recovery is pending. Automatic retry is scheduled; review the installation if this notice persists.', 'maintenance-reporter') . '</p></div>';
            }
        });
        add_action('admin_post_nopriv_mr_backup_download', static function (): void { wp_die('Forbidden', '', ['response' => 403]); });
        // Closures register cheaply; capture classes/options/storage remain untouched on frontend.
        add_action('pre_auto_update', static function ($type, $item): void {
            if (in_array($type, ['plugin', 'theme', 'core'], true)) { self::capture('automatic', $type, $item); }
        }, PHP_INT_MAX, 2);
        add_filter('upgrader_package_options', static function ($options) {
            $extra = is_array($options) ? ($options['hook_extra'] ?? []) : [];
            if (is_array($extra) && ($extra['action'] ?? 'update') === 'update' && (isset($extra['plugin']) || isset($extra['theme']))) {
                self::capture('package', $extra);
            }
            return $options;
        }, PHP_INT_MAX);
        // Core_Upgrader bypasses WP_Upgrader::run/package_options entirely.
        add_filter('upgrader_pre_download', static function ($reply, $package, $upgrader) {
            if ($upgrader instanceof \Core_Upgrader) { self::capture('coreDownload', $reply); }
            return $reply;
        }, PHP_INT_MAX, 3);
        add_action('_core_updated_successfully', static function ($version): void {
            self::capture('coreUpdated', $version);
        }, PHP_INT_MAX);
        add_filter('upgrader_install_package_result', static function ($result, $extra) {
            if (is_array($extra) && (isset($extra['plugin']) || isset($extra['theme']))) { self::capture('install', $result, $extra); }
            return $result;
        }, PHP_INT_MAX, 2);
        add_action('upgrader_process_complete', static function ($upgrader, $extra): void {
            if (is_array($extra) && ($extra['action'] ?? '') === 'update' && in_array($extra['type'] ?? '', ['plugin', 'theme'], true)) {
                self::capture('complete', $upgrader, $extra);
            }
        }, PHP_INT_MAX, 2);
        add_action('automatic_updates_complete', static function ($results): void {
            if (is_array($results) && (isset($results['plugin']) || isset($results['theme']) || isset($results['core']))) { self::capture('finals', $results); }
        }, PHP_INT_MAX);
        add_action('admin_init', static function (): void {
            if (defined('DOING_AJAX') && DOING_AJAX && ($_REQUEST['action'] ?? '') === 'mr_compatible') { return; }
            if (is_multisite() || !current_user_can('manage_options')) { return; }
            self::load(); Maintenance::maybeRecover();
        }, 20);
    }

    private static function capture(string $method, mixed ...$args): void
    {
        try {
            self::load();
            if (!is_multisite()) { Capture\Recorder::instance()->$method(...$args); }
        } catch (\Throwable $ignored) {
            // Never interrupt the native updater or expose SQL/error payloads.
            if (class_exists(Capture\Recorder::class, false)) { Capture\Recorder::poison(); }
        }
    }

    public static function load(): void
    {
        if (self::$loaded) {
            return;
        }
        self::$loaded = true;
        spl_autoload_register(static function (string $class): void {
            $prefix = __NAMESPACE__ . '\\';
            if (!str_starts_with($class, $prefix)) {
                return;
            }
            $relative = substr($class, strlen($prefix));
            if (!preg_match('/^[A-Za-z][A-Za-z0-9]*(?:\\\\[A-Za-z][A-Za-z0-9]*)*$/D', $relative)) {
                return;
            }
            $path = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';
            if (is_file($path)) {
                require_once $path;
            }
        });
    }

    public static function activate(bool $networkWide = false): void
    {
        self::load();
        Lifecycle::activate($networkWide);
    }

    public static function deactivate(): void
    {
        self::load();
        Capabilities::require(Capabilities::MANAGE);
        CompatibleBackup::discard();
        Lifecycle::pause();
        wp_clear_scheduled_hook('mr_recovery'); wp_clear_scheduled_hook('mr_compatible_cleanup');
        delete_transient('mr_recovery_cooldown'); delete_transient('mr_recovery_failure');
        delete_option('mr_compatible_cleanup_failure');
    }

    public static function admin(): void
    {
        if (defined('DOING_AJAX') && DOING_AJAX && ($_REQUEST['action'] ?? '') === 'mr_compatible') { return; }
        $page = $_GET['page'] ?? '';
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && is_string($page) && str_starts_with($page, 'maintenance-reporter')) {
            self::load();
            AdminPages::guardPost();
        }
        if (is_multisite() || !current_user_can('manage_options')) {
            return;
        }
        // Screens and download/report endpoints perform their own fresh checks.
        // Unrelated admin and heartbeat requests need no primary SQL session.
    }
}
