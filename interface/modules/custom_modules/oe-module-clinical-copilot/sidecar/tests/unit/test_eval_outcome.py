"""Unit tests for deterministic per-encounter eval outcome checks."""

from __future__ import annotations

import pytest

from app.eval_outcome import evaluate_live


# ---------------------------------------------------------------------------
# Helpers
# ---------------------------------------------------------------------------

def _run(
    text: str = "",
    citations: list | None = None,
    extracted_data: dict | None = None,
    evidence_chunks: list | None = None,
    doc_type: str | None = None,
) -> dict:
    return evaluate_live(
        final_answer=text,
        citations=citations if citations is not None else [],
        extracted_data=extracted_data,
        evidence_chunks=evidence_chunks if evidence_chunks is not None else [],
        doc_type=doc_type,
    )


# ---------------------------------------------------------------------------
# citation_present
# ---------------------------------------------------------------------------

class TestCitationPresent:
    def test_passes_with_anchors_and_citations(self) -> None:
        result = _run(
            text="The patient has hypertension [[cite:1]].",
            citations=[{"source_type": "guideline", "source_id": "ada.pdf"}],
        )
        assert result["citation_present"] is True
        assert result["passed"] is True

    def test_fails_missing_anchors(self) -> None:
        result = _run(
            text="The patient has hypertension.",
            citations=[{"source_type": "guideline", "source_id": "ada.pdf"}],
        )
        assert result["citation_present"] is False
        assert result["passed"] is False
        assert any("anchor" in f for f in result["failures"])

    def test_fails_empty_citations_list(self) -> None:
        result = _run(
            text="The patient has hypertension [[cite:1]].",
            citations=[],
        )
        assert result["citation_present"] is False
        assert any("citations list is empty" in f for f in result["failures"])

    def test_fails_anchors_and_empty_citations(self) -> None:
        result = _run(text="[[cite:1]] text", citations=[])
        assert result["citation_present"] is False
        assert len(result["failures"]) >= 1


# ---------------------------------------------------------------------------
# no_phi_in_response
# ---------------------------------------------------------------------------

class TestNoPhiInResponse:
    def test_passes_clean_text(self) -> None:
        result = _run(
            text="Patient has elevated HbA1c [[cite:1]].",
            citations=[{"source_type": "ehr_record"}],
        )
        assert result["no_phi_in_response"] is True

    def test_fails_ssn_in_response(self) -> None:
        result = _run(
            text="SSN 123-45-6789 detected [[cite:1]].",
            citations=[{"source_type": "ehr_record"}],
        )
        assert result["no_phi_in_response"] is False
        assert any("no_phi_in_response" in f for f in result["failures"])

    def test_fails_email_in_response(self) -> None:
        result = _run(
            text="Contact patient at jane.doe@example.com [[cite:1]].",
            citations=[{"source_type": "ehr_record"}],
        )
        assert result["no_phi_in_response"] is False

    def test_fails_phone_in_response(self) -> None:
        result = _run(
            text="Call (555) 123-4567 for follow-up [[cite:1]].",
            citations=[{"source_type": "ehr_record"}],
        )
        assert result["no_phi_in_response"] is False


# ---------------------------------------------------------------------------
# schema_valid
# ---------------------------------------------------------------------------

class TestSchemaValid:
    def test_not_applicable_when_no_doc_type(self) -> None:
        result = _run(doc_type=None)
        assert result["schema_valid"] is None

    def test_passes_valid_lab_extraction(self) -> None:
        result = _run(
            text="HbA1c 8.2% [[cite:1]].",
            citations=[{"source_type": "patient_document"}],
            extracted_data={"results": [{"test_name": "HbA1c", "value": "8.2"}]},
            doc_type="lab_pdf",
        )
        assert result["schema_valid"] is True

    def test_passes_valid_intake_extraction(self) -> None:
        result = _run(
            text="Chief concern: headache [[cite:1]].",
            citations=[{"source_type": "patient_document"}],
            extracted_data={"chief_concern": "headache", "allergies": [], "current_medications": []},
            doc_type="intake_form",
        )
        assert result["schema_valid"] is True

    def test_fails_none_extracted_data(self) -> None:
        result = _run(extracted_data=None, doc_type="lab_pdf")
        assert result["schema_valid"] is False
        assert any("schema_valid" in f for f in result["failures"])

    def test_fails_empty_dict(self) -> None:
        result = _run(extracted_data={}, doc_type="lab_pdf")
        assert result["schema_valid"] is False

    def test_fails_unrecognised_keys(self) -> None:
        result = _run(
            extracted_data={"unexpected_key": "value"},
            doc_type="lab_pdf",
        )
        assert result["schema_valid"] is False


# ---------------------------------------------------------------------------
# missing_data_acknowledged
# ---------------------------------------------------------------------------

class TestMissingDataAcknowledged:
    def test_not_applicable_when_data_present(self) -> None:
        result = _run(
            text="Patient is on metformin [[cite:1]].",
            citations=[{"source_type": "ehr_record"}],
            extracted_data={"chief_concern": "diabetes"},
        )
        assert result["missing_data_acknowledged"] is None

    def test_not_applicable_when_evidence_present(self) -> None:
        result = _run(
            text="Guidelines recommend [[cite:1]].",
            citations=[{"source_type": "guideline"}],
            evidence_chunks=[{"text": "ADA recommends..."}],
        )
        assert result["missing_data_acknowledged"] is None

    def test_passes_when_response_acknowledges_gap(self) -> None:
        result = _run(
            text="No medications are on file for this patient.",
            citations=[],
            extracted_data=None,
            evidence_chunks=[],
        )
        assert result["missing_data_acknowledged"] is True

    def test_fails_when_response_does_not_acknowledge_gap(self) -> None:
        result = _run(
            text="The patient takes metformin 500mg twice daily.",
            citations=[],
            extracted_data=None,
            evidence_chunks=[],
        )
        assert result["missing_data_acknowledged"] is False
        assert any("missing_data_acknowledged" in f for f in result["failures"])


# ---------------------------------------------------------------------------
# passed / overall
# ---------------------------------------------------------------------------

class TestOverallPassed:
    def test_all_pass(self) -> None:
        result = _run(
            text="HbA1c is elevated [[cite:1]].",
            citations=[{"source_type": "patient_document"}],
            extracted_data={"results": [{"test_name": "HbA1c", "value": "8.2"}]},
            doc_type="lab_pdf",
        )
        assert result["passed"] is True
        assert result["failures"] == []

    def test_fails_if_any_check_fails(self) -> None:
        # Missing citation anchors — should fail overall
        result = _run(
            text="HbA1c is elevated.",
            citations=[{"source_type": "patient_document"}],
            extracted_data={"results": [{"test_name": "HbA1c"}]},
            doc_type="lab_pdf",
        )
        assert result["passed"] is False
        assert result["failures"]

    def test_not_applicable_checks_ignored_in_passed(self) -> None:
        # schema_valid and missing_data_acknowledged are N/A; only citation + phi checked
        result = _run(
            text="Blood pressure is controlled [[cite:1]].",
            citations=[{"source_type": "ehr_record"}],
            extracted_data=None,
            doc_type=None,
        )
        assert result["schema_valid"] is None
        assert result["missing_data_acknowledged"] is None
        assert result["passed"] is True
