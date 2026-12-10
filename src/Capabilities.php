<?php
declare(strict_types=1);

namespace JPTC\MaintenanceReporter;

final class Capabilities
{
    public const MANAGE = 'manage_options';

    public static function require(string $capability): void
    {
        if ($capability !== self::MANAGE || !current_user_can(self::MANAGE)) {
            throw new \RuntimeException('Maintenance Reporter access denied.');
        }
    }
}
