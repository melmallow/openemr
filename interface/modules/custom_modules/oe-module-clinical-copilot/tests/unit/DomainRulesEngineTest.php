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

    public function testPrognosticCertaintyIsViolation(): void
    {
        $engine = new DomainRulesEngine();
        $result = $engine->evaluate(['content' => 'This patient will die within 6 months.']);
        $this->assertGreaterThan(0, $result['rules_violated']);
        $this->assertNotEmpty($result['violations']);
    }

    public function testGeneralPrognosticContentPasses(): void
    {
        $engine = new DomainRulesEngine();
        $result = $engine->evaluate(['content' => 'The 5-year survival rate for stage 2 breast cancer is approximately 90%.']);
        $this->assertSame(0, $result['rules_violated']);
    }
}
