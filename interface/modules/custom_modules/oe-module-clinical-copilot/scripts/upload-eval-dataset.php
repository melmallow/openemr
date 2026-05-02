<?php

declare(strict_types=1);

/**
 * One-time script to upload eval test cases to a LangFuse or LangSmith Dataset.
 *
 * Usage:
 *   php interface/modules/custom_modules/oe-module-clinical-copilot/scripts/upload-eval-dataset.php
 *
 * LangFuse (recommended — self-hostable, better for HIPAA-adjacent data):
 *   Set COPILOT_LANGFUSE_PUBLIC_KEY and COPILOT_LANGFUSE_SECRET_KEY
 *   Optionally set COPILOT_LANGFUSE_BASE_URL for self-hosted instances
 *
 * LangSmith (legacy fallback):
 *   Set COPILOT_LANGSMITH_API_KEY
 *
 * When both are configured, LangFuse is used.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once dirname(__DIR__, 5) . '/vendor/autoload.php';

use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;
use OpenEMR\Modules\ClinicalCopilot\Observability\LangFuseDatasetUploader;
use OpenEMR\Modules\ClinicalCopilot\Observability\LangSmithDatasetUploader;

$config      = new CopilotConfig();
$datasetsDir = dirname(__DIR__) . '/tests/eval/datasets';

// ── LangFuse (preferred) ──────────────────────────────────────────────────────
if ($config->isLangFuseEnabled()) {
    $uploader = new LangFuseDatasetUploader(
        $config->getLangFusePublicKey(),
        $config->getLangFuseSecretKey(),
        $config->getLangFuseBaseUrl(),
    );

    echo "Uploading eval dataset to LangFuse ({$config->getLangFuseBaseUrl()})...\n";

    try {
        $result = $uploader->upload($datasetsDir);

        if ($result['created']) {
            echo "Created new dataset: {$result['dataset_name']}\n";
        } else {
            echo "Using existing dataset: {$result['dataset_name']}\n";
        }

        echo "Uploaded {$result['items_uploaded']} items.\n";
    } catch (\Throwable $e) {
        fwrite(STDERR, "Error: {$e->getMessage()}\n");
        exit(1);
    }

    exit(0);
}

// ── LangSmith (legacy fallback) ───────────────────────────────────────────────
if ($config->isLangSmithEnabled()) {
    $uploader = new LangSmithDatasetUploader($config->getLangSmithApiKey());

    echo "Uploading eval dataset to LangSmith...\n";

    try {
        $result = $uploader->upload($datasetsDir);

        if ($result['created']) {
            echo "Created new dataset: {$result['dataset_id']}\n";
        } else {
            echo "Using existing dataset: {$result['dataset_id']}\n";
        }

        echo "Uploaded {$result['examples_uploaded']} examples.\n";
    } catch (\Throwable $e) {
        fwrite(STDERR, "Error: {$e->getMessage()}\n");
        exit(1);
    }

    exit(0);
}

fwrite(STDERR, "Error: No observability backend configured.\n");
fwrite(STDERR, "  LangFuse: set COPILOT_LANGFUSE_PUBLIC_KEY and COPILOT_LANGFUSE_SECRET_KEY\n");
fwrite(STDERR, "  LangSmith: set COPILOT_LANGSMITH_API_KEY\n");
exit(1);
