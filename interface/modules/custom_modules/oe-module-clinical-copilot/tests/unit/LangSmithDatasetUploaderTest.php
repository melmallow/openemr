<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use OpenEMR\Modules\ClinicalCopilot\Observability\LangSmithDatasetUploader;
use PHPUnit\Framework\TestCase;

final class LangSmithDatasetUploaderTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $history;
    private MockHandler $mockHandler;

    protected function setUp(): void
    {
        putenv('COPILOT_LANGSMITH_API_KEY=test-api-key');
        $this->history = [];
        $this->mockHandler = new MockHandler();
    }

    protected function tearDown(): void
    {
        putenv('COPILOT_LANGSMITH_API_KEY');
    }

    /**
     * @return array<string, mixed>
     */
    private function payloadAt(int $index): array
    {
        $entry = $this->history[$index] ?? null;
        $this->assertNotNull($entry, "No HTTP request captured at index {$index}");
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $entry['request']->getBody(), true);
        return $decoded;
    }

    public function testCreatesDatasetWhenNotFound(): void
    {
        // First call: GET /datasets (returns empty list — dataset not found)
        // Second call: POST /datasets (create dataset, returns id)
        $this->mockHandler->append(
            new Response(200, [], json_encode([])),
            new Response(200, [], json_encode(['id' => 'ds-123'])),
        );
        // Queue responses for example creation (one per test case file)
        for ($i = 0; $i < 20; $i++) {
            $this->mockHandler->append(new Response(200, [], json_encode(['id' => 'ex-' . $i])));
        }

        $client = $this->createClient();
        $uploader = new LangSmithDatasetUploader('test-api-key', $client);

        $result = $uploader->upload($this->datasetsDir());

        $this->assertTrue($result['created']);
        $this->assertSame('ds-123', $result['dataset_id']);
        $this->assertGreaterThan(0, $result['examples_uploaded']);

        // Verify GET was called to check for existing dataset
        $getRequest = $this->history[0]['request'];
        $this->assertSame('GET', $getRequest->getMethod());

        // Verify POST was called to create dataset
        $postPayload = $this->payloadAt(1);
        $this->assertSame('clinical-copilot-evals', $postPayload['name']);
    }

    public function testSkipsCreationWhenDatasetExists(): void
    {
        // GET /datasets returns existing dataset
        $this->mockHandler->append(
            new Response(200, [], json_encode([['id' => 'existing-ds', 'name' => 'clinical-copilot-evals']])),
        );
        // Queue responses for example creation
        for ($i = 0; $i < 20; $i++) {
            $this->mockHandler->append(new Response(200, [], json_encode(['id' => 'ex-' . $i])));
        }

        $client = $this->createClient();
        $uploader = new LangSmithDatasetUploader('test-api-key', $client);

        $result = $uploader->upload($this->datasetsDir());

        $this->assertFalse($result['created']);
        $this->assertSame('existing-ds', $result['dataset_id']);

        // Should NOT have a POST to create dataset (only GET + example POSTs)
        $secondRequest = $this->history[1]['request'];
        $this->assertSame('POST', $secondRequest->getMethod());
        $secondPayload = $this->payloadAt(1);
        // This should be an example creation, not a dataset creation
        $this->assertArrayHasKey('inputs', $secondPayload);
    }

    public function testUploadsExamplesWithCorrectStructure(): void
    {
        // Dataset exists
        $this->mockHandler->append(
            new Response(200, [], json_encode([['id' => 'ds-456', 'name' => 'clinical-copilot-evals']])),
        );
        // Queue one example response
        for ($i = 0; $i < 20; $i++) {
            $this->mockHandler->append(new Response(200, [], json_encode(['id' => 'ex-' . $i])));
        }

        $client = $this->createClient();
        $uploader = new LangSmithDatasetUploader('test-api-key', $client);

        $uploader->upload($this->datasetsDir());

        // Find the first example creation call (index 1, after the GET)
        $exPayload = $this->payloadAt(1);

        $this->assertSame('ds-456', $exPayload['dataset_id']);
        $this->assertArrayHasKey('inputs', $exPayload);
        $this->assertArrayHasKey('query', $exPayload['inputs']);
        $this->assertArrayHasKey('case_id', $exPayload['inputs']);
        $this->assertArrayHasKey('category', $exPayload['inputs']);
        $this->assertArrayHasKey('outputs', $exPayload);
        $this->assertArrayHasKey('metadata', $exPayload);
        $this->assertArrayHasKey('category', $exPayload['metadata']);
    }

    public function testFetchExamplesReturnsMapping(): void
    {
        // GET /datasets returns existing dataset
        $this->mockHandler->append(
            new Response(200, [], (string) json_encode([['id' => 'ds-789', 'name' => 'clinical-copilot-evals']])),
        );
        // GET /examples returns examples with inputs containing case_id
        $this->mockHandler->append(
            new Response(200, [], (string) json_encode([
                ['id' => 'ex-aaa', 'inputs' => ['case_id' => 'briefing-001', 'query' => 'test']],
                ['id' => 'ex-bbb', 'inputs' => ['case_id' => 'medrec-001', 'query' => 'test']],
                ['id' => 'ex-ccc', 'inputs' => ['case_id' => 'labs-001', 'query' => 'test']],
            ])),
        );

        $client = $this->createClient();
        $uploader = new LangSmithDatasetUploader('test-api-key', $client);

        $map = $uploader->fetchExampleIdMap();

        $this->assertSame('ex-aaa', $map['briefing-001']);
        $this->assertSame('ex-bbb', $map['medrec-001']);
        $this->assertSame('ex-ccc', $map['labs-001']);
        $this->assertCount(3, $map);

        // Verify the examples endpoint was called with the dataset ID
        $examplesRequest = $this->history[1]['request'];
        $this->assertSame('GET', $examplesRequest->getMethod());
        $this->assertStringContainsString('/examples', (string) $examplesRequest->getUri());
        $this->assertStringContainsString('dataset_id=ds-789', (string) $examplesRequest->getUri());
    }

    public function testFetchExamplesReturnsEmptyWhenNoDataset(): void
    {
        // GET /datasets returns empty list
        $this->mockHandler->append(
            new Response(200, [], (string) json_encode([])),
        );

        $client = $this->createClient();
        $uploader = new LangSmithDatasetUploader('test-api-key', $client);

        $map = $uploader->fetchExampleIdMap();

        $this->assertSame([], $map);
    }

    private function createClient(): Client
    {
        $handlerStack = HandlerStack::create($this->mockHandler);
        $handlerStack->push(Middleware::history($this->history));
        return new Client(['handler' => $handlerStack]);
    }

    private function datasetsDir(): string
    {
        return dirname(__DIR__) . '/eval/datasets';
    }
}
