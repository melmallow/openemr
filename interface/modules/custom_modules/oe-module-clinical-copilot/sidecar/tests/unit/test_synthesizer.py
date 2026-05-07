"""Tests for synthesizer citation parsing and bbox enrichment."""

from app.nodes.synthesizer import _parse_citation_block, _enrich_citations_with_bboxes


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


class TestEnrichCitationsWithBboxes:
    def test_attaches_bbox_for_patient_document(self) -> None:
        citations = [
            {
                "cite_id": 1,
                "source_type": "patient_document",
                "source_id": "42",
                "page_or_section": 1,
                "field_or_chunk_id": "hemoglobin_a1c",
                "quote_or_value": "HbA1c 8.2%",
            }
        ]
        extracted_data = {
            "results": [
                {
                    "test_name": "hemoglobin_a1c",
                    "value": "8.2",
                    "source_citation": {
                        "source_id": "42",
                        "field_or_chunk_id": "hemoglobin_a1c",
                        "bbox": {"page": 0, "x0": 10, "y0": 20, "x1": 100, "y1": 40,
                                 "page_width": 612, "page_height": 792},
                    },
                }
            ]
        }
        result = _enrich_citations_with_bboxes(citations, extracted_data)

        assert result[0]["bbox"] is not None
        assert result[0]["bbox"]["page"] == 0
        assert result[0]["bbox"]["x0"] == 10

    def test_guideline_citation_gets_null_bbox(self) -> None:
        citations = [
            {
                "cite_id": 2,
                "source_type": "guideline",
                "source_id": "ada-standards-2024.pdf",
                "page_or_section": 12,
                "field_or_chunk_id": "ada-standards-2024_12",
                "quote_or_value": "A1c target <7%",
            }
        ]
        result = _enrich_citations_with_bboxes(citations, {"results": []})

        assert result[0].get("bbox") is None

    def test_no_extracted_data_returns_citations_unchanged(self) -> None:
        citations = [
            {
                "cite_id": 1,
                "source_type": "patient_document",
                "source_id": "42",
                "field_or_chunk_id": "hemoglobin_a1c",
                "quote_or_value": "HbA1c 8.2%",
            }
        ]
        result = _enrich_citations_with_bboxes(citations, None)

        assert result[0].get("bbox") is None

    def test_unmatched_field_falls_back_to_document_bbox(self) -> None:
        """When field_or_chunk_id doesn't match, fall back to any bbox from the same document."""
        citations = [
            {
                "cite_id": 1,
                "source_type": "patient_document",
                "source_id": "42",
                "field_or_chunk_id": "glucose",
                "quote_or_value": "Glucose 152",
            }
        ]
        extracted_data = {
            "results": [
                {
                    "test_name": "hemoglobin_a1c",
                    "source_citation": {
                        "source_id": "42",
                        "field_or_chunk_id": "hemoglobin_a1c",
                        "bbox": {"page": 0, "x0": 10, "y0": 20, "x1": 100, "y1": 40,
                                 "page_width": 612, "page_height": 792},
                    },
                }
            ]
        }
        result = _enrich_citations_with_bboxes(citations, extracted_data)

        assert result[0]["bbox"] is not None
        assert result[0]["bbox"]["page"] == 0

    def test_intake_form_top_level_citation_bbox(self) -> None:
        """Intake forms store bbox in top-level source_citation, not in results."""
        citations = [
            {
                "cite_id": 1,
                "source_type": "patient_document",
                "source_id": "42",
                "field_or_chunk_id": "medications",
                "quote_or_value": "Metformin 1000mg",
            }
        ]
        extracted_data = {
            "results": [],
            "source_citation": {
                "source_id": "42",
                "field_or_chunk_id": "intake_form",
                "bbox": {"page": 0, "x0": 50, "y0": 100, "x1": 500, "y1": 700,
                         "page_width": 612, "page_height": 792},
            },
        }
        result = _enrich_citations_with_bboxes(citations, extracted_data)

        assert result[0]["bbox"] is not None
        assert result[0]["bbox"]["x0"] == 50

    def test_unmatched_document_gets_null_bbox(self) -> None:
        """When source_id doesn't match any extraction, bbox is None."""
        citations = [
            {
                "cite_id": 1,
                "source_type": "patient_document",
                "source_id": "999",
                "field_or_chunk_id": "glucose",
                "quote_or_value": "Glucose 152",
            }
        ]
        extracted_data = {
            "results": [
                {
                    "test_name": "hemoglobin_a1c",
                    "source_citation": {
                        "source_id": "42",
                        "field_or_chunk_id": "hemoglobin_a1c",
                        "bbox": {"page": 0, "x0": 10, "y0": 20, "x1": 100, "y1": 40,
                                 "page_width": 612, "page_height": 792},
                    },
                }
            ]
        }
        result = _enrich_citations_with_bboxes(citations, extracted_data)

        assert result[0].get("bbox") is None
