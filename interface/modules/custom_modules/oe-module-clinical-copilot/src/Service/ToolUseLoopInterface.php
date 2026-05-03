<?php

/**
 * Interface for the agentic tool-use loop.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Melissa Hargis <melissahargis@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Melissa Hargis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

interface ToolUseLoopInterface
{
    /**
     * @param string                                          $system       System prompt
     * @param list<array<string, mixed>>                      $messages     Conversation messages
     * @param list<array{name: string, description: string, input_schema: array<string, mixed>}> $toolSchemas
     * @param string                                          $patientUuid  Injected server-side
     * @param string                                          $parentRunId  Tracing parent span
     */
    public function run(
        string $system,
        array $messages,
        array $toolSchemas,
        string $patientUuid,
        string $parentRunId = '',
    ): ToolUseResult;
}
