<?php
declare(strict_types=1);

if (!defined('WP_UNINSTALL_PLUGIN') || !defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/src/Bootstrap.php';
\JPTC\MaintenanceReporter\Bootstrap::load();
if (!is_multisite()) { \JPTC\MaintenanceReporter\ClientAccess::revokeAll(); }
\JPTC\MaintenanceReporter\Uninstall::run();
