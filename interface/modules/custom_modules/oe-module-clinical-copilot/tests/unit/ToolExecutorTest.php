<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Service\ToolExecutor;
use PHPUnit\Framework\TestCase;

final class ToolExecutorTest extends TestCase
{
    public function testExecuteUnknownToolReturnsEmptyResult(): void
    {
        $executor = new ToolExecutor();
        $result = $executor->execute('test-patient', ['nonexistent_tool']);
        $this->assertSame([], $result);
    }
}
