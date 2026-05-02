<?php

declare(strict_types=1);

/**
 * Drug interaction assessment service.
 *
 * Uses the Anthropic API with a tightly constrained pharmacology prompt to
 * identify well-established drug-drug interactions between a queried
 * medication and the patient's current medication list.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Modules\ClinicalCopilot\Service;

use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class DrugInteractionService
{
    public function __construct(
        private readonly ClinicalDataService $clinicalDataService = new ClinicalDataService(),
        private readonly AnthropicClient $anthropicClient = new AnthropicClient(),
        private readonly CopilotConfig $config = new CopilotConfig(),
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * @param bool $forceLlm When true (LLM tool-use path), bypass the isLlmEnabled()
     *                       guard and always attempt the pharmacology assessment via LLM.
     * @return array<string, mixed>
     */
    public function check(string $drugName, string $patientUuid, bool $forceLlm = false): array
    {
        $drugName = trim($drugName);
        if ($drugName === '') {
            return [
                'queried_drug' => '',
                'error' => 'empty_drug',
                'message' => 'No drug name was provided. Please specify a medication to check.',
            ];
        }

        $medResult = $this->clinicalDataService->getActiveMedications($patientUuid);
        $entries = $medResult['entries'] ?? [];
        if (!is_array($entries) || $entries === []) {
            return [
                'queried_drug' => $drugName,
                'current_medications' => [],
                'interactions' => [],
                'no_interaction' => [],
                'source' => 'no_medications',
            ];
        }

        $currentDrugs = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $drug = trim((string) ($entry['drug'] ?? ''));
            if ($drug !== '') {
                $currentDrugs[] = $drug;
            }
        }

        if ($currentDrugs === []) {
            return [
                'queried_drug' => $drugName,
                'current_medications' => [],
                'interactions' => [],
                'no_interaction' => [],
                'source' => 'no_medications',
            ];
        }

        // Use LLM when: explicitly forced (called from the LLM tool-use loop),
        // or when LLM is enabled and credentials are present.
        $useLlm = $forceLlm
            ? $this->config->hasAnthropicCredentials()
            : ($this->config->isLlmEnabled() && $this->config->hasAnthropicCredentials());

        if (!$useLlm) {
            $this->logger->info('Drug interaction LLM skipped, using deterministic fallback', [
                'force_llm' => $forceLlm,
                'has_credentials' => $this->config->hasAnthropicCredentials(),
                'llm_enabled' => $this->config->isLlmEnabled(),
            ]);
            return $this->deterministicFallback($drugName, $currentDrugs);
        }

        $result = $this->assessWithLlm($drugName, $currentDrugs);

        // Fall back to deterministic only if the LLM call itself failed
        if (($result['source'] ?? '') === 'llm_error' || ($result['source'] ?? '') === 'llm_parse_error') {
            $this->logger->warning('Drug interaction LLM assessment failed, using deterministic fallback', [
                'source' => $result['source'] ?? 'unknown',
                'drug' => $drugName,
            ]);
            return $this->deterministicFallback($drugName, $currentDrugs);
        }

        return $result;
    }

    /**
     * When the LLM is unavailable, return the patient's current medication list
     * so the clinician can perform a manual interaction check.
     *
     * @param list<string> $currentDrugs
     * @return array<string, mixed>
     */
    private function deterministicFallback(string $drugName, array $currentDrugs): array
    {
        return [
            'queried_drug' => $drugName,
            'current_medications' => $currentDrugs,
            'interactions' => [],
            'no_interaction' => [],
            'source' => 'deterministic_fallback',
        ];
    }

    /**
     * @param list<string> $currentDrugs
     * @return array<string, mixed>
     */
    private function assessWithLlm(string $drugName, array $currentDrugs): array
    {
        $drugList = implode("\n", array_map(
            static fn(string $d, int $i): string => ($i + 1) . '. ' . $d,
            $currentDrugs,
            array_keys($currentDrugs),
        ));

        $system = <<<'TXT'
You are a clinical pharmacology reference assistant. Your role is to identify well-established drug-drug interactions based on standard pharmacology references (FDA prescribing information, Lexicomp, Micromedex, clinical pharmacology textbooks).

STRICT RULES:
1. Only report interactions that are well-documented and clinically established.
2. Do NOT guess, speculate, or infer possible interactions from mechanism alone.
3. If you are uncertain whether an interaction exists, list the drug under "uncertain" — do not fabricate an interaction.
4. Rate severity as: "major" (potentially life-threatening or requiring intervention), "moderate" (may require monitoring or dose adjustment), or "minor" (minimal clinical significance).
5. Keep descriptions factual and concise. Reference the pharmacological mechanism.
6. Respond ONLY with valid JSON matching the schema below. No markdown, no commentary outside the JSON.
TXT;

        $prompt = <<<TXT
The patient is currently taking these medications:
{$drugList}

The clinician wants to check for interactions with: {$drugName}

Respond with this exact JSON structure:
{
  "queried_drug_recognized": true,
  "interactions": [
    {
      "current_drug": "Name of the current medication",
      "severity": "major|moderate|minor",
      "description": "Brief clinical description of the interaction mechanism and risk",
      "recommendation": "Actionable clinical recommendation"
    }
  ],
  "no_interaction": ["Drug names with no known clinically significant interaction"],
  "uncertain": ["Drug names where interaction status is unclear from standard references"]
}

Set "queried_drug_recognized" to false if the queried drug name is not a recognized medication.
TXT;

        $messages = [['role' => 'user', 'content' => $prompt]];
        $response = $this->anthropicClient->createMessage(
            $system,
            $messages,
            [],
            maxTokens: 1024,
            model: $this->config->getDrugInteractionModel(),
        );

        if (isset($response['error'])) {
            return [
                'queried_drug' => $drugName,
                'current_medications' => $currentDrugs,
                'interactions' => [],
                'no_interaction' => [],
                'source' => 'llm_error',
                'message' => 'Unable to check interactions at this time. Please verify manually.',
            ];
        }

        $text = $this->extractText($response);
        $parsed = $this->parseJsonResponse($text);

        if ($parsed === null) {
            return [
                'queried_drug' => $drugName,
                'current_medications' => $currentDrugs,
                'interactions' => [],
                'no_interaction' => [],
                'source' => 'llm_parse_error',
                'message' => 'Unable to parse interaction assessment. Please verify manually.',
            ];
        }

        if (($parsed['queried_drug_recognized'] ?? true) === false) {
            return [
                'queried_drug' => $drugName,
                'current_medications' => $currentDrugs,
                'interactions' => [],
                'no_interaction' => [],
                'source' => 'drug_not_recognized',
            ];
        }

        return [
            'queried_drug' => $drugName,
            'current_medications' => $currentDrugs,
            'interactions' => $this->normalizeInteractions($parsed['interactions'] ?? []),
            'no_interaction' => is_array($parsed['no_interaction'] ?? null) ? array_values($parsed['no_interaction']) : [],
            'uncertain' => is_array($parsed['uncertain'] ?? null) ? array_values($parsed['uncertain']) : [],
            'source' => 'llm_assessment',
            'disclaimer' => 'Based on established drug interaction references. Always verify with clinical judgment and current prescribing information.',
        ];
    }

    /**
     * @param array<string, mixed> $response
     */
    private function extractText(array $response): string
    {
        $content = $response['content'] ?? [];
        if (!is_array($content)) {
            return '';
        }
        $parts = [];
        foreach ($content as $block) {
            if (is_array($block) && ($block['type'] ?? '') === 'text') {
                $parts[] = (string) ($block['text'] ?? '');
            }
        }
        return trim(implode('', $parts));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parseJsonResponse(string $text): ?array
    {
        $decoded = json_decode($text, true);
        if (is_array($decoded)) {
            return $decoded;
        }
        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/s', $text, $matches)) {
            $decoded = json_decode($matches[1], true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start !== false && $end !== false && $end > $start) {
            $decoded = json_decode(substr($text, $start, $end - $start + 1), true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return null;
    }

    /**
     * @return list<array{current_drug: string, severity: string, description: string, recommendation: string}>
     */
    private function normalizeInteractions(mixed $interactions): array
    {
        if (!is_array($interactions)) {
            return [];
        }
        $validSeverities = ['major', 'moderate', 'minor'];
        $normalized = [];
        foreach ($interactions as $i) {
            if (!is_array($i)) {
                continue;
            }
            $severity = strtolower(trim((string) ($i['severity'] ?? '')));
            if (!in_array($severity, $validSeverities, true)) {
                $severity = 'moderate';
            }
            $normalized[] = [
                'current_drug' => trim((string) ($i['current_drug'] ?? 'Unknown')),
                'severity' => $severity,
                'description' => trim((string) ($i['description'] ?? '')),
                'recommendation' => trim((string) ($i['recommendation'] ?? '')),
            ];
        }
        usort($normalized, static function (array $a, array $b): int {
            $order = ['major' => 0, 'moderate' => 1, 'minor' => 2];
            return ($order[$a['severity']] ?? 1) <=> ($order[$b['severity']] ?? 1);
        });
        return $normalized;
    }
}
