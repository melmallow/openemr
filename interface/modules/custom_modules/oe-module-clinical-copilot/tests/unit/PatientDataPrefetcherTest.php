<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Service\CacheServiceInterface;
use OpenEMR\Modules\ClinicalCopilot\Service\PatientDataPrefetcher;
use OpenEMR\Modules\ClinicalCopilot\Service\ToolExecutorInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class PatientDataPrefetcherTest extends TestCase
{
    private ToolExecutorInterface&MockObject $toolExecutor;
    private CacheServiceInterface&MockObject $cacheService;
    private PatientDataPrefetcher $prefetcher;

    protected function setUp(): void
    {
        $this->toolExecutor = $this->createMock(ToolExecutorInterface::class);
        $this->cacheService = $this->createMock(CacheServiceInterface::class);
        $this->prefetcher = new PatientDataPrefetcher($this->toolExecutor, $this->cacheService);
    }

    public function testFetchAllReturnsAllToolResults(): void
    {
        $patientUuid = 'patient-uuid-123';

        $this->cacheService->method('get')->willReturn(null);

        $toolResults = [];
        foreach (PatientDataPrefetcher::ALL_TOOLS as $tool) {
            $toolResults[$tool] = ['data' => "result_for_{$tool}"];
        }

        $this->toolExecutor->method('executeOne')
            ->willReturnCallback(fn (string $uuid, string $toolName): array => $toolResults[$toolName]);

        $toolCount = count(PatientDataPrefetcher::ALL_TOOLS);
        $this->cacheService->expects($this->exactly($toolCount))->method('set');

        $result = $this->prefetcher->fetchAll($patientUuid);

        $this->assertCount($toolCount, $result);
        foreach (PatientDataPrefetcher::ALL_TOOLS as $tool) {
            $this->assertArrayHasKey($tool, $result);
            $this->assertSame($toolResults[$tool], $result[$tool]);
        }
    }

    public function testFetchAllReturnsCachedDataWhenAvailable(): void
    {
        $patientUuid = 'patient-uuid-456';

        $cachedData = ['data' => 'cached_value'];

        $this->cacheService->method('get')->willReturn($cachedData);

        $this->toolExecutor->expects($this->never())->method('executeOne');

        $result = $this->prefetcher->fetchAll($patientUuid);

        $this->assertCount(count(PatientDataPrefetcher::ALL_TOOLS), $result);
        foreach (PatientDataPrefetcher::ALL_TOOLS as $tool) {
            $this->assertSame($cachedData, $result[$tool]);
        }
    }

    public function testFetchAllWritesToCacheOnMiss(): void
    {
        $patientUuid = 'patient-uuid-789';

        $this->cacheService->method('get')->willReturn(null);

        $this->toolExecutor->method('executeOne')
            ->willReturn(['data' => 'fresh_value']);

        $expectedKeys = array_map(
            fn (string $tool): string => "copilot:{$patientUuid}:{$tool}",
            PatientDataPrefetcher::ALL_TOOLS,
        );

        $actualKeys = [];
        $this->cacheService->expects($this->exactly(count(PatientDataPrefetcher::ALL_TOOLS)))
            ->method('set')
            ->willReturnCallback(function (string $key, mixed $value) use (&$actualKeys): void {
                $actualKeys[] = $key;
            });

        $this->prefetcher->fetchAll($patientUuid);

        $this->assertSame($expectedKeys, $actualKeys);
    }

    public function testFetchAllSkipsForbiddenTools(): void
    {
        $patientUuid = 'patient-uuid-forbidden';

        $this->cacheService->method('get')->willReturn(null);

        $forbiddenResult = ['error' => 'forbidden', 'message' => 'Insufficient permission for this data source.'];

        $this->toolExecutor->method('executeOne')->willReturn($forbiddenResult);

        $this->cacheService->expects($this->never())->method('set');

        $result = $this->prefetcher->fetchAll($patientUuid);

        $this->assertCount(count(PatientDataPrefetcher::ALL_TOOLS), $result);
        foreach (PatientDataPrefetcher::ALL_TOOLS as $tool) {
            $this->assertSame($forbiddenResult, $result[$tool]);
        }
    }
}
