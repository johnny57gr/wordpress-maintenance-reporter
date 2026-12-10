<?php

declare(strict_types=1);

namespace JPTC\MaintenanceReporter\Vendor\ZipStream\Exception;

use JPTC\MaintenanceReporter\Vendor\ZipStream\Exception;

/**
 * This Exception gets invoked if a strict simulation is executed and the file
 * information can't be determined without reading the entire file.
 */
class SimulationFileUnknownException extends Exception
{
    public function __construct()
    {
        parent::__construct('The details of the strict simulation file could not be determined without reading the entire file.');
    }
}
