<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

/**
 * Maps OpenEMR procedure_result.abnormal list option_ids to compact display suffixes.
 *
 * list_id proc_res_abnormal uses option_id "no" for not-abnormal and "yes" for abnormal (HL7 A);
 * the legacy formatter uppercased these to [NO] / [YES], which read as verification noise to users
 * and invited the model to paraphrase them as "Source: Yes".
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Melissa Hargis <melissa@gauntletai.com>
 * @copyright Copyright (c) 2026 Melissa Hargis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
final class LabAbnormalLabel
{
    /**
     * Suffix to append after a numeric lab value (e.g. " [H]") or empty when not flagged abnormal.
     */
    public static function inlineSuffix(mixed $abnormal): string
    {
        if ($abnormal === null || !is_scalar($abnormal)) {
            return '';
        }
        $raw = trim((string) $abnormal);
        if ($raw === '') {
            return '';
        }

        $key = strtolower($raw);

        return match ($key) {
            'no', 'normal', 'n', 'neg', 'negative', 'none' => '',
            'yes', 'abnormal' => ' [A]',
            'high' => ' [H]',
            'low' => ' [L]',
            'vhigh' => ' [HH]',
            'vlow' => ' [LL]',
            'h' => ' [H]',
            'l' => ' [L]',
            'a' => ' [A]',
            'hh' => ' [HH]',
            'll' => ' [LL]',
            default => '',
        };
    }
}
