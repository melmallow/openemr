<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tool;

interface ClinicalToolInterface
{
    public function getName(): string;

    /**
     * @return array<string, mixed>
     */
    public function execute(string $patientUuid): array;
}
