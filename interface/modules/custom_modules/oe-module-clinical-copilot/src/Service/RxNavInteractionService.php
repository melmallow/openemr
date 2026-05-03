<?php

/**
 * Drug interaction service using RxNav for CUI resolution and openFDA for label text.
 *
 * The NIH RxNav Drug Interaction API was retired on January 2, 2024.
 * This service now uses the openFDA Drug Label API to retrieve FDA-approved
 * drug interaction text from prescription drug labels.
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

final class RxNavInteractionService implements RxNavInteractionServiceInterface
{
    private const RXNAV_BASE_URL = 'https://rxnav.nlm.nih.gov/REST';
    private const OPENFDA_BASE_URL = 'https://api.fda.gov/drug/label.json';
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
            $response = $client->get(self::RXNAV_BASE_URL . '/rxcui.json', [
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

        $idGroup = $body['idGroup'] ?? null;
        if (!is_array($idGroup)) {
            return null;
        }
        $rxnormIds = $idGroup['rxnormId'] ?? null;
        if (!is_array($rxnormIds) || $rxnormIds === []) {
            return null;
        }

        $firstId = $rxnormIds[0];
        $cui = is_string($firstId) || is_int($firstId) ? (string) $firstId : null;
        if ($cui === null || $cui === '') {
            return null;
        }
        $this->cacheService->set($cacheKey, $cui);

        return $cui;
    }

    /**
     * Retrieve FDA drug interaction label text for a list of medications.
     *
     * Queries the openFDA Drug Label API for each medication's interaction
     * text from its FDA-approved label. The returned text is free-form
     * narrative intended for LLM interpretation.
     *
     * @param list<array{drug: string, rxcui: ?string}> $medications
     * @return array{
     *     queried_drug: null,
     *     medications_checked: list<string>,
     *     medications_skipped: list<string>,
     *     interactions: list<array{drug: string, interaction_text: string, source: string}>,
     *     error?: string,
     * }
     */
    public function checkInteractions(array $medications): array
    {
        $checked = [];
        $skipped = [];
        $interactions = [];
        $apiAvailable = true;

        foreach ($medications as $med) {
            $drug = $med['drug'];

            $result = $this->fetchFdaInteractionText($drug);
            if ($result === false) {
                $apiAvailable = false;
                break;
            }

            if ($result !== null) {
                $checked[] = $drug;
                $interactions[] = [
                    'drug' => $drug,
                    'interaction_text' => $result,
                    'source' => 'FDA Drug Label',
                ];
            } else {
                $skipped[] = $drug;
            }
        }

        if (!$apiAvailable) {
            $allDrugs = array_map(static fn (array $m): string => $m['drug'], $medications);
            return [
                'queried_drug' => null,
                'medications_checked' => [],
                'medications_skipped' => $allDrugs,
                'interactions' => [],
                'error' => 'openfda_unavailable',
            ];
        }

        return [
            'queried_drug' => null,
            'medications_checked' => $checked,
            'medications_skipped' => $skipped,
            'interactions' => $interactions,
        ];
    }

    /**
     * Fetch drug interaction text from the openFDA Drug Label API.
     *
     * @return string|null|false Text if found, null if no label, false on API error
     */
    private function fetchFdaInteractionText(string $drugName): string|null|false
    {
        $normalized = strtolower(trim($drugName));
        if ($normalized === '') {
            return null;
        }

        $cacheKey = 'openfda:interactions:' . $normalized;
        $cached = $this->cacheService->get($cacheKey);
        if (is_string($cached)) {
            return $cached;
        }

        $client = $this->http ?? new Client(['timeout' => self::TIMEOUT_SECONDS]);

        $genericName = self::extractGenericName($drugName);
        $searchQuery = 'openfda.generic_name:"' . $genericName . '" AND _exists_:drug_interactions';

        try {
            $response = $client->get(self::OPENFDA_BASE_URL, [
                'query' => ['search' => $searchQuery, 'limit' => 1],
                'timeout' => self::TIMEOUT_SECONDS,
                'http_errors' => false,
            ]);
        } catch (GuzzleException $e) {
            $this->logger->warning('openFDA label lookup failed', [
                'drug' => $drugName,
                'exception' => $e,
            ]);
            return false;
        }

        $status = $response->getStatusCode();

        if ($status === 404) {
            return null;
        }

        if ($status !== 200) {
            return false;
        }

        $body = json_decode((string) $response->getBody(), true);
        if (!is_array($body)) {
            return null;
        }

        $results = $body['results'] ?? [];
        if (!is_array($results) || $results === []) {
            return null;
        }

        $first = $results[0];
        if (!is_array($first)) {
            return null;
        }

        $interactionField = $first['drug_interactions'] ?? [];
        if (!is_array($interactionField) || $interactionField === []) {
            return null;
        }

        $texts = [];
        foreach ($interactionField as $segment) {
            if (is_string($segment) && $segment !== '') {
                $texts[] = $segment;
            }
        }

        if ($texts === []) {
            return null;
        }

        $text = implode("\n", $texts);
        $this->cacheService->set($cacheKey, $text);

        return $text;
    }

    /**
     * Strip dosage, strength, and form suffixes to extract the generic drug name.
     *
     * openFDA's generic_name field contains only the base name (e.g. "AMLODIPINE"),
     * but medication records often include strength and form (e.g. "Amlodipine 10mg tablet").
     */
    private static function extractGenericName(string $drugName): string
    {
        $name = trim($drugName);
        // Remove everything from the first numeric strength onward (e.g. "10mg tablet")
        $name = preg_replace('/\s+\d+(\.\d+)?\s*(mg|mcg|g|ml|%|units?|meq)\b.*/i', '', $name) ?? $name;
        // Remove trailing dosage form words if no strength was present
        $name = preg_replace('/\s+(?:tablet|tab|capsule|cap|solution|soln|injection|inj|cream|ointment|patch|inhaler|suspension|susp|syrup|gel|spray|drops|powder)s?\s*$/i', '', $name) ?? $name;

        return trim($name);
    }
}
