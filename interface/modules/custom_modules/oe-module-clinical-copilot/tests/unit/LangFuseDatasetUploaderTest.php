<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use OpenEMR\Modules\ClinicalCopilot\Observability\LangFuseDatasetUploader;
use PHPUnit\Framework\TestCase;

final class LangFuseDatasetUploaderTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $history;
    private MockHandler $mockHandler;

    protected function setUp(): void
    {
        $this->history     = [];
        $this->mockHandler = new MockHandler();
    }

    private function createClient(): Client
    {
        $stack = HandlerStack::create($this->mockHandler);
        $stack->push(Middleware::history($this->history));
        return new Client(['handler' => $stack]);
    }

    private function createUploader(?Client $client = null): LangFuseDatasetUploader
    {
        return new LangFuseDatasetUploader(
            'test-public-key',
            'test-secret-key',
            'https://langfuse.test',
            $client ?? $this->createClient(),
        );
    }

    private function datasetsDir(): string
    {
        return dirname(__DIR__) . '/eval/datasets';
    }

    /**
     * @return array<string, mixed>
     */
    private function payloadAt(int $index): array
    {
        $entry = $this->history[$index] ?? null;
        $this->assertNotNull($entry, "No request at index {$index}");
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $entry['request']->getBody(), true);
        return $decoded;
    }

    // =========================================================================
    // Auth
    // =========================================================================

    public function testRequestsUseBasicAuth(): void
    {
        // GET /datasets/{name} → 404 (dataset not found), POST /datasets, then item POSTs
        $this->mockHandler->append(new Response(404, [], '{"message":"Not found"}'));
        $this->mockHandler->append(new Response(200, [], '{"name":"clinical-copilot-evals"}'));
        for ($i = 0; $i < 20; $i++) {
            $this->mockHandler->append(new Response(200, [], '{"id":"item-' . $i . '"}'));
        }

        $this->createUploader()->upload($this->datasetsDir());

        $authHeader = $this->history[0]['request']->getHeaderLine('Authorization');
        $this->assertStringStartsWith('Basic ', $authHeader);
        $decoded = base64_decode(substr($authHeader, 6));
        $this->assertSame('test-public-key:test-secret-key', $decoded);
    }

    // =========================================================================
    // upload() — dataset creation
    // =========================================================================

    public function testCreatesDatasetWhenNotFound(): void
    {
        // GET /datasets/{name} → 404
        $this->mockHandler->append(new Response(404, [], '{"message":"Not found"}'));
        // POST /datasets → success
        $this->mockHandler->append(new Response(200, [], '{"name":"clinical-copilot-evals"}'));
        // Queue enough responses for item creation
        for ($i = 0; $i < 20; $i++) {
            $this->mockHandler->append(new Response(200, [], '{"id":"item-' . $i . '"}'));
        }

        $result = $this->createUploader()->upload($this->datasetsDir());

        $this->assertTrue($result['created']);
        $this->assertSame('clinical-copilot-evals', $result['dataset_name']);
        $this->assertGreaterThan(0, $result['items_uploaded']);

        // Verify GET was called to check existing dataset
        $getRequest = $this->history[0]['request'];
        $this->assertSame('GET', $getRequest->getMethod());
        $this->assertStringContainsString('clinical-copilot-evals', (string) $getRequest->getUri());

        // Verify POST was called to create dataset
        $postPayload = $this->payloadAt(1);
        $this->assertSame('clinical-copilot-evals', $postPayload['name']);
    }

    public function testSkipsCreationWhenDatasetExists(): void
    {
        // GET /datasets/{name} → 200 (dataset found)
        $this->mockHandler->append(
            new Response(200, [], json_encode(['name' => 'clinical-copilot-evals', 'id' => 'ds-abc']))
        );
        // Queue item creation responses
        for ($i = 0; $i < 20; $i++) {
            $this->mockHandler->append(new Response(200, [], '{"id":"item-' . $i . '"}'));
        }

        $result = $this->createUploader()->upload($this->datasetsDir());

        $this->assertFalse($result['created']);
        $this->assertSame('clinical-copilot-evals', $result['dataset_name']);

        // Second request should be an item creation (POST /dataset-items), not dataset creation
        $secondRequest = $this->history[1]['request'];
        $this->assertSame('POST', $secondRequest->getMethod());
        $secondPayload = $this->payloadAt(1);
        $this->assertArrayHasKey('datasetName', $secondPayload);
        $this->assertSame('clinical-copilot-evals', $secondPayload['datasetName']);
    }

    // =========================================================================
    // upload() — item structure
    // =========================================================================

    public function testUploadedItemsHaveCorrectStructure(): void
    {
        // Dataset exists
        $this->mockHandler->append(
            new Response(200, [], json_encode(['name' => 'clinical-copilot-evals']))
        );
        // Item creation responses
        for ($i = 0; $i < 20; $i++) {
            $this->mockHandler->append(new Response(200, [], '{"id":"item-' . $i . '"}'));
        }

        $this->createUploader()->upload($this->datasetsDir());

        // First item creation is at index 1 (after the dataset GET)
        $itemPayload = $this->payloadAt(1);

        $this->assertSame('clinical-copilot-evals', $itemPayload['datasetName']);
        $this->assertArrayHasKey('input', $itemPayload);
        $this->assertArrayHasKey('query', $itemPayload['input']);
        $this->assertArrayHasKey('case_id', $itemPayload['input']);
        $this->assertArrayHasKey('category', $itemPayload['input']);
        $this->assertArrayHasKey('expectedOutput', $itemPayload);
        $this->assertArrayHasKey('assertions', $itemPayload['expectedOutput']);
        $this->assertArrayHasKey('metadata', $itemPayload);
        $this->assertArrayHasKey('category', $itemPayload['metadata']);
        $this->assertArrayHasKey('filename', $itemPayload['metadata']);
    }

    // =========================================================================
    // fetchExampleIdMap()
    // =========================================================================

    public function testFetchExampleIdMapReturnsMappingFromDatasetItems(): void
    {
        // GET /datasets/{name} → 200
        $this->mockHandler->append(
            new Response(200, [], json_encode(['name' => 'clinical-copilot-evals']))
        );
        // GET /dataset-items?datasetName=...
        $this->mockHandler->append(
            new Response(200, [], json_encode([
                'data' => [
                    ['id' => 'item-aaa', 'input' => ['case_id' => 'briefing-001', 'query' => 'test']],
                    ['id' => 'item-bbb', 'input' => ['case_id' => 'medrec-001', 'query' => 'test']],
                    ['id' => 'item-ccc', 'input' => ['case_id' => 'labs-001', 'query' => 'test']],
                ],
                'meta' => ['totalItems' => 3],
            ]))
        );

        $map = $this->createUploader()->fetchExampleIdMap();

        $this->assertSame('item-aaa', $map['briefing-001']);
        $this->assertSame('item-bbb', $map['medrec-001']);
        $this->assertSame('item-ccc', $map['labs-001']);
        $this->assertCount(3, $map);

        // Verify the items endpoint was called with the correct query param
        $itemsRequest = $this->history[1]['request'];
        $this->assertSame('GET', $itemsRequest->getMethod());
        $this->assertStringContainsString('/api/public/dataset-items', (string) $itemsRequest->getUri());
        $this->assertStringContainsString('datasetName=clinical-copilot-evals', (string) $itemsRequest->getUri());
    }

    public function testFetchExampleIdMapReturnsEmptyWhenDatasetNotFound(): void
    {
        // GET /datasets/{name} → 404
        $this->mockHandler->append(new Response(404, [], '{"message":"Not found"}'));

        $map = $this->createUploader()->fetchExampleIdMap();

        $this->assertSame([], $map);
        // Only one HTTP call (no items request)
        $this->assertCount(1, $this->history);
    }

    public function testFetchExampleIdMapReturnsEmptyOnHttpError(): void
    {
        // Dataset exists
        $this->mockHandler->append(
            new Response(200, [], json_encode(['name' => 'clinical-copilot-evals']))
        );
        // Items request fails
        $this->mockHandler->append(new Response(500, [], '{"error":"server error"}'));

        // Guzzle throws on 5xx by default? No — only if http_errors is true.
        // With the default client (no throw_exceptions), 500 is returned as Response.
        // But json_decode may not match expected structure.
        $map = $this->createUploader()->fetchExampleIdMap();

        // 500 body is not the expected shape → returns empty
        $this->assertSame([], $map);
    }
}
