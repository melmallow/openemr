<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;
use PHPUnit\Framework\TestCase;

final class CopilotConfigEvalJudgeTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('COPILOT_EVAL_JUDGE_MODEL');
    }

    public function testDefaultJudgeModel(): void
    {
        putenv('COPILOT_EVAL_JUDGE_MODEL');
        $config = new CopilotConfig();
        $this->assertSame('claude-haiku-4-5-20251001', $config->getEvalJudgeModel());
    }

    public function testEnvOverridesDefault(): void
    {
        putenv('COPILOT_EVAL_JUDGE_MODEL=claude-sonnet-4-20250514');
        $config = new CopilotConfig();
        $this->assertSame('claude-sonnet-4-20250514', $config->getEvalJudgeModel());
    }
}
