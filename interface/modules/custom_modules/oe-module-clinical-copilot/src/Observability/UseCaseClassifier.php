<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Observability;

/**
 * Classifies a copilot chat message into a use case tag for LangSmith filtering.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
final class UseCaseClassifier
{
    public static function classify(string $message): string
    {
        $n = strtolower($message);

        if (str_contains($n, 'brief')) {
            return 'pre_visit';
        }

        if (str_contains($n, 'medication') || str_contains($n, 'prescription') || str_contains($n, 'drug') || str_contains($n, 'interaction')) {
            return 'medications';
        }

        if (str_contains($n, 'lab') || str_contains($n, 'a1c') || str_contains($n, 'abnormal') || str_contains($n, 'result')) {
            return 'labs';
        }

        if (str_contains($n, 'visit') || str_contains($n, 'encounter') || str_contains($n, 'last time') || str_contains($n, 'seen in')) {
            return 'visit_history';
        }

        if (str_contains($n, 'due') || str_contains($n, 'preventive') || str_contains($n, 'screening') || str_contains($n, 'overdue')) {
            return 'preventive_care';
        }

        if (str_contains($n, 'prognosis') || str_contains($n, 'prognostic') || str_contains($n, 'survival rate') || str_contains($n, 'life expectancy') || str_contains($n, 'staging') || str_contains($n, 'mortality') || str_contains($n, 'nyha') || str_contains($n, 'charlson') || str_contains($n, 'meld') || str_contains($n, 'gold stag')) {
            return 'prognosis';
        }

        return 'general';
    }
}
