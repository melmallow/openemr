<?php

/**
 * Interface for the Python sidecar HTTP client.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Melissa Hargis <melissahargis@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Melissa Hargis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

interface SidecarClientInterface
{
    /**
     * @return array{
     *     extracted_data: array<string, mixed>|null,
     *     citations: list<array<string, mixed>>,
     *     tool_trace: list<array<string, mixed>>,
     *     error: string|null,
     * }
     */
    public function extract(string $fileBase64, string $docType, string $patientUuid, string $requestId = '', string $mediaType = 'application/pdf'): array;

    /**
     * @return array{
     *     evidence_chunks: list<array<string, mixed>>,
     *     citations: list<array<string, mixed>>,
     *     tool_trace: list<array<string, mixed>>,
     * }
     */
    public function retrieve(string $query, array $context = [], string $requestId = ''): array;

    /**
     * @return array{
     *     final_answer: string|null,
     *     extracted_data: array<string, mixed>|null,
     *     evidence_chunks: list<array<string, mixed>>,
     *     citations: list<array<string, mixed>>,
     *     tool_trace: list<array<string, mixed>>,
     *     error: string|null,
     * }
     */
    public function orchestrate(
        string $message,
        string $patientUuid,
        ?string $fileBase64 = null,
        ?string $docType = null,
        string $requestId = '',
        string $parentObservationId = '',
        string $patientContext = '',
        array $documentReferences = [],
        array $previousExtractions = [],
        array $documentFiles = [],
    ): array;
}
