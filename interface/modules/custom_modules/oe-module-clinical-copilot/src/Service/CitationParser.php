<?php

/**
 * CitationParser — extracts inline [section] citation tags from LLM responses.
 * Parsed section tags remain in cleanContent so the client can render [[cite:N]] anchors.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Melissa Hargis <melissa@gauntletai.com>
 * @copyright Copyright (c) 2026 Melissa Hargis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

final class CitationParser
{
    /** @var array<string, string> */
    private const SECTION_TO_TOOL = [
        'demographics' => 'get_patient_demographics',
        'medications' => 'get_active_medications',
        'problems' => 'get_problem_list',
        'allergies' => 'get_allergies',
        'labs' => 'get_recent_labs',
        'vitals' => 'get_vital_signs',
        'encounters' => 'get_encounter_history',
        'immunizations' => 'get_immunizations',
        'preventive_care_gaps' => 'get_preventive_care_gaps',
    ];

    private const PATTERN = '/\[(demographics|medications|problems|allergies|labs|vitals|encounters|immunizations|preventive_care_gaps)\]/';

    public function parse(string $text): CitationResult
    {
        preg_match_all(self::PATTERN, $text, $matches);

        $sections = array_values(array_unique($matches[1]));

        $toolNames = array_map(
            static fn(string $section): string => self::SECTION_TO_TOOL[$section],
            $sections,
        );

        $toolCalls = [];
        foreach ($toolNames as $index => $toolName) {
            $toolCalls[] = [
                'id' => 'cite_' . ($index + 1),
                'name' => $toolName,
                'source' => 'llm_citation',
            ];
        }

        // Keep bracket tags in the text so the chat UI can rewrite them to [[cite:N]]
        // superscripts (see prepareAssistantCitationState in copilot-chat.js).
        $cleanContent = $text;

        return new CitationResult(
            sections: $sections,
            toolNames: $toolNames,
            toolCalls: $toolCalls,
            cleanContent: $cleanContent,
        );
    }
}
