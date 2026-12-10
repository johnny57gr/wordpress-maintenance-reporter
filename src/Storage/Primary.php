<?php
declare(strict_types=1);
namespace JPTC\MaintenanceReporter\Storage;

/** Runtime factory seam: tests supply only a driver, never production service doubles. */
final class Primary
{
    private static ?\Closure $factory = null;
    public static function factory(?\Closure $factory): void { self::$factory = $factory; }
    public static function open(): Connection { return self::$factory ? (self::$factory)() : new SqlConnection(); }
}
