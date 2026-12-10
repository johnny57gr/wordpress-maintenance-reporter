<?php
declare(strict_types=1);
namespace JPTC\MaintenanceReporter;

/** Versioned manifest and migration live together in SchemaDefinition. */
final class Schema extends SchemaDefinition
{
    public const VERSION = 2;
    public const OPTION = 'maintenance_reporter_schema_version';
    public const PLUGIN_OPTION = 'maintenance_reporter_version';
}
