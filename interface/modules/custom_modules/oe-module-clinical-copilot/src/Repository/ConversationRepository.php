<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Repository;

use OpenEMR\Common\Uuid\UuidRegistry;

/**
 * Persists copilot conversations and messages (module-owned tables only).
 */
final class ConversationRepository
{
    public function isAvailable(): bool
    {
        try {
            $row = sqlQuery(
                "SELECT 1 AS ok FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1",
                ['copilot_conversations']
            );
            return !empty($row['ok']);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param array<string, mixed>|null $citations
     * @param list<array<string, mixed>>|null $toolCalls Anthropic-style tool_use summaries or deterministic markers
     * @param array<string, mixed>|null $toolResults Map of tool name to tool payload (same shape as API tool_results)
     */
    public function appendMessage(
        string $conversationUuidHex,
        string $role,
        string $content,
        ?array $citations = null,
        ?string $verificationStatus = null,
        ?int $tokensIn = null,
        ?int $tokensOut = null,
        ?int $latencyMs = null,
        ?array $toolCalls = null,
        ?array $toolResults = null,
    ): void {
        if (!$this->isAvailable()) {
            return;
        }
        $convBin = $this->uuidHexToBinary($conversationUuidHex);
        $cites = $citations !== null ? json_encode($citations, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) : null;
        $tc = $toolCalls !== null ? json_encode($toolCalls, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) : null;
        $tr = $toolResults !== null ? json_encode($toolResults, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) : null;

        sqlStatement(
            "INSERT INTO copilot_messages (conversation_uuid, role, content, tool_calls, tool_results, source_citations, verification_status, tokens_input, tokens_output, latency_ms) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [
                $convBin,
                $role,
                $content,
                $tc,
                $tr,
                $cites,
                $verificationStatus,
                $tokensIn,
                $tokensOut,
                $latencyMs,
            ]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getMessagesForConversation(string $conversationUuidHex, int $userId, string $patientUuidString): array
    {
        if (!$this->isAvailable()) {
            return [];
        }
        $convBin = $this->uuidHexToBinary($conversationUuidHex);
        $patBin  = UuidRegistry::uuidToBytes($patientUuidString);
        $res = sqlStatement(
            "SELECT m.role, m.content, m.tool_calls, m.tool_results, m.source_citations, m.verification_status, m.created_at
             FROM copilot_messages m
             INNER JOIN copilot_conversations c ON c.uuid = m.conversation_uuid
             WHERE m.conversation_uuid = ? AND c.user_id = ? AND c.patient_uuid = ?
             ORDER BY m.id ASC",
            [$convBin, $userId, $patBin]
        );
        $out = [];
        while ($row = sqlFetchArray($res)) {
            $out[] = [
                'role' => $row['role'],
                'content' => $row['content'],
                'tool_calls' => $row['tool_calls'] !== null ? json_decode((string) $row['tool_calls'], true) : null,
                'tool_results' => $row['tool_results'] !== null ? json_decode((string) $row['tool_results'], true) : null,
                'citations' => $row['source_citations'] !== null ? json_decode((string) $row['source_citations'], true) : null,
                'verification_status' => $row['verification_status'],
                'created_at' => $row['created_at'],
            ];
        }
        return $out;
    }

    /**
     * Ensure a conversation row exists; returns the same client conversation id (hex).
     */
    public function ensureConversation(string $conversationUuidHex, string $patientUuidString, int $userId): string
    {
        if (!$this->isAvailable()) {
            return $conversationUuidHex;
        }
        $convBin = $this->uuidHexToBinary($conversationUuidHex);
        $patBin = UuidRegistry::uuidToBytes($patientUuidString);
        $existing = sqlQuery(
            "SELECT patient_uuid FROM copilot_conversations WHERE uuid = ? AND user_id = ? LIMIT 1",
            [$convBin, $userId]
        );
        if (!empty($existing)) {
            // Reject if the stored conversation belongs to a different patient.
            // This prevents a client-supplied conversationId from crossing patient boundaries.
            $storedPatBin = (string) $existing['patient_uuid'];
            if (!hash_equals($patBin, $storedPatBin)) {
                throw new \DomainException('Conversation does not belong to the active patient.');
            }
            return $conversationUuidHex;
        }
        sqlStatement(
            "INSERT INTO copilot_conversations (uuid, patient_uuid, user_id) VALUES (?, ?, ?)",
            [$convBin, $patBin, $userId]
        );
        return $conversationUuidHex;
    }

    private function uuidHexToBinary(string $uuid): string
    {
        $hex = preg_replace('/[^a-fA-F0-9]/', '', $uuid) ?? '';
        if (strlen($hex) === 32) {
            $b = hex2bin($hex);
            return $b !== false ? $b : '';
        }
        try {
            return UuidRegistry::uuidToBytes($uuid);
        } catch (\Throwable) {
            return '';
        }
    }
}
