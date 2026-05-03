<?php

/**
 * Value object returned by ToolUseLoop after the LLM tool-use cycle completes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Melissa Hargis <melissahargis@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Melissa Hargis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

final readonly class ToolUseResult
{
    /**
     * @param list<array<string, mixed>>          $contentBlocks     Final LLM content blocks
     * @param array<string, array<string, mixed>> $toolResults       Tool results keyed by tool name
     * @param list<string>                        $toolsCalled       Ordered list of tool names invoked
     * @param int                                 $iterations        Number of loop iterations used
     * @param int                                 $totalInputTokens
     * @param int                                 $totalOutputTokens
     * @param string                              $stopReason        'end_turn'|'max_iterations'|'timeout'|'error'
     */
    public function __construct(
        public array $contentBlocks,
        public array $toolResults,
        public array $toolsCalled,
        public int $iterations,
        public int $totalInputTokens,
        public int $totalOutputTokens,
        public string $stopReason,
    ) {
    }
}
