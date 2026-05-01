#!/bin/sh
# Ensures the Clinical Co-Pilot module is registered and active in the modules
# table before Apache starts. Runs on every container boot so redeploys never
# require manual module enablement.
#
# Uses the MYSQL_ROOT_PASS env var and connects as root so it works regardless
# of whether the openemr user has been created yet.

set -e

MYSQL_HOST="${MYSQL_HOST:-mysql}"
DB_USER="${MYSQL_ROOT_USER:-root}"
DB_PASS="${MYSQL_ROOT_PASS:-root}"
DB_NAME="${MYSQL_DATABASE:-openemr}"

# Wait for MySQL to be reachable and the modules table to exist
echo "enable-copilot-module: connecting as ${DB_USER}@${MYSQL_HOST}/${DB_NAME}"
RETRIES=0
until mysql -h "${MYSQL_HOST}" -u "${DB_USER}" -p"${DB_PASS}" "${DB_NAME}" -e "SELECT 1 FROM modules LIMIT 1" >/dev/null 2>&1; do
    RETRIES=$((RETRIES + 1))
    if [ "$RETRIES" -ge 90 ]; then
        echo "enable-copilot-module: gave up after 90 retries"
        exit 0  # Don't block the container
    fi
    if [ "$((RETRIES % 10))" -eq 0 ]; then
        echo "enable-copilot-module: waiting for MySQL (attempt ${RETRIES})..."
    fi
    sleep 2
done

echo "enable-copilot-module: ensuring copilot tables exist..."
mysql -h "${MYSQL_HOST}" -u "${DB_USER}" -p"${DB_PASS}" "${DB_NAME}" \
    < /var/www/localhost/htdocs/openemr/interface/modules/custom_modules/oe-module-clinical-copilot/sql/install.sql

echo "enable-copilot-module: ensuring Clinical Co-Pilot module is active..."

mysql -h "${MYSQL_HOST}" -u "${DB_USER}" -p"${DB_PASS}" "${DB_NAME}" <<'SQL'
-- Insert only if no row exists for this module directory
INSERT INTO modules
    (mod_name, mod_directory, mod_active, mod_ui_active, type, sql_run, sql_version, date)
SELECT 'oe-module-clinical-copilot', 'oe-module-clinical-copilot', 1, 0, 0, 1, '0.1.0', NOW()
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM modules WHERE mod_directory = 'oe-module-clinical-copilot'
);

-- Ensure it's active (idempotent for subsequent boots)
UPDATE modules
SET mod_active = 1, sql_run = 1, sql_version = '0.1.0'
WHERE mod_directory = 'oe-module-clinical-copilot';
SQL

echo "enable-copilot-module: done."
