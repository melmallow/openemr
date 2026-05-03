<?php

/**
 * Pre-fetches all clinical tool data for a patient, with Redis-backed caching.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Melissa Hargis <melissahargis@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Melissa Hargis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class PatientDataPrefetcher
{
    /** @var list<string> */
    public const ALL_TOOLS = [
        'get_patient_demographics',
        'get_active_medications',
        'get_problem_list',
        'get_allergies',
        'get_recent_labs',
        'get_vital_signs',
        'get_encounter_history',
        'get_immunizations',
        'get_preventive_care_gaps',
        'check_drug_interactions',
    ];

    public function __construct(
        private readonly ToolExecutorInterface $toolExecutor = new ToolExecutor(),
        private readonly CacheServiceInterface $cacheService = new CacheService(),
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Fetch all clinical data for a patient, using cache where available.
     *
     * @return array<string, array<string, mixed>>
     */
    public function fetchAll(string $patientUuid): array
    {
        $results = [];

        foreach (self::ALL_TOOLS as $toolName) {
            $cacheKey = "copilot:{$patientUuid}:{$toolName}";
            $cached = $this->cacheService->get($cacheKey);

            if (is_array($cached)) {
                $results[$toolName] = $cached;
                continue;
            }

            try {
                $toolResult = $this->toolExecutor->executeOne($patientUuid, $toolName);
            } catch (\Throwable $e) {
                $toolResult = ['error' => 'tool_exception', 'message' => 'Failed to fetch ' . $toolName];
                $this->logger->warning('Tool fetch failed', [
                    'tool'      => $toolName,
                    'reason'    => 'tool_exception',
                    'exception' => $e,
                ]);
            }

            if (array_key_exists('error', $toolResult) && $toolResult['error'] !== 'tool_exception') {
                $this->logger->warning('Tool fetch failed', [
                    'tool'   => $toolName,
                    'reason' => $toolResult['error'],
                ]);
            }

            $results[$toolName] = $toolResult;

            if (!array_key_exists('error', $toolResult)) {
                $this->cacheService->set($cacheKey, $toolResult);
            }
        }

        return $results;
    }
}
