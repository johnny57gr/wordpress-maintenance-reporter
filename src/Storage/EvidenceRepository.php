<?php
declare(strict_types=1);

namespace JPTC\MaintenanceReporter\Storage;

interface EvidenceRepository
{
    public function append(int $eventId, string $type, array $payload, ?string $dedupeKey = null): int;
    public function forEvent(int $eventId, int $limit = 100): array;
}
