<?php

/**
 * HTTP client for the Python copilot sidecar service.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Melissa Hargis <melissahargis@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Melissa Hargis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final readonly class SidecarClient implements SidecarClientInterface
{
    private const TIMEOUT_SECONDS = 120;
    private const DEFAULT_BASE_URL = 'http://copilot-sidecar.railway.internal:8080';

    public function __construct(
        private ?Client $http = null,
        private string $baseUrl = '',
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    private function resolveBaseUrl(): string
    {
        if ($this->baseUrl !== '') {
            return $this->baseUrl;
        }

        return getenv('COPILOT_SIDECAR_URL') ?: self::DEFAULT_BASE_URL;
    }

    public function extract(string $fileBase64, string $docType, string $patientUuid, string $requestId = '', string $mediaType = 'application/pdf'): array
    {
        return $this->post('/extract', [
            'file' => $fileBase64,
            'doc_type' => $docType,
            'patient_uuid' => $patientUuid,
            'media_type' => $mediaType,
            'request_id' => $requestId,
        ]) ?? [
            'extracted_data' => null,
            'citations' => [],
            'tool_trace' => [],
            'error' => 'sidecar_unavailable',
        ];
    }

    public function retrieve(string $query, array $context = [], string $requestId = ''): array
    {
        return $this->post('/retrieve', [
            'query' => $query,
            'context' => $context,
            'request_id' => $requestId,
        ]) ?? [
            'evidence_chunks' => [],
            'citations' => [],
            'tool_trace' => [],
        ];
    }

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
    ): array {
        $payload = [
            'message' => $message,
            'patient_uuid' => $patientUuid,
            'request_id' => $requestId,
            'parent_observation_id' => $parentObservationId,
            'patient_context' => $patientContext,
            'document_references' => $documentReferences,
        ];
        if ($previousExtractions !== []) {
            $payload['previous_extractions'] = $previousExtractions;
        }
        if ($documentFiles !== []) {
            $payload['document_files'] = $documentFiles;
        }
        if ($fileBase64 !== null) {
            $payload['file'] = $fileBase64;
        }
        if ($docType !== null) {
            $payload['doc_type'] = $docType;
        }

        return $this->post('/orchestrate', $payload) ?? [
            'final_answer' => 'Document analysis is temporarily unavailable.',
            'extracted_data' => null,
            'evidence_chunks' => [],
            'citations' => [],
            'tool_trace' => [],
            'error' => 'sidecar_unavailable',
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function post(string $path, array $payload): ?array
    {
        $client = $this->http ?? new Client([
            'base_uri' => $this->resolveBaseUrl(),
            'timeout' => self::TIMEOUT_SECONDS,
        ]);

        try {
            $response = $client->post($path, [
                'json' => $payload,
                'timeout' => self::TIMEOUT_SECONDS,
            ]);
        } catch (GuzzleException $e) {
            $this->logger->warning('Sidecar request failed', [
                'path' => $path,
                'exception' => $e,
            ]);
            return null;
        }

        if ($response->getStatusCode() !== 200) {
            $this->logger->warning('Sidecar returned non-200', [
                'path' => $path,
                'status' => $response->getStatusCode(),
            ]);
            return null;
        }

        $body = json_decode((string) $response->getBody(), true);
        return is_array($body) ? $body : null;
    }
}
