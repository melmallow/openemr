"""Pydantic schemas for document extraction results."""

from typing import Literal

from pydantic import BaseModel


class BoundingBox(BaseModel):
    """PDF bounding-box coordinates for visual overlay."""

    page: int  # 0-indexed page number
    x0: float
    y0: float
    x1: float
    y1: float
    page_width: float
    page_height: float


class Citation(BaseModel):
    """Machine-readable citation for an extracted or retrieved fact."""

    source_type: Literal["lab_pdf", "intake_form", "guideline"]
    source_id: str
    page_or_section: int | str
    field_or_chunk_id: str
    quote_or_value: str
    bbox: BoundingBox | None = None


class LabResult(BaseModel):
    """A single lab test result extracted from a PDF."""

    test_name: str
    value: str
    unit: str | None = None
    reference_range: str | None = None
    collection_date: str | None = None  # kept as str; date parsing varies across lab PDFs
    abnormal_flag: bool | None = None
    source_citation: Citation | None = None


class LabReport(BaseModel):
    """Full extraction output for a lab PDF."""

    results: list[LabResult]
    source_document_id: str


class Demographics(BaseModel):
    """Patient demographic fields from an intake form."""

    first_name: str | None = None
    last_name: str | None = None
    dob: str | None = None
    sex: str | None = None
    gender_identity: str | None = None
    race: str | None = None
    ethnicity: str | None = None
    address: str | None = None
    phone: str | None = None
    email: str | None = None
    insurance: str | None = None
    insurance_member_id: str | None = None
    insurance_group: str | None = None
    mrn: str | None = None


class Medication(BaseModel):
    """A current medication entry."""

    name: str
    dose: str
    frequency: str
    route: str | None = None
    rxnorm: str | None = None
    reason: str | None = None
    started: str | None = None  # year or date string


class Allergy(BaseModel):
    """An allergy entry."""

    substance: str
    reaction: str
    severity: str | None = None
    onset: str | None = None
    snomed_code: str | None = None


class ActiveProblem(BaseModel):
    """An active medical problem from the patient's problem list."""

    condition: str
    icd10: str | None = None
    snomed_code: str | None = None


class SocialHistory(BaseModel):
    """Patient social history fields from an intake form."""

    tobacco: str | None = None
    alcohol: str | None = None
    recreational_drugs: str | None = None
    exercise: str | None = None
    occupation: str | None = None
    caffeine: str | None = None


class FamilyHistoryEntry(BaseModel):
    """A family history entry."""

    relation: str
    condition: str


class IntakeForm(BaseModel):
    """Full extraction output for a patient intake form."""

    demographics: Demographics
    chief_concern: str
    current_medications: list[Medication]
    allergies: list[Allergy]
    active_problems: list[ActiveProblem] = []
    surgical_history: list[str] = []
    social_history: SocialHistory | None = None
    family_history: list[FamilyHistoryEntry]
    source_citation: Citation
    source_document_id: str
