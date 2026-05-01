<?php

declare(strict_types=1);

/**
 * One-time script to upload eval test cases to a LangSmith Dataset.
 *
 * Usage:
 *   php interface/modules/custom_modules/oe-module-clinical-copilot/scripts/upload-eval-dataset.php
 *
 * Requires COPILOT_LANGSMITH_API_KEY environment variable.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once dirname(__DIR__, 5) . '/vendor/autoload.php';

use OpenEMR\Modules\ClinicalCopilot\Observability\LangSmithDatasetUploader;

$apiKey = getenv('COPILOT_LANGSMITH_API_KEY');
if (!is_string($apiKey) || $apiKey === '') {
    fwrite(STDERR, "Error: COPILOT_LANGSMITH_API_KEY is not set.\n");
    exit(1);
}

$datasetsDir = dirname(__DIR__) . '/tests/eval/datasets';
$uploader = new LangSmithDatasetUploader($apiKey);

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
