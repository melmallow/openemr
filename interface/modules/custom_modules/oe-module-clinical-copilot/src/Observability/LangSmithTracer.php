<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Observability;

final class LangSmithTracer
{
    /**
     * @param array<string, mixed> $metadata
     */
    public function trace(string $name, array $metadata = []): void
    {
        // Placeholder: this module records metadata shape now and can be wired to the external API later.
        error_log('[copilot-trace] ' . $name . ' ' . json_encode($metadata));
    }
}
