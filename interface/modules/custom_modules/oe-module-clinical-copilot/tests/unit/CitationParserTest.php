<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Service\CitationParser;
use OpenEMR\Modules\ClinicalCopilot\Service\CitationResult;
use PHPUnit\Framework\TestCase;

final class CitationParserTest extends TestCase
{
    private CitationParser $parser;

    protected function setUp(): void
    {
        $this->parser = new CitationParser();
    }

    public function testParsesInlineCitationTags(): void
    {
        $input = 'The patient is taking Metformin 1000mg BID [medications] and has an HbA1c of 7.2% [labs].';

        $result = $this->parser->parse($input);

        $this->assertSame(['medications', 'labs'], $result->sections);
    }

    public function testDeduplicatesCitations(): void
    {
        $input = 'Metformin [medications] and Lisinopril [medications] are active.';

        $result = $this->parser->parse($input);

        $this->assertSame(['medications'], $result->sections);
    }

    public function testReturnsEmptyForNoCitations(): void
    {
        $input = 'I cannot find relevant data for that question.';

        $result = $this->parser->parse($input);

        $this->assertSame([], $result->sections);
    }

    public function testMapsToToolNames(): void
    {
        $input = 'BP is 130/85 [vitals] and last visit was 2025-02-15 [encounters].';

        $result = $this->parser->parse($input);

        $this->assertSame(['get_vital_signs', 'get_encounter_history'], $result->toolNames);
    }

    public function testStripsTagsFromCleanContent(): void
    {
        $input = 'Metformin 1000mg [medications] is active.';

        $result = $this->parser->parse($input);

        $this->assertSame('Metformin 1000mg is active.', $result->cleanContent);
    }

    public function testBuildsToolCallsMetadata(): void
    {
        $input = 'HbA1c 7.2% [labs] and weight 185 lbs [vitals].';

        $result = $this->parser->parse($input);

        $this->assertCount(2, $result->toolCalls);
        $this->assertSame('cite_1', $result->toolCalls[0]['id']);
        $this->assertSame('get_recent_labs', $result->toolCalls[0]['name']);
        $this->assertSame('llm_citation', $result->toolCalls[0]['source']);
        $this->assertSame('cite_2', $result->toolCalls[1]['id']);
        $this->assertSame('get_vital_signs', $result->toolCalls[1]['name']);
        $this->assertSame('llm_citation', $result->toolCalls[1]['source']);
    }
}
