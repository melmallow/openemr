#!/usr/bin/env bash
# Apply OpenEMR globals + oauth_clients updates so the patient dashboard password grant works.
# Requires docker compose dev stack: docker/development-easy (mysql service, database openemr).

set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
COMPOSE_FILE="$REPO_ROOT/docker/development-easy/docker-compose.yml"

if [[ ! -f "$COMPOSE_FILE" ]]; then
  echo "Expected compose file at $COMPOSE_FILE" >&2
  exit 1
fi

CLIENT_ID="${VITE_OIDC_CLIENT_ID:-b8__rqR4Q7mV4km2ZJc9I-7HoD3JuJ2W-WG7spYtocU}"

SQL=$(cat <<EOF
INSERT INTO globals (gl_name, gl_value)
VALUES ('oauth_password_grant', '3')
ON DUPLICATE KEY UPDATE gl_value = '3';

UPDATE oauth_clients
SET grant_types = TRIM(BOTH '|' FROM CONCAT(TRIM(BOTH '|' FROM IFNULL(grant_types, '')), '|password'))
WHERE client_id = '${CLIENT_ID}'
  AND (grant_types IS NULL OR grant_types NOT LIKE '%password%');

UPDATE oauth_clients
SET scope = TRIM(CONCAT(RTRIM(IFNULL(scope, '')), ' user/Observation.rs'))
WHERE client_id = '${CLIENT_ID}'
  AND (scope IS NULL OR scope NOT LIKE '%user/Observation%');

UPDATE oauth_clients
SET scope = TRIM(CONCAT(RTRIM(IFNULL(scope, '')), ' user/history.rs'))
WHERE client_id = '${CLIENT_ID}'
  AND (scope IS NULL OR scope NOT LIKE '%user/history%');

SELECT gl_name, gl_value FROM globals WHERE gl_name = 'oauth_password_grant';
SELECT client_id, grant_types, scope FROM oauth_clients WHERE client_id = '${CLIENT_ID}';
EOF
)

docker compose -f "$COMPOSE_FILE" exec -T mysql mariadb -uroot -proot openemr -e "$SQL"

echo "Password grant enabled (globals + client grant_types). Patient login needs oauth_password_grant 2 or 3; applied 3."
