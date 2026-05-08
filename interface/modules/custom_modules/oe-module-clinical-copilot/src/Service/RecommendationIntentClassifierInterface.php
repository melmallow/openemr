<?php

/**
 * Interface for routing classifier that detects recommendation intent.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Melissa Hargis <melissahargis@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Melissa Hargis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

interface RecommendationIntentClassifierInterface
{
    /**
     * @return array{
     *   intent: 'clinical_recommendation'|'general_chart_qa',
     *   confidence: float,
     *   fallback_used: bool,
     *   reason: string
     * }
     */
    public function classify(string $message): array;
}
