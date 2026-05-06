"""Pydantic schemas for document extraction results."""

from datetime import date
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
    unit: str
    reference_range: str
    collection_date: date
    abnormal_flag: bool
    source_citation: Citation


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
    address: str | None = None
    phone: str | None = None
    email: str | None = None
    insurance: str | None = None


class Medication(BaseModel):
    """A current medication entry."""

    name: str
    dose: str
    frequency: str


class Allergy(BaseModel):
    """An allergy entry."""

    substance: str
    reaction: str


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
    family_history: list[FamilyHistoryEntry]
    source_citation: Citation
    source_document_id: str
