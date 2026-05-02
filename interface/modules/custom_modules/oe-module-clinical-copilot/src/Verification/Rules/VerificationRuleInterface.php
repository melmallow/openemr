<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Verification\Rules;

/**
 * Contract for domain verification rules that check copilot response payloads.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
interface VerificationRuleInterface
{
    /**
     * Check the payload for domain-specific issues.
     *
     * @param array<string, mixed> $payload
     * @return string|null A human-readable violation/warning message, or null if the check passes.
     */
    public function check(array $payload): ?string;
}
