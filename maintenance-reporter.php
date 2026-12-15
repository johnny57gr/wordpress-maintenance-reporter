<?php
/**
 * Plugin Name: Maintenance Reporter
 * Description: Core, plugin and theme update observations, manual maintenance records and private monthly reports.
 * Version: 1.0.0-rc.8.1
 * Plugin URI: https://github.com/johnny57gr/wordpress-maintenance-reporter
 * Update URI: https://github.com/johnny57gr/wordpress-maintenance-reporter
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * Requires at least: 7.1
 * Tested up to: 7.1.5
 * Requires PHP: 8.2
 * Text Domain: maintenance-reporter
 */
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/src/Bootstrap.php';
\JPTC\MaintenanceReporter\Bootstrap::register(__FILE__);
add_action('plugins_loaded', static function (): void {
    require_once __DIR__ . '/src/GitHubUpdates.php';
    \JPTC\MaintenanceReporter\GitHubUpdates::register(__FILE__);
});
