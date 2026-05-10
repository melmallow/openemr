<?php

/**
 * Session bridge for the patient dashboard SPA.
 *
 * Accepts an OAuth2 Bearer token, validates it, and establishes a PHP session
 * so that legacy PHP pages can be loaded in iframes from the SPA.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// Bypass normal auth — we validate the Bearer token ourselves.
$ignoreAuth = true;
$sessionAllowWrite = true;
require_once __DIR__ . '/globals.php';

use League\OAuth2\Server\CryptKey;
use League\OAuth2\Server\Exception\UniqueTokenIdentifierConstraintViolationException;
use OpenEMR\Common\Auth\AuthUtils;
use OpenEMR\Common\Auth\OAuth2KeyConfig;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ScopeEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\AccessTokenRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\ClientRepository;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionTracker;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\FHIR\Config\ServerConfig;
use OpenEMR\Services\TrustedUserService;

$session = SessionWrapperFactory::getInstance()->getActiveSession();

/** Resolve the current patient from the PHP session, returning pid and FHIR UUID if available. */
$resolveSessionPatient = static function (): array
{
    $session = SessionWrapperFactory::getInstance()->getActiveSession();
    $pid = $session->get('pid');

    if (!is_numeric($pid)) {
        return [];
    }

    $pidInt = (int) $pid;
    if ($pidInt <= 0) {
        return [];
    }

    $row = QueryUtils::querySingleRow(
        "SELECT uuid FROM patient_data WHERE pid = ?",
        [$pidInt]
    );

    $result = ['pid' => (string) $pidInt];

    if (is_array($row) && isset($row['uuid']) && is_string($row['uuid']) && $row['uuid'] !== '') {
        $result['patient_uuid'] = \OpenEMR\Common\Uuid\UuidRegistry::uuidToString($row['uuid']);
    }

    return $result;
};

// Optional browser shortcut: already have a PHP session and only need a redirect (no token in body).
$redirect = filter_input(INPUT_GET, 'redirect', FILTER_DEFAULT) ?? '';
if (is_string($redirect) && $session->get('authUser') && $redirect !== '' && str_starts_with($redirect, '/interface/')) {
    header('Location: ' . $redirect);
    exit;
}

// Extract Bearer token from Authorization header or query parameter.
$authHeader = filter_input(INPUT_SERVER, 'HTTP_AUTHORIZATION')
    ?? filter_input(INPUT_SERVER, 'REDIRECT_HTTP_AUTHORIZATION')
    ?? (function_exists('apache_request_headers') ? (apache_request_headers()['Authorization'] ?? '') : '');
if (is_string($authHeader) && str_starts_with($authHeader, 'Bearer ')) {
    $token = substr($authHeader, 7);
} else {
    $postToken = filter_input(INPUT_POST, 'token');
    $getToken = filter_input(INPUT_GET, 'token');
    if (is_string($postToken) && $postToken !== '') {
        $token = $postToken;
    } elseif (is_string($getToken) && $getToken !== '') {
        $token = $getToken;
    }
}

if (!isset($token)) {
    // In embedded mode (same-origin iframe), the SPA may call without a Bearer token
    // to obtain a SMART launch token for seamless OIDC auth via the existing PHP session.
    $authUser = $session->get('authUser');
    if (is_string($authUser) && $authUser !== '') {
        // User has a valid PHP session — generate a SMART launch token so the SPA
        // can pass it to the OAuth authorize endpoint and skip the login form.
        $setPid = filter_input(INPUT_GET, 'set_pid', FILTER_DEFAULT)
            ?? filter_input(INPUT_POST, 'set_pid', FILTER_DEFAULT);
        if (is_string($setPid) && $setPid !== '') {
            require_once __DIR__ . '/../library/pid.inc.php';
            setpid($setPid);
        }

        $patientInfo = $resolveSessionPatient();

        // Direct token minting — the SPA gets an OAuth access token from the
        // existing PHP session without an OIDC browser redirect.
        $grantType = filter_input(INPUT_GET, 'grant', FILTER_DEFAULT)
            ?? filter_input(INPUT_POST, 'grant', FILTER_DEFAULT);
        if ($grantType === 'session_token') {
            $clientId = filter_input(INPUT_POST, 'client_id', FILTER_DEFAULT)
                ?? filter_input(INPUT_GET, 'client_id', FILTER_DEFAULT)
                ?? '';
            if (!is_string($clientId)) {
                $clientId = '';
            }
            if ($clientId === '') {
                http_response_code(400);
                echo json_encode(['error' => 'client_id is required for session_token grant']);
                exit;
            }

            $authUserID = $session->get('authUserID');
            if (!is_numeric($authUserID)) {
                http_response_code(401);
                echo json_encode(['error' => 'Invalid session — no authUserID']);
                exit;
            }

            $userRow = QueryUtils::querySingleRow(
                "SELECT uuid FROM users WHERE id = ?",
                [(int) $authUserID]
            );
            if (!is_array($userRow) || !isset($userRow['uuid']) || $userRow['uuid'] === '') {
                http_response_code(401);
                echo json_encode(['error' => 'User not found']);
                exit;
            }
            $userUuid = \OpenEMR\Common\Uuid\UuidRegistry::uuidToString($userRow['uuid']);

            $clientRepository = new ClientRepository();
            $client = $clientRepository->getClientEntity($clientId);
            if ($client === false || !$client->isEnabled()) {
                http_response_code(400);
                echo json_encode(['error' => 'OAuth client not found or disabled']);
                exit;
            }

            /** @var list<string> $scopeIdentifiers */
            $scopeIdentifiers = $client->getScopes();
            $scopes = array_map(ScopeEntity::createFromString(...), $scopeIdentifiers);

            $oeSiteDir = OEGlobalsBag::getInstance()->getString('OE_SITE_DIR');
            $oauth2KeyConfig = new OAuth2KeyConfig($oeSiteDir);
            $oauth2KeyConfig->configKeyPairs();
            $keyPath = $oauth2KeyConfig->getPrivateKeyLocation();
            $passPhrase = $oauth2KeyConfig->getPassPhrase();
            if (!is_string($keyPath)) {
                http_response_code(500);
                echo json_encode(['error' => 'OAuth2 private key not configured']);
                exit;
            }
            $privateKey = new CryptKey(
                $keyPath,
                is_string($passPhrase) ? $passPhrase : null
            );

            $serverConfig = new ServerConfig();
            $accessTokenRepo = new AccessTokenRepository($serverConfig, $session);

            $patientUuidVal = $patientInfo['patient_uuid'] ?? null;
            if ($patientUuidVal !== null) {
                $accessTokenRepo->setContextForNewTokens(['patient' => $patientUuidVal]);
            }

            $accessToken = $accessTokenRepo->getNewToken($client, $scopes);
            $accessToken->setExpiryDateTime(
                (new \DateTimeImmutable())->add(new \DateInterval('PT1H'))
            );
            $accessToken->setPrivateKey($privateKey);
            $accessToken->setUserIdentifier($userUuid);

            $maxAttempts = 5;
            while ($maxAttempts-- > 0) {
                $accessToken->setIdentifier(bin2hex(random_bytes(40)));
                try {
                    $accessTokenRepo->persistNewAccessToken($accessToken);
                    break;
                } catch (UniqueTokenIdentifierConstraintViolationException $e) {
                    if ($maxAttempts === 0) {
                        throw $e;
                    }
                }
            }

            $scopeStrings = [];
            foreach ($scopes as $s) {
                $id = $s->getIdentifier();
                if (is_string($id)) {
                    $scopeStrings[] = $id;
                }
            }
            $trustedUserService = new TrustedUserService();
            $trustedUserService->saveTrustedUser(
                $clientId,
                $userUuid,
                $scopeStrings,
                1,
                '',
                json_encode(['grant' => 'session_token', 'authUser' => $authUser, 'time' => time()]),
                'session_token'
            );

            $csrfPrivateKey = $session->get('csrf_private_key', null);
            if ($csrfPrivateKey === null || $csrfPrivateKey === '') {
                CsrfUtils::setupCsrfKey($session);
            }

            header('Content-Type: application/json');
            echo json_encode(array_merge(
                [
                    'status' => 'ok',
                    'access_token' => (string) $accessToken,
                    'token_type' => 'Bearer',
                    'expires_at' => $accessToken->getExpiryDateTime()->getTimestamp(),
                    'scope' => implode(' ', $scopeStrings),
                    'user_uuid' => $userUuid,
                    'api_csrf_token' => CsrfUtils::collectCsrfToken($session, 'api'),
                ],
                $patientInfo
            ));
            exit;
        }

        $patientUuid = $patientInfo['patient_uuid'] ?? null;

        $launchToken = new \OpenEMR\FHIR\SMART\SMARTLaunchToken($patientUuid);
        $launchToken->setIntent(\OpenEMR\FHIR\SMART\SMARTLaunchToken::INTENT_MAIN_TAB);
        $serialized = $launchToken->serialize();

        header('Content-Type: application/json');
        echo json_encode(array_merge(
            [
                'status' => 'launch',
                'launch' => $serialized,
                'api_csrf_token' => CsrfUtils::collectCsrfToken($session, 'api'),
            ],
            $patientInfo
        ));
        exit;
    }

    http_response_code(401);
    echo json_encode(['error' => 'Missing Bearer token']);
    exit;
}

// Decode and verify the JWT using the server's public key.
$oeSiteDir = OEGlobalsBag::getInstance()->getString('OE_SITE_DIR');
$publicKeyPath = $oeSiteDir . '/documents/certificates/oapublic.key';
if (!file_exists($publicKeyPath)) {
    http_response_code(500);
    echo json_encode(['error' => 'Public key not found']);
    exit;
}
$publicKeyContents = file_get_contents($publicKeyPath);
if ($publicKeyContents === false) {
    http_response_code(500);
    echo json_encode(['error' => 'Unable to read public key']);
    exit;
}

assert(is_string($token));
$parts = explode('.', $token);
if (count($parts) !== 3) {
    http_response_code(401);
    echo json_encode(['error' => 'Invalid token format']);
    exit;
}

$header = json_decode(base64_decode(strtr($parts[0], '-_', '+/')), true);
$payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);

if (!is_array($header) || !is_array($payload)) {
    http_response_code(401);
    echo json_encode(['error' => 'Invalid token encoding']);
    exit;
}
/** @var array<string, mixed> $payload */

// Verify signature.
$dataToVerify = $parts[0] . '.' . $parts[1];
$signature = base64_decode(strtr($parts[2], '-_', '+/'));
$pubKeyResource = openssl_pkey_get_public($publicKeyContents);
if ($pubKeyResource === false || openssl_verify($dataToVerify, $signature, $pubKeyResource, OPENSSL_ALGO_SHA256) !== 1) {
    http_response_code(401);
    echo json_encode(['error' => 'Invalid token signature']);
    exit;
}

// Check expiration.
if (isset($payload['exp']) && $payload['exp'] < time()) {
    http_response_code(401);
    echo json_encode(['error' => 'Token expired']);
    exit;
}

// Look up user by UUID (the 'sub' claim).
$userUuid = $payload['sub'] ?? '';
if ($userUuid === '') {
    http_response_code(401);
    echo json_encode(['error' => 'No subject in token']);
    exit;
}

$userRow = QueryUtils::querySingleRow(
    "SELECT u.id, u.username, u.authorized, u.see_auth, us.password "
    . "FROM users u "
    . "JOIN users_secure us ON us.id = u.id "
    . "WHERE u.uuid = ?",
    [\OpenEMR\Common\Uuid\UuidRegistry::uuidToBytes($userUuid)]
);

if ($userRow === false || $userRow === [] || ($userRow['id'] ?? null) === null) {
    http_response_code(401);
    echo json_encode(['error' => 'User not found']);
    exit;
}

// Determine the user's ACL group.
$groupRow = QueryUtils::querySingleRow(
    "SELECT garo.name FROM gacl_aro AS ga "
    . "JOIN gacl_groups_aro_map AS gam ON gam.aro_id = ga.id "
    . "JOIN gacl_aro_groups AS garo ON garo.id = gam.group_id "
    . "WHERE ga.value = ? ORDER BY garo.id LIMIT 1",
    [$userRow['username']]
);
$authGroup = is_array($groupRow) ? ($groupRow['name'] ?? 'Default') : 'Default';

// If the SPA passes set_pid, update the session's active patient (mirrors demographics.php).
$setPid = filter_input(INPUT_GET, 'set_pid', FILTER_DEFAULT)
    ?? filter_input(INPUT_POST, 'set_pid', FILTER_DEFAULT);
if (is_string($setPid) && $setPid !== '') {
    require_once __DIR__ . '/../library/pid.inc.php';
    setpid($setPid);
}

// SPA may call the bridge again while the iframe session cookie is already valid — do not fail.
$sessionAuthUserID = $session->get('authUserID');
$rowId = $userRow['id'];
$sessionAuthUserIDStr = is_scalar($sessionAuthUserID) ? (string) $sessionAuthUserID : '';
$rowIdStr = is_scalar($rowId) ? (string) $rowId : '';
if ($session->get('authUser') === $userRow['username']
    && $sessionAuthUserIDStr === $rowIdStr) {
    // Legacy pages (e.g. restoreSession.php in add_edit_issue.php) may emit CSRF tokens during HTML generation.
    $csrfPrivateKey = $session->get('csrf_private_key', null);
    if ($csrfPrivateKey === null || $csrfPrivateKey === '') {
        CsrfUtils::setupCsrfKey($session);
    }
    header('Content-Type: application/json');
    echo json_encode(array_merge(
        ['status' => 'ok', 'api_csrf_token' => CsrfUtils::collectCsrfToken($session, 'api')],
        $resolveSessionPatient()
    ));
    exit;
}

// Establish the PHP session.
AuthUtils::setUserSessionVariables(
    $userRow['username'],
    $userRow['password'],
    $userRow,
    $authGroup
);

// Same as normal login: legacy scripts call CsrfUtils::collectCsrfToken() while rendering HTML.
$csrfPrivateKey = $session->get('csrf_private_key', null);
if ($csrfPrivateKey === null || $csrfPrivateKey === '') {
    CsrfUtils::setupCsrfKey($session);
}

// Initialize session tracker for timeout management.
SessionTracker::setupSessionDatabaseTracker();

// Return success with the session cookie (already set by PHP).
header('Content-Type: application/json');
echo json_encode(array_merge(
    ['status' => 'ok', 'api_csrf_token' => CsrfUtils::collectCsrfToken($session, 'api')],
    $resolveSessionPatient()
));
