<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Eval;

final class EvalRunner
{
    /**
     * @param list<string> $argv
     */
    public static function main(array $argv): void
    {
        $dataset = $argv[1] ?? 'all';
        echo "Clinical Co-Pilot eval runner\n";
        echo "Dataset: " . $dataset . "\n";
        echo "Status: scaffolded\n";
    }
}

EvalRunner::main($argv);
