<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;
use OpenEMR\Modules\ClinicalCopilot\Observability\LangSmithTracer;

final class CopilotOrchestrator
{
    public function __construct(
        private readonly ToolExecutor $toolExecutor = new ToolExecutor(),
        private readonly VerificationService $verificationService = new VerificationService(),
        private readonly CopilotConfig $config = new CopilotConfig(),
        private readonly LangSmithTracer $tracer = new LangSmithTracer(),
        private readonly AnthropicClient $anthropicClient = new AnthropicClient(),
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function processMessage(string $patientUuid, string $message): array
    {
        $t0 = microtime(true);
        if ($this->config->isLlmEnabled() && $this->config->hasAnthropicCredentials()) {
            $llmResult = $this->processWithLlm($patientUuid, $message, $t0);
            if ($llmResult !== null) {
                return $llmResult;
            }
        }

        return $this->processDeterministic($patientUuid, $message, $t0);
    }

    /**
     * @return array<string, mixed>|null null => fall back to deterministic path
     */
    private function processWithLlm(string $patientUuid, string $message, float $t0): ?array
    {
        $system = $this->buildSystemPrompt();
        $tools = $this->anthropicToolSpecs();
        $messages = [
            [
                'role' => 'user',
                'content' => $message,
            ],
        ];

        $allToolResults = [];
        /** @var list<array<string, mixed>> $allToolCallRecords */
        $allToolCallRecords = [];
        $maxIter = max(1, min(20, $this->config->getMaxToolIterations()));
        $iteration = 0;

        while ($iteration < $maxIter) {
            $iteration++;
            $r = $this->anthropicClient->createMessage($system, $messages, $tools);
            if (isset($r['error'])) {
                if ($iteration === 1) {
                    return null;
                }
                break;
            }

            /** @var list<array<string, mixed>> $contentBlocks */
            $contentBlocks = $r['content'] ?? [];

            if (!$this->contentBlocksHaveToolUse($contentBlocks)) {
                $text = $this->extractTextBlocks($contentBlocks);
                $payload = [
                    'content' => $text !== '' ? $text : 'No response generated.',
                    'citations' => $this->buildCitations($allToolResults),
                    'tool_results' => $allToolResults,
                    'tool_calls' => $allToolCallRecords,
                ];
                $verification = $this->verificationService->verify($payload);

                return $this->finalizeResponse($payload, $verification, count($allToolResults), $this->config->getAnthropicModel(), $t0);
            }

            $toolResultContent = [];
            foreach ($contentBlocks as $block) {
                if (($block['type'] ?? '') !== 'tool_use') {
                    continue;
                }
                $toolUseId = (string) ($block['id'] ?? '');
                $toolName = (string) ($block['name'] ?? '');
                if ($toolUseId === '' || $toolName === '') {
                    continue;
                }
                $allToolCallRecords[] = [
                    'id' => $toolUseId,
                    'name' => $toolName,
                    'input' => $block['input'] ?? new \stdClass(),
                ];
                $out = $this->toolExecutor->executeOne($patientUuid, $toolName);
                $allToolResults[$toolName] = $out;
                $encoded = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
                $toolResultContent[] = [
                    'type' => 'tool_result',
                    'tool_use_id' => $toolUseId,
                    'content' => $encoded !== false ? $encoded : '{}',
                ];
            }

            if ($toolResultContent === []) {
                $text = $this->extractTextBlocks($contentBlocks);
                $payload = [
                    'content' => $text !== '' ? $text : 'No tool calls could be executed.',
                    'citations' => $this->buildCitations($allToolResults),
                    'tool_results' => $allToolResults,
                    'tool_calls' => $allToolCallRecords,
                ];
                $verification = $this->verificationService->verify($payload);

                return $this->finalizeResponse($payload, $verification, count($allToolResults), $this->config->getAnthropicModel(), $t0);
            }

            $messages[] = [
                'role' => 'assistant',
                'content' => $contentBlocks,
            ];
            $messages[] = [
                'role' => 'user',
                'content' => $toolResultContent,
            ];
        }

        $content = $this->buildContent($allToolResults);
        $payload = [
            'content' => $content,
            'citations' => $this->buildCitations($allToolResults),
            'tool_results' => $allToolResults,
            'tool_calls' => $allToolCallRecords,
        ];
        $verification = $this->verificationService->verify($payload);

        return $this->finalizeResponse($payload, $verification, count($allToolResults), 'anthropic-truncated', $t0);
    }

    /**
     * @param list<array<string, mixed>> $blocks
     */
    private function contentBlocksHaveToolUse(array $blocks): bool
    {
        foreach ($blocks as $block) {
            if (($block['type'] ?? '') === 'tool_use') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function finalizeResponse(array $payload, array $verification, int $toolCount, string $modelLabel, float $t0): array
    {
        $latencyMs = (int) round((microtime(true) - $t0) * 1000);
        $this->tracer->trace('copilot_request', [
            'tool_count' => $toolCount,
            'verification_status' => $verification['status'] ?? 'unknown',
            'timeout_ms' => $this->config->getResponseTimeoutMs(),
            'llm' => $modelLabel,
            'latency_ms' => $latencyMs,
        ]);

        return [
            'content' => $payload['content'],
            'citations' => $payload['citations'],
            'tool_results' => $payload['tool_results'] ?? [],
            'tool_calls' => $payload['tool_calls'] ?? [],
            'verification' => $verification,
            'metadata' => [
                'model' => $modelLabel,
                'tool_count' => $toolCount,
                'latency_ms' => $latencyMs,
            ],
        ];
    }

    private function buildSystemPrompt(): string
    {
        return <<<'TXT'
You are Clinical Co-Pilot inside OpenEMR. Use tools to read patient data only; never invent clinical facts.
If a tool is unavailable, say so briefly. Do not diagnose or prescribe. Keep answers concise and actionable.
TXT;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function anthropicToolSpecs(): array
    {
        $emptyProps = new \stdClass();
        $mk = static function (string $name, string $description) use ($emptyProps): array {
            return [
                'name' => $name,
                'description' => $description,
                'input_schema' => [
                    'type' => 'object',
                    'properties' => $emptyProps,
                    'required' => [],
                ],
            ];
        };

        return [
            $mk('get_patient_demographics', 'Patient demographics and identifiers.'),
            $mk('get_active_medications', 'Active medication list (deduplicated at service layer).'),
            $mk('get_problem_list', 'Active problem / diagnosis list.'),
            $mk('get_allergies', 'Allergy list.'),
            $mk('get_recent_labs', 'Recent laboratory observations.'),
            $mk('get_vital_signs', 'Vital signs history.'),
            $mk('get_encounter_history', 'Recent encounters.'),
            $mk('get_immunizations', 'Immunization history.'),
            $mk('get_preventive_care_gaps', 'Preventive care gap summary (rule-based).'),
        ];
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

    /**
     * @return array<string, mixed>
     */
    private function processDeterministic(string $patientUuid, string $message, float $t0): array
    {
        $toolNames = $this->pickTools($message);
        $toolResults = $this->toolExecutor->execute($patientUuid, $toolNames);

        $content = $this->buildContent($toolResults);
        /** @var list<array<string, mixed>> $toolCalls */
        $toolCalls = [];
        foreach ($toolNames as $name) {
            $toolCalls[] = [
                'name' => $name,
                'source' => 'deterministic',
            ];
        }
        $payload = [
            'content' => $content,
            'citations' => $this->buildCitations($toolResults),
            'tool_results' => $toolResults,
            'tool_calls' => $toolCalls,
        ];
        $verification = $this->verificationService->verify($payload);

        return $this->finalizeResponse($payload, $verification, count($toolNames), 'deterministic', $t0);
    }

    /**
     * @return list<string>
     */
    private function pickTools(string $message): array
    {
        $n = strtolower($message);

        // Full briefing
        if (str_contains($n, 'brief')) {
            return [
                'get_patient_demographics',
                'get_active_medications',
                'get_problem_list',
                'get_allergies',
                'get_recent_labs',
                'get_vital_signs',
                'get_encounter_history',
                'get_preventive_care_gaps',
            ];
        }

        // Visit / encounter questions
        if (str_contains($n, 'visit') || str_contains($n, 'encounter') || str_contains($n, 'last time') || str_contains($n, 'discuss') || str_contains($n, 'seen in')) {
            return ['get_encounter_history'];
        }

        // Medication questions
        if (str_contains($n, 'medication') || str_contains($n, 'prescription') || str_contains($n, 'drug') || str_contains($n, 'interaction')) {
            return ['get_active_medications'];
        }

        // Lab questions
        if (str_contains($n, 'lab') || str_contains($n, 'a1c') || str_contains($n, 'abnormal') || str_contains($n, 'result')) {
            return ['get_recent_labs'];
        }

        // Allergy questions
        if (str_contains($n, 'allerg')) {
            return ['get_allergies'];
        }

        // Vital signs
        if (str_contains($n, 'vital') || str_contains($n, 'blood pressure') || str_contains($n, 'bp') || str_contains($n, 'weight') || str_contains($n, 'bmi')) {
            return ['get_vital_signs'];
        }

        // Problem list
        if (str_contains($n, 'problem') || str_contains($n, 'diagnosis') || str_contains($n, 'condition')) {
            return ['get_problem_list'];
        }

        // Immunizations
        if (str_contains($n, 'immuniz') || str_contains($n, 'vaccin')) {
            return ['get_immunizations'];
        }

        // Preventive care
        if (str_contains($n, 'due') || str_contains($n, 'preventive') || str_contains($n, 'screening') || str_contains($n, 'overdue')) {
            return ['get_preventive_care_gaps'];
        }

        // Default fallback
        return [
            'get_patient_demographics',
            'get_active_medications',
            'get_recent_labs',
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $toolResults
     */
    private function buildContent(array $toolResults): string
    {
        $sections = [];
        foreach ($toolResults as $toolName => $result) {
            if (isset($result['error'])) {
                continue;
            }
            $formatted = $this->formatToolResult($toolName, $result);
            if ($formatted !== '') {
                $sections[] = $formatted;
            }
        }
        if ($sections === []) {
            return 'No clinical data available for this patient.';
        }
        return implode("\n\n", $sections);
    }

    /**
     * @param array<string, mixed> $result
     */
    private function formatToolResult(string $toolName, array $result): string
    {
        return match ($toolName) {
            'get_patient_demographics' => $this->formatDemographics($result),
            'get_active_medications' => $this->formatEntryList('Active Medications', $result, static function (array $e): string {
                $drug = (string) ($e['drug'] ?? 'Unknown');
                $parts = [$drug];
                $dosage = $e['dosage'] ?? null;
                if ($dosage !== null && $dosage !== '') {
                    $parts[] = (string) $dosage;
                }
                $route = $e['route'] ?? null;
                if ($route !== null && $route !== '') {
                    $parts[] = (string) $route;
                }
                return implode(' — ', $parts);
            }),
            'get_problem_list' => $this->formatEntryList('Problem List', $result, static function (array $e): string {
                return (string) ($e['title'] ?? $e['diagnosis'] ?? 'Unknown condition');
            }),
            'get_allergies' => $this->formatEntryList('Allergies', $result, static function (array $e): string {
                $title = (string) ($e['title'] ?? $e['description'] ?? 'Unknown');
                $reaction = $e['reaction'] ?? null;
                return $reaction !== null && $reaction !== '' ? $title . ' (reaction: ' . $reaction . ')' : $title;
            }),
            'get_recent_labs' => $this->formatEntryList('Recent Labs', $result, static function (array $e): string {
                $name = (string) ($e['code_text'] ?? $e['description'] ?? 'Lab');
                $value = $e['ob_value'] ?? $e['result_value'] ?? null;
                $units = $e['ob_units'] ?? $e['units'] ?? '';
                $date = $e['date'] ?? $e['report_date'] ?? '';
                $parts = [$name];
                if ($value !== null && $value !== '') {
                    $parts[] = $value . ($units !== '' ? ' ' . $units : '');
                }
                if ($date !== '') {
                    $parts[] = '(' . substr((string) $date, 0, 10) . ')';
                }
                return implode(': ', $parts);
            }),
            'get_vital_signs' => $this->formatVitals($result),
            'get_encounter_history' => $this->formatEntryList('Recent Encounters', $result, static function (array $e): string {
                $date = $e['date'] ?? '';
                $reason = $e['reason'] ?? $e['pc_catname'] ?? '';
                $parts = [];
                if ($date !== '') {
                    $parts[] = substr((string) $date, 0, 10);
                }
                if ($reason !== '') {
                    $parts[] = (string) $reason;
                }
                return implode(' — ', $parts) ?: 'Encounter';
            }),
            'get_immunizations' => $this->formatEntryList('Immunizations', $result, static function (array $e): string {
                $name = (string) ($e['title'] ?? $e['cvx_code_text'] ?? 'Immunization');
                $date = $e['administered_date'] ?? $e['create_date'] ?? '';
                return $date !== '' ? $name . ' (' . substr((string) $date, 0, 10) . ')' : $name;
            }),
            'get_preventive_care_gaps' => $this->formatPreventiveCare($result),
            default => '',
        };
    }

    /**
     * @param array<string, mixed> $result
     */
    private function formatDemographics(array $result): string
    {
        // ProcessingResult::getData() returns a list; unwrap first record.
        $record = $result;
        if (isset($result[0]) && is_array($result[0])) {
            $record = $result[0];
        }
        $name = trim(($record['fname'] ?? '') . ' ' . ($record['lname'] ?? ''));
        $dob = $record['DOB'] ?? '';
        $sex = $record['sex'] ?? '';
        $age = '';
        if ($dob !== '') {
            try {
                $age = (string) (new \DateTimeImmutable($dob))->diff(new \DateTimeImmutable())->y;
            } catch (\Throwable) {
            }
        }
        $parts = ['Patient: ' . ($name !== '' ? $name : 'Unknown')];
        if ($dob !== '') {
            $dobLabel = $dob;
            if ($age !== '') {
                $dobLabel .= ' (age ' . $age . ')';
            }
            $parts[] = 'DOB: ' . $dobLabel;
        }
        if ($sex !== '') {
            $parts[] = 'Sex: ' . $sex;
        }
        return implode(' | ', $parts);
    }

    /**
     * @param array<string, mixed> $result
     * @param callable(array<string, mixed>): string $formatter
     */
    private function formatEntryList(string $heading, array $result, callable $formatter): string
    {
        $entries = $result['entries'] ?? [];
        if (!is_array($entries) || $entries === []) {
            return $heading . ": None on file.";
        }
        $lines = [$heading . ':'];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $lines[] = '• ' . $formatter($entry);
        }
        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $result
     */
    private function formatVitals(array $result): string
    {
        $entries = $result['entries'] ?? [];
        if (!is_array($entries) || $entries === []) {
            return "Vital Signs: None on file.";
        }
        $latest = $entries[0];
        if (!is_array($latest)) {
            return "Vital Signs: None on file.";
        }
        $lines = ['Vital Signs (most recent):'];
        $fields = [
            'bps' => 'BP Systolic',
            'bpd' => 'BP Diastolic',
            'pulse' => 'Pulse',
            'respiration' => 'Resp',
            'temperature' => 'Temp',
            'oxygen_saturation' => 'SpO2',
            'BMI' => 'BMI',
            'weight' => 'Weight',
            'height' => 'Height',
        ];
        foreach ($fields as $key => $label) {
            $val = $latest[$key] ?? null;
            if ($val !== null && $val !== '' && $val !== '0') {
                $lines[] = '• ' . $label . ': ' . $val;
            }
        }
        $date = $latest['date'] ?? '';
        if ($date !== '') {
            $lines[] = '(Recorded: ' . substr((string) $date, 0, 10) . ')';
        }
        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $result
     */
    private function formatPreventiveCare(array $result): string
    {
        $gaps = $result['gaps'] ?? [];
        $status = $result['status'] ?? '';
        if (!is_array($gaps) || $gaps === []) {
            if ($status === 'not_configured') {
                return 'Preventive Care: Rules not yet configured.';
            }
            return 'Preventive Care: No gaps identified.';
        }
        $lines = ['Preventive Care Gaps:'];
        foreach ($gaps as $gap) {
            if (is_array($gap)) {
                $lines[] = '• ' . (string) ($gap['description'] ?? $gap['title'] ?? 'Gap');
            }
        }
        return implode("\n", $lines);
    }

    /**
     * @param array<string, array<string, mixed>> $toolResults
     * @return list<array<string, mixed>>
     */
    private function buildCitations(array $toolResults): array
    {
        $citations = [];
        $index = 1;
        foreach ($toolResults as $toolName => $result) {
            $citations[] = [
                'id' => 'tool_' . $index,
                'tool' => $toolName,
                'data' => $result,
            ];
            $index++;
        }
        return $citations;
    }
}
