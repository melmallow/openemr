<?php

/**
 * RxNav API client for drug interaction lookups.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Melissa Hargis <melissahargis@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Melissa Hargis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class RxNavInteractionService
{
    private const BASE_URL = 'https://rxnav.nlm.nih.gov/REST';
    private const TIMEOUT_SECONDS = 10;

    public function __construct(
        private readonly ?Client $http = null,
        private readonly CacheServiceInterface $cacheService = new CacheService(),
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Resolve a drug name to an RxNorm CUI.
     *
     * Uses the RxNorm API /rxcui.json endpoint with approximate matching (search=2).
     * Results are cached by normalized drug name.
     */
    public function resolveRxCui(string $drugName): ?string
    {
        $normalized = strtolower(trim($drugName));
        if ($normalized === '') {
            return null;
        }

        $cacheKey = 'rxnav:rxcui:' . $normalized;
        $cached = $this->cacheService->get($cacheKey);
        if (is_string($cached)) {
            return $cached;
        }

        $client = $this->http ?? new Client(['timeout' => self::TIMEOUT_SECONDS]);

        try {
            $response = $client->get(self::BASE_URL . '/rxcui.json', [
                'query' => ['name' => $drugName, 'search' => 2],
                'timeout' => self::TIMEOUT_SECONDS,
                'http_errors' => false,
            ]);
        } catch (GuzzleException $e) {
            $this->logger->warning('RxNav CUI lookup failed', [
                'drug' => $drugName,
                'exception' => $e,
            ]);
            return null;
        }

        if ($response->getStatusCode() !== 200) {
            return null;
        }

        $body = json_decode((string) $response->getBody(), true);
        if (!is_array($body)) {
            return null;
        }

        $rxnormIds = $body['idGroup']['rxnormId'] ?? null;
        if (!is_array($rxnormIds) || $rxnormIds === []) {
            return null;
        }

        $cui = (string) $rxnormIds[0];
        $this->cacheService->set($cacheKey, $cui);

        return $cui;
    }
}
