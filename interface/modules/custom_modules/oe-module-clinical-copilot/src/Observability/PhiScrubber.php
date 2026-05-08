<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Observability;

/**
 * Regex-based PHI scrubber for observability payloads.
 *
 * Replaces recognisable PHI patterns with typed redaction placeholders
 * (e.g. [REDACTED_SSN]) before any data is forwarded to external
 * observability backends such as LangFuse.
 *
 * Design principles:
 * - Redact and continue — a redacted payload is always better than a
 *   dropped trace or a thrown exception in the clinical flow.
 * - Typed placeholders — [REDACTED_SSN] vs [REDACTED] lets reviewers
 *   understand what kind of PHI leaked without exposing the value.
 * - Recursive — handles arbitrarily nested arrays so that callers do not
 *   need to pre-flatten their payloads.
 * - Non-string scalars (int, float, bool, null) pass through unchanged;
 *   only strings are inspected.
 *
 * Patterns covered:
 *  1. SSN              — 123-45-6789
 *  2. US phone         — (555) 123-4567 / 555.123.4567 / +1 555 123 4567
 *  3. Email address    — user@example.com
 *  4. Labeled DOB      — dob: 01/15/1980  |  date of birth: 1980-01-15
 *  5. Labeled MRN      — MRN: A12345  |  medical record number: 00042
 *  6. Labeled name     — patient name: Jane Doe  |  name: John Smith
 *  7. Street address   — 123 Main Street  |  456 Oak Ave
 *  8. Labeled member ID — member_id: XYZ1234  |  insurance id: ABC9876
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Melissa Hargis <melissahargis@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Melissa Hargis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
final class PhiScrubber
{
    /**
     * Pattern → replacement pairs applied in order.
     * Using named placeholders makes Langfuse audit logs actionable:
     * a reviewer can grep for [REDACTED_ to find any leak events.
     *
     * @var list<array{pattern: non-empty-string, replacement: non-empty-string}>
     */
    private const RULES = [
        [
            // SSN: 123-45-6789
            'pattern'     => '/\b\d{3}-\d{2}-\d{4}\b/',
            'replacement' => '[REDACTED_SSN]',
        ],
        [
            // US phone: (555) 123-4567 | 555.123.4567 | +1 555 123-4567
            'pattern'     => '/\b(\+?1[-.\s]?)?\(?\d{3}\)?[-.\s]\d{3}[-.\s]\d{4}\b/',
            'replacement' => '[REDACTED_PHONE]',
        ],
        [
            // Email address
            'pattern'     => '/\b[a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,}\b/',
            'replacement' => '[REDACTED_EMAIL]',
        ],
        [
            // Labeled date of birth: "dob: 01/15/1980" | "date of birth: 1980-01-15"
            'pattern'     => '/\b(?:dob|date\s+of\s+birth|born(?:\s+on)?)\s*[:\-]?\s*\d{1,2}[\/\-]\d{1,2}[\/\-]\d{2,4}\b/i',
            'replacement' => '[REDACTED_DOB]',
        ],
        [
            // Labeled MRN: "MRN: 12345" | "medical record number: A00042" | "chart id: 99-X"
            'pattern'     => '/\b(?:mrn|medical\s+record(?:\s+number)?|chart\s+(?:id|number))\s*[:\-]?\s*[A-Z0-9\-]{4,20}\b/i',
            'replacement' => '[REDACTED_MRN]',
        ],
        [
            // Labeled name: "patient name: Jane Doe" | "name: John A. Smith"
            'pattern'     => '/\b(?:patient\s+name|name)\s*[:\-]\s*[A-Za-z][a-zA-Z\'\-\.]+(?:\s+[A-Za-z][a-zA-Z\'\-\.]+){1,3}\b/i',
            'replacement' => '[REDACTED_NAME]',
        ],
        [
            // Street address: "123 Main Street" | "456 Oak Ave" | "789 Elm Blvd"
            'pattern'     => '/\b\d{1,5}\s+[A-Z][a-z]+(?:\s+[A-Z][a-z]+)*\s+(?:Street|St|Avenue|Ave|Road|Rd|Drive|Dr|Lane|Ln|Boulevard|Blvd|Way|Court|Ct|Place|Pl)\b/i',
            'replacement' => '[REDACTED_ADDRESS]',
        ],
        [
            // Labeled insurance member ID: "member_id: XYZ123" | "insurance id: ABC9876"
            'pattern'     => '/\b(?:member[_\s]?id|insurance[_\s]?(?:id|member)?)\s*[:\-]?\s*[A-Z0-9\-]{6,20}\b/i',
            'replacement' => '[REDACTED_MEMBER_ID]',
        ],
    ];

    /**
     * Recursively scrub PHI from any value.
     *
     * - Strings: each PHI pattern is replaced with its typed placeholder.
     * - Arrays: every element (key and value) is processed recursively.
     *   Array keys are also scrubbed so that a PHI value used as a key
     *   (unusual but possible in debug dumps) is caught.
     * - All other types (int, float, bool, null, object): returned unchanged.
     *   Objects are not traversed; wrap them in an array first if needed.
     */
    public static function scrub(mixed $value): mixed
    {
        if (is_string($value)) {
            return self::scrubString($value);
        }

        if (is_array($value)) {
            $result = [];
            foreach ($value as $k => $v) {
                $cleanKey        = is_string($k) ? self::scrubString($k) : $k;
                $result[$cleanKey] = self::scrub($v);
            }
            return $result;
        }

        return $value;
    }

    private static function scrubString(string $value): string
    {
        foreach (self::RULES as $rule) {
            $scrubbed = preg_replace($rule['pattern'], $rule['replacement'], $value);
            // preg_replace returns null only on error; fall back to the unscrubbed value
            // rather than replacing the whole string with null.
            if (is_string($scrubbed)) {
                $value = $scrubbed;
            }
        }
        return $value;
    }
}
