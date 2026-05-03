<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Repository;

use OpenEMR\Common\Uuid\UuidRegistry;

/**
 * Persists physician feedback ratings for copilot responses.
 *
 * Feedback is keyed by the tracer request_id (the root span ID from
 * LangFuse or LangSmith), enabling correlation between local ratings
 * and the corresponding trace entry in the observability backend.
 *
 * Low-rated responses that passed verification are the most valuable
 * signal for improving verifiers over time.
 *
 * HIPAA: No PHI is stored here. Comments are free-text entered by the
 * clinician and must not include patient-identifying information.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
final class FeedbackRepository
{
    public function isAvailable(): bool
    {
        try {
            $row = sqlQuery(
                "SELECT 1 AS ok FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1",
                ['copilot_feedback']
            );
            return !empty($row['ok']);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Persist a physician rating for a single copilot response.
     *
     * @param string      $requestId           Tracer root-span ID returned in the API response
     * @param string      $conversationUuidHex Hex conversation UUID (may be empty for briefing requests)
     * @param int         $userId              Authenticated provider user ID
     * @param 'up'|'down' $rating              Physician rating
     * @param string      $comment             Optional free-text comment (no PHI)
     * @param string|null $verificationStatus  Verification status of the rated response, if known
     */
    public function record(
        string $requestId,
        string $conversationUuidHex,
        int $userId,
        string $rating,
        string $comment = '',
        ?string $verificationStatus = null,
    ): void {
        if (!$this->isAvailable()) {
            return;
        }

        $convBin = $conversationUuidHex !== '' ? $this->uuidHexToBinary($conversationUuidHex) : null;

        sqlStatement(
            "INSERT INTO copilot_feedback (request_id, conversation_uuid, user_id, rating, comment, verification_status)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE rating = VALUES(rating), comment = VALUES(comment)",
            [
                $requestId,
                $convBin,
                $userId,
                $rating,
                $comment !== '' ? $comment : null,
                $verificationStatus,
            ]
        );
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
