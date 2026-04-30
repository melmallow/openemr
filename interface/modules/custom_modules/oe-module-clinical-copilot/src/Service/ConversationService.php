<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

use OpenEMR\Modules\ClinicalCopilot\Repository\ConversationRepository;

final class ConversationService
{
    public function __construct(
        private readonly ConversationRepository $repository = new ConversationRepository(),
    ) {
    }

    /**
     * @param array<string, mixed> $assistantPayload full orchestrator result (content, citations, verification, metadata)
     */
    public function recordExchange(
        string $conversationUuid,
        string $patientUuidString,
        int $userId,
        string $userMessage,
        array $assistantPayload,
    ): void {
        if ($userId > 0) {
            $this->repository->ensureConversation($conversationUuid, $patientUuidString, $userId);

            $this->repository->appendMessage($conversationUuid, 'user', $userMessage);

            $verification = $assistantPayload['verification'] ?? [];
            $status = is_array($verification) && isset($verification['status']) ? (string) $verification['status'] : null;
            $citations = isset($assistantPayload['citations']) && is_array($assistantPayload['citations']) ? $assistantPayload['citations'] : null;
            $toolCalls = isset($assistantPayload['tool_calls']) && is_array($assistantPayload['tool_calls']) ? $assistantPayload['tool_calls'] : null;
            $toolResults = isset($assistantPayload['tool_results']) && is_array($assistantPayload['tool_results']) ? $assistantPayload['tool_results'] : null;

            $this->repository->appendMessage(
                $conversationUuid,
                'assistant',
                (string) ($assistantPayload['content'] ?? ''),
                $citations,
                $status,
                isset($assistantPayload['metadata']['tokens_input']) ? (int) $assistantPayload['metadata']['tokens_input'] : null,
                isset($assistantPayload['metadata']['tokens_output']) ? (int) $assistantPayload['metadata']['tokens_output'] : null,
                isset($assistantPayload['metadata']['latency_ms']) ? (int) $assistantPayload['metadata']['latency_ms'] : null,
                $toolCalls,
                $toolResults,
            );
        }

        $key = 'conversation:' . $conversationUuid;
        $messages = $_SESSION[$key] ?? [];
        if (!is_array($messages)) {
            $messages = [];
        }
        $messages[] = ['role' => 'user', 'content' => $userMessage];
        $messages[] = [
            'role' => 'assistant',
            'content' => (string) ($assistantPayload['content'] ?? ''),
            'citations' => $assistantPayload['citations'] ?? [],
            'tool_calls' => $assistantPayload['tool_calls'] ?? [],
            'tool_results' => $assistantPayload['tool_results'] ?? [],
        ];
        $_SESSION[$key] = $messages;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getHistory(string $conversationUuid, int $userId): array
    {
        $db = $this->repository->getMessagesForConversation($conversationUuid, $userId);
        if ($db !== []) {
            return $db;
        }
        $messages = $_SESSION['conversation:' . $conversationUuid] ?? [];
        return is_array($messages) ? $messages : [];
    }
}
