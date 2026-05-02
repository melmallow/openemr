<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use OpenEMR\Modules\ClinicalCopilot\Config\CopilotConfig;

/**
 * Minimal Anthropic Messages API client (tool-capable).
 */
final class AnthropicClient
{
    private const API_URL = 'https://api.anthropic.com/v1/messages';

    public function __construct(
        private readonly CopilotConfig $config = new CopilotConfig(),
        private readonly ?Client $http = null,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @param list<array<string, mixed>> $tools
     * @return array<string, mixed>
     */
    public function createMessage(
        string $system,
        array $messages,
        array $tools,
        int $maxTokens = 1024,
        ?string $model = null,
    ): array {
        $client = $this->http ?? new Client(['timeout' => max(5, (int) ($this->config->getResponseTimeoutMs() / 1000))]);

        $body = [
            'model' => $model ?? $this->config->getAnthropicModel(),
            'max_tokens' => $maxTokens,
            'system' => $system,
            'messages' => $messages,
        ];
        if ($tools !== []) {
            $body['tools'] = $tools;
        }

        $maxAttempts = 3;
        $lastError = ['error' => 'anthropic_http', 'message' => 'LLM request failed.'];

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                $response = $client->post(self::API_URL, [
                    'headers' => [
                        'x-api-key' => $this->config->getAnthropicApiKey(),
                        'anthropic-version' => '2023-06-01',
                        'content-type' => 'application/json',
                    ],
                    'json' => $body,
                ]);
            } catch (RequestException $e) {
                $code = $e->hasResponse() ? $e->getResponse()->getStatusCode() : 0;
                $responseBody = $e->hasResponse() ? (string) $e->getResponse()->getBody() : '';
                error_log(sprintf(
                    'CopilotAnthropicClient: RequestException attempt=%d code=%d model=%s body=%s',
                    $attempt,
                    $code,
                    $body['model'],
                    substr($responseBody, 0, 500),
                ));
                if ($attempt < $maxAttempts && ($code === 429 || $code >= 500)) {
                    usleep(200000 * $attempt);
                    continue;
                }
                return $lastError;
            } catch (GuzzleException $e) {
                error_log(sprintf(
                    'CopilotAnthropicClient: GuzzleException attempt=%d message=%s',
                    $attempt,
                    substr($e->getMessage(), 0, 300),
                ));
                if ($attempt < $maxAttempts) {
                    usleep(150000 * $attempt);
                    continue;
                }
                return $lastError;
            }

            $decoded = json_decode((string) $response->getBody(), true);
            return is_array($decoded) ? $decoded : ['error' => 'invalid_response'];
        }

        return $lastError;
    }
}
