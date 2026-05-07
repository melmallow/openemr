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
     * Renders all vital-sign readings as a longitudinal series for trend analysis.
     *
     * All readings are emitted (not just the most recent) so the LLM can compute
     * trends, detect outliers, and flag gaps per UC6 requirements.
     * Vital types that were never recorded across any reading are listed at the end
     * so the LLM can distinguish "not recorded" from "absent from chart entirely".
     *
     * Field name variants are supported:
     *  - Production VitalsService: bps/bpd, pulse, respiration, temperature, weight,
     *    height, BMI, oxygen_saturation
     *  - Eval fixture names: bp_systolic/bp_diastolic, heart_rate
     *
     * @param array<string, mixed> $result
     */
    private function formatVitals(array $result): string
    {
        $entries = $result['entries'] ?? [];
        if (!is_array($entries) || $entries === []) {
            return 'Vital Signs: None on file.';
        }

        // Filter to valid array rows only.
        /** @var list<array<string, mixed>> $rows */
        $rows = array_values(array_filter($entries, 'is_array'));
        if ($rows === []) {
            return 'Vital Signs: None on file.';
        }

        $count = count($rows);
        $lines = ['Vital Signs — ' . $count . ' reading' . ($count === 1 ? '' : 's') . ' on file:'];

        // Track which vital types appear at least once (for "never recorded" footer).
        $everRecorded = [
            'bp' => false, 'pulse' => false, 'respiration' => false,
            'temperature' => false, 'weight' => false, 'height' => false,
            'bmi' => false, 'spo2' => false,
        ];

        foreach ($rows as $row) {
            $date = (string) ($row['date'] ?? '');
            $dateLabel = $date !== '' ? substr($date, 0, 10) : 'Date unknown';

            $parts = [];

            // Blood pressure — support both VitalsService (bps/bpd) and fixture names.
            $sys = $row['bps'] ?? $row['bp_systolic'] ?? null;
            $dia = $row['bpd'] ?? $row['bp_diastolic'] ?? null;
            if ($sys !== null && $sys !== '' && $sys !== '0' && $dia !== null && $dia !== '' && $dia !== '0') {
                $parts[] = 'BP ' . $this->formatVitalValue($sys) . '/' . $this->formatVitalValue($dia) . ' mmHg';
                $everRecorded['bp'] = true;
            } elseif ($sys !== null && $sys !== '' && $sys !== '0') {
                $parts[] = 'BP systolic ' . $this->formatVitalValue($sys) . ' mmHg';
                $everRecorded['bp'] = true;
            }

            // Pulse — support both field names.
            $pulse = $row['pulse'] ?? $row['heart_rate'] ?? null;
            if ($pulse !== null && $pulse !== '' && $pulse !== '0') {
                $parts[] = 'Pulse ' . $this->formatVitalValue($pulse) . ' bpm';
                $everRecorded['pulse'] = true;
            }

            $temp = $row['temperature'] ?? null;
            if ($temp !== null && $temp !== '' && $temp !== '0') {
                $parts[] = 'Temp ' . $this->formatVitalValue($temp) . '°F';
                $everRecorded['temperature'] = true;
            }

            $weight = $row['weight'] ?? null;
            if ($weight !== null && $weight !== '' && $weight !== '0') {
                $parts[] = 'Weight ' . $this->formatVitalValue($weight) . ' lb';
                $everRecorded['weight'] = true;
            }

            $height = $row['height'] ?? null;
            if ($height !== null && $height !== '' && $height !== '0') {
                $parts[] = 'Height ' . $this->formatVitalValue($height) . ' in';
                $everRecorded['height'] = true;
            }

            $bmi = $row['BMI'] ?? $row['bmi'] ?? null;
            if ($bmi !== null && $bmi !== '' && $bmi !== '0') {
                $parts[] = 'BMI ' . $this->formatVitalValue($bmi);
                $everRecorded['bmi'] = true;
            }

            $spo2 = $row['oxygen_saturation'] ?? $row['spo2'] ?? null;
            if ($spo2 !== null && $spo2 !== '' && $spo2 !== '0') {
                $parts[] = 'SpO2 ' . $this->formatVitalValue($spo2) . '%';
                $everRecorded['spo2'] = true;
            }

            $resp = $row['respiration'] ?? null;
            if ($resp !== null && $resp !== '' && $resp !== '0') {
                $parts[] = 'Resp ' . $this->formatVitalValue($resp) . ' /min';
                $everRecorded['respiration'] = true;
            }

            $lines[] = $dateLabel . ': ' . ($parts !== [] ? implode(' | ', $parts) : '(no values recorded)');
        }

        // Footer: vital types never captured across any reading.
        $neverLabels = [];
        $labelMap = [
            'bp' => 'Blood pressure', 'pulse' => 'Pulse', 'respiration' => 'Respiration',
            'temperature' => 'Temperature', 'weight' => 'Weight', 'height' => 'Height',
            'bmi' => 'BMI', 'spo2' => 'SpO2',
        ];
        foreach ($everRecorded as $key => $seen) {
            if (!$seen) {
                $neverLabels[] = $labelMap[$key];
            }
        }
        if ($neverLabels !== []) {
            $lines[] = 'Never recorded in any visit: ' . implode(', ', $neverLabels) . '.';
        }

        return implode("\n", $lines);
    }

    /**
     * Normalize a raw vital-sign value (which may be a DB float like "76.000000") to a
     * clean display string:
     *   - Whole numbers (no meaningful decimal) → integer string  ("76.000000" → "76")
     *   - Values with a meaningful decimal      → 1 decimal place ("98.600000" → "98.6")
     *
     * Non-numeric strings are returned as-is.
     */
    private function formatVitalValue(mixed $value): string
    {
        if (!is_numeric($value)) {
            return (string) $value;
        }
        $float     = (float) $value;
        $formatted = number_format($float, 1, '.', '');
        return str_ends_with($formatted, '.0') ? (string) (int) round($float) : $formatted;
    }

    /**
     * Renders the structured output of getPreventiveCareGaps() for LLM context injection.
     *
     * The data service returns raw facts (patient profile, immunizations on record,
     * active conditions, recent labs, encounter history) rather than pre-computed gaps.
     * The LLM applies USPSTF/CDC-ACIP/ADA guidelines to the facts and identifies gaps.
     * This formatter makes those facts readable and clearly labelled.
     *
     * @param array<string, mixed> $result
     */
    private function formatPreventiveCare(array $result): string
    {
        $sections = ['[Preventive Care Data — for gap analysis against USPSTF/CDC-ACIP/ADA guidelines]'];

        // Patient profile (age, sex, DOB — drives which guidelines apply).
        $profile = $result['patient_profile'] ?? [];
        if (is_array($profile) && $profile !== []) {
            $profileParts = [];
            if (isset($profile['age_years'])) {
                $profileParts[] = 'Age: ' . $profile['age_years'];
            }
            if (isset($profile['sex']) && $profile['sex'] !== '') {
                $profileParts[] = 'Sex: ' . $profile['sex'];
            }
            if (isset($profile['dob']) && $profile['dob'] !== '') {
                $profileParts[] = 'DOB: ' . $profile['dob'];
            }
            if ($profileParts !== []) {
                $sections[] = 'Patient Profile: ' . implode(' | ', $profileParts);
            }
        }

        // Immunizations on record (vaccine name + date administered).
        $immunizations = $result['immunizations_on_record'] ?? [];
        if (is_array($immunizations) && $immunizations !== []) {
            $lines = ['Immunizations on Record:'];
            foreach ($immunizations as $imm) {
                if (!is_array($imm)) {
                    continue;
                }
                $vaccine = (string) ($imm['vaccine'] ?? 'Unknown vaccine');
                $date    = isset($imm['administered_date']) && $imm['administered_date'] !== ''
                    ? ' (' . substr((string) $imm['administered_date'], 0, 10) . ')'
                    : '';
                $status  = isset($imm['completion_status']) && $imm['completion_status'] !== ''
                    ? ' [' . $imm['completion_status'] . ']'
                    : '';
                $lines[] = '• ' . $vaccine . $date . $status;
            }
            $sections[] = implode("\n", $lines);
        } else {
            $sections[] = 'Immunizations on Record: None documented in this system.';
        }

        // Active conditions (drive condition-specific monitoring requirements).
        $conditions = $result['active_conditions'] ?? [];
        if (is_array($conditions) && $conditions !== []) {
            $lines = ['Active Conditions (for condition-specific monitoring):'];
            foreach ($conditions as $cond) {
                if (!is_array($cond)) {
                    continue;
                }
                $title  = (string) ($cond['title'] ?? 'Unknown');
                $code   = isset($cond['icd_code']) && $cond['icd_code'] !== '' ? ' [' . $cond['icd_code'] . ']' : '';
                $onset  = isset($cond['onset']) && $cond['onset'] !== '' ? ', onset ' . substr((string) $cond['onset'], 0, 10) : '';
                $lines[] = '• ' . $title . $code . $onset;
            }
            $sections[] = implode("\n", $lines);
        }

        // Recent labs (most-recent result per test within 2 years — for monitoring gap assessment).
        $labs = $result['recent_labs'] ?? [];
        if (is_array($labs) && $labs !== []) {
            $lines = ['Recent Labs (most recent per test, last 2 years):'];
            foreach ($labs as $lab) {
                if (!is_array($lab)) {
                    continue;
                }
                $name  = (string) ($lab['name'] ?? $lab['code'] ?? 'Lab');
                $value = isset($lab['value']) && $lab['value'] !== '' ? ': ' . $lab['value'] : '';
                $units = isset($lab['units']) && $lab['units'] !== '' ? ' ' . $lab['units'] : '';
                $date  = isset($lab['date']) && $lab['date'] !== '' ? ' (' . substr((string) $lab['date'], 0, 10) . ')' : '';
                $lines[] = '• ' . $name . $value . $units . $date;
            }
            $sections[] = implode("\n", $lines);
        } else {
            $sections[] = 'Recent Labs: None on file in the last 2 years.';
        }

        // Encounter history (helps identify prior screenings by encounter reason/type).
        $encounters = $result['encounter_history'] ?? [];
        if (is_array($encounters) && $encounters !== []) {
            $lines = ['Encounter History (for screening identification):'];
            foreach (array_slice($encounters, 0, 20) as $enc) {
                if (!is_array($enc)) {
                    continue;
                }
                $date   = isset($enc['date']) && $enc['date'] !== '' ? substr((string) $enc['date'], 0, 10) : 'Date unknown';
                $reason = (string) ($enc['reason'] ?? $enc['type'] ?? 'Visit');
                $lines[] = '• ' . $date . ' — ' . $reason;
            }
            $sections[] = implode("\n", $lines);
        }

        return implode("\n\n", $sections);
    }

    /**
     * @param array<string, mixed> $result
     */
    public function formatInteractionResult(array $result): string
    {
        if (isset($result['error'])) {
            return (string) ($result['message'] ?? 'Unable to check interactions.');
        }

        $checked = $result['medications_checked'] ?? [];
        $skipped = $result['medications_skipped'] ?? [];
        $interactions = $result['interactions'] ?? [];

        if (!is_array($checked) || $checked === []) {
            if (is_array($skipped) && $skipped !== []) {
                return "No FDA drug label data found for: " . implode(', ', array_map('strval', $skipped))
                    . ". Please verify interactions manually.";
            }
            return "No active medications on file for this patient \u{2014} no interactions to check.";
        }

        $lines = [];
        $lines[] = 'Drug Interaction Check (source: FDA Drug Labels):';

        if (is_array($interactions) && $interactions !== []) {
            foreach ($interactions as $ix) {
                if (!is_array($ix)) {
                    continue;
                }
                $drug = is_string($ix['drug'] ?? null) ? $ix['drug'] : 'Unknown';
                $text = is_string($ix['interaction_text'] ?? null) ? $ix['interaction_text'] : '';
                if ($text === '') {
                    continue;
                }
                $lines[] = $drug . ":\n" . $text;
            }
        }

        if (is_array($skipped) && $skipped !== []) {
            $lines[] = 'No FDA label data available for: ' . implode(', ', array_map('strval', $skipped));
        }

        if (!is_array($interactions) || $interactions === []) {
            $medList = implode(', ', array_map('strval', $checked));
            $lines[] = 'No FDA drug interaction text found for: ' . $medList
                . '. This does not rule out interactions — verify with clinical judgment.';
        }

        return implode("\n\n", $lines);
    }
}
