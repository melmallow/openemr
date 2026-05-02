<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Observability;

use GuzzleHttp\Client;

/**
 * Uploads eval test cases to a LangFuse Dataset as Dataset Items.
 *
 * LangFuse dataset API differences from LangSmith:
 *   - Dataset lookup: GET /api/public/datasets/{name}  (by name in path, not query param)
 *   - Item creation: POST /api/public/dataset-items    (uses `datasetName`, not `dataset_id`)
 *   - Item listing:  GET  /api/public/dataset-items?datasetName=...
 *   - Auth:          Basic Auth (publicKey:secretKey)  instead of x-api-key header
 *
 * Checks for an existing dataset named "clinical-copilot-evals" to avoid
 * duplicates, creates it if missing, then uploads each JSON test case file
 * as a Dataset Item with input, expectedOutput, and metadata.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
final class LangFuseDatasetUploader
{
    private const DATASET_NAME = 'clinical-copilot-evals';

    public function __construct(
        private readonly string $publicKey,
        private readonly string $secretKey,
        private readonly string $baseUrl = 'https://cloud.langfuse.com',
        private readonly ?Client $http = null,
    ) {
    }

    /**
     * Upload eval test cases from the given directory to a LangFuse Dataset.
     *
     * @return array{created: bool, dataset_name: string, items_uploaded: int}
     */
    public function upload(string $datasetsDir): array
    {
        $client  = $this->http ?? new Client(['timeout' => 10.0]);
        $headers = $this->getHeaders();

        $existing = $this->findDataset($client, $headers);
        $created  = false;

        if ($existing === null) {
            $this->createDataset($client, $headers);
            $created = true;
        }

        $files    = glob($datasetsDir . '/*.json') ?: [];
        sort($files);
        $uploaded = 0;

        foreach ($files as $file) {
            $raw     = file_get_contents($file);
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($decoded)) {
                continue;
            }

            /** @var array<string, mixed> $case */
            $case = $decoded;
            $this->createItem($client, $headers, $case, basename($file));
            $uploaded++;
        }

        return [
            'created'        => $created,
            'dataset_name'   => self::DATASET_NAME,
            'items_uploaded' => $uploaded,
        ];
    }

    /**
     * Fetch a mapping of case_id → dataset item ID from the LangFuse dataset.
     *
     * Returns an empty array when the dataset does not exist or has no items.
     *
     * @return array<string, string>
     */
    public function fetchExampleIdMap(): array
    {
        $client  = $this->http ?? new Client(['timeout' => 10.0]);
        $headers = $this->getHeaders();

        if ($this->findDataset($client, $headers) === null) {
            return [];
        }

        try {
            $response = $client->get($this->baseUrl . '/api/public/dataset-items', [
                'headers' => $headers,
                'query'   => ['datasetName' => self::DATASET_NAME, 'limit' => 100],
            ]);
        } catch (\Throwable) {
            return [];
        }

        $decoded = json_decode((string) $response->getBody(), true);
        if (!is_array($decoded) || !isset($decoded['data']) || !is_array($decoded['data'])) {
            return [];
        }

        $map = [];
        foreach ($decoded['data'] as $item) {
            if (!is_array($item)) {
                continue;
            }

            $id     = $item['id'] ?? null;
            $input  = $item['input'] ?? [];
            $caseId = is_array($input) ? ($input['case_id'] ?? null) : null;

            if (is_string($id) && is_string($caseId) && $caseId !== '') {
                $map[$caseId] = $id;
            }
        }

        return $map;
    }

    /**
     * Check whether the dataset exists.
     * Returns the dataset name on success, null when it does not exist.
     */
    private function findDataset(Client $client, array $headers): ?string
    {
        try {
            $response = $client->get(
                $this->baseUrl . '/api/public/datasets/' . rawurlencode(self::DATASET_NAME),
                ['headers' => $headers]
            );
            $data = json_decode((string) $response->getBody(), true);
            if (is_array($data) && isset($data['name']) && $data['name'] === self::DATASET_NAME) {
                return self::DATASET_NAME;
            }
        } catch (\Throwable) {
            // 404 → dataset does not exist yet.
        }

        return null;
    }

    private function createDataset(Client $client, array $headers): void
    {
        $client->post($this->baseUrl . '/api/public/datasets', [
            'headers' => $headers,
            'json'    => [
                'name'        => self::DATASET_NAME,
                'description' => 'Eval test cases for Clinical Co-Pilot covering all five use cases.',
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $case
     */
    private function createItem(Client $client, array $headers, array $case, string $filename): void
    {
        $rawId      = $case['id'] ?? $filename;
        $caseId     = is_string($rawId) ? $rawId : $filename;
        $rawCat     = $case['category'] ?? 'unknown';
        $category   = is_string($rawCat) ? $rawCat : 'unknown';
        $rawMsg     = $case['user_message'] ?? '';
        $userMsg    = is_string($rawMsg) ? $rawMsg : '';
        $assertions = $case['assertions'] ?? [];

        $client->post($this->baseUrl . '/api/public/dataset-items', [
            'headers' => $headers,
            'json'    => [
                'datasetName'    => self::DATASET_NAME,
                'input'          => [
                    'query'    => $userMsg,
                    'case_id'  => $caseId,
                    'category' => $category,
                ],
                'expectedOutput' => [
                    'assertions'  => $assertions,
                    'description' => is_string($case['description'] ?? null) ? $case['description'] : '',
                ],
                'metadata'       => [
                    'category' => $category,
                    'filename' => $filename,
                ],
            ],
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function getHeaders(): array
    {
        return [
            'Authorization' => 'Basic ' . base64_encode($this->publicKey . ':' . $this->secretKey),
            'Content-Type'  => 'application/json',
        ];
    }
}
