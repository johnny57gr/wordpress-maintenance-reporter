<?php
declare(strict_types=1);

namespace JPTC\MaintenanceReporter;

final class Settings
{
    public const OPTION = 'maintenance_reporter_settings';

    public static function normalize(array $input): array
    {
        if (array_diff(array_keys($input), ['retention_months', 'reporting_timezone', 'delete_on_uninstall'])) {
            throw new \InvalidArgumentException('Unknown setting.');
        }
        $months = array_key_exists('retention_months', $input) ? $input['retention_months'] : 24;
        $zone = array_key_exists('reporting_timezone', $input) ? $input['reporting_timezone'] : 'UTC';
        $delete = array_key_exists('delete_on_uninstall', $input) ? $input['delete_on_uninstall'] : false;
        if (!is_int($months) || $months < 1 || $months > 120 || !is_string($zone)
            || !in_array($zone, timezone_identifiers_list(), true) || !is_bool($delete)) {
            throw new \InvalidArgumentException('Invalid settings.');
        }
        return ['retention_months' => $months, 'reporting_timezone' => $zone, 'delete_on_uninstall' => $delete];
    }

    public static function initialize(): void
    {
        throw new \RuntimeException('Settings initialization requires explicit lifecycle authority.');
    }

    public static function get(): array
    {
        $value = Authority::option(Storage\Primary::open(), self::OPTION);
        if (!is_array($value)) {
            throw new \RuntimeException('Invalid stored settings.');
        }
        $normalized = self::normalize($value);
        if (array_diff_key($normalized, $value)) {
            throw new \RuntimeException('Incomplete stored settings.');
        }
        return $normalized;
    }

    public static function update(array $value, ?string $resume = null): void
    {
        Capabilities::require(Capabilities::MANAGE);
        $normalized = self::normalize($value);
        $a = Authority::start('settings', $normalized, $resume);
        try {
            if ($a->state()['status'] === 'complete') { return; }
            Schema::verify($a->db);
            if (!isset($a->state()['checkpoint']['policy_written'])) {
                $a->transaction(function (Authority $a) use ($normalized): void {
                    $g = Storage\WpStore::gate($a->db, 'update');
                    if ($g['dataset_uuid']!==$a->state()['dataset']) { throw new \RuntimeException('Settings dataset mismatch.'); }
                    if ($g['mode'] === 'deleting') { throw new \RuntimeException('Cleanup in progress.'); }
                    $old = Authority::option($a->db, self::OPTION, 'update');
                    if (!is_array($old) || self::normalize($old) !== $old || hash('sha256', serialize($old)) !== $g['policy_digest']) { throw new \RuntimeException('Policy drift.'); }
                    $a->optionWrite(self::OPTION, $normalized);
                    $a->db->update(Schema::tables()[2], ['policy_revision'=>(int)$g['policy_revision']+1, 'policy_digest'=>hash('sha256', serialize($normalized))], [['id','=',1]]);
                    $a->save('policy_written', ['policy_written'=>true]);
                });
            }
            $a->finish();
        } finally { $a->release(); }
    }
}
