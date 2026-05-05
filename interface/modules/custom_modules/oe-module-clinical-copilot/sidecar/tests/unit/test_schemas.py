"""Tests for extraction Pydantic schemas."""

from datetime import date

import pytest
from pydantic import ValidationError

from app.extraction.schemas import Citation, IntakeForm, LabReport, LabResult


class TestCitation:
    """Tests for Citation schema."""

    def test_valid_citation_creation(self) -> None:
        citation = Citation(
            source_type="lab_pdf",
            source_id="doc-123",
            page_or_section=1,
            field_or_chunk_id="field-a",
            quote_or_value="Hemoglobin 14.2 g/dL",
        )
        assert citation.source_type == "lab_pdf"
        assert citation.source_id == "doc-123"
        assert citation.page_or_section == 1
        assert citation.field_or_chunk_id == "field-a"
        assert citation.quote_or_value == "Hemoglobin 14.2 g/dL"

    def test_valid_citation_with_string_section(self) -> None:
        citation = Citation(
            source_type="guideline",
            source_id="guide-1",
            page_or_section="Section 3.2",
            field_or_chunk_id="chunk-5",
            quote_or_value="Recommended dosage is 500mg",
        )
        assert citation.page_or_section == "Section 3.2"

    def test_invalid_source_type_rejected(self) -> None:
        with pytest.raises(ValidationError):
            Citation(
                source_type="invalid_type",
                source_id="doc-123",
                page_or_section=1,
                field_or_chunk_id="field-a",
                quote_or_value="some value",
            )

    def test_all_valid_source_types(self) -> None:
        for source_type in ("lab_pdf", "intake_form", "guideline"):
            citation = Citation(
                source_type=source_type,
                source_id="doc-1",
                page_or_section=1,
                field_or_chunk_id="f1",
                quote_or_value="v1",
            )
            assert citation.source_type == source_type


class TestLabResult:
    """Tests for LabResult schema."""

    def _make_citation(self) -> Citation:
        return Citation(
            source_type="lab_pdf",
            source_id="doc-123",
            page_or_section=1,
            field_or_chunk_id="field-a",
            quote_or_value="14.2 g/dL",
        )

    def test_valid_lab_result_creation(self) -> None:
        result = LabResult(
            test_name="Hemoglobin",
            value="14.2",
            unit="g/dL",
            reference_range="12.0-17.5",
            collection_date=date(2026, 1, 15),
            abnormal_flag=False,
            source_citation=self._make_citation(),
        )
        assert result.test_name == "Hemoglobin"
        assert result.value == "14.2"
        assert result.unit == "g/dL"
        assert result.reference_range == "12.0-17.5"
        assert result.collection_date == date(2026, 1, 15)
        assert result.abnormal_flag is False
        assert result.source_citation.source_type == "lab_pdf"

    def test_missing_required_field_rejected(self) -> None:
        with pytest.raises(ValidationError):
            LabResult(
                test_name="Hemoglobin",
                value="14.2",
                # missing unit, reference_range, collection_date, abnormal_flag, source_citation
            )

    def test_missing_source_citation_rejected(self) -> None:
        with pytest.raises(ValidationError):
            LabResult(
                test_name="Hemoglobin",
                value="14.2",
                unit="g/dL",
                reference_range="12.0-17.5",
                collection_date=date(2026, 1, 15),
                abnormal_flag=False,
                # missing source_citation
            )


class TestLabReport:
    """Tests for LabReport schema."""

    def test_valid_lab_report_with_results(self) -> None:
        citation = Citation(
            source_type="lab_pdf",
            source_id="doc-456",
            page_or_section=1,
            field_or_chunk_id="field-a",
            quote_or_value="14.2 g/dL",
        )
        result = LabResult(
            test_name="Hemoglobin",
            value="14.2",
            unit="g/dL",
            reference_range="12.0-17.5",
            collection_date=date(2026, 1, 15),
            abnormal_flag=False,
            source_citation=citation,
        )
        report = LabReport(
            results=[result],
            source_document_id="doc-456",
        )
        assert len(report.results) == 1
        assert report.source_document_id == "doc-456"
        assert report.results[0].test_name == "Hemoglobin"

    def test_empty_results_list(self) -> None:
        report = LabReport(results=[], source_document_id="doc-789")
        assert report.results == []


class TestIntakeForm:
    """Tests for IntakeForm schema."""

    def test_valid_intake_form(self) -> None:
        citation = Citation(
            source_type="intake_form",
            source_id="intake-001",
            page_or_section=1,
            field_or_chunk_id="demographics",
            quote_or_value="Patient demographics section",
        )
        form = IntakeForm(
            demographics={"first_name": "Jane", "last_name": "Doe", "dob": "1990-05-15"},
            chief_concern="Persistent headaches for 2 weeks",
            current_medications=[
                {"name": "Ibuprofen", "dose": "200mg", "frequency": "as needed"}
            ],
            allergies=[{"substance": "Penicillin", "reaction": "Rash"}],
            family_history=[{"relation": "Mother", "condition": "Hypertension"}],
            source_citation=citation,
            source_document_id="intake-001",
        )
        assert form.demographics["first_name"] == "Jane"
        assert form.chief_concern == "Persistent headaches for 2 weeks"
        assert len(form.current_medications) == 1
        assert len(form.allergies) == 1
        assert len(form.family_history) == 1
        assert form.source_citation.source_type == "intake_form"
        assert form.source_document_id == "intake-001"

    def test_missing_chief_concern_rejected(self) -> None:
        citation = Citation(
            source_type="intake_form",
            source_id="intake-001",
            page_or_section=1,
            field_or_chunk_id="demographics",
            quote_or_value="Patient demographics section",
        )
        with pytest.raises(ValidationError):
            IntakeForm(
                demographics={},
                # missing chief_concern
                current_medications=[],
                allergies=[],
                family_history=[],
                source_citation=citation,
                source_document_id="intake-001",
            )
