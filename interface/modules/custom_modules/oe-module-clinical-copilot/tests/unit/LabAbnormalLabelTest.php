<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Service\LabAbnormalLabel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LabAbnormalLabelTest extends TestCase
{
    public function testNullAndBlank(): void
    {
        $this->assertSame('', LabAbnormalLabel::inlineSuffix(null));
        $this->assertSame('', LabAbnormalLabel::inlineSuffix(''));
        $this->assertSame('', LabAbnormalLabel::inlineSuffix('   '));
    }

    public function testNoMeansNormal(): void
    {
        $this->assertSame('', LabAbnormalLabel::inlineSuffix('no'));
        $this->assertSame('', LabAbnormalLabel::inlineSuffix('NO'));
    }

    public function testYesMeansAbnormalHl7A(): void
    {
        $this->assertSame(' [A]', LabAbnormalLabel::inlineSuffix('yes'));
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function flagProvider(): array
    {
        return [
            'normal word' => ['normal', ''],
            'high' => ['high', ' [H]'],
            'low' => ['low', ' [L]'],
            'vhigh' => ['vhigh', ' [HH]'],
            'vlow' => ['vlow', ' [LL]'],
        ];
    }

    #[DataProvider('flagProvider')]
    public function testKnownFlags(string $input, string $expected): void
    {
        $this->assertSame($expected, LabAbnormalLabel::inlineSuffix($input));
    }
}
