"""Tests for PdfExtractor module."""

import json
from datetime import date
from unittest.mock import MagicMock, patch

import pytest

from app.extraction.document_extractor import (
    DocumentExtractor as PdfExtractor,
    _find_bbox_for_quote,
    _offset_bbox_map_to_page,
    _estimate_table_row_bbox,
    _sanitize_lab_response_payload,
    _sanitize_vision_bbox_map_for_results,
)
from app.extraction.schemas import IntakeForm, LabReport


class TestExtractText:
    """Tests for _extract_text method."""

    def setup_method(self) -> None:
        self.extractor = PdfExtractor(anthropic_api_key="test-key")

    @patch("app.extraction.document_extractor.pdfplumber")
    def test_extract_text_with_pdfplumber(self, mock_pdfplumber: MagicMock) -> None:
        """pdfplumber returns sufficient text, no vision fallback needed."""
        mock_page = MagicMock()
        mock_page.extract_text.return_value = "Hemoglobin 14.2 g/dL Reference Range 12.0-17.5 collected 2026-01-15"

        mock_pdf = MagicMock()
        mock_pdf.pages = [mock_page]
        mock_pdf.__enter__ = MagicMock(return_value=mock_pdf)
        mock_pdf.__exit__ = MagicMock(return_value=False)

        mock_pdfplumber.open.return_value = mock_pdf

        result = self.extractor._extract_text_from_pdf(b"fake-pdf-bytes")
        assert "Hemoglobin" in result
        assert len(result) >= 50

    @patch("app.extraction.document_extractor.pdfplumber")
    def test_falls_back_to_vision_when_text_sparse(self, mock_pdfplumber: MagicMock) -> None:
        """Falls back to Claude Vision when pdfplumber extracts < 50 chars."""
        mock_page = MagicMock()
        mock_page.extract_text.return_value = "short"

        mock_pdf = MagicMock()
        mock_pdf.pages = [mock_page]
        mock_pdf.__enter__ = MagicMock(return_value=mock_pdf)
        mock_pdf.__exit__ = MagicMock(return_value=False)

        mock_pdfplumber.open.return_value = mock_pdf

        with patch.object(self.extractor, "_extract_with_vision_pdf", return_value="Vision extracted text with lots of content here") as mock_vision:
            result = self.extractor._extract_text_from_pdf(b"fake-pdf-bytes")
            mock_vision.assert_called_once_with(b"fake-pdf-bytes")
            assert result == "Vision extracted text with lots of content here"


class TestExtractLab:
    """Tests for extract_lab method."""

    def setup_method(self) -> None:
        self.extractor = PdfExtractor(anthropic_api_key="test-key")

    def test_extract_lab_parses_valid_response(self) -> None:
        """extract_lab returns LabReport when Claude returns valid JSON."""
        claude_response = {
            "results": [
                {
                    "test_name": "Hemoglobin",
                    "value": "14.2",
                    "unit": "g/dL",
                    "reference_range": "12.0-17.5",
                    "collection_date": "2026-01-15",
                    "abnormal_flag": False,
                    "source_citation": {
                        "source_type": "lab_pdf",
                        "source_id": "doc-123",
                        "page_or_section": 1,
                        "field_or_chunk_id": "hemoglobin",
                        "quote_or_value": "Hemoglobin 14.2 g/dL",
                    },
                }
            ]
        }

        with (
            patch("app.extraction.document_extractor._extract_page_words", return_value=[]),
            patch.object(self.extractor, "_extract_text_from_pdf", return_value="Hemoglobin 14.2 g/dL ref 12.0-17.5 collected 2026-01-15"),
            patch.object(self.extractor, "_call_claude", return_value=claude_response),
        ):
            report = self.extractor.extract_lab(b"fake-pdf", "doc-123")

        assert report is not None
        assert isinstance(report, LabReport)
        assert len(report.results) == 1
        assert report.results[0].test_name == "Hemoglobin"
        assert report.results[0].collection_date == "2026-01-15"
        assert report.source_document_id == "doc-123"

    def test_extract_lab_returns_empty_on_invalid_response(self) -> None:
        """extract_lab returns an empty LabReport when Claude returns no results."""
        with (
            patch("app.extraction.document_extractor._extract_page_words", return_value=[]),
            patch.object(self.extractor, "_extract_text_from_pdf", return_value="Some extracted text here that is long enough"),
            patch.object(self.extractor, "_call_claude", return_value={"invalid": "structure"}),
        ):
            report = self.extractor.extract_lab(b"fake-pdf", "doc-123")

        assert report is not None
        assert report.results == []

    def test_extract_lab_returns_none_on_exception(self) -> None:
        """extract_lab returns None when _call_claude raises an exception."""
        with (
            patch("app.extraction.document_extractor._extract_page_words", return_value=[]),
            patch.object(self.extractor, "_extract_text_from_pdf", return_value="Some extracted text here that is long enough"),
            patch.object(self.extractor, "_call_claude", side_effect=Exception("API error")),
        ):
            report = self.extractor.extract_lab(b"fake-pdf", "doc-123")

        assert report is None

    def test_extract_lab_normalizes_null_source_id_in_citation(self) -> None:
        """Null source_id from LLM is replaced with current document_id."""
        claude_response = {
            "results": [
                {
                    "test_name": "Hemoglobin A1c",
                    "value": "8.2",
                    "unit": "%",
                    "reference_range": "<5.7 normal",
                    "collection_date": "2026-04-18",
                    "abnormal_flag": True,
                    "source_citation": {
                        "source_type": "lab_pdf",
                        "source_id": None,
                        "page_or_section": 1,
                        "field_or_chunk_id": "hba1c_result",
                        "quote_or_value": "Hemoglobin A1c 8.2 %",
                    },
                }
            ]
        }
        with (
            patch("app.extraction.document_extractor._extract_page_words", return_value=[]),
            patch.object(self.extractor, "_extract_text_from_pdf", return_value="Hemoglobin A1c 8.2%"),
            patch.object(self.extractor, "_call_claude", return_value=claude_response),
        ):
            report = self.extractor.extract_lab(b"fake-pdf", "doc-123")

        assert report is not None
        assert report.results[0].source_citation is not None
        assert report.results[0].source_citation.source_id == "doc-123"

    def test_extract_lab_image_uses_test_name_fallback_for_bbox(self) -> None:
        """When row quote fails on OCR noise, fallback candidates still produce bbox."""
        claude_response = {
            "results": [
                {
                    "test_name": "Hemoglobin A1c",
                    "value": "8.2",
                    "unit": "%",
                    "reference_range": "<5.7 normal",
                    "collection_date": "2026-04-18",
                    "abnormal_flag": True,
                    "source_citation": {
                        "source_type": "lab_pdf",
                        "source_id": "doc-123",
                        "page_or_section": 1,
                        "field_or_chunk_id": "hba1c",
                        "quote_or_value": "8.2       H         <5.7 normal    %",
                    },
                }
            ]
        }
        page_words = [{
            "page_index": 0,
            "width": 1200.0,
            "height": 1800.0,
            "words": [
                {"text": "Hemoglobin", "x0": 100.0, "top": 500.0, "x1": 220.0, "bottom": 530.0},
                {"text": "A1c", "x0": 225.0, "top": 500.0, "x1": 270.0, "bottom": 530.0},
                {"text": "8.2", "x0": 420.0, "top": 500.0, "x1": 460.0, "bottom": 530.0},
            ],
        }]

        with (
            patch("app.extraction.document_extractor._extract_page_words_from_image", return_value=page_words),
            patch.object(self.extractor, "_extract_text_from_image", return_value="Hemoglobin A1c 8.2"),
            patch("app.extraction.document_extractor._extract_image_dimensions", return_value=(1200.0, 1800.0)),
            patch.object(self.extractor, "_extract_lab_bboxes_from_image_with_vision", return_value={}),
            patch.object(self.extractor, "_extract_single_lab_bbox_from_image_with_vision", return_value=None),
            patch.object(self.extractor, "_call_claude", return_value=claude_response),
        ):
            report = self.extractor.extract_lab(
                b"fake-image",
                "doc-123",
                media_type="image/png",
            )

        assert report is not None
        bbox = report.results[0].source_citation.bbox
        assert bbox is not None
        assert bbox.page == 0
        assert bbox.x0 == 100.0
        assert bbox.x1 == 460.0

    def test_extract_lab_image_uses_text_line_heuristic_when_no_ocr_words(self) -> None:
        """When OCR word boxes are unavailable, image-text line fallback still creates bbox."""
        claude_response = {
            "results": [
                {
                    "test_name": "Hemoglobin A1c",
                    "value": "8.2",
                    "unit": "%",
                    "reference_range": "<5.7 normal",
                    "collection_date": "2026-04-18",
                    "abnormal_flag": True,
                    "source_citation": {
                        "source_type": "lab_pdf",
                        "source_id": "doc-123",
                        "page_or_section": 1,
                        "field_or_chunk_id": "hba1c",
                        "quote_or_value": "8.2       H         <5.7 normal    %",
                    },
                },
                {
                    "test_name": "Fasting Glucose",
                    "value": "152",
                    "unit": "mg/dL",
                    "reference_range": "70-99 fasting",
                    "collection_date": "2026-04-18",
                    "abnormal_flag": True,
                    "source_citation": {
                        "source_type": "lab_pdf",
                        "source_id": "doc-123",
                        "page_or_section": 1,
                        "field_or_chunk_id": "glucose",
                        "quote_or_value": "152       H         70-99 fasting    mg/dL",
                    },
                },
            ]
        }
        extracted_text = (
            "LAB RESULTS\n"
            "Hemoglobin A1c 8.2 H <5.7 normal %\n"
            "Fasting Glucose 152 H 70-99 fasting mg/dL\n"
        )

        with (
            patch("app.extraction.document_extractor._extract_page_words_from_image", return_value=[]),
            patch.object(self.extractor, "_extract_text_from_image", return_value=extracted_text),
            patch("app.extraction.document_extractor._extract_image_dimensions", return_value=(1000.0, 1600.0)),
            patch.object(self.extractor, "_extract_lab_bboxes_from_image_with_vision", return_value={}),
            patch.object(self.extractor, "_extract_single_lab_bbox_from_image_with_vision", return_value=None),
            patch.object(self.extractor, "_call_claude", return_value=claude_response),
        ):
            report = self.extractor.extract_lab(
                b"fake-image",
                "doc-123",
                media_type="image/png",
            )

        assert report is not None
        first_bbox = report.results[0].source_citation.bbox
        second_bbox = report.results[1].source_citation.bbox
        assert first_bbox is not None
        assert second_bbox is not None
        assert first_bbox.page == 0
        assert second_bbox.page == 0
        assert first_bbox.page_width == 1000.0
        assert first_bbox.page_height == 1600.0
        assert first_bbox.y0 < second_bbox.y0

    def test_extract_lab_image_uses_vision_bbox_before_heuristic(self) -> None:
        """Vision-provided image bbox should be used when OCR words are unavailable."""
        claude_response = {
            "results": [
                {
                    "test_name": "Hemoglobin A1c",
                    "value": "8.2",
                    "unit": "%",
                    "reference_range": "<5.7 normal",
                    "collection_date": "2026-04-18",
                    "abnormal_flag": True,
                    "source_citation": {
                        "source_type": "lab_pdf",
                        "source_id": "doc-123",
                        "page_or_section": 1,
                        "field_or_chunk_id": "hba1c_result",
                        "quote_or_value": "Hemoglobin A1c 8.2 %",
                    },
                }
            ]
        }
        vision_map = {
            "hba1c_result": {
                "page": 0,
                "x0": 300.0,
                "y0": 640.0,
                "x1": 720.0,
                "y1": 700.0,
                "page_width": 1000.0,
                "page_height": 1600.0,
            }
        }
        with (
            patch("app.extraction.document_extractor._extract_page_words_from_image", return_value=[]),
            patch.object(self.extractor, "_extract_text_from_image", return_value="Hemoglobin A1c 8.2"),
            patch("app.extraction.document_extractor._extract_image_dimensions", return_value=(1000.0, 1600.0)),
            patch.object(self.extractor, "_extract_lab_table_bbox_from_image_with_vision", return_value=None),
            patch.object(self.extractor, "_extract_lab_bboxes_from_image_with_vision", return_value=vision_map),
            patch.object(self.extractor, "_extract_single_lab_bbox_from_image_with_vision", return_value=None),
            patch.object(self.extractor, "_call_claude", return_value=claude_response),
        ):
            report = self.extractor.extract_lab(
                b"fake-image",
                "doc-123",
                media_type="image/png",
            )

        assert report is not None
        bbox = report.results[0].source_citation.bbox
        assert bbox is not None
        assert bbox.x0 == 300.0
        assert bbox.y0 == 640.0
        assert bbox.x1 == 720.0
        assert bbox.y1 == 700.0

    def test_extract_lab_image_offsets_bboxes_from_table_crop(self) -> None:
        """When table ROI is found, cropped-image bboxes are remapped to full image coords."""
        claude_response = {
            "results": [
                {
                    "test_name": "Fasting Glucose",
                    "value": "152",
                    "unit": "mg/dL",
                    "reference_range": "70-99 fasting",
                    "collection_date": "2026-04-18",
                    "abnormal_flag": True,
                    "source_citation": {
                        "source_type": "lab_pdf",
                        "source_id": "doc-123",
                        "page_or_section": 1,
                        "field_or_chunk_id": "glucose_result",
                        "quote_or_value": "Fasting Glucose 152 mg/dL",
                    },
                }
            ]
        }
        local_box_map = {
            "glucose_result": {
                "page": 0,
                "x0": 40.0,
                "y0": 90.0,
                "x1": 360.0,
                "y1": 130.0,
                "page_width": 800.0,
                "page_height": 600.0,
            }
        }
        with (
            patch("app.extraction.document_extractor._extract_page_words_from_image", return_value=[]),
            patch.object(self.extractor, "_extract_text_from_image", return_value="Fasting Glucose 152 mg/dL"),
            patch("app.extraction.document_extractor._extract_image_dimensions", return_value=(1000.0, 1600.0)),
            patch.object(self.extractor, "_extract_lab_table_bbox_from_image_with_vision",
                         return_value={"x0": 120.0, "y0": 500.0, "x1": 920.0, "y1": 1100.0}),
            patch.object(self.extractor, "_crop_image_to_bbox", return_value=(b"fake-crop", 800.0, 600.0)),
            patch.object(self.extractor, "_extract_lab_bboxes_from_image_with_vision", return_value=local_box_map),
            patch.object(self.extractor, "_extract_single_lab_bbox_from_image_with_vision", return_value=None),
            patch.object(self.extractor, "_call_claude", return_value=claude_response),
        ):
            report = self.extractor.extract_lab(
                b"fake-image",
                "doc-123",
                media_type="image/png",
            )

        assert report is not None
        bbox = report.results[0].source_citation.bbox
        assert bbox is not None
        assert bbox.x0 == 160.0
        assert bbox.y0 == 590.0
        assert bbox.x1 == 480.0
        assert bbox.y1 == 630.0
        assert bbox.page_width == 1000.0
        assert bbox.page_height == 1600.0

    def test_extract_lab_image_single_row_vision_overrides_batch_map(self) -> None:
        """Per-row vision localization should override ambiguous batch-map rows."""
        claude_response = {
            "results": [
                {
                    "test_name": "Hemoglobin A1c",
                    "value": "8.2",
                    "unit": "%",
                    "reference_range": "<5.7 normal",
                    "collection_date": "2026-04-18",
                    "abnormal_flag": True,
                    "source_citation": {
                        "source_type": "lab_pdf",
                        "source_id": "doc-123",
                        "page_or_section": 1,
                        "field_or_chunk_id": "hba1c_result",
                        "quote_or_value": "Hemoglobin A1c 8.2 %",
                    },
                },
                {
                    "test_name": "Fasting Glucose",
                    "value": "152",
                    "unit": "mg/dL",
                    "reference_range": "70-99 fasting",
                    "collection_date": "2026-04-18",
                    "abnormal_flag": True,
                    "source_citation": {
                        "source_type": "lab_pdf",
                        "source_id": "doc-123",
                        "page_or_section": 1,
                        "field_or_chunk_id": "glucose_result",
                        "quote_or_value": "Fasting Glucose 152 mg/dL",
                    },
                },
            ]
        }
        batch_map = {
            "hba1c_result": {"page": 0, "x0": 120.0, "y0": 400.0, "x1": 780.0, "y1": 440.0, "page_width": 1000.0, "page_height": 1600.0},
            "glucose_result": {"page": 0, "x0": 120.0, "y0": 400.0, "x1": 780.0, "y1": 440.0, "page_width": 1000.0, "page_height": 1600.0},
        }
        single_rows = [
            {"page": 0, "x0": 120.0, "y0": 400.0, "x1": 780.0, "y1": 440.0, "page_width": 1000.0, "page_height": 1600.0},
            {"page": 0, "x0": 120.0, "y0": 455.0, "x1": 780.0, "y1": 495.0, "page_width": 1000.0, "page_height": 1600.0},
        ]
        with (
            patch("app.extraction.document_extractor._extract_page_words_from_image", return_value=[]),
            patch.object(self.extractor, "_extract_text_from_image", return_value="Hemoglobin A1c 8.2\nFasting Glucose 152"),
            patch("app.extraction.document_extractor._extract_image_dimensions", return_value=(1000.0, 1600.0)),
            patch.object(self.extractor, "_extract_lab_table_bbox_from_image_with_vision", return_value=None),
            patch.object(self.extractor, "_extract_lab_bboxes_from_image_with_vision", return_value=batch_map),
            patch.object(self.extractor, "_extract_single_lab_bbox_from_image_with_vision", side_effect=single_rows),
            patch.object(self.extractor, "_call_claude", return_value=claude_response),
        ):
            report = self.extractor.extract_lab(b"fake-image", "doc-123", media_type="image/png")

        assert report is not None
        assert report.results[0].source_citation.bbox.y0 == 400.0
        assert report.results[1].source_citation.bbox.y0 == 455.0

    def test_extract_lab_image_skips_per_row_vision_for_large_result_sets(self) -> None:
        """Avoid expensive per-row Vision calls when image lab has many rows."""
        claude_response = {
            "results": [
                {
                    "test_name": "Hemoglobin A1c",
                    "value": "8.2",
                    "unit": "%",
                    "reference_range": "<5.7 normal",
                    "collection_date": "2026-04-18",
                    "abnormal_flag": True,
                    "source_citation": {
                        "source_type": "lab_pdf",
                        "source_id": "doc-123",
                        "page_or_section": 1,
                        "field_or_chunk_id": "hba1c_result",
                        "quote_or_value": "Hemoglobin A1c 8.2 %",
                    },
                },
                {
                    "test_name": "Fasting Glucose",
                    "value": "152",
                    "unit": "mg/dL",
                    "reference_range": "70-99 fasting",
                    "collection_date": "2026-04-18",
                    "abnormal_flag": True,
                    "source_citation": {
                        "source_type": "lab_pdf",
                        "source_id": "doc-123",
                        "page_or_section": 1,
                        "field_or_chunk_id": "glucose_result",
                        "quote_or_value": "Fasting Glucose 152 mg/dL",
                    },
                },
                {
                    "test_name": "eGFR",
                    "value": "77",
                    "unit": "mL/min/1.73m2",
                    "reference_range": ">=60",
                    "collection_date": "2026-04-18",
                    "abnormal_flag": False,
                    "source_citation": {
                        "source_type": "lab_pdf",
                        "source_id": "doc-123",
                        "page_or_section": 1,
                        "field_or_chunk_id": "egfr_result",
                        "quote_or_value": "eGFR 77 mL/min/1.73m2",
                    },
                },
            ]
        }
        batch_map = {
            "hba1c_result": {"page": 0, "x0": 120.0, "y0": 400.0, "x1": 780.0, "y1": 440.0, "page_width": 1000.0, "page_height": 1600.0},
            "glucose_result": {"page": 0, "x0": 120.0, "y0": 455.0, "x1": 780.0, "y1": 495.0, "page_width": 1000.0, "page_height": 1600.0},
            "egfr_result": {"page": 0, "x0": 120.0, "y0": 510.0, "x1": 780.0, "y1": 550.0, "page_width": 1000.0, "page_height": 1600.0},
        }
        with (
            patch("app.extraction.document_extractor._extract_page_words_from_image", return_value=[]),
            patch.object(self.extractor, "_extract_text_from_image", return_value="Hemoglobin A1c 8.2\nFasting Glucose 152\neGFR 77"),
            patch("app.extraction.document_extractor._extract_image_dimensions", return_value=(1000.0, 1600.0)),
            patch.object(self.extractor, "_extract_lab_table_bbox_from_image_with_vision", return_value=None),
            patch.object(self.extractor, "_extract_lab_bboxes_from_image_with_vision", return_value=batch_map),
            patch.object(self.extractor, "_extract_single_lab_bbox_from_image_with_vision", return_value=None) as mock_single,
            patch.object(self.extractor, "_call_claude", return_value=claude_response),
        ):
            report = self.extractor.extract_lab(b"fake-image", "doc-123", media_type="image/png")

        assert report is not None
        mock_single.assert_not_called()
        assert report.results[0].source_citation.bbox.y0 == 400.0
        assert report.results[1].source_citation.bbox.y0 == 455.0
        assert report.results[2].source_citation.bbox.y0 == 510.0


def test_find_bbox_for_quote_normalizes_unicode_symbols() -> None:
    """Quote matching handles OCR text with dash/superscript variants."""
    page_words = [{
        "page_index": 0,
        "width": 1200.0,
        "height": 1800.0,
        "words": [
            {"text": ">=60", "x0": 100.0, "top": 600.0, "x1": 160.0, "bottom": 630.0},
            {"text": "(KDIGO)", "x0": 165.0, "top": 600.0, "x1": 260.0, "bottom": 630.0},
            {"text": "mL/min/1.73m2", "x0": 265.0, "top": 600.0, "x1": 420.0, "bottom": 630.0},
        ],
    }]

    bbox = _find_bbox_for_quote("≥60 (KDIGO) mL/min/1.73m²", page_words)

    assert bbox is not None
    assert bbox.page == 0
    assert bbox.x0 == 100.0
    assert bbox.x1 == 420.0


def test_offset_bbox_map_to_page() -> None:
    """Crop-space bbox maps offset cleanly to full-page coordinates."""
    local = {
        "hba1c_result": {
            "page": 0,
            "x0": 10.0,
            "y0": 20.0,
            "x1": 110.0,
            "y1": 70.0,
            "page_width": 300.0,
            "page_height": 200.0,
        }
    }
    out = _offset_bbox_map_to_page(local, offset_x=100.0, offset_y=500.0, page_width=1024.0, page_height=1456.0)
    assert out["hba1c_result"]["x0"] == 110.0
    assert out["hba1c_result"]["y0"] == 520.0
    assert out["hba1c_result"]["x1"] == 210.0
    assert out["hba1c_result"]["y1"] == 570.0
    assert out["hba1c_result"]["page_width"] == 1024.0


def test_sanitize_vision_bbox_map_rejects_duplicate_rows() -> None:
    """Vision maps that place multiple fields on one row are rejected."""
    results = [
        {"source_citation": {"field_or_chunk_id": "hba1c_result"}},
        {"source_citation": {"field_or_chunk_id": "glucose_result"}},
        {"source_citation": {"field_or_chunk_id": "egfr_result"}},
    ]
    one_row = {
        "page": 0, "x0": 100.0, "y0": 420.0, "x1": 780.0, "y1": 460.0,
        "page_width": 1024.0, "page_height": 1456.0,
    }
    vision_map = {
        "hba1c_result": dict(one_row),
        "glucose_result": dict(one_row),
        "egfr_result": dict(one_row),
    }
    out = _sanitize_vision_bbox_map_for_results(vision_map, results)
    assert out == {}


def test_sanitize_vision_bbox_map_rejects_out_of_order_rows() -> None:
    """Vision maps with non-monotonic row order are rejected for safety."""
    results = [
        {"source_citation": {"field_or_chunk_id": "hba1c_result"}},
        {"source_citation": {"field_or_chunk_id": "glucose_result"}},
        {"source_citation": {"field_or_chunk_id": "egfr_result"}},
    ]
    vision_map = {
        "hba1c_result": {
            "page": 0, "x0": 100.0, "y0": 420.0, "x1": 780.0, "y1": 460.0,
            "page_width": 1024.0, "page_height": 1456.0,
        },
        # Regressed behavior: later result row mapped above first row.
        "glucose_result": {
            "page": 0, "x0": 100.0, "y0": 350.0, "x1": 780.0, "y1": 390.0,
            "page_width": 1024.0, "page_height": 1456.0,
        },
        "egfr_result": {
            "page": 0, "x0": 100.0, "y0": 510.0, "x1": 780.0, "y1": 550.0,
            "page_width": 1024.0, "page_height": 1456.0,
        },
    }

    out = _sanitize_vision_bbox_map_for_results(vision_map, results)

    assert out == {}


def test_estimate_table_row_bbox_separates_rows_by_index() -> None:
    """Table-row fallback creates distinct y-bands for each lab row."""
    table_bbox = {"x0": 140.0, "y0": 380.0, "x1": 860.0, "y1": 980.0}
    first = _estimate_table_row_bbox(table_bbox, row_index=0, row_count=3, page_width=1024.0, page_height=1456.0)
    second = _estimate_table_row_bbox(table_bbox, row_index=1, row_count=3, page_width=1024.0, page_height=1456.0)
    third = _estimate_table_row_bbox(table_bbox, row_index=2, row_count=3, page_width=1024.0, page_height=1456.0)

    assert first is not None and second is not None and third is not None
    assert first["y0"] < second["y0"] < third["y0"]
    assert first["x0"] == second["x0"] == third["x0"]
    assert first["x1"] == second["x1"] == third["x1"]


def test_sanitize_lab_response_payload_sets_required_citation_fields() -> None:
    """Payload sanitizer backfills required citation fields for parser compatibility."""
    response = {
        "results": [
            {
                "test_name": "Fasting Glucose",
                "value": "152",
                "source_citation": {"source_id": None, "source_type": "other"},
            }
        ]
    }
    out = _sanitize_lab_response_payload(response, "doc-55")
    citation = out["results"][0]["source_citation"]
    assert citation["source_id"] == "doc-55"
    assert citation["source_type"] == "lab_pdf"
    assert citation["field_or_chunk_id"] == "fasting_glucose_result"
    assert citation["quote_or_value"] == "Fasting Glucose 152"


class TestExtractIntake:
    """Tests for extract_intake method."""

    def setup_method(self) -> None:
        self.extractor = PdfExtractor(anthropic_api_key="test-key")

    def _minimal_claude_response(self) -> dict:
        """Minimal valid response Claude might return for an intake form."""
        return {
            "demographics": {
                "first_name": "Margaret", "last_name": "Chen", "dob": "1953-09-14",
                "sex": "Female", "gender_identity": "Female", "race": "Asian",
                "ethnicity": "Not Hispanic or Latino", "address": "4421 Magnolia Ave, Berkeley CA",
                "phone": "(510) 555-0148", "email": "mchen@example.com",
                "insurance": "BlueCross BlueShield", "insurance_member_id": "BCB-XX-887421",
                "insurance_group": "GRP22019", "mrn": "MRN-2026-04481",
            },
            "chief_concern": "Follow-up, ankle swelling",
            "current_medications": [
                {"name": "Metformin", "dose": "1000mg", "frequency": "twice daily",
                 "route": "PO", "rxnorm": "861007", "reason": "Type 2 diabetes", "started": "2020"},
                {"name": "Furosemide", "dose": "20mg", "frequency": "daily",
                 "route": "PO", "rxnorm": "310429", "reason": "Fluid retention", "started": "2025"},
            ],
            "allergies": [
                {"substance": "Penicillin", "reaction": "Hives", "severity": "Moderate",
                 "onset": "1999", "snomed_code": "91936005"},
            ],
            "active_problems": [
                {"condition": "Type 2 diabetes mellitus", "icd10": "E11.9", "snomed_code": "44054006"},
                {"condition": "Atrial fibrillation", "icd10": "I48.91", "snomed_code": "49436004"},
            ],
            "surgical_history": ["Laparoscopic cholecystectomy (2014)"],
            "social_history": {
                "tobacco": "Former smoker (quit 2008)", "alcohol": "2-3 glasses/week",
                "recreational_drugs": "None", "exercise": "Walking 3x/week",
                "occupation": "Librarian", "caffeine": "2 cups/day",
            },
            "family_history": [{"relation": "Father", "condition": "Myocardial infarction"}],
            "source_citation": {
                "source_type": "intake_form",
                "source_id": "intake-001",
                "page_or_section": 1,
                "field_or_chunk_id": "demographics",
                "quote_or_value": "Chen, Margaret L.",
            },
        }

    def test_extract_intake_parses_full_response(self) -> None:
        """extract_intake returns IntakeForm with all new fields populated."""
        with (
            patch("app.extraction.document_extractor._extract_page_words", return_value=[]),
            patch.object(self.extractor, "_extract_text_from_pdf", return_value="intake form text " * 10),
            patch.object(self.extractor, "_call_claude", return_value=self._minimal_claude_response()),
        ):
            form = self.extractor.extract_intake(b"fake-pdf", "intake-001")

        assert form is not None
        assert isinstance(form, IntakeForm)
        assert form.demographics.first_name == "Margaret"
        assert form.demographics.dob == "1953-09-14"
        assert form.demographics.mrn == "MRN-2026-04481"
        assert form.demographics.race == "Asian"
        assert form.demographics.insurance_member_id == "BCB-XX-887421"
        assert len(form.current_medications) == 2
        assert form.current_medications[0].name == "Metformin"
        assert form.current_medications[0].route == "PO"
        assert form.current_medications[0].rxnorm == "861007"
        assert form.current_medications[1].name == "Furosemide"
        assert len(form.allergies) == 1
        assert form.allergies[0].severity == "Moderate"
        assert form.allergies[0].snomed_code == "91936005"
        assert len(form.active_problems) == 2
        assert form.active_problems[0].condition == "Type 2 diabetes mellitus"
        assert form.active_problems[0].icd10 == "E11.9"
        assert form.surgical_history == ["Laparoscopic cholecystectomy (2014)"]
        assert form.social_history is not None
        assert form.social_history.tobacco == "Former smoker (quit 2008)"
        assert form.social_history.occupation == "Librarian"
        assert form.source_document_id == "intake-001"

    def test_extract_intake_handles_missing_optional_sections(self) -> None:
        """extract_intake succeeds when Claude omits optional sections."""
        response = self._minimal_claude_response()
        del response["active_problems"]
        del response["surgical_history"]
        del response["social_history"]

        with (
            patch("app.extraction.document_extractor._extract_page_words", return_value=[]),
            patch.object(self.extractor, "_extract_text_from_pdf", return_value="intake form text " * 10),
            patch.object(self.extractor, "_call_claude", return_value=response),
        ):
            form = self.extractor.extract_intake(b"fake-pdf", "intake-001")

        assert form is not None
        assert form.active_problems == []
        assert form.surgical_history == []
        assert form.social_history is None

    def test_extract_intake_returns_none_on_invalid_response(self) -> None:
        """extract_intake returns None when Claude returns an unparseable structure."""
        with (
            patch("app.extraction.document_extractor._extract_page_words", return_value=[]),
            patch.object(self.extractor, "_extract_text_from_pdf", return_value="intake form text " * 10),
            patch.object(self.extractor, "_call_claude", return_value={"invalid": "structure"}),
        ):
            form = self.extractor.extract_intake(b"fake-pdf", "intake-001")

        assert form is None

    def test_extract_intake_returns_none_on_exception(self) -> None:
        """extract_intake returns None when _call_claude raises an exception."""
        with (
            patch("app.extraction.document_extractor._extract_page_words", return_value=[]),
            patch.object(self.extractor, "_extract_text_from_pdf", return_value="intake form text " * 10),
            patch.object(self.extractor, "_call_claude", side_effect=Exception("API error")),
        ):
            form = self.extractor.extract_intake(b"fake-pdf", "intake-001")

        assert form is None
