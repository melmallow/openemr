<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Verification;

/**
 * Grounds assistant text in tool payloads by searching normalized source text.
 *
 * Limitations: does not perform clinical NLP; misses paraphrased claims; numbers must appear
 * in tool JSON (or citation payloads) to count as verified.
 */
final class SourceAttributionChecker
{
    /**
     * @param array<string, mixed> $response
     * @return array{claims_verified:int,claims_flagged:int,status:string}
     */
    public function verify(array $response): array
    {
        $content = (string) ($response['content'] ?? '');
        $citations = $response['citations'] ?? [];
        $toolResults = $response['tool_results'] ?? [];

        $sourceBlob = $this->buildSourceBlob(is_array($citations) ? $citations : [], is_array($toolResults) ? $toolResults : []);
        $claims = $this->extractVerifiableFragments($content);

        if ($claims === []) {
            $hasCitations = is_array($citations) && $citations !== [];
            return [
                'claims_verified' => $hasCitations ? 1 : 0,
                'claims_flagged' => $hasCitations ? 0 : 1,
                'status' => $hasCitations ? 'passed' : 'partial',
            ];
        }

        $verified = 0;
        $flagged = 0;
        $normalizedSource = mb_strtolower($sourceBlob);

        foreach ($claims as $fragment) {
            $needle = mb_strtolower($fragment);
            if ($needle === '') {
                continue;
            }
            if (str_contains($normalizedSource, $needle)) {
                $verified++;
            } else {
                $flagged++;
            }
        }

        $status = $flagged === 0 ? 'passed' : 'partial';

        return [
            'claims_verified' => $verified,
            'claims_flagged' => $flagged,
            'status' => $status,
        ];
    }

    /**
     * @param list<array<string, mixed>> $citations
     * @param array<string, array<string, mixed>> $toolResults
     */
    private function buildSourceBlob(array $citations, array $toolResults): string
    {
        $encTools = json_encode($toolResults, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $parts = [is_string($encTools) ? $encTools : ''];
        foreach ($citations as $c) {
            if (is_array($c)) {
                $e = json_encode($c, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
                $parts[] = is_string($e) ? $e : '';
            }
        }

        return implode("\n", array_filter($parts, static fn ($p) => is_string($p) && $p !== ''));
    }

    /**
     * @return list<string>
     */
    private function extractVerifiableFragments(string $content): array
    {
        $out = [];

        if (preg_match_all('/\b\d{4}-\d{2}-\d{2}\b/', $content, $dates)) {
            foreach ($dates[0] as $d) {
                $out[] = $d;
            }
        }

        if (preg_match_all('/\b\d{1,3}\s*\/\s*\d{1,3}\b/', $content, $bps)) {
            foreach ($bps[0] as $bp) {
                $out[] = preg_replace('/\s+/', '', $bp) ?? $bp;
            }
        }

        if (preg_match_all('/\b\d+(?:\.\d+)?\b/', $content, $nums)) {
            foreach ($nums[0] as $n) {
                if (strlen($n) >= 2) {
                    $out[] = $n;
                }
            }
        }

        $out = array_values(array_unique($out));

        return array_slice($out, 0, 40);
    }
}
