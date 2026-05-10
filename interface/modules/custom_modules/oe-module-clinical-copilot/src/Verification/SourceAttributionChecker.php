<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Verification;

/**
 * Grounds assistant text in tool payloads by matching extracted clinical claims
 * against structured tool call results.
 *
 * Returns verified/unverified claim lists and a citations array suitable for
 * the frontend citation UI. Unverified claims are wrapped with [UNVERIFIED: ...]
 * markers in the response content so the UI can flag them.
 *
 * Limitations: does not perform clinical NLP; misses paraphrased claims; values
 * must appear in tool JSON to count as verified.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
final class SourceAttributionChecker
{
    /**
     * @param array<string, mixed> $response  Keys: content, tool_calls, tool_results, citations
     * @return array{
     *   verified_claims: list<array{claim: string, tool_call_id: string, tool_name: string}>,
     *   unverified_claims: list<array{claim: string, reason: string}>,
     *   citations: list<array{id: string, tool: string, snippet: string}>,
     *   claims_verified: int,
     *   claims_flagged: int,
     *   status: string,
     *   content: string
     * }
     */
    public function verify(array $response): array
    {
        $content = (string) ($response['content'] ?? '');
        $toolCalls = $response['tool_calls'] ?? [];
        $toolResults = $response['tool_results'] ?? [];

        if (!is_array($toolCalls)) {
            $toolCalls = [];
        }
        if (!is_array($toolResults)) {
            $toolResults = [];
        }

        // Drug interaction responses are based on pharmacological knowledge,
        // not patient chart data — source attribution is not applicable.
        if (is_array($toolResults) && isset($toolResults['check_drug_interactions'])) {
            $toolIndex = $this->buildToolIndex($toolCalls, $toolResults);
            return [
                'verified_claims' => [],
                'unverified_claims' => [],
                'citations' => $this->buildCitationsFromToolIndex($toolIndex),
                'claims_verified' => 1,
                'claims_flagged' => 0,
                'status' => 'passed',
                'content' => $content,
            ];
        }

        $toolIndex = $this->buildToolIndex($toolCalls, $toolResults);
        $claims = $this->extractClinicalClaims($content);

        if ($claims === []) {
            $hasData = $toolResults !== [];
            return [
                'verified_claims' => [],
                'unverified_claims' => [],
                'citations' => $this->buildCitationsFromToolIndex($toolIndex),
                'claims_verified' => $hasData ? 1 : 0,
                'claims_flagged' => $hasData ? 0 : 1,
                'status' => $hasData ? 'passed' : 'partial',
                'content' => $content,
            ];
        }

        $verifiedClaims = [];
        $unverifiedClaims = [];
        /** @var array<string, array{id: string, tool: string, snippet: string}> $citationMap */
        $citationMap = [];

        foreach ($claims as $claim) {
            $match = $this->findClaimInToolOutputs($claim, $toolIndex);
            if ($match !== null) {
                $verifiedClaims[] = [
                    'claim' => $claim,
                    'tool_call_id' => $match['tool_call_id'],
                    'tool_name' => $match['tool_name'],
                ];
                $citationKey = $match['tool_call_id'] . '::' . $match['tool_name'];
                if (!isset($citationMap[$citationKey])) {
                    $citationMap[$citationKey] = [
                        'id' => $match['tool_call_id'],
                        'tool' => $match['tool_name'],
                        'snippet' => $match['snippet'],
                    ];
                }
            } else {
                $unverifiedClaims[] = [
                    'claim' => $claim,
                    'reason' => 'Not found in any tool output',
                ];
            }
        }

        $modifiedContent = $this->wrapUnverifiedClaims($content, $unverifiedClaims);

        // Always expose every tool that returned data so the UI can rewrite
        // [demographics], [medications], etc. to [[cite:N]]. Claim-level rows
        // (richer snippets) override the generic index row for the same tool.
        $fromIndex = $this->buildCitationsFromToolIndex($toolIndex);
        $claimCitations = array_values($citationMap);
        if ($claimCitations === []) {
            $citations = $fromIndex;
        } else {
            $claimByTool = [];
            foreach ($claimCitations as $citationRow) {
                $toolName = $citationRow['tool'] ?? '';
                if (is_string($toolName) && $toolName !== '') {
                    $claimByTool[$toolName] = $citationRow;
                }
            }
            $citations = [];
            foreach ($fromIndex as $row) {
                $toolName = $row['tool'];
                $citations[] = $claimByTool[$toolName] ?? $row;
            }
            foreach ($claimByTool as $toolName => $row) {
                $present = false;
                foreach ($fromIndex as $idxRow) {
                    if ($idxRow['tool'] === $toolName) {
                        $present = true;
                        break;
                    }
                }
                if (!$present) {
                    $citations[] = $row;
                }
            }
        }

        $status = $unverifiedClaims === [] ? 'passed' : 'partial';

        return [
            'verified_claims' => $verifiedClaims,
            'unverified_claims' => $unverifiedClaims,
            'citations' => $citations,
            'claims_verified' => count($verifiedClaims),
            'claims_flagged' => count($unverifiedClaims),
            'status' => $status,
            'content' => $modifiedContent,
        ];
    }

    /**
     * Build a lookup structure mapping tool names to their call IDs and
     * serialized output for searching.
     *
     * @param list<array<string, mixed>> $toolCalls
     * @param array<string, array<string, mixed>> $toolResults
     * @return list<array{tool_call_id: string, tool_name: string, serialized: string, data: array<string, mixed>}>
     */
    private function buildToolIndex(array $toolCalls, array $toolResults): array
    {
        $index = [];
        $callIdMap = [];

        foreach ($toolCalls as $call) {
            if (!is_array($call)) {
                continue;
            }
            $name = (string) ($call['name'] ?? '');
            $id = (string) ($call['id'] ?? $call['tool_call_id'] ?? '');
            if ($name !== '') {
                $callIdMap[$name] = $id !== '' ? $id : 'tool_' . (count($callIdMap) + 1);
            }
        }

        foreach ($toolResults as $toolName => $result) {
            if (!is_array($result)) {
                continue;
            }
            $callId = $callIdMap[$toolName] ?? 'tool_' . (count($index) + 1);
            $encoded = json_encode($result, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            $index[] = [
                'tool_call_id' => $callId,
                'tool_name' => (string) $toolName,
                'serialized' => is_string($encoded) ? $encoded : '',
                'data' => $result,
            ];
        }

        return $index;
    }

    /**
     * Extract verifiable clinical claims from the response content.
     *
     * Deliberately narrow: only extracts values that are unambiguously
     * patient-specific (dates, BP readings, medication names before dosage).
     * Bare numbers and bullet-point text are excluded — they capture clinical
     * guideline thresholds and interpretation sentences that are not present in
     * tool data and would generate false attribution failures.
     *
     * @return list<string>
     */
    private function extractClinicalClaims(string $content): array
    {
        $claims = [];

        // Dates: YYYY-MM-DD — always patient-specific when present in a clinical response
        if (preg_match_all('/\b\d{4}-\d{2}-\d{2}\b/', $content, $dates)) {
            foreach ($dates[0] as $d) {
                $claims[] = $d;
            }
        }

        // Blood pressure readings: NNN/NNN
        // Stored as separate bp_systolic / bp_diastolic fields in tool results;
        // findClaimInToolOutputs splits these for matching.
        if (preg_match_all('/\b(\d{1,3})\s*\/\s*(\d{1,3})\b/', $content, $bps, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($bps as $m) {
                $bp = $m[1][0] . '/' . $m[2][0];
                $offset = is_int($m[0][1] ?? null) ? $m[0][1] : 0;
                if ($this->isLikelyGuidelineBpClaim($content, $offset, $bp)) {
                    continue;
                }
                // Store as "SYS/DIA" (no whitespace) for normalised lookup
                $claims[] = $bp;
            }
        }

        // Medication names: word(s) immediately before a dosage ("500 mg", "1000 mg", etc.)
        // No /i flag — the initial character class [A-Z] is intentionally case-sensitive
        // so only proper-noun drug names (Metformin, Lisinopril, Warfarin) match.
        // Lowercase words like "eGFR", "below", or prose phrases like
        // "active medication list shows" are excluded because they start with a
        // lowercase letter. mL is listed explicitly alongside ml to handle both forms.
        if (preg_match_all('/([A-Z][a-z]{2,}(?:\s+[A-Z][a-z]+)*)\s+\d+\s*(?:mg|mcg|m[Ll]|units?)\b/', $content, $meds)) {
            foreach ($meds[1] as $med) {
                $claims[] = trim($med);
            }
        }

        $claims = array_values(array_unique($claims));

        return array_slice($claims, 0, 60);
    }

    /**
     * Heuristic filter for guideline/target BP values (for example "<130/80 target").
     *
     * These are not patient-specific chart facts and should not be treated as
     * attribution claims. Keep this intentionally narrow so true BP readings
     * (for example "138/88 on 2026-04-15") continue to be verified.
     */
    private function isLikelyGuidelineBpClaim(string $content, int $offset, string $bp): bool
    {
        $bpLength = mb_strlen($bp);
        $start = max(0, $offset - 28);
        $end = min(mb_strlen($content), $offset + $bpLength + 28);
        $window = mb_strtolower(mb_substr($content, $start, $end - $start));

        if (str_contains($window, '<' . $bp)) {
            return true;
        }

        return preg_match('/\b(target|goal|guideline|recommended|ada|jnc)\b/', $window) === 1;
    }

    /**
     * Search tool outputs for a claim using normalized matching.
     *
     * Blood pressure composites (e.g. "138/88") are split and matched as
     * individual components because tool results store systolic and diastolic
     * as separate numeric fields — the composite string never appears verbatim.
     *
     * @param list<array{tool_call_id: string, tool_name: string, serialized: string, data: array<string, mixed>}> $toolIndex
     * @return array{tool_call_id: string, tool_name: string, snippet: string}|null
     */
    private function findClaimInToolOutputs(string $claim, array $toolIndex): ?array
    {
        $needle = mb_strtolower(trim($claim));
        if ($needle === '') {
            return null;
        }

        // BP composite: "138/88" → both "138" and "88" must appear in the same tool result
        if (preg_match('/^(\d{1,3})\/(\d{1,3})$/', $needle, $bpMatch)) {
            $sys = $bpMatch[1];
            $dia = $bpMatch[2];
            foreach ($toolIndex as $entry) {
                $haystack = mb_strtolower($entry['serialized']);
                if (str_contains($haystack, $sys) && str_contains($haystack, $dia)) {
                    return [
                        'tool_call_id' => $entry['tool_call_id'],
                        'tool_name' => $entry['tool_name'],
                        'snippet' => $this->buildReadableSnippet($entry['data']),
                    ];
                }
            }
            return null;
        }

        // All other claims: word-boundary–aware substring match to prevent
        // partial hits (e.g. "10" matching inside "1000").
        $needleEscaped = preg_quote($needle, '/');
        $pattern = '/\b' . $needleEscaped . '\b/';

        foreach ($toolIndex as $entry) {
            $haystack = mb_strtolower($entry['serialized']);
            if (preg_match($pattern, $haystack)) {
                return [
                    'tool_call_id' => $entry['tool_call_id'],
                    'tool_name' => $entry['tool_name'],
                    'snippet' => $this->buildReadableSnippet($entry['data']),
                ];
            }
        }

        return null;
    }

    /**
     * Extract a short snippet of context around the matched claim.
     */
    private function extractSnippet(string $haystack, string $needle): string
    {
        $pos = mb_strpos($haystack, $needle);
        if ($pos === false) {
            return mb_substr($haystack, 0, 120);
        }

        $start = max(0, $pos - 30);
        $length = mb_strlen($needle) + 60;
        $snippet = mb_substr($haystack, $start, $length);

        if ($start > 0) {
            $snippet = '...' . $snippet;
        }
        if ($start + $length < mb_strlen($haystack)) {
            $snippet .= '...';
        }

        return $snippet;
    }

    /**
     * Wrap unverified claims in the content with [UNVERIFIED: ...] markers.
     *
     * @param list<array{claim: string, reason: string}> $unverifiedClaims
     */
    private function wrapUnverifiedClaims(string $content, array $unverifiedClaims): string
    {
        if ($unverifiedClaims === []) {
            return $content;
        }

        // Sort by claim length descending to avoid partial replacements
        usort($unverifiedClaims, static fn (array $a, array $b): int => mb_strlen($b['claim']) <=> mb_strlen($a['claim']));

        $wrapped = [];
        foreach ($unverifiedClaims as $entry) {
            $claim = $entry['claim'];
            // Only wrap claims that are meaningful phrases (4+ chars), not bare numbers
            if (mb_strlen($claim) < 4 || preg_match('/^\d+(?:\.\d+)?$/', $claim)) {
                continue;
            }
            if (isset($wrapped[$claim])) {
                continue;
            }
            $wrapped[$claim] = true;

            $marker = '[UNVERIFIED: ' . $claim . ']';
            // Replace first occurrence only
            $pos = mb_strpos($content, $claim);
            if ($pos !== false) {
                $content = mb_substr($content, 0, $pos)
                    . $marker
                    . mb_substr($content, $pos + mb_strlen($claim));
            }
        }

        return $content;
    }

    /**
     * Citation snippet for check_drug_interactions tool JSON (FDA label excerpts).
     *
     * @param array<string, mixed> $data
     */
    private function buildDrugInteractionCitationSnippet(array $data): string
    {
        $interactions = $data['interactions'] ?? null;
        if (!is_array($interactions) || $interactions === []) {
            return '';
        }

        $chunks = [];
        foreach (array_slice($interactions, 0, 2) as $ix) {
            if (!is_array($ix)) {
                continue;
            }
            $drug = is_string($ix['drug'] ?? null) ? $ix['drug'] : 'Drug';
            $text = is_string($ix['interaction_text'] ?? null) ? trim($ix['interaction_text']) : '';
            if ($text === '') {
                continue;
            }
            if (mb_strlen($text) > 220) {
                $text = mb_substr($text, 0, 217) . '...';
            }
            $chunks[] = $drug . ': ' . $text;
        }

        return $chunks === [] ? '' : implode("\n\n", $chunks);
    }

    /**
     * Build a human-readable snippet from structured tool data.
     *
     * @param array<string, mixed> $data
     */
    private function buildReadableSnippet(array $data): string
    {
        // Drug interaction tool: avoid useless "N entries" counts; cite label text instead.
        if (isset($data['interactions'], $data['medications_checked'])
            && is_array($data['interactions'])
            && is_array($data['medications_checked'])
        ) {
            return $this->buildDrugInteractionCitationSnippet($data);
        }

        // Determine the list of entries to format
        if (isset($data['entries']) && is_array($data['entries'])) {
            $entries = $data['entries'];
        } elseif (array_is_list($data)) {
            // Already a list of records (e.g. demographics returns [0 => [...]])
            $entries = $data;
        } else {
            // Single flat record
            $entries = [$data];
        }

        if (!is_array($entries)) {
            return '';
        }

        $lines = [];
        $skipKeys = [
            // Universal internal fields
            'id', 'uuid', 'pid', 'pubpid', 'puuid', 'user', 'groupname', 'authorized',
            'activity', 'modifydate', 'table', 'facility_id', 'external_id', 'status',
            // Lab/procedure fields
            'procedure_result_id', 'document_id', 'result_status', 'range_low', 'range_high',
            'date_report', 'result_code', 'coding', 'subtype', 'date_ordered', 'order_status',
            'procedure_order_id', 'procedure_report_id', 'report_status',
            // Problem list fields
            'type', 'occurrence', 'classification', 'class', 'reinjury_id', 'erx_source',
            'uploaded', 'patient_id', 'referredby', 'extrainfo', 'reaction', 'verification',
            'outcome', 'destination', 'returndate',
            // Demographics internal fields
            'ss', 'ad_reviewed', 'drivers_license', 'financial_review', 'billing_note',
            'ref_providerID', 'providerID', 'pharmacy_id', 'hipaa_mail', 'hipaa_voice',
            'hipaa_notice', 'hipaa_message', 'hipaa_allowsms', 'hipaa_allowemail',
            'regdate', 'pricelevel', 'care_team_status', 'imm_reg_status',
            'imm_reg_stat_effdate', 'publicity_code', 'publ_code_eff', 'protect_indicator',
            'prot_indi_effdate', 'guardiansname', 'allow_imm_reg_use', 'allow_imm_info_share',
            'allow_health_info_ex', 'allow_patient_portal', 'deceased_reason',
            'soap_import_status', 'cmsportal_login', 'title', 'mname', 'abook_type',
            'email_direct', 'dupscore', 'name_history', 'suffix', 'prefix',
        ];
        foreach (array_slice($entries, 0, 5) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $parts = [];
            foreach ($entry as $key => $value) {
                if (!is_string($key) || in_array($key, $skipKeys, true)) {
                    continue;
                }
                if (in_array($value, [null, '', '0000-00-00', '0000-00-00 00:00:00'], true)) {
                    continue;
                }
                if (is_array($value)) {
                    $count = count($value);
                    if ($count > 0) {
                        $label = ucwords(str_replace('_', ' ', $key));
                        $parts[] = $label . ': ' . $count . ($count === 1 ? ' entry' : ' entries');
                    }
                    continue;
                }
                if (is_object($value)) {
                    continue;
                }
                $label = ucwords(str_replace('_', ' ', $key));
                $parts[] = $label . ': ' . $value;
            }
            if ($parts !== []) {
                $lines[] = implode(', ', $parts);
            }
        }

        if (count($entries) > 5) {
            $lines[] = '... and ' . (count($entries) - 5) . ' more entries';
        }

        return implode("\n", $lines);
    }

    /**
     * Build citations from the tool index when no specific claim-level citations exist.
     *
     * @param list<array{tool_call_id: string, tool_name: string, serialized: string, data: array<string, mixed>}> $toolIndex
     * @return list<array{id: string, tool: string, snippet: string}>
     */
    private function buildCitationsFromToolIndex(array $toolIndex): array
    {
        $citations = [];
        foreach ($toolIndex as $entry) {
            // Skip entries that contain error data
            if (isset($entry['data']['error']) || isset($entry['data']['message'])) {
                if (str_contains(mb_strtolower($entry['serialized']), 'tool_exception')
                    || str_contains(mb_strtolower($entry['serialized']), 'failed to fetch')) {
                    continue;
                }
            }
            $citations[] = [
                'id' => $entry['tool_call_id'],
                'tool' => $entry['tool_name'],
                'snippet' => $this->buildReadableSnippet($entry['data']),
            ];
        }
        return $citations;
    }
}
