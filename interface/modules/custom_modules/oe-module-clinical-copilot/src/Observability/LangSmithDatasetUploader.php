<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Observability;

use GuzzleHttp\Client;

/**
 * Uploads eval test cases to a LangSmith Dataset as Examples.
 *
 * Checks for an existing dataset named "clinical-copilot-evals" to avoid
 * duplicates, creates it if missing, then uploads each JSON test case file
 * as an Example with inputs, outputs, and metadata.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
final class LangSmithDatasetUploader
{
    private const API_BASE = 'https://api.smith.langchain.com';
    private const DATASET_NAME = 'clinical-copilot-evals';

    public function __construct(
        private readonly string $apiKey,
        private readonly ?Client $http = null,
    ) {
    }

    /**
     * Upload eval test cases from the given directory to LangSmith.
     *
     * @return array{created: bool, dataset_id: string, examples_uploaded: int}
     */
    public function upload(string $datasetsDir): array
    {
        $client = $this->http ?? new Client(['timeout' => 10.0]);

        // Check if dataset already exists
        $existing = $this->findDataset($client);
        $created = false;

        if ($existing !== null) {
            $datasetId = $existing;
        } else {
            $datasetId = $this->createDataset($client);
            $created = true;
        }

        // Upload each test case as an example
        $files = glob($datasetsDir . '/*.json') ?: [];
        sort($files);
        $uploaded = 0;

        foreach ($files as $file) {
            $raw = file_get_contents($file);
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($decoded)) {
                continue;
            }
            /** @var array<string, mixed> $case */
            $case = $decoded;

            $this->createExample($client, $datasetId, $case, basename($file));
            $uploaded++;
        }

        return [
            'created' => $created,
            'dataset_id' => $datasetId,
            'examples_uploaded' => $uploaded,
        ];
    }

    /**
     * Fetch a mapping of case_id → example_id from the LangSmith dataset.
     *
     * Returns an empty array if the dataset does not exist or has no examples.
     *
     * @return array<string, string>
     */
    public function fetchExampleIdMap(): array
    {
        $client = $this->http ?? new Client(['timeout' => 10.0]);

        $datasetId = $this->findDataset($client);
        if ($datasetId === null) {
            return [];
        }

        try {
            $response = $client->get(self::API_BASE . '/examples', [
                'headers' => $this->getHeaders(),
                'query' => ['dataset_id' => $datasetId],
            ]);
        } catch (\Throwable) {
            return [];
        }

        $decoded = json_decode((string) $response->getBody(), true);
        if (!is_array($decoded)) {
            return [];
        }

        $map = [];
        foreach ($decoded as $example) {
            if (!is_array($example)) {
                continue;
            }
            $id = $example['id'] ?? null;
            $inputs = $example['inputs'] ?? [];
            $caseId = is_array($inputs) ? ($inputs['case_id'] ?? null) : null;
            if (is_string($id) && is_string($caseId) && $caseId !== '') {
                $map[$caseId] = $id;
            }
        }

        return $map;
    }

    private function findDataset(Client $client): ?string
    {
        $response = $client->get(self::API_BASE . '/datasets', [
            'headers' => $this->getHeaders(),
            'query' => ['name' => self::DATASET_NAME],
        ]);

        $decoded = json_decode((string) $response->getBody(), true);
        if (!is_array($decoded)) {
            return null;
        }

        foreach ($decoded as $ds) {
            if (!is_array($ds)) {
                continue;
            }
            $name = $ds['name'] ?? null;
            $id = $ds['id'] ?? null;
            if ($name === self::DATASET_NAME && is_string($id)) {
                return $id;
            }
        }

        return null;
    }

    private function createDataset(Client $client): string
    {
        $response = $client->post(self::API_BASE . '/datasets', [
            'headers' => $this->getHeaders(),
            'json' => [
                'name' => self::DATASET_NAME,
                'description' => 'Eval test cases for Clinical Co-Pilot covering all five use cases.',
            ],
        ]);

        $data = json_decode((string) $response->getBody(), true);
        if (!is_array($data) || !isset($data['id']) || !is_string($data['id'])) {
            return '';
        }
        return $data['id'];
    }

    /**
     * @param array<string, mixed> $case
     */
    private function createExample(Client $client, string $datasetId, array $case, string $filename): void
    {
        $rawId = $case['id'] ?? $filename;
        $caseId = is_string($rawId) ? $rawId : $filename;
        $rawCategory = $case['category'] ?? 'unknown';
        $category = is_string($rawCategory) ? $rawCategory : 'unknown';
        $rawMessage = $case['user_message'] ?? '';
        $userMessage = is_string($rawMessage) ? $rawMessage : '';
        $assertions = $case['assertions'] ?? [];

        $client->post(self::API_BASE . '/examples', [
            'headers' => $this->getHeaders(),
            'json' => [
                'dataset_id' => $datasetId,
                'inputs' => [
                    'query' => $userMessage,
                    'case_id' => $caseId,
                    'category' => $category,
                ],
                'outputs' => [
                    'assertions' => $assertions,
                    'description' => is_string($case['description'] ?? null) ? $case['description'] : '',
                ],
                'metadata' => [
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
            'x-api-key' => $this->apiKey,
            'Content-Type' => 'application/json',
        ];
    }
}
