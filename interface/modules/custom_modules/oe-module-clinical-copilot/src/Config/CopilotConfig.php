<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Config;

use OpenEMR\Core\OEGlobalsBag;

final class CopilotConfig
{
    public function isEnabled(): bool
    {
        return (bool) (OEGlobalsBag::getInstance()->get('copilot_enabled') ?? true);
    }

    public function getMaxToolIterations(): int
    {
        return (int) (OEGlobalsBag::getInstance()->get('copilot_max_tool_iterations') ?? 5);
    }

    public function getResponseTimeoutMs(): int
    {
        return (int) (OEGlobalsBag::getInstance()->get('copilot_response_timeout_ms') ?? 15000);
    }
}
