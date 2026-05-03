<?php

declare(strict_types=1);

/**
 * Run the full eval suite and push results to LangFuse or LangSmith.
 *
 * Usage:
 *   php interface/modules/custom_modules/oe-module-clinical-copilot/scripts/run-evals.php
 *   php interface/modules/custom_modules/oe-module-clinical-copilot/scripts/run-evals.php --live
 *
 * Observability backends (in priority order):
 *   LangFuse  (recommended — self-hostable, better for HIPAA-adjacent data):
 *     COPILOT_LANGFUSE_PUBLIC_KEY  — LangFuse public key
 *     COPILOT_LANGFUSE_SECRET_KEY  — LangFuse secret key
 *     COPILOT_LANGFUSE_BASE_URL    — override for self-hosted (default: https://cloud.langfuse.com)
 *     LANGFUSE_EXPERIMENT_NAME     — override the auto-generated experiment name
 *
 *   LangSmith (legacy SaaS, kept for rollback):
 *     COPILOT_LANGSMITH_API_KEY    — LangSmith API key
 *     LANGSMITH_EXPERIMENT_NAME    — override the auto-generated experiment name
 *
 * Live evals:
 *   COPILOT_ANTHROPIC_API_KEY      — required for --live mode
 *   COPILOT_EVAL_JUDGE_MODEL       — override the judge model (default: claude-haiku-4-5-20251001)
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once dirname(__DIR__, 5) . '/vendor/autoload.php';

use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;
use OpenEMR\Modules\ClinicalCopilot\Observability\EvalReporterInterface;
use OpenEMR\Modules\ClinicalCopilot\Observability\LangFuseDatasetUploader;
use OpenEMR\Modules\ClinicalCopilot\Observability\LangFuseEvalReporter;
use OpenEMR\Modules\ClinicalCopilot\Observability\LangFuseTracer;
use OpenEMR\Modules\ClinicalCopilot\Observability\LangSmithDatasetUploader;
use OpenEMR\Modules\ClinicalCopilot\Observability\LangSmithEvalReporter;
use OpenEMR\Modules\ClinicalCopilot\Observability\LangSmithTracer;
use OpenEMR\Modules\ClinicalCopilot\Service\AnthropicClient;
use OpenEMR\Modules\ClinicalCopilot\Service\LiveEvalLlmClient;
use OpenEMR\Modules\ClinicalCopilot\Tests\Eval\EvalRunner;
use OpenEMR\Modules\ClinicalCopilot\Tests\Eval\LiveEvalRunner;

$config = new CopilotConfig();
$isLive = in_array('--live', $argv ?? [], true);

// ── Build reporter (LangFuse preferred, LangSmith fallback) ──────────────────
$reporter = buildReporter($config);

if ($isLive) {
    if (!$config->hasAnthropicCredentials()) {
        fwrite(STDERR, "Error: --live mode requires COPILOT_ANTHROPIC_API_KEY to be set.\n");
        exit(1);
    }

    $subjectClient = new AnthropicClient($config);
    $judgeClient   = new AnthropicClient($config);
    $llmClient     = new LiveEvalLlmClient($config, $subjectClient, $judgeClient);

    echo 'Running LIVE evals against ' . $config->getAnthropicModel()
        . ' (judge: ' . $config->getEvalJudgeModel() . ")...\n";

    $runner = new LiveEvalRunner($llmClient, $reporter);
    $report = $runner->run();

    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

    // Flush explicitly so dataset-run-items reach LangFuse before the process exits.
    if ($reporter !== null) {
        $reporter->flush();
    }

    exit($report['all_pass'] ? 0 : 1);
}

// ── Mock eval path ────────────────────────────────────────────────────────────
if ($reporter !== null) {
    $report = EvalRunner::runWithReporter($reporter);
} else {
    echo "Running evals locally (no observability backend configured)...\n";
    $report = EvalRunner::main(['run-evals.php', 'all']);
    exit($report);
}

echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

// Flush explicitly so dataset-run-items reach LangFuse before the process exits.
$reporter->flush();

exit($report['all_pass'] ? 0 : 1);

// ── Factory ───────────────────────────────────────────────────────────────────

function buildReporter(CopilotConfig $config): ?EvalReporterInterface
{
    // LangFuse is preferred: self-hostable, better for HIPAA-adjacent environments.
    if ($config->isLangFuseEnabled()) {
        $experimentName = getenv('LANGFUSE_EXPERIMENT_NAME') ?: ('eval-run-' . date('Y-m-d'));
        $tracer         = new LangFuseTracer($config);
        $reporter       = new LangFuseEvalReporter(
            $tracer,
            is_string($experimentName) ? $experimentName : null,
        );

        // Link dataset items for experiment grouping in LangFuse's Dataset Runs view.
        $uploader     = new LangFuseDatasetUploader(
            $config->getLangFusePublicKey(),
            $config->getLangFuseSecretKey(),
            $config->getLangFuseBaseUrl(),
        );
        $exampleIdMap = $uploader->fetchExampleIdMap();
        if ($exampleIdMap !== []) {
            $reporter->setExampleIdMap($exampleIdMap);
            echo 'Linked ' . count($exampleIdMap) . " dataset items for experiment grouping.\n";
        }

        echo "Running evals with LangFuse reporting (experiment: {$experimentName})...\n";
        return $reporter;
    }

    // LangSmith fallback — kept for teams already invested in the LangSmith ecosystem.
    if ($config->isLangSmithEnabled()) {
        $experimentName = getenv('LANGSMITH_EXPERIMENT_NAME') ?: null;
        $defaultName    = 'eval-run-' . date('Y-m-d');
        $tracer         = new LangSmithTracer($config);
        $reporter       = new LangSmithEvalReporter(
            $tracer,
            is_string($experimentName) ? $experimentName : $defaultName,
        );

        $uploader     = new LangSmithDatasetUploader($config->getLangSmithApiKey());
        $exampleIdMap = $uploader->fetchExampleIdMap();
        if ($exampleIdMap !== []) {
            $reporter->setExampleIdMap($exampleIdMap);
            echo 'Linked ' . count($exampleIdMap) . " dataset examples for experiment grouping.\n";
        }

        echo "Running evals with LangSmith reporting...\n";
        return $reporter;
    }

    return null;
}
