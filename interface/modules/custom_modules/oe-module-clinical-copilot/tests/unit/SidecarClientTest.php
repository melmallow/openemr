<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use OpenEMR\Modules\ClinicalCopilot\Service\SidecarClient;
use PHPUnit\Framework\TestCase;

final class SidecarClientTest extends TestCase
{
    public function testOrchestrateReturnsFullState(): void
    {
        $responseBody = json_encode([
            'final_answer' => 'Based on the ADA guidelines...',
            'extracted_data' => null,
            'evidence_chunks' => [['text' => 'A1c target < 7%']],
            'citations' => [['source_type' => 'guideline', 'source_id' => 'ada_2024.pdf']],
            'tool_trace' => [['node' => 'supervisor'], ['node' => 'evidence_retriever'], ['node' => 'synthesizer']],
            'error' => null,
        ], JSON_THROW_ON_ERROR);

        $mock = new MockHandler([new Response(200, [], $responseBody)]);
        $http = new Client(['handler' => HandlerStack::create($mock)]);

        $client = new SidecarClient($http);
        $result = $client->orchestrate('What is the A1c target?', 'patient-uuid-1');

        $this->assertSame('Based on the ADA guidelines...', $result['final_answer']);
        $this->assertCount(3, $result['tool_trace']);
        $this->assertNull($result['error']);
    }

    public function testOrchestrateWithFileUpload(): void
    {
        $responseBody = json_encode([
            'final_answer' => 'Lab results show elevated A1c...',
            'extracted_data' => ['results' => [['test_name' => 'Hemoglobin A1c']]],
            'evidence_chunks' => [],
            'citations' => [['source_type' => 'lab_pdf']],
            'tool_trace' => [['node' => 'supervisor'], ['node' => 'intake_extractor'], ['node' => 'synthesizer']],
            'error' => null,
        ], JSON_THROW_ON_ERROR);

        $mock = new MockHandler([new Response(200, [], $responseBody)]);
        $http = new Client(['handler' => HandlerStack::create($mock)]);

        $client = new SidecarClient($http);
        $result = $client->orchestrate(
            'Summarize this lab report',
            'patient-uuid-1',
            base64_encode('fake-pdf-bytes'),
            'lab_pdf'
        );

        $this->assertNotNull($result['extracted_data']);
        $this->assertSame('Hemoglobin A1c', $result['extracted_data']['results'][0]['test_name']);
    }

    public function testOrchestrateReturnsErrorOnConnectionFailure(): void
    {
        $mock = new MockHandler([
            new \GuzzleHttp\Exception\ConnectException(
                'Connection refused',
                new \GuzzleHttp\Psr7\Request('POST', '/orchestrate')
            ),
        ]);
        $http = new Client(['handler' => HandlerStack::create($mock)]);

        $client = new SidecarClient($http);
        $result = $client->orchestrate('test', 'patient-1');

        $this->assertSame('sidecar_unavailable', $result['error']);
        $this->assertSame('Document analysis is temporarily unavailable.', $result['final_answer']);
    }
}
