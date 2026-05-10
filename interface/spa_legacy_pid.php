<?php

/**
 * Resolve numeric patient pid from FHIR Patient.uuid for the patient dashboard SPA.
 *
 * Standard REST /api/patient requires ACL that SMART bearer tokens may not satisfy; this
 * endpoint uses the normal PHP session (established via session_bridge.php) instead.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once __DIR__ . '/globals.php';

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Services\PatientService;

header('Content-Type: application/json');

if (!AclMain::aclCheckCore('patients', 'demo')) {
    http_response_code(403);
    echo json_encode(['error' => 'Forbidden']);
    exit;
}

$uuid = $_GET['uuid'] ?? '';
if ($uuid === '' || !UuidRegistry::isValidStringUUID($uuid)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid patient uuid']);
    exit;
}

$pid = (new PatientService())->getPidByUuid(UuidRegistry::uuidToBytes($uuid));
if ($pid === false || $pid === null || $pid === '' || (int) $pid <= 0) {
    http_response_code(404);
    echo json_encode(['error' => 'Patient not found']);
    exit;
}

echo json_encode(['pid' => (string) $pid]);
