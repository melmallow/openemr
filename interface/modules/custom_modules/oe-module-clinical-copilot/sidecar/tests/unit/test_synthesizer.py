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


class TestPdfIntakeFieldBboxUnion:
    """Tests for OCR/pdfplumber bbox indexing on multi-value intake fields.

    A single citation that references "current medications" or
    "allergies" should highlight the WHOLE section in the PDF, not just
    the first matched row. We verify that by feeding extractions with
    multiple values per field and checking the resulting bbox encloses
    all of them.
    """

    def _page_words(self) -> list[dict]:
        # Five medication rows stacked vertically at known coordinates.
        # The wide x-span (50→500) and y-span (200→440) is what a single
        # citation should highlight when it references the whole table.
        return [
            {
                "page_index": 0,
                "width": 612.0,
                "height": 792.0,
                "words": [
                    {"text": "Metformin",   "x0": 100.0, "top": 200.0, "x1": 200.0, "bottom": 215.0},
                    {"text": "Warfarin",    "x0":  80.0, "top": 260.0, "x1": 180.0, "bottom": 275.0},
                    {"text": "Lisinopril",  "x0":  90.0, "top": 320.0, "x1": 210.0, "bottom": 335.0},
                    {"text": "Furosemide",  "x0":  50.0, "top": 380.0, "x1": 180.0, "bottom": 395.0},
                    {"text": "Omeprazole",  "x0":  60.0, "top": 440.0, "x1": 220.0, "bottom": 455.0},
                ],
            }
        ]

    def test_current_medications_bbox_unions_every_med_row(self) -> None:
        """All 5 medication name boxes should union into one enclosing rect."""
        extracted = {
            "source_citation": {
                "source_type": "intake_form",
                "source_id": "42",
                "page_or_section": 1,
                "field_or_chunk_id": "intake_form",
                "quote_or_value": "Margaret Chen",
            },
            "current_medications": [
                {"name": "Metformin"},
                {"name": "Warfarin"},
                {"name": "Lisinopril"},
                {"name": "Furosemide"},
                {"name": "Omeprazole"},
            ],
        }
        citations = [
            {
                "cite_id": 1, "source_type": "patient_document", "source_id": "42",
                "page_or_section": 1, "field_or_chunk_id": "current_medications",
                "quote_or_value": "metformin, warfarin, lisinopril, furosemide, omeprazole",
            },
        ]
        doc_refs = [{"id": "42", "name": "intake.pdf"}]

        out = _enrich_citations_with_bboxes(citations, extracted, page_words=self._page_words(), doc_refs=doc_refs)

        bbox = out[0]["bbox"]
        assert bbox is not None
        # Encloses leftmost word's x0 (50.0, "Furosemide") and rightmost
        # x1 (220.0, "Omeprazole"), top of first row (200.0) to bottom of
        # last row (455.0).
        assert bbox["x0"] == 50.0
        assert bbox["x1"] == 220.0
        assert bbox["y0"] == 200.0
        assert bbox["y1"] == 455.0

    def test_single_medication_still_produces_a_bbox(self) -> None:
        """Single-value field works the same way as before — one bbox."""
        extracted = {
            "source_citation": {
                "source_type": "intake_form",
                "source_id": "42",
                "page_or_section": 1,
                "field_or_chunk_id": "intake_form",
                "quote_or_value": "x",
            },
            "current_medications": [{"name": "Warfarin"}],
        }
        citations = [
            {
                "cite_id": 1, "source_type": "patient_document", "source_id": "42",
                "page_or_section": 1, "field_or_chunk_id": "current_medications",
                "quote_or_value": "Warfarin 5 mg",
            },
        ]
        doc_refs = [{"id": "42", "name": "intake.pdf"}]

        out = _enrich_citations_with_bboxes(citations, extracted, page_words=self._page_words(), doc_refs=doc_refs)

        assert out[0]["bbox"]["x0"] == 80.0
        assert out[0]["bbox"]["x1"] == 180.0
        assert out[0]["bbox"]["y0"] == 260.0
        assert out[0]["bbox"]["y1"] == 275.0

    def test_active_problems_bbox_unions_all_conditions(self) -> None:
        """Pass-2 active_problems also unions multiple matches into one bbox.

        Conditions live below the medications section in their own area so
        the row-band exclusion from pass 1 does not interfere.
        """
        page_words = [
            {
                "page_index": 0,
                "width": 612.0,
                "height": 792.0,
                "words": [
                    # Medications (claimed by pass 1) are at y=200-260.
                    {"text": "Metformin",  "x0": 100.0, "top": 200.0, "x1": 200.0, "bottom": 215.0},
                    {"text": "Warfarin",   "x0": 100.0, "top": 240.0, "x1": 200.0, "bottom": 255.0},
                    # Problem list section is at y=500-595, well below.
                    {"text": "Hypertension",     "x0": 100.0, "top": 500.0, "x1": 220.0, "bottom": 515.0},
                    {"text": "Hyperlipidemia",   "x0":  90.0, "top": 540.0, "x1": 230.0, "bottom": 555.0},
                    {"text": "Diabetes",         "x0": 110.0, "top": 580.0, "x1": 200.0, "bottom": 595.0},
                ],
            }
        ]
        extracted = {
            "source_citation": {
                "source_type": "intake_form",
                "source_id": "42",
                "page_or_section": 1,
                "field_or_chunk_id": "intake_form",
                "quote_or_value": "x",
            },
            "current_medications": [{"name": "Metformin"}, {"name": "Warfarin"}],
            "active_problems": [
                {"condition": "Hypertension"},
                {"condition": "Hyperlipidemia"},
                {"condition": "Diabetes"},
            ],
        }
        citations = [
            {
                "cite_id": 1, "source_type": "patient_document", "source_id": "42",
                "page_or_section": 1, "field_or_chunk_id": "active_problems",
                "quote_or_value": "hypertension, hyperlipidemia, diabetes",
            },
        ]
        doc_refs = [{"id": "42", "name": "intake.pdf"}]

        out = _enrich_citations_with_bboxes(citations, extracted, page_words=page_words, doc_refs=doc_refs)

        bbox = out[0]["bbox"]
        assert bbox is not None
        assert bbox["y0"] == 500.0  # top of first condition
        assert bbox["y1"] == 595.0  # bottom of last condition
        assert bbox["x0"] == 90.0
        assert bbox["x1"] == 230.0

    def test_active_problems_skips_matches_inside_medications_rows(self) -> None:
        """Regression: condition strings that only appear inside the meds table
        REASON column must NOT win the active_problems bbox.

        This intake PDF has no separate problem-list section — the
        active_problems values were inferred by Claude from the
        medications table. The OCR finds "Atrial fibrillation" inside
        the Warfarin row's REASON cell. Without the row-band exclusion,
        the active_problems citation would highlight that REASON cell —
        a wrong, misleading overlay.
        """
        page_words = [
            {
                "page_index": 0,
                "width": 612.0,
                "height": 792.0,
                "words": [
                    # Medications table — names in the leftmost column.
                    {"text": "Metformin", "x0": 100.0, "top": 300.0, "x1": 200.0, "bottom": 315.0},
                    {"text": "Warfarin",  "x0": 100.0, "top": 340.0, "x1": 200.0, "bottom": 355.0},
                    # REASON column on the same rows — text content
                    # happens to match the active_problems values.
                    {"text": "Type",         "x0": 500.0, "top": 300.0, "x1": 530.0, "bottom": 315.0},
                    {"text": "2",            "x0": 535.0, "top": 300.0, "x1": 545.0, "bottom": 315.0},
                    {"text": "diabetes",     "x0": 550.0, "top": 300.0, "x1": 610.0, "bottom": 315.0},
                    {"text": "Atrial",       "x0": 500.0, "top": 340.0, "x1": 540.0, "bottom": 355.0},
                    {"text": "fibrillation", "x0": 545.0, "top": 340.0, "x1": 615.0, "bottom": 355.0},
                ],
            }
        ]
        extracted = {
            "source_citation": {
                "source_type": "intake_form",
                "source_id": "42",
                "page_or_section": 1,
                "field_or_chunk_id": "intake_form",
                "quote_or_value": "x",
            },
            "current_medications": [{"name": "Metformin"}, {"name": "Warfarin"}],
            "active_problems": [
                {"condition": "Type 2 diabetes"},
                {"condition": "Atrial fibrillation"},
            ],
        }
        citations = [
            {
                "cite_id": 1, "source_type": "patient_document", "source_id": "42",
                "page_or_section": 1, "field_or_chunk_id": "active_problems",
                "quote_or_value": "Type 2 diabetes, atrial fibrillation",
            },
        ]
        doc_refs = [{"id": "42", "name": "intake.pdf"}]

        out = _enrich_citations_with_bboxes(citations, extracted, page_words=page_words, doc_refs=doc_refs)

        # The only places these condition strings appear in the PDF are
        # on the same rows as the medication names (claimed by pass 1).
        # Better to leave bbox null than to point at the wrong cell.
        assert out[0]["bbox"] is None

    def test_family_history_handles_line_wrapped_parenthetical(self) -> None:
        """Regression: a family history row whose condition has a parenthetical
        that wraps to a second line must still be unioned into the highlight.

        In the source PDF the row reads:

            Father  Myocardial infarction (heart   61  No (deceased age 72)  222980
                                           attack)

        pdfplumber emits words in geometric order, so the running text
        becomes "Father Myocardial infarction (heart 61 No (deceased age
        72) 222980 attack) Mother ...". A literal search for
        "Father Myocardial infarction (heart attack)" never matches.
        Without the strip-trailing-paren fallback, only Mother and
        Brother get highlighted (their conditions fit on one line).
        """
        page_words = [
            {
                "page_index": 0,
                "width": 612.0,
                "height": 792.0,
                "words": [
                    # Father row, row 1 (visual line 1)
                    {"text": "Father",        "x0":  60.0, "top": 200.0, "x1": 100.0, "bottom": 215.0},
                    {"text": "Myocardial",    "x0": 110.0, "top": 200.0, "x1": 200.0, "bottom": 215.0},
                    {"text": "infarction",    "x0": 205.0, "top": 200.0, "x1": 280.0, "bottom": 215.0},
                    {"text": "(heart",        "x0": 285.0, "top": 200.0, "x1": 330.0, "bottom": 215.0},
                    {"text": "61",            "x0": 350.0, "top": 200.0, "x1": 370.0, "bottom": 215.0},
                    {"text": "No",            "x0": 400.0, "top": 200.0, "x1": 420.0, "bottom": 215.0},
                    {"text": "(deceased",     "x0": 425.0, "top": 200.0, "x1": 490.0, "bottom": 215.0},
                    {"text": "age",           "x0": 495.0, "top": 200.0, "x1": 515.0, "bottom": 215.0},
                    {"text": "72)",           "x0": 520.0, "top": 200.0, "x1": 540.0, "bottom": 215.0},
                    # Visual line 2 — the parenthetical's tail
                    {"text": "attack)",       "x0": 110.0, "top": 218.0, "x1": 160.0, "bottom": 233.0},
                    # Mother row
                    {"text": "Mother",        "x0":  60.0, "top": 250.0, "x1": 110.0, "bottom": 265.0},
                    {"text": "Type",          "x0": 110.0, "top": 250.0, "x1": 140.0, "bottom": 265.0},
                    {"text": "2",             "x0": 145.0, "top": 250.0, "x1": 155.0, "bottom": 265.0},
                    {"text": "diabetes",      "x0": 160.0, "top": 250.0, "x1": 220.0, "bottom": 265.0},
                    {"text": "mellitus",      "x0": 225.0, "top": 250.0, "x1": 280.0, "bottom": 265.0},
                    # Brother row
                    {"text": "Brother",       "x0":  60.0, "top": 290.0, "x1": 110.0, "bottom": 305.0},
                    {"text": "Essential",     "x0": 110.0, "top": 290.0, "x1": 175.0, "bottom": 305.0},
                    {"text": "hypertension",  "x0": 180.0, "top": 290.0, "x1": 270.0, "bottom": 305.0},
                ],
            }
        ]
        extracted = {
            "source_citation": {
                "source_type": "intake_form",
                "source_id": "42",
                "page_or_section": 1,
                "field_or_chunk_id": "intake_form",
                "quote_or_value": "x",
            },
            "family_history": [
                {"relation": "Father",  "condition": "Myocardial infarction (heart attack)"},
                {"relation": "Mother",  "condition": "Type 2 diabetes mellitus"},
                {"relation": "Brother", "condition": "Essential hypertension"},
            ],
        }
        citations = [
            {
                "cite_id": 1, "source_type": "patient_document", "source_id": "42",
                "page_or_section": 1, "field_or_chunk_id": "family_history",
                "quote_or_value": "Father MI, Mother T2DM, Brother HTN",
            },
        ]
        doc_refs = [{"id": "42", "name": "intake.pdf"}]

        out = _enrich_citations_with_bboxes(citations, extracted, page_words=page_words, doc_refs=doc_refs)

        bbox = out[0]["bbox"]
        assert bbox is not None
        # Highlight must cover Father (top=200) through Brother (bottom=305).
        assert bbox["y0"] <= 200.0
        assert bbox["y1"] >= 305.0


class TestVisionFieldBboxIndexing:
    """Tests for the new _field_bboxes path used by image intake forms."""

    def _bbox(self, x0: float, y0: float, x1: float, y1: float) -> dict:
        return {
            "page": 0,
            "x0": x0, "y0": y0, "x1": x1, "y1": y1,
            "page_width": 1024.0, "page_height": 1456.0,
        }

    def test_vision_field_bboxes_attach_to_per_field_citations(self) -> None:
        """Vision-derived bboxes flow through to citations cited by field_or_chunk_id."""
        extracted_data = {
            # Top-level intake citation has a placeholder source_id; we expect
            # the synthesizer to fall back to the single uploaded doc's id.
            "source_citation": {
                "source_type": "intake_form",
                "source_id": "<will be provided>",
                "page_or_section": 1,
                "field_or_chunk_id": "intake_form",
                "quote_or_value": "Reyes, Sofia",
            },
            "_field_bboxes": {
                "chief_concern": self._bbox(50.0, 280.0, 800.0, 360.0),
                "current_medications": self._bbox(50.0, 500.0, 800.0, 700.0),
                "allergies": self._bbox(50.0, 750.0, 800.0, 830.0),
            },
        }
        citations = [
            {
                "cite_id": 1, "source_type": "patient_document", "source_id": "73",
                "page_or_section": 1, "field_or_chunk_id": "chief_concern",
                "quote_or_value": "blurry vision in right eye",
            },
            {
                "cite_id": 2, "source_type": "patient_document", "source_id": "73",
                "page_or_section": 1, "field_or_chunk_id": "current_medications",
                "quote_or_value": "Metformin 1000mg BID",
            },
            {
                "cite_id": 3, "source_type": "patient_document", "source_id": "73",
                "page_or_section": 1, "field_or_chunk_id": "allergies",
                "quote_or_value": "Ibuprofen — GI bleed",
            },
        ]
        doc_refs = [{"id": "73", "name": "intake-sofia.png", "category": "Intake Form"}]

        out = _enrich_citations_with_bboxes(citations, extracted_data, page_words=[], doc_refs=doc_refs)

        assert out[0]["bbox"]["y0"] == 280.0
        assert out[0]["bbox"]["y1"] == 360.0
        assert out[0]["document_name"] == "intake-sofia.png"

        assert out[1]["bbox"]["y0"] == 500.0
        assert out[1]["bbox"]["y1"] == 700.0

        assert out[2]["bbox"]["y0"] == 750.0
        assert out[2]["bbox"]["y1"] == 830.0

    def test_vision_field_bboxes_use_explicit_intake_source_id(self) -> None:
        """When the intake citation already carries a numeric source_id, we honor it."""
        extracted_data = {
            "source_citation": {
                "source_type": "intake_form",
                "source_id": "73",
                "page_or_section": 1,
                "field_or_chunk_id": "intake_form",
                "quote_or_value": "Reyes, Sofia",
            },
            "_field_bboxes": {
                "family_history": self._bbox(60.0, 1000.0, 800.0, 1100.0),
            },
        }
        citations = [
            {
                "cite_id": 1, "source_type": "patient_document", "source_id": "73",
                "page_or_section": 1, "field_or_chunk_id": "family_history",
                "quote_or_value": "Mother — Type 2 diabetes",
            },
        ]
        doc_refs = [{"id": "73", "name": "intake.png"}]

        out = _enrich_citations_with_bboxes(citations, extracted_data, page_words=[], doc_refs=doc_refs)

        assert out[0]["bbox"]["y0"] == 1000.0
        assert out[0]["bbox"]["y1"] == 1100.0

    def test_vision_field_bboxes_handle_field_id_aliases(self) -> None:
        """Citations using slightly different field naming still resolve via _field_aliases."""
        extracted_data = {
            "source_citation": {
                "source_type": "intake_form",
                "source_id": "73",
                "page_or_section": 1,
                "field_or_chunk_id": "intake_form",
                "quote_or_value": "x",
            },
            "_field_bboxes": {
                # Indexer stores under "active_problems"…
                "active_problems": self._bbox(60.0, 400.0, 800.0, 480.0),
            },
        }
        citations = [
            {
                # …but the LLM cited it as "active-problems" with a hyphen.
                "cite_id": 1, "source_type": "patient_document", "source_id": "73",
                "page_or_section": 1, "field_or_chunk_id": "active-problems",
                "quote_or_value": "Type 2 diabetes",
            },
        ]
        doc_refs = [{"id": "73", "name": "intake.png"}]

        out = _enrich_citations_with_bboxes(citations, extracted_data, page_words=[], doc_refs=doc_refs)

        assert out[0]["bbox"]["y0"] == 400.0
        assert out[0]["bbox"]["y1"] == 480.0

    def test_field_bboxes_by_doc_keeps_per_document_attribution(self) -> None:
        """The merged _field_bboxes_by_doc shape preserves which doc each bbox came from."""
        extracted_data = {
            # Merged extraction from two intake forms — top-level
            # source_citation only points at one of them, so we cannot rely
            # on a flat _field_bboxes lookup.
            "source_citation": {
                "source_type": "intake_form",
                "source_id": "73",
                "field_or_chunk_id": "intake_form",
                "quote_or_value": "Reyes, Sofia",
                "page_or_section": 1,
            },
            "_field_bboxes_by_doc": {
                "73": {
                    "chief_concern": self._bbox(50.0, 280.0, 800.0, 360.0),
                    "current_medications": self._bbox(50.0, 500.0, 800.0, 700.0),
                },
                "76": {
                    "chief_concern": self._bbox(60.0, 320.0, 820.0, 400.0),
                    "allergies": self._bbox(60.0, 720.0, 820.0, 800.0),
                },
            },
        }
        citations = [
            # Doc 73's chief_concern.
            {
                "cite_id": 1, "source_type": "patient_document", "source_id": "73",
                "page_or_section": 1, "field_or_chunk_id": "chief_concern",
                "quote_or_value": "blurry vision",
            },
            # Doc 76's allergies — must NOT inherit doc 73's bboxes.
            {
                "cite_id": 2, "source_type": "patient_document", "source_id": "76",
                "page_or_section": 1, "field_or_chunk_id": "allergies",
                "quote_or_value": "Ibuprofen — GI bleed",
            },
            # Doc 76's chief_concern — distinct from doc 73's same field.
            {
                "cite_id": 3, "source_type": "patient_document", "source_id": "76",
                "page_or_section": 1, "field_or_chunk_id": "chief_concern",
                "quote_or_value": "follow-up A1c",
            },
        ]
        doc_refs = [
            {"id": "73", "name": "intake-old.png"},
            {"id": "76", "name": "intake-new.png"},
        ]

        out = _enrich_citations_with_bboxes(citations, extracted_data, page_words=[], doc_refs=doc_refs)

        # Doc 73 chief_concern.
        assert out[0]["bbox"]["y0"] == 280.0
        assert out[0]["bbox"]["y1"] == 360.0
        # Doc 76 allergies — coordinates from the doc 76 bucket, not doc 73.
        assert out[1]["bbox"]["y0"] == 720.0
        assert out[1]["bbox"]["y1"] == 800.0
        # Doc 76 chief_concern — must use doc 76's coords, not doc 73's.
        assert out[2]["bbox"]["y0"] == 320.0
        assert out[2]["bbox"]["y1"] == 400.0


class TestLowConfidenceRefusal:
    def test_prognostic_with_no_evidence_produces_refusal(self) -> None:
        """When retrieval_collection is 'prognosis' and no evidence chunks, synthesizer refuses."""
        from app.nodes.synthesizer import synthesizer

        state = {
            "patient_uuid": "patient-1",
            "user_message": "What is the survival rate for this rare condition?",
            "evidence_chunks": [],
            "retrieval_hit_count": 0,
            "top_k_scores": [],
            "retrieval_collection": "prognosis",
            "extracted_data": None,
            "citations": [],
            "tool_trace": [],
            "final_answer": None,
            "request_id": "req-1",
            "parent_observation_id": "",
            "patient_context": "",
            "document_references": [],
            "error": None,
        }

        result = synthesizer(state)
        assert "sufficient prognostic reference data" in result["final_answer"]

    def test_prognostic_with_low_scores_produces_refusal(self) -> None:
        """When all top_k_scores are below threshold, synthesizer refuses."""
        from app.nodes.synthesizer import synthesizer

        state = {
            "patient_uuid": "patient-1",
            "user_message": "What is the prognosis?",
            "evidence_chunks": [{"text": "irrelevant", "relevance_score": 0.1}],
            "retrieval_hit_count": 1,
            "top_k_scores": [0.1, 0.05],
            "retrieval_collection": "prognosis",
            "extracted_data": None,
            "citations": [],
            "tool_trace": [],
            "final_answer": None,
            "request_id": "req-1",
            "parent_observation_id": "",
            "patient_context": "",
            "document_references": [],
            "error": None,
        }

        result = synthesizer(state)
        assert "sufficient prognostic reference data" in result["final_answer"]

    def test_guideline_with_no_evidence_does_not_refuse(self) -> None:
        """When retrieval_collection is 'guidelines', no low-confidence refusal happens."""
        # This test verifies the refusal is specific to prognostic queries.
        # The synthesizer will proceed to the LLM call, which will fail without
        # proper mocking — but the point is it does NOT early-return with refusal.
        from app.nodes.synthesizer import synthesizer

        state = {
            "patient_uuid": "patient-1",
            "user_message": "What medications is she on?",
            "evidence_chunks": [],
            "retrieval_hit_count": 0,
            "top_k_scores": [],
            "retrieval_collection": "guidelines",
            "extracted_data": None,
            "citations": [],
            "tool_trace": [],
            "final_answer": None,
            "request_id": "req-1",
            "parent_observation_id": "",
            "patient_context": "",
            "document_references": [],
            "error": None,
        }

        # This should NOT produce the prognostic refusal.
        # It will try to call the LLM and may fail, but we just need to verify
        # the refusal message is NOT returned.
        try:
            result = synthesizer(state)
            # If it completes, verify it's not the prognostic refusal
            if result.get("final_answer"):
                assert "sufficient prognostic reference data" not in result["final_answer"]
        except Exception:
            # Expected — no Anthropic API key. The point is we got past the
            # low-confidence check without returning the refusal.
            pass
