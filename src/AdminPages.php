<?php
declare(strict_types=1);
namespace JPTC\MaintenanceReporter;

use JPTC\MaintenanceReporter\Storage\Validation;

final class AdminPages
{
    private const PAGES = ['maintenance-reporter-dashboard' => 'Dashboard', 'maintenance-reporter' => 'History',
        'maintenance-reporter-manual' => 'Manual maintenance', 'maintenance-reporter-backups' => 'Backup records',
        'maintenance-reporter-settings' => 'Settings', 'maintenance-reporter-reports' => 'Monthly reports',
        'maintenance-reporter-clients' => 'Client access', 'maintenance-reporter-backup-center' => 'Backup Center'];

    public static function register(): void
    {
        AdminHistory::register();
        foreach (self::PAGES as $slug => $label) {
            add_submenu_page('maintenance-reporter', __($label, 'maintenance-reporter'), __($label, 'maintenance-reporter'),
                Capabilities::MANAGE, $slug, $slug === 'maintenance-reporter' ? [AdminHistory::class, 'render'] : [self::class, 'render']);
        }
        add_action('admin_enqueue_scripts', static function (): void {
            $page = $_GET['page'] ?? '';
            if (!is_string($page) || !isset(self::PAGES[$page])) { return; }
            wp_enqueue_style('maintenance-reporter-admin', plugins_url('admin.css', __FILE__), [], Bootstrap::VERSION . '-20261210');
            wp_enqueue_script('maintenance-reporter-admin', plugins_url('admin.js', __FILE__), [], Bootstrap::VERSION, true);
        });
    }

    public static function header(string $title, string $page): void
    {
        echo '<div class="wrap mr-admin' . ($page === 'maintenance-reporter-dashboard' ? ' mr-screen-dashboard' : '') . '"><header class="mr-plugin-header"><div class="mr-brand-lockup"><span class="mr-logo dashicons dashicons-chart-line" aria-hidden="true"></span><div><p class="mr-brand">' . esc_html__('Maintenance Reporter', 'maintenance-reporter') . '</p><p class="mr-tagline">' . esc_html__('Website Maintenance & Reports', 'maintenance-reporter') . '</p></div></div><nav class="nav-tab-wrapper" aria-label="' . esc_attr__('Maintenance navigation', 'maintenance-reporter') . '">';
        $tabs = ['maintenance-reporter-dashboard' => ['Dashboard', 'admin-home'], 'maintenance-reporter' => ['History', 'list-view'], 'maintenance-reporter-backup-center' => ['Backups', 'database'], 'maintenance-reporter-reports' => ['Monthly reports', 'media-document'], 'maintenance-reporter-settings' => ['Settings', 'admin-settings']];
        $parent = match ($page) { 'maintenance-reporter-manual', 'maintenance-reporter-backups' => 'maintenance-reporter', 'maintenance-reporter-clients' => 'maintenance-reporter-reports', default => $page };
        foreach ($tabs as $slug => [$label, $icon]) {
            echo '<a class="nav-tab' . ($slug === $parent ? ' nav-tab-active' : '') . '" href="' . esc_url(admin_url('admin.php?page=' . $slug)) . '"' . ($slug === $page ? ' aria-current="page"' : '') . '>' . Dashboard::icon($icon) . esc_html__($label, 'maintenance-reporter') . '</a>';
        }
        echo '</nav></header><div class="mr-page-heading"><h1>' . esc_html__($title, 'maintenance-reporter') . '</h1><p class="mr-context">' . esc_html(get_bloginfo('name')) . ' <span>· ' . esc_html(Bootstrap::VERSION) . '</span></p></div>';
    }

    private static function value(string $key, string $default = ''): string
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { return $default; }
        $value = $_POST[$key] ?? $default;
        if (!is_string($value)) { throw new \InvalidArgumentException('Invalid field.'); }
        return wp_unslash($value);
    }

    public static function render(): void
    {
        if (is_multisite() || !current_user_can(Capabilities::MANAGE)) {
            wp_die(esc_html__('You are not allowed to manage maintenance records.', 'maintenance-reporter'), '', ['response' => 403]);
            return;
        }
        $page = $_GET['page'] ?? '';
        if (!is_string($page) || !isset(self::PAGES[$page])) { return; }
        self::header(self::PAGES[$page], $page);
        if (!Lifecycle::isInitialized()) {
            self::notice('Initialization or recovery requires review. Records are unavailable.', false);
            echo '</div>'; return;
        }
        try {
            if ($page === 'maintenance-reporter-reports') { Reports::selector(); }
            elseif ($page === 'maintenance-reporter-clients') { ClientAccess::screen(); }
            elseif ($page === 'maintenance-reporter-dashboard') { Dashboard::render(); }
            elseif ($page === 'maintenance-reporter-settings') { self::settings(); }
            elseif ($page === 'maintenance-reporter-backup-center') { BackupCenter::screen(); }
            else { self::form($page === 'maintenance-reporter-backups'); }
        } catch (\Throwable $error) {
            self::notice('The operation could not be completed. Review the installation before retrying. Existing records are preserved.', false);
        }
        echo '</div>';
    }

    private static function notice(string $message, bool $success): void
    {
        echo '<div role="status" class="notice notice-' . ($success ? 'success' : 'error') . '"><p>' . esc_html__($message, 'maintenance-reporter') . '</p></div>';
    }

    private static function authorizePost(string $action): void
    {
        if (!current_user_can(Capabilities::MANAGE)) { wp_die('Forbidden', '', ['response' => 403]); }
        check_admin_referer($action);
    }

    /** Run at admin_init, before WordPress sends the admin page body. */
    public static function guardPost(): void
    {
        $page = $_GET['page'] ?? '';
        if (!is_string($page) || !isset(self::PAGES[$page])) { return; }
        if (is_multisite() || !current_user_can(Capabilities::MANAGE)) { wp_die('Forbidden', '', ['response' => 403]); }
        $action = match ($page) {
            'maintenance-reporter-manual' => 'mr_manual_record',
            'maintenance-reporter-backups' => 'mr_backup_record',
            'maintenance-reporter-settings' => 'mr_settings',
            'maintenance-reporter-clients' => 'mr_client_access',
            default => null,
        };
        if ($action === null) { wp_die('Method not allowed', '', ['response' => 405]); }
        self::authorizePost($action);
    }

    private static function input(string $key, string $label, string $value, string $type = 'text', int $max = 255, bool $required = true): void
    {
        echo '<tr><th scope="row"><label for="mr-' . esc_attr($key) . '">' . esc_html__($label, 'maintenance-reporter') . '</label></th><td><input class="regular-text" id="mr-' . esc_attr($key) . '" name="' . esc_attr($key) . '" type="' . esc_attr($type) . '" value="' . esc_attr($value) . '"' . ($required ? ' required' : '') . ($type === 'datetime-local' ? ' step="1"' : ' data-byte-limit="' . $max . '" aria-describedby="mr-' . esc_attr($key) . '-help" placeholder="' . esc_attr__($key === 'provider' ? 'e.g. Hosting provider' : 'e.g. Monthly backup job', 'maintenance-reporter') . '"') . '>';
        if ($type !== 'datetime-local') { self::byteHelp($key, $max); }
        echo '</td></tr>';
    }

    private static function byteHelp(string $key, int $max): void
    {
        echo '<p class="description" id="mr-' . esc_attr($key) . '-help">' . esc_html(sprintf(__('Up to %d UTF-8 bytes. Greek letters usually use 2 bytes; emoji may use 4. No links, markup or credentials.', 'maintenance-reporter'), $max)) . ' <span class="mr-byte-count" aria-live="polite"></span></p>';
    }

    private static function form(bool $backup): void
    {
        $action = $backup ? 'mr_backup_record' : 'mr_manual_record';
        $zone = Settings::get()['reporting_timezone'];
        $defaults = static fn () => ['record_uuid' => wp_generate_uuid4(), 'occurred_at' => Presentation::date(gmdate('Y-m-d H:i:s'), $zone, 'Y-m-d\TH:i:s'), 'summary' => '', 'provider' => '', 'reference' => '', 'status' => 'unknown', 'dst_occurrence' => ''];
        $values = $defaults();
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            self::authorizePost($action);
            try {
                foreach ($values as $key => $default) { $values[$key] = self::value($key, $default); }
                $summaryText = preg_replace('/\R/u', ' ', $values['summary']);
                try { $summary = trim(Validation::text($summaryText, $backup ? 120 : 255)); }
                catch (\InvalidArgumentException $error) { throw new \InvalidArgumentException($backup ? 'Backup notes must be plain text within 120 UTF-8 bytes.' : 'Work description must be plain text within 255 UTF-8 bytes.'); }
                if ($summary === '') { throw new \InvalidArgumentException('Enter a description of the work or backup scope.'); }
                if ($backup) {
                    try { $provider = trim(Validation::text($values['provider'], 50)); $reference = trim(Validation::text($values['reference'], 50)); }
                    catch (\InvalidArgumentException $error) { throw new \InvalidArgumentException('Provider and reference must each be plain text within 50 UTF-8 bytes.'); }
                    if ($provider === '' || $reference === '') { throw new \InvalidArgumentException('Enter the backup provider and a non-secret reference.'); }
                    $summary .= ' | Provider: ' . $provider . ' | Reference: ' . $reference;
                }
                try { $date = Presentation::localToUtc($values['occurred_at'], $zone, $values['dst_occurrence']); }
                catch (\InvalidArgumentException $error) {
                    if (str_starts_with($error->getMessage(), 'This local time')) { throw $error; }
                    throw new \InvalidArgumentException('Enter a valid local date and time in the reporting timezone.');
                }
                if ($date > gmdate('Y-m-d H:i:s')) { throw new \InvalidArgumentException('The recorded time must not be in the future.'); }
                try { $status = Validation::enum($values['status'], ['unknown', 'success', 'failure']); }
                catch (\InvalidArgumentException $error) { throw new \InvalidArgumentException('Choose a listed reported outcome.'); }
                ManualRecords::record(['event_uuid' => $values['record_uuid'], 'kind' => $backup ? 'backup_record' : 'manual_maintenance',
                    'source' => 'manual', 'verification' => 'manual_assertion', 'status' => $status,
                    'client_summary' => $summary, 'actor_user_id' => get_current_user_id(), 'occurred_at' => $date]);
                self::notice('Record saved. It is a manual statement, not an automatic verification.', true);
                $values = $defaults();
            } catch (\InvalidArgumentException $error) { self::notice($error->getMessage(), false); }
        }
        $kind = $backup ? 'backup_record' : 'manual_maintenance';
        echo '<p class="mr-intro">' . esc_html__($backup
            ? 'Record backup information supplied by a person. This does not run a backup, inspect files, test restoration or verify backup availability. Reference: a non-secret job ID or location label.'
            : 'Record work performed outside the automatic updater. Outcomes are reported by the person making this entry.', 'maintenance-reporter') . '</p>';
        echo '<div class="mr-panel mr-form-panel"><h2>' . esc_html__($backup ? 'New backup record' : 'New maintenance task', 'maintenance-reporter') . '</h2><form method="post" action="' . esc_url(admin_url('admin.php?page=' . ($backup ? 'maintenance-reporter-backups' : 'maintenance-reporter-manual'))) . '">';
        wp_nonce_field($action);
        echo '<input type="hidden" name="record_uuid" value="' . esc_attr($values['record_uuid']) . '"><table class="form-table" role="presentation">';
        self::input('occurred_at', 'Date and time', $values['occurred_at'], 'datetime-local');
        echo '<tr><th scope="row">' . esc_html__('Reporting timezone', 'maintenance-reporter') . '</th><td><strong>' . esc_html($zone) . '</strong><p class="description">' . esc_html__('Times are converted to UTC for storage.', 'maintenance-reporter') . '</p><label for="mr-dst">' . esc_html__('When clocks move back', 'maintenance-reporter') . '</label> <select name="dst_occurrence" id="mr-dst">';
        foreach (['' => 'Automatic (unique time)', 'first' => 'First occurrence (earlier)', 'second' => 'Second occurrence (later)'] as $value => $label) { echo '<option value="' . esc_attr($value) . '"' . selected($values['dst_occurrence'], $value, false) . '>' . esc_html__($label, 'maintenance-reporter') . '</option>'; }
        echo '</select><p class="description">' . esc_html__('Only choose an occurrence if the local time repeats during a daylight-saving change. Times skipped by the clocks are refused.', 'maintenance-reporter') . '</p></td></tr>';
        $max = $backup ? 120 : 255;
        echo '<tr><th scope="row"><label for="mr-summary">' . esc_html__($backup ? 'Backup scope / notes' : 'Work description', 'maintenance-reporter') . '</label></th><td><textarea class="large-text" rows="3" id="mr-summary" name="summary" data-byte-limit="' . $max . '" aria-describedby="mr-summary-help" placeholder="' . esc_attr__($backup ? 'e.g. Database and uploads; retention supplied by provider' : 'e.g. Reviewed site content and cleared the cache', 'maintenance-reporter') . '" required>' . esc_textarea($values['summary']) . '</textarea>';
        self::byteHelp('summary', $max);
        echo '<p class="description">' . esc_html__('Line breaks are saved as spaces.', 'maintenance-reporter') . '</p></td></tr>';
        if ($backup) { self::input('provider', 'Provider / tool', $values['provider'], 'text', 50); self::input('reference', 'Reference / location label', $values['reference'], 'text', 50); }
        echo '<tr><th scope="row"><label for="mr-status">' . esc_html__('Reported outcome', 'maintenance-reporter') . '</label></th><td><select id="mr-status" name="status">';
        foreach (['unknown' => 'Unknown / not checked', 'success' => 'Reported completed', 'failure' => 'Reported failed'] as $value => $label) { echo '<option value="' . esc_attr($value) . '"' . selected($values['status'], $value, false) . '>' . esc_html__($label, 'maintenance-reporter') . '</option>'; }
        echo '</select><p class="description">' . esc_html__('All entries remain manual statements. Do not enter secrets, signed links or credentials.', 'maintenance-reporter') . '</p></td></tr></table>';
        submit_button(__('Save record', 'maintenance-reporter'));
        echo '</form><a href="' . esc_url(add_query_arg('kind', $kind, admin_url('admin.php?page=maintenance-reporter'))) . '">' . esc_html__($backup ? 'View backup history' : 'View manual maintenance history', 'maintenance-reporter') . ' &rarr;</a></div>';
    }

    private static function settings(): void
    {
        $settings = Settings::get();
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            self::authorizePost('mr_settings');
            try {
                $next = $settings;
                $next['reporting_timezone'] = self::value('reporting_timezone');
                $next = Settings::normalize($next);
                if ($next !== $settings) { Settings::update($next); }
                $settings = Settings::get();
                self::notice('Settings saved.', true);
            } catch (\InvalidArgumentException $error) { self::notice('Choose a valid reporting timezone.', false); }
        }
        echo '<div class="mr-panel"><form method="post" action="' . esc_url(admin_url('admin.php?page=maintenance-reporter-settings')) . '">';
        wp_nonce_field('mr_settings');
        echo '<h2>' . esc_html__('General settings', 'maintenance-reporter') . '</h2><table class="form-table" role="presentation"><tr><th scope="row"><label for="mr-zone">' . esc_html__('Reporting timezone', 'maintenance-reporter') . '</label></th><td><select id="mr-zone" name="reporting_timezone">';
        foreach (timezone_identifiers_list() as $zone) {
            echo '<option value="' . esc_attr($zone) . '"' . selected($settings['reporting_timezone'], $zone, false) . '>' . esc_html($zone) . '</option>';
        }
        echo '</select><p class="description">' . esc_html__('Used for reports, history, dashboard and manual entry. Stored timestamps remain UTC; daylight-saving changes are checked during entry.', 'maintenance-reporter') . '</p></td></tr></table>';
        submit_button(__('Save settings', 'maintenance-reporter'));
        echo '</form><hr><h2>' . esc_html__('Data preservation', 'maintenance-reporter') . '</h2><p>' . esc_html__('Automatic history deletion is disabled. Stored history will grow over time.', 'maintenance-reporter') . '</p><p>';
        echo esc_html($settings['delete_on_uninstall'] ? __('Existing uninstall policy: delete data. This screen does not change it.', 'maintenance-reporter') : __('Uninstall policy: retain recorded data.', 'maintenance-reporter'));
        echo '</p><h2>' . esc_html__('Plugin information', 'maintenance-reporter') . '</h2><p>' . esc_html('Maintenance Reporter ' . Bootstrap::VERSION) . '</p><p class="description">' . esc_html__('Single-site release candidate for testing. HTML reports support browser Print / Save as PDF.', 'maintenance-reporter') . '</p></div>';
    }

}
