<?php

/**
 * Contract for executing clinical tools.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Melissa Hargis <melissahargis@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Melissa Hargis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

interface ToolExecutorInterface
{
    /**
     * Run a single tool by name.
     *
     * @return array<string, mixed>
     */
    public function executeOne(string $patientUuid, string $toolName): array;

    /**
     * Return the Anthropic tool-schema for every registered tool.
     *
     * @return list<array{name: string, description: string, input_schema: array<string, mixed>}>
     */
    public function getSchemas(): array;
}
