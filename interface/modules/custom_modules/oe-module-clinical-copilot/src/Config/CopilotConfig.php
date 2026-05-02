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

    public function isLlmEnabled(): bool
    {
        $fromEnv = getenv('COPILOT_LLM_ENABLED');
        if (is_string($fromEnv) && $fromEnv !== '') {
            return filter_var($fromEnv, FILTER_VALIDATE_BOOLEAN);
        }
        return (bool) (OEGlobalsBag::getInstance()->get('copilot_llm_enabled') ?? false);
    }

    public function getMaxToolIterations(): int
    {
        return (int) (OEGlobalsBag::getInstance()->get('copilot_max_tool_iterations') ?? 5);
    }

    public function getResponseTimeoutMs(): int
    {
        return (int) (OEGlobalsBag::getInstance()->get('copilot_response_timeout_ms') ?? 15000);
    }

    public function getAnthropicModel(): string
    {
        $fromEnv = getenv('COPILOT_ANTHROPIC_MODEL');
        if (is_string($fromEnv) && $fromEnv !== '') {
            return $fromEnv;
        }
        return (string) (OEGlobalsBag::getInstance()->get('copilot_anthropic_model') ?? 'claude-sonnet-4-20250514');
    }

    public function getAnthropicApiKey(): string
    {
        $k = getenv('COPILOT_ANTHROPIC_API_KEY');
        if (is_string($k) && $k !== '') {
            return $k;
        }

        return '';
    }

    public function hasAnthropicCredentials(): bool
    {
        return $this->getAnthropicApiKey() !== '';
    }

    /**
     * LangSmith API key (optional observability). Prefer environment variable in production.
     */
    public function getLangSmithApiKey(): string
    {
        $k = getenv('COPILOT_LANGSMITH_API_KEY');
        if (is_string($k) && $k !== '') {
            return $k;
        }
        return (string) (OEGlobalsBag::getInstance()->get('copilot_langsmith_api_key') ?? '');
    }

    public function getLangSmithProject(): string
    {
        $p = getenv('COPILOT_LANGSMITH_PROJECT');
        if (is_string($p) && $p !== '') {
            return $p;
        }
        return (string) (OEGlobalsBag::getInstance()->get('copilot_langsmith_project') ?? 'clinical-copilot');
    }

    public function isLangSmithEnabled(): bool
    {
        return $this->getLangSmithApiKey() !== '';
    }

    /**
     * Optional Redis URL for copilot cache, e.g. redis://127.0.0.1:6379/0
     */
    public function getCopilotRedisUrl(): string
    {
        $u = getenv('COPILOT_REDIS_URL');
        if (is_string($u) && $u !== '') {
            return $u;
        }
        return (string) (OEGlobalsBag::getInstance()->get('copilot_redis_url') ?? '');
    }

    public function isRedisCacheEnabled(): bool
    {
        return $this->getCopilotRedisUrl() !== ''
            && extension_loaded('redis')
            && class_exists(\Redis::class);
    }

    /**
     * Faster/cheaper model for focused single-tool queries (pre-fetch path).
     * These are simple data-formatting tasks — Haiku is more than capable
     * and responds ~3-5x faster than Sonnet.
     */
    public function getAnthropicFocusedModel(): string
    {
        $fromEnv = getenv('COPILOT_ANTHROPIC_FOCUSED_MODEL');
        if (is_string($fromEnv) && $fromEnv !== '') {
            return $fromEnv;
        }
        return 'claude-haiku-4-5-20251001';
    }

    public function getDrugInteractionModel(): string
    {
        $fromEnv = getenv('COPILOT_DRUG_INTERACTION_MODEL');
        if (is_string($fromEnv) && $fromEnv !== '') {
            return $fromEnv;
        }

        return 'claude-haiku-4-5-20251001';
    }

    public function getEvalJudgeModel(): string
    {
        $fromEnv = getenv('COPILOT_EVAL_JUDGE_MODEL');
        if (is_string($fromEnv) && $fromEnv !== '') {
            return $fromEnv;
        }

        return 'claude-haiku-4-5-20251001';
    }
}
