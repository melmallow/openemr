<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

use OpenEMR\Modules\ClinicalCopilot\Briefing\BriefingEnricher;
use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;
use OpenEMR\Modules\ClinicalCopilot\Observability\LangFuseTracer;
use OpenEMR\Modules\ClinicalCopilot\Observability\LangSmithTracer;
use OpenEMR\Modules\ClinicalCopilot\Observability\RunType;
use OpenEMR\Modules\ClinicalCopilot\Observability\TracerInterface;

/**
 * Formats clinical tool results into human-readable text for the copilot response.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
final class ResponseFormatter
{
    private readonly TracerInterface $tracer;

    /**
     * @param TracerInterface|null $tracer Inject a specific tracer, or null to auto-select
     *                                     based on config (LangFuse preferred, LangSmith fallback).
     */
    public function __construct(?TracerInterface $tracer = null)
    {
        $this->tracer = $tracer ?? $this->createDefaultTracer();
    }

    private function createDefaultTracer(): TracerInterface
    {
        $config = new CopilotConfig();
        if ($config->isLangFuseEnabled()) {
            return new LangFuseTracer($config);
        }

        return new LangSmithTracer($config);
    }

    /**
     * Build the full content string from tool results, applying briefing enrichment when applicable.
     *
     * @param array<string, array<string, mixed>> $toolResults
     */
    public function buildContent(array &$toolResults, string $parentRunId = ''): string
    {
        $isBriefing = isset($toolResults['get_encounter_history']) && isset($toolResults['get_problem_list']);

        $enrichment = null;
        if ($isBriefing) {
            $enrichRunId = $this->tracer->startRun(
                'briefing_enrichment',
                RunType::Chain,
                ['checks' => ['encounter_gap', 'data_scope', 'clinical_conflicts', 'medication_filter']],
                [],
                $parentRunId !== '' ? $parentRunId : null,
            );

            $enricher   = new BriefingEnricher(new \DateTimeImmutable());
            $enrichment = $enricher->enrich($toolResults);

            $this->tracer->endRun($enrichRunId, [
                'prepend_count'         => count($enrichment->prependSections),
                'append_count'          => count($enrichment->appendSections),
                'medications_filtered'  => $enrichment->filteredMedications !== null,
            ]);

            if ($enrichment->filteredMedications !== null && isset($toolResults['get_active_medications'])) {
                $toolResults['get_active_medications'] = ['entries' => $enrichment->filteredMedications];
            }
        }

        $sections = [];

        if ($enrichment !== null) {
            foreach ($enrichment->prependSections as $section) {
                $sections[] = $section;
            }
        }

        foreach ($toolResults as $toolName => $result) {
            if (isset($result['error'])) {
                continue;
            }
            $formatted = $this->formatToolResult($toolName, $result);
            if ($formatted !== '') {
                $sections[] = $formatted;
            }
        }

        if ($enrichment !== null && $enrichment->medicationFilterNote !== '') {
            $sections[] = $enrichment->medicationFilterNote;
        }

        if ($enrichment !== null) {
            foreach ($enrichment->appendSections as $section) {
                $sections[] = $section;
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
    public function formatToolResult(string $toolName, array $result): string
    {
        return match ($toolName) {
            'get_patient_demographics' => $this->formatDemographics($result),
            'get_active_medications'   => $this->formatEntryList('Active Medications', $result, static function (array $e): string {
                $drug  = (string) ($e['drug'] ?? 'Unknown');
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
                $title    = (string) ($e['title'] ?? $e['description'] ?? 'Unknown');
                $reaction = $e['reaction_title'] ?? $e['reaction'] ?? null;
                if (is_array($reaction)) {
                    $descriptions = array_filter(array_column($reaction, 'description'));
                    $reaction = $descriptions !== [] ? implode(', ', $descriptions) : null;
                }
                $severity = $e['severity_al'] ?? null;
                $detail   = [];
                if (is_string($reaction) && $reaction !== '') {
                    $detail[] = 'reaction: ' . $reaction;
                }
                if (is_string($severity) && $severity !== '') {
                    $detail[] = 'severity: ' . $severity;
                }
                return $detail !== [] ? $title . ' (' . implode(', ', $detail) . ')' : $title;
            }),
            'get_recent_labs' => $this->formatEntryList('Recent Labs', $result, static function (array $e): string {
                $name     = (string) ($e['result_text'] ?? $e['code_text'] ?? $e['description'] ?? 'Lab');
                $value    = $e['result'] ?? $e['ob_value'] ?? null;
                $units    = $e['units'] ?? $e['ob_units'] ?? '';
                $date     = $e['date_report'] ?? $e['date'] ?? '';
                $abnormal = $e['abnormal'] ?? '';
                $parts    = [$name];
                if ($value !== null && $value !== '') {
                    $valStr = (string) $value . ($units !== '' ? ' ' . $units : '');
                    if ($abnormal !== '' && $abnormal !== 'normal') {
                        $valStr .= ' [' . strtoupper((string) $abnormal) . ']';
                    }
                    $parts[] = $valStr;
                }
                if ($date !== '') {
                    $parts[] = '(' . substr((string) $date, 0, 10) . ')';
                }
                return implode(': ', $parts);
            }),
            'get_vital_signs'        => $this->formatVitals($result),
            'get_encounter_history'  => $this->formatEntryList('Recent Encounters', $result, static function (array $e): string {
                $date   = $e['date'] ?? '';
                $reason = $e['reason'] ?? $e['pc_catname'] ?? '';
                $parts  = [];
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
            'check_drug_interactions'  => $this->formatInteractionResult($result),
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
        $dob  = $record['DOB'] ?? '';
        $sex  = $record['sex'] ?? '';
        $age  = '';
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
     * @param array<string, mixed>                  $result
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
        $lines  = ['Vital Signs (most recent):'];
        $fields = [
            'bps'               => 'BP Systolic',
            'bpd'               => 'BP Diastolic',
            'pulse'             => 'Pulse',
            'respiration'       => 'Resp',
            'temperature'       => 'Temp',
            'oxygen_saturation' => 'SpO2',
            'BMI'               => 'BMI',
            'weight'            => 'Weight',
            'height'            => 'Height',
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
        $gaps   = $result['gaps'] ?? [];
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
     * @param array<string, mixed> $result
     */
    public function formatInteractionResult(array $result): string
    {
        if (isset($result['error'])) {
            return (string) ($result['message'] ?? 'Unable to check interactions.');
        }

        $drug        = (string) ($result['queried_drug'] ?? 'Unknown');
        $currentMeds = $result['current_medications'] ?? [];
        $interactions = $result['interactions'] ?? [];
        $noInteraction = $result['no_interaction'] ?? [];
        $uncertain   = $result['uncertain'] ?? [];
        $source      = (string) ($result['source'] ?? '');

        if ($source === 'drug_not_recognized') {
            return "I wasn't able to identify \"" . $drug . '". Please check the spelling or use the generic name.';
        }

        if ($source === 'no_medications' || !is_array($currentMeds) || $currentMeds === []) {
            return "No active medications on file for this patient \u{2014} no interactions to check.";
        }

        if ($source === 'unavailable' || $source === 'deterministic_fallback') {
            $lines = ["Drug Interaction Check:\nAutomated interaction analysis is not available. The patient's current medications are listed below for manual review against " . $drug . ':'];
            if (is_array($currentMeds)) {
                $medLines = [];
                foreach ($currentMeds as $med) {
                    $medLines[] = "\u{2022} " . (string) $med;
                }
                $lines[] = implode("\n", $medLines);
            }
            $lines[] = 'Please consult a drug interaction reference (e.g., Lexicomp, Micromedex, or your pharmacy) to verify safety.';
            return implode("\n\n", $lines);
        }

        if ($source === 'llm_error' || $source === 'llm_parse_error') {
            return (string) ($result['message'] ?? 'Unable to check interactions at this time. Please verify manually.');
        }

        $medCount = count($currentMeds);
        $lines    = [];

        $hasMajor = false;
        if (is_array($interactions)) {
            foreach ($interactions as $ix) {
                if (is_array($ix) && strtolower((string) ($ix['severity'] ?? '')) === 'major') {
                    $hasMajor = true;
                    break;
                }
            }
        }

        if ($hasMajor) {
            $lines[] = "WARNING: Major drug interaction detected \u{2014} review before prescribing.";
        }

        $lines[] = "Drug Interaction Check:\nChecking interactions between " . $drug
            . " and the patient's current medications (" . $medCount . ' active):';

        if (is_array($interactions)) {
            foreach ($interactions as $ix) {
                if (!is_array($ix)) {
                    continue;
                }
                $severity    = strtolower((string) ($ix['severity'] ?? 'moderate'));
                $marker      = match ($severity) {
                    'major'  => 'MAJOR',
                    'minor'  => 'MINOR',
                    default  => 'MODERATE',
                };
                $currentDrug = (string) ($ix['current_drug'] ?? 'Unknown');
                $desc        = (string) ($ix['description'] ?? '');
                $rec         = (string) ($ix['recommendation'] ?? '');

                $entry = $marker . " \u{2014} " . $drug . ' + ' . $currentDrug;
                if ($desc !== '') {
                    $entry .= "\n" . $desc;
                }
                if ($rec !== '') {
                    $entry .= "\n" . $rec;
                }
                $lines[] = $entry;
            }
        }

        $safeLines = [];
        if (is_array($noInteraction)) {
            foreach ($noInteraction as $safeDrug) {
                $safeLines[] = 'No known interaction with ' . (string) $safeDrug;
            }
        }
        if (is_array($uncertain)) {
            foreach ($uncertain as $uncDrug) {
                $safeLines[] = 'Interaction status unclear for ' . (string) $uncDrug
                    . " \u{2014} verify with pharmacy reference";
            }
        }
        if ($safeLines !== []) {
            $lines[] = implode("\n", $safeLines);
        }

        if ((!is_array($interactions) || $interactions === []) && $noInteraction === [] && $uncertain === []) {
            $lines[] = 'No known interactions detected between ' . $drug
                . " and this patient's current medications. Always verify with clinical judgment.";
        }

        $disclaimer = (string) ($result['disclaimer'] ?? '');
        if ($disclaimer !== '') {
            $lines[] = $disclaimer;
        }

        return implode("\n\n", $lines);
    }
}
