<?php
declare(strict_types=1);
namespace JPTC\MaintenanceReporter\Storage;

/** A single nonpersistent primary session. Implementations must never reconnect/replay. */
interface Connection
{
    public function id(): string;
    public function begin(): void;
    public function commit(): void;
    public function rollback(): void;
    public function now(): string;
    public function mutex(string $name, bool $acquire): bool;
    public function owns(string $name): bool;
    /** Predicates are [column, =|>|<=|IS, scalar]; order is an identifier list. */
    public function select(string $table, array $where = [], array $order = [], int $limit = 1, string $lock = ''): array;
    public function insert(string $table, array $data): int;
    public function update(string $table, array $data, array $where): int;
    public function delete(string $table, array $where): int;
    /** Exact owned-table definition, or null. No implicit repair. */
    public function describe(string $table): ?array;
    public function ddl(string $sql): void;
}
