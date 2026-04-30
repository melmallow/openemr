<?php

/**
 * Generates proper OpenEMR UUIDs for seed data rows.
 *
 * OpenEMR uses Ramsey UUID v4 with TimestampFirstComb codec. MySQL's UUID()
 * produces v1 UUIDs with an incompatible byte layout. This script uses
 * UuidRegistry::createMissingUuidsForTables() to generate and register
 * correct UUIDs for all seed data rows.
 *
 * Usage (from docker/development-easy/):
 *   docker compose exec openemr php \
 *     /var/www/localhost/htdocs/openemr/interface/modules/custom_modules/\
 *     oe-module-clinical-copilot/sql/seed-uuids.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// Bootstrap OpenEMR
$_GET['site'] = 'default';
$ignoreAuth = true;
require_once __DIR__ . '/../../../../globals.php';

use OpenEMR\Common\Uuid\UuidRegistry;

echo "Populating UUIDs for seed data tables...\n";

$tables = [
    'patient_data',
    'form_encounter',
    'lists',
    'prescriptions',
    'form_vitals',
    'immunizations',
    'procedure_order',
    'procedure_report',
    'procedure_result',
];

UuidRegistry::createMissingUuidsForTables($tables);

echo "Done. All seed rows now have valid UUIDs registered in uuid_registry.\n";
