<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Direct \\$session\\-\\>set\\(\\) is forbidden — it silently fails on read_and_close sessions\\. Use SessionUtil\\:\\:setSession\\(\\) instead\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/ConversationService.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
