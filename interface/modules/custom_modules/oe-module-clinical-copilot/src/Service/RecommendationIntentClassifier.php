<?php

/**
 * LLM-powered routing classifier for recommendation intent.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Melissa Hargis <melissahargis@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Melissa Hargis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final readonly class RecommendationIntentClassifier implements RecommendationIntentClassifierInterface
{
    public function __construct(
        private AnthropicClientInterface $anthropicClient = new AnthropicClient(),
        private CopilotConfig $config = new CopilotConfig(),
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * @return array{
     *   intent: 'clinical_recommendation'|'general_chart_qa',
     *   confidence: float,
     *   fallback_used: bool,
     *   reason: string
     * }
     */
    public function classify(string $message): array
    {
        if (!$this->config->isLlmEnabled() || !$this->config->hasAnthropicCredentials()) {
            return $this->fallback('LLM disabled or credentials missing');
        }

        $response = $this->anthropicClient->createMessage(
            system: $this->buildSystemPrompt(),
            messages: [['role' => 'user', 'content' => $message]],
            tools: [],
            maxTokens: 160,
            model: $this->config->getAnthropicModel(),
        );

        if (isset($response['error'])) {
            $this->logger->warning('Recommendation intent classifier failed', [
                'error' => $response['error'],
            ]);
            return $this->fallback('classifier api error');
        }

        $text = $this->extractText($response);
        if ($text === '') {
            return $this->fallback('empty classifier response');
        }

        $decoded = json_decode($text, true);
        if (!is_array($decoded)) {
            return $this->fallback('invalid classifier json');
        }

        $rawIntent = $decoded['intent'] ?? '';
        $intent = $rawIntent === 'clinical_recommendation' ? 'clinical_recommendation' : 'general_chart_qa';
        $rawConfidence = $decoded['confidence'] ?? 0.0;
        $confidence = is_numeric($rawConfidence) ? (float) $rawConfidence : 0.0;
        $confidence = max(0.0, min(1.0, $confidence));
        $rawReason = $decoded['reason'] ?? '';
        $reason = is_string($rawReason) && $rawReason !== '' ? $rawReason : 'classified';

        return [
            'intent' => $intent,
            'confidence' => $confidence,
            'fallback_used' => false,
            'reason' => $reason,
        ];
    }

    /**
     * @param array<string, mixed> $response
     */
    private function extractText(array $response): string
    {
        $blocks = is_array($response['content'] ?? null) ? $response['content'] : [];
        foreach ($blocks as $block) {
            if (($block['type'] ?? '') === 'text' && is_string($block['text'] ?? null)) {
                return trim($block['text']);
            }
        }

        return '';
    }

    /**
     * @return array{
     *   intent: 'general_chart_qa',
     *   confidence: float,
     *   fallback_used: true,
     *   reason: string
     * }
     */
    private function fallback(string $reason): array
    {
        return [
            'intent' => 'general_chart_qa',
            'confidence' => 0.0,
            'fallback_used' => true,
            'reason' => $reason,
        ];
    }

    private function buildSystemPrompt(): string
    {
        return <<<'TXT'
You classify clinician chat intent for routing.
Return JSON only with shape:
{"intent":"clinical_recommendation|general_chart_qa","confidence":0.0-1.0,"reason":"short string"}

Choose "clinical_recommendation" when the user asks for clinical guidance, recommendation, next step, treatment option, preventive-care guidance, guideline-based decision support, or prognostic/staging reference information.
Prognostic questions — survival rates, life expectancy, disease staging, prognostic scoring tools (NYHA, Charlson, MELD, Child-Pugh, GOLD, APACHE, Framingham, ASCVD), mortality data, or expected outcomes — are "clinical_recommendation" because they require curated clinical reference sources.
Choose "general_chart_qa" for data retrieval, summarization, factual chart questions, or administrative requests.
Medication interaction questions (for example "Are there interactions with warfarin?") are factual chart QA and must be "general_chart_qa".
Straightforward factual chart questions (medications, labs, allergies, vitals, diagnoses, history, dates, doses) must be "general_chart_qa".
If the question can be answered by retrieving chart facts (even if clinically important), choose "general_chart_qa".
Only choose "clinical_recommendation" when the user is explicitly asking for what to do, what to start/stop/change, guideline-directed decision support, or prognostic/staging reference data.
When uncertain, choose "general_chart_qa" with lower confidence.
Examples:
- "Are there any interactions with warfarin?" => {"intent":"general_chart_qa","confidence":0.95,"reason":"factual medication interaction lookup"}
- "What was the most recent INR?" => {"intent":"general_chart_qa","confidence":0.96,"reason":"factual lab retrieval"}
- "Should we start an ACE inhibitor?" => {"intent":"clinical_recommendation","confidence":0.93,"reason":"asks for treatment recommendation"}
- "What's the 5-year survival rate for stage 3 colon cancer?" => {"intent":"clinical_recommendation","confidence":0.92,"reason":"prognostic reference requiring curated sources"}
- "What NYHA class fits these symptoms?" => {"intent":"clinical_recommendation","confidence":0.91,"reason":"prognostic staging classification"}
No markdown. No prose. JSON only.
TXT;
    }
}
