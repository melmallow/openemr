# Drug Interaction Tool Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add a `check_drug_interactions` tool that checks pairwise drug-drug interactions for all active medications using the NIH RxNav API.

**Architecture:** New `DrugInteractionTool` (implements `ClinicalToolInterface`) delegates to `RxNavInteractionService` for API calls. Fits the existing tool pattern — registered in `ToolExecutor`, pre-fetched by `PatientDataPrefetcher`, formatted by `PatientDataFormatter`. ACL and verification rule scaffolding already exist.

**Tech Stack:** PHP 8.2+, Guzzle HTTP (already a dependency), NIH RxNav REST API, PHPUnit 11

**Spec:** `docs/superpowers/specs/2026-05-02-drug-interaction-tool-design.md`

**Test command:** `composer copilot:test`

---

## File Structure

| Action | Path | Purpose |
|--------|------|---------|
| Create | `src/Service/RxNavInteractionService.php` | RxNav API client — CUI resolution + interaction lookup |
| Create | `src/Tool/DrugInteractionTool.php` | `ClinicalToolInterface` implementation, thin orchestrator |
| Create | `tests/unit/RxNavInteractionServiceTest.php` | Unit tests for RxNav service with mocked HTTP |
| Create | `tests/unit/DrugInteractionToolTest.php` | Unit tests for tool with mocked dependencies |
| Modify | `src/Service/ToolExecutor.php` | Register `DrugInteractionTool` |
| Modify | `src/Service/PatientDataPrefetcher.php` | Add to `ALL_TOOLS` |
| Modify | `src/Service/PatientDataFormatter.php` | Add to `SECTION_MAP` |
| Modify | `tests/unit/PatientDataPrefetcherTest.php` | Update tool count assertions (9 → 10) |
| Modify | `tests/unit/PatientDataFormatterTest.php` | Add `drug_interactions` to section name data provider |

All paths are relative to `interface/modules/custom_modules/oe-module-clinical-copilot/`.

---

### Task 1: Create `RxNavInteractionService` with CUI resolution

**Files:**
- Create: `interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/RxNavInteractionServiceTest.php`
- Create: `interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/RxNavInteractionService.php`

- [ ] **Step 1: Write failing test for `resolveRxCui` — successful lookup**

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use OpenEMR\Modules\ClinicalCopilot\Service\CacheServiceInterface;
use OpenEMR\Modules\ClinicalCopilot\Service\RxNavInteractionService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class RxNavInteractionServiceTest extends TestCase
{
    private CacheServiceInterface&MockObject $cache;

    protected function setUp(): void
    {
        $this->cache = $this->createMock(CacheServiceInterface::class);
        $this->cache->method('get')->willReturn(null);
    }

    public function testResolveRxCuiReturnsIdForKnownDrug(): void
    {
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'idGroup' => [
                    'name' => 'loratadine',
                    'rxnormId' => ['7078'],
                ],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);

        $service = new RxNavInteractionService($client, $this->cache);
        $cui = $service->resolveRxCui('Loratadine');

        $this->assertSame('7078', $cui);
    }

    public function testResolveRxCuiReturnsNullForUnknownDrug(): void
    {
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'idGroup' => [
                    'name' => 'notarealdrug',
                ],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);

        $service = new RxNavInteractionService($client, $this->cache);
        $cui = $service->resolveRxCui('notarealdrug');

        $this->assertNull($cui);
    }

    public function testResolveRxCuiReturnsCachedValue(): void
    {
        $cache = $this->createMock(CacheServiceInterface::class);
        $cache->method('get')
            ->with('rxnav:rxcui:loratadine')
            ->willReturn('7078');

        // No HTTP calls should be made — use a mock that would fail
        $mock = new MockHandler([]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);

        $service = new RxNavInteractionService($client, $cache);
        $cui = $service->resolveRxCui('Loratadine');

        $this->assertSame('7078', $cui);
    }

    public function testResolveRxCuiReturnsNullOnHttpError(): void
    {
        $mock = new MockHandler([
            new Response(500, [], 'Internal Server Error'),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);

        $service = new RxNavInteractionService($client, $this->cache);
        $cui = $service->resolveRxCui('Loratadine');

        $this->assertNull($cui);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `composer copilot:test -- --filter RxNavInteractionServiceTest`
Expected: FAIL — class `RxNavInteractionService` not found

- [ ] **Step 3: Write `RxNavInteractionService` with `resolveRxCui`**

```php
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
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `composer copilot:test -- --filter RxNavInteractionServiceTest`
Expected: 4 tests PASS

- [ ] **Step 5: Commit**

```bash
git add interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/RxNavInteractionService.php interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/RxNavInteractionServiceTest.php
git commit -m "feat(copilot): add RxNavInteractionService with CUI resolution" --trailer "Assisted-by: Claude Code"
```

---

### Task 2: Add interaction list lookup to `RxNavInteractionService`

**Files:**
- Modify: `interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/RxNavInteractionServiceTest.php`
- Modify: `interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/RxNavInteractionService.php`

- [ ] **Step 1: Write failing tests for `checkInteractions`**

Append to `RxNavInteractionServiceTest.php`:

```php
    public function testCheckInteractionsReturnsParsedResults(): void
    {
        // First call: interaction list endpoint
        $interactionResponse = [
            'fullInteractionTypeGroup' => [
                [
                    'fullInteractionType' => [
                        [
                            'interactionPair' => [
                                [
                                    'severity' => 'high',
                                    'interactionConcept' => [
                                        ['minConceptItem' => ['name' => 'Loratadine', 'rxcui' => '7078']],
                                        ['minConceptItem' => ['name' => 'Ketoconazole', 'rxcui' => '6135']],
                                    ],
                                    'description' => 'Ketoconazole may increase loratadine levels.',
                                ],
                            ],
                            'fullInteractionTypeGroup' => [],
                            'comment' => '',
                        ],
                    ],
                    'sourceName' => 'DrugBank',
                ],
            ],
        ];

        $mock = new MockHandler([
            new Response(200, [], json_encode($interactionResponse, JSON_THROW_ON_ERROR)),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);

        $service = new RxNavInteractionService($client, $this->cache);
        $medications = [
            ['drug' => 'Loratadine', 'rxcui' => '7078'],
            ['drug' => 'Ketoconazole', 'rxcui' => '6135'],
        ];

        $result = $service->checkInteractions($medications);

        $this->assertSame(['Loratadine', 'Ketoconazole'], $result['medications_checked']);
        $this->assertSame([], $result['medications_skipped']);
        $this->assertCount(1, $result['interactions']);
        $this->assertSame('Loratadine', $result['interactions'][0]['drug_a']);
        $this->assertSame('Ketoconazole', $result['interactions'][0]['drug_b']);
        $this->assertSame('DrugBank', $result['interactions'][0]['source']);
    }

    public function testCheckInteractionsReturnsEmptyWhenNoInteractions(): void
    {
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'fullInteractionTypeGroup' => [],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);

        $service = new RxNavInteractionService($client, $this->cache);
        $medications = [
            ['drug' => 'Loratadine', 'rxcui' => '7078'],
            ['drug' => 'Acetaminophen', 'rxcui' => '161'],
        ];

        $result = $service->checkInteractions($medications);

        $this->assertSame([], $result['interactions']);
        $this->assertSame(['Loratadine', 'Acetaminophen'], $result['medications_checked']);
    }

    public function testCheckInteractionsSkipsMedsWithoutCui(): void
    {
        // resolveRxCui call returns no match, interaction list call returns empty
        $mock = new MockHandler([
            new Response(200, [], json_encode(['idGroup' => ['name' => 'unknowndrug']], JSON_THROW_ON_ERROR)),
            new Response(200, [], json_encode(['fullInteractionTypeGroup' => []], JSON_THROW_ON_ERROR)),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);

        $service = new RxNavInteractionService($client, $this->cache);
        $medications = [
            ['drug' => 'Loratadine', 'rxcui' => '7078'],
            ['drug' => 'Unknown Drug', 'rxcui' => null],
        ];

        $result = $service->checkInteractions($medications);

        $this->assertSame(['Loratadine'], $result['medications_checked']);
        $this->assertSame(['Unknown Drug'], $result['medications_skipped']);
    }

    public function testCheckInteractionsReturnsEmptyWhenFewerThanTwoCuis(): void
    {
        // Only one med, resolveRxCui fails for the second
        $mock = new MockHandler([
            new Response(200, [], json_encode(['idGroup' => ['name' => 'x']], JSON_THROW_ON_ERROR)),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);

        $service = new RxNavInteractionService($client, $this->cache);
        $medications = [
            ['drug' => 'Loratadine', 'rxcui' => '7078'],
            ['drug' => 'Unknown', 'rxcui' => null],
        ];

        // Only 1 CUI resolved — should not call interaction API
        $result = $service->checkInteractions($medications);

        $this->assertSame([], $result['interactions']);
        $this->assertSame(['Unknown'], $result['medications_skipped']);
    }

    public function testCheckInteractionsHandlesApiError(): void
    {
        $mock = new MockHandler([
            new Response(500, [], 'Internal Server Error'),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);

        $service = new RxNavInteractionService($client, $this->cache);
        $medications = [
            ['drug' => 'Loratadine', 'rxcui' => '7078'],
            ['drug' => 'Ketoconazole', 'rxcui' => '6135'],
        ];

        $result = $service->checkInteractions($medications);

        $this->assertSame('rxnav_unavailable', $result['error']);
        $this->assertSame([], $result['interactions']);
    }

    public function testCheckInteractionsResolvesNameWhenCuiMissing(): void
    {
        // First call: resolveRxCui for Norgestimate → succeeds
        // Second call: interaction list → returns empty
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'idGroup' => ['name' => 'norgestimate', 'rxnormId' => ['51126']],
            ], JSON_THROW_ON_ERROR)),
            new Response(200, [], json_encode([
                'fullInteractionTypeGroup' => [],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);

        $service = new RxNavInteractionService($client, $this->cache);
        $medications = [
            ['drug' => 'Loratadine', 'rxcui' => '7078'],
            ['drug' => 'Norgestimate', 'rxcui' => null],
        ];

        $result = $service->checkInteractions($medications);

        $this->assertSame(['Loratadine', 'Norgestimate'], $result['medications_checked']);
        $this->assertSame([], $result['medications_skipped']);
    }
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `composer copilot:test -- --filter RxNavInteractionServiceTest`
Expected: FAIL — method `checkInteractions` not found

- [ ] **Step 3: Implement `checkInteractions` and `fetchInteractionList`**

Add to `RxNavInteractionService.php`:

```php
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
            $drug = (string) ($med['drug'] ?? '');
            $rxcui = isset($med['rxcui']) && $med['rxcui'] !== null && $med['rxcui'] !== ''
                ? (string) $med['rxcui']
                : null;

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

        $body = json_decode((string) $response->getBody(), true);
        if (!is_array($body)) {
            return null;
        }

        // Build CUI → drug name lookup from resolved medications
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
            $sourceName = (string) ($group['sourceName'] ?? 'Unknown');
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
                    $severity = strtolower((string) ($pair['severity'] ?? 'unknown'));
                    $description = (string) ($pair['description'] ?? '');
                    $concepts = $pair['interactionConcept'] ?? [];
                    if (!is_array($concepts) || count($concepts) < 2) {
                        continue;
                    }

                    $nameA = $this->extractConceptName($concepts[0], $cuiToName);
                    $nameB = $this->extractConceptName($concepts[1], $cuiToName);

                    // Normalize RxNav severity to major/moderate/minor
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
        $cui = (string) ($item['rxcui'] ?? '');
        // Prefer the patient's medication name over RxNav's canonical name
        if ($cui !== '' && isset($cuiToName[$cui])) {
            return $cuiToName[$cui];
        }
        return (string) ($item['name'] ?? 'Unknown');
    }
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `composer copilot:test -- --filter RxNavInteractionServiceTest`
Expected: 10 tests PASS

- [ ] **Step 5: Commit**

```bash
git add interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/RxNavInteractionService.php interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/RxNavInteractionServiceTest.php
git commit -m "feat(copilot): add drug interaction lookup to RxNavInteractionService" --trailer "Assisted-by: Claude Code"
```

---

### Task 3: Create `DrugInteractionTool`

**Files:**
- Create: `interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/DrugInteractionToolTest.php`
- Create: `interface/modules/custom_modules/oe-module-clinical-copilot/src/Tool/DrugInteractionTool.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Service\ClinicalDataService;
use OpenEMR\Modules\ClinicalCopilot\Service\RxNavInteractionService;
use OpenEMR\Modules\ClinicalCopilot\Tool\DrugInteractionTool;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class DrugInteractionToolTest extends TestCase
{
    private ClinicalDataService&MockObject $dataService;
    private RxNavInteractionService&MockObject $interactionService;
    private DrugInteractionTool $tool;

    protected function setUp(): void
    {
        $this->dataService = $this->createMock(ClinicalDataService::class);
        $this->interactionService = $this->createMock(RxNavInteractionService::class);
        $this->tool = new DrugInteractionTool($this->dataService, $this->interactionService);
    }

    public function testGetNameReturnsCorrectIdentifier(): void
    {
        $this->assertSame('check_drug_interactions', $this->tool->getName());
    }

    public function testGetSchemaReturnsAnthropicToolDefinition(): void
    {
        $schema = $this->tool->getSchema();

        $this->assertSame('check_drug_interactions', $schema['name']);
        $this->assertArrayHasKey('description', $schema);
        $this->assertArrayHasKey('input_schema', $schema);
    }

    public function testExecuteReturnsInteractions(): void
    {
        $this->dataService->method('getActiveMedications')->willReturn([
            'entries' => [
                ['drug' => 'Loratadine', 'rxnorm' => '7078'],
                ['drug' => 'Ketoconazole', 'rxnorm' => '6135'],
            ],
        ]);

        $expectedResult = [
            'queried_drug' => null,
            'medications_checked' => ['Loratadine', 'Ketoconazole'],
            'medications_skipped' => [],
            'interactions' => [
                [
                    'severity' => 'major',
                    'drug_a' => 'Loratadine',
                    'drug_b' => 'Ketoconazole',
                    'description' => 'May increase loratadine levels.',
                    'source' => 'DrugBank',
                ],
            ],
        ];

        $this->interactionService->method('checkInteractions')->willReturn($expectedResult);

        $result = $this->tool->execute('patient-uuid-123');

        $this->assertSame($expectedResult, $result);
    }

    public function testExecuteHandlesNoMedications(): void
    {
        $this->dataService->method('getActiveMedications')->willReturn([
            'entries' => [],
        ]);

        $result = $this->tool->execute('patient-uuid-123');

        $this->assertSame([], $result['interactions']);
        $this->assertSame([], $result['medications_checked']);
    }

    public function testExecuteHandlesMedicationFetchError(): void
    {
        $this->dataService->method('getActiveMedications')->willReturn([
            'error' => 'forbidden',
            'message' => 'Insufficient permission.',
        ]);

        $result = $this->tool->execute('patient-uuid-123');

        $this->assertArrayHasKey('error', $result);
    }

    public function testExecutePassesRxnormCodesToService(): void
    {
        $this->dataService->method('getActiveMedications')->willReturn([
            'entries' => [
                ['drug' => 'Loratadine', 'rxnorm' => '7078'],
                ['drug' => 'Norgestimate', 'rxnorm' => null],
            ],
        ]);

        $this->interactionService->expects($this->once())
            ->method('checkInteractions')
            ->with($this->callback(function (array $meds): bool {
                return $meds[0]['drug'] === 'Loratadine'
                    && $meds[0]['rxcui'] === '7078'
                    && $meds[1]['drug'] === 'Norgestimate'
                    && $meds[1]['rxcui'] === null;
            }))
            ->willReturn([
                'queried_drug' => null,
                'medications_checked' => ['Loratadine', 'Norgestimate'],
                'medications_skipped' => [],
                'interactions' => [],
            ]);

        $this->tool->execute('patient-uuid-123');
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `composer copilot:test -- --filter DrugInteractionToolTest`
Expected: FAIL — class `DrugInteractionTool` not found

- [ ] **Step 3: Implement `DrugInteractionTool`**

```php
<?php

/**
 * Drug interaction tool — checks pairwise interactions for all active medications.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Melissa Hargis <melissahargis@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Melissa Hargis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tool;

use OpenEMR\Modules\ClinicalCopilot\Service\ClinicalDataService;
use OpenEMR\Modules\ClinicalCopilot\Service\RxNavInteractionService;

final class DrugInteractionTool implements ClinicalToolInterface
{
    public function __construct(
        private readonly ClinicalDataService $dataService = new ClinicalDataService(),
        private readonly RxNavInteractionService $interactionService = new RxNavInteractionService(),
    ) {
    }

    public function getName(): string
    {
        return 'check_drug_interactions';
    }

    /**
     * @return array{name: string, description: string, input_schema: array<string, mixed>}
     */
    public function getSchema(): array
    {
        return [
            'name' => 'check_drug_interactions',
            'description' => 'Check for known drug-drug interactions between all of the patient\'s active medications. Returns interaction pairs with severity levels (major, moderate, minor), descriptions, and source databases. No input parameters required — automatically checks all active medications on file.',
            'input_schema' => [
                'type' => 'object',
                'properties' => (object) [],
                'required' => [],
            ],
        ];
    }

    public function execute(string $patientUuid): array
    {
        $medResult = $this->dataService->getActiveMedications($patientUuid);

        if (isset($medResult['error'])) {
            return [
                'queried_drug' => null,
                'medications_checked' => [],
                'medications_skipped' => [],
                'interactions' => [],
                'error' => (string) $medResult['error'],
                'message' => (string) ($medResult['message'] ?? 'Unable to fetch medications.'),
            ];
        }

        $entries = $medResult['entries'] ?? [];
        if (!is_array($entries) || $entries === []) {
            return [
                'queried_drug' => null,
                'medications_checked' => [],
                'medications_skipped' => [],
                'interactions' => [],
            ];
        }

        $medications = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $drug = (string) ($entry['drug'] ?? '');
            if ($drug === '') {
                continue;
            }
            $rxnorm = isset($entry['rxnorm']) && $entry['rxnorm'] !== null && $entry['rxnorm'] !== ''
                ? (string) $entry['rxnorm']
                : null;
            $medications[] = ['drug' => $drug, 'rxcui' => $rxnorm];
        }

        if (count($medications) < 2) {
            $names = array_map(static fn (array $m): string => $m['drug'], $medications);
            return [
                'queried_drug' => null,
                'medications_checked' => $names,
                'medications_skipped' => [],
                'interactions' => [],
            ];
        }

        return $this->interactionService->checkInteractions($medications);
    }
}
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `composer copilot:test -- --filter DrugInteractionToolTest`
Expected: 5 tests PASS

- [ ] **Step 5: Commit**

```bash
git add interface/modules/custom_modules/oe-module-clinical-copilot/src/Tool/DrugInteractionTool.php interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/DrugInteractionToolTest.php
git commit -m "feat(copilot): add DrugInteractionTool implementing ClinicalToolInterface" --trailer "Assisted-by: Claude Code"
```

---

### Task 4: Register tool and update integration points

**Files:**
- Modify: `interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/ToolExecutor.php:24-37`
- Modify: `interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/PatientDataPrefetcher.php:23-33`
- Modify: `interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/PatientDataFormatter.php:26-36`

- [ ] **Step 1: Register `DrugInteractionTool` in `ToolExecutor`**

In `ToolExecutor.php`, add the import at the top:

```php
use OpenEMR\Modules\ClinicalCopilot\Tool\DrugInteractionTool;
```

Add to the constructor array (after `PreventiveCareGapsTool`):

```php
            new DrugInteractionTool(),
```

- [ ] **Step 2: Add to `PatientDataPrefetcher::ALL_TOOLS`**

In `PatientDataPrefetcher.php`, add to the `ALL_TOOLS` constant:

```php
        'check_drug_interactions',
```

- [ ] **Step 3: Add to `PatientDataFormatter::SECTION_MAP`**

In `PatientDataFormatter.php`, add to the `SECTION_MAP` constant:

```php
        'check_drug_interactions' => 'drug_interactions',
```

- [ ] **Step 4: Run all copilot tests to verify nothing breaks**

Run: `composer copilot:test`
Expected: Some existing tests will fail due to hardcoded count assertions (9 → 10). That's expected — we fix them in the next step.

- [ ] **Step 5: Commit**

```bash
git add interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/ToolExecutor.php interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/PatientDataPrefetcher.php interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/PatientDataFormatter.php
git commit -m "feat(copilot): register DrugInteractionTool in executor, prefetcher, formatter" --trailer "Assisted-by: Claude Code"
```

---

### Task 5: Update existing tests for new tool count

**Files:**
- Modify: `interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/PatientDataPrefetcherTest.php`
- Modify: `interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/PatientDataFormatterTest.php`

- [ ] **Step 1: Update `PatientDataPrefetcherTest` tool count assertions**

In `PatientDataPrefetcherTest.php`:

Line 40 — change `$this->exactly(9)` to `$this->exactly(10)`:
```php
        $this->cacheService->expects($this->exactly(10))->method('set');
```

Line 44 — change `$this->assertCount(9, $result)` to `$this->assertCount(10, $result)`:
```php
        $this->assertCount(10, $result);
```

Line 63 — change `$this->assertCount(9, $result)` to `$this->assertCount(10, $result)`:
```php
        $this->assertCount(10, $result);
```

Line 109 — change `$this->assertCount(9, $result)` to `$this->assertCount(10, $result)`:
```php
        $this->assertCount(10, $result);
```

- [ ] **Step 2: Add `drug_interactions` to `PatientDataFormatterTest` data provider**

In `PatientDataFormatterTest.php`, add to the `sectionNameProvider()` method (after `'preventive_care_gaps'`):

```php
            'drug_interactions' => ['check_drug_interactions', 'drug_interactions'],
```

- [ ] **Step 3: Run all copilot tests**

Run: `composer copilot:test`
Expected: ALL tests PASS

- [ ] **Step 4: Commit**

```bash
git add interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/PatientDataPrefetcherTest.php interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/PatientDataFormatterTest.php
git commit -m "test(copilot): update tool count assertions for drug interaction tool" --trailer "Assisted-by: Claude Code"
```

---

### Task 6: Run full quality checks

- [ ] **Step 1: Run PHPStan on changed files**

Run: `composer phpstan 2>&1 | grep -E '(RxNav|DrugInteraction|ToolExecutor|PatientData|Formatter)' | head -20`

If errors appear, fix them. Common issues:
- Missing return type annotations on `getSchema()` if `ClinicalToolInterface` doesn't declare it yet (the other agent is adding it — if the interface change hasn't landed, add `@phpstan-ignore-next-line` temporarily)
- PHPDoc shape mismatches

- [ ] **Step 2: Run code style check**

Run: `composer phpcs 2>&1 | grep -E '(RxNav|DrugInteraction)' | head -20`

Fix any issues with: `composer phpcbf`

- [ ] **Step 3: Run full copilot test suite one final time**

Run: `composer copilot:test`
Expected: ALL tests PASS

- [ ] **Step 4: Commit any fixes**

```bash
git add -u
git commit -m "style(copilot): fix code quality issues in drug interaction tool" --trailer "Assisted-by: Claude Code"
```
