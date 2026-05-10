<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Call to static method PHPUnit\\\\Framework\\\\Assert\\:\\:assertArrayHasKey\\(\\) with \'description\' and array\\{name\\: string, description\\: string, input_schema\\: array\\<string, mixed\\>\\} will always evaluate to true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/ToolSchemaTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to static method PHPUnit\\\\Framework\\\\Assert\\:\\:assertArrayHasKey\\(\\) with \'input_schema\' and array\\{name\\: string, description\\: string, input_schema\\: array\\<string, mixed\\>\\} will always evaluate to true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/ToolSchemaTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to static method PHPUnit\\\\Framework\\\\Assert\\:\\:assertArrayHasKey\\(\\) with \'name\' and array\\{name\\: string, description\\: string, input_schema\\: array\\<string, mixed\\>\\} will always evaluate to true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/ToolSchemaTest.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
