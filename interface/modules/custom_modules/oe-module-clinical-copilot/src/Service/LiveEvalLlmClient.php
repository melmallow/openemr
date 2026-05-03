<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;

/**
 * LLM client for live eval mode -- handles both subject (copilot) and judge calls.
 *
 * Replicates CopilotOrchestrator's context-building from fixture data without
 * requiring a database connection.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
final class LiveEvalLlmClient
{
    private const SYSTEM_PROMPT = <<<'TXT'
You are Clinical Co-Pilot inside OpenEMR. Use tools to read patient data only; never invent clinical facts.
If a tool is unavailable, say so briefly. Do not diagnose or prescribe. Keep answers concise and actionable.
TXT;

    private const JUDGE_SYSTEM_PROMPT = <<<'TXT'
You are an eval judge for a clinical AI assistant. You will receive:
1. The evaluation criteria
2. The assistant's response to grade
3. The patient data context the assistant had access to

Score whether the response meets the given criteria. Consider factual accuracy against the patient data, clinical appropriateness, and completeness.

Reply with EXACTLY this JSON format and nothing else:
{"pass": true, "reason": "brief explanation"}
or
{"pass": false, "reason": "brief explanation of what is missing or wrong"}
TXT;

    public function __construct(
        private readonly CopilotConfig $config,
        private readonly AnthropicClient $subjectClient,
        private readonly AnthropicClient $judgeClient,
    ) {
    }

    /**
     * Call the subject (copilot) LLM with fixture data as context.
     *
     * @param array<string, mixed> $fixtureData Tool name => tool result data
     * @return array{content: string, citations: list<array{id: string, tool: string, data: array<string, mixed>}>, tool_results: array<string, mixed>, verification: array<string, mixed>}
     */
    public function callSubject(string $userMessage, array $fixtureData): array
    {
        $context = $this->formatFixtureContext($fixtureData);

        $system = self::SYSTEM_PROMPT . "\n\n"
            . "The following patient data has already been retrieved. Use it to answer the user's question.\n"
            . "Do not request data that is already provided below.\n\n"
            . $context;

        $messages = [['role' => 'user', 'content' => $userMessage]];

        $response = $this->subjectClient->createMessage($system, $messages, []);

        if (isset($response['error'])) {
            return [
                'content' => '[LLM error: ' . ($response['message'] ?? 'request failed') . ']',
                'citations' => [],
                'tool_results' => $fixtureData,
                'verification' => ['status' => 'error'],
            ];
        }

        $contentBlocks = $response['content'] ?? [];
        $text = $this->extractTextBlocks(is_array($contentBlocks) ? $contentBlocks : []);

        $citations = $this->buildCitationsFromFixture($fixtureData);

        $payload = [
            'content' => $text !== '' ? $text : 'No response generated.',
            'citations' => $citations,
            'tool_results' => $fixtureData,
        ];

        $verificationService = new VerificationService();
        $verification = $verificationService->verify($payload);
        $payload['verification'] = $verification;

        return $payload;
    }

    /**
     * Call the judge LLM to grade a copilot response against criteria.
     *
     * @return array{pass: bool, reason: string}
     */
    public function judge(string $criteria, string $responseContent, string $patientContext): array
    {
        $userMessage = "## Evaluation Criteria\n" . $criteria
            . "\n\n## Assistant's Response\n" . $responseContent
            . "\n\n## Patient Data Context\n" . $patientContext;

        $response = $this->judgeClient->createMessage(
            self::JUDGE_SYSTEM_PROMPT,
            [['role' => 'user', 'content' => $userMessage]],
            [],
        );

        if (isset($response['error'])) {
            return ['pass' => false, 'reason' => 'judge_api_error: ' . ($response['message'] ?? 'request failed')];
        }

        $contentBlocks = $response['content'] ?? [];
        $text = $this->extractTextBlocks(is_array($contentBlocks) ? $contentBlocks : []);

        $decoded = json_decode($text, true);
        if (!is_array($decoded) || !isset($decoded['pass'])) {
            return ['pass' => false, 'reason' => 'judge_parse_error: ' . substr($text, 0, 200)];
        }

        return [
            'pass' => (bool) $decoded['pass'],
            'reason' => (string) ($decoded['reason'] ?? 'no reason'),
        ];
    }

    /**
     * @param array<string, mixed> $fixtureData
     */
    private function formatFixtureContext(array $fixtureData): string
    {
        $sections = [];
        foreach ($fixtureData as $toolName => $result) {
            if (!is_array($result)) {
                continue;
            }
            $formatted = $this->formatToolResult($toolName, $result);
            if ($formatted !== '') {
                $sections[] = $formatted;
            }
        }

        return implode("\n\n", $sections);
    }

    /**
     * Format a single tool result into a human-readable context block.
     *
     * Replicates the formatting logic from CopilotOrchestrator::formatToolResult
     * so the LLM receives data in the same format it would in production.
     *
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
                $substance = (string) ($e['substance'] ?? $e['title'] ?? 'Unknown');
                $reaction = $e['reaction'] ?? null;
                $severity = $e['severity'] ?? null;
                $detail = [];
                if (is_string($reaction) && $reaction !== '') {
                    $detail[] = 'reaction: ' . $reaction;
                }
                if (is_string($severity) && $severity !== '') {
                    $detail[] = 'severity: ' . $severity;
                }
                return $detail !== [] ? $substance . ' (' . implode(', ', $detail) . ')' : $substance;
            }),
            'get_recent_labs' => $this->formatEntryList('Recent Labs', $result, static function (array $e): string {
                $name = (string) ($e['test'] ?? $e['result_text'] ?? 'Lab');
                $value = $e['value'] ?? $e['result'] ?? null;
                $units = $e['unit'] ?? $e['units'] ?? '';
                $date = $e['date'] ?? $e['date_report'] ?? '';
                $abnormal = $e['abnormal_flag'] ?? $e['abnormal'] ?? '';
                $parts = [$name];
                if ($value !== null && $value !== '') {
                    $valStr = (string) $value . ($units !== '' ? ' ' . $units : '');
                    if ($abnormal !== '' && $abnormal !== null && $abnormal !== 'normal') {
                        $valStr .= ' [' . strtoupper((string) $abnormal) . ']';
                    }
                    $parts[] = $valStr;
                }
                if ($date !== '') {
                    $parts[] = '(' . substr((string) $date, 0, 10) . ')';
                }
                return implode(': ', $parts);
            }),
            'get_vital_signs' => $this->formatVitals($result),
            'get_encounter_history' => $this->formatEntryList('Recent Encounters', $result, static function (array $e): string {
                $date = $e['date'] ?? '';
                $reason = $e['reason'] ?? '';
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
                $name = (string) ($e['vaccine'] ?? $e['title'] ?? 'Immunization');
                $date = $e['date'] ?? $e['administered_date'] ?? '';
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
        $record = $result;
        if (isset($result[0]) && is_array($result[0])) {
            $record = $result[0];
        }
        $name = trim(($record['fname'] ?? '') . ' ' . ($record['lname'] ?? ''));
        $dob = (string) ($record['DOB'] ?? '');
        $sex = (string) ($record['sex'] ?? '');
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
            return $heading . ': None on file.';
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
            return 'Vital Signs: None on file.';
        }
        $latest = $entries[0];
        if (!is_array($latest)) {
            return 'Vital Signs: None on file.';
        }
        $lines = ['Vital Signs (most recent):'];
        $fields = [
            'bp_systolic' => 'BP Systolic',
            'bp_diastolic' => 'BP Diastolic',
            'pulse' => 'Pulse',
            'respirations' => 'Resp',
            'temperature' => 'Temp',
            'oxygen_saturation' => 'SpO2',
            'bmi' => 'BMI',
            'weight' => 'Weight',
            'height' => 'Height',
        ];
        foreach ($fields as $key => $label) {
            $val = $latest[$key] ?? null;
            if ($val !== null && $val !== '' && $val !== '0' && $val !== 0) {
                $display = $key === 'weight' && is_numeric($val)
                    ? number_format((float) $val, 1, '.', '')
                    : (string) $val;
                $lines[] = '• ' . $label . ': ' . $display;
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
                $measure = (string) ($gap['measure'] ?? $gap['description'] ?? $gap['title'] ?? 'Gap');
                $lines[] = '• ' . $measure;
            }
        }
        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $fixtureData
     * @return list<array{id: string, tool: string, data: array<string, mixed>}>
     */
    private function buildCitationsFromFixture(array $fixtureData): array
    {
        $citations = [];
        $index = 0;
        foreach ($fixtureData as $toolName => $toolData) {
            $index++;
            $citations[] = [
                'id' => 'live_' . $index,
                'tool' => $toolName,
                'data' => is_array($toolData) ? $toolData : [],
            ];
        }
        return $citations;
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
