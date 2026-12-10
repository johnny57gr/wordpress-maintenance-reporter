<?php
declare(strict_types=1);
namespace JPTC\MaintenanceReporter;

use JPTC\MaintenanceReporter\Storage\{Primary, Validation, WpStore};

/** Manual statements reuse the existing publication gate and administrative authority. */
final class ManualRecords
{
    public static function record(array $input): int
    {
        Capabilities::require(Capabilities::MANAGE);
        $event = Validation::event($input);
        if (!in_array($event['kind'], ['manual_maintenance', 'backup_record'], true)
            || $event['source'] !== 'manual' || $event['verification'] !== 'manual_assertion'
            || trim($event['client_summary']) === '' || $event['component_type'] !== 'none'
            || !in_array($event['status'], ['success', 'failure', 'unknown'], true)) {
            throw new \InvalidArgumentException('Invalid manual record.');
        }
        $parameters = ['event' => $event];
        $probe = Primary::open();
        $existing = $probe->select(Schema::tables()[0], [['event_uuid', '=', $event['event_uuid']]], [], 1)[0] ?? null;
        if ($existing) {
            foreach ($event as $key => $value) {
                if ((string) $existing[$key] !== (string) $value) { throw new \InvalidArgumentException('Record identity conflict.'); }
            }
        }
        $old = Authority::option($probe, Authority::OPTION);
        unset($probe);
        $resume = is_array($old) && $old['kind'] === 'record'
            && $old['parameters'] === hash('sha256', serialize($parameters)) ? $old['operation'] : null;
        $a = Authority::start('record', $parameters, $resume);
        try {
            $store = new WpStore(null, $a);
            $store->arm();
            $row = $a->db->select(Schema::tables()[0], [['event_uuid', '=', $event['event_uuid']]], [], 1)[0] ?? null;
            if ($row) {
                foreach ($event as $key => $value) {
                    if ((string) $row[$key] !== (string) $value) { throw new \RuntimeException('Record identity conflict.'); }
                }
                $id = (int) $row['id'];
            } else {
                if ($a->state()['status'] === 'complete') { throw new \RuntimeException('Completed record missing.'); }
                $id = $store->create($event);
            }
            $a->finish();
            return $id;
        } finally { $a->release(); }
    }
}
