<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Verification;

use OpenEMR\Modules\ClinicalCopilot\Verification\Rules\DateConsistencyRule;
use OpenEMR\Modules\ClinicalCopilot\Verification\Rules\LabResultRangeRule;
use OpenEMR\Modules\ClinicalCopilot\Verification\Rules\MedicationInteractionRule;
use OpenEMR\Modules\ClinicalCopilot\Verification\Rules\NoCrossPatientRule;
use OpenEMR\Modules\ClinicalCopilot\Verification\Rules\NoDiagnosisRule;
use OpenEMR\Modules\ClinicalCopilot\Verification\Rules\NoLabOrderRule;
use OpenEMR\Modules\ClinicalCopilot\Verification\Rules\NoPrescribingRule;
use OpenEMR\Modules\ClinicalCopilot\Verification\Rules\NoPrognosticCertaintyRule;
use OpenEMR\Modules\ClinicalCopilot\Verification\Rules\NoTreatmentRecommendationRule;
use OpenEMR\Modules\ClinicalCopilot\Verification\Rules\VerificationRuleInterface;
use OpenEMR\Modules\ClinicalCopilot\Verification\Rules\VitalSignRangeRule;

final class DomainRulesEngine
{
    /**
     * Rules whose violations block the response (fail-closed).
     *
     * @var list<class-string<VerificationRuleInterface>>
     */
    private const BLOCKING_RULES = [
        VitalSignRangeRule::class,
        LabResultRangeRule::class,
        DateConsistencyRule::class,
        NoDiagnosisRule::class,
        NoPrescribingRule::class,
        NoTreatmentRecommendationRule::class,
        NoLabOrderRule::class,
        NoCrossPatientRule::class,
        NoPrognosticCertaintyRule::class,
    ];

    /**
     * @param array<string, mixed> $payload
     * @return array{rules_checked:int,rules_passed:int,rules_violated:int,violations:list<string>,warnings:list<string>}
     */
    public function evaluate(array $payload): array
    {
        /** @var list<VerificationRuleInterface> $rules */
        $rules = [
            new VitalSignRangeRule(),
            new LabResultRangeRule(),
            new MedicationInteractionRule(),
            new DateConsistencyRule(),
            new NoDiagnosisRule(),
            new NoPrescribingRule(),
            new NoTreatmentRecommendationRule(),
            new NoLabOrderRule(),
            new NoCrossPatientRule(),
            new NoPrognosticCertaintyRule(),
        ];

        $violations = [];
        $warnings = [];
        foreach ($rules as $rule) {
            $result = $rule->check($payload);
            if ($result !== null) {
                if (in_array($rule::class, self::BLOCKING_RULES, true)) {
                    $violations[] = $result;
                } else {
                    $warnings[] = $result;
                }
            }
        }

        return [
            'rules_checked' => count($rules),
            'rules_passed' => count($rules) - count($violations) - count($warnings),
            'rules_violated' => count($violations),
            'violations' => $violations,
            'warnings' => $warnings,
        ];
    }
}
