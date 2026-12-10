<?php
declare(strict_types=1);

namespace JPTC\MaintenanceReporter\Storage;

final class Validation
{
    public static function text(mixed $value, int $max): string
    {
        if (!is_string($value) || preg_match('//u', $value) !== 1 || strlen($value) > $max
            || preg_match('/[<>\x00-\x1f\x7f]/', $value) || preg_match('~(?:https?://|ftp://|password\s*[:=]|authorization\s*:)~i', $value)) {
            throw new \InvalidArgumentException('Invalid plain text.');
        }
        return $value;
    }

    public static function enum(mixed $value, array $allowed): string
    {
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            throw new \InvalidArgumentException('Invalid classification.');
        }
        return $value;
    }

    public static function uuid(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $value)) {
            throw new \InvalidArgumentException('Invalid UUID.');
        }
        return $value;
    }

    public static function date(mixed $value): string
    {
        if (!is_string($value)) {
            throw new \InvalidArgumentException('Invalid UTC date.');
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new \DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d H:i:s') !== $value || $value < '1970-01-01 00:00:00') {
            throw new \InvalidArgumentException('Invalid UTC date.');
        }
        return $value;
    }

    public static function event(array $input): array
    {
        $allowed = ['event_uuid', 'run_uuid', 'kind', 'component_type', 'component_key', 'from_version', 'target_version', 'observed_version', 'source', 'status', 'verification', 'client_summary', 'actor_user_id', 'occurred_at'];
        if (array_diff(array_keys($input), $allowed)) {
            throw new \InvalidArgumentException('Unknown event field.');
        }
        $out = [
            'event_uuid' => self::uuid($input['event_uuid'] ?? null),
            'run_uuid' => isset($input['run_uuid']) ? self::uuid($input['run_uuid']) : null,
            'kind' => self::enum($input['kind'] ?? null, ['update', 'manual_maintenance', 'backup_record']),
            'component_type' => self::enum($input['component_type'] ?? 'none', ['none', 'core', 'plugin', 'theme']),
            'component_key' => isset($input['component_key']) ? self::text($input['component_key'], 191) : null,
            'source' => self::enum($input['source'] ?? 'unknown', ['unknown', 'interactive', 'automatic', 'cli', 'manual', 'provider', 'backup']),
            'status' => self::enum($input['status'] ?? 'unknown', ['pending', 'success', 'failure', 'rollback', 'rollback_failed', 'unknown']),
            'verification' => self::enum($input['verification'] ?? 'unverified', ['unverified', 'updater_reported', 'version_confirmed', 'manual_assertion']),
            'client_summary' => self::text($input['client_summary'] ?? '', 255),
            'actor_user_id' => $input['actor_user_id'] ?? null,
            'occurred_at' => self::date($input['occurred_at'] ?? gmdate('Y-m-d H:i:s')),
        ];
        foreach (['from_version', 'target_version', 'observed_version'] as $key) {
            $value = $input[$key] ?? null;
            if ($value !== null && (!is_string($value) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9.+_\-]{0,63}$/D', $value))) {
                throw new \InvalidArgumentException('Invalid version.');
            }
            $out[$key] = $value;
        }
        if ($out['actor_user_id'] !== null && (!is_int($out['actor_user_id']) || $out['actor_user_id'] < 1)) {
            throw new \InvalidArgumentException('Invalid actor.');
        }
        if ($out['component_type'] !== 'none' && (!is_string($out['component_key']) || !preg_match('~^[A-Za-z0-9][A-Za-z0-9._/-]*$~D', $out['component_key']) || str_contains($out['component_key'], '..'))) {
            throw new \InvalidArgumentException('Invalid component identifier.');
        }
        if ($out['kind'] === 'update' && $out['component_type'] === 'none') {
            throw new \InvalidArgumentException('Update requires a component.');
        }
        $backupOperation = $out['kind'] === 'backup_record' && $out['source'] === 'backup'
            && $out['verification'] === 'unverified' && in_array($out['status'], ['unknown', 'failure'], true);
        if ($out['source'] === 'backup' && !$backupOperation) { throw new \InvalidArgumentException('Invalid backup operation.'); }
        if ($out['kind'] !== 'update' && !$backupOperation && ($out['source'] !== 'manual' || $out['verification'] !== 'manual_assertion')) {
            throw new \InvalidArgumentException('Manual entries must remain assertions.');
        }
        return $out;
    }

    public static function evidence(string $type, array $payload): string
    {
        self::enum($type, ['attempt_started', 'install_result', 'version_observed', 'automatic_result', 'interruption', 'manual_assertion', 'capture_closed']);
        if (!$payload || array_diff(array_keys($payload), ['hook', 'result', 'version', 'error_category'])) {
            throw new \InvalidArgumentException('Unknown or empty evidence payload.');
        }
        foreach ($payload as $key => $value) {
            if ($key === 'hook') {
                self::enum($value, ['pre_auto_update', 'upgrader_pre_download', '_core_updated_successfully', 'upgrader_package_options', 'upgrader_pre_install', 'upgrader_install_package_result', 'upgrader_process_complete', 'automatic_updates_complete', 'shutdown', 'manual']);
            } elseif ($key === 'result') {
                self::enum($value, ['success', 'failure', 'rollback', 'rollback_failed', 'pending', 'unknown']);
            } elseif ($key === 'error_category') {
                self::enum($value, ['download', 'filesystem', 'package', 'health_check', 'interrupted', 'unknown']);
            } elseif (!is_string($value) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9.+_\-]{0,63}$/D', $value)) {
                throw new \InvalidArgumentException('Invalid evidence version.');
            }
        }
        ksort($payload);
        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
