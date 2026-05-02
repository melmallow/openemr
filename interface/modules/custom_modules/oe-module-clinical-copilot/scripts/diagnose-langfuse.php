<?php

declare(strict_types=1);

/**
 * LangFuse connectivity diagnostic script.
 *
 * Sends a test trace directly (no shutdown function) and prints
 * exactly what fails. Run from the repo root:
 *
 *   php interface/modules/custom_modules/oe-module-clinical-copilot/scripts/diagnose-langfuse.php
 *
 * Or on Railway:
 *   railway run php interface/modules/custom_modules/oe-module-clinical-copilot/scripts/diagnose-langfuse.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once dirname(__DIR__, 5) . '/vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;

$config = new CopilotConfig();

// ── 1. Check env vars ────────────────────────────────────────────────────────
echo "=== LangFuse Configuration ===\n";
$pub     = $config->getLangFusePublicKey();
$secret  = $config->getLangFuseSecretKey();
$baseUrl = $config->getLangFuseBaseUrl();
$enabled = $config->isLangFuseEnabled();

echo "Public key : " . ($pub !== '' ? substr($pub, 0, 8) . '...' : '(empty — NOT SET)') . "\n";
echo "Secret key : " . ($secret !== '' ? substr($secret, 0, 8) . '...' : '(empty — NOT SET)') . "\n";
echo "Base URL   : {$baseUrl}\n";
echo "Enabled    : " . ($enabled ? 'YES' : 'NO — missing public or secret key') . "\n\n";

if (!$enabled) {
    fwrite(STDERR, "ERROR: LangFuse is not enabled. Set COPILOT_LANGFUSE_PUBLIC_KEY and COPILOT_LANGFUSE_SECRET_KEY.\n");
    exit(1);
}

// ── 2. DNS / reachability check ──────────────────────────────────────────────
echo "=== Network Reachability ===\n";
$host = parse_url($baseUrl, PHP_URL_HOST);
echo "Resolving host: {$host}\n";
$ip = gethostbyname($host);
if ($ip === $host) {
    echo "DNS FAILED — cannot resolve {$host}. Check COPILOT_LANGFUSE_BASE_URL.\n\n";
} else {
    echo "DNS OK — {$host} → {$ip}\n\n";
}

// ── 3. Send a real test trace and report the result ──────────────────────────
echo "=== Sending Test Trace ===\n";

$client  = new Client(['timeout' => 10.0]);
$headers = [
    'Authorization' => 'Basic ' . base64_encode($pub . ':' . $secret),
    'Content-Type'  => 'application/json',
];

$runId = bin2hex(random_bytes(16));
$now   = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');

$payload = [
    'batch' => [[
        'id'        => bin2hex(random_bytes(8)),
        'type'      => 'trace-create',
        'timestamp' => $now,
        'body'      => [
            'id'        => $runId,
            'name'      => 'copilot-diagnostic-test',
            'input'     => ['source' => 'diagnose-langfuse.php'],
            'output'    => ['status' => 'ok'],
            'tags'      => ['diagnostic'],
            'timestamp' => $now,
        ],
    ]],
];

try {
    $response = $client->post($baseUrl . '/api/public/ingestion', [
        'headers' => $headers,
        'json'    => $payload,
    ]);

    $body   = (string) $response->getBody();
    $status = $response->getStatusCode();

    echo "HTTP status : {$status}\n";
    echo "Response    : {$body}\n\n";

    if ($status >= 200 && $status < 300) {
        echo "SUCCESS — trace sent. Look for 'copilot-diagnostic-test' in LangFuse.\n";
        echo "Run ID: {$runId}\n";
    } else {
        echo "UNEXPECTED STATUS — trace may not have been accepted.\n";
    }
} catch (RequestException $e) {
    $response = $e->getResponse();
    echo "HTTP ERROR: " . $e->getMessage() . "\n";
    if ($response !== null) {
        echo "Status : " . $response->getStatusCode() . "\n";
        echo "Body   : " . (string) $response->getBody() . "\n\n";
        if ($response->getStatusCode() === 401) {
            echo "401 Unauthorized — API keys are wrong or belong to a different region.\n";
            echo "Keys from hipaa.cloud.langfuse.com won't work against cloud.langfuse.com and vice versa.\n";
        }
    }
    exit(1);
} catch (\Throwable $e) {
    echo "EXCEPTION: " . get_class($e) . ": " . $e->getMessage() . "\n";
    exit(1);
}
