<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^You should use assertTrue\\(\\) instead of assertSame\\(\\) when expecting "true"$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/RecommendationIntentClassifierTest.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
