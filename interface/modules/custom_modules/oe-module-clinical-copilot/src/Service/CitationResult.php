<?php

/**
 * CitationResult — value object holding parsed citation data from LLM responses.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Melissa Hargis <melissa@gauntletai.com>
 * @copyright Copyright (c) 2026 Melissa Hargis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

/**
 * @phpstan-type ToolCall array{id: string, name: string, source: string}
 */
final readonly class CitationResult
{
    /**
     * @param list<string> $sections Unique section labels found (e.g., 'medications', 'labs')
     * @param list<string> $toolNames Mapped tool names (e.g., 'get_active_medications')
     * @param list<ToolCall> $toolCalls Metadata array matching frontend contract
     * @param string $cleanContent Response text (inline [section] tags preserved for UI cite anchors)
     */
    public function __construct(
        public array $sections,
        public array $toolNames,
        public array $toolCalls,
        public string $cleanContent,
    ) {
    }
}
