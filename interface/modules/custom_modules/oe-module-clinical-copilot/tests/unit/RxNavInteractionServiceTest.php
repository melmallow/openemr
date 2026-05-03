<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use OpenEMR\Modules\ClinicalCopilot\Service\CacheServiceInterface;
use OpenEMR\Modules\ClinicalCopilot\Service\RxNavInteractionService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class RxNavInteractionServiceTest extends TestCase
{
    private CacheServiceInterface&MockObject $cache;

    protected function setUp(): void
    {
        $this->cache = $this->createMock(CacheServiceInterface::class);
        $this->cache->method('get')->willReturn(null);
    }

    // --- resolveRxCui tests (RxNav API — still operational) ---

    public function testResolveRxCuiReturnsIdForKnownDrug(): void
    {
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'idGroup' => [
                    'name' => 'loratadine',
                    'rxnormId' => ['7078'],
                ],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);

        $service = new RxNavInteractionService($client, $this->cache);
        $cui = $service->resolveRxCui('Loratadine');

        $this->assertSame('7078', $cui);
    }

    public function testResolveRxCuiReturnsNullForUnknownDrug(): void
    {
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'idGroup' => [
                    'name' => 'notarealdrug',
                ],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);

        $service = new RxNavInteractionService($client, $this->cache);
        $cui = $service->resolveRxCui('notarealdrug');

        $this->assertNull($cui);
    }

    public function testResolveRxCuiReturnsCachedValue(): void
    {
        $cache = $this->createMock(CacheServiceInterface::class);
        $cache->method('get')
            ->with('rxnav:rxcui:loratadine')
            ->willReturn('7078');

        $mock = new MockHandler([]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);

        $service = new RxNavInteractionService($client, $cache);
        $cui = $service->resolveRxCui('Loratadine');

        $this->assertSame('7078', $cui);
    }

    public function testResolveRxCuiReturnsNullOnHttpError(): void
    {
        $mock = new MockHandler([
            new Response(500, [], 'Internal Server Error'),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);

        $service = new RxNavInteractionService($client, $this->cache);
        $cui = $service->resolveRxCui('Loratadine');

        $this->assertNull($cui);
    }

    // --- checkInteractions tests (openFDA Drug Label API) ---

    public function testCheckInteractionsReturnsFdaLabelText(): void
    {
        $fdaResponse = [
            'results' => [
                [
                    'drug_interactions' => [
                        'Ketoconazole may increase plasma levels of this drug.',
                    ],
                ],
            ],
        ];

        $mock = new MockHandler([
            new Response(200, [], json_encode($fdaResponse, JSON_THROW_ON_ERROR)),
            new Response(200, [], json_encode($fdaResponse, JSON_THROW_ON_ERROR)),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);

        $service = new RxNavInteractionService($client, $this->cache);
        $medications = [
            ['drug' => 'Loratadine', 'rxcui' => '7078'],
            ['drug' => 'Ketoconazole', 'rxcui' => '6135'],
        ];

        $result = $service->checkInteractions($medications);

        $this->assertSame(['Loratadine', 'Ketoconazole'], $result['medications_checked']);
        $this->assertSame([], $result['medications_skipped']);
        $this->assertCount(2, $result['interactions']);
        $this->assertSame('Loratadine', $result['interactions'][0]['drug']);
        $this->assertSame('FDA Drug Label', $result['interactions'][0]['source']);
        $this->assertStringContainsString('Ketoconazole', $result['interactions'][0]['interaction_text']);
    }

    public function testCheckInteractionsSkipsDrugsWithNoFdaLabel(): void
    {
        $fdaResponse = [
            'results' => [
                [
                    'drug_interactions' => [
                        'May interact with CYP3A4 inhibitors.',
                    ],
                ],
            ],
        ];

        $mock = new MockHandler([
            new Response(200, [], json_encode($fdaResponse, JSON_THROW_ON_ERROR)),
            new Response(404, [], '{"error":{"code":"NOT_FOUND"}}'),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);

        $service = new RxNavInteractionService($client, $this->cache);
        $medications = [
            ['drug' => 'Norgestimate', 'rxcui' => '51126'],
            ['drug' => 'Loratadine', 'rxcui' => '7078'],
        ];

        $result = $service->checkInteractions($medications);

        $this->assertSame(['Norgestimate'], $result['medications_checked']);
        $this->assertSame(['Loratadine'], $result['medications_skipped']);
        $this->assertCount(1, $result['interactions']);
    }

    public function testCheckInteractionsReturnsEmptyWhenNoDrugsHaveLabels(): void
    {
        $mock = new MockHandler([
            new Response(404, [], '{"error":{"code":"NOT_FOUND"}}'),
            new Response(404, [], '{"error":{"code":"NOT_FOUND"}}'),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);

        $service = new RxNavInteractionService($client, $this->cache);
        $medications = [
            ['drug' => 'Loratadine', 'rxcui' => '7078'],
            ['drug' => 'Acetaminophen', 'rxcui' => '161'],
        ];

        $result = $service->checkInteractions($medications);

        $this->assertSame([], $result['medications_checked']);
        $this->assertSame(['Loratadine', 'Acetaminophen'], $result['medications_skipped']);
        $this->assertSame([], $result['interactions']);
    }

    public function testCheckInteractionsHandlesApiError(): void
    {
        $mock = new MockHandler([
            new Response(500, [], 'Internal Server Error'),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);

        $service = new RxNavInteractionService($client, $this->cache);
        $medications = [
            ['drug' => 'Loratadine', 'rxcui' => '7078'],
            ['drug' => 'Ketoconazole', 'rxcui' => '6135'],
        ];

        $result = $service->checkInteractions($medications);

        $this->assertArrayHasKey('error', $result);
        $this->assertSame('openfda_unavailable', $result['error']);
        $this->assertSame([], $result['interactions']);
    }

    public function testCheckInteractionsCachesFdaText(): void
    {
        $fdaResponse = [
            'results' => [
                [
                    'drug_interactions' => ['May interact with warfarin.'],
                ],
            ],
        ];

        $cache = $this->createMock(CacheServiceInterface::class);
        $cache->method('get')->willReturn(null);
        $cache->expects($this->once())
            ->method('set')
            ->with('openfda:interactions:norgestimate', 'May interact with warfarin.');

        $mock = new MockHandler([
            new Response(200, [], json_encode($fdaResponse, JSON_THROW_ON_ERROR)),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);

        $service = new RxNavInteractionService($client, $cache);
        $medications = [
            ['drug' => 'Norgestimate', 'rxcui' => null],
        ];

        $result = $service->checkInteractions($medications);

        $this->assertCount(1, $result['interactions']);
    }

    public function testCheckInteractionsStripsStrengthAndFormFromDrugName(): void
    {
        $history = [];
        $middleware = Middleware::history($history);

        $fdaResponse = [
            'results' => [
                [
                    'drug_interactions' => ['May interact with beta-blockers.'],
                ],
            ],
        ];

        $mock = new MockHandler([
            new Response(200, [], json_encode($fdaResponse, JSON_THROW_ON_ERROR)),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push($middleware);
        $client = new Client(['handler' => $stack]);

        $service = new RxNavInteractionService($client, $this->cache);
        $medications = [
            ['drug' => 'Amlodipine 10mg tablet', 'rxcui' => null],
        ];

        $result = $service->checkInteractions($medications);

        $this->assertCount(1, $result['interactions']);

        // Verify the API query used the stripped generic name with spaces (not +AND+)
        $request = $history[0]['request'];
        $query = $request->getUri()->getQuery();
        $this->assertStringContainsString('Amlodipine', $query);
        $this->assertStringNotContainsString('10mg', $query);
        $this->assertStringNotContainsString('tablet', $query);
        $this->assertStringNotContainsString('%2BAND%2B', $query);
    }

    public function testCheckInteractionsReturnsCachedFdaText(): void
    {
        $cache = $this->createMock(CacheServiceInterface::class);
        $cache->method('get')
            ->willReturnCallback(static function (string $key): string|null {
                if ($key === 'openfda:interactions:norgestimate') {
                    return 'Cached interaction text.';
                }
                return null;
            });

        $mock = new MockHandler([
            new Response(404, [], ''),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);

        $service = new RxNavInteractionService($client, $cache);
        $medications = [
            ['drug' => 'Norgestimate', 'rxcui' => null],
            ['drug' => 'Unknown', 'rxcui' => null],
        ];

        $result = $service->checkInteractions($medications);

        $this->assertSame(['Norgestimate'], $result['medications_checked']);
        $this->assertSame('Cached interaction text.', $result['interactions'][0]['interaction_text']);
    }
}
