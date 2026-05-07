"""Tests for synthesizer citation parsing and bbox enrichment."""

from app.nodes.synthesizer import _parse_citation_block


class TestParseCitationBlock:
    def test_extracts_narrative_and_citations(self) -> None:
        raw = (
            "## Patient Data\nHbA1c is 8.2% [[cite:1]]\n\n"
            "## Clinical Guidelines\nADA recommends <7% [[cite:2]]\n\n"
            "## Recommendations\nIntensify therapy [[cite:1]] [[cite:2]]\n\n"
            "```citations\n"
            '[{"cite_id": 1, "source_type": "patient_document", "source_id": "42",'
            ' "page_or_section": 1, "field_or_chunk_id": "hemoglobin_a1c",'
            ' "quote_or_value": "HbA1c 8.2%"},'
            '{"cite_id": 2, "source_type": "guideline", "source_id": "ada-standards-2024.pdf",'
            ' "page_or_section": 12, "field_or_chunk_id": "ada-standards-2024_12",'
            ' "quote_or_value": "A1c target <7% for most adults"}]\n'
            "```"
        )
        narrative, citations = _parse_citation_block(raw)

        assert "[[cite:1]]" in narrative
        assert "```citations" not in narrative
        assert len(citations) == 2
        assert citations[0]["cite_id"] == 1
        assert citations[0]["source_type"] == "patient_document"
        assert citations[1]["cite_id"] == 2
        assert citations[1]["source_type"] == "guideline"

    def test_missing_block_returns_empty_citations(self) -> None:
        raw = "## Patient Data\nHbA1c is 8.2% [[cite:1]]\n\nNo citation block here."
        narrative, citations = _parse_citation_block(raw)

        assert narrative == raw
        assert citations == []

    def test_malformed_json_returns_empty_citations(self) -> None:
        raw = (
            "## Patient Data\nSome text [[cite:1]]\n\n"
            "```citations\n"
            "this is not valid json\n"
            "```"
        )
        narrative, citations = _parse_citation_block(raw)

        assert "[[cite:1]]" in narrative
        assert "```citations" not in narrative
        assert citations == []

    def test_strips_cite_anchors_on_fallback(self) -> None:
        """When no citation block exists, narrative keeps [[cite:N]] anchors as-is."""
        raw = "HbA1c is 8.2% [[cite:1]]"
        narrative, citations = _parse_citation_block(raw)

        assert narrative == raw
        assert citations == []
