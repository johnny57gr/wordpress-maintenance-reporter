<?php
declare(strict_types=1);

namespace JPTC\MaintenanceReporter;

/** Read-only admin history; no public endpoint or data mutation. */
final class AdminHistory
{
    public static function register(): void
    {
        add_menu_page(
            __('Maintenance Reporter', 'maintenance-reporter'),
            __('Maintenance Reporter', 'maintenance-reporter'),
            Capabilities::MANAGE,
            'maintenance-reporter',
            [self::class, 'render'],
            'dashicons-clipboard'
        );
    }

    /** Validated GET filters shared by navigation and SQL construction. */
    public static function filters(array $input): array
    {
        $out = [];
        foreach (['q', 'kind', 'from', 'to', 'before', 'before_date'] as $key) {
            $value = $input[$key] ?? '';
            if (!is_string($value)) { throw new \InvalidArgumentException('Use plain text filter values.'); }
            $out[$key] = trim($value);
        }
        if (strlen($out['q']) > 191 || preg_match('//u', $out['q']) !== 1) { throw new \InvalidArgumentException('Search must be valid text, up to 191 bytes.'); }
        if (!in_array($out['kind'], ['', 'update', 'manual_maintenance', 'backup_record'], true)) { throw new \InvalidArgumentException('Choose a listed activity type.'); }
        foreach (['from', 'to'] as $key) {
            if ($out[$key] !== '') {
                Storage\Validation::date($out[$key] . ' 00:00:00');
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $out[$key])) { throw new \InvalidArgumentException('Choose valid dates.'); }
            }
        }
        if ($out['from'] !== '' && $out['to'] !== '' && $out['from'] > $out['to']) { throw new \InvalidArgumentException('The start date must be on or before the end date.'); }
        if ($out['before'] !== '' && !preg_match('/^[1-9][0-9]{0,17}$/D', $out['before'])) { throw new \InvalidArgumentException('Invalid history cursor.'); }
        if ($out['before_date'] !== '') { Storage\Validation::date($out['before_date']); }
        if (($out['before'] === '') !== ($out['before_date'] === '')) { throw new \InvalidArgumentException('Invalid history cursor.'); }
        return $out;
    }

    public static function render(): void
    {
        if (is_multisite() || !current_user_can(Capabilities::MANAGE)) {
            wp_die(esc_html__('You are not allowed to view maintenance history.', 'maintenance-reporter'), '', ['response' => 403]); return;
        }
        AdminPages::header('History', 'maintenance-reporter');
        echo '<p class="mr-intro">' . esc_html__('Browse recorded work and captured update facts. Unknown outcomes do not confirm success or site health. Component names use the current installed registry when available.', 'maintenance-reporter') . '</p>';
        if (!Lifecycle::isInitialized()) {
            echo '<div class="notice notice-error"><p>' . esc_html__('History is unavailable: initialization or recovery requires review. Existing data has not been changed.', 'maintenance-reporter') . '</p></div></div>'; return;
        }
        try {
            $filters = self::filters($_GET);
            $zone = Presentation::timezone();
            global $wpdb;
            [$table, $facts, $control] = Schema::tables();
            $where = ["kind='update' AND component_type IN ('core','plugin','theme') AND dataset_uuid=(SELECT dataset_uuid FROM `{$control}` WHERE id=1 AND mode='active')"];
            if ($filters['kind'] !== '') { $where[] = $wpdb->prepare('kind=%s', $filters['kind']); }
            if ($filters['q'] !== '') {
                $like = '%' . $wpdb->esc_like($filters['q']) . '%';
                // Registry-name search resolves to exact keys, without writing names into historical facts.
                $keys = [];
                if (!function_exists('get_plugins')) { require_once ABSPATH . 'wp-admin/includes/plugin.php'; }
                foreach (get_plugins() as $key => $plugin) { if (stripos(wp_strip_all_tags($plugin['Name']), $filters['q']) !== false) { $keys[] = $key; } }
                foreach (wp_get_themes() as $key => $theme) { if (stripos(wp_strip_all_tags($theme->get('Name')), $filters['q']) !== false) { $keys[] = $key; } }
                $search = $wpdb->prepare('(client_summary LIKE %s OR component_key LIKE %s', $like, $like);
                foreach (array_unique($keys) as $key) { $search .= $wpdb->prepare(' OR component_key=%s', $key); }
                $where[] = $search . ')';
            }
            if ($filters['from'] !== '') {
                $start = Presentation::dayBoundary($filters['from'], $zone);
                $where[] = $wpdb->prepare('occurred_at >= %s', $start);
            }
            if ($filters['to'] !== '') {
                $end = Presentation::dayBoundary($filters['to'], $zone, true);
                $where[] = $wpdb->prepare('occurred_at < %s', $end);
            }
            if ($filters['before'] !== '') {
                $where[] = $wpdb->prepare('(occurred_at < %s OR (occurred_at=%s AND id < %d))', $filters['before_date'], $filters['before_date'], (int) $filters['before']);
            }
            $previous = $wpdb->suppress_errors(true);
            try {
                $rows = $wpdb->get_results("SELECT id,kind,component_type,component_key,from_version,target_version,observed_version,status,verification,client_summary,occurred_at FROM `{$table}` WHERE " . implode(' AND ', $where) . ' ORDER BY occurred_at DESC,id DESC LIMIT 26', ARRAY_A);
                if ($wpdb->last_error !== '' || !is_array($rows)) { throw new \RuntimeException('Read failed.'); }
                $more = count($rows) > 25; $rows = array_slice($rows, 0, 25); $byEvent = [];
                if ($rows) {
                    $ids = array_map(static fn ($row) => (int) $row['id'], $rows);
                    $evidence = $wpdb->get_results("SELECT event_id,evidence_type,payload,delivery_after_close FROM `{$facts}` WHERE event_id IN (" . implode(',', $ids) . ') ORDER BY event_id,sequence LIMIT 1601', ARRAY_A);
                    if ($wpdb->last_error !== '' || !is_array($evidence) || count($evidence) > 1600) { throw new \RuntimeException('Read failed.'); }
                    foreach ($evidence as $fact) { $byEvent[$fact['event_id']][] = Reports::fact($fact); }
                }
            } finally { $wpdb->suppress_errors($previous); }
        } catch (\InvalidArgumentException $error) {
            echo '<div class="notice notice-error"><p>' . esc_html__('Check filters: valid dates in order, a listed activity type and search text up to 191 bytes.', 'maintenance-reporter') . '</p></div><p><a class="button" href="' . esc_url(admin_url('admin.php?page=maintenance-reporter')) . '">' . esc_html__('Reset filters', 'maintenance-reporter') . '</a></p></div>'; return;
        } catch (\Throwable $error) {
            echo '<div class="notice notice-error"><p>' . esc_html__('History could not be loaded. Please review the installation.', 'maintenance-reporter') . '</p></div></div>'; return;
        }
        echo '<form method="get" class="mr-panel mr-filters" action="' . esc_url(admin_url('admin.php')) . '"><input type="hidden" name="page" value="maintenance-reporter"><div><label for="mr-search">' . esc_html__('Search activity or component', 'maintenance-reporter') . '</label><input id="mr-search" name="q" type="search" value="' . esc_attr($filters['q']) . '" placeholder="' . esc_attr__('Name or description', 'maintenance-reporter') . '"></div><div><label for="mr-kind">' . esc_html__('Activity', 'maintenance-reporter') . '</label><select id="mr-kind" name="kind">';
        foreach (['' => 'Core, plugins and themes', 'update' => 'Update observations'] as $value => $label) { echo '<option value="' . esc_attr($value) . '"' . selected($filters['kind'], $value, false) . '>' . esc_html__($label, 'maintenance-reporter') . '</option>'; }
        echo '</select></div>';
        foreach (['from' => 'From date', 'to' => 'Through date'] as $key => $label) { echo '<div><label for="mr-' . $key . '">' . esc_html__($label, 'maintenance-reporter') . '</label><input id="mr-' . $key . '" name="' . $key . '" type="date" value="' . esc_attr($filters[$key]) . '"></div>'; }
        echo '<div class="mr-actions"><button class="button button-primary">' . esc_html__('Filter history', 'maintenance-reporter') . '</button><a class="button" href="' . esc_url(admin_url('admin.php?page=maintenance-reporter')) . '">' . esc_html__('Reset', 'maintenance-reporter') . '</a></div></form><p class="mr-muted">' . esc_html(sprintf(__('Newest updates first · Up to 25 records per page', 'maintenance-reporter'), $zone)) . '</p>';
        self::table($rows, $zone, $byEvent);
        $args = array_filter(array_intersect_key($filters, array_flip(['q', 'kind', 'from', 'to'])), static fn ($value) => $value !== '');
        $url = add_query_arg($args, admin_url('admin.php?page=maintenance-reporter'));
        echo '<div class="mr-actions mr-pagination">';
        if ($filters['before'] !== '') { echo '<a class="button" href="' . esc_url($url) . '">' . esc_html__('Newest entries', 'maintenance-reporter') . '</a>'; }
        if ($more) {
            $last = $rows[count($rows) - 1];
            echo '<a class="button" href="' . esc_url(add_query_arg(['before' => $last['id'], 'before_date' => $last['occurred_at']], $url)) . '">' . esc_html__('Older entries', 'maintenance-reporter') . '</a>';
        }
        echo '</div></div>';
    }

    public static function table(array $rows, string $zone, ?array $facts = null): void
    {
        echo '<div class="mr-table-scroll" role="region" tabindex="0" aria-label="' . esc_attr__('Maintenance activities', 'maintenance-reporter') . '"><table class="widefat mr-history' . ($facts !== null ? ' mr-update-history' : '') . '"><caption class="screen-reader-text">' . esc_html__('Recorded maintenance activities, newest first', 'maintenance-reporter') . '</caption><thead><tr>';
        $columns = $facts !== null ? ['Date', 'Component', 'From', 'To', 'Details'] : ['Date', 'Maintenance task', 'Details'];
        foreach ($columns as $label) { echo '<th scope="col">' . esc_html__($label, 'maintenance-reporter') . '</th>'; }
        echo '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $icon = $row['kind'] === 'update' ? match ($row['component_type']) { 'core' => 'wordpress', 'theme' => 'admin-appearance', default => 'admin-plugins' } : ($row['kind'] === 'backup_record' ? 'database' : 'admin-tools');
            echo '<tr><td class="mr-date">' . esc_html(Presentation::date($row['occurred_at'], $zone, 'd M Y')) . '<small class="mr-muted">' . esc_html(Presentation::date($row['occurred_at'], $zone, 'H:i')) . '</small></td><td>' . Dashboard::icon($icon) . '<strong>' . esc_html($row['kind'] === 'update' ? Presentation::component($row) : Presentation::label($row['kind'])) . '</strong><small class="mr-muted">' . esc_html(Presentation::label($row['kind'])) . '</small>';
            if ($facts !== null) {
                echo '</td><td data-label="' . esc_attr__('From', 'maintenance-reporter') . '">' . esc_html($row['from_version'] ?: __('Not recorded', 'maintenance-reporter')) . '</td><td data-label="' . esc_attr__('To', 'maintenance-reporter') . '">' . esc_html($row['observed_version'] ?: __('Not recorded', 'maintenance-reporter'));
            }
            echo '</td><td>' . esc_html($row['kind'] === 'update' ? __('Update observation recorded', 'maintenance-reporter') : $row['client_summary']);
            if ($facts !== null && $row['kind'] === 'update') {
                echo '<p>' . Presentation::badge($row) . '</p><details><summary>' . esc_html__('Versions and captured facts', 'maintenance-reporter') . '</summary><p>' . esc_html(Presentation::versions($row)) . '</p><ul>';
                foreach ($facts[$row['id']] ?? [] as $fact) { echo '<li>' . esc_html($fact) . '</li>'; }
                if (empty($facts[$row['id']])) { echo '<li>' . esc_html__('No individual facts recorded.', 'maintenance-reporter') . '</li>'; }
                echo '</ul></details>';
            }
            if ($row['kind'] !== 'update') { echo '<p>' . Presentation::badge($row) . '</p>'; }
            echo '</td></tr>';
        }
        if (!$rows) { echo '<tr><td colspan="' . count($columns) . '" class="mr-empty">' . esc_html__('No activities match this view. Try another date range.', 'maintenance-reporter') . '</td></tr>'; }
        echo '</tbody></table></div>';
    }
}
