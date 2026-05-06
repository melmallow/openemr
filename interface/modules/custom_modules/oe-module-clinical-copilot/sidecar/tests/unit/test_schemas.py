"""Tests for extraction Pydantic schemas."""

from datetime import date

import pytest
from pydantic import ValidationError

from app.extraction.schemas import (
    ActiveProblem,
    Allergy,
    Citation,
    Demographics,
    IntakeForm,
    LabReport,
    LabResult,
    Medication,
    SocialHistory,
)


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

    def test_intake_form_with_new_optional_fields(self) -> None:
        """IntakeForm accepts active_problems, surgical_history, and social_history."""
        citation = Citation(
            source_type="intake_form",
            source_id="intake-002",
            page_or_section=1,
            field_or_chunk_id="demographics",
            quote_or_value="Patient demographics section",
        )
        form = IntakeForm(
            demographics={"first_name": "Margaret", "last_name": "Chen", "dob": "1953-09-14",
                          "mrn": "MRN-2026-04481", "race": "Asian", "ethnicity": "Not Hispanic or Latino"},
            chief_concern="Follow-up, ankle swelling",
            current_medications=[
                {"name": "Metformin", "dose": "1000mg", "frequency": "twice daily",
                 "route": "PO", "rxnorm": "861007", "reason": "Type 2 diabetes", "started": "2020"},
            ],
            allergies=[
                {"substance": "Penicillin", "reaction": "Hives", "severity": "Moderate",
                 "onset": "1999", "snomed_code": "91936005"},
            ],
            active_problems=[
                {"condition": "Type 2 diabetes mellitus", "icd10": "E11.9", "snomed_code": "44054006"},
                {"condition": "Essential hypertension", "icd10": "I10", "snomed_code": "59621000"},
            ],
            surgical_history=["Laparoscopic cholecystectomy (2014)"],
            social_history={"tobacco": "Former smoker (quit 2008)", "alcohol": "2-3 glasses/week",
                            "exercise": "Walking 3x/week", "occupation": "Librarian"},
            family_history=[{"relation": "Father", "condition": "Myocardial infarction"}],
            source_citation=citation,
            source_document_id="intake-002",
        )
        assert len(form.active_problems) == 2
        assert form.active_problems[0].condition == "Type 2 diabetes mellitus"
        assert form.active_problems[0].icd10 == "E11.9"
        assert form.surgical_history == ["Laparoscopic cholecystectomy (2014)"]
        assert form.social_history is not None
        assert form.social_history.tobacco == "Former smoker (quit 2008)"
        assert form.demographics.mrn == "MRN-2026-04481"
        assert form.demographics.race == "Asian"

    def test_intake_form_new_fields_default_to_empty(self) -> None:
        """active_problems and surgical_history default to empty list; social_history to None."""
        citation = Citation(
            source_type="intake_form",
            source_id="intake-003",
            page_or_section=1,
            field_or_chunk_id="demographics",
            quote_or_value="Patient demographics section",
        )
        form = IntakeForm(
            demographics={},
            chief_concern="Routine visit",
            current_medications=[],
            allergies=[],
            family_history=[],
            source_citation=citation,
            source_document_id="intake-003",
        )
        assert form.active_problems == []
        assert form.surgical_history == []
        assert form.social_history is None


class TestMedication:
    """Tests for expanded Medication schema."""

    def test_medication_with_all_fields(self) -> None:
        med = Medication(
            name="Metformin",
            dose="1000mg",
            frequency="twice daily",
            route="PO",
            rxnorm="861007",
            reason="Type 2 diabetes",
            started="2020",
        )
        assert med.name == "Metformin"
        assert med.route == "PO"
        assert med.rxnorm == "861007"
        assert med.reason == "Type 2 diabetes"
        assert med.started == "2020"

    def test_medication_optional_fields_default_to_none(self) -> None:
        med = Medication(name="Aspirin", dose="81mg", frequency="daily")
        assert med.route is None
        assert med.rxnorm is None
        assert med.reason is None
        assert med.started is None

    def test_medication_missing_required_name_rejected(self) -> None:
        with pytest.raises(ValidationError):
            Medication(dose="81mg", frequency="daily")  # type: ignore[call-arg]


class TestAllergy:
    """Tests for expanded Allergy schema."""

    def test_allergy_with_all_fields(self) -> None:
        allergy = Allergy(
            substance="Penicillin",
            reaction="Hives all over body",
            severity="Moderate",
            onset="1999",
            snomed_code="91936005",
        )
        assert allergy.severity == "Moderate"
        assert allergy.onset == "1999"
        assert allergy.snomed_code == "91936005"

    def test_allergy_optional_fields_default_to_none(self) -> None:
        allergy = Allergy(substance="Sulfa drugs", reaction="Rash")
        assert allergy.severity is None
        assert allergy.onset is None
        assert allergy.snomed_code is None


class TestActiveProblem:
    """Tests for ActiveProblem schema."""

    def test_valid_active_problem(self) -> None:
        problem = ActiveProblem(
            condition="Type 2 diabetes mellitus",
            icd10="E11.9",
            snomed_code="44054006",
        )
        assert problem.condition == "Type 2 diabetes mellitus"
        assert problem.icd10 == "E11.9"
        assert problem.snomed_code == "44054006"

    def test_active_problem_codes_optional(self) -> None:
        problem = ActiveProblem(condition="Essential hypertension")
        assert problem.icd10 is None
        assert problem.snomed_code is None

    def test_active_problem_missing_condition_rejected(self) -> None:
        with pytest.raises(ValidationError):
            ActiveProblem(icd10="I10")  # type: ignore[call-arg]


class TestSocialHistory:
    """Tests for SocialHistory schema."""

    def test_valid_social_history(self) -> None:
        sh = SocialHistory(
            tobacco="Former smoker (quit 2008)",
            alcohol="2-3 glasses/week",
            recreational_drugs="None",
            exercise="Walking 3x/week",
            occupation="Librarian",
            caffeine="2 cups/day",
        )
        assert sh.tobacco == "Former smoker (quit 2008)"
        assert sh.occupation == "Librarian"

    def test_social_history_all_fields_optional(self) -> None:
        sh = SocialHistory()
        assert sh.tobacco is None
        assert sh.alcohol is None
        assert sh.recreational_drugs is None
        assert sh.exercise is None
        assert sh.occupation is None
        assert sh.caffeine is None


class TestDemographics:
    """Tests for expanded Demographics schema."""

    def test_demographics_with_all_fields(self) -> None:
        demo = Demographics(
            first_name="Margaret",
            last_name="Chen",
            dob="1953-09-14",
            sex="Female",
            gender_identity="Female",
            race="Asian",
            ethnicity="Not Hispanic or Latino",
            address="4421 Magnolia Ave, Berkeley CA",
            phone="(510) 555-0148",
            email="mchen@example.com",
            insurance="BlueCross BlueShield",
            insurance_member_id="BCB-XX-887421",
            insurance_group="GRP22019",
            mrn="MRN-2026-04481",
        )
        assert demo.gender_identity == "Female"
        assert demo.race == "Asian"
        assert demo.mrn == "MRN-2026-04481"
        assert demo.insurance_member_id == "BCB-XX-887421"
        assert demo.insurance_group == "GRP22019"

    def test_demographics_all_fields_optional(self) -> None:
        demo = Demographics()
        assert demo.gender_identity is None
        assert demo.race is None
        assert demo.ethnicity is None
        assert demo.mrn is None
        assert demo.insurance_member_id is None
        assert demo.insurance_group is None
