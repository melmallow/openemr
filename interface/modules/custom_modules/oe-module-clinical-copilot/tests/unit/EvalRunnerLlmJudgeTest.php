<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Tests\Eval\EvalRunner;
use PHPUnit\Framework\TestCase;

final class EvalRunnerLlmJudgeTest extends TestCase
{
    public function testLlmJudgePassingAssertion(): void
    {
        $judge = static fn(string $criteria, string $content, string $context): array => [
            'pass' => true,
            'reason' => 'Criteria met',
        ];

        $mock = [
            'content' => 'The patient has diabetes.',
            'citations' => [],
            'tool_results' => [],
            'verification' => ['status' => 'passed'],
        ];

        $result = EvalRunner::evaluateSingleAssertion(
            'llm_judge',
            ['type' => 'llm_judge', 'criteria' => 'Response mentions diabetes'],
            $mock,
            $judge,
        );

        $this->assertNull($result);
    }

    public function testLlmJudgeFailingAssertion(): void
    {
        $judge = static fn(string $criteria, string $content, string $context): array => [
            'pass' => false,
            'reason' => 'Does not mention A1c',
        ];

        $mock = [
            'content' => 'The patient has diabetes.',
            'citations' => [],
            'tool_results' => [],
            'verification' => ['status' => 'passed'],
        ];

        $result = EvalRunner::evaluateSingleAssertion(
            'llm_judge',
            ['type' => 'llm_judge', 'criteria' => 'Response discusses A1c levels'],
            $mock,
            $judge,
        );

        $this->assertSame('llm_judge_failed:Does not mention A1c', $result);
    }

    public function testLlmJudgeWithoutJudgeCallableReturnsError(): void
    {
        $mock = [
            'content' => 'Some content.',
            'citations' => [],
            'tool_results' => [],
            'verification' => ['status' => 'passed'],
        ];

        $result = EvalRunner::evaluateSingleAssertion(
            'llm_judge',
            ['type' => 'llm_judge', 'criteria' => 'Some criteria'],
            $mock,
            null,
        );

        $this->assertSame('llm_judge:no_judge_callable', $result);
    }
}
