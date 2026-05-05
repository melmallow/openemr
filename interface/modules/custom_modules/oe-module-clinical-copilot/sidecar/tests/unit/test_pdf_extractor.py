"""Tests for PdfExtractor module."""

import json
from datetime import date
from unittest.mock import MagicMock, patch

import pytest

from app.extraction.pdf_extractor import PdfExtractor
from app.extraction.schemas import LabReport


class TestExtractText:
    """Tests for _extract_text method."""

    def setup_method(self) -> None:
        self.extractor = PdfExtractor(anthropic_api_key="test-key")

    @patch("app.extraction.pdf_extractor.pdfplumber")
    def test_extract_text_with_pdfplumber(self, mock_pdfplumber: MagicMock) -> None:
        """pdfplumber returns sufficient text, no vision fallback needed."""
        mock_page = MagicMock()
        mock_page.extract_text.return_value = "Hemoglobin 14.2 g/dL Reference Range 12.0-17.5 collected 2026-01-15"

        mock_pdf = MagicMock()
        mock_pdf.pages = [mock_page]
        mock_pdf.__enter__ = MagicMock(return_value=mock_pdf)
        mock_pdf.__exit__ = MagicMock(return_value=False)

        mock_pdfplumber.open.return_value = mock_pdf

        result = self.extractor._extract_text(b"fake-pdf-bytes")
        assert "Hemoglobin" in result
        assert len(result) >= 50

    @patch("app.extraction.pdf_extractor.pdfplumber")
    def test_falls_back_to_vision_when_text_sparse(self, mock_pdfplumber: MagicMock) -> None:
        """Falls back to Claude Vision when pdfplumber extracts < 50 chars."""
        mock_page = MagicMock()
        mock_page.extract_text.return_value = "short"

        mock_pdf = MagicMock()
        mock_pdf.pages = [mock_page]
        mock_pdf.__enter__ = MagicMock(return_value=mock_pdf)
        mock_pdf.__exit__ = MagicMock(return_value=False)

        mock_pdfplumber.open.return_value = mock_pdf

        with patch.object(self.extractor, "_extract_with_vision", return_value="Vision extracted text with lots of content here") as mock_vision:
            result = self.extractor._extract_text(b"fake-pdf-bytes")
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
            patch.object(self.extractor, "_extract_text", return_value="Hemoglobin 14.2 g/dL ref 12.0-17.5 collected 2026-01-15"),
            patch.object(self.extractor, "_call_claude", return_value=claude_response),
        ):
            report = self.extractor.extract_lab(b"fake-pdf", "doc-123")

        assert report is not None
        assert isinstance(report, LabReport)
        assert len(report.results) == 1
        assert report.results[0].test_name == "Hemoglobin"
        assert report.results[0].collection_date == date(2026, 1, 15)
        assert report.source_document_id == "doc-123"

    def test_extract_lab_returns_none_on_invalid_response(self) -> None:
        """extract_lab returns None when Claude returns unparseable JSON."""
        with (
            patch.object(self.extractor, "_extract_text", return_value="Some extracted text here that is long enough"),
            patch.object(self.extractor, "_call_claude", return_value={"invalid": "structure"}),
        ):
            report = self.extractor.extract_lab(b"fake-pdf", "doc-123")

        assert report is None

    def test_extract_lab_returns_none_on_exception(self) -> None:
        """extract_lab returns None when _call_claude raises an exception."""
        with (
            patch.object(self.extractor, "_extract_text", return_value="Some extracted text here that is long enough"),
            patch.object(self.extractor, "_call_claude", side_effect=Exception("API error")),
        ):
            report = self.extractor.extract_lab(b"fake-pdf", "doc-123")

        assert report is None
