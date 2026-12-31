<?php
declare(strict_types=1);
namespace JPTC\MaintenanceReporter;

/** Read-only grouping of immutable backup phase records. No job/state writes. */
final class BackupHistory
{
    /** Period membership follows the attempt's first recorded event, including all later phases. */
    public static function rows(?string $start = null, ?string $end = null, int $limit = 5000, int $before = 0, ?string $beforeDate = null): array
    {
        if (!ClientAccess::allowed()) { throw new \RuntimeException('Forbidden'); }
        global $wpdb;
        $previous = $wpdb->suppress_errors(true);
        try {
        [$table, , $control] = Schema::tables();
        $limit = max(1, min(5001, $limit));
        $having = [];
        if ($start !== null) { $having[] = $wpdb->prepare('MIN(occurred_at) >= %s', $start); }
        if ($end !== null) { $having[] = $wpdb->prepare('MIN(occurred_at) < %s', $end); }
        if ($before > 0) {
            if ($beforeDate === null) { throw new \InvalidArgumentException('Incomplete backup cursor.'); }
            Storage\Validation::date($beforeDate);
            $having[] = $wpdb->prepare('(MIN(occurred_at) < %s OR (MIN(occurred_at)=%s AND MIN(id) < %d))', $beforeDate, $beforeDate, $before);
        }
        $active = "dataset_uuid=(SELECT dataset_uuid FROM `{$control}` WHERE id=1 AND mode='active')";
        $groups = $wpdb->get_results("SELECT COALESCE(run_uuid,event_uuid) AS attempt,MIN(id) AS first_id,MIN(occurred_at) AS started_at FROM `{$table}` WHERE {$active} AND kind='backup_record' GROUP BY COALESCE(run_uuid,event_uuid)"
            . ($having ? ' HAVING ' . implode(' AND ', $having) : '') . " ORDER BY started_at DESC,first_id DESC LIMIT {$limit}", ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($groups)) { throw new \RuntimeException('Backup history read failed.'); }
        if (!$groups) { return []; }
        $keys = implode(',', array_map(static fn ($g) => $wpdb->prepare('%s', $g['attempt']), $groups));
        // Bound phase materialization; refuse rather than silently omit history.
        // Keep the exact COALESCE grouping identity while allowing the existing UUID indexes
        // to serve phase lookup instead of applying an expression to every history row.
        $rows = $wpdb->get_results("SELECT * FROM `{$table}` WHERE {$active} AND kind='backup_record' AND (run_uuid IN ({$keys}) OR (run_uuid IS NULL AND event_uuid IN ({$keys}))) ORDER BY occurred_at,id LIMIT 20001", ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($rows) || count($rows) > 20000) { throw new \RuntimeException('Backup history exceeds display limit.'); }
        $byRun = [];
        foreach ($rows as $row) { $byRun[$row['run_uuid'] ?? $row['event_uuid']][] = $row; }
        return array_map(static fn ($g) => self::attempt($byRun[$g['attempt']]) + ['first_id'=>(int)$g['first_id']], $groups);
        } finally { $wpdb->suppress_errors($previous); }
    }

    public static function attempt(array $phases): array
    {
        usort($phases, static fn ($a, $b) => [$a['occurred_at'], (int)$a['id']] <=> [$b['occurred_at'], (int)$b['id']]);
        $first = $phases[0]; $last = $phases[count($phases)-1];
        $manual = $first['source'] === 'manual';
        $text = implode("\n", array_column($phases, 'client_summary'));
        $failed = in_array('failure', array_column($phases, 'status'), true);
        $compatible = str_contains($text, 'Compatible Mode');
        $complete = $compatible ? (str_contains($last['client_summary'], 'parts acknowledged by client; source ranges rechecked')
            || str_contains($last['client_summary'], 'parts acknowledged by client; per-file SHA-256 and collection coverage verified'))
            : str_contains($last['client_summary'], 'server streaming finished;');
        $state = $manual ? Presentation::label($last['status']) . ' · Manual statement'
            : ($failed ? (str_contains($last['client_summary'], 'cancelled or discarded') ? 'Cancelled / discarded' : 'Failed / interrupted')
                : ($complete ? ($compatible ? 'Parts acknowledged · restore unverified' : 'Stream finished · save / restore unverified') : 'Incomplete / indeterminate'));
        $type = 'Not recorded';
        if (!$manual && preg_match('/^Backup Center (files|database|full) /D', $first['client_summary'], $m)) {
            $type = ['files'=>'Files', 'database'=>'Database', 'full'=>'Full website'][$m[1]];
        }
        $bytes = null;
        if (!$failed && !$compatible && $complete && preg_match('/server streaming finished; ([0-9]+) bytes/', $last['client_summary'], $m)) { $bytes = (int)$m[1]; }
        $duration = !$manual && ($failed || $complete) && count($phases) > 1
            ? max(0, strtotime($last['occurred_at'].' UTC') - strtotime($first['occurred_at'].' UTC')) : null;
        return $first + ['backup_type'=>$type, 'backup_mode'=>$manual ? 'Manual record' : ($compatible ? 'Compatible' : 'Direct'),
            'backup_size'=>$bytes === null ? 'Not recorded' : size_format($bytes, 2),
            'backup_duration'=>$duration === null ? 'Not recorded' : $duration . ' s', 'backup_state'=>$state, 'phases'=>$phases];
    }

    public static function table(array $rows, string $zone, bool $details = true): void
    {
        echo '<div class="mr-table-scroll"><table class="widefat mr-backup-history"><thead><tr>';
        foreach (['Date', 'Type / mode', 'Size', 'Duration', 'Status'] as $label) { echo '<th scope="col">'.esc_html__($label,'maintenance-reporter').'</th>'; }
        echo '</tr></thead><tbody>';
        foreach ($rows as $row) {
            echo '<tr><td>'.esc_html(Presentation::date($row['occurred_at'],$zone)).'</td><td>'.esc_html__($row['backup_type'],'maintenance-reporter').'<small>'.esc_html__($row['backup_mode'],'maintenance-reporter').'</small></td><td>'.esc_html__($row['backup_size'],'maintenance-reporter').'</td><td>'.esc_html__($row['backup_duration'],'maintenance-reporter').'</td><td>'.esc_html__($row['backup_state'],'maintenance-reporter');
            if ($row['source'] === 'manual') { echo '<p>'.esc_html($details ? $row['client_summary'] : explode(' | Provider:', $row['client_summary'])[0]).'</p>'; }
            if ($details) {
                echo '<details><summary>'.esc_html__('Recorded details','maintenance-reporter').'</summary><ul>';
                foreach ($row['phases'] as $phase) { echo '<li>'.esc_html(Presentation::date($phase['occurred_at'],$zone).' · '.$phase['client_summary']).'</li>'; }
                echo '</ul></details>';
            }
            echo '</td></tr>';
        }
        if (!$rows) { echo '<tr><td colspan="5">'.esc_html__('No backup records for this period.','maintenance-reporter').'</td></tr>'; }
        echo '</tbody></table></div>';
    }

    public static function screen(): void
    {
        $cursor = $_GET['backup_before'] ?? '';
        $cursorDate = $_GET['backup_before_date'] ?? '';
        if (!is_string($cursor) || ($cursor !== '' && !preg_match('/^[1-9][0-9]{0,17}$/D', $cursor))) { throw new \InvalidArgumentException('Invalid backup cursor.'); }
        if (!is_string($cursorDate) || (($cursor === '') !== ($cursorDate === ''))) { throw new \InvalidArgumentException('Incomplete backup cursor.'); }
        if ($cursorDate !== '') { Storage\Validation::date($cursorDate); }
        $rows = self::rows(null,null,26,(int)$cursor,$cursorDate === '' ? null : $cursorDate); $more = count($rows)>25; $rows=array_slice($rows,0,25);
        echo '<section class="mr-panel" id="backup-history"><h2>'.esc_html__('Backup History','maintenance-reporter').'</h2><p>'.esc_html__('One entry per attempt. Size and duration appear only when recorded or derivable from recorded phases. Download completion does not verify restoration.','maintenance-reporter').'</p>';
        self::table($rows,Presentation::timezone());
        if ($more) { $last=end($rows); echo '<a class="button" href="'.esc_url(add_query_arg(['backup_before'=>$last['first_id'],'backup_before_date'=>$last['occurred_at']],admin_url('admin.php?page=maintenance-reporter-backup-center'))).'#backup-history">'.esc_html__('Older attempts','maintenance-reporter').'</a>'; }
        if ($cursor !== '') { echo '<a class="button" href="'.esc_url(admin_url('admin.php?page=maintenance-reporter-backup-center')).'#backup-history">'.esc_html__('Newest attempts','maintenance-reporter').'</a>'; }
        echo '</section>';
    }
}
