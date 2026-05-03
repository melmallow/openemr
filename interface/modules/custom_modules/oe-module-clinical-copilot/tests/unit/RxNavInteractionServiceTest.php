<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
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

    public function testCheckInteractionsReturnsParsedResults(): void
    {
        $interactionResponse = [
            'fullInteractionTypeGroup' => [
                [
                    'fullInteractionType' => [
                        [
                            'interactionPair' => [
                                [
                                    'severity' => 'high',
                                    'interactionConcept' => [
                                        ['minConceptItem' => ['name' => 'Loratadine', 'rxcui' => '7078']],
                                        ['minConceptItem' => ['name' => 'Ketoconazole', 'rxcui' => '6135']],
                                    ],
                                    'description' => 'Ketoconazole may increase loratadine levels.',
                                ],
                            ],
                        ],
                    ],
                    'sourceName' => 'DrugBank',
                ],
            ],
        ];

        $mock = new MockHandler([
            new Response(200, [], json_encode($interactionResponse, JSON_THROW_ON_ERROR)),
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
        $this->assertCount(1, $result['interactions']);
        $this->assertSame('Loratadine', $result['interactions'][0]['drug_a']);
        $this->assertSame('Ketoconazole', $result['interactions'][0]['drug_b']);
        $this->assertSame('DrugBank', $result['interactions'][0]['source']);
    }

    public function testCheckInteractionsReturnsEmptyWhenNoInteractions(): void
    {
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'fullInteractionTypeGroup' => [],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);

        $service = new RxNavInteractionService($client, $this->cache);
        $medications = [
            ['drug' => 'Loratadine', 'rxcui' => '7078'],
            ['drug' => 'Acetaminophen', 'rxcui' => '161'],
        ];

        $result = $service->checkInteractions($medications);

        $this->assertSame([], $result['interactions']);
        $this->assertSame(['Loratadine', 'Acetaminophen'], $result['medications_checked']);
    }

    public function testCheckInteractionsSkipsMedsWithoutCui(): void
    {
        $mock = new MockHandler([
            new Response(200, [], json_encode(['idGroup' => ['name' => 'unknowndrug']], JSON_THROW_ON_ERROR)),
            new Response(200, [], json_encode(['fullInteractionTypeGroup' => []], JSON_THROW_ON_ERROR)),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);

        $service = new RxNavInteractionService($client, $this->cache);
        $medications = [
            ['drug' => 'Loratadine', 'rxcui' => '7078'],
            ['drug' => 'Unknown Drug', 'rxcui' => null],
        ];

        $result = $service->checkInteractions($medications);

        $this->assertSame(['Loratadine'], $result['medications_checked']);
        $this->assertSame(['Unknown Drug'], $result['medications_skipped']);
    }

    public function testCheckInteractionsReturnsEmptyWhenFewerThanTwoCuis(): void
    {
        $mock = new MockHandler([
            new Response(200, [], json_encode(['idGroup' => ['name' => 'x']], JSON_THROW_ON_ERROR)),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);

        $service = new RxNavInteractionService($client, $this->cache);
        $medications = [
            ['drug' => 'Loratadine', 'rxcui' => '7078'],
            ['drug' => 'Unknown', 'rxcui' => null],
        ];

        $result = $service->checkInteractions($medications);

        $this->assertSame([], $result['interactions']);
        $this->assertSame(['Unknown'], $result['medications_skipped']);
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
        $this->assertSame('rxnav_unavailable', $result['error']);
        $this->assertSame([], $result['interactions']);
    }

    public function testCheckInteractionsResolvesNameWhenCuiMissing(): void
    {
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'idGroup' => ['name' => 'norgestimate', 'rxnormId' => ['51126']],
            ], JSON_THROW_ON_ERROR)),
            new Response(200, [], json_encode([
                'fullInteractionTypeGroup' => [],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);

        $service = new RxNavInteractionService($client, $this->cache);
        $medications = [
            ['drug' => 'Loratadine', 'rxcui' => '7078'],
            ['drug' => 'Norgestimate', 'rxcui' => null],
        ];

        $result = $service->checkInteractions($medications);

        $this->assertSame(['Loratadine', 'Norgestimate'], $result['medications_checked']);
        $this->assertSame([], $result['medications_skipped']);
    }
}
