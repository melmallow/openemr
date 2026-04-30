<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Service\VerificationService;
use PHPUnit\Framework\TestCase;

final class VerificationServiceTest extends TestCase
{
    public function testVerificationReturnsPartialWithoutCitations(): void
    {
        $service = new VerificationService();
        $result = $service->verify(['content' => 'No citations']);

        $this->assertSame('partial', $result['status']);
    }
}
