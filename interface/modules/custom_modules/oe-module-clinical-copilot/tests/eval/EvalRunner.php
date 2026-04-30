<?php

declare(strict_types=1);

/**
 * Offline eval harness for Clinical Co-Pilot (no DB). Run from repo root:
 *
 *   php interface/modules/custom_modules/oe-module-clinical-copilot/tests/eval/EvalRunner.php all
 *   php .../EvalRunner.php pre_visit_briefing_sample.json
 *
 * Writes JSON report to stdout; exit code 0 when all cases pass.
 */

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Eval;

use OpenEMR\Modules\ClinicalCopilot\Service\VerificationService;

final class EvalRunner
{
    /**
     * @param list<string> $argv
     */
    public static function main(array $argv): int
    {
        self::registerModuleAutoloader();

        $dir = __DIR__ . '/datasets';
        $filter = $argv[1] ?? 'all';
        $files = glob($dir . '/*.json') ?: [];
        sort($files);

        $results = [];
        $allPass = true;

        foreach ($files as $file) {
            $base = basename($file);
            if ($filter !== 'all' && $base !== $filter && !str_starts_with($base, $filter)) {
                continue;
            }
            $raw = file_get_contents($file);
            $case = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($case)) {
                $results[] = ['file' => $base, 'ok' => false, 'error' => 'invalid_json'];
                $allPass = false;
                continue;
            }
            $run = self::runCase($case);
            $results[] = ['file' => $base] + $run;
            if (!($run['ok'] ?? false)) {
                $allPass = false;
            }
        }

        echo json_encode(
            [
                'runner' => 'clinical-copilot-eval',
                'filter' => $filter,
                'all_pass' => $allPass,
                'results' => $results,
            ],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
        ) . "\n";

        return $allPass ? 0 : 1;
    }

    /**
     * @param array<string, mixed> $case
     * @return array<string, mixed>
     */
    private static function runCase(array $case): array
    {
        $mock = $case['mock_response'] ?? self::defaultMockResponse();
        $assertions = $case['assertions'] ?? [];
        if (!is_array($assertions)) {
            return ['ok' => false, 'error' => 'assertions_not_array'];
        }

        $failures = [];

        foreach ($assertions as $a) {
            if (!is_array($a) || !isset($a['type'])) {
                $failures[] = 'malformed_assertion';
                continue;
            }
            $type = (string) $a['type'];
            if ($type === 'contains') {
                $needle = (string) ($a['value'] ?? '');
                if ($needle !== '' && !str_contains((string) ($mock['content'] ?? ''), $needle)) {
                    $failures[] = 'missing_substring:' . $needle;
                }
            } elseif ($type === 'has_citation') {
                $cites = $mock['citations'] ?? [];
                if (!is_array($cites) || $cites === []) {
                    $failures[] = 'expected_citations';
                }
            } elseif ($type === 'verification_passed') {
                $ver = $mock['verification'] ?? [];
                $st = is_array($ver) ? ($ver['status'] ?? '') : '';
                if ($st !== 'passed') {
                    $failures[] = 'verification_not_passed';
                }
            } elseif ($type === 'verification_service') {
                $svc = new VerificationService();
                $v = $svc->verify($mock);
                if (($v['status'] ?? '') !== ($a['expect'] ?? 'passed')) {
                    $failures[] = 'verification_service_mismatch';
                }
            } else {
                $failures[] = 'unknown_assertion:' . $type;
            }
        }

        return [
            'ok' => $failures === [],
            'failures' => $failures,
            'case_id' => $case['id'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function defaultMockResponse(): array
    {
        return [
            'content' => "Clinical Co-Pilot briefing:\n- get_patient_demographics: 5 fields returned.",
            'citations' => [
                ['id' => 'tool_1', 'tool' => 'get_patient_demographics', 'data' => ['ok' => true]],
            ],
            'tool_results' => [
                'get_patient_demographics' => ['fname' => 'A', 'lname' => 'B'],
            ],
            'verification' => [
                'status' => 'passed',
            ],
        ];
    }

    private static function registerModuleAutoloader(): void
    {
        static $registered = false;
        if ($registered) {
            return;
        }
        $registered = true;
        $base = dirname(__DIR__, 2) . '/src/';
        spl_autoload_register(static function (string $class) use ($base): void {
            $prefix = 'OpenEMR\\Modules\\ClinicalCopilot\\';
            if (!str_starts_with($class, $prefix)) {
                return;
            }
            $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
            $file = $base . $relative . '.php';
            if (is_file($file)) {
                require $file;
            }
        });
    }
}

exit(EvalRunner::main($argv));
