"""Tests for synthesizer citation parsing and bbox enrichment."""

from app.nodes.synthesizer import (
    _enrich_citations_with_bboxes,
    _fuzzy_find_bbox,
    _parse_citation_block,
    _strip_legacy_source_labels,
)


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


class TestStripLegacySourceLabels:
    def test_strips_inline_source_span_in_sentence(self) -> None:
        raw = (
            "Given the patient's diabetes Source: Problem List, "
            "the target is <130/80 mmHg [[cite:7]]."
        )

        cleaned = _strip_legacy_source_labels(raw)

        assert "Source: Problem List" not in cleaned
        assert "Given the patient's diabetes, the target is <130/80 mmHg [[cite:7]]." == cleaned

    def test_strips_bracketed_source_marker(self) -> None:
        raw = "A1c is elevated [Source: Guideline - ADA 2024] [[cite:2]]."

        cleaned = _strip_legacy_source_labels(raw)

        assert "[Source:" not in cleaned
        assert cleaned == "A1c is elevated [[cite:2]]."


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

    def test_unmatched_field_gets_null_bbox_without_fallback(self) -> None:
        """When field_or_chunk_id doesn't match and quote search fails, bbox is None.

        A wrong highlight (generic fallback) is worse than no highlight.
        """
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

        # No fallback to a different field's bbox — that would highlight the wrong area
        assert result[0]["bbox"] is None

    def test_intake_form_exact_field_match_gets_bbox(self) -> None:
        """Intake form citation with matching field_or_chunk_id gets its bbox."""
        citations = [
            {
                "cite_id": 1,
                "source_type": "patient_document",
                "source_id": "42",
                "field_or_chunk_id": "intake_form",
                "quote_or_value": "Berkeley Family Medical Group",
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

    def test_intake_form_different_field_no_fallback(self) -> None:
        """Citation with different field_or_chunk_id does not fallback to intake form bbox."""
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
        # No page_words → fuzzy search can't run → no fallback to wrong bbox
        result = _enrich_citations_with_bboxes(citations, extracted_data)

        assert result[0]["bbox"] is None

    def test_intake_per_field_bbox_from_extracted_values(self) -> None:
        """Per-field bboxes are computed from actual extracted text, not LLM quotes."""
        page_words = [
            {
                "page_index": 0,
                "words": [
                    {"text": "Penicillin", "x0": 50, "top": 300, "x1": 120, "bottom": 315},
                    {"text": "Hives", "x0": 200, "top": 300, "x1": 240, "bottom": 315},
                ],
                "width": 612,
                "height": 792,
            }
        ]
        citations = [
            {
                "cite_id": 4,
                "source_type": "patient_document",
                "source_id": "44",
                "field_or_chunk_id": "allergies",
                "quote_or_value": "Penicillin: Hives all over body (Wheal) [Moderate]",
            }
        ]
        extracted_data = {
            "allergies": [{"substance": "Penicillin", "reaction": "Hives", "severity": "Moderate"}],
            "source_citation": {
                "source_id": "44",
                "field_or_chunk_id": "intake_form",
                "bbox": {"page": 0, "x0": 10, "y0": 10, "x1": 600, "y1": 780,
                         "page_width": 612, "page_height": 792},
            },
        }
        result = _enrich_citations_with_bboxes(citations, extracted_data, page_words)

        # bbox should point to "Penicillin" (from extracted substance), not the whole form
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

    def test_adds_document_name_from_doc_refs(self) -> None:
        """Patient document citations get document_name from doc_refs."""
        citations = [
            {
                "cite_id": 1,
                "source_type": "patient_document",
                "source_id": "42",
                "field_or_chunk_id": "hemoglobin_a1c",
                "quote_or_value": "HbA1c 8.2%",
            }
        ]
        doc_refs = [{"id": 42, "name": "lab_report_2025.pdf", "date": "2025-01-15", "category": "Lab Report"}]
        result = _enrich_citations_with_bboxes(citations, None, doc_refs=doc_refs)

        assert result[0]["document_name"] == "lab_report_2025.pdf"

    def test_reclassifies_ehr_record_when_quote_found_in_page_words(self) -> None:
        """ehr_record citations are reclassified as patient_document when quote is in PDF."""
        citations = [
            {
                "cite_id": 1,
                "source_type": "ehr_record",
                "source_id": "OpenEMR",
                "field_or_chunk_id": "hemoglobin_a1c",
                "quote_or_value": "HbA1c 8.2",
            }
        ]
        # Simulate page_words that contain the quote text (page_index is the key used by _find_bbox_for_quote)
        page_words = [
            {
                "page_index": 0,
                "words": [
                    {"text": "HbA1c", "x0": 10, "top": 20, "x1": 60, "bottom": 35},
                    {"text": "8.2", "x0": 65, "top": 20, "x1": 90, "bottom": 35},
                ],
                "width": 612,
                "height": 792,
            }
        ]
        doc_refs = [{"id": 42, "name": "lab_report.pdf", "date": "2025-01-15", "category": "Lab Report"}]

        result = _enrich_citations_with_bboxes(citations, None, page_words=page_words, doc_refs=doc_refs)

        assert result[0]["source_type"] == "patient_document"
        assert result[0]["source_id"] == "42"
        assert result[0]["document_name"] == "lab_report.pdf"
        assert result[0]["bbox"] is not None

    def test_ehr_record_not_reclassified_without_page_words(self) -> None:
        """ehr_record citations stay unchanged when no page_words are available."""
        citations = [
            {
                "cite_id": 1,
                "source_type": "ehr_record",
                "source_id": "OpenEMR",
                "field_or_chunk_id": "demographics",
                "quote_or_value": "Margaret Chen",
            }
        ]
        doc_refs = [{"id": 42, "name": "lab_report.pdf", "date": "2025-01-15", "category": "Lab Report"}]

        result = _enrich_citations_with_bboxes(citations, None, doc_refs=doc_refs)

        assert result[0]["source_type"] == "ehr_record"
        assert result[0]["source_id"] == "OpenEMR"

    def test_reclassifies_ehr_record_with_partial_match_on_trend_data(self) -> None:
        """ehr_record trend citations are reclassified when a fragment matches the PDF."""
        citations = [
            {
                "cite_id": 5,
                "source_type": "ehr_record",
                "source_id": "OpenEMR",
                "field_or_chunk_id": "creatinine",
                "quote_or_value": (
                    "Creatinine: 1.9 mg/dL [HIGH]: (2025-10-30), "
                    "Creatinine: 2.1 mg/dL [HIGH]: (2026-01-30), "
                    "Creatinine: 2.3 mg/dL [HIGH]: (2026-04-16)"
                ),
            }
        ]
        # PDF contains the most recent creatinine value
        page_words = [
            {
                "page_index": 0,
                "words": [
                    {"text": "Creatinine:", "x0": 10, "top": 100, "x1": 80, "bottom": 115},
                    {"text": "2.3", "x0": 85, "top": 100, "x1": 110, "bottom": 115},
                    {"text": "mg/dL", "x0": 115, "top": 100, "x1": 155, "bottom": 115},
                ],
                "width": 612,
                "height": 792,
            }
        ]
        doc_refs = [{"id": 42, "name": "lab_report.pdf", "date": "2026-04-16", "category": "Lab Report"}]

        result = _enrich_citations_with_bboxes(citations, None, page_words=page_words, doc_refs=doc_refs)

        assert result[0]["source_type"] == "patient_document"
        assert result[0]["source_id"] == "42"
        assert result[0]["bbox"] is not None
        assert result[0]["document_name"] == "lab_report.pdf"

    def test_field_or_chunk_id_fallback_when_source_id_differs(self) -> None:
        """bbox_lookup matches by field_or_chunk_id alone when source_id doesn't match."""
        citations = [
            {
                "cite_id": 1,
                "source_type": "patient_document",
                "source_id": "42",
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
                        "source_id": "lab_pdf",
                        "field_or_chunk_id": "hemoglobin_a1c",
                        "bbox": {"page": 0, "x0": 10, "y0": 20, "x1": 100, "y1": 40,
                                 "page_width": 612, "page_height": 792},
                    },
                }
            ]
        }
        result = _enrich_citations_with_bboxes(citations, extracted_data)

        assert result[0]["bbox"] is not None
        assert result[0]["bbox"]["x0"] == 10

    def test_lab_result_suffix_and_placeholder_source_id_still_map_bbox(self) -> None:
        """LLM field IDs without '_result' map to extracted lab bboxes with placeholder source IDs."""
        citations = [
            {
                "cite_id": 4,
                "source_type": "patient_document",
                "source_id": "50",
                "field_or_chunk_id": "hemoglobin_a1c",
                "quote_or_value": "Hemoglobin A1c: 8.2%",
            },
            {
                "cite_id": 5,
                "source_type": "patient_document",
                "source_id": "50",
                "field_or_chunk_id": "fasting_glucose",
                "quote_or_value": "Fasting Glucose: 152 mg/dL",
            },
        ]
        extracted_data = {
            "results": [
                {
                    "test_name": "Hemoglobin A1c",
                    "value": "8.2",
                    "source_citation": {
                        "source_id": "<will be provided>",
                        "field_or_chunk_id": "hemoglobin_a1c_result",
                        "bbox": {"page": 0, "x0": 51.2, "y0": 1040.9, "x1": 972.8, "y1": 1121.0,
                                 "page_width": 1024, "page_height": 1456},
                    },
                },
                {
                    "test_name": "Fasting Glucose",
                    "value": "152",
                    "source_citation": {
                        "source_id": "<will be provided>",
                        "field_or_chunk_id": "fasting_glucose_result",
                        "bbox": {"page": 0, "x0": 51.2, "y0": 1129.1, "x1": 972.8, "y1": 1209.2,
                                 "page_width": 1024, "page_height": 1456},
                    },
                },
            ]
        }
        doc_refs = [{"id": 50, "name": "p03-reyes-hba1c.png", "date": "2026-04-18", "category": "Lab Report"}]

        result = _enrich_citations_with_bboxes(citations, extracted_data, doc_refs=doc_refs)

        assert result[0]["bbox"] is not None
        assert result[0]["bbox"]["x0"] == 51.2
        assert result[1]["bbox"] is not None
        assert result[1]["bbox"]["y0"] == 1129.1


class TestFuzzyFindBbox:
    """Tests for _fuzzy_find_bbox numeric value fallback."""

    @staticmethod
    def _make_page_words(words: list[dict]) -> list[dict]:
        return [
            {
                "page_index": 0,
                "words": words,
                "width": 612,
                "height": 792,
            }
        ]

    def test_numeric_fallback_finds_lab_value(self) -> None:
        """When full quote doesn't match, numeric value is found."""
        page_words = self._make_page_words([
            {"text": "Hemoglobin", "x0": 10, "top": 20, "x1": 80, "bottom": 35},
            {"text": "A1c", "x0": 85, "top": 20, "x1": 110, "bottom": 35},
            {"text": "8.2", "x0": 200, "top": 20, "x1": 230, "bottom": 35},
            {"text": "H", "x0": 240, "top": 20, "x1": 250, "bottom": 35},
        ])
        # "HbA1c" doesn't match "Hemoglobin A1c", but "8.2" matches
        result = _fuzzy_find_bbox("HbA1c 8.2%", page_words)

        assert result is not None
        assert result.x0 == 200  # bbox of "8.2"

    def test_numeric_fallback_skips_single_digit(self) -> None:
        """Single-digit numbers are too ambiguous to search for."""
        page_words = self._make_page_words([
            {"text": "Score", "x0": 10, "top": 20, "x1": 50, "bottom": 35},
            {"text": "5", "x0": 60, "top": 20, "x1": 70, "bottom": 35},
        ])
        result = _fuzzy_find_bbox("Rating: 5", page_words)

        assert result is None

    def test_numeric_fallback_skips_years(self) -> None:
        """4-digit years (1900-2099) are too common and cause false positives."""
        page_words = self._make_page_words([
            {"text": "Furosemide", "x0": 10, "top": 20, "x1": 80, "bottom": 35},
            {"text": "2025", "x0": 200, "top": 20, "x1": 230, "bottom": 35},
        ])
        # Quote about a wellness exam shouldn't match "2025" in the medications table
        result = _fuzzy_find_bbox("Annual wellness exam February 28, 2025", page_words)

        assert result is None

    def test_full_match_preferred_over_numeric(self) -> None:
        """Full quote match is returned, not the numeric fallback."""
        page_words = self._make_page_words([
            {"text": "HbA1c", "x0": 10, "top": 20, "x1": 60, "bottom": 35},
            {"text": "8.2", "x0": 65, "top": 20, "x1": 90, "bottom": 35},
        ])
        result = _fuzzy_find_bbox("HbA1c 8.2", page_words)

        assert result is not None
        assert result.x0 == 10  # bbox covers "HbA1c 8.2", starting at "HbA1c"

    def test_strip_brackets_and_colons_finds_match(self) -> None:
        """Stripping [Moderate], (Wheal), and colons reveals matching text."""
        page_words = self._make_page_words([
            {"text": "Penicillin", "x0": 10, "top": 100, "x1": 80, "bottom": 115},
            {"text": "Hives", "x0": 85, "top": 100, "x1": 120, "bottom": 115},
            {"text": "all", "x0": 125, "top": 100, "x1": 140, "bottom": 115},
            {"text": "over", "x0": 145, "top": 100, "x1": 170, "bottom": 115},
            {"text": "body", "x0": 175, "top": 100, "x1": 200, "bottom": 115},
        ])
        # LLM adds formatting that isn't in the PDF
        result = _fuzzy_find_bbox("Penicillin: Hives all over body (Wheal) [Moderate]", page_words)

        assert result is not None
        assert result.x0 == 10  # starts at "Penicillin"

    def test_word_sequence_fallback(self) -> None:
        """When cleaned text doesn't fully match, leading word sequences are tried."""
        page_words = self._make_page_words([
            {"text": "Shellfish", "x0": 10, "top": 100, "x1": 70, "bottom": 115},
            {"text": "Anaphylaxis", "x0": 75, "top": 100, "x1": 150, "bottom": 115},
        ])
        # LLM quote has extra info not in PDF
        result = _fuzzy_find_bbox("Shellfish: Anaphylaxis (Severe) [Critical]", page_words)

        assert result is not None
        assert result.x0 == 10
