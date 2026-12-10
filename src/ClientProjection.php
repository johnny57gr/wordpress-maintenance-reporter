<?php
declare(strict_types=1);

namespace JPTC\MaintenanceReporter;

final class ClientProjection
{
    public const FIELDS = ['event_uuid', 'kind', 'component_type', 'from_version', 'target_version', 'observed_version', 'status', 'verification', 'client_summary', 'occurred_at'];

    public static function fromEvent(array $event): array
    {
        if ($event['kind'] === 'update' && !(($event['source'] ?? '') === 'manual' && ($event['verification'] ?? '') === 'manual_assertion')) {
            $event['status'] = 'unknown'; $event['verification'] = 'unverified';
        }
        return array_intersect_key($event, array_flip(self::FIELDS));
    }
}
