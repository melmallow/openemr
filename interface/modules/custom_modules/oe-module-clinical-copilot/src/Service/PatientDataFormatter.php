<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

/**
 * Formats pre-fetched clinical data into labeled text sections for LLM prompt injection.
 *
 * Each section is wrapped with a [PATIENT_DATA:{label}] header that the CitationParser
 * can later reference when parsing LLM responses.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Melissa Hargis <melissa@example.com>
 * @copyright Copyright (c) 2026 Melissa Hargis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
final class PatientDataFormatter
{
    /**
     * Maps tool names to short section labels used in [PATIENT_DATA:...] headers.
     *
     * @var array<string, string>
     */
    public const SECTION_MAP = [
        'get_patient_demographics' => 'demographics',
        'get_active_medications' => 'medications',
        'get_problem_list' => 'problems',
        'get_allergies' => 'allergies',
        'get_recent_labs' => 'labs',
        'get_vital_signs' => 'vitals',
        'get_encounter_history' => 'encounters',
        'get_immunizations' => 'immunizations',
        'get_preventive_care_gaps' => 'preventive_care_gaps',
        'check_drug_interactions' => 'drug_interactions',
    ];

    private readonly ResponseFormatter $responseFormatter;

    public function __construct()
    {
        $this->responseFormatter = new ResponseFormatter();
    }

    /**
     * Format tool results into labeled patient data sections.
     *
     * @param array<string, array<string, mixed>> $toolResults
     */
    public function format(array $toolResults): string
    {
        $sections = [];

        foreach (self::SECTION_MAP as $toolName => $sectionLabel) {
            if (!isset($toolResults[$toolName])) {
                continue;
            }

            $result = $toolResults[$toolName];

            if (isset($result['error'])) {
                continue;
            }

            $formatted = $this->responseFormatter->formatToolResult($toolName, $result);

            $header = '[PATIENT_DATA:' . $sectionLabel . ']';

            if ($formatted === '') {
                $sections[] = $header . "\n" . 'None on file.';
            } else {
                $sections[] = $header . "\n" . $formatted;
            }
        }

        return implode("\n\n", $sections);
    }
}
