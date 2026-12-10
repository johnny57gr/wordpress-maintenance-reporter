<?php
/**
 * Plugin Name: Maintenance Reporter
 * Description: Core, plugin and theme update observations, manual maintenance records and private monthly reports.
 * Version: 1.0.0-rc.7
 * Requires at least: 7.1
 * Requires PHP: 8.2
 * Text Domain: maintenance-reporter
 */
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/src/Bootstrap.php';
\JPTC\MaintenanceReporter\Bootstrap::register(__FILE__);
