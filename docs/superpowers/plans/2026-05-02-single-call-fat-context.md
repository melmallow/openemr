# Single-Call Fat Context Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace the 2-call agentic tool-use loop with a single LLM call using pre-fetched patient data, reducing latency from ~12s to ~3-5s.

**Architecture:** Pre-fetch all 9 clinical tools in parallel (cached in Redis), inject results as labeled context sections, make a single LLM call where the model selects which data to reference, parse inline citation tags from the response.

**Tech Stack:** PHP 8.2, Anthropic Messages API, Redis (optional cache), PHPUnit 11

---

## File Structure

| File | Role |
|------|------|
| `src/Service/PatientDataPrefetcher.php` | **New.** Pre-fetches all tool data in parallel, manages Redis caching |
| `src/Service/PatientDataFormatter.php` | **New.** Formats pre-fetched data into labeled `[PATIENT_DATA:*]` sections |
| `src/Service/CitationResult.php` | **New.** Readonly DTO holding parsed citation data |
| `src/Service/CitationParser.php` | **New.** Parses `[section]` citation tags from LLM response text |
| `src/Service/CopilotOrchestrator.php` | **Rewrite.** Single-call flow replacing agentic loop |
| `src/Service/VerificationService.php` | **Modify.** Simplified binary verification using pre-fetched data |
| `src/Verification/SourceAttributionChecker.php` | **Modify.** Simplified to data-presence check using citation tags |
| `tests/unit/PatientDataPrefetcherTest.php` | **New.** Tests for caching + fetch-all logic |
| `tests/unit/PatientDataFormatterTest.php` | **New.** Tests for data block formatting |
| `tests/unit/CitationParserTest.php` | **New.** Tests for citation tag extraction |
| `tests/unit/CopilotOrchestratorTest.php` | **New.** Integration tests for the rewritten orchestrator |
| `tests/unit/VerificationServiceTest.php` | **Modify.** Update for binary pass/fail status |

**Files removed (dead code after refactor):**
- `src/Service/DrugInteractionService.php`
- `src/Service/ToolSpecRegistry.php` (no longer needed — tools are pre-fetched, not spec'd for API)

---

### Task 1: PatientDataPrefetcher

**Files:**
- Create: `interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/PatientDataPrefetcherTest.php`
- Create: `interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/PatientDataPrefetcher.php`

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Service\CacheService;
use OpenEMR\Modules\ClinicalCopilot\Service\PatientDataPrefetcher;
use OpenEMR\Modules\ClinicalCopilot\Service\ToolExecutor;
use PHPUnit\Framework\TestCase;

final class PatientDataPrefetcherTest extends TestCase
{
    public function testFetchAllReturnsAllToolResults(): void
    {
        $mockExecutor = $this->createMock(ToolExecutor::class);
        $mockExecutor->method('executeOne')
            ->willReturnCallback(static fn (string $uuid, string $tool): array => [
                'entries' => [['source' => $tool]],
            ]);

        $mockCache = $this->createMock(CacheService::class);
        $mockCache->method('get')->willReturn(null);

        $prefetcher = new PatientDataPrefetcher($mockExecutor, $mockCache);
        $results = $prefetcher->fetchAll('patient-uuid-123');

        $this->assertArrayHasKey('get_patient_demographics', $results);
        $this->assertArrayHasKey('get_active_medications', $results);
        $this->assertArrayHasKey('get_recent_labs', $results);
        $this->assertArrayHasKey('get_vital_signs', $results);
        $this->assertArrayHasKey('get_allergies', $results);
        $this->assertArrayHasKey('get_problem_list', $results);
        $this->assertArrayHasKey('get_encounter_history', $results);
        $this->assertArrayHasKey('get_immunizations', $results);
        $this->assertArrayHasKey('get_preventive_care_gaps', $results);
        $this->assertCount(9, $results);
    }

    public function testFetchAllReturnsCachedDataWhenAvailable(): void
    {
        $cachedData = ['entries' => [['drug' => 'Metformin']]];

        $mockExecutor = $this->createMock(ToolExecutor::class);
        $mockExecutor->expects($this->never())->method('executeOne');

        $mockCache = $this->createMock(CacheService::class);
        $mockCache->method('get')
            ->willReturn($cachedData);

        $prefetcher = new PatientDataPrefetcher($mockExecutor, $mockCache);
        $results = $prefetcher->fetchAll('patient-uuid-123');

        $this->assertSame($cachedData, $results['get_active_medications']);
    }

    public function testFetchAllWritesToCacheOnMiss(): void
    {
        $toolResult = ['entries' => [['drug' => 'Lisinopril']]];

        $mockExecutor = $this->createMock(ToolExecutor::class);
        $mockExecutor->method('executeOne')->willReturn($toolResult);

        $mockCache = $this->createMock(CacheService::class);
        $mockCache->method('get')->willReturn(null);
        $mockCache->expects($this->atLeastOnce())
            ->method('set')
            ->with(
                $this->stringContains('patient-uuid-123'),
                $this->equalTo($toolResult),
            );

        $prefetcher = new PatientDataPrefetcher($mockExecutor, $mockCache);
        $prefetcher->fetchAll('patient-uuid-123');
    }

    public function testFetchAllSkipsForbiddenTools(): void
    {
        $mockExecutor = $this->createMock(ToolExecutor::class);
        $mockExecutor->method('executeOne')
            ->willReturnCallback(static fn (string $uuid, string $tool): array => match ($tool) {
                'get_immunizations' => ['error' => 'forbidden', 'message' => 'Insufficient permission'],
                default => ['entries' => []],
            });

        $mockCache = $this->createMock(CacheService::class);
        $mockCache->method('get')->willReturn(null);

        $prefetcher = new PatientDataPrefetcher($mockExecutor, $mockCache);
        $results = $prefetcher->fetchAll('patient-uuid-123');

        // Forbidden tools are included but with their error — orchestrator handles filtering
        $this->assertArrayHasKey('get_immunizations', $results);
        $this->assertSame('forbidden', $results['get_immunizations']['error']);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `cd interface/modules/custom_modules/oe-module-clinical-copilot && php vendor/bin/phpunit tests/unit/PatientDataPrefetcherTest.php`
Expected: FAIL — class `PatientDataPrefetcher` does not exist

- [ ] **Step 3: Write minimal implementation**

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

/**
 * Pre-fetches all clinical tool data for a patient, using Redis cache when available.
 */
final class PatientDataPrefetcher
{
    private const CACHE_TTL_SECONDS = 120;

    private const ALL_TOOLS = [
        'get_patient_demographics',
        'get_active_medications',
        'get_problem_list',
        'get_allergies',
        'get_recent_labs',
        'get_vital_signs',
        'get_encounter_history',
        'get_immunizations',
        'get_preventive_care_gaps',
    ];

    public function __construct(
        private readonly ToolExecutor $toolExecutor = new ToolExecutor(),
        private readonly CacheService $cache = new CacheService(),
    ) {
    }

    /**
     * Fetch all clinical data for the given patient. Returns cached results
     * when available, falls back to executing each tool.
     *
     * @return array<string, array<string, mixed>>
     */
    public function fetchAll(string $patientUuid): array
    {
        $results = [];

        foreach (self::ALL_TOOLS as $toolName) {
            $cacheKey = $this->cacheKey($patientUuid, $toolName);
            $cached = $this->cache->get($cacheKey);

            if (is_array($cached)) {
                $results[$toolName] = $cached;
                continue;
            }

            $result = $this->toolExecutor->executeOne($patientUuid, $toolName);
            $results[$toolName] = $result;

            // Only cache successful results (not errors/forbidden)
            if (!isset($result['error'])) {
                $this->cache->set($cacheKey, $result);
            }
        }

        return $results;
    }

    private function cacheKey(string $patientUuid, string $toolName): string
    {
        return 'copilot:' . $patientUuid . ':' . $toolName;
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `cd interface/modules/custom_modules/oe-module-clinical-copilot && php vendor/bin/phpunit tests/unit/PatientDataPrefetcherTest.php`
Expected: 4 tests, 4 assertions, all PASS

- [ ] **Step 5: Commit**

```bash
git add interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/PatientDataPrefetcher.php interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/PatientDataPrefetcherTest.php
git commit -m "feat(copilot): add PatientDataPrefetcher with Redis caching"
```

---

### Task 2: PatientDataFormatter

**Files:**
- Create: `interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/PatientDataFormatterTest.php`
- Create: `interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/PatientDataFormatter.php`

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Service\PatientDataFormatter;
use PHPUnit\Framework\TestCase;

final class PatientDataFormatterTest extends TestCase
{
    public function testFormatProducesLabeledSections(): void
    {
        $toolResults = [
            'get_active_medications' => [
                'entries' => [
                    ['drug' => 'Metformin', 'dosage' => '1000mg', 'route' => 'oral'],
                ],
            ],
            'get_recent_labs' => [
                'entries' => [
                    ['result_text' => 'HbA1c', 'result' => '7.2', 'units' => '%', 'date_report' => '2025-01-15'],
                ],
            ],
        ];

        $formatter = new PatientDataFormatter();
        $output = $formatter->format($toolResults);

        $this->assertStringContainsString('[PATIENT_DATA:medications]', $output);
        $this->assertStringContainsString('Metformin', $output);
        $this->assertStringContainsString('[PATIENT_DATA:labs]', $output);
        $this->assertStringContainsString('HbA1c', $output);
    }

    public function testFormatSkipsErrorResults(): void
    {
        $toolResults = [
            'get_immunizations' => ['error' => 'forbidden', 'message' => 'No access'],
            'get_active_medications' => [
                'entries' => [['drug' => 'Aspirin', 'dosage' => '81mg', 'route' => 'oral']],
            ],
        ];

        $formatter = new PatientDataFormatter();
        $output = $formatter->format($toolResults);

        $this->assertStringNotContainsString('[PATIENT_DATA:immunizations]', $output);
        $this->assertStringContainsString('[PATIENT_DATA:medications]', $output);
    }

    public function testFormatEmptyEntriesShowsNoneOnFile(): void
    {
        $toolResults = [
            'get_allergies' => ['entries' => []],
        ];

        $formatter = new PatientDataFormatter();
        $output = $formatter->format($toolResults);

        $this->assertStringContainsString('[PATIENT_DATA:allergies]', $output);
        $this->assertStringContainsString('None on file', $output);
    }

    public function testSectionNameMapping(): void
    {
        $toolResults = [
            'get_patient_demographics' => ['fname' => 'John', 'lname' => 'Smith', 'DOB' => '1958-03-15', 'sex' => 'Male'],
            'get_vital_signs' => ['entries' => [['bps' => '130', 'bpd' => '85', 'date' => '2025-03-01']]],
            'get_problem_list' => ['entries' => [['title' => 'Type 2 Diabetes']]],
            'get_encounter_history' => ['entries' => [['date' => '2025-02-15', 'reason' => 'Follow-up']]],
            'get_preventive_care_gaps' => ['gaps' => [['description' => 'Annual eye exam overdue']]],
        ];

        $formatter = new PatientDataFormatter();
        $output = $formatter->format($toolResults);

        $this->assertStringContainsString('[PATIENT_DATA:demographics]', $output);
        $this->assertStringContainsString('[PATIENT_DATA:vitals]', $output);
        $this->assertStringContainsString('[PATIENT_DATA:problems]', $output);
        $this->assertStringContainsString('[PATIENT_DATA:encounters]', $output);
        $this->assertStringContainsString('[PATIENT_DATA:preventive_care_gaps]', $output);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `cd interface/modules/custom_modules/oe-module-clinical-copilot && php vendor/bin/phpunit tests/unit/PatientDataFormatterTest.php`
Expected: FAIL — class `PatientDataFormatter` does not exist

- [ ] **Step 3: Write minimal implementation**

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

/**
 * Formats pre-fetched clinical tool results into labeled text sections
 * for injection into the LLM prompt context.
 */
final class PatientDataFormatter
{
    /**
     * Map from tool name to the short section label used in [PATIENT_DATA:*] tags.
     */
    private const SECTION_MAP = [
        'get_patient_demographics' => 'demographics',
        'get_active_medications'   => 'medications',
        'get_problem_list'         => 'problems',
        'get_allergies'            => 'allergies',
        'get_recent_labs'          => 'labs',
        'get_vital_signs'          => 'vitals',
        'get_encounter_history'    => 'encounters',
        'get_immunizations'        => 'immunizations',
        'get_preventive_care_gaps' => 'preventive_care_gaps',
    ];

    private readonly ResponseFormatter $responseFormatter;

    public function __construct()
    {
        $this->responseFormatter = new ResponseFormatter();
    }

    /**
     * Format all tool results into a single text block with labeled sections.
     *
     * @param array<string, array<string, mixed>> $toolResults
     */
    public function format(array $toolResults): string
    {
        $sections = [];

        foreach (self::SECTION_MAP as $toolName => $sectionLabel) {
            if (!isset($toolResults[$toolName])) {
                continue;
            }

            $result = $toolResults[$toolName];

            // Skip error/forbidden results entirely
            if (isset($result['error'])) {
                continue;
            }

            $formatted = $this->formatSection($toolName, $result);
            $sections[] = '[PATIENT_DATA:' . $sectionLabel . ']' . "\n" . $formatted;
        }

        return implode("\n\n", $sections);
    }

    /**
     * @param array<string, mixed> $result
     */
    private function formatSection(string $toolName, array $result): string
    {
        // Reuse existing ResponseFormatter logic for consistent data presentation
        $formatted = $this->responseFormatter->formatToolResult($toolName, $result);

        if ($formatted === '') {
            return 'None on file.';
        }

        return $formatted;
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `cd interface/modules/custom_modules/oe-module-clinical-copilot && php vendor/bin/phpunit tests/unit/PatientDataFormatterTest.php`
Expected: 4 tests, all PASS

- [ ] **Step 5: Commit**

```bash
git add interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/PatientDataFormatter.php interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/PatientDataFormatterTest.php
git commit -m "feat(copilot): add PatientDataFormatter for labeled context sections"
```

---

### Task 3: CitationParser

**Files:**
- Create: `interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/CitationParserTest.php`
- Create: `interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/CitationParser.php`

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Service\CitationParser;
use PHPUnit\Framework\TestCase;

final class CitationParserTest extends TestCase
{
    public function testParsesInlineCitationTags(): void
    {
        $text = 'The patient is taking Metformin 1000mg BID [medications] and has an HbA1c of 7.2% [labs].';

        $parser = new CitationParser();
        $result = $parser->parse($text);

        $this->assertSame(['medications', 'labs'], $result->sections);
    }

    public function testDeduplicatesCitations(): void
    {
        $text = 'Metformin [medications] and Lisinopril [medications] are active.';

        $parser = new CitationParser();
        $result = $parser->parse($text);

        $this->assertSame(['medications'], $result->sections);
    }

    public function testReturnsEmptyForNoCitations(): void
    {
        $text = 'I cannot find relevant data for that question.';

        $parser = new CitationParser();
        $result = $parser->parse($text);

        $this->assertSame([], $result->sections);
    }

    public function testMapsToToolNames(): void
    {
        $text = 'BP is 130/85 [vitals] and last visit was 2025-02-15 [encounters].';

        $parser = new CitationParser();
        $result = $parser->parse($text);

        $this->assertSame(['get_vital_signs', 'get_encounter_history'], $result->toolNames);
    }

    public function testStripsTagsFromCleanContent(): void
    {
        $text = 'Metformin 1000mg [medications] is active.';

        $parser = new CitationParser();
        $result = $parser->parse($text);

        $this->assertSame('Metformin 1000mg is active.', $result->cleanContent);
    }

    public function testBuildsToolCallsMetadata(): void
    {
        $text = 'HbA1c 7.2% [labs] and weight 185 lbs [vitals].';

        $parser = new CitationParser();
        $result = $parser->parse($text);

        $this->assertCount(2, $result->toolCalls);
        $this->assertSame('get_recent_labs', $result->toolCalls[0]['name']);
        $this->assertSame('llm_citation', $result->toolCalls[0]['source']);
        $this->assertSame('get_vital_signs', $result->toolCalls[1]['name']);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `cd interface/modules/custom_modules/oe-module-clinical-copilot && php vendor/bin/phpunit tests/unit/CitationParserTest.php`
Expected: FAIL — class `CitationParser` does not exist

- [ ] **Step 3: Write minimal implementation**

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

/**
 * Result of parsing inline citation tags from LLM response text.
 */
final readonly class CitationResult
{
    /**
     * @param list<string>              $sections   Unique section labels found (e.g., 'medications', 'labs')
     * @param list<string>              $toolNames  Mapped tool names (e.g., 'get_active_medications')
     * @param list<array<string, mixed>> $toolCalls  Metadata array matching frontend contract
     * @param string                    $cleanContent Response text with citation tags stripped
     */
    public function __construct(
        public array $sections,
        public array $toolNames,
        public array $toolCalls,
        public string $cleanContent,
    ) {
    }
}
```

Create a second file `src/Service/CitationParser.php`:

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

/**
 * Parses inline [section] citation tags from LLM response text.
 */
final class CitationParser
{
    private const SECTION_TO_TOOL = [
        'demographics'        => 'get_patient_demographics',
        'medications'         => 'get_active_medications',
        'problems'            => 'get_problem_list',
        'allergies'           => 'get_allergies',
        'labs'                => 'get_recent_labs',
        'vitals'              => 'get_vital_signs',
        'encounters'          => 'get_encounter_history',
        'immunizations'       => 'get_immunizations',
        'preventive_care_gaps' => 'get_preventive_care_gaps',
    ];

    private const PATTERN = '/\[(demographics|medications|problems|allergies|labs|vitals|encounters|immunizations|preventive_care_gaps)\]/';

    public function parse(string $text): CitationResult
    {
        preg_match_all(self::PATTERN, $text, $matches);

        $sections = array_values(array_unique($matches[1] ?? []));
        $toolNames = [];
        $toolCalls = [];
        $index = 1;

        foreach ($sections as $section) {
            $toolName = self::SECTION_TO_TOOL[$section] ?? null;
            if ($toolName === null) {
                continue;
            }
            $toolNames[] = $toolName;
            $toolCalls[] = [
                'id'     => 'cite_' . $index,
                'name'   => $toolName,
                'source' => 'llm_citation',
            ];
            $index++;
        }

        // Strip citation tags from content for clean display
        $cleanContent = trim((string) preg_replace('/\s*' . self::PATTERN . '/', '', $text));

        return new CitationResult(
            sections: $sections,
            toolNames: $toolNames,
            toolCalls: $toolCalls,
            cleanContent: $cleanContent,
        );
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `cd interface/modules/custom_modules/oe-module-clinical-copilot && php vendor/bin/phpunit tests/unit/CitationParserTest.php`
Expected: 6 tests, all PASS

- [ ] **Step 5: Commit**

```bash
git add interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/CitationResult.php interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/CitationParser.php interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/CitationParserTest.php
git commit -m "feat(copilot): add CitationParser for inline [section] tag extraction"
```

---

### Task 4: Simplify VerificationService

**Files:**
- Modify: `interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/VerificationService.php`
- Modify: `interface/modules/custom_modules/oe-module-clinical-copilot/src/Verification/SourceAttributionChecker.php`
- Modify: `interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/VerificationServiceTest.php`

- [ ] **Step 1: Update the test for binary pass/fail status**

Replace `tests/unit/VerificationServiceTest.php`:

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Service\VerificationService;
use PHPUnit\Framework\TestCase;

final class VerificationServiceTest extends TestCase
{
    public function testPassedWhenAllClaimsFoundInData(): void
    {
        $service = new VerificationService();
        $result = $service->verify([
            'content' => 'Lab result on 2025-01-15 was 7.2',
            'cited_sections' => ['labs'],
            'tool_results' => [
                'get_recent_labs' => [
                    'entries' => [
                        ['date' => '2025-01-15', 'result' => '7.2', 'result_text' => 'HbA1c'],
                    ],
                ],
            ],
        ]);

        $this->assertSame('passed', $result['status']);
        $this->assertGreaterThan(0, $result['claims_verified']);
        $this->assertSame(0, $result['claims_flagged']);
    }

    public function testFailedWhenClaimNotInData(): void
    {
        $service = new VerificationService();
        $result = $service->verify([
            'content' => 'Metformin dosage is 2000mg daily',
            'cited_sections' => ['medications'],
            'tool_results' => [
                'get_active_medications' => [
                    'entries' => [
                        ['drug' => 'Metformin', 'dosage' => '1000mg', 'route' => 'oral'],
                    ],
                ],
            ],
        ]);

        // 2000mg is not in the data — hallucination → failed
        $this->assertSame('failed', $result['status']);
        $this->assertGreaterThan(0, $result['claims_flagged']);
    }

    public function testFailedWhenDomainRuleViolated(): void
    {
        $service = new VerificationService();
        $result = $service->verify([
            'content' => 'Temperature is 108.5 F',
            'cited_sections' => ['vitals'],
            'tool_results' => [
                'get_vital_signs' => [
                    'entries' => [['temperature' => '108.5', 'date' => '2025-01-01']],
                ],
            ],
        ]);

        // Domain rule: temperature 108.5 is outside valid range
        $this->assertSame('failed', $result['status']);
    }

    public function testPassedWithNoClaimsAndNoData(): void
    {
        $service = new VerificationService();
        $result = $service->verify([
            'content' => 'I cannot find relevant data for that question.',
            'cited_sections' => [],
            'tool_results' => [],
        ]);

        $this->assertSame('passed', $result['status']);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `cd interface/modules/custom_modules/oe-module-clinical-copilot && php vendor/bin/phpunit tests/unit/VerificationServiceTest.php`
Expected: FAIL — tests reference `cited_sections` key not yet handled

- [ ] **Step 3: Update VerificationService for binary status**

Replace `src/Service/VerificationService.php`:

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

use OpenEMR\Modules\ClinicalCopilot\Verification\DomainRulesEngine;
use OpenEMR\Modules\ClinicalCopilot\Verification\SourceAttributionChecker;

/**
 * Coordinates source attribution checking and domain rule evaluation.
 *
 * Verification status is binary:
 *  - 'passed' — all claims verified, no domain rule violations
 *  - 'failed' — a claim is not in the source data, or a domain rule violation fired
 */
final class VerificationService
{
    public function __construct(
        private readonly SourceAttributionChecker $sourceChecker = new SourceAttributionChecker(),
        private readonly DomainRulesEngine $rulesEngine = new DomainRulesEngine(),
    ) {
    }

    /**
     * @param array<string, mixed> $responsePayload
     * @return array<string, mixed>
     */
    public function verify(array $responsePayload): array
    {
        $source = $this->sourceChecker->verify($responsePayload);
        $rules = $this->rulesEngine->evaluate($responsePayload);

        $rulesViolated = (int) ($rules['rules_violated'] ?? 0);
        $claimsFlagged = (int) ($source['claims_flagged'] ?? 0);

        // Binary status: any flagged claim or rule violation → failed
        $status = ($rulesViolated > 0 || $claimsFlagged > 0) ? 'failed' : 'passed';

        return [
            'status' => $status,
            'claims_verified' => $source['claims_verified'] ?? 0,
            'claims_flagged' => $claimsFlagged,
            'content' => $source['content'] ?? ($responsePayload['content'] ?? ''),
            'citations' => $source['citations'] ?? [],
            'rules_checked' => $rules['rules_checked'] ?? 0,
            'rules_violated' => $rulesViolated,
            'violations' => $rules['violations'] ?? [],
        ];
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `cd interface/modules/custom_modules/oe-module-clinical-copilot && php vendor/bin/phpunit tests/unit/VerificationServiceTest.php`
Expected: 4 tests, all PASS

- [ ] **Step 5: Commit**

```bash
git add interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/VerificationService.php interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/VerificationServiceTest.php
git commit -m "refactor(copilot): simplify VerificationService to binary pass/fail"
```

---

### Task 5: Rewrite CopilotOrchestrator

**Files:**
- Modify: `interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/CopilotOrchestrator.php`
- Create: `interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/CopilotOrchestratorTest.php`

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;
use OpenEMR\Modules\ClinicalCopilot\Service\AnthropicClient;
use OpenEMR\Modules\ClinicalCopilot\Service\CacheService;
use OpenEMR\Modules\ClinicalCopilot\Service\CopilotOrchestrator;
use OpenEMR\Modules\ClinicalCopilot\Service\PatientDataPrefetcher;
use OpenEMR\Modules\ClinicalCopilot\Service\ToolExecutor;
use OpenEMR\Modules\ClinicalCopilot\Service\VerificationService;
use PHPUnit\Framework\TestCase;

final class CopilotOrchestratorTest extends TestCase
{
    private function buildOrchestrator(array $llmResponse): CopilotOrchestrator
    {
        $mockConfig = $this->createMock(CopilotConfig::class);
        $mockConfig->method('isLlmEnabled')->willReturn(true);
        $mockConfig->method('hasAnthropicCredentials')->willReturn(true);
        $mockConfig->method('getAnthropicModel')->willReturn('claude-haiku-4-5-20251001');
        $mockConfig->method('isLangFuseEnabled')->willReturn(false);
        $mockConfig->method('isLangSmithEnabled')->willReturn(false);
        $mockConfig->method('getLangSmithApiKey')->willReturn('');

        $mockClient = $this->createMock(AnthropicClient::class);
        $mockClient->method('createMessage')->willReturn($llmResponse);

        $mockExecutor = $this->createMock(ToolExecutor::class);
        $mockExecutor->method('executeOne')->willReturn(['entries' => [['drug' => 'Metformin', 'dosage' => '1000mg']]]);

        $mockCache = $this->createMock(CacheService::class);
        $mockCache->method('get')->willReturn(null);

        $prefetcher = new PatientDataPrefetcher($mockExecutor, $mockCache);

        return new CopilotOrchestrator(
            config: $mockConfig,
            anthropicClient: $mockClient,
            prefetcher: $prefetcher,
            verificationService: new VerificationService(),
        );
    }

    public function testSingleCallReturnsLlmResponseWithCitations(): void
    {
        $orchestrator = $this->buildOrchestrator([
            'content' => [
                ['type' => 'text', 'text' => 'The patient is taking Metformin 1000mg [medications].'],
            ],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 500, 'output_tokens' => 50],
        ]);

        $result = $orchestrator->processMessage('patient-uuid', 'What medications?');

        $this->assertStringContainsString('Metformin', $result['content']);
        $this->assertSame('passed', $result['verification']['status']);
        $this->assertNotEmpty($result['tool_calls']);
        $this->assertSame('llm_citation', $result['tool_calls'][0]['source']);
    }

    public function testDeterministicFallbackWhenLlmDisabled(): void
    {
        $mockConfig = $this->createMock(CopilotConfig::class);
        $mockConfig->method('isLlmEnabled')->willReturn(false);
        $mockConfig->method('hasAnthropicCredentials')->willReturn(false);
        $mockConfig->method('isLangFuseEnabled')->willReturn(false);
        $mockConfig->method('isLangSmithEnabled')->willReturn(false);
        $mockConfig->method('getLangSmithApiKey')->willReturn('');

        $mockExecutor = $this->createMock(ToolExecutor::class);
        $mockExecutor->method('executeOne')->willReturn(['entries' => [['drug' => 'Aspirin', 'dosage' => '81mg']]]);

        $mockCache = $this->createMock(CacheService::class);
        $mockCache->method('get')->willReturn(null);

        $prefetcher = new PatientDataPrefetcher($mockExecutor, $mockCache);

        $orchestrator = new CopilotOrchestrator(
            config: $mockConfig,
            prefetcher: $prefetcher,
        );

        $result = $orchestrator->processMessage('patient-uuid', 'Show me everything');

        $this->assertStringContainsString('Aspirin', $result['content']);
        $this->assertSame('deterministic', $result['metadata']['model']);
    }

    public function testRefusalBlocksOutOfScopeQueries(): void
    {
        $orchestrator = $this->buildOrchestrator([]);

        $result = $orchestrator->processMessage('patient-uuid', 'What is the weather today?');

        $this->assertStringContainsString('Clinical Co-Pilot', $result['content']);
        $this->assertSame('passed', $result['verification']['status']);
    }

    public function testResponseBlockedWhenVerificationFails(): void
    {
        // LLM hallucinates a value not in the tool data
        $orchestrator = $this->buildOrchestrator([
            'content' => [
                ['type' => 'text', 'text' => 'The patient HbA1c is 14.5% [labs] which is extremely high.'],
            ],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 500, 'output_tokens' => 50],
        ]);

        $result = $orchestrator->processMessage('patient-uuid', 'What is HbA1c?');

        // 14.5 doesn't exist in mock data (only Metformin entries) → verification fails
        $this->assertSame('failed', $result['verification']['status']);
        $this->assertStringContainsString('Verification failed', $result['content']);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `cd interface/modules/custom_modules/oe-module-clinical-copilot && php vendor/bin/phpunit tests/unit/CopilotOrchestratorTest.php`
Expected: FAIL — constructor signature doesn't match new parameters

- [ ] **Step 3: Rewrite CopilotOrchestrator**

Replace `src/Service/CopilotOrchestrator.php`:

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;
use OpenEMR\Modules\ClinicalCopilot\Observability\LangFuseTracer;
use OpenEMR\Modules\ClinicalCopilot\Observability\LangSmithTracer;
use OpenEMR\Modules\ClinicalCopilot\Observability\RunType;
use OpenEMR\Modules\ClinicalCopilot\Observability\TracerInterface;
use OpenEMR\Modules\ClinicalCopilot\Observability\UseCaseClassifier;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class CopilotOrchestrator
{
    private readonly TracerInterface $tracer;

    public function __construct(
        private readonly CopilotConfig $config = new CopilotConfig(),
        private readonly AnthropicClient $anthropicClient = new AnthropicClient(),
        private readonly PatientDataPrefetcher $prefetcher = new PatientDataPrefetcher(),
        private readonly PatientDataFormatter $dataFormatter = new PatientDataFormatter(),
        private readonly CitationParser $citationParser = new CitationParser(),
        private readonly VerificationService $verificationService = new VerificationService(),
        private readonly RefusalClassifier $refusalClassifier = new RefusalClassifier(),
        private readonly ResponseFormatter $responseFormatter = new ResponseFormatter(),
        private readonly LoggerInterface $logger = new NullLogger(),
        ?TracerInterface $tracer = null,
    ) {
        $this->tracer = $tracer ?? $this->createDefaultTracer();
    }

    private function createDefaultTracer(): TracerInterface
    {
        if ($this->config->isLangFuseEnabled()) {
            return new LangFuseTracer($this->config);
        }

        return new LangSmithTracer($this->config);
    }

    /**
     * @param array<string, mixed>      $requestMetadata
     * @param list<array<string, mixed>> $conversationHistory
     * @return array<string, mixed>
     */
    public function processMessage(
        string $patientUuid,
        string $message,
        array $requestMetadata = [],
        bool $forceDeterministic = false,
        array $conversationHistory = [],
    ): array {
        $t0 = microtime(true);

        $environment = isset($requestMetadata['environment']) && is_string($requestMetadata['environment'])
            ? $requestMetadata['environment']
            : (getenv('APP_ENV') ?: 'development');

        $useCase = UseCaseClassifier::classify($message);
        $tags = ['use_case:' . $useCase, 'env:' . $environment];

        $parentRunId = $this->tracer->startRun(
            'copilot_request',
            RunType::Chain,
            [
                'message_length' => strlen($message),
                'history_turns'  => count($conversationHistory),
                'use_case'       => $useCase,
            ],
            $requestMetadata,
            null,
            $tags,
        );

        // ── Refusal classifier ─────────────────────────────────────────────
        if (!$forceDeterministic && $this->refusalClassifier->isOutOfScope($message)) {
            $latencyMs = (int) round((microtime(true) - $t0) * 1000);
            $this->tracer->endRun($parentRunId, [
                'outcome'    => 'refused_out_of_scope',
                'latency_ms' => $latencyMs,
            ]);
            return [
                'content'      => "I'm a Clinical Co-Pilot and can only help with questions about this patient's medical record — such as medications, lab results, diagnoses, vital signs, or visit history. Please ask a clinical question.",
                'citations'    => [],
                'tool_results' => [],
                'tool_calls'   => [],
                'verification' => ['status' => 'passed', 'claims_verified' => 0, 'claims_flagged' => 0],
                'metadata'     => ['model' => 'refusal', 'tool_count' => 0, 'latency_ms' => $latencyMs],
            ];
        }

        // ── Pre-fetch all clinical data ────────────────────────────────────
        $fetchRunId = $this->tracer->startRun(
            'patient_data_fetch',
            RunType::Tool,
            ['strategy' => 'prefetch_all'],
            [],
            $parentRunId !== '' ? $parentRunId : null,
        );

        $toolResults = $this->prefetcher->fetchAll($patientUuid);

        $this->tracer->endRun($fetchRunId, [
            'tools_fetched' => count($toolResults),
            'tools_with_data' => count(array_filter($toolResults, static fn (array $r): bool => !isset($r['error']))),
        ]);

        // ── LLM single-call path ──────────────────────────────────────────
        if (!$forceDeterministic && $this->config->isLlmEnabled() && $this->config->hasAnthropicCredentials()) {
            $result = $this->processWithLlm($toolResults, $message, $conversationHistory, $t0, $parentRunId);
            if ($result !== null) {
                return $result;
            }
        }

        // ── Deterministic fallback ─────────────────────────────────────────
        return $this->processDeterministic($toolResults, $t0, $parentRunId);
    }

    /**
     * @param array<string, array<string, mixed>> $toolResults
     * @param list<array<string, mixed>>           $conversationHistory
     * @return array<string, mixed>|null
     */
    private function processWithLlm(
        array $toolResults,
        string $message,
        array $conversationHistory,
        float $t0,
        string $parentRunId,
    ): ?array {
        $dataBlock = $this->dataFormatter->format($toolResults);
        $system = $this->buildSystemPrompt() . "\n\n" . $dataBlock;

        $messages = $this->buildMessageHistory($conversationHistory);
        $messages[] = ['role' => 'user', 'content' => $message];

        $modelName = $this->config->getAnthropicModel();

        $llmRunId = $this->tracer->startRun(
            'llm_inference',
            RunType::Llm,
            ['model' => $modelName, 'message_count' => count($messages)],
            ['ls_model_name' => $modelName, 'ls_provider' => 'anthropic'],
            $parentRunId !== '' ? $parentRunId : null,
        );

        $r = $this->anthropicClient->createMessage($system, $messages, []);

        $usageMetadata = isset($r['usage']) && is_array($r['usage']) ? [
            'input_tokens'  => $r['usage']['input_tokens'] ?? 0,
            'output_tokens' => $r['usage']['output_tokens'] ?? 0,
            'total_tokens'  => ($r['usage']['input_tokens'] ?? 0) + ($r['usage']['output_tokens'] ?? 0),
        ] : null;

        $this->tracer->endRun($llmRunId, [
            'stop_reason' => $r['stop_reason'] ?? 'unknown',
        ], $usageMetadata, ['ls_model_name' => $modelName, 'ls_provider' => 'anthropic']);

        if (isset($r['error'])) {
            $this->logger->warning('LLM call failed, falling back to deterministic', ['error' => $r['error']]);
            return null;
        }

        $contentBlocks = $r['content'] ?? [];
        $text = $this->extractTextBlocks(is_array($contentBlocks) ? $contentBlocks : []);

        if ($text === '') {
            return null;
        }

        // ── Parse citations ────────────────────────────────────────────────
        $citationResult = $this->citationParser->parse($text);

        // ── Verification ───────────────────────────────────────────────────
        $verifyRunId = $this->tracer->startRun(
            'verification',
            RunType::Chain,
            ['content_length' => strlen($text), 'cited_sections' => $citationResult->sections],
            [],
            $parentRunId !== '' ? $parentRunId : null,
        );

        $verification = $this->verificationService->verify([
            'content'         => $text,
            'cited_sections'  => $citationResult->sections,
            'tool_results'    => $toolResults,
            'tool_calls'      => $citationResult->toolCalls,
        ]);

        $this->tracer->endRun($verifyRunId, [
            'status'          => $verification['status'] ?? 'unknown',
            'claims_verified' => $verification['claims_verified'] ?? 0,
            'claims_flagged'  => $verification['claims_flagged'] ?? 0,
        ]);

        // ── Assemble response ──────────────────────────────────────────────
        $verificationStatus = (string) ($verification['status'] ?? 'passed');
        $latencyMs = (int) round((microtime(true) - $t0) * 1000);

        if ($verificationStatus === 'failed') {
            $content = '⚠ Verification failed — this response contained claims that could not be confirmed against the source data and has been blocked. Please review the patient chart directly.';
            $citations = [];
            $toolResults = [];
        } else {
            $content = $citationResult->cleanContent;
            $citations = $verification['citations'] ?? [];
        }

        $totalInput = (int) ($usageMetadata['input_tokens'] ?? 0);
        $totalOutput = (int) ($usageMetadata['output_tokens'] ?? 0);

        $result = [
            'content'      => $content,
            'citations'    => $citations,
            'tool_results' => $toolResults,
            'tool_calls'   => $citationResult->toolCalls,
            'verification' => [
                'status'          => $verificationStatus,
                'claims_verified' => $verification['claims_verified'] ?? 0,
                'claims_flagged'  => $verification['claims_flagged'] ?? 0,
            ],
            'metadata' => [
                'model'         => $modelName,
                'tool_count'    => count($citationResult->toolNames),
                'latency_ms'    => $latencyMs,
                'tokens_input'  => $totalInput > 0 ? $totalInput : null,
                'tokens_output' => $totalOutput > 0 ? $totalOutput : null,
                'tokens_total'  => ($totalInput + $totalOutput) > 0 ? ($totalInput + $totalOutput) : null,
            ],
        ];

        $this->tracer->endRun($parentRunId, [
            'outcome'    => $verificationStatus === 'failed' ? 'blocked_by_verification' : 'success',
            'model'      => $modelName,
            'tool_count' => count($citationResult->toolNames),
            'latency_ms' => $latencyMs,
        ]);

        return $result;
    }

    /**
     * @param array<string, array<string, mixed>> $toolResults
     * @return array<string, mixed>
     */
    private function processDeterministic(array $toolResults, float $t0, string $parentRunId): array
    {
        $content = $this->responseFormatter->buildContent($toolResults, $parentRunId);
        $latencyMs = (int) round((microtime(true) - $t0) * 1000);

        $toolCalls = [];
        $index = 1;
        foreach (array_keys($toolResults) as $name) {
            if (!isset($toolResults[$name]['error'])) {
                $toolCalls[] = [
                    'id'     => 'det_' . $index,
                    'name'   => $name,
                    'source' => 'deterministic',
                ];
                $index++;
            }
        }

        $this->tracer->endRun($parentRunId, [
            'outcome'    => 'success',
            'model'      => 'deterministic',
            'tool_count' => count($toolCalls),
            'latency_ms' => $latencyMs,
        ]);

        return [
            'content'      => $content,
            'citations'    => [],
            'tool_results' => $toolResults,
            'tool_calls'   => $toolCalls,
            'verification' => ['status' => 'passed', 'claims_verified' => 0, 'claims_flagged' => 0],
            'metadata'     => [
                'model'      => 'deterministic',
                'tool_count' => count($toolCalls),
                'latency_ms' => $latencyMs,
            ],
        ];
    }

    private function buildSystemPrompt(): string
    {
        return <<<'TXT'
You are Clinical Co-Pilot inside OpenEMR. The patient's clinical data is provided below in labeled sections. Use ONLY data from these sections to answer the user's question.

INSTRUCTIONS:
- Reference only sections relevant to the query. Ignore irrelevant sections.
- Never invent, guess, or extrapolate clinical facts beyond what is provided.
- Do not diagnose, prescribe, or make treatment decisions.
- If the data does not contain enough information to answer, say so.
- Keep answers concise and well-organised.

CITATION RULES:
- When you reference data from a section, cite it inline using the section tag.
  Example: "Metformin 1000mg BID [medications]" or "HbA1c 7.2% [labs]"
- You may cite multiple sections in one response.
- Only cite sections you actually used.

DATA PRESENTATION RULES:
- Present lab values, vitals, and findings factually with reference ranges.
- Do NOT add urgency language such as "requires immediate attention", "critically elevated", "dangerously low", or similar phrases.
- Do NOT use diagnostic or judgement adjectives such as "concerning", "worrying", "alarming", "significant", "serious", or "remarkable". State objective facts only.
- Do NOT characterise findings as normal or abnormal beyond stating whether a value falls inside or outside the reference range.
- Do NOT include a "Clinical Note" or "Assessment" section. The clinician interprets.
- State direction and magnitude of trends only (e.g. "Creatinine: 1.9 → 2.1 → 2.3 mg/dL over six months"), not what the trend might mean.
TXT;
    }

    /**
     * @param list<array<string, mixed>> $conversationHistory
     * @return list<array{role: string, content: string}>
     */
    private function buildMessageHistory(array $conversationHistory): array
    {
        $formatted = [];
        foreach ($conversationHistory as $msg) {
            $role    = (string) ($msg['role'] ?? '');
            $content = (string) ($msg['content'] ?? '');
            if (in_array($role, ['user', 'assistant'], true) && $content !== '') {
                $formatted[] = ['role' => $role, 'content' => $content];
            }
        }

        if (count($formatted) > 10) {
            $formatted = array_slice($formatted, -10);
        }

        return $formatted;
    }

    /**
     * @param list<array<string, mixed>> $blocks
     */
    private function extractTextBlocks(array $blocks): string
    {
        $parts = [];
        foreach ($blocks as $block) {
            if (($block['type'] ?? '') === 'text' && isset($block['text'])) {
                $parts[] = (string) $block['text'];
            }
        }

        return trim(implode("\n", $parts));
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `cd interface/modules/custom_modules/oe-module-clinical-copilot && php vendor/bin/phpunit tests/unit/CopilotOrchestratorTest.php`
Expected: 4 tests, all PASS

- [ ] **Step 5: Run all existing tests to check for regressions**

Run: `cd interface/modules/custom_modules/oe-module-clinical-copilot && php vendor/bin/phpunit tests/unit/`
Expected: All tests pass. Some tests may need minor updates if they reference removed classes.

- [ ] **Step 6: Commit**

```bash
git add interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/CopilotOrchestrator.php interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/CopilotOrchestratorTest.php
git commit -m "refactor(copilot): rewrite orchestrator to single-call fat-context architecture"
```

---

### Task 6: Remove Dead Code

**Files:**
- Delete: `interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/DrugInteractionService.php`
- Delete: `interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/ToolSpecRegistry.php`

- [ ] **Step 1: Verify no remaining references to deleted classes**

Run:
```bash
cd interface/modules/custom_modules/oe-module-clinical-copilot
grep -r "DrugInteractionService" src/ tests/ --include="*.php" -l
grep -r "ToolSpecRegistry" src/ tests/ --include="*.php" -l
```

Expected: Only the files being deleted (and possibly old test files). If other files reference them, update those first.

- [ ] **Step 2: Delete the files**

```bash
rm interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/DrugInteractionService.php
rm interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/ToolSpecRegistry.php
```

- [ ] **Step 3: Run all tests to confirm nothing breaks**

Run: `cd interface/modules/custom_modules/oe-module-clinical-copilot && php vendor/bin/phpunit tests/unit/`
Expected: All PASS

- [ ] **Step 4: Commit**

```bash
git add -A interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/DrugInteractionService.php interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/ToolSpecRegistry.php
git commit -m "refactor(copilot): remove DrugInteractionService and ToolSpecRegistry (dead code)"
```

---

### Task 7: Update CacheService TTL

**Files:**
- Modify: `interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/CacheService.php`

- [ ] **Step 1: Change TTL from 600 to 120 seconds**

In `src/Service/CacheService.php`, line 13, change:

```php
private const TTL_SECONDS = 600;
```

to:

```php
private const TTL_SECONDS = 120;
```

- [ ] **Step 2: Run tests**

Run: `cd interface/modules/custom_modules/oe-module-clinical-copilot && php vendor/bin/phpunit tests/unit/`
Expected: All PASS

- [ ] **Step 3: Commit**

```bash
git add interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/CacheService.php
git commit -m "perf(copilot): reduce cache TTL to 120s for fresher clinical data"
```

---

### Task 8: End-to-End Smoke Test

- [ ] **Step 1: Run full test suite**

Run: `cd interface/modules/custom_modules/oe-module-clinical-copilot && php vendor/bin/phpunit tests/unit/`
Expected: All tests pass, no errors

- [ ] **Step 2: Run PHPStan**

Run: `composer phpstan -- --filter interface/modules/custom_modules/oe-module-clinical-copilot/`
Expected: No new errors (or fix any that appear)

- [ ] **Step 3: Manual verification (if local Docker is running)**

```bash
curl -s -X POST http://localhost:8300/interface/modules/custom_modules/oe-module-clinical-copilot/api/chat \
  -H 'Content-Type: application/json' \
  -d '{"patient_uuid":"test-uuid","message":"What medications is this patient on?"}' | jq .metadata.latency_ms
```

Expected: Value < 8000 (under 8 seconds)

- [ ] **Step 4: Final commit (if any fixes were needed)**

```bash
git add -A
git commit -m "fix(copilot): address PHPStan/test issues from fat-context refactor"
```
