<?php
declare(strict_types=1);
namespace JPTC\MaintenanceReporter;

/** Read-only presentation of the active dataset; never infers operational success. */
final class Dashboard
{
    public static function icon(string $name): string
    {
        $paths = [
            'admin-home' => '<path d="m3 10 9-7 9 7M5 9v12h14V9M9 21v-8h6v8"/>',
            'list-view' => '<path d="M8 5h13M8 12h13M8 19h13"/><circle cx="3" cy="5" r=".7"/><circle cx="3" cy="12" r=".7"/><circle cx="3" cy="19" r=".7"/>',
            'database' => '<ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v14c0 4 16 4 16 0V5M4 12c0 4 16 4 16 0"/>',
            'media-document' => '<path d="M5 2h9l5 5v15H5zM14 2v6h5M9 12h6M9 16h6"/>',
            'admin-settings' => '<path d="m10 3 .5-1h3l.5 3 2 1 3-.8 1.5 2.6-2 2.2v3l2 2.2-1.5 2.6-3-.8-2 1-.5 3h-3l-.5-3-2-1-3 .8L3 15.2 5 13v-3L3 7.8l1.5-2.6 3 .8 2-1z"/><circle cx="12" cy="11.5" r="3"/>',
            'admin-plugins' => '<path d="M4 4h5a3 3 0 1 1 6 0h5v5a3 3 0 1 0 0 6v5h-5a3 3 0 1 0-6 0H4v-5a3 3 0 1 1 0-6z"/>',
            'admin-appearance' => '<path d="m10 14 9-11c2-2 4 0 2 2L12 16M10 14l2 2c1 6-7 6-9 4 4 0 1-6 7-6z"/>',
            'admin-tools' => '<path d="M14 4a6 6 0 0 0-7 8l-5 5a3 3 0 0 0 5 5l5-5a6 6 0 0 0 8-7l-4 4-4-4 4-4z"/>',
            'calendar-alt' => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M7 2v5M17 2v5M3 10h18M7 14h3M14 14h3M7 18h3M14 18h3"/>',
            'chart-bar' => '<path d="M3 21V12h4v9M10 21V7h4v14M17 21V2h4v19"/>',
            'clipboard' => '<rect x="5" y="4" width="14" height="18" rx="2"/><rect x="9" y="2" width="6" height="4" rx="1"/><path d="M9 11h6M9 16h6"/>',
            'performance' => '<path d="m14 2-10 12h7l-1 8L21 9h-8z"/>',
            'plus-alt2' => '<path d="M12 3v18M3 12h18"/>',
            'portfolio' => '<path d="M2 7V4h7l3 3h10v14H2zM2 11h20"/>',
            'cloud-saved' => '<rect x="2" y="3" width="20" height="14" rx="2"/><path d="M8 22h8M12 17v5M8 9l4 4 4-4M12 6v7"/>',
        ];
        if (isset($paths[$name])) {
            return '<span class="dashicons mr-icon" aria-hidden="true"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" focusable="false">' . $paths[$name] . '</svg></span>';
        }
        return '<span class="dashicons dashicons-' . esc_attr($name) . '" aria-hidden="true"></span>';
    }

    private static function link(string $page, string $label, string $icon): void
    {
        echo '<a class="button" href="' . esc_url(admin_url('admin.php?page=maintenance-reporter' . $page)) . '">' . self::icon($icon) . esc_html__($label, 'maintenance-reporter') . '</a>';
    }

    public static function render(): void
    {
        $zone = Settings::get()['reporting_timezone'];
        $tz = new \DateTimeZone($zone);
        $now = new \DateTimeImmutable('now', $tz);
        $period = $_GET['period'] ?? 'month';
        if (!is_string($period) || !in_array($period, ['month', 'all'], true)) { throw new \InvalidArgumentException('Invalid period'); }
        global $wpdb;
        [$table, , $control] = Schema::tables();
        $active = "dataset_uuid=(SELECT dataset_uuid FROM `{$control}` WHERE id=1 AND mode='active')";
        $where = $active;
        [$start, $end] = Reports::boundaries($now->format('Y'), $now->format('n'), $zone);
        if ($period === 'month') { $where .= $wpdb->prepare(' AND occurred_at >= %s AND occurred_at < %s', $start, $end); }
        $previous = $wpdb->suppress_errors(true);
        try {
            $counts = $wpdb->get_results("SELECT kind,component_type,COUNT(*) AS total FROM `{$table}` WHERE {$where} GROUP BY kind,component_type", ARRAY_A);
            if ($wpdb->last_error !== '' || !is_array($counts)) { throw new \RuntimeException('Read failed'); }
            $rows = $wpdb->get_results("SELECT kind,component_type,component_key,from_version,target_version,observed_version,occurred_at,status,verification,client_summary FROM `{$table}` WHERE {$where} ORDER BY occurred_at DESC,id DESC LIMIT 5", ARRAY_A);
            if ($wpdb->last_error !== '' || !is_array($rows)) { throw new \RuntimeException('Read failed'); }
            $months = [];
            for ($i = 5; $i >= 0; --$i) {
                $date = $now->modify('first day of this month')->modify('-' . $i . ' months');
                [$a, $b] = Reports::boundaries($date->format('Y'), $date->format('n'), $zone);
                $values = $wpdb->get_results($wpdb->prepare("SELECT kind,COUNT(*) AS total FROM `{$table}` WHERE {$active} AND occurred_at >= %s AND occurred_at < %s GROUP BY kind", $a, $b), ARRAY_A);
                if ($wpdb->last_error !== '' || !is_array($values)) { throw new \RuntimeException('Read failed'); }
                $months[] = ['label' => wp_date('M Y', $date->getTimestamp(), $tz), 'values' => array_column($values, 'total', 'kind')];
            }
        } finally { $wpdb->suppress_errors($previous); }
        $metrics = ['plugin' => ['Plugin Updates', 'admin-plugins'], 'core' => ['Core Updates', 'wordpress'], 'theme' => ['Theme Updates', 'admin-appearance'], 'backup_record' => ['Backups', 'database'], 'manual_maintenance' => ['Manual Tasks', 'admin-tools']];
        $totals = array_fill_keys(array_keys($metrics), 0);
        foreach ($counts as $row) {
            $key = $row['kind'] === 'update' ? $row['component_type'] : $row['kind'];
            if (isset($totals[$key])) { $totals[$key] += (int) $row['total']; }
        }
        echo '<div class="mr-welcome-grid"><section class="mr-welcome"><div><h2>' . esc_html__('Keep moving forward!', 'maintenance-reporter') . '</h2><p>' . esc_html__('Your website maintenance, recent work and monthly reports, all in one place.', 'maintenance-reporter') . '</p></div><img src="' . esc_url(plugins_url('welcome.svg', __FILE__)) . '" alt="" width="290" height="180"></section><section class="mr-panel mr-recorded"><h2>' . self::icon('clipboard') . esc_html__('Recorded maintenance', 'maintenance-reporter') . '</h2><p class="mr-record-total">' . esc_html(number_format_i18n(array_sum(array_column($counts, 'total')))) . ' <span>' . esc_html__('activity records', 'maintenance-reporter') . '</span></p><p>' . esc_html__('Records describe observations and reported work. Site health and backup recovery are not verified.', 'maintenance-reporter') . '</p></section></div>';
        echo '<form method="get" class="mr-period"><input type="hidden" name="page" value="maintenance-reporter-dashboard"><label for="mr-period">' . esc_html__('Activity period', 'maintenance-reporter') . '</label> <select name="period" id="mr-period">';
        foreach (['month' => 'Current month', 'all' => 'All history'] as $value => $label) { echo '<option value="' . $value . '"' . selected($period, $value, false) . '>' . esc_html__($label, 'maintenance-reporter') . '</option>'; }
        echo '</select> <button class="button">' . esc_html__('Apply', 'maintenance-reporter') . '</button><span class="mr-muted">' . esc_html($zone) . '</span></form><div class="mr-stats">';
        foreach ($metrics as $key => [$label, $icon]) {
            echo '<section class="mr-panel mr-metric mr-' . esc_attr($key) . '">' . self::icon($icon) . '<div><h2>' . esc_html__($label, 'maintenance-reporter') . '</h2><strong>' . esc_html(number_format_i18n($totals[$key])) . '</strong><small>' . esc_html__($key === 'backup_record' ? 'Operation and manual records' : ($key === 'manual_maintenance' ? 'Reported by a person' : 'Captured observations'), 'maintenance-reporter') . '</small></div></section>';
        }
        echo '</div><div class="mr-dashboard-grid"><section class="mr-panel"><div class="mr-section-heading"><h2>' . self::icon('calendar-alt') . esc_html__('Recent activity', 'maintenance-reporter') . '</h2><a href="' . esc_url(admin_url('admin.php?page=maintenance-reporter')) . '">' . esc_html__('All activity', 'maintenance-reporter') . ' &rarr;</a></div><ul class="mr-activity">';
        foreach ($rows as $row) {
            $key = $row['kind'] === 'update' ? $row['component_type'] : $row['kind'];
            $description = $row['kind'] === 'update' ? Presentation::versions($row) : Presentation::summary($row['client_summary']);
            if (str_starts_with($description, 'Backup Center ')) { $description = preg_replace('/\. Browser save and restore unverified\.$/', '.', $description) ?? $description; }
            echo '<li>' . self::icon($metrics[$key][1] ?? 'clipboard') . '<div><strong>' . esc_html($row['kind'] === 'update' ? Presentation::component($row) : Presentation::label($row['kind'])) . '</strong> ' . Presentation::badge($row) . '<p>' . esc_html($description) . '</p></div><time>' . esc_html(Presentation::date($row['occurred_at'], $zone, 'd M Y, H:i')) . '</time></li>';
        }
        if (!$rows) { echo '<li>' . esc_html__('No activity recorded for this period.', 'maintenance-reporter') . '</li>'; }
        echo '</ul><p class="mr-muted">' . esc_html__('Observations and reported work · browser saving and backup restoration remain unverified.', 'maintenance-reporter') . '</p></section><section class="mr-panel"><h2>' . self::icon('chart-bar') . esc_html__('Activity by month', 'maintenance-reporter') . '</h2>';
        self::chart($months);
        $current = $months[count($months) - 1]['values'];
        echo '</section><section class="mr-panel mr-monthly"><h2>' . self::icon('media-document') . esc_html__('Monthly report', 'maintenance-reporter') . '</h2><h3>' . esc_html(wp_date('F Y', $now->getTimestamp(), $tz)) . '</h3><p>' . esc_html(sprintf(__('%1$d update observations, %2$d backup records and %3$d manual tasks recorded this month.', 'maintenance-reporter'), (int) ($current['update'] ?? 0), (int) ($current['backup_record'] ?? 0), (int) ($current['manual_maintenance'] ?? 0))) . '</p><p class="mr-muted">' . esc_html__('Month in progress · totals are incomplete.', 'maintenance-reporter') . '</p>';
        self::link('-reports', 'View monthly reports', 'media-document');
        echo '</section><section class="mr-panel mr-quick"><h2>' . self::icon('performance') . esc_html__('Quick actions', 'maintenance-reporter') . '</h2>';
        self::link('-backup-center', 'Download a backup', 'database');
        self::link('-manual', 'Record maintenance', 'plus-alt2');
        self::link('-reports', 'View monthly reports', 'media-document');
        echo '</section></div>';
    }

    private static function chart(array $months): void
    {
        $series = ['update' => 'Updates', 'backup_record' => 'Backups', 'manual_maintenance' => 'Manual tasks'];
        $max = max(1, ...array_map(static fn ($m) => array_sum($m['values']), $months));
        echo '<div class="mr-chart" aria-hidden="true"><div class="mr-chart-scale"><span>' . (int) $max . '</span><span>0</span></div><div class="mr-chart-bars">';
        foreach ($months as $month) {
            echo '<div class="mr-chart-column"><div class="mr-stack">';
            foreach (array_reverse($series, true) as $kind => $label) { echo '<span class="mr-series-' . $kind . '" style="height:' . (100 * (int) ($month['values'][$kind] ?? 0) / $max) . '%"></span>'; }
            echo '</div><small>' . esc_html($month['label']) . '</small></div>';
        }
        echo '</div></div><ul class="mr-legend">';
        foreach ($series as $kind => $label) { echo '<li><i class="mr-series-' . $kind . '"></i>' . esc_html__($label, 'maintenance-reporter') . '</li>'; }
        echo '</ul><details class="mr-chart-data"><summary>' . esc_html__('View activity counts', 'maintenance-reporter') . '</summary><div class="mr-table-scroll"><table class="widefat"><caption>' . esc_html__('Last six calendar months · current month incomplete', 'maintenance-reporter') . '</caption><thead><tr><th scope="col">' . esc_html__('Month', 'maintenance-reporter') . '</th>';
        foreach ($series as $label) { echo '<th scope="col">' . esc_html__($label, 'maintenance-reporter') . '</th>'; }
        echo '</tr></thead><tbody>';
        foreach ($months as $month) { echo '<tr><th scope="row">' . esc_html($month['label']) . '</th>'; foreach ($series as $kind => $label) { echo '<td>' . (int) ($month['values'][$kind] ?? 0) . '</td>'; } echo '</tr>'; }
        echo '</tbody></table></div></details><p class="mr-muted">' . esc_html__('Counts are records, not verified successes. Current month is incomplete.', 'maintenance-reporter') . '</p>';
    }
}
