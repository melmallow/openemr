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

final class RxNavInteractionService implements RxNavInteractionServiceInterface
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
     * Check pairwise drug interactions for a list of medications.
     *
     * @param list<array{drug: string, rxcui: ?string}> $medications
     * @return array{
     *     queried_drug: null,
     *     medications_checked: list<string>,
     *     medications_skipped: list<string>,
     *     interactions: list<array{severity: string, drug_a: string, drug_b: string, description: string, source: string}>,
     *     error?: string,
     * }
     */
    public function checkInteractions(array $medications): array
    {
        $resolved = [];
        $checked = [];
        $skipped = [];

        foreach ($medications as $med) {
            $drug = $med['drug'];
            $rawCui = $med['rxcui'];
            $rxcui = $rawCui !== null && $rawCui !== '' ? $rawCui : null;

            if ($rxcui === null) {
                $rxcui = $this->resolveRxCui($drug);
            }

            if ($rxcui !== null) {
                $resolved[] = ['drug' => $drug, 'rxcui' => $rxcui];
                $checked[] = $drug;
            } else {
                $skipped[] = $drug;
            }
        }

        if (count($resolved) < 2) {
            return [
                'queried_drug' => null,
                'medications_checked' => $checked,
                'medications_skipped' => $skipped,
                'interactions' => [],
            ];
        }

        $rxcuis = array_map(static fn (array $m): string => $m['rxcui'], $resolved);

        $interactions = $this->fetchInteractionList($rxcuis, $resolved);
        if ($interactions === null) {
            return [
                'queried_drug' => null,
                'medications_checked' => [],
                'medications_skipped' => array_merge($checked, $skipped),
                'interactions' => [],
                'error' => 'rxnav_unavailable',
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
     * @param list<string> $rxcuis
     * @param list<array{drug: string, rxcui: string}> $resolved
     * @return list<array{severity: string, drug_a: string, drug_b: string, description: string, source: string}>|null
     */
    private function fetchInteractionList(array $rxcuis, array $resolved): ?array
    {
        $client = $this->http ?? new Client(['timeout' => self::TIMEOUT_SECONDS]);

        try {
            $response = $client->get(self::BASE_URL . '/interaction/list.json', [
                'query' => ['rxcuis' => implode('+', $rxcuis)],
                'timeout' => self::TIMEOUT_SECONDS,
                'http_errors' => false,
            ]);
        } catch (GuzzleException $e) {
            $this->logger->warning('RxNav interaction lookup failed', [
                'rxcuis' => $rxcuis,
                'exception' => $e,
            ]);
            return null;
        }

        if ($response->getStatusCode() !== 200) {
            return null;
        }

        $decoded = json_decode((string) $response->getBody(), true);
        if (!is_array($decoded)) {
            return null;
        }

        /** @var array<string, mixed> $body */
        $body = $decoded;

        $cuiToName = [];
        foreach ($resolved as $med) {
            $cuiToName[$med['rxcui']] = $med['drug'];
        }

        return $this->parseInteractionResponse($body, $cuiToName);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $cuiToName
     * @return list<array{severity: string, drug_a: string, drug_b: string, description: string, source: string}>
     */
    private function parseInteractionResponse(array $body, array $cuiToName): array
    {
        $interactions = [];
        $groups = $body['fullInteractionTypeGroup'] ?? [];
        if (!is_array($groups)) {
            return [];
        }

        foreach ($groups as $group) {
            if (!is_array($group)) {
                continue;
            }
            $rawSource = $group['sourceName'] ?? 'Unknown';
            $sourceName = is_string($rawSource) ? $rawSource : 'Unknown';
            $types = $group['fullInteractionType'] ?? [];
            if (!is_array($types)) {
                continue;
            }

            foreach ($types as $type) {
                if (!is_array($type)) {
                    continue;
                }
                $pairs = $type['interactionPair'] ?? [];
                if (!is_array($pairs)) {
                    continue;
                }

                foreach ($pairs as $pair) {
                    if (!is_array($pair)) {
                        continue;
                    }
                    $rawSeverity = $pair['severity'] ?? 'unknown';
                    $severity = strtolower(is_string($rawSeverity) ? $rawSeverity : 'unknown');
                    $rawDesc = $pair['description'] ?? '';
                    $description = is_string($rawDesc) ? $rawDesc : '';
                    $concepts = $pair['interactionConcept'] ?? [];
                    if (!is_array($concepts) || count($concepts) < 2) {
                        continue;
                    }

                    $nameA = $this->extractConceptName($concepts[0], $cuiToName);
                    $nameB = $this->extractConceptName($concepts[1], $cuiToName);

                    $normalizedSeverity = match (true) {
                        str_contains($severity, 'high') => 'major',
                        str_contains($severity, 'low') => 'minor',
                        default => 'moderate',
                    };

                    $interactions[] = [
                        'severity' => $normalizedSeverity,
                        'drug_a' => $nameA,
                        'drug_b' => $nameB,
                        'description' => $description,
                        'source' => $sourceName,
                    ];
                }
            }
        }

        return $interactions;
    }

    /**
     * @param mixed $concept
     * @param array<string, string> $cuiToName
     */
    private function extractConceptName(mixed $concept, array $cuiToName): string
    {
        if (!is_array($concept)) {
            return 'Unknown';
        }
        $item = $concept['minConceptItem'] ?? [];
        if (!is_array($item)) {
            return 'Unknown';
        }
        $rawCui = $item['rxcui'] ?? '';
        $cui = is_string($rawCui) ? $rawCui : '';
        if ($cui !== '' && isset($cuiToName[$cui])) {
            return $cuiToName[$cui];
        }
        $rawName = $item['name'] ?? 'Unknown';
        return is_string($rawName) ? $rawName : 'Unknown';
    }
}
