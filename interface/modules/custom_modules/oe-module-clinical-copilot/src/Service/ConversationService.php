<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

final class ConversationService
{
    /**
     * @param array<string, mixed> $message
     */
    public function appendMessage(string $conversationUuid, array $message): void
    {
        // Conversation persistence is intentionally staged and can be upgraded to DB writes.
        $key = 'conversation:' . $conversationUuid;
        $messages = $_SESSION[$key] ?? [];
        if (!is_array($messages)) {
            $messages = [];
        }
        $messages[] = $message;
        $_SESSION[$key] = $messages;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getHistory(string $conversationUuid): array
    {
        $messages = $_SESSION['conversation:' . $conversationUuid] ?? [];
        return is_array($messages) ? $messages : [];
    }
}
