"""Tests for PdfExtractor module."""

import json
from datetime import date
from unittest.mock import MagicMock, patch

import pytest

from app.extraction.document_extractor import DocumentExtractor as PdfExtractor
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
        assert report.results[0].collection_date == date(2026, 1, 15)
        assert report.source_document_id == "doc-123"

    def test_extract_lab_returns_none_on_invalid_response(self) -> None:
        """extract_lab returns None when Claude returns unparseable JSON."""
        with (
            patch("app.extraction.document_extractor._extract_page_words", return_value=[]),
            patch.object(self.extractor, "_extract_text_from_pdf", return_value="Some extracted text here that is long enough"),
            patch.object(self.extractor, "_call_claude", return_value={"invalid": "structure"}),
        ):
            report = self.extractor.extract_lab(b"fake-pdf", "doc-123")

        assert report is None

    def test_extract_lab_returns_none_on_exception(self) -> None:
        """extract_lab returns None when _call_claude raises an exception."""
        with (
            patch("app.extraction.document_extractor._extract_page_words", return_value=[]),
            patch.object(self.extractor, "_extract_text_from_pdf", return_value="Some extracted text here that is long enough"),
            patch.object(self.extractor, "_call_claude", side_effect=Exception("API error")),
        ):
            report = self.extractor.extract_lab(b"fake-pdf", "doc-123")

        assert report is None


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
