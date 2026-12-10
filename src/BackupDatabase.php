<?php
declare(strict_types=1);
namespace JPTC\MaintenanceReporter;

/** Dedicated, non-reconnecting primary snapshot; unbuffered rows, never a full result set. */
final class BackupDatabase
{
    public const MAX_ROW_BYTES = 8388608;
    private \mysqli $db;
    private array $tables = [];
    private array $columns = [];
    public int $rows = 0;
    public function __construct()
    {
        global $wpdb;
        if (!preg_match('/^(127\.0\.0\.1|localhost)(?::([0-9]{1,5}))?$/D', DB_HOST, $host)) {
            throw new \RuntimeException('Unsupported primary profile.');
        }
        $this->db = mysqli_init();
        try {
        $this->db->options(MYSQLI_OPT_CONNECT_TIMEOUT, 3);
        $this->db->options(MYSQLI_OPT_READ_TIMEOUT, 30);
        if (!@$this->db->real_connect($host[1], DB_USER, DB_PASSWORD, DB_NAME, isset($host[2]) ? (int)$host[2] : 3306)
            || !$this->db->set_charset('utf8mb4')) { throw new \RuntimeException('Snapshot unavailable.'); }
        $prefix = $this->db->real_escape_string($wpdb->prefix);
        $length = strlen($wpdb->prefix);
        $objects = $this->query("SELECT TABLE_NAME, TABLE_TYPE, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,{$length})='{$prefix}' ORDER BY TABLE_NAME")->fetch_all(MYSQLI_ASSOC);
        if (!$objects) { throw new \RuntimeException('No installation tables.'); }
        foreach ($objects as $object) {
            if ($object['TABLE_TYPE'] !== 'BASE TABLE' || $object['ENGINE'] !== 'InnoDB') {
                throw new \RuntimeException('Snapshot requires InnoDB base tables; views and other engines are unsupported.');
            }
            $this->tables[] = $object['TABLE_NAME'];
        }
        if ($this->query("SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND LEFT(EVENT_OBJECT_TABLE,{$length})='{$prefix}' LIMIT 1")->num_rows) {
            throw new \RuntimeException('Tables with triggers require a separate database backup.');
        }
        if ($this->query("SELECT TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,{$length})='{$prefix}' AND REFERENCED_TABLE_NAME IS NOT NULL AND (REFERENCED_TABLE_SCHEMA<>DATABASE() OR LEFT(REFERENCED_TABLE_NAME,{$length})<>'{$prefix}') LIMIT 1")->num_rows) {
            throw new \RuntimeException('Cross-installation foreign keys require a separate database backup.');
        }
        $this->query("SET SESSION time_zone='+00:00'");
        $this->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->query('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        // Establish metadata locks for every included table before emitting a byte.
        foreach ($this->tables as $table) {
            $this->query('SELECT * FROM ' . self::name($table) . ' LIMIT 0')->free();
            $this->columns[$table] = $this->query('SHOW FULL COLUMNS FROM ' . self::name($table))->fetch_all(MYSQLI_ASSOC);
            foreach ($this->columns[$table] as $column) {
                if (preg_match('/^(geometry|point|linestring|polygon|multipoint|multilinestring|multipolygon|geometrycollection)$/i', $column['Type'])) {
                    throw new \RuntimeException('Geometry columns require a separate database backup.');
                }
            }
        }
        } catch (\Throwable $error) { $this->close(); throw $error; }
    }
    public static function name(string $name): string { return '`' . str_replace('`', '``', $name) . '`'; }
    private function query(string $sql, int $mode = MYSQLI_STORE_RESULT): \mysqli_result|bool
    {
        $result = $this->db->query($sql, $mode);
        if ($result === false) { throw new \RuntimeException('Snapshot query failed.'); }
        return $result;
    }
    public function tables(): array { return $this->tables; }
    public function sql(): \Generator
    {
        yield "-- Maintenance Reporter: installation-prefix tables only; not a restore verification.\n-- Keep the site quiescent for file/database consistency.\nSET NAMES utf8mb4;\nSET time_zone='+00:00';\nSET @MR_OLD_SQL_MODE=@@SQL_MODE;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\nSET FOREIGN_KEY_CHECKS=0;\n";
        foreach ($this->tables as $table) {
            $quoted = self::name($table);
            $create = $this->query('SHOW CREATE TABLE ' . $quoted)->fetch_row()[1];
            yield "DROP TABLE IF EXISTS {$quoted};\n{$create};\n";
            $columns = $this->columns[$table];
            $names = []; $jsonColumns = []; $bitColumns = [];
            foreach ($columns as $column) {
                if (!preg_match('/(?:VIRTUAL|STORED) GENERATED/i', $column['Extra'])) {
                    $names[] = self::name($column['Field']); $jsonColumns[] = strtolower($column['Type']) === 'json';
                    $bitColumns[] = preg_match('/^bit\(/i', $column['Type']) === 1;
                }
            }
            if (!$names) { throw new \RuntimeException('Unsupported generated-only table.'); }
            $list = implode(',', $names);
            $size = implode('+', array_map(static fn($n) => 'COALESCE(OCTET_LENGTH(' . $n . '),0)', $names));
            // Oversized rows are rejected by SQL before their values can reach PHP memory.
            $projection = implode(',', array_map(static fn($n) => 'IF((' . $size . ')<=' . self::MAX_ROW_BYTES . ',' . $n . ',NULL)', $names));
            $result = $this->query('SELECT (' . $size . '),' . $projection . ' FROM ' . $quoted, MYSQLI_USE_RESULT);
            try {
                while ($row = $result->fetch_row()) {
                    if ((int)array_shift($row) > self::MAX_ROW_BYTES) { throw new \RuntimeException('Database row exceeds the 8 MiB safety limit.'); }
                    yield "INSERT INTO {$quoted} ({$list}) VALUES (";
                    foreach ($row as $i => $value) {
                        if ($i > 0) { yield ','; }
                        if ($value === null) { yield 'NULL'; }
                        elseif ($bitColumns[$i]) {
                            // IF(..., BIT, NULL) is returned as decimal text, not raw bit bytes.
                            if (!preg_match('/^[0-9]{1,20}$/D', $value)) { throw new \RuntimeException('Invalid BIT value.'); }
                            yield $value;
                        }
                        else {
                            yield $jsonColumns[$i] ? "CONVERT(UNHEX('" : "UNHEX('";
                            for ($offset = 0, $length = strlen($value); $offset < $length; $offset += 32768) {
                                yield bin2hex(substr($value, $offset, 32768));
                            }
                            yield $jsonColumns[$i] ? "') USING utf8mb4)" : "')";
                        }
                    }
                    yield ");\n"; ++$this->rows;
                }
            } finally { $result->free(); }
        }
        yield "SET FOREIGN_KEY_CHECKS=1;\nSET SQL_MODE=@MR_OLD_SQL_MODE;\n-- MR_BACKUP_SQL_COMPLETE\n";
    }
    public function close(): void
    {
        if (isset($this->db)) { try { $this->db->rollback(); $this->db->close(); } catch (\Throwable $ignored) {} unset($this->db); }
    }
    public function __destruct() { $this->close(); }
}
