<?php

declare(strict_types=1);

/**
 * Run the full eval suite and push results to LangSmith.
 *
 * Usage:
 *   php interface/modules/custom_modules/oe-module-clinical-copilot/scripts/run-evals.php
 *
 * Set LANGSMITH_EXPERIMENT_NAME to override the auto-generated experiment name.
 * Set COPILOT_LANGSMITH_API_KEY to enable LangSmith reporting (optional).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once dirname(__DIR__, 5) . '/vendor/autoload.php';

use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;
use OpenEMR\Modules\ClinicalCopilot\Observability\LangSmithDatasetUploader;
use OpenEMR\Modules\ClinicalCopilot\Observability\LangSmithEvalReporter;
use OpenEMR\Modules\ClinicalCopilot\Observability\LangSmithTracer;
use OpenEMR\Modules\ClinicalCopilot\Tests\Eval\EvalRunner;

$config = new CopilotConfig();

if ($config->isLangSmithEnabled()) {
    $experimentName = getenv('LANGSMITH_EXPERIMENT_NAME') ?: null;
    $tracer = new LangSmithTracer($config);
    $reporter = new LangSmithEvalReporter($tracer, is_string($experimentName) ? $experimentName : null);

    // Fetch dataset example IDs so runs link to Datasets & Experiments
    $uploader = new LangSmithDatasetUploader($config->getLangSmithApiKey());
    $exampleIdMap = $uploader->fetchExampleIdMap();
    if ($exampleIdMap !== []) {
        $reporter->setExampleIdMap($exampleIdMap);
        echo "Linked " . count($exampleIdMap) . " dataset examples for experiment grouping.\n";
    }

    echo "Running evals with LangSmith reporting...\n";
    $report = EvalRunner::runWithReporter($reporter);
} else {
    echo "Running evals locally (COPILOT_LANGSMITH_API_KEY not set)...\n";
    $report = EvalRunner::main(['run-evals.php', 'all']);
    // main() already outputs JSON, so just exit
    exit($report);
}

echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

exit($report['all_pass'] ? 0 : 1);
