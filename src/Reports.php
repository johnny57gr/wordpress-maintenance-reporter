<?php
declare(strict_types=1);
namespace JPTC\MaintenanceReporter;

use JPTC\MaintenanceReporter\Storage\Validation;

final class Reports
{
    /** Dedicated read-only entry point also works with WooCommerce subscriber navigation restrictions. */
    public static function clientSelector(): void
    {
        nocache_headers();
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Robots-Tag: noindex, nofollow, noarchive');
        header('Referrer-Policy: no-referrer');
        header('X-Frame-Options: SAMEORIGIN');
        if (!ClientAccess::allowed()) { wp_die('Forbidden', '', ['response' => 403]); return; }
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') { wp_die('Method not allowed', '', ['response' => 405]); return; }
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!doctype html><html lang="' . esc_attr(get_bloginfo('language')) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . esc_html__('Monthly reports', 'maintenance-reporter') . '</title><link rel="stylesheet" href="' . esc_url(plugins_url('admin.css', __FILE__)) . '"></head><body class="mr-client"><main class="mr-admin"><p class="mr-brand">Maintenance Reporter</p><h1>' . esc_html__('Monthly reports', 'maintenance-reporter') . '</h1>';
        try { self::selector(); }
        catch (\Throwable $error) { echo '<p>' . esc_html__('Reports are unavailable. Ask the administrator to review the installation.', 'maintenance-reporter') . '</p>'; }
        echo '</main></body></html>'; exit;
    }
    /** Half-open UTC interval derived from calendar boundaries in the reporting zone. */
    public static function boundaries(string $year, string $month, string $zone): array
    {
        if (!preg_match('/^[12][0-9]{3}$/D', $year) || !preg_match('/^(?:[1-9]|1[0-2])$/D', $month)
            || !in_array($zone, timezone_identifiers_list(), true)) { throw new \InvalidArgumentException('Invalid report period.'); }
        $calendar = new \DateTimeImmutable(sprintf('%s-%02d-01', $year, (int) $month), new \DateTimeZone('UTC'));
        return [Presentation::dayBoundary($calendar->format('Y-m-d'), $zone),
            Presentation::dayBoundary($calendar->modify('+1 month')->format('Y-m-d'), $zone)];
    }

    private static function period(string $zone): array
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone($zone));
        $year = $_GET['year'] ?? $now->format('Y');
        $month = $_GET['month'] ?? $now->format('n');
        if (!is_string($year) || !is_string($month)) { throw new \InvalidArgumentException('Invalid period.'); }
        self::boundaries($year, $month, $zone);
        return [$year, $month];
    }

    public static function screen(): void
    {
        if (!ClientAccess::allowed()) { wp_die('Forbidden', '', ['response' => 403]); return; }
        wp_enqueue_style('maintenance-reporter-admin', plugins_url('admin.css', __FILE__), [], Bootstrap::VERSION);
        echo '<div class="wrap mr-admin"><p class="mr-brand">Maintenance Reporter</p><h1>' . esc_html__('Monthly maintenance reports', 'maintenance-reporter') . '</h1>';
        try { self::selector(); }
        catch (\Throwable $error) { echo '<p>' . esc_html__('Reports are unavailable. Ask the administrator to review the installation.', 'maintenance-reporter') . '</p>'; }
        echo '</div>';
    }

    public static function selector(): void
    {
        if (!ClientAccess::allowed()) { throw new \RuntimeException('Forbidden'); }
        $zone = Settings::get()['reporting_timezone'];
        [$year, $month] = self::period($zone);
        $selectedPeriod = new \DateTimeImmutable(sprintf('%s-%02d-15 12:00:00', $year, (int) $month), new \DateTimeZone($zone));
        echo '<div class="mr-toolbar mr-report-tools"><h2>' . esc_html(wp_date('F Y', $selectedPeriod->getTimestamp(), new \DateTimeZone($zone))) . '</h2>';
        if (current_user_can(Capabilities::MANAGE)) { echo '<a class="button" href="' . esc_url(admin_url('admin.php?page=maintenance-reporter-clients')) . '">' . esc_html__('Manage client access', 'maintenance-reporter') . '</a>'; }
        echo '</div>';
        try {
            $summary = self::data($year, $month, $zone);
            echo '<div class="mr-report-summary" aria-label="' . esc_attr__('Selected month totals', 'maintenance-reporter') . '">';
            foreach (['update' => 'Update observations', 'manual_maintenance' => 'Manual tasks', 'backup_record' => 'Backup records'] as $kind => $label) { echo '<div class="mr-panel"><strong>' . esc_html(number_format_i18n($summary['counts'][$kind])) . '</strong><span>' . esc_html__($label, 'maintenance-reporter') . '</span></div>'; }
            echo '</div>';
        } catch (\Throwable $error) { echo '<p>' . esc_html__('Summary unavailable for this period. Choose another month or ask the administrator to review report limits.', 'maintenance-reporter') . '</p>'; }
        echo '<div class="mr-panel"><p>' . esc_html__('Choose a calendar month. The report opens as a private HTML document suitable for browser printing.', 'maintenance-reporter') . '</p><p>' . esc_html('Reporting timezone: ' . $zone) . '</p>';
        $manager = current_user_can(Capabilities::MANAGE);
        echo '<form class="mr-report-period" method="get" action="' . esc_url(admin_url($manager ? 'admin.php' : 'admin-post.php')) . '"><input type="hidden" name="page" value="maintenance-reporter-reports"><p><label for="mr-month">' . esc_html__('Month', 'maintenance-reporter') . '</label> <select id="mr-month" name="month">';
        for ($i = 1; $i <= 12; ++$i) { echo '<option value="' . $i . '"' . selected($month, (string) $i, false) . '>' . esc_html(wp_date('F', (new \DateTimeImmutable(sprintf('2024-%02d-15 12:00:00', $i), new \DateTimeZone($zone)))->getTimestamp(), new \DateTimeZone($zone))) . '</option>'; }
        echo '</select> <label for="mr-year">' . esc_html__('Year', 'maintenance-reporter') . '</label> <input id="mr-year" name="year" type="number" min="1000" max="2999" value="' . esc_attr($year) . '" required></p>';
        echo '<p class="submit mr-actions"><button type="submit" class="button button-primary" name="action" value="mr_monthly_report" formaction="' . esc_url(admin_url('admin-post.php')) . '">' . esc_html__('View report', 'maintenance-reporter') . '</button><button type="submit" class="button"' . ($manager ? '' : ' name="action" value="mr_report_selector"') . '>' . esc_html__('Update summary', 'maintenance-reporter') . '</button></p>';
        echo '</form><div class="mr-actions">';
        $now = new \DateTimeImmutable('now', new \DateTimeZone($zone));
        foreach (['Current month' => $now, 'Previous month' => $now->modify('first day of previous month')] as $label => $date) {
            echo '<a class="button" href="' . esc_url(add_query_arg(['action' => 'mr_monthly_report', 'year' => $date->format('Y'), 'month' => $date->format('n')], admin_url('admin-post.php'))) . '">' . esc_html__($label, 'maintenance-reporter') . '</a>';
        }
        echo '</div><h2>' . esc_html__('What the report includes', 'maintenance-reporter') . '</h2><ul class="mr-feature-list"><li>' . esc_html__('Update observations with component names, versions and captured facts.', 'maintenance-reporter') . '</li><li>' . esc_html__('Separate sections for manual maintenance and backup information.', 'maintenance-reporter') . '</li><li>' . esc_html__('Monthly totals and clear labels for unknown outcomes and manual statements.', 'maintenance-reporter') . '</li></ul><p class="description">' . esc_html__('Open the report, then use Print / Save as PDF. Your browser provides PDF saving; access remains private to authorized accounts.', 'maintenance-reporter') . '</p></div>';
    }

    /** Strict projection of facts: no raw payload, internal IDs, paths, actors or diagnostics. */
    public static function fact(array $row): string
    {
        $type = $row['evidence_type'] ?? '';
        $payload = json_decode($row['payload'] ?? '', true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($payload)) { throw new \RuntimeException('Invalid evidence.'); }
        Validation::evidence($type, $payload);
        $parts = [Presentation::label($type)];
        foreach (['result', 'version'] as $field) { if (isset($payload[$field])) { $parts[] = ($field === 'result' ? __('Result', 'maintenance-reporter') . ': ' . Presentation::label($payload[$field]) : __('Version', 'maintenance-reporter') . ': ' . $payload[$field]); } }
        if (isset($payload['error_category'])) { $parts[] = __('Issue category', 'maintenance-reporter') . ': ' . str_replace('_', ' ', $payload['error_category']); }
        if (($row['delivery_after_close'] ?? '0') === '1' || ($row['delivery_after_close'] ?? 0) === 1) { $parts[] = 'received after observation boundary'; }
        return implode(' — ', $parts);
    }

    public static function data(string $year, string $month, string $zone): array
    {
        if (!ClientAccess::allowed()) { throw new \RuntimeException('Forbidden'); }
        [$start, $end] = self::boundaries($year, $month, $zone);
        if (!Lifecycle::isInitialized()) { throw new \RuntimeException('Reports unavailable.'); }
        global $wpdb;
        [$events, $facts, $control] = Schema::tables();
        $previous = $wpdb->suppress_errors(true);
        try {
            if ($wpdb->query('START TRANSACTION WITH CONSISTENT SNAPSHOT') === false) { throw new \RuntimeException('Read failed.'); }
            $gate = $wpdb->get_row("SELECT dataset_uuid,mode FROM `{$control}` WHERE id=1", ARRAY_A);
            if (!is_array($gate) || $gate['mode'] !== 'active') { throw new \RuntimeException('Reports unavailable.'); }
            $rows = $wpdb->get_results($wpdb->prepare("SELECT id,event_uuid,kind,component_type,component_key,from_version,target_version,observed_version,source,status,verification,client_summary,occurred_at FROM `{$events}` WHERE dataset_uuid=%s AND occurred_at >= %s AND occurred_at < %s ORDER BY occurred_at,id LIMIT 5001", $gate['dataset_uuid'], $start, $end), ARRAY_A);
            if ($wpdb->last_error !== '' || !is_array($rows) || count($rows) > 5000) { throw new \RuntimeException('Report exceeds safe limit or read failed.'); }
            $evidence = $wpdb->get_results($wpdb->prepare("SELECT f.event_id,f.evidence_type,f.payload,f.delivery_after_close FROM `{$facts}` f INNER JOIN `{$events}` e ON e.id=f.event_id WHERE e.dataset_uuid=%s AND e.occurred_at >= %s AND e.occurred_at < %s ORDER BY e.occurred_at,e.id,f.sequence LIMIT 320001", $gate['dataset_uuid'], $start, $end), ARRAY_A);
            if ($wpdb->last_error !== '' || !is_array($evidence) || count($evidence) > 320000) { throw new \RuntimeException('Evidence read failed.'); }
            $byEvent = [];
            foreach ($evidence as $row) { $byEvent[$row['event_id']][] = self::fact($row); }
            $out = []; $counts = ['update' => 0, 'manual_maintenance' => 0, 'backup_record' => 0];
            foreach ($rows as $row) {
                if (!isset($counts[$row['kind']])) { throw new \RuntimeException('Unknown record kind.'); }
                ++$counts[$row['kind']];
                $projected = ClientProjection::fromEvent($row);
                $projected['component_name'] = Presentation::component($row);
                $projected['facts'] = $byEvent[$row['id']] ?? [];
                $out[] = $projected;
            }
            if ($wpdb->query('COMMIT') === false) { throw new \RuntimeException('Read failed.'); }
            return ['rows' => $out, 'counts' => $counts, 'start_utc' => $start, 'end_utc_exclusive' => $end];
        } catch (\Throwable $error) { $wpdb->query('ROLLBACK'); throw $error; }
        finally { $wpdb->suppress_errors($previous); }
    }

    public static function endpoint(): void
    {
        nocache_headers();
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Robots-Tag: noindex, nofollow, noarchive');
        header('Referrer-Policy: no-referrer');
        header('X-Frame-Options: SAMEORIGIN');
        if (!ClientAccess::allowed()) { wp_die('Forbidden', '', ['response' => 403]); return; }
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') { wp_die('Method not allowed', '', ['response' => 405]); return; }
        try {
            $zone = Settings::get()['reporting_timezone'];
            [$year, $month] = self::period($zone);
        } catch (\InvalidArgumentException $error) { wp_die('Invalid report period.', '', ['response' => 400]); return; }
        catch (\Throwable $error) { wp_die('Report settings unavailable.', '', ['response' => 503]); return; }
        try { $data = self::data($year, $month, $zone); }
        catch (\Throwable $error) { wp_die('Report unavailable. No partial report is shown. Ask the administrator to review the installation or report size (maximum 5,000 records).', '', ['response' => 503]); return; }
        header('Content-Type: text/html; charset=UTF-8');
        self::document($data, $year, $month, $zone);
        exit;
    }

    private static function document(array $data, string $year, string $month, string $zone): void
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone($zone));
        $period = new \DateTimeImmutable(sprintf('%s-%02d-01 12:00:00', $year, (int) $month), new \DateTimeZone($zone));
        $title = __('Maintenance report', 'maintenance-reporter') . ' · ' . wp_date('F Y', $period->getTimestamp(), new \DateTimeZone($zone));
        echo '<!doctype html><html lang="' . esc_attr(get_bloginfo('language')) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . esc_html($title) . '</title><link rel="stylesheet" href="' . esc_url(add_query_arg('ver', Bootstrap::VERSION, plugins_url('report.css', __FILE__))) . '"></head><body><main><nav class="no-print"><a href="' . esc_url(admin_url('admin.php?page=maintenance-reporter-reports')) . '">' . esc_html__('Choose another month', 'maintenance-reporter') . '</a><button type="button" onclick="window.print()">' . esc_html__('Print / Save as PDF', 'maintenance-reporter') . '</button></nav><header><p class="eyebrow">Maintenance Reporter</p><h1>' . esc_html($title) . '</h1><h2>' . esc_html(get_bloginfo('name')) . '</h2><p class="website">' . esc_html(home_url('/')) . '</p><p class="meta">' . esc_html(sprintf(__('Reporting timezone: %s · Generated: %s', 'maintenance-reporter'), $zone, wp_date('d M Y, H:i T (P)', $now->getTimestamp(), new \DateTimeZone($zone)))) . '</p>';
        if ($now->format('Y-n') === $year . '-' . (int) $month) { echo '<p class="period-status">' . esc_html__('Month in progress · activity and totals are incomplete.', 'maintenance-reporter') . '</p>'; }
        elseif ($period > $now) { echo '<p class="period-status">' . esc_html__('Future reporting period · activity has not yet been recorded.', 'maintenance-reporter') . '</p>'; }
        echo '</header><p class="note">' . esc_html__('This report describes recorded activity, not site health. Update outcomes remain unknown / unverified. Captured facts describe individual observations; installation results and observed versions do not prove an overall successful update. Manual tasks and manual backup records are statements from a person. Backup Center records describe server streaming only; browser saving and restoration remain unverified. A started operation without a terminal record is indeterminate. No records means no recorded activity, not proof that no work occurred.', 'maintenance-reporter') . '</p><section class="stats" aria-label="' . esc_attr__('Activity totals', 'maintenance-reporter') . '">';
        foreach (['update' => 'Update observations', 'manual_maintenance' => 'Manual tasks', 'backup_record' => 'Backup records'] as $kind => $label) { echo '<div><strong>' . esc_html(number_format_i18n($data['counts'][$kind])) . '</strong><span>' . esc_html__($label, 'maintenance-reporter') . '</span></div>'; }
        echo '</section>';
        if (array_sum($data['counts']) === 0) { echo '<p class="empty-report">' . esc_html__('No maintenance records for this month.', 'maintenance-reporter') . '</p>'; }
        foreach (['update' => 'Updates', 'manual_maintenance' => 'Manual maintenance', 'backup_record' => 'Backup records'] as $kind => $label) {
            echo '<section class="report-section' . ($data['counts'][$kind] === 0 ? ' is-empty' : '') . '"><h2>' . esc_html__($label, 'maintenance-reporter') . '</h2>';
            if ($data['counts'][$kind] === 0) { echo '<p class="empty">' . esc_html__('No records for this month.', 'maintenance-reporter') . '</p></section>'; continue; }
            echo '<table><thead><tr><th scope="col">' . esc_html__('Date', 'maintenance-reporter') . '</th><th scope="col">' . esc_html__($kind === 'update' ? 'Component / versions' : 'Description', 'maintenance-reporter') . '</th><th scope="col">' . esc_html__($kind === 'update' ? 'Captured observations' : 'Reported outcome', 'maintenance-reporter') . '</th></tr></thead><tbody>';
            foreach ($data['rows'] as $row) {
                if ($row['kind'] !== $kind) { continue; }
                echo '<tr><td class="date">' . esc_html(Presentation::date($row['occurred_at'], $zone, 'd M Y')) . '<br><span>' . esc_html(Presentation::date($row['occurred_at'], $zone, 'H:i:s T (P)')) . '</span></td><td>';
                if ($kind === 'update') {
                    echo '<strong>' . esc_html($row['component_name']) . '</strong><span class="component-type">' . esc_html(Presentation::label($row['component_type'])) . '</span><dl>';
                    foreach (['from_version' => 'From', 'target_version' => 'Target', 'observed_version' => 'Observed'] as $field => $caption) { echo '<div><dt>' . esc_html__($caption, 'maintenance-reporter') . '</dt><dd>' . esc_html(($row[$field] ?? null) ?: __('Not recorded', 'maintenance-reporter')) . '</dd></div>'; }
                    echo '</dl></td><td><span class="badge">' . esc_html__('Unknown outcome · unverified', 'maintenance-reporter') . '</span><ul class="facts">';
                    foreach ($row['facts'] as $fact) { echo '<li>' . esc_html($fact) . '</li>'; }
                    if (!$row['facts']) { echo '<li>' . esc_html__('No individual facts recorded.', 'maintenance-reporter') . '</li>'; }
                    echo '</ul>';
                } else { echo esc_html(Presentation::summary($row['client_summary'])) . '</td><td><span class="badge">' . esc_html(Presentation::label($row['status'])) . '</span><small>' . esc_html__($row['verification'] === 'manual_assertion' ? 'Manual statement' : 'Server operation · browser save and restore unverified', 'maintenance-reporter') . '</small>'; }
                echo '</td></tr>';
            }
            echo '</tbody></table></section>';
        }
        echo '<footer>' . esc_html__('Private report for an authorized WordPress account. Totals count records, not verified successes. Component names reflect the currently installed registry when available.', 'maintenance-reporter') . '</footer></main></body></html>';
    }
}
