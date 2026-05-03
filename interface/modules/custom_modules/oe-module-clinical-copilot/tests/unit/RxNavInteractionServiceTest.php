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
}
