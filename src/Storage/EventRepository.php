<?php
declare(strict_types=1);

namespace JPTC\MaintenanceReporter\Storage;

interface EventRepository
{
    public function create(array $event): int;
    public function find(int $id): ?array;
    public function delete(int $id): void;
    public function reconcile(int $id, bool $stale = false): void;
    public function recoveryPage(int $after, int $limit = 25): array;
}
