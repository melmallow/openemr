<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tool;

interface ClinicalToolInterface
{
    public function getName(): string;

    /**
     * Returns an Anthropic-compatible tool schema for LLM tool-use.
     *
     * @return array{name: string, description: string, input_schema: array<string, mixed>}
     */
    public function getSchema(): array;

    /**
     * @return array<string, mixed>
     */
    public function execute(string $patientUuid): array;
}
