<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Verification\Rules;

/**
 * Shared numeric parsing for verification rules.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
final class NumericParser
{
    public static function toFloat(mixed $v): ?float
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_numeric($v)) {
            return (float) $v;
        }
        if (!is_string($v)) {
            return null;
        }
        if (preg_match('/-?\d+(?:\.\d+)?/', $v, $m)) {
            return (float) $m[0];
        }

        return null;
    }
}
