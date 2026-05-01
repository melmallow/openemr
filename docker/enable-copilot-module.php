<?php

/**
 * Ensures the Clinical Co-Pilot module is registered, active, and its tables
 * exist. Runs on every container boot via the Dockerfile CMD so redeploys
 * never require manual module enablement.
 *
 * Uses the OpenEMR bootstrap so it inherits the same DB connection the app uses.
 */

// Wait for sqlconf.php to be written by openemr.sh (first-boot scenario)
$sqlconf = '/var/www/localhost/htdocs/openemr/sites/default/sqlconf.php';
$maxWait = 300; // seconds
$waited  = 0;
while (!file_exists($sqlconf) && $waited < $maxWait) {
    sleep(2);
    $waited += 2;
}
if (!file_exists($sqlconf)) {
    fwrite(STDERR, "enable-copilot-module: sqlconf.php not found after {$maxWait}s, giving up.\n");
    exit(0); // don't block the container
}

// Bootstrap OpenEMR
$_GET['site'] = 'default';
$ignoreAuth   = true;
require_once '/var/www/localhost/htdocs/openemr/interface/globals.php';

// Wait for the modules table to exist (setup may still be running)
$waited = 0;
while ($waited < $maxWait) {
    try {
        sqlQuery("SELECT 1 FROM modules LIMIT 1");
        break;
    } catch (\Throwable $e) {
        sleep(2);
        $waited += 2;
    }
}

echo "enable-copilot-module: ensuring copilot tables exist...\n";

$installSql = file_get_contents(
    '/var/www/localhost/htdocs/openemr/interface/modules/custom_modules/oe-module-clinical-copilot/sql/install.sql'
);
foreach (array_filter(explode(';', $installSql)) as $stmt) {
    $stmt = trim($stmt);
    if ($stmt !== '') {
        sqlStatement($stmt);
    }
}

echo "enable-copilot-module: ensuring module is active...\n";

$row = sqlQuery(
    "SELECT mod_id FROM modules WHERE mod_directory = ?",
    ['oe-module-clinical-copilot']
);

if (empty($row)) {
    sqlStatement(
        "INSERT INTO modules
            (mod_name, mod_directory, mod_parent, mod_type, mod_active,
             mod_ui_name, mod_relative_link, mod_ui_order, mod_ui_active,
             mod_description, mod_nick_name, mod_enc_menu,
             directory, date, sql_run, type, sql_version, acl_version)
         VALUES
            ('oe-module-clinical-copilot', 'oe-module-clinical-copilot', '', '', 1,
             'Clinical Co-Pilot', 'oe-module-clinical-copilot/index.php', 0, 0,
             'AI clinical context retrieval with verification', '', 'no',
             '', NOW(), 1, 0, '0.1.0', '')"
    );
} else {
    sqlStatement(
        "UPDATE modules SET mod_active = 1, sql_run = 1, sql_version = '0.1.0'
         WHERE mod_directory = 'oe-module-clinical-copilot'"
    );
}

echo "enable-copilot-module: done.\n";
