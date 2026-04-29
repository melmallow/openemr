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
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function processMessage(string $patientUuid, string $message): array
    {
        $toolNames = $this->pickTools($message);
        $toolResults = $this->toolExecutor->execute($patientUuid, $toolNames);

        $content = $this->buildContent($toolResults);
        $payload = [
            'content' => $content,
            'citations' => $this->buildCitations($toolResults),
            'tool_results' => $toolResults,
        ];
        $verification = $this->verificationService->verify($payload);

        $this->tracer->trace('copilot_request', [
            'tool_count' => count($toolNames),
            'verification_status' => $verification['status'] ?? 'unknown',
            'timeout_ms' => $this->config->getResponseTimeoutMs(),
        ]);

        return [
            'content' => $content,
            'citations' => $payload['citations'],
            'verification' => $verification,
            'metadata' => [
                'model' => 'claude-sonnet-4',
                'tool_count' => count($toolNames),
            ],
        ];
    }

    /**
     * @return list<string>
     */
    private function pickTools(string $message): array
    {
        $normalized = strtolower($message);
        if (str_contains($normalized, 'brief')) {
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
            $sections[] = sprintf('%s: %d fields returned.', $toolName, count($result));
        }
        return "Clinical Co-Pilot briefing:\n- " . implode("\n- ", $sections);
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
