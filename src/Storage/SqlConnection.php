<?php
declare(strict_types=1);
namespace JPTC\MaintenanceReporter\Storage;

/** Narrow SQL adapter: no wpdb, option mutation APIs, hooks, pooling or reconnect. */
final class SqlConnection implements Connection
{
    private \mysqli $link;
    private string $session;
    private bool $failed = false;
    private bool $rollbackRequired = false;
    public function __construct(private ?\Closure $observer = null)
    {
        // The first supported profile is one local primary, no db/cache routing drop-ins.
        if (!defined('DB_HOST') || !preg_match('/^(127\.0\.0\.1|localhost)(?::([0-9]{1,5}))?$/D', DB_HOST, $m)
            || wp_using_ext_object_cache() || file_exists(WP_CONTENT_DIR . '/db.php') || file_exists(WP_CONTENT_DIR . '/object-cache.php')) {
            throw new \RuntimeException('Unsupported primary/cache profile.');
        }
        try {
            $this->link = mysqli_init();
            $this->link->options(MYSQLI_OPT_CONNECT_TIMEOUT, 3);
            $this->link->options(MYSQLI_OPT_READ_TIMEOUT, 5);
            if (!@$this->link->real_connect($m[1], DB_USER, DB_PASSWORD, DB_NAME, isset($m[2]) ? (int) $m[2] : 3306)
                || !$this->link->set_charset('utf8mb4')) { throw new \RuntimeException(); }
            $this->session = (string) $this->link->thread_id;
            $this->run('SET SESSION innodb_lock_wait_timeout = 3');
        } catch (\Throwable $e) { $this->terminate(); throw new \RuntimeException('Primary unavailable.', (int)$e->getCode()); }
    }
    private function terminate(): void
    {
        $this->failed = true;
        // A terminal adapter must not leave a live transaction/mutex behind.
        if (isset($this->link)) { try { $this->link->close(); } catch (\Throwable $ignored) {} }
    }
    private function run(string $sql): mixed
    {
        if ($this->failed) { throw new \RuntimeException('Primary session is terminal.'); }
        if ($this->rollbackRequired && $sql !== 'ROLLBACK') { throw new \RuntimeException('Primary rollback required.'); }
        $driverCode = 0;
        try {
            if ((string) $this->link->thread_id !== $this->session) { throw new \RuntimeException(); }
            if ($this->observer) { ($this->observer)(['phase'=>'dispatch','session'=>$this->session,'verb'=>strtok($sql,' '),'fingerprint'=>hash('sha256',$sql)]); }
            try { $r = @$this->link->query($sql); }
            catch (\mysqli_sql_exception $e) { $driverCode = (int)$e->getCode(); throw $e; }
            if ($r === false) { $driverCode = $this->link->errno; throw new \RuntimeException(); }
            if ($this->observer) { ($this->observer)(['phase'=>'returned','session'=>$this->session,'verb'=>strtok($sql,' '),'fingerprint'=>hash('sha256',$sql)]); }
            if ($sql === 'ROLLBACK') { $this->rollbackRequired = false; }
            return $r;
        } catch (\Throwable $e) {
            // Row-level deadlock/lock timeout can be rolled back and isolated. Transport/commit ambiguity is terminal.
            $rowStatement = in_array(strtok($sql, ' '), ['SELECT','INSERT','UPDATE','DELETE'], true);
            if ($rowStatement && in_array($driverCode, [1205,1213], true)) { $this->rollbackRequired = true; }
            else { $this->terminate(); }
            // Keep the numeric code, never expose driver SQL/message through a previous exception.
            throw new \RuntimeException('Primary operation indeterminate.', $driverCode);
        }
    }
    private static function name(string $s): string
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/D', $s)) { throw new \InvalidArgumentException('Invalid SQL identifier.'); }
        return '`' . $s . '`';
    }
    private function value(mixed $v): string
    {
        if ($v === null) { return 'NULL'; }
        if (!is_scalar($v)) { throw new \InvalidArgumentException('Invalid SQL value.'); }
        return "'" . $this->link->real_escape_string((string) $v) . "'";
    }
    private function predicate(array $where): string
    {
        $parts = [];
        foreach ($where as [$key, $op, $v]) {
            if (!in_array($op, ['=', '>', '<=', 'IS'], true) || ($op === 'IS' && $v !== null)) { throw new \InvalidArgumentException('Invalid predicate.'); }
            $parts[] = self::name($key) . ' ' . $op . ' ' . $this->value($v);
        }
        return $parts ? ' WHERE ' . implode(' AND ', $parts) : '';
    }
    private function writable(string $table, array $data, array $where = []): void
    {
        $tables = \JPTC\MaintenanceReporter\Schema::tables();
        if (in_array($table, $tables, true)) { return; }
        global $wpdb;
        if ($table !== $wpdb->options) { throw new \RuntimeException('Write target refused.'); }
        $key = $data['option_name'] ?? null;
        foreach ($where as [$field, $op, $v]) { if ($field === 'option_name' && $op === '=') { $key = $v; } }
        if (!in_array($key, \JPTC\MaintenanceReporter\Authority::OPTIONS, true)) { throw new \RuntimeException('Option target refused.'); }
    }
    public function id(): string { return $this->session; }
    public function begin(): void { $this->run('START TRANSACTION'); }
    public function commit(): void { $this->run('COMMIT'); }
    public function rollback(): void { if (!$this->failed) { $this->run('ROLLBACK'); } }
    public function now(): string { return $this->run('SELECT UTC_TIMESTAMP(6) AS t')->fetch_assoc()['t']; }
    public function mutex(string $name, bool $acquire): bool
    {
        $fn = $acquire ? 'GET_LOCK' : 'RELEASE_LOCK';
        return (int) $this->run('SELECT ' . $fn . '(' . $this->value($name) . ($acquire ? ',3' : '') . ') AS ok')->fetch_assoc()['ok'] === 1;
    }
    public function owns(string $name): bool { return (string) ($this->run('SELECT IS_USED_LOCK(' . $this->value($name) . ') AS owner')->fetch_assoc()['owner'] ?? '') === $this->session; }
    public function select(string $table, array $where = [], array $order = [], int $limit = 1, string $lock = ''): array
    {
        if ($limit < 1 || $limit > 1001 || !in_array($lock, ['', 'share', 'update'], true)) { throw new \InvalidArgumentException('Invalid read.'); }
        $tail = $lock === 'share' ? ' LOCK IN SHARE MODE' : ($lock === 'update' ? ' FOR UPDATE' : '');
        return $this->run('SELECT * FROM ' . self::name($table) . $this->predicate($where)
            . ($order ? ' ORDER BY ' . implode(',', array_map(self::name(...), $order)) : '') . ' LIMIT ' . $limit . $tail)->fetch_all(MYSQLI_ASSOC);
    }
    public function insert(string $table, array $data): int
    {
        $this->writable($table, $data);
        $this->run('INSERT INTO ' . self::name($table) . ' (' . implode(',', array_map(self::name(...), array_keys($data))) . ') VALUES (' . implode(',', array_map($this->value(...), array_values($data))) . ')');
        return (int) $this->link->insert_id;
    }
    public function update(string $table, array $data, array $where): int
    {
        if (!$where) { throw new \InvalidArgumentException('Unbounded write.'); }
        $this->writable($table, $data, $where); $set = [];
        foreach ($data as $k => $v) { $set[] = self::name($k) . '=' . $this->value($v); }
        $this->run('UPDATE ' . self::name($table) . ' SET ' . implode(',', $set) . $this->predicate($where));
        return $this->link->affected_rows;
    }
    public function delete(string $table, array $where): int
    {
        if (!$where) { throw new \InvalidArgumentException('Unbounded delete.'); }
        $this->writable($table, [], $where); $this->run('DELETE FROM ' . self::name($table) . $this->predicate($where));
        return $this->link->affected_rows;
    }
    public function describe(string $table): ?array
    {
        $status = $this->run('SELECT ENGINE,TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=' . $this->value($table))->fetch_assoc();
        if (!$status) { return null; }
        $columns = $this->run('SHOW FULL COLUMNS FROM ' . self::name($table))->fetch_all(MYSQLI_ASSOC);
        $indexes = $this->run('SHOW INDEX FROM ' . self::name($table))->fetch_all(MYSQLI_ASSOC);
        return ['engine' => $status['ENGINE'], 'collation' => $status['TABLE_COLLATION'], 'columns' => $columns, 'indexes' => $indexes];
    }
    public function ddl(string $sql): void
    {
        $names = implode('|', array_map(static fn($n) => preg_quote($n, '/'), \JPTC\MaintenanceReporter\Schema::tables()));
        if (!preg_match('/^(?:CREATE TABLE|ALTER TABLE|DROP TABLE) `(' . $names . ')` /D', $sql)) { throw new \RuntimeException('DDL target refused.'); }
        $this->run($sql);
    }
}
