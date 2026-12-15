<?php
declare(strict_types=1);
namespace JPTC\MaintenanceReporter;

/** Lossless checkpoint-only tuples. ZIP descriptors and public restore format stay unchanged. */
final class CompatibleMetadata
{
    private static function invalid(): never { throw new \JsonException('Invalid compact checkpoint.'); }
    private static function hash(string $hex): string
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $hex)) { self::invalid(); }
        return base64_encode(hex2bin($hex));
    }
    private static function unhash(mixed $value): string
    {
        $bytes = is_string($value) ? base64_decode($value, true) : false;
        if ($bytes === false || strlen($bytes) !== 32 || base64_encode($bytes) !== $value) { self::invalid(); }
        return bin2hex($bytes);
    }
    public static function encode(array $job): string
    {
        $out = $job; $out['_codec'] = 1; $index = [];
        if (isset($job['inventory']['entries'])) {
            $prefixes = []; $prefixIds = []; $numbers = []; $numberIds = []; $entries = [];
            $number = static function(int $n) use (&$numbers, &$numberIds): int {
                if (!array_key_exists($n, $numberIds)) { $numberIds[$n] = count($numbers); $numbers[] = $n; }
                return $numberIds[$n];
            };
            foreach ($job['inventory']['entries'] as $i => [$path, $stat]) {
                $slash = strrpos($path, '/'); $prefix = $slash === false ? '' : substr($path, 0, $slash + 1);
                if (!array_key_exists($prefix, $prefixIds)) { $prefixIds[$prefix] = count($prefixes); $prefixes[] = $prefix; }
                if (isset($index['wordpress/' . $path])) { self::invalid(); }
                $index['wordpress/' . $path] = $i;
                $entries[] = [$prefixIds[$prefix], substr($path, strlen($prefix)), $number($stat['dev']), $stat['ino'],
                    $stat['size'], $number($stat['mtime']), $number($stat['ctime'])];
            }
            $out['inventory']['entries'] = $entries;
            $out['inventory']['prefixes'] = $prefixes; $out['inventory']['numbers'] = $numbers;
            foreach ($out['inventory']['directories'] ?? [] as $i => [$path, $hash]) { $out['inventory']['directories'][$i][1] = self::hash($hash); }
            foreach ($out['inventory']['queue'] ?? [] as $i => [$path, $offset, $hash]) {
                if ($hash !== null) { $out['inventory']['queue'][$i][2] = self::hash($hash); }
            }
        }
        $receipt = static function(array $part) use ($index): array {
            $ranges = [];
            foreach ($part['ranges'] as $r) {
                $file = $r['path'] === 'database.sql' ? -1 : ($index[$r['path']] ?? null);
                if ($file === null) { self::invalid(); }
                $ranges[] = [$file, $r['offset'], $r['length'], self::hash($r['sha256'])];
            }
            $part['ranges'] = $ranges; return $part;
        };
        foreach ($out['parts'] ?? [] as $i => $p) { $out['parts'][$i] = $receipt($p); }
        if (isset($out['pending'])) { $out['pending'] = $receipt($out['pending']); }
        return json_encode($out, JSON_THROW_ON_ERROR);
    }
    public static function decode(string $raw): array
    {
        $job = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($job)) { self::invalid(); }
        if (!array_key_exists('_codec', $job)) { return $job; } // Existing RC7/RC8/early RC8.1 jobs.
        if ($job['_codec'] !== 1) { self::invalid(); }
        unset($job['_codec']);
        if (isset($job['inventory']['entries'])) {
            $prefixes = $job['inventory']['prefixes'] ?? null; $numbers = $job['inventory']['numbers'] ?? null;
            if (!is_array($prefixes) || !is_array($numbers) || !is_array($job['inventory']['entries'])
                || count($job['inventory']['entries']) > 50000) { self::invalid(); }
            foreach ($prefixes as $p) { if (!is_string($p)) { self::invalid(); } }
            foreach ($numbers as $n) { if (!is_int($n)) { self::invalid(); } }
            foreach ($job['inventory']['entries'] as $i => $e) {
                if (!is_array($e) || count($e) !== 7 || array_keys($e) !== range(0, 6)
                    || !is_int($e[0]) || !isset($prefixes[$e[0]]) || !is_string($e[1])
                    || !is_int($e[2]) || !isset($numbers[$e[2]]) || !is_int($e[3]) || !is_int($e[4])
                    || !is_int($e[5]) || !isset($numbers[$e[5]]) || !is_int($e[6]) || !isset($numbers[$e[6]])) { self::invalid(); }
                $job['inventory']['entries'][$i] = [$prefixes[$e[0]] . $e[1],
                    ['dev' => $numbers[$e[2]], 'ino' => $e[3], 'size' => $e[4], 'mtime' => $numbers[$e[5]], 'ctime' => $numbers[$e[6]]]];
            }
            unset($job['inventory']['prefixes'], $job['inventory']['numbers']);
            foreach ($job['inventory']['directories'] ?? [] as $i => [$path, $hash]) { $job['inventory']['directories'][$i][1] = self::unhash($hash); }
            foreach ($job['inventory']['queue'] ?? [] as $i => [$path, $offset, $hash]) {
                if ($hash !== null) { $job['inventory']['queue'][$i][2] = self::unhash($hash); }
            }
        }
        $entries = $job['inventory']['entries'] ?? [];
        $receipt = static function(array $part) use ($entries): array {
            $ranges = [];
            foreach ($part['ranges'] as $r) {
                if (!is_array($r) || array_keys($r) !== range(0, 3) || !is_int($r[0]) || !is_int($r[1]) || $r[1] < 0
                    || !is_int($r[2]) || $r[2] < 0 || ($r[0] !== -1 && !isset($entries[$r[0]]))) { self::invalid(); }
                $ranges[] = ['path' => $r[0] === -1 ? 'database.sql' : 'wordpress/' . $entries[$r[0]][0],
                    'offset' => $r[1], 'length' => $r[2], 'sha256' => self::unhash($r[3])];
            }
            $part['ranges'] = $ranges; return $part;
        };
        foreach ($job['parts'] ?? [] as $i => $p) { $job['parts'][$i] = $receipt($p); }
        if (isset($job['pending'])) { $job['pending'] = $receipt($job['pending']); }
        return $job;
    }
    /** Lower bound only; split ranges and real receipts remain subject to the unchanged hard save cap. */
    public static function minimumBytes(array $job): int
    {
        $bytes = strlen(self::encode($job));
        foreach ($job['inventory']['entries'] ?? [] as $i => [$path, $stat]) {
            $bytes += strlen(json_encode([$i, 0, $stat['size'], base64_encode(str_repeat("\0", 32))], JSON_THROW_ON_ERROR)) + 1;
        }
        return $bytes;
    }
}
