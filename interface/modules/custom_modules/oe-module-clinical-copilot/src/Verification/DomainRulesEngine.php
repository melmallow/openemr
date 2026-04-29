<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Verification;

use OpenEMR\Modules\ClinicalCopilot\Verification\Rules\DateConsistencyRule;
use OpenEMR\Modules\ClinicalCopilot\Verification\Rules\LabResultRangeRule;
use OpenEMR\Modules\ClinicalCopilot\Verification\Rules\MedicationInteractionRule;
use OpenEMR\Modules\ClinicalCopilot\Verification\Rules\VitalSignRangeRule;

final class DomainRulesEngine
{
    /**
     * @param array<string, mixed> $payload
     * @return array{rules_checked:int,rules_passed:int,rules_violated:int,violations:list<string>}
     */
    public function evaluate(array $payload): array
    {
        $rules = [
            new VitalSignRangeRule(),
            new LabResultRangeRule(),
            new MedicationInteractionRule(),
            new DateConsistencyRule(),
        ];

        $violations = [];
        foreach ($rules as $rule) {
            $result = $rule->check($payload);
            if ($result !== null) {
                $violations[] = $result;
            }
        }

        return [
            'rules_checked' => count($rules),
            'rules_passed' => count($rules) - count($violations),
            'rules_violated' => count($violations),
            'violations' => $violations,
        ];
    }
}
