<?php
declare(strict_types=1);
namespace JPTC\MaintenanceReporter;

/** Display-only helpers. Stored observations and client authorization remain unchanged. */
final class Presentation
{
    /** Remove the generated operation identifier from prose, preserving every recorded phase/outcome. */
    public static function summary(string $text): string
    {
        return preg_replace('/^(Backup Center (?:files|database|full)) \[[a-f0-9-]{36}\]: /D', '$1: ', $text) ?? $text;
    }
    public static function label(string $value): string
    {
        $labels = ['update' => 'Update observation', 'manual_maintenance' => 'Manual maintenance',
            'backup_record' => 'Backup record', 'core' => 'WordPress Core', 'plugin' => 'Plugin', 'theme' => 'Theme',
            'none' => '—', 'unknown' => 'Unknown', 'unverified' => 'Not independently verified',
            'manual_assertion' => 'Manual statement', 'updater_reported' => 'Reported by updater',
            'version_confirmed' => 'Version observed', 'pending' => 'Pending', 'success' => 'Reported completed',
            'failure' => 'Reported failed', 'rollback' => 'Rollback reported', 'rollback_failed' => 'Rollback failure reported',
            'attempt_started' => 'Update attempt recorded', 'install_result' => 'Installation result',
            'version_observed' => 'Version observed', 'automatic_result' => 'Automatic updater result',
            'interruption' => 'Observation interrupted', 'capture_closed' => 'Observation closed'];
        return isset($labels[$value]) ? __($labels[$value], 'maintenance-reporter') : __('Not recorded', 'maintenance-reporter');
    }

    public static function component(array $row): string
    {
        $type = $row['component_type'] ?? 'none';
        $key = $row['component_key'] ?? '';
        if ($type === 'core') { return self::label('core'); }
        if (!in_array($type, ['plugin', 'theme'], true)) { return self::label('none'); }
        // Resolve only exact registry keys. Never open a request- or record-controlled path.
        if ($type === 'plugin') {
            if (!function_exists('get_plugins')) { require_once ABSPATH . 'wp-admin/includes/plugin.php'; }
            $plugins = get_plugins();
            if (isset($plugins[$key]['Name'])) { return wp_strip_all_tags($plugins[$key]['Name']); }
        } else {
            $themes = wp_get_themes();
            if (isset($themes[$key])) { return wp_strip_all_tags($themes[$key]->get('Name')); }
        }
        if (is_string($key) && preg_match('~^[A-Za-z0-9][A-Za-z0-9._/-]*$~D', $key) && !str_contains($key, '..')) {
            $slug = str_contains($key, '/') ? explode('/', $key)[0] : preg_replace('/\.php$/', '', $key);
            return ucwords(str_replace(['-', '_', '.'], ' ', $slug)) . ' (' . __('name unavailable', 'maintenance-reporter') . ')';
        }
        return self::label($type) . ' (' . __('name unavailable', 'maintenance-reporter') . ')';
    }

    /** WordPress supports named zones and fixed UTC offsets. Stored policy remains untouched. */
    public static function timezone(): string
    {
        return wp_timezone_string();
    }

    public static function validTimezone(string $zone): bool
    {
        return in_array($zone, timezone_identifiers_list(), true)
            || preg_match('/^[+-](?:0[0-9]|1[0-3]):[0-5][0-9]$|^[+-]14:00$/D', $zone) === 1;
    }

    public static function date(string $utc, ?string $zone = null, string $format = 'd M Y, H:i'): string
    {
        Storage\Validation::date($utc);
        $zone ??= self::timezone();
        $date = new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));
        return wp_date($format, $date->getTimestamp(), new \DateTimeZone($zone));
    }

    /** Construct each calendar midnight independently: DST may skip midnight or an entire day. */
    public static function dayBoundary(string $day, string $zone, bool $next = false): string
    {
        Storage\Validation::date($day . ' 00:00:00');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day) || !self::validTimezone($zone)) {
            throw new \InvalidArgumentException('Invalid calendar boundary.');
        }
        $calendar = new \DateTimeImmutable($day, new \DateTimeZone('UTC'));
        if ($next) { $calendar = $calendar->modify('+1 day'); }
        return (new \DateTimeImmutable($calendar->format('Y-m-d') . ' 00:00:00', new \DateTimeZone($zone)))
            ->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** Reject DST gaps; repeated times require an explicit first/second occurrence. */
    public static function localToUtc(string $local, string $zone, string $fold = ''): string
    {
        $local = str_replace('T', ' ', $local);
        if (strlen($local) === 16) { $local .= ':00'; }
        Storage\Validation::date($local);
        if (!in_array($fold, ['', 'first', 'second'], true) || !self::validTimezone($zone)) {
            throw new \InvalidArgumentException('Choose a valid timezone and daylight-saving occurrence.');
        }
        $tz = new \DateTimeZone($zone);
        $wall = (new \DateTimeImmutable($local, new \DateTimeZone('UTC')))->getTimestamp();
        $offsets = [$tz->getOffset(new \DateTimeImmutable('@' . $wall))];
        foreach ($tz->getTransitions($wall - 172800, $wall + 172800) ?: [] as $transition) { $offsets[] = $transition['offset']; }
        $matches = [];
        foreach (array_unique($offsets) as $offset) {
            $candidate = (new \DateTimeImmutable('@' . ($wall - $offset)))->setTimezone($tz);
            if ($candidate->format('Y-m-d H:i:s') === $local) { $matches[] = $wall - $offset; }
        }
        sort($matches);
        if (!$matches) { throw new \InvalidArgumentException('This local time does not exist because the clocks move forward. Choose another time.'); }
        if (count($matches) > 1 && $fold === '') {
            throw new \InvalidArgumentException('This local time occurs twice when clocks move back. Choose the first or second occurrence.');
        }
        $utc = gmdate('Y-m-d H:i:s', $fold === 'second' ? $matches[count($matches) - 1] : $matches[0]);
        return Storage\Validation::date($utc);
    }

    public static function badge(array $row): string
    {
        $manual = ($row['verification'] ?? '') === 'manual_assertion';
        $status = $manual ? self::label((string) $row['status']) : __('Unknown outcome', 'maintenance-reporter');
        return '<span class="mr-badge">' . esc_html($status) . '</span><small class="mr-muted">' . esc_html($manual ? self::label('manual_assertion') : self::label('unverified')) . '</small>';
    }

    public static function versions(array $row): string
    {
        $parts = [];
        foreach (['from_version' => 'From', 'observed_version' => 'To'] as $key => $label) {
            $parts[] = __($label, 'maintenance-reporter') . ': ' . (($row[$key] ?? null) ?: __('Not recorded', 'maintenance-reporter'));
        }
        return implode(' · ', $parts);
    }
}
