<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Verification\DomainRulesEngine;
use PHPUnit\Framework\TestCase;

final class DomainRulesEngineTest extends TestCase
{
    public function testRulesEngineReturnsSummaryShape(): void
    {
        $engine = new DomainRulesEngine();
        $result = $engine->evaluate([]);
        $this->assertArrayHasKey('rules_checked', $result);
        $this->assertArrayHasKey('rules_violated', $result);
    }
}
