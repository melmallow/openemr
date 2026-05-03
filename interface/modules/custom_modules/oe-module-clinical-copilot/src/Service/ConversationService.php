<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Modules\ClinicalCopilot\Repository\ConversationRepository;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final class ConversationService
{
    public function __construct(
        private readonly ConversationRepository $repository = new ConversationRepository(),
        private readonly ?SessionInterface $session = null,
    ) {
    }

    private function getSession(): SessionInterface
    {
        return $this->session ?? SessionWrapperFactory::getInstance()->getActiveSession();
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

        $key = 'conversation:' . $patientUuidString . ':' . $conversationUuid;
        $session = $this->getSession();
        $messages = $session->get($key, []);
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
        $session->set($key, $messages);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getHistory(string $conversationUuid, int $userId, string $patientUuid): array
    {
        $db = $this->repository->getMessagesForConversation($conversationUuid, $userId, $patientUuid);
        if ($db !== []) {
            return $db;
        }
        $messages = $this->getSession()->get('conversation:' . $patientUuid . ':' . $conversationUuid, []);
        return is_array($messages) ? $messages : [];
    }
}
